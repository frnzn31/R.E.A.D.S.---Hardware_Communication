<?php
date_default_timezone_set('Asia/Manila'); 
header('Content-Type: application/json');
require_once __DIR__ . '/dbconnection.php';

// pin this session's NOW() to the same offset PHP is using above,
// so the revert comparison below isn't comparing two different clocks
$conn->query("SET time_zone = '+08:00'");

// Revert back the turn_off_exit to NULL when the time is done
$Revertquery = "UPDATE system_tbl SET turn_off_exit = NULL WHERE turn_off_exit IS NOT NULL AND turn_off_exit <= NOW()";
$conn->query($Revertquery);

// Asks for sound_preference
$Result = $conn->query("SELECT turn_off_exit, sound_preference FROM system_tbl LIMIT 1");
$Row = $Result ? $Result->fetch_assoc() : null;

// after the revert check above, a non-null value here means a still-future turn off time
$Restricted = ($Row && $Row['turn_off_exit'] !== null);

// ---------------------------------------------------------------------
// SOUND PREFERENCE (new)
// system_tbl.sound_preference is json text saved by settings_update_sound.php:
//   {"unauthorized_exit":1,"invalid_entry":2}
// STEP 1: start with the default sounds
// STEP 2: swap in the saved sounds, but ONLY if the saved text is good
// STEP 3: send both ids to the esp32 as plain numbers
// ---------------------------------------------------------------------
$Exitsound = 1;   // default sound id for an Unauthorized Exit
$Entrysound = 2;  // default sound id for an Invalid Entry

// if the column is empty or the text is broken, json_decode gives back null and the defaults stay
$Soundsaved = json_decode($Row['sound_preference'] ?? '', true);

if (is_array($Soundsaved)) {
    $Gotexit = (int) ($Soundsaved['unauthorized_exit'] ?? 0);
    $Gotentry = (int) ($Soundsaved['invalid_entry'] ?? 0);

    // basic security: the esp32 only knows sounds 1 to 3, so never send anything else
    if ($Gotexit >= 1 && $Gotexit <= 3) {
        $Exitsound = $Gotexit;
    }
    if ($Gotentry >= 1 && $Gotentry <= 3) {
        $Entrysound = $Gotentry;
    }
}

echo json_encode([
    'restricted'       => $Restricted,
    'turn_off_exit'    => $Row ? $Row['turn_off_exit'] : null,
    // sound id (1-3) to play for each alert type. kept as numbers, not text, so the esp32 can read them
    'sound_preference' => [
        'unauthorized_exit' => $Exitsound,
        'invalid_entry'     => $Entrysound
    ]
]);

$conn->close();
?>