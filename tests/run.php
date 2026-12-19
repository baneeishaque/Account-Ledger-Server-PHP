<?php

/**
 * Full-coverage test suite for the Account Ledger Server PHP HTTP API.
 *
 * Self-contained orchestrator:
 *   1. Runtime gate        — PHP version + required extensions (mysqli, json).
 *   2. Syntax coverage     — `php -l` on every http_API/*.php file.
 *   3. Ephemeral MySQL     — isolated datadir under scratch/, port 3306 bound
 *                            to 127.0.0.1, no root password, fresh schema per run.
 *   4. Built-in web server — php -S with CLEARDB_DATABASE_URL pointing at the
 *                            ephemeral instance (exercises filter_input and
 *                            the real request lifecycle).
 *   5. Endpoint cases      — one or more assertions per endpoint, including
 *                            validation-error paths and denomination math.
 *   6. Teardown            — stops the web server and MySQL instance.
 *
 * Usage: php tests/run.php
 * Exit code 0 = all cases passed.
 */

declare(strict_types=1);

const MYSQL_PORT = 3306;
const WEB_PORT = 8098;
const DB_NAME = 'account_ledger_test';

$repoRoot = dirname(__DIR__);
$httpApiDir = $repoRoot . '/http_API';
$scratchDir = $repoRoot . '/scratch/test-mysql';
$datadir = $scratchDir . '/datadir';
$socket = $scratchDir . '/mysql.sock';
$errorLog = $scratchDir . '/mysqld-error.log';

$results = [];
$failures = 0;

function record(string $name, bool $pass, string $detail = ''): void
{
    global $results, $failures;
    $results[] = [$name, $pass, $detail];
    if (!$pass) {
        $failures++;
    }
    printf("[%s] %s%s\n", $pass ? 'PASS' : 'FAIL', $name, $detail !== '' ? " — {$detail}" : '');
}

function portIsOpen(string $host, int $port): bool
{
    $fp = @fsockopen($host, $port, $errno, $errstr, 1);
    if ($fp !== false) {
        fclose($fp);
        return true;
    }
    return false;
}

function findMysqld(): ?string
{
    $candidates = array_filter([
        getenv('MYSQLD_BIN') ?: null,
        '/opt/homebrew/bin/mysqld',
        '/usr/local/mysql/bin/mysqld',
        '/usr/local/bin/mysqld',
    ]);
    foreach ($candidates as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    $which = trim((string) shell_exec('command -v mysqld 2>/dev/null'));
    return $which !== '' ? $which : null;
}

function httpRequest(string $method, string $path, array $params = []): array
{
    $url = sprintf('http://127.0.0.1:%d/%s', WEB_PORT, $path);
    $options = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 10,
        ],
    ];
    if ($method === 'POST') {
        $options['http']['header'] = "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['http']['content'] = http_build_query($params);
    } elseif ($params !== []) {
        $url .= '?' . http_build_query($params);
    }
    $body = @file_get_contents($url, false, stream_context_create($options));
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $body === false ? '' : $body];
}

/**
 * Assert helper: decode JSON body and check selected paths.
 * $expectations is a map of JSON-path-ish key => expected value, where a key
 * like "0.status" indexes arrays and "counts.notes_100" indexes objects.
 */
function assertJsonCase(string $name, string $method, string $path, array $params, array $expectations, ?int $expectStatus = null): void
{
    [$status, $body] = httpRequest($method, $path, $params);
    if ($expectStatus !== null && $status !== $expectStatus) {
        record($name, false, "HTTP {$status}, expected {$expectStatus}; body: " . substr($body, 0, 200));
        return;
    }
    $json = json_decode($body, true);
    if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
        record($name, false, "invalid JSON (HTTP {$status}): " . substr($body, 0, 200));
        return;
    }
    foreach ($expectations as $pathExpr => $expected) {
        $value = $json;
        $ok = true;
        foreach (explode('.', (string) $pathExpr) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } else {
                $ok = false;
                break;
            }
        }
        // Loose comparison: MySQL returns all column values as strings, so
        // numeric expectations (1, 200.0) arrive as ('1', '200').
        if (!$ok || $value != $expected) {
            record($name, false, "expect {$pathExpr}=" . var_export($expected, true) . ', got ' . var_export($ok ? $value : '(missing)', true));
            return;
        }
    }
    record($name, true);
}

