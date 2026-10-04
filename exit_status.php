<?php
// exit_status.php
// tiny endpoint the esp32 polls every so often to find out if the exit
// gate should be disabled right now. also does the auto-revert: if the
// saved turn_off_exit time has already passed, it gets cleared here.

header('Content-Type: application/json');
include 'dbconnection.php';

// AUTO-REVERT: if the switch-back-on time already passed, clear it back
// to NULL so the gate resumes on its own without anyone touching settings.php
$Revertquery = "UPDATE system_tbl SET turn_off_exit = NULL WHERE turn_off_exit IS NOT NULL AND turn_off_exit <= NOW()";
$conn->query($Revertquery);

$Result = $conn->query("SELECT turn_off_exit FROM system_tbl LIMIT 1");
$Row = $Result ? $Result->fetch_assoc() : null;

// after the revert check above, a non-null value here means a still-future turn off time
$Restricted = ($Row && $Row['turn_off_exit'] !== null);

echo json_encode([
    'restricted'    => $Restricted,
    'turn_off_exit' => $Row ? $Row['turn_off_exit'] : null
]);

$conn->close();
?>