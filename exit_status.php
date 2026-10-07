<?php
date_default_timezone_set('Asia/Manila');   
header('Content-Type: application/json');
require_once __DIR__ . '/assets/dbconnection.php';

$conn->query("SET time_zone = '+08:00'");

// Read the restriction and evaluate its expiry without writing to the database
// on every status poll. An expired timestamp is returned as NULL to the reader.
$Result = $conn->query("
    SELECT
        turn_off_exit,
        sound_preference,
        (turn_off_exit IS NOT NULL AND turn_off_exit > NOW()) AS restricted
    FROM system_tbl
    LIMIT 1
");
$Row = $Result ? $Result->fetch_assoc() : null;
if (!$Row) {
    // A missing/unreadable system row cannot safely be interpreted as an open gate.
    http_response_code(503);
    echo json_encode([
        'type' => 'communication',
        'result' => 'Failed',
        'message' => 'Exit status is unavailable.'
    ]);
    $conn->close();
    exit;
}

$Restricted = (int) ($Row['restricted'] ?? 0) === 1;
$Turnoffexit = $Restricted ? $Row['turn_off_exit'] : null;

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

// The ESP32 uses this as the delivery-fault recovery check. A server that
// cannot reach the event ledger must not tell the reader to resume retries.
$Eventdeliveryready = false;
try {
    $Enginecheck = $conn->query("
        SELECT TABLE_NAME, ENGINE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME IN ('attendance_tbl', 'security_tbl', 'rfid_event_deduplication_tbl')
    ");
    if ($Enginecheck !== false) {
        $Engines = [];
        while ($Engine = $Enginecheck->fetch_assoc()) {
            $Engines[$Engine['TABLE_NAME']] = strtoupper($Engine['ENGINE'] ?? '');
        }
        $Enginecheck->free();
        $Eventdeliveryready = isset($Engines['attendance_tbl'], $Engines['security_tbl'], $Engines['rfid_event_deduplication_tbl']) &&
            $Engines['attendance_tbl'] === 'INNODB' &&
            $Engines['security_tbl'] === 'INNODB' &&
            $Engines['rfid_event_deduplication_tbl'] === 'INNODB';
    }
} catch (Throwable $Exception) {
    $Eventdeliveryready = false;
}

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
    'restricted'       => (bool) $Restricted,
    'event_delivery_ready' => $Eventdeliveryready,
    'turn_off_exit'    => $Turnoffexit,
    // sound id (1-3) to play for each alert type. kept as numbers, not text, so the esp32 can read them
    'sound_preference' => [
        'unauthorized_exit' => $Exitsound,
        'invalid_entry'     => $Entrysound
    ]
]);

$conn->close();
?>
