<?php

include_once 'config.php';

$id = filter_input(INPUT_GET, 'id');
$user_id = filter_input(INPUT_GET, 'user_id');

$denomination_sql = "SELECT `notes_500`, `notes_200`, `notes_100`, `notes_50`, `notes_20`, `notes_10`, `notes_5`, `notes_2`, `notes_1`, `coins_20`, `coins_10`, `coins_5`, `coins_2`, `coins_1`, `coins_0_5` FROM `transactionsv2` WHERE `id`='$id' AND `inserter_id`='$user_id'";
$denomination_result = $con->query($denomination_sql);

$emptyarray = array();

if (mysqli_num_rows($denomination_result) != 0) {

    array_push($emptyarray, array("status" => "0"));

    while ($denomination_row = mysqli_fetch_assoc($denomination_result)) {

        $emptyarray[] = $denomination_row;
    }
} else {

    array_push($emptyarray, array("status" => "2"));
}

echo json_encode($emptyarray);
