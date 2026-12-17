<?php
header('X-Robots-Tag: noindex');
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

// Record hardware heartbeats before any other status query so this timestamp
// reflects the request reaching the API, not the time spent reading status.
$Hardwareheartbeatrequested = ($_SERVER['HTTP_X_HARDWARE_HEARTBEAT'] ?? '') === 'R200';
if ($Hardwareheartbeatrequested) {
    try {
        if (!$conn->query("UPDATE system_tbl SET exit_last_request = NOW()")) {
            throw new RuntimeException('Could not save the hardware heartbeat.');
        }
    } catch (Throwable $Exception) {
        http_response_code(503);
        echo json_encode([
            'type' => 'communication',
            'result' => 'Failed',
            'message' => 'Exit status heartbeat could not be saved.'
        ]);
        $conn->close();
        exit;
    }
}

// Read the restriction and evaluate its expiry without writing to the database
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

    // basic security: the esp32 supports sound IDs 1 to 6, so never send anything else
    if ($Gotexit >= 1 && $Gotexit <= 6) {
        $Exitsound = $Gotexit;
    }
    if ($Gotentry >= 1 && $Gotentry <= 6) {
        $Entrysound = $Gotentry;
    }
}

echo json_encode([
    'restricted'       => (bool) $Restricted,
    'event_delivery_ready' => $Eventdeliveryready,
    'turn_off_exit'    => $Turnoffexit,
    'sound_preference' => [
        'unauthorized_exit' => $Exitsound,
        'invalid_entry'     => $Entrysound
    ]
]);

$conn->close();
?>
