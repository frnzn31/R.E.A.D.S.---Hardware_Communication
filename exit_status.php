<?php
// Allow the library settings page to read this status from its own browser origin.
// Keep this list restricted to the site's known HTTPS origins.
$Allowedorigins = [
    'https://cvsugeneraltriaslibrary.com',
    'https://www.cvsugeneraltriaslibrary.com'
];
$Requestorigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($Requestorigin, $Allowedorigins, true)) {
    header('Access-Control-Allow-Origin: ' . $Requestorigin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 600');
header('Content-Type: application/json');

// Finish browser preflight requests before opening a database connection.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/assets/dbconnection.php';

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

if (!$Restricted && $Row['turn_off_exit'] !== null) {
    $conn->query("
        UPDATE system_tbl
        SET turn_off_exit = NULL
        WHERE turn_off_exit IS NOT NULL
          AND turn_off_exit <= NOW()
    ");
    $Turnoffexit = null;
}

$Exitsound = 1;   
$Entrysound = 2;  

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
