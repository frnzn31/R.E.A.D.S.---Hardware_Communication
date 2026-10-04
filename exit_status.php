<?php
// exit_status.php
// tiny endpoint the esp32 polls every so often to find out if the exit
// gate should be disabled right now. also does the auto-revert: if the
// saved turn_off_exit time has already passed, it gets cleared here.
//
// NEW: the reply also carries "sound_preference" = the librarian's chosen
// buzzer sound id (1-3) for an Unauthorized Exit and for an Invalid Entry,
// so the esp32 knows which buzzer pattern to play for each alert type.
// example reply:
// {"restricted":false,"turn_off_exit":null,"sound_preference":{"unauthorized_exit":1,"invalid_entry":2}}

header('Content-Type: application/json');
include 'dbconnection.php';

// AUTO-REVERT: if the switch-back-on time already passed, clear it back
// to NULL so the gate resumes on its own without anyone touching settings.php
$Revertquery = "UPDATE system_tbl SET turn_off_exit = NULL WHERE turn_off_exit IS NOT NULL AND turn_off_exit <= NOW()";
$conn->query($Revertquery);

// NEW: also ask for sound_preference (the column added by settings_sound_preference.sql)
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