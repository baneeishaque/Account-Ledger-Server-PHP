<?php
/**
 * @param mysqli $con
 * @param string $get_transactions_sql
 * @return void
 */
function executeUserTransactionsSql(mysqli $con, string $get_transactions_sql): void
{
    $get_transactions_result = $con->query($get_transactions_sql);

    $userTransactions = array();

    if (mysqli_num_rows($get_transactions_result) != 0) {

        $status = 0;
        while ($userTransactionRow = mysqli_fetch_assoc($get_transactions_result)) {

            $userTransactions[] = $userTransactionRow;
        }
    } else {

        $status = 1;
    }

    echo json_encode(array("status" => $status, "transactions" => $userTransactions));
}

/**
 * @return string SQL expression yielding a compact cash denomination summary
 *                (e.g. 500×6 C5×1 C2×4 C1×1), empty when no counts are stored.
 *                Built once per request; evaluated while rows are scanned.
 */
function denominationRowDetailSqlExpression(): string
{
    static $denomination_row_detail_sql_expression = null;

    if ($denomination_row_detail_sql_expression === null) {

        $denomination_labels = array(
            "notes_500" => "500",
            "notes_200" => "200",
            "notes_100" => "100",
            "notes_50" => "50",
            "notes_20" => "20",
            "notes_10" => "10",
            "notes_5" => "5",
            "notes_2" => "2",
            "notes_1" => "1",
            "coins_20" => "C20",
            "coins_10" => "C10",
            "coins_5" => "C5",
            "coins_2" => "C2",
            "coins_1" => "C1",
            "coins_0_5" => "C0.5"
        );

        $denomination_row_detail_sql_parts = array();

        foreach ($denomination_labels as $denomination_column => $denomination_label) {

            $denomination_row_detail_sql_parts[] = "IF(`" . $denomination_column . "` IS NULL OR `" . $denomination_column . "` = 0, NULL, CONCAT('" . $denomination_label . "×', `" . $denomination_column . "`))";
        }

        $denomination_row_detail_sql_expression = "CONCAT_WS(' ', " . implode(", ", $denomination_row_detail_sql_parts) . ") AS `row_detail`";
    }

    return $denomination_row_detail_sql_expression;
}