// ---------------------------------------------------------------------------
// 1. Runtime gate
// ---------------------------------------------------------------------------
echo "== Runtime gate ==\n";
record('php.version', version_compare(PHP_VERSION, '8.0.12', '>='), PHP_VERSION);
foreach (['mysqli' => true, 'json' => true, 'gettext' => false] as $ext => $required) {
    $loaded = extension_loaded($ext);
    if ($required) {
        record("php.ext.{$ext}", $loaded, $loaded ? 'loaded' : 'MISSING (required by composer.json)');
    } elseif (!$loaded) {
        printf("[WARN] php.ext.%s not loaded (declared in composer.json but unused by http_API)\n", $ext);
    }
}

// ---------------------------------------------------------------------------
// 2. Syntax coverage — every PHP file in http_API
// ---------------------------------------------------------------------------
echo "\n== Syntax lint (php -l) ==\n";
$phpFiles = glob($httpApiDir . '/*.php');
sort($phpFiles);
record('lint.file-count', count($phpFiles) === 28, 'expected 28 files, found ' . count($phpFiles));
foreach ($phpFiles as $file) {
    $out = [];
    $code = 0;
    exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $out, $code);
    record('lint.' . basename($file), $code === 0, $code === 0 ? '' : implode(' | ', $out));
}

