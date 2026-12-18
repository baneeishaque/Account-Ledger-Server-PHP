# select_Account_Denominations_v2.php — Wallet Denomination Aggregation Endpoint

**Endpoint:** `GET http_API/select_Account_Denominations_v2.php`
**Commit:** `c872819f2af7bd9e82646a3cb3efaffa5fd485a8`
**Response format:** `application/json; charset=utf-8`

---

## Purpose

Aggregates the current cash denominations held by a single wallet account. The
endpoint reads the account's own `transactionsv2` rows (both directions), sums
the fifteen denomination counters with the correct signed direction, and
returns a reconciliation-aware breakdown.

## Request

| Parameter  | Type   | Required | Min | Description                          |
| ---------- | ------ | -------- | --- | ------------------------------------ |
| `user_id`  | int    | yes      | 1   | ID of the user who owns the account  |
| `account_id` | int   | yes      | 1   | ID of the wallet account to summarize |

Both parameters are read from the query string and validated with
`FILTER_VALIDATE_INT` using `min_range = 1`. Either missing, non-numeric, or
non-positive value produces a `400` response.

## Response — Success (`200`)

```json
{
  "status": 0,
  "account_id": 42,
  "counts": {
    "notes_500": 3, "notes_200": 5, "notes_100": 12, "notes_50": 2,
    "notes_20": 7, "notes_10": 9, "notes_5": 4, "notes_2": 6,
    "notes_1": 11, "coins_20": 3, "coins_10": 5, "coins_5": 8,
    "coins_2": 2, "coins_1": 4, "coins_0_5": 1
  },
  "total_paise": 243850,
  "transaction_count": 9,
  "classified_transaction_count": 7,
  "unclassified_transaction_count": 1,
  "partial_denomination_transaction_count": 1,
  "unclassified_net_paise": 12500,
  "ledger_net_paise": 231350
}
```

| Field                              | Type    | Description                                                        |
| ---------------------------------- | ------- | ------------------------------------------------------------------ |
| `status`                           | int     | `0` for success, `1` for error.                                    |
| `account_id`                       | int     | Echoes the validated request parameter.                           |
| `counts`                           | object  | Signed sum of each denomination counter (notes and coins).        |
| `total_paise`                      | int     | Sum of `counts[key] * paise_value[key]` — the denomination total. |
| `transaction_count`                | int     | Total rows scanned for the account.                               |
| `classified_transaction_count`     | int     | Rows where all 15 denomination fields were present.               |
| `unclassified_transaction_count`   | int     | Rows where every denomination field was `NULL`.                   |
| `partial_denomination_transaction_count` | int  | Rows with between 1 and 14 non-null denomination fields.           |
| `unclassified_net_paise`           | int     | Signed paise total of unclassified rows.                          |
| `ledger_net_paise`                 | int     | Signed paise total of every row (the ledger net).                 |

## Response — Error

| HTTP | Body                                                            | Trigger                                                        |
| ---- | --------------------------------------------------------------- | -------------------------------------------------------------- |
| 400  | `{"status":1,"error":"Invalid or missing user_id or account_id"}` | A parameter is missing, non-numeric, or ≤ 0.                   |
| 500  | `{"status":1,"error":"Unable to retrieve account denominations"}` | Connection unset, SQL prepare/bind/execute/bind_result failure, or DB error. |

All server-side diagnostic detail (raw MySQL errors, statement errors) is
written to the PHP error log only — never to the client.

## Deep Technical Breakdown Table

| Line(s) | Logic                                                                 | Pedagogical Rationale                                                                                     |
| ------- | --------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| 3       | `mysqli_report(MYSQLI_REPORT_OFF)`                                    | Suppresses default MySQLi error reporting so the endpoint controls its own error surface.                |
| 9-14    | `respondWithError()` helper                                           | Centralizes HTTP status + JSON error shape. `exit` guarantees no further output leaks after an error.    |
| 16-19   | Guard: `!($con instanceof mysqli)`                                   | Fails closed if `config.php` did not produce a usable connection.                                        |
| 21-27   | Validate `user_id` / `account_id` with `FILTER_VALIDATE_INT`, `min_range: 1` | Rejects `0`, negatives, and non-integers before they reach the query.                                   |
| 32      | SQL selects 18 columns from `transactionsv2`                         | Selects only the columns needed — no `*` — reducing payload and ambiguity.                               |
| 32      | `WHERE inserter_id = ? AND (from_account_id = ? OR to_account_id = ?)` | Scoped to the inserting user and the exact account, in either direction.                                 |
| 34-54   | Prepare / bind_param / execute with per-step failure handling         | Each MySQLi step is checked; on failure the statement is closed and a generic 500 is returned.           |
| 56-70   | Initialize 15 result variables to `null`                              | `bind_result` requires typed variables; pre-initializing lets the `null`-check logic distinguish "no data" from "0". |
| 72-77   | `bind_result` with failure handling                                    | Binds the 18 selected columns into the pre-initialized variables.                                        |
| 79-80   | `$countKeys` and `$paiseValues` arrays                                | Parallel arrays keep the denomination key ↔ paise value mapping in one place, avoiding magic numbers.   |
| 81       | `$counts = array_fill_keys($countKeys, 0)`                            | Guarantees every key exists in the output even if no rows were scanned.                                  |
| 83-88   | Initialize aggregate counters to `0`                                  | Safe defaults for the `while` loop accumulation.                                                         |
| 90-139   | `while ($stmt->fetch())` row loop                                     | See breakdown below.                                                                                     |
| 141     | `$stmt->close()`                                                      | Explicitly release the prepared statement after the loop.                                                |
| 143-148  | Compute `total_paise`                                                  | Weighted sum: `Σ counts[key] * paiseValues[key]`.                                                         |
| 150-161  | `echo json_encode(...)`                                               | Emits the final payload with `status: 0`.                                                                |

