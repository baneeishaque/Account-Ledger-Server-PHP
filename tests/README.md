# Test Suite

Full-coverage regression suite for the `http_API/` PHP endpoints.

## What it covers

1. **Runtime gate** — PHP ≥ 8.0.12 and required extensions (`mysqli`, `json`;
   `gettext` is warn-only since no endpoint uses it).
2. **Syntax lint** — `php -l` on all 28 `http_API/*.php` files.
3. **Functional endpoint tests** — 37 cases across all 26 endpoints, including
   validation-error paths, branch coverage (`user_id > 60` vs `<= 60`), the
   self-parent guard, and exact denomination-arithmetic assertions.

## How it runs

`tests/run.php` is fully self-contained:

- Boots an **ephemeral MySQL** instance (isolated datadir under `scratch/test-mysql/`,
  port 3306 bound to 127.0.0.1, dedicated `test` user, fresh schema + seed per run).
  Nothing outside `scratch/` is touched; the system MySQL service is never started
  or modified (the runner aborts if port 3306 is already occupied).
- Serves `http_API/` via PHP's built-in web server with `CLEARDB_DATABASE_URL`
  pointing at the ephemeral instance, so `filter_input()` and the real request
  lifecycle are exercised exactly as in production.
- Shuts everything down afterwards.

## Requirements

- PHP CLI (the mise-managed static build works: `mise exec -- php tests/run.php`)
- `mysqld` on PATH or via `MYSQLD_BIN` env var (Homebrew `mysql` formula is detected)

## Usage

```bash
php tests/run.php
```

Exit code `0` = all cases passed.

## Known limitation

`delete_account.php` uses the MariaDB-only `BEGIN NOT ATOMIC` compound statement.
The suite probes support at runtime: on MariaDB the happy path is asserted; on
MySQL the deterministic error path (`status: 1`) is asserted instead.