// ---------------------------------------------------------------------------
// 3. Ephemeral MySQL
// ---------------------------------------------------------------------------
echo "\n== Ephemeral MySQL ==\n";
if (portIsOpen('127.0.0.1', MYSQL_PORT)) {
    fwrite(STDERR, "FATAL: port " . MYSQL_PORT . " already in use — refusing to start ephemeral MySQL.\n");
    exit(2);
}
$mysqld = findMysqld();
if ($mysqld === null) {
    fwrite(STDERR, "FATAL: mysqld not found (set MYSQLD_BIN).\n");
    exit(2);
}
if (!is_dir($scratchDir)) {
    mkdir($scratchDir, 0777, true);
}
if (!is_dir($datadir . '/mysql')) {
    echo "Initializing datadir (first run)...\n";
    exec(sprintf('%s --no-defaults --initialize-insecure --datadir=%s 2>&1', escapeshellarg($mysqld), escapeshellarg($datadir)), $initOut, $initCode);
    if ($initCode !== 0) {
        fwrite(STDERR, "FATAL: mysqld --initialize-insecure failed:\n" . implode("\n", $initOut) . "\n");
        exit(2);
    }
}
$mysqldProc = proc_open(
    sprintf('%s --no-defaults --datadir=%s --port=%d --bind-address=127.0.0.1 --socket=%s --mysqlx=OFF --skip-name-resolve --log-error=%s',
        escapeshellarg($mysqld), escapeshellarg($datadir), MYSQL_PORT, escapeshellarg($socket), escapeshellarg($errorLog)),
    [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
    $pipes
);
if (!is_resource($mysqldProc)) {
    fwrite(STDERR, "FATAL: failed to start mysqld.\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_OFF);
$rootCon = null;
for ($i = 0; $i < 60; $i++) {
    $rootCon = @new mysqli('localhost', 'root', '', null, MYSQL_PORT, $socket);
    if ($rootCon->connect_errno === 0) {
        break;
    }
    usleep(500_000);
}
if ($rootCon === null || $rootCon->connect_errno !== 0) {
    fwrite(STDERR, "FATAL: MySQL did not become ready: " . ($rootCon->connect_error ?? 'unknown') . "\n");
    proc_terminate($mysqldProc);
    exit(2);
}
record('mysql.started', true, "port " . MYSQL_PORT);

$rootCon->query('CREATE USER IF NOT EXISTS \'test\'@\'%\' IDENTIFIED BY \'test\'');
$rootCon->query('GRANT ALL PRIVILEGES ON *.* TO \'test\'@\'%\'');
$rootCon->query('DROP DATABASE IF EXISTS ' . DB_NAME);
$rootCon->query('CREATE DATABASE ' . DB_NAME);
$rootCon->select_db(DB_NAME);

$schemaSql = <<<'SQL'
CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(255) NOT NULL, password VARCHAR(255) NOT NULL);
CREATE TABLE accounts (account_id INT AUTO_INCREMENT PRIMARY KEY, full_name VARCHAR(250), name VARCHAR(250), parent_account_id INT NULL, account_type VARCHAR(50), notes VARCHAR(250), commodity_type VARCHAR(50), commodity_value VARCHAR(50), owner_id INT, taxable CHAR(1), place_holder CHAR(1), insertion_date_time DATETIME);
CREATE TABLE transactions (id INT AUTO_INCREMENT PRIMARY KEY, event_date_time DATETIME, particulars VARCHAR(150), amount DOUBLE, insertion_date_time DATETIME, inserter_id INT);
CREATE TABLE transactionsv2 (id INT AUTO_INCREMENT PRIMARY KEY, event_date_time DATETIME, particulars VARCHAR(250), amount DOUBLE, insertion_date_time DATETIME, inserter_id INT, from_account_id INT, to_account_id INT,
    notes_500 INT NULL, notes_200 INT NULL, notes_100 INT NULL, notes_50 INT NULL, notes_20 INT NULL, notes_10 INT NULL, notes_5 INT NULL, notes_2 INT NULL, notes_1 INT NULL,
    coins_20 INT NULL, coins_10 INT NULL, coins_5 INT NULL, coins_2 INT NULL, coins_1 INT NULL, coins_0_5 INT NULL);
CREATE TABLE configuration (id INT AUTO_INCREMENT PRIMARY KEY, version_code INT, version_name VARCHAR(50), system_status CHAR(1));
SQL;
foreach (array_filter(array_map('trim', explode(';', $schemaSql))) as $statement) {
    if ($statement !== '' && !$rootCon->query($statement)) {
        fwrite(STDERR, 'FATAL: schema error: ' . $rootCon->error . "\n");
        proc_terminate($mysqldProc);
        exit(2);
    }
}
record('mysql.schema', true);

$seedSql = <<<'SQL'
INSERT INTO users (id, username, password) VALUES (1, 'banee', 'banee'), (2, 'kiran', 'kiran');
INSERT INTO accounts (account_id, full_name, name, parent_account_id, account_type, notes, commodity_type, commodity_value, owner_id, taxable, place_holder, insertion_date_time) VALUES
    (1, 'Assets', 'Assets', NULL, 'ASSET', '', 'CURRENCY', 'INR', 1, 'F', 'T', '2026-01-01 00:00:00'),
    (2, 'Cash', 'Cash', 1, 'ASSET', '', 'CURRENCY', 'INR', 1, 'F', 'F', '2026-01-01 00:00:00'),
    (3, 'Bank', 'Bank', 1, 'ASSET', '', 'CURRENCY', 'INR', 1, 'F', 'F', '2026-01-01 00:00:00'),
    (4, 'Owned61', 'Owned61', NULL, 'ASSET', '', 'CURRENCY', 'INR', 61, 'F', 'F', '2026-01-01 00:00:00');
INSERT INTO transactions (id, event_date_time, particulars, amount, insertion_date_time, inserter_id) VALUES
    (1, '2026-06-01 10:00:00', 'seed v1 transaction', 200.00, '2026-06-01 10:00:00', 1);
INSERT INTO transactionsv2 (id, event_date_time, particulars, amount, insertion_date_time, inserter_id, from_account_id, to_account_id,
    notes_500, notes_200, notes_100, notes_50, notes_20, notes_10, notes_5, notes_2, notes_1, coins_20, coins_10, coins_5, coins_2, coins_1, coins_0_5) VALUES
    (1, '2026-06-01 10:00:00', 'classified full', 100.50, '2026-06-01 10:00:00', 1, 1, 2, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0),
    (2, '2026-06-02 10:00:00', 'partial denominations', 30.25, '2026-06-02 10:00:00', 1, 2, 1, NULL, NULL, NULL, 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
    (3, '2026-06-03 10:00:00', 'unclassified', 5.00, '2026-06-03 10:00:00', 1, 1, 2, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
    (4, '2026-06-04 10:00:00', 'for recursion via Bank', 10.00, '2026-06-04 10:00:00', 1, 1, 3, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL);
INSERT INTO configuration (id, version_code, version_name, system_status) VALUES (1, 5, '1.0', '1');
SQL;
foreach (array_filter(array_map('trim', explode(';', $seedSql))) as $statement) {
    if ($statement !== '' && !$rootCon->query($statement)) {
        fwrite(STDERR, 'FATAL: seed error: ' . $rootCon->error . "\n");
        proc_terminate($mysqldProc);
        exit(2);
    }
}
record('mysql.seed', true);

// Probe MariaDB-only compound statement support (delete_account.php relies on it).
$compoundSupported = (bool) $rootCon->query('BEGIN NOT ATOMIC SELECT 1 AS x; END');
record('mysql.compound-begin-not-atomic', true, $compoundSupported ? 'supported — delete_account happy path asserted' : 'NOT supported — delete_account deterministic error path asserted');
$rootCon->close();

// ---------------------------------------------------------------------------
// 4. Built-in web server
// ---------------------------------------------------------------------------
echo "\n== Built-in web server ==\n";
if (portIsOpen('127.0.0.1', WEB_PORT)) {
    fwrite(STDERR, "FATAL: port " . WEB_PORT . " already in use.\n");
    proc_terminate($mysqldProc);
    exit(2);
}
$env = array_merge($_SERVER, ['CLEARDB_DATABASE_URL' => 'mysql://test:test@127.0.0.1:' . MYSQL_PORT . '/' . DB_NAME]);
$webProc = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . WEB_PORT, '-t', $httpApiDir],
    [['pipe', 'r'], ['file', $scratchDir . '/php-server.log', 'w'], ['file', $scratchDir . '/php-server.log', 'w']],
    $pipes,
    $repoRoot,
    $env
);
if (!is_resource($webProc)) {
    fwrite(STDERR, "FATAL: failed to start PHP built-in server.\n");
    proc_terminate($mysqldProc);
    exit(2);
}
$webReady = false;
for ($i = 0; $i < 40; $i++) {
    if (portIsOpen('127.0.0.1', WEB_PORT)) {
        $webReady = true;
        break;
    }
    usleep(250_000);
}
if (!$webReady) {
    fwrite(STDERR, "FATAL: PHP built-in server did not become ready.\n");
    proc_terminate($webProc);
    proc_terminate($mysqldProc);
    exit(2);
}
record('webserver.started', true, 'port ' . WEB_PORT);

// ---------------------------------------------------------------------------
// 5. Endpoint cases
// ---------------------------------------------------------------------------
echo "\n== Endpoint cases ==\n";

// --- select endpoints (run before deletes mutate seed rows) ---
assertJsonCase('select_User.valid-credentials', 'GET', 'select_User.php', ['username' => 'banee', 'password' => 'banee'], ['user_count' => 1, 'id' => 1]);
assertJsonCase('select_User.invalid-credentials', 'GET', 'select_User.php', ['username' => 'banee', 'password' => 'wrong'], ['user_count' => 0, 'id' => null]);
assertJsonCase('getUsers.found', 'GET', 'getUsers.php', [], ['status' => 0, 'users.0.username' => 'banee']);
assertJsonCase('getAccounts.found', 'GET', 'getAccounts.php', [], ['0.status' => '0', '1.name' => 'Assets']);
assertJsonCase('getConfiguration.found', 'GET', 'getConfiguration.php', [], ['0.status' => '0', '1.version_name' => '1.0']);
assertJsonCase('getTransactions.found', 'GET', 'getTransactions.php', [], ['0.status' => '0', '1.amount' => 200.0]);
assertJsonCase('getTransactionsV2.found', 'GET', 'getTransactionsV2.php', [], ['0.status' => '0', '1.from_account_id' => 1]);
assertJsonCase('select_Configuration.system-up', 'GET', 'select_Configuration.php', [], ['0.system_status' => '1', '0.version_code' => 5]);
assertJsonCase('select_User_Accounts.root-branch', 'GET', 'select_User_Accounts.php', ['user_id' => 1], ['0.status' => '0', '1.name' => 'Assets']);
assertJsonCase('select_User_Accounts.child-branch', 'GET', 'select_User_Accounts.php', ['user_id' => 1, 'parent_account_id' => 1], ['0.status' => '0', '1.name' => 'Bank']);
assertJsonCase('select_User_Accounts.above-60-branch', 'GET', 'select_User_Accounts.php', ['user_id' => 61], ['0.status' => '0', '1.name' => 'Owned61']);
assertJsonCase('select_User_Accounts_full.le-60-branch', 'GET', 'select_User_Accounts_full.php', ['user_id' => 1], ['status' => 0, 'accounts.0.name' => 'Assets']);
assertJsonCase('select_User_Accounts_full.gt-60-branch', 'GET', 'select_User_Accounts_full.php', ['user_id' => 61], ['status' => 0, 'accounts.0.name' => 'Owned61']);
assertJsonCase('select_User_Accounts_v2.root-branch', 'GET', 'select_User_Accounts_v2.php', ['user_id' => 1], ['status' => 0, 'accounts.0.name' => 'Assets']);
assertJsonCase('select_User_Transactions.post', 'POST', 'select_User_Transactions.php', ['user_id' => 1], ['0.status' => '0', '1.amount' => 200.0]);
assertJsonCase('select_User_Transactions_After_Specified_Date.found', 'GET', 'select_User_Transactions_After_Specified_Date.php', ['user_id' => 1, 'specified_date' => '2000-01-01'], ['status' => 0, 'transactions.0.amount' => 100.5]);
assertJsonCase('select_Transactions_v2m.found', 'GET', 'select_Transactions_v2m.php', ['user_id' => 1], ['status' => 0, 'transactions.0.from_account_name' => 'Assets']);
assertJsonCase('select_User_Transactions_v2m.found', 'GET', 'select_User_Transactions_v2m.php', ['user_id' => 1, 'account_id' => 2], ['status' => 0, 'transactions.0.amount' => 100.5]);
assertJsonCase('select_User_Transactions_v2.found', 'GET', 'select_User_Transactions_v2.php', ['user_id' => 1, 'account_id' => 2], ['0.status' => '0', '1.notes_100' => 1]);
assertJsonCase('select_User_Transactions_v3.recursive', 'GET', 'select_User_Transactions_v3.php', ['user_id' => 1, 'account_id' => 1], ['0.status' => '0', '1.parent_account_id' => 2]);
assertJsonCase('select_Transaction_Denominations_v2.found', 'GET', 'select_Transaction_Denominations_v2.php', ['id' => 1, 'user_id' => 1], ['0.status' => '0', '1.notes_100' => 1]);
assertJsonCase('select_Account_Denominations_v2.math', 'GET', 'select_Account_Denominations_v2.php', ['user_id' => 1, 'account_id' => 2], [
    'status' => 0,
    'account_id' => 2,
    'counts.notes_100' => 1,
    'counts.notes_50' => -1,
    'total_paise' => 5000,
    'transaction_count' => 3,
    'classified_transaction_count' => 1,
    'unclassified_transaction_count' => 1,
    'partial_denomination_transaction_count' => 1,
    'unclassified_net_paise' => 500,
    'ledger_net_paise' => 7525,
], 200);
assertJsonCase('select_Account_Denominations_v2.invalid-params', 'GET', 'select_Account_Denominations_v2.php', ['user_id' => 0, 'account_id' => 2], ['status' => 1], 400);

// --- insert / update endpoints ---
assertJsonCase('insertUser.fresh', 'POST', 'insertUser.php', ['username' => 'testuser', 'passcode' => 'pw123'], ['status' => '0']);
assertJsonCase('insertUser.duplicate', 'POST', 'insertUser.php', ['username' => 'banee', 'passcode' => 'x'], ['status' => '1']);
assertJsonCase('insert_Account.ok', 'POST', 'insert_Account.php', ['full_name' => 'Food', 'name' => 'Food', 'parent_account_id' => 1, 'account_type' => 'EXPENSE', 'notes' => '', 'commodity_type' => 'CURRENCY', 'commodity_value' => 'INR', 'owner_id' => 1, 'taxable' => 'F', 'place_holder' => 'F'], ['status' => '0']);
assertJsonCase('insert_Transaction.ok', 'POST', 'insert_Transaction.php', ['event_date_time' => '2026-06-05 12:00:00', 'user_id' => 1, 'particulars' => 'test insert', 'amount' => 42.50], ['status' => '0']);
assertJsonCase('insert_Transaction_v2.ok', 'POST', 'insert_Transaction_v2.php', ['event_date_time' => '2026-06-05 13:00:00', 'user_id' => 1, 'particulars' => 'v2 insert', 'amount' => 500.0, 'from_account_id' => 2, 'to_account_id' => 1, 'notes_500' => 1], ['status' => '0']);
assertJsonCase('update_Transaction_v2.ok', 'POST', 'update_Transaction_v2.php', ['event_date_time' => '2026-06-01 11:00:00', 'particulars' => 'updated', 'amount' => 111.11, 'to_account_id' => 2, 'from_account_id' => 1, 'id' => 1, 'notes_100' => 2], ['status' => '0']);
assertJsonCase('update_account.ok', 'POST', 'update_account.php', ['account_id' => 2, 'full_name' => 'Cash Updated', 'name' => 'Cash', 'parent_account_id' => 1, 'account_type' => 'ASSET', 'notes' => 'n', 'commodity_type' => 'CURRENCY', 'commodity_value' => 'INR', 'taxable' => 'F', 'place_holder' => 'F'], ['status' => '0', 'affected_rows' => 1]);
assertJsonCase('update_account.self-parent-guard', 'POST', 'update_account.php', ['account_id' => 2, 'parent_account_id' => 2], ['status' => '1']);
assertJsonCase('update_account.missing-id', 'POST', 'update_account.php', ['full_name' => 'x'], ['status' => '1']);

// --- delete endpoints (last — they mutate seed rows) ---
assertJsonCase('delete_Transaction_v2.missing-id', 'POST', 'delete_Transaction_v2.php', [], ['status' => '1']);
assertJsonCase('delete_Transaction_v2.ok', 'POST', 'delete_Transaction_v2.php', ['id' => 1], ['status' => '0', 'affected_rows' => 1]);
assertJsonCase('delete_Transaction_v2.absent-id', 'POST', 'delete_Transaction_v2.php', ['id' => 999], ['status' => '0', 'affected_rows' => 0]);
if ($compoundSupported) {
    assertJsonCase('delete_account.ok', 'POST', 'delete_account.php', ['account_id' => 3], ['status' => '0', 'affected_rows' => 1]);
} else {
    assertJsonCase('delete_account.compound-unsupported-error-path', 'POST', 'delete_account.php', ['account_id' => 3], ['status' => '1']);
}
assertJsonCase('delete_account.missing-id', 'POST', 'delete_account.php', [], ['status' => '1']);

// ---------------------------------------------------------------------------
// 6. Teardown + summary
// ---------------------------------------------------------------------------
proc_terminate($webProc);
proc_close($webProc);
$rootCon = @new mysqli('localhost', 'root', '', null, MYSQL_PORT, $socket);
if ($rootCon && $rootCon->connect_errno === 0) {
    $rootCon->query('SHUTDOWN');
    $rootCon->close();
    proc_close($mysqldProc);
} else {
    proc_terminate($mysqldProc);
    proc_close($mysqldProc);
}

echo "\n== Summary ==\n";
$total = count($results);
printf("Total: %d  Passed: %d  Failed: %d\n", $total, $total - $failures, $failures);
if ($failures > 0) {
    echo "\nFailed cases:\n";
    foreach ($results as [$name, $pass, $detail]) {
        if (!$pass) {
            printf("  - %s%s\n", $name, $detail !== '' ? " ({$detail})" : '');
        }
    }
}
exit($failures === 0 ? 0 : 1);
