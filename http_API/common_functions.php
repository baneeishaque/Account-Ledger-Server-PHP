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

function appendDenominationRowDetail(array $transaction_row): array
{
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

    $row_detail_parts = array();

    foreach ($denomination_labels as $denomination_column => $denomination_label) {

        if (isset($transaction_row[$denomination_column]) && !is_null($transaction_row[$denomination_column]) && $transaction_row[$denomination_column] != 0) {

            $row_detail_parts[] = $denomination_label . "×" . intval($transaction_row[$denomination_column]);
        }
    }

    $transaction_row["row_detail"] = implode(" ", $row_detail_parts);

    return $transaction_row;
}