### Row-Loop Breakdown (lines 90–139)

| Line(s) | Logic                                                                 | Pedagogical Rationale                                                                                         |
| ------- | --------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| 92-93   | Cast bound columns to `int`                                            | `bind_result` returns strings; casting gives deterministic integer arithmetic.                               |
| 95-103  | Derive `$sign` from direction                                          | A row where the account is the receiver contributes `+1`; where it is the sender contributes `-1`. Self-referential rows (both sides equal) get `0` — they net out. |
| 105     | `$rowPaise = $sign * (int) round(((float) $amount) * 100)`            | Converts the decimal amount to integer paise with the account's sign, rounding to avoid float drift.         |
| 106-107 | Bump `transactionCount` and accumulate `ledgerNetPaise`                | Every row counts as a transaction regardless of denomination completeness.                                    |
| 109-118 | Count non-null denomination fields                                    | Determines whether the row carries any denomination data at all.                                              |
| 120-125 | `nonNullCount === 0` → unclassified                                   | A row with zero denomination data is unclassified; its paise still contributes to `unclassified_net_paise`.   |
| 127-133 | `nonNullCount < 15` → partial, else classified                         | Full classification requires all 15 fields; anything fewer is partial.                                        |
| 135-138 | Accumulate signed counts per key                                       | Applies `$sign` so outgoing rows subtract from the wallet's denomination totals.                             |

## Architectural Decision Matrix

| Decision                                     | Choice                          | Why                                                                                                           | Pros                                                                                                  | Cons                                                                                                     |
| -------------------------------------------- | ------------------------------- | ------------------------------------------------------------------------------------------------------------- |----------------------------------------------------------------------------------------------------- |--------------------------------------------------------------------------------------------------------- |
| Amount representation                        | Integer paise, not float        | Float arithmetic drifts; paise is the smallest currency unit and stays exact in JSON.                         | Exact, deterministic totals; easy to compare against ledger net.                                     | Requires conversion at the API boundary (`amount * 100`).                                              |
| Direction sign                               | `+1` / `-1` / `0` per row      | A wallet both sends and receives; signs let the aggregation net to the account's true position.               | Single-pass aggregation; `ledger_net_paise` and `total_paise` divergence becomes a visible signal.  | Self-referential rows silently net to zero — must be aware when interpreting counts.                     |
| Error surface                                | Generic client messages         | The endpoint never leaks schema, table, or driver detail to the caller.                                        | Safe for clients; diagnostic detail stays in `error_log`.                                            | Operators lose client-visible detail and must read logs to diagnose.                                     |
| Classification                               | 15-field completeness          | A row is "classified" only when every denomination counter is present; anything fewer is partial.             | Prevents silent under-counting; `partial_denomination_transaction_count` surfaces data-quality issues. | A single missing field demotes a row from classified to partial even if the missing field is zero-like.  |
| Scope                                        | `inserter_id` + exact account  | Enforces row-level multi-tenancy at the SQL level rather than in application code.                             | Defense in depth; the query cannot leak another user's rows.                                         | Requires the caller to supply both `user_id` and `account_id`.                                           |

## Common Use Cases

1. **Cash passbook view** — render the 15 denomination rows, grouped subtotals,
   and a total for a CASH account.
2. **Reconciliation check** — compare `total_paise` (denomination total) against
   `ledger_net_paise` (signed transaction net). A mismatch flags missing or
   misclassified rows.
3. **Data-quality audit** — `unclassified_transaction_count`,
   `partial_denomination_transaction_count`, and `unclassified_net_paise`
   reveal rows whose denomination counters were not recorded.

## Edge Cases

| Edge case                             | Behavior                                                                         |
| ------------------------------------- | -------------------------------------------------------------------------------- |
| No rows for the account               | All counters are `0`, `total_paise` is `0`, `transaction_count` is `0`.          |
| `user_id` or `account_id` is `0`      | Rejected with `400` (`min_range: 1`).                                           |
| Non-numeric parameter                 | Rejected with `400` (`FILTER_VALIDATE_INT` fails).                               |
| Row with amount `0`                   | Contributes `0` paise; still counted as a transaction.                           |
| Row where both sides equal the account| `$sign = 0`; nets to zero — counted as a transaction but adds no paise.         |
| Negative denomination counts in data  | Signed accumulation preserves negatives; clients may warn (see Recommended Enhancements). |
| DB connection lost                     | `500` with generic message; detail logged.                                       |

## Recommended Enhancements

- **Negative-count guard:** the aggregation currently preserves negative
  counts from malformed rows. A server-side validation pass could reject or
  quarantine rows whose denomination counters are negative, surfacing them in
  a separate field instead of folding them into the totals.
- **Partial-row materialization:** partial rows are counted but their
  denominations are still folded into `counts`. Exposing a separate
  `partial_denomination_counts` object would let callers show partial data
  distinctly from fully-classified data.
- **Cursor/pagination:** the endpoint returns all matching rows in one call.
  For accounts with very long histories, a cursor-based pagination would bound
  memory and response size.
- **Cache layer:** denomination totals are derived from raw rows and do not
  change unless new transactions are inserted. A short-TTL cache keyed on
  `(user_id, account_id)` would reduce repeated full scans.