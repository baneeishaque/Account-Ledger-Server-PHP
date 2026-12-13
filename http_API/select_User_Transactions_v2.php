<?php

include_once 'config.php';
include_once 'common_functions.php';

$user_id = filter_input(INPUT_GET, 'user_id');
$account_id = filter_input(INPUT_GET, 'account_id');

$status_sql = "SELECT `id`,`event_date_time`, `particulars`, `amount`, `insertion_date_time`,(SELECT name FROM accounts WHERE accounts.account_id=from_account_id) AS `from_account_name`,(SELECT full_name FROM accounts WHERE accounts.account_id=from_account_id) AS `from_account_full_name`,`from_account_id`,(SELECT name FROM accounts WHERE accounts.account_id=to_account_id) AS `to_account_name`,(SELECT full_name FROM accounts WHERE accounts.account_id=to_account_id) AS `to_account_full_name`,`to_account_id`,`notes_500`, `notes_200`, `notes_100`, `notes_50`, `notes_20`, `notes_10`, `notes_5`, `notes_2`, `notes_1`, `coins_20`, `coins_10`, `coins_5`, `coins_2`, `coins_1`, `coins_0_5`, " . denominationRowDetailSqlExpression() . " FROM `transactionsv2` WHERE `inserter_id`='$user_id' AND (`from_account_id`='$account_id' OR `to_account_id`='$account_id') ORDER BY `transactionsv2`.`event_date_time`";
$status_result = $con->query($status_sql);

$emptyarray = array();

if (mysqli_num_rows($status_result) != 0) {

    array_push($emptyarray, array("status" => "0"));

    while ($status_row = mysqli_fetch_assoc($status_result)) {

        $emptyarray[] = $status_row;
    }
} else {

    array_push($emptyarray, array("status" => "2"));
}

echo json_encode($emptyarray);
