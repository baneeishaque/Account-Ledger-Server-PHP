<?php
/**
 * Created by PhpStorm.
 * User: Srf
 * Date: 08-01-2019
 * Time: 13:00
 */

include_once 'config.php';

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

$user_id = filter_input(INPUT_GET, 'user_id');
$account_id = filter_input(INPUT_GET, 'account_id');

$empty_array = array();

function recursive_select_user_transactions($local_account_id)
{
    $get_accounts_sql = "SELECT `account_id` FROM `accounts` WHERE `parent_account_id`='$local_account_id' ORDER BY `account_id`";

    $get_accounts_sql_result = $GLOBALS['con']->query($get_accounts_sql);

    if (mysqli_num_rows($get_accounts_sql_result) != 0) {

        while ($get_accounts_sql_result_row = mysqli_fetch_assoc($get_accounts_sql_result)) {

            recursive_select_user_transactions($get_accounts_sql_result_row['account_id']);
        }
    }

    $get_transactions_sql = "SELECT `id`,`event_date_time`, `particulars`, `amount`, `insertion_date_time`,(SELECT name FROM accounts WHERE accounts.account_id=from_account_id) AS `from_account_name`,(SELECT full_name FROM accounts WHERE accounts.account_id=from_account_id) AS `from_account_full_name`,`from_account_id`,(SELECT name FROM accounts WHERE accounts.account_id=to_account_id) AS `to_account_name`,(SELECT full_name FROM accounts WHERE accounts.account_id=to_account_id) AS `to_account_full_name`,`to_account_id`,`notes_500`, `notes_200`, `notes_100`, `notes_50`, `notes_20`, `notes_10`, `notes_5`, `notes_2`, `notes_1`, `coins_20`, `coins_10`, `coins_5`, `coins_2`, `coins_1`, `coins_0_5` FROM `transactionsv2` WHERE `inserter_id`='" . $GLOBALS['user_id'] . "' AND (`from_account_id`='$local_account_id' OR `to_account_id`='$local_account_id') ORDER BY `transactionsv2`.`event_date_time`";

    $get_transactions_sql_result = $GLOBALS['con']->query($get_transactions_sql);

    if (mysqli_num_rows($get_transactions_sql_result) != 0) {

        while ($get_transactions_sql_result_row = mysqli_fetch_assoc($get_transactions_sql_result)) {
            $get_transactions_sql_result_row['parent_account_id'] = $local_account_id;
            $GLOBALS['empty_array'][] = appendDenominationRowDetail($get_transactions_sql_result_row);
        }
    }
}

recursive_select_user_transactions($account_id);
// var_dump($empty_array);
// array_unshift($empty_array,array("status"=>"0"));
// var_dump($empty_array);
if(empty($empty_array))
{
	array_unshift($empty_array,array("status"=>"2"));
	echo json_encode($empty_array);
}
else
{
	array_unshift($empty_array,array("status"=>"0"));
	echo json_encode($empty_array);
}