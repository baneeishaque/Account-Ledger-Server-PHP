<?php

mysqli_report(MYSQLI_REPORT_OFF);

include_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

function respondWithError(int $httpStatus, string $message): void
{
    http_response_code($httpStatus);
    echo json_encode(["status" => 1, "error" => $message]);
    exit;
}

if (!($con instanceof mysqli)) {

    respondWithError(500, "Unable to retrieve account denominations");
}

$user_id = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
$account_id = filter_input(INPUT_GET, 'account_id', FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);

if ($user_id === false || $user_id === null || $account_id === false || $account_id === null) {

    respondWithError(400, "Invalid or missing user_id or account_id");
}

$userId = (int) $user_id;
$accountId = (int) $account_id;

$sql = "SELECT `from_account_id`, `to_account_id`, `amount`, `notes_500`, `notes_200`, `notes_100`, `notes_50`, `notes_20`, `notes_10`, `notes_5`, `notes_2`, `notes_1`, `coins_20`, `coins_10`, `coins_5`, `coins_2`, `coins_1`, `coins_0_5` FROM `transactionsv2` WHERE `inserter_id` = ? AND (`from_account_id` = ? OR `to_account_id` = ?)";

$stmt = $con->prepare($sql);

if ($stmt === false) {

    error_log("select_Account_Denominations_v2 prepare failed: " . $con->error);
    respondWithError(500, "Unable to retrieve account denominations");
}

if (!$stmt->bind_param("iii", $userId, $accountId, $accountId)) {

    error_log("select_Account_Denominations_v2 bind_param failed: " . $stmt->error);
    $stmt->close();
    respondWithError(500, "Unable to retrieve account denominations");
}

if (!$stmt->execute()) {

    error_log("select_Account_Denominations_v2 execute failed: " . $stmt->error);
    $stmt->close();
    respondWithError(500, "Unable to retrieve account denominations");
}

$notes500 = null;
$notes200 = null;
$notes100 = null;
$notes50 = null;
$notes20 = null;
$notes10 = null;
$notes5 = null;
$notes2 = null;
$notes1 = null;
$coins20 = null;
$coins10 = null;
$coins5 = null;
$coins2 = null;
$coins1 = null;
$coins05 = null;

if (!$stmt->bind_result($fromAccountId, $toAccountId, $amount, $notes500, $notes200, $notes100, $notes50, $notes20, $notes10, $notes5, $notes2, $notes1, $coins20, $coins10, $coins5, $coins2, $coins1, $coins05)) {

    error_log("select_Account_Denominations_v2 bind_result failed: " . $stmt->error);
    $stmt->close();
    respondWithError(500, "Unable to retrieve account denominations");
}

$countKeys = ["notes_500", "notes_200", "notes_100", "notes_50", "notes_20", "notes_10", "notes_5", "notes_2", "notes_1", "coins_20", "coins_10", "coins_5", "coins_2", "coins_1", "coins_0_5"];
$paiseValues = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 2000, 1000, 500, 200, 100, 50];
$counts = array_fill_keys($countKeys, 0);

$transactionCount = 0;
$classifiedTransactionCount = 0;
$unclassifiedTransactionCount = 0;
$partialDenominationTransactionCount = 0;
$unclassifiedNetPaise = 0;
$ledgerNetPaise = 0;

while ($stmt->fetch()) {

    $fromAccount = (int) $fromAccountId;
    $toAccount = (int) $toAccountId;

    $sign = 0;

    if ($toAccount === $accountId && $fromAccount !== $accountId) {

        $sign = 1;
    } elseif ($fromAccount === $accountId && $toAccount !== $accountId) {

        $sign = -1;
    }

    $rowPaise = $sign * (int) round(((float) $amount) * 100);
    $transactionCount++;
    $ledgerNetPaise += $rowPaise;

    $rowCounts = [$notes500, $notes200, $notes100, $notes50, $notes20, $notes10, $notes5, $notes2, $notes1, $coins20, $coins10, $coins5, $coins2, $coins1, $coins05];
    $nonNullCount = 0;

    foreach ($rowCounts as $value) {

        if ($value !== null) {

            $nonNullCount++;
        }
    }

    if ($nonNullCount === 0) {

        $unclassifiedTransactionCount++;
        $unclassifiedNetPaise += $rowPaise;
        continue;
    }

    if ($nonNullCount < 15) {

        $partialDenominationTransactionCount++;
    } else {

        $classifiedTransactionCount++;
    }

    foreach ($countKeys as $index => $key) {

        $counts[$key] += $sign * (int) ($rowCounts[$index] ?? 0);
    }
}

$stmt->close();

$totalPaise = 0;

foreach ($countKeys as $index => $key) {

    $totalPaise += $counts[$key] * $paiseValues[$index];
}

echo json_encode([
    "status" => 0,
    "account_id" => $accountId,
    "counts" => $counts,
    "total_paise" => $totalPaise,
    "transaction_count" => $transactionCount,
    "classified_transaction_count" => $classifiedTransactionCount,
    "unclassified_transaction_count" => $unclassifiedTransactionCount,
    "partial_denomination_transaction_count" => $partialDenominationTransactionCount,
    "unclassified_net_paise" => $unclassifiedNetPaise,
    "ledger_net_paise" => $ledgerNetPaise,
]);
