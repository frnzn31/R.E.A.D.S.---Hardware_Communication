<?php
// exit_rfid.php
// One rfid reader at the exit gate scans either a person (student/employee)
// or a book. This script FIRST checks rfid_tbl to find out which kind of
// tag it is, then runs ONLY the matching check, and sends back ONE
// response with a "type" field so the esp32 knows how to read it.

header('Content-Type: application/json');
$ProcessingstartNs = function_exists('hrtime') ? hrtime(true) : null;
$EventId = null;
$EventTransactionActive = false;
$Rfidid = '';
$ScanTickMs = null;
const SECURITY_TAG_COOLDOWN_MS = 20000;
const OFFENDER_WINDOW_HALF_MS = 1500;
const MAX_OFFENDER_CANDIDATES = 64;
require_once __DIR__ . '/assets/dbconnection.php';

// Keep database exceptions fail-closed and return a transport-style response
// so the ESP32 retries the same event instead of treating it as authorization.
set_exception_handler(function (Throwable $Exception): void {
    global $EventId;
    Rollbackeventtransaction();
    error_log(sprintf(
        '[exit_rfid.php] event=%s %s: %s at %s:%d',
        $EventId ?? 'unassigned',
        get_class($Exception),
        $Exception->getMessage(),
        basename($Exception->getFile()),
        $Exception->getLine()
    ));
    http_response_code(503);
    $Payload = [
        'type' => 'communication',
        'result' => 'Failed',
        'message' => 'Event processing is temporarily unavailable.'
    ];
    if ($EventId !== null) {
        $Payload['event_id'] = $EventId;
    }
    $Payload['php_db_us'] = Processingtimeus();
    echo json_encode($Payload);
});

function Processingtimeus(): ?int {
    global $ProcessingstartNs;
    if ($ProcessingstartNs !== null && function_exists('hrtime')) {
        $ElapsedNs = hrtime(true) - $ProcessingstartNs;
        if ($ElapsedNs >= 0) {
            return (int)($ElapsedNs / 1000);
        }
    }
    return null;
}

function Rollbackeventtransaction(): void {
    global $conn, $EventTransactionActive;
    if (!$EventTransactionActive) {
        return;
    }
    try {
        $conn->rollback();
    } catch (Throwable $Exception) {
        // The database connection may already have been lost.
    }
    $EventTransactionActive = false;
}

// Serialize security-alert decisions for the same RFID while the event
// transaction is open, then find the last committed alert result in the
// deduplication ledger. The response flag avoids relying on security_tbl's
// display timestamps to identify cooldown events.
function Findsecurityalertcooldownremaining(mysqli $conn, string $Rfidid): int {
    $Lockstmt = $conn->prepare("SELECT rfid_id FROM rfid_tbl WHERE rfid_id = ? FOR UPDATE");
    $Lockstmt->bind_param('s', $Rfidid);
    $Lockstmt->execute();
    $Tagrow = $Lockstmt->get_result()->fetch_assoc();
    $Lockstmt->close();

    if (!$Tagrow) {
        throw new RuntimeException('Could not lock the RFID record for the alert cooldown check.');
    }

    $Cooldownquery = "
        SELECT GREATEST(
                   0,
                   " . SECURITY_TAG_COOLDOWN_MS . " - FLOOR(
                       TIMESTAMPDIFF(MICROSECOND, completed_at, NOW()) / 1000
                   )
               ) AS cooldown_remaining_ms
        FROM rfid_event_deduplication_tbl
        WHERE rfid_id IN (?, ?)
          AND completed_at IS NOT NULL
          AND completed_at >= NOW() - INTERVAL 20 SECOND
          AND completed_at <= NOW()
          AND LOCATE('\"security_alert_stored\":true', response_json) > 0
        ORDER BY completed_at DESC
        LIMIT 1
        FOR UPDATE
    ";
    $Cooldownstmt = $conn->prepare($Cooldownquery);
    $RfididLower = strtolower($Rfidid);
    $Cooldownstmt->bind_param('ss', $Rfidid, $RfididLower);
    $Cooldownstmt->execute();
    $Cooldownrow = $Cooldownstmt->get_result()->fetch_assoc();
    $Cooldownstmt->close();

    return $Cooldownrow ? max(0, min(SECURITY_TAG_COOLDOWN_MS, (int)$Cooldownrow['cooldown_remaining_ms'])) : 0;
}

function Sendsecuritycooldownresponse(string $Type, int $CooldownRemainingMs): void {
    Sendresponse([
        'type' => $Type,
        'result' => 'Cooldown',
        'message' => 'A security alert for this RFID was already stored within the 20-second cooldown.',
        'security_alert_stored' => false,
        'cooldown_remaining_ms' => max(0, min(SECURITY_TAG_COOLDOWN_MS, $CooldownRemainingMs))
    ]);
}

// Store the final application response in the same transaction as its side
// effects. A retry can then return this exact result without repeating them.
function Sendresponse(array $Payload): void {
    global $conn, $EventId, $EventTransactionActive;

    if ($EventId !== null) {
        $Payload['event_id'] = $EventId;
    }
    $Payload['php_db_us'] = Processingtimeus();
    $Responsejson = json_encode($Payload);

    if ($Responsejson === false) {
        Sendcommunicationfailure('Could not encode the event result.');
        return;
    }

    if ($EventTransactionActive) {
        $Savequery = "
            UPDATE rfid_event_deduplication_tbl
            SET response_json = ?, completed_at = NOW()
            WHERE event_id = ? AND response_json IS NULL
        ";
        $Savestmt = $conn->prepare($Savequery);
        $Savestmt->bind_param('ss', $Responsejson, $EventId);
        $Saved = $Savestmt->execute() && $Savestmt->affected_rows === 1;
        $Savestmt->close();
        if (!$Saved || !$conn->commit()) {
            $conn->rollback();
            $EventTransactionActive = false;
            Sendcommunicationfailure('Could not save the event result.');
            return;
        }
        $EventTransactionActive = false;
    }

    echo $Responsejson;
}

function Sendcommunicationfailure(string $Message, int $StatusCode = 503): void {
    global $EventId;
    Rollbackeventtransaction();
    http_response_code($StatusCode);
    $Payload = [
        'type' => 'communication',
        'result' => 'Failed',
        'message' => $Message,
        'php_db_us' => Processingtimeus()
    ];
    if ($EventId !== null) {
        $Payload['event_id'] = $EventId;
    }
    echo json_encode($Payload);
}

function Formatpersonname(array $Person, string $Prefix = ''): ?string {
    $Parts = [];
    foreach (['first_name', 'middle_initial', 'last_name', 'suffix'] as $Field) {
        $Value = trim((string)($Person[$Prefix . $Field] ?? ''));
        if ($Value !== '' && strcasecmp($Value, 'N/A') !== 0) {
            $Parts[] = $Value;
        }
    }
    $Name = trim(implode(' ', $Parts));
    return $Name !== '' ? $Name : null;
}

function Normalizetagtype(string $Tagtype): string {
    switch (strtolower(trim($Tagtype))) {
        case 'student':
            return 'Student';
        case 'employee':
            return 'Employee';
        case 'book':
            return 'Book';
        default:
            return trim($Tagtype);
    }
}

function GetpersonnameByRfid(mysqli $conn, string $Rfidid): ?string {
    $Query = "
        SELECT Rfid.tag_type,
               Student.first_name AS student_first_name,
               Student.middle_initial AS student_middle_initial,
               Student.last_name AS student_last_name,
               Student.suffix AS student_suffix,
               Employee.first_name AS employee_first_name,
               Employee.middle_initial AS employee_middle_initial,
               Employee.last_name AS employee_last_name,
               Employee.suffix AS employee_suffix
        FROM rfid_tbl AS Rfid
        LEFT JOIN student_tbl AS Student
          ON Rfid.tag_type = 'Student' AND Student.rfid_id = Rfid.rfid_id
         AND Student.status = 'Registered'
        LEFT JOIN employee_tbl AS Employee
          ON Rfid.tag_type = 'Employee' AND Employee.rfid_id = Rfid.rfid_id
         AND Employee.status = 'Registered'
        WHERE Rfid.rfid_id = ? AND Rfid.status = 'Active'
          AND Rfid.tag_type IN ('Student', 'Employee')
        LIMIT 1
    ";
    $Stmt = $conn->prepare($Query);
    $Stmt->bind_param('s', $Rfidid);
    $Stmt->execute();
    $Person = $Stmt->get_result()->fetch_assoc();
    $Stmt->close();
    if (!$Person) return null;

    return $Person['tag_type'] === 'Student'
        ? Formatpersonname($Person, 'student_')
        : Formatpersonname($Person, 'employee_');
}

function GetpossibleoffenderByActivityreference(mysqli $conn, ?string $Activityreference): ?string {
    if ($Activityreference === null ||
        !preg_match('/\\A(outside|circulation|manual):([0-9]+)\\z/', $Activityreference, $Matches)) {
        return null;
    }

    $Source = $Matches[1];
    $Transactionid = (int)$Matches[2];
    if ($Source === 'outside') {
        $Query = "
            SELECT OutsidePerson.name
            FROM outside_transaction_tbl AS Loan
            LEFT JOIN outside_tbl AS OutsidePerson
              ON OutsidePerson.outside_num = Loan.outside_num
            WHERE Loan.transaction_num = ? AND Loan.status = 'Borrowed'
              AND Loan.date_returned IS NULL
            LIMIT 1
        ";
        $Stmt = $conn->prepare($Query);
        $Stmt->bind_param('i', $Transactionid);
        $Stmt->execute();
        $Row = $Stmt->get_result()->fetch_assoc();
        $Stmt->close();
        $Name = trim((string)($Row['name'] ?? ''));
        return $Name !== '' ? $Name : null;
    }

    if ($Source === 'circulation') {
        $Query = "
            SELECT Rfid.tag_type,
                   Student.first_name AS student_first_name,
                   Student.middle_initial AS student_middle_initial,
                   Student.last_name AS student_last_name,
                   Student.suffix AS student_suffix,
                   Employee.first_name AS employee_first_name,
                   Employee.middle_initial AS employee_middle_initial,
                   Employee.last_name AS employee_last_name,
                   Employee.suffix AS employee_suffix
            FROM circulation_tbl AS Loan
            JOIN rfid_tbl AS Rfid ON Rfid.rfid_id = Loan.borrower_rfid
            LEFT JOIN student_tbl AS Student
              ON Rfid.tag_type = 'Student' AND Student.rfid_id = Rfid.rfid_id
            LEFT JOIN employee_tbl AS Employee
              ON Rfid.tag_type = 'Employee' AND Employee.rfid_id = Rfid.rfid_id
            WHERE Loan.transaction_id = ? AND Loan.status IN ('Borrowed', 'Overdue')
              AND Loan.date_returned IS NULL
            LIMIT 1
        ";
    } else {
        $Query = "
            SELECT Loan.user_type AS tag_type,
                   Student.first_name AS student_first_name,
                   Student.middle_initial AS student_middle_initial,
                   Student.last_name AS student_last_name,
                   Student.suffix AS student_suffix,
                   Employee.first_name AS employee_first_name,
                   Employee.middle_initial AS employee_middle_initial,
                   Employee.last_name AS employee_last_name,
                   Employee.suffix AS employee_suffix
            FROM manual_transaction_tbl AS Loan
            LEFT JOIN student_tbl AS Student
              ON Loan.user_type = 'Student'
             AND Student.student_num = Loan.student_or_employee_num
            LEFT JOIN employee_tbl AS Employee
              ON Loan.user_type = 'Employee'
             AND Employee.employee_id = Loan.student_or_employee_num
            WHERE Loan.transaction_id = ? AND Loan.status IN ('Borrowed', 'Overdue')
              AND Loan.date_returned IS NULL
            LIMIT 1
        ";
    }

    $Stmt = $conn->prepare($Query);
    $Stmt->bind_param('i', $Transactionid);
    $Stmt->execute();
    $Person = $Stmt->get_result()->fetch_assoc();
    $Stmt->close();
    if (!$Person) return null;

    return $Person['tag_type'] === 'Student'
        ? Formatpersonname($Person, 'student_')
        : ($Person['tag_type'] === 'Employee' ? Formatpersonname($Person, 'employee_') : null);
}

function Buildscantickrange(string $Column, int $Center): string {
    // Column is selected only by this endpoint; values are clamped to uint32
    // before being inserted into the range expression.
    if (!preg_match('/\\A[A-Za-z0-9_.]+\\z/', $Column)) {
        throw new InvalidArgumentException('Invalid scan tick column.');
    }
    $Center = max(0, min(4294967295, $Center));
    $Lower = $Center - OFFENDER_WINDOW_HALF_MS;
    $Upper = $Center + OFFENDER_WINDOW_HALF_MS;
    if ($Lower < 0) {
        return "($Column <= $Upper OR $Column >= " . (4294967296 + $Lower) . ')';
    }
    if ($Upper > 4294967295) {
        return "($Column >= $Lower OR $Column <= " . ($Upper - 4294967296) . ')';
    }
    return "($Column BETWEEN $Lower AND $Upper)";
}

function Scantickdistance(int $CandidateTick, int $BookTick): int {
    $Delta = ($CandidateTick - $BookTick) % 4294967296;
    if ($Delta < 0) $Delta += 4294967296;
    if ($Delta >= 2147483648) $Delta -= 4294967296;
    return abs((int)$Delta);
}

function GetregisteredpersonnamesByRfids(mysqli $conn, array $Rfidids): array {
    $Rfidids = array_values(array_unique(array_filter($Rfidids, static function ($Rfidid): bool {
        return is_string($Rfidid) && preg_match('/\\A[a-f0-9]{24}\\z/i', $Rfidid) === 1;
    })));
    if (!$Rfidids) return [];

    $Placeholders = implode(', ', array_fill(0, count($Rfidids), '?'));
    $Query = "
        SELECT Rfid.rfid_id, Rfid.tag_type,
               Student.first_name AS student_first_name,
               Student.middle_initial AS student_middle_initial,
               Student.last_name AS student_last_name,
               Student.suffix AS student_suffix,
               Employee.first_name AS employee_first_name,
               Employee.middle_initial AS employee_middle_initial,
               Employee.last_name AS employee_last_name,
               Employee.suffix AS employee_suffix
        FROM rfid_tbl AS Rfid
        LEFT JOIN student_tbl AS Student
          ON Rfid.tag_type = 'Student' AND Student.rfid_id = Rfid.rfid_id
         AND Student.status = 'Registered'
        LEFT JOIN employee_tbl AS Employee
          ON Rfid.tag_type = 'Employee' AND Employee.rfid_id = Rfid.rfid_id
         AND Employee.status = 'Registered'
        WHERE Rfid.rfid_id IN ($Placeholders) AND Rfid.status = 'Active'
          AND ((Rfid.tag_type = 'Student' AND Student.student_num IS NOT NULL)
            OR (Rfid.tag_type = 'Employee' AND Employee.employee_id IS NOT NULL))
    ";
    $Stmt = $conn->prepare($Query);
    $Types = str_repeat('s', count($Rfidids));
    $Bindvalues = [&$Types];
    foreach ($Rfidids as $Index => &$Rfidid) {
        $Bindvalues[] = &$Rfidid;
    }
    unset($Rfidid);
    call_user_func_array([$Stmt, 'bind_param'], $Bindvalues);
    $Stmt->execute();

    $Names = [];
    $Result = $Stmt->get_result();
    while ($Person = $Result->fetch_assoc()) {
        $Name = $Person['tag_type'] === 'Student'
            ? Formatpersonname($Person, 'student_')
            : Formatpersonname($Person, 'employee_');
        if ($Name !== null) {
            $Names[strtoupper(trim((string)$Person['rfid_id']))] = $Name;
        }
    }
    $Stmt->close();
    return $Names;
}

function Getnearestpersonoffenders(mysqli $conn, string $BookEventId, string $BookRfid, int $BookTick): array {
    $Sessionpattern = substr($BookEventId, 0, 32) . '-%';
    $Tickrange = Buildscantickrange('Candidate.scan_tick_ms', $BookTick);
    $Query = "
        SELECT Candidate.rfid_id, Candidate.scan_tick_ms, Rfid.tag_type,
               Student.first_name AS student_first_name,
               Student.middle_initial AS student_middle_initial,
               Student.last_name AS student_last_name,
               Student.suffix AS student_suffix,
               Employee.first_name AS employee_first_name,
               Employee.middle_initial AS employee_middle_initial,
               Employee.last_name AS employee_last_name,
               Employee.suffix AS employee_suffix
        FROM rfid_event_deduplication_tbl AS Candidate
        JOIN rfid_tbl AS Rfid ON Rfid.rfid_id = Candidate.rfid_id
        LEFT JOIN student_tbl AS Student
          ON Rfid.tag_type = 'Student' AND Student.rfid_id = Rfid.rfid_id
         AND Student.status = 'Registered'
        LEFT JOIN employee_tbl AS Employee
          ON Rfid.tag_type = 'Employee' AND Employee.rfid_id = Rfid.rfid_id
         AND Employee.status = 'Registered'
        WHERE Candidate.event_id LIKE ? AND Candidate.event_id <> ?
          AND Candidate.rfid_id <> ? AND Candidate.scan_tick_ms IS NOT NULL
          AND $Tickrange AND Rfid.status = 'Active'
          AND ((Rfid.tag_type = 'Student' AND Student.student_num IS NOT NULL)
            OR (Rfid.tag_type = 'Employee' AND Employee.employee_id IS NOT NULL))
    ";
    $Stmt = $conn->prepare($Query);
    $Stmt->bind_param('sss', $Sessionpattern, $BookEventId, $BookRfid);
    $Stmt->execute();
    $Result = $Stmt->get_result();
    $ClosestByRfid = [];
    while ($Candidate = $Result->fetch_assoc()) {
        $Name = $Candidate['tag_type'] === 'Student'
            ? Formatpersonname($Candidate, 'student_')
            : Formatpersonname($Candidate, 'employee_');
        if ($Name === null) continue;

        // The event ledger stores ASCII RFID values case-sensitively, while
        // rfid_tbl comparisons are case-insensitive. Normalize before grouping
        // so ordinary lowercase scans and uppercase candidate captures count
        // as one physical tag.
        $CandidateRfid = strtoupper(trim((string)$Candidate['rfid_id']));
        $Distance = Scantickdistance((int)$Candidate['scan_tick_ms'], $BookTick);
        if (!isset($ClosestByRfid[$CandidateRfid]) || $Distance < $ClosestByRfid[$CandidateRfid]['distance']) {
            $ClosestByRfid[$CandidateRfid] = ['distance' => $Distance, 'name' => $Name];
        }
    }
    $Stmt->close();

    uasort($ClosestByRfid, static function (array $Left, array $Right): int {
        return $Left['distance'] <=> $Right['distance'];
    });
    return array_slice(array_column(array_values($ClosestByRfid), 'name'), 0, 3);
}

function Updatenearbyunborrowedoffenders(mysqli $conn, string $EventId, int $ScanTick): void {
    $Sessionpattern = substr($EventId, 0, 32) . '-%';
    $Tickrange = Buildscantickrange('BookEvent.scan_tick_ms', $ScanTick);
    $Query = "
        SELECT BookEvent.event_id, BookEvent.rfid_id, BookEvent.scan_tick_ms, BookEvent.response_json
        FROM rfid_event_deduplication_tbl AS BookEvent
        WHERE BookEvent.event_id LIKE ? AND BookEvent.scan_tick_ms IS NOT NULL
          AND BookEvent.response_json IS NOT NULL AND $Tickrange
    ";
    $Stmt = $conn->prepare($Query);
    $Stmt->bind_param('s', $Sessionpattern);
    $Stmt->execute();
    $Result = $Stmt->get_result();
    $NearbyBooks = [];
    while ($Row = $Result->fetch_assoc()) {
        $Payload = json_decode((string)$Row['response_json'], true);
        if (!is_array($Payload) || ($Payload['type'] ?? '') !== 'book' ||
            ($Payload['result'] ?? '') !== 'Unauthorized' ||
            ($Payload['security_alert_stored'] ?? false) !== true ||
            !preg_match('/\\Aunborrowed:([0-9]+)\\z/', (string)($Payload['activity_reference'] ?? ''), $Matches)) {
            continue;
        }
        $NearbyBooks[] = [
            'event_id' => (string)$Row['event_id'],
            'rfid_id' => (string)$Row['rfid_id'],
            'scan_tick_ms' => (int)$Row['scan_tick_ms'],
            'security_num' => (int)$Matches[1],
            'activity_reference' => (string)$Payload['activity_reference']
        ];
    }
    $Stmt->close();

    foreach ($NearbyBooks as $Book) {
        $Names = Getnearestpersonoffenders(
            $conn,
            $Book['event_id'],
            $Book['rfid_id'],
            $Book['scan_tick_ms']
        );
        // Always replace the saved value. This also clears stale names when no
        // registered person remains in the capture window.
        $Possibleoffender = $Names ? implode(', ', $Names) : null;
        $Update = $conn->prepare("UPDATE security_tbl
            SET possible_offender = ?
            WHERE security_num = ? AND rfid_id = ? AND activity_reference = ?
              AND description = 'Unauthorized Exit'");
        $Update->bind_param('siss', $Possibleoffender, $Book['security_num'], $Book['rfid_id'], $Book['activity_reference']);
        $Update->execute();
        $Update->close();
    }
}

function Isinvalidentryenabled(mysqli $conn): bool {
    $Result = $conn->query("SELECT (turn_off_exit IS NULL OR turn_off_exit <= NOW()) AS enabled
        FROM system_tbl LIMIT 1 FOR UPDATE");
    $Row = $Result ? $Result->fetch_assoc() : null;
    if (!$Row) {
        throw new RuntimeException('Could not read the Invalid Entry setting.');
    }
    return (int)$Row['enabled'] === 1;
}

function Parseoffendercandidatepayload(string $Payload, string $BookEventId): array {
    if (strlen($Payload) > 8192) {
        throw new InvalidArgumentException('Offender candidate list is too large.');
    }
    if (trim($Payload) === '') return [];

    $Records = explode(';', $Payload);
    if (count($Records) > MAX_OFFENDER_CANDIDATES) {
        throw new InvalidArgumentException('Too many offender candidate sightings.');
    }

    $Observations = [];
    foreach ($Records as $Record) {
        $Parts = explode(',', $Record);
        if (count($Parts) !== 3 || !preg_match('/\\A[a-f0-9]{24}\\z/i', $Parts[0]) ||
            !ctype_digit($Parts[1]) || (float)$Parts[1] > 4294967295 ||
            !preg_match('/\\A[a-f0-9]{32}-[a-f0-9]{8}\\z/', $Parts[2]) ||
            substr($Parts[2], 0, 32) !== substr($BookEventId, 0, 32) ||
            strtolower($Parts[2]) === $BookEventId) {
            throw new InvalidArgumentException('An offender candidate sighting is malformed.');
        }
        $CandidateRfid = strtoupper($Parts[0]);
        $CandidateEventId = strtolower($Parts[2]);
        $CandidateTick = (int)$Parts[1];
        if (isset($Observations[$CandidateRfid])) {
            throw new InvalidArgumentException('A candidate RFID must appear only once per capture.');
        }
        $Observations[$CandidateRfid] = [
            'rfid_id' => $CandidateRfid,
            'scan_tick_ms' => $CandidateTick,
            'event_id' => $CandidateEventId
        ];
    }
    return array_values($Observations);
}

function Sendoffendercapturefailure(string $BookEventId, string $Message, int $StatusCode = 503): void {
    http_response_code($StatusCode);
    echo json_encode([
        'type' => 'candidate',
        'result' => 'Failed',
        'message' => $Message,
        'book_event_id' => $BookEventId,
        'php_db_us' => Processingtimeus()
    ]);
}

function Processoffendercandidatecapture(mysqli $conn): void {
    global $EventTransactionActive;

    $BookEventId = strtolower(trim($_POST['book_event_id'] ?? ''));
    if (!preg_match('/\\A[a-f0-9]{32}-[a-f0-9]{8}\\z/', $BookEventId)) {
        Sendoffendercapturefailure($BookEventId, 'A valid unborrowed book event ID is required.', 400);
        return;
    }

    try {
        $Observations = Parseoffendercandidatepayload((string)($_POST['candidates'] ?? ''), $BookEventId);
    } catch (InvalidArgumentException $Exception) {
        Sendoffendercapturefailure($BookEventId, $Exception->getMessage(), 400);
        return;
    }

    try {
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('Could not start offender-capture transaction.');
        }
        $EventTransactionActive = true;

        $Eventstmt = $conn->prepare("SELECT rfid_id, scan_tick_ms, response_json
            FROM rfid_event_deduplication_tbl WHERE event_id = ? FOR UPDATE");
        $Eventstmt->bind_param('s', $BookEventId);
        $Eventstmt->execute();
        $Bookevent = $Eventstmt->get_result()->fetch_assoc();
        $Eventstmt->close();
        $Originalpayload = is_array($Bookevent) ? json_decode((string)$Bookevent['response_json'], true) : null;

        $Securitynum = null;
        $Activityreference = null;
        if (!is_array($Originalpayload) || $Bookevent['scan_tick_ms'] === null ||
            !Isunborrowedbookalert($Originalpayload, (string)$Bookevent['rfid_id'], $Securitynum, $Activityreference)) {
            $conn->rollback();
            $EventTransactionActive = false;
            Sendoffendercapturefailure($BookEventId, 'The target event is not a stored unborrowed Unauthorized Exit.', 409);
            return;
        }

        $Booktick = (int)$Bookevent['scan_tick_ms'];
        $Bookrfid = (string)$Bookevent['rfid_id'];
        foreach ($Observations as $Observation) {
            if ($Observation['rfid_id'] === strtoupper($Bookrfid) ||
                Scantickdistance($Observation['scan_tick_ms'], $Booktick) > OFFENDER_WINDOW_HALF_MS) {
                throw new InvalidArgumentException('A candidate is outside the target book scan window.');
            }
        }
        $Securitystmt = $conn->prepare("SELECT security_num FROM security_tbl
            WHERE security_num = ? AND rfid_id = ? AND activity_reference = ?
              AND description = 'Unauthorized Exit' FOR UPDATE");
        $Securitystmt->bind_param('iss', $Securitynum, $Bookrfid, $Activityreference);
        $Securitystmt->execute();
        $Securityrow = $Securitystmt->get_result()->fetch_assoc();
        $Securitystmt->close();
        if (!$Securityrow) {
            throw new RuntimeException('The unborrowed security alert could not be found.');
        }

        // Only registered, active student/employee tags become durable candidate
        // events. These rows have a candidate response and cannot enter the
        // normal attendance or security-alert processing path.
        $Registerednames = GetregisteredpersonnamesByRfids(
            $conn,
            array_column($Observations, 'rfid_id')
        );
        $Validobservations = array_values(array_filter(
            $Observations,
            static fn(array $Observation): bool => isset($Registerednames[$Observation['rfid_id']])
        ));

        if ($Validobservations) {
            $Values = [];
            $Params = [];
            foreach ($Validobservations as $Observation) {
                $CandidateEventId = $Observation['event_id'];
                $CandidateRfid = $Observation['rfid_id'];
                $CandidateTick = $Observation['scan_tick_ms'];
                $CandidateResponse = json_encode([
                    'type' => 'candidate',
                    'result' => 'Captured',
                    'event_id' => $CandidateEventId
                ]);
                if ($CandidateResponse === false) {
                    throw new RuntimeException('Could not encode a candidate event result.');
                }
                $Values[] = '(?, ?, ?, ?, NOW())';
                array_push($Params, $CandidateEventId, $CandidateRfid, $CandidateTick, $CandidateResponse);
            }

            $Insertstmt = $conn->prepare("INSERT IGNORE INTO rfid_event_deduplication_tbl
                (event_id, rfid_id, scan_tick_ms, response_json, completed_at) VALUES " . implode(', ', $Values));
            $Types = str_repeat('ssis', count($Validobservations));
            $Bindvalues = [&$Types];
            foreach ($Params as $Index => &$Param) {
                $Bindvalues[] = &$Param;
            }
            unset($Param);
            call_user_func_array([$Insertstmt, 'bind_param'], $Bindvalues);
            $Insertstmt->execute();
            $Insertstmt->close();

            // A retry is accepted only if each event ID already maps to the
            // exact same RFID, scan tick, and candidate-only response.
            $Eventids = array_column($Validobservations, 'event_id');
            $Eventplaceholders = implode(', ', array_fill(0, count($Eventids), '?'));
            $Existingstmt = $conn->prepare("SELECT event_id, rfid_id, scan_tick_ms, response_json
                FROM rfid_event_deduplication_tbl WHERE event_id IN ($Eventplaceholders) FOR UPDATE");
            $Eventtypes = str_repeat('s', count($Eventids));
            $Eventbindvalues = [&$Eventtypes];
            foreach ($Eventids as $Index => &$Eventid) {
                $Eventbindvalues[] = &$Eventid;
            }
            unset($Eventid);
            call_user_func_array([$Existingstmt, 'bind_param'], $Eventbindvalues);
            $Existingstmt->execute();
            $Existingresult = $Existingstmt->get_result();
            $Storedbyid = [];
            while ($Stored = $Existingresult->fetch_assoc()) {
                $Storedbyid[(string)$Stored['event_id']] = $Stored;
            }
            $Existingstmt->close();

            foreach ($Validobservations as $Observation) {
                $Stored = $Storedbyid[$Observation['event_id']] ?? null;
                $Storedresponse = is_array($Stored) ? json_decode((string)$Stored['response_json'], true) : null;
                if (!is_array($Stored) || (string)$Stored['rfid_id'] !== $Observation['rfid_id'] ||
                    $Stored['scan_tick_ms'] === null || (int)$Stored['scan_tick_ms'] !== $Observation['scan_tick_ms'] ||
                    !is_array($Storedresponse) || ($Storedresponse['type'] ?? '') !== 'candidate' ||
                    ($Storedresponse['result'] ?? '') !== 'Captured' ||
                    ($Storedresponse['event_id'] ?? '') !== $Observation['event_id']) {
                    throw new RuntimeException('A candidate event ID conflicts with an existing event.');
                }
            }
        }

        $Names = Getnearestpersonoffenders($conn, $BookEventId, $Bookrfid, $Booktick);
        $Possibleoffender = $Names ? implode(', ', $Names) : null;
        $Updatestmt = $conn->prepare("UPDATE security_tbl SET possible_offender = ?
            WHERE security_num = ? AND rfid_id = ? AND activity_reference = ?
              AND description = 'Unauthorized Exit'");
        $Updatestmt->bind_param('siss', $Possibleoffender, $Securitynum, $Bookrfid, $Activityreference);
        $Updatestmt->execute();
        $Updatestmt->close();

        if (!$conn->commit()) {
            throw new RuntimeException('Could not save offender attribution.');
        }
        $EventTransactionActive = false;
        echo json_encode([
            'type' => 'candidate',
            'result' => $Names ? 'Updated' : 'NoCandidates',
            'book_event_id' => $BookEventId,
            'candidate_count' => count($Validobservations),
            'php_db_us' => Processingtimeus()
        ]);
    } catch (Throwable $Exception) {
        Rollbackeventtransaction();
        Sendoffendercapturefailure($BookEventId, 'Offender capture could not be processed.');
    }
}

function Isunborrowedbookalert(array $Payload, string $BookRfid, ?int &$Securitynum, ?string &$Activityreference): bool {
    $Activityreference = (string)($Payload['activity_reference'] ?? '');
    if (($Payload['type'] ?? '') !== 'book' || ($Payload['result'] ?? '') !== 'Unauthorized' ||
        ($Payload['security_alert_stored'] ?? false) !== true ||
        !preg_match('/\\Aunborrowed:([0-9]+)\\z/', $Activityreference, $Matches) ||
        !isset($Payload['security_num']) || (int)$Payload['security_num'] !== (int)$Matches[1]) {
        return false;
    }
    $Securitynum = (int)$Matches[1];
    return $BookRfid !== '';
}

// Recompute stored unborrowed alerts from the existing same-session scan
// ledger after an attribution fix. This is intentionally available only from
// the command line; ordinary web requests cannot trigger a bulk rewrite.
function Repairunborrowedoffenders(mysqli $conn): array {
    $Result = $conn->query("SELECT event_id, rfid_id, scan_tick_ms, response_json
        FROM rfid_event_deduplication_tbl
        WHERE response_json IS NOT NULL");
    if (!$Result) {
        throw new RuntimeException('Could not read event rows for offender repair.');
    }

    $Bookevents = [];
    $Skippedwithouttick = 0;
    while ($Row = $Result->fetch_assoc()) {
        $Payload = json_decode((string)$Row['response_json'], true);
        $Securitynum = null;
        $Activityreference = null;
        if (!is_array($Payload) || !Isunborrowedbookalert(
            $Payload,
            (string)$Row['rfid_id'],
            $Securitynum,
            $Activityreference
        )) {
            continue;
        }
        if ($Row['scan_tick_ms'] === null) {
            ++$Skippedwithouttick;
            continue;
        }
        $Bookevents[] = [
            'event_id' => (string)$Row['event_id'],
            'rfid_id' => (string)$Row['rfid_id'],
            'scan_tick_ms' => (int)$Row['scan_tick_ms'],
            'security_num' => $Securitynum,
            'activity_reference' => $Activityreference
        ];
    }
    $Result->free();

    $Update = $conn->prepare("UPDATE security_tbl
        SET possible_offender = ?
        WHERE security_num = ? AND rfid_id = ? AND activity_reference = ?
          AND description = 'Unauthorized Exit'");
    $Recomputed = 0;
    foreach ($Bookevents as $Book) {
        $Names = Getnearestpersonoffenders(
            $conn,
            $Book['event_id'],
            $Book['rfid_id'],
            $Book['scan_tick_ms']
        );
        $Possibleoffender = $Names ? implode(', ', $Names) : null;
        $Securitynum = (int)$Book['security_num'];
        $Bookrfid = (string)$Book['rfid_id'];
        $Activityreference = (string)$Book['activity_reference'];
        $Update->bind_param(
            'siss',
            $Possibleoffender,
            $Securitynum,
            $Bookrfid,
            $Activityreference
        );
        if (!$Update->execute()) {
            $Update->close();
            throw new RuntimeException('Could not update an unborrowed offender value.');
        }
        ++$Recomputed;
    }
    $Update->close();
    return [
        'recomputed' => $Recomputed,
        'skipped_without_tick' => $Skippedwithouttick
    ];
}

if (PHP_SAPI === 'cli' && in_array('--repair-unborrowed-offenders', $argv ?? [], true)) {
    try {
        $Repairresult = Repairunborrowedoffenders($conn);
        echo "Recomputed {$Repairresult['recomputed']} unborrowed alert(s); " .
             "skipped {$Repairresult['skipped_without_tick']} alert(s) without scan ticks." . PHP_EOL;
        $conn->close();
        exit(0);
    } catch (Throwable $Exception) {
        error_log('[exit_rfid.php repair] ' . $Exception->getMessage());
        fwrite(STDERR, "Repair failed; earlier offender-field updates may already have completed. Re-running is safe." . PHP_EOL);
        $conn->close();
        exit(1);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Sendcommunicationfailure('Only POST is allowed.', 405);
    exit;
}

if (($_POST['request_type'] ?? '') === 'offender_candidates') {
    Processoffendercandidatecapture($conn);
    $conn->close();
    exit;
}

$Rfidid = strtoupper(trim($_POST['rfid_id'] ?? ''));
$SubmittedEventId = strtolower(trim($_POST['event_id'] ?? ''));
$Rawscantick = $_POST['scan_tick_ms'] ?? null;

if ($Rfidid === '') {
    Sendcommunicationfailure('No rfid_id was sent.', 400);
    exit;
}

// Event IDs are generated by the ESP32 as 128 random boot bits plus an
// eight-digit sequence. Requiring the full format prevents an older caller
// from bypassing deduplication by sending a blank or malformed value.
if (!preg_match('/\A[a-f0-9]{32}-[a-f0-9]{8}\z/', $SubmittedEventId)) {
    Sendcommunicationfailure('A valid event_id is required.', 400);
    exit;
}
$EventId = $SubmittedEventId;

if ($Rawscantick !== null && $Rawscantick !== '') {
    $Scanticktext = trim((string)$Rawscantick);
    if (!ctype_digit($Scanticktext) || (float)$Scanticktext > 4294967295) {
        Sendcommunicationfailure('A valid scan_tick_ms value is required.', 400);
        exit;
    }
    $ScanTickMs = (int)$Scanticktext;
}

// Claim the event before any business query or side effect. A duplicate
// blocks on the unique key until the first request commits or rolls back.
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start the event transaction.');
    }
    $EventTransactionActive = true;

    $ScanTickForBind = $ScanTickMs === null ? null : (string)$ScanTickMs;
    $Claimstmt = $conn->prepare("INSERT IGNORE INTO rfid_event_deduplication_tbl (event_id, rfid_id, scan_tick_ms) VALUES (?, ?, ?)");
    $Claimstmt->bind_param('sss', $EventId, $Rfidid, $ScanTickForBind);
    $Claimstmt->execute();
    $IsNewEvent = $conn->affected_rows === 1;
    $Claimstmt->close();

    if (!$IsNewEvent) {
        $Existingstmt = $conn->prepare("SELECT rfid_id, scan_tick_ms, response_json FROM rfid_event_deduplication_tbl WHERE event_id = ? FOR UPDATE");
        $Existingstmt->bind_param('s', $EventId);
        $Existingstmt->execute();
        $Existingrow = $Existingstmt->get_result()->fetch_assoc();
        $Existingstmt->close();

        if (!$Existingrow || strcasecmp((string)$Existingrow['rfid_id'], $Rfidid) !== 0 || $Existingrow['response_json'] === null ||
            ($ScanTickMs !== null && $Existingrow['scan_tick_ms'] !== null &&
             (int)$Existingrow['scan_tick_ms'] !== $ScanTickMs)) {
            Sendcommunicationfailure('Event deduplication state is unavailable; event was not reprocessed.');
            exit;
        }

        $OriginalPayload = json_decode($Existingrow['response_json'], true);
        if (!is_array($OriginalPayload) || ($OriginalPayload['event_id'] ?? '') !== $EventId) {
            Sendcommunicationfailure('Stored event result is invalid; event was not reprocessed.');
            exit;
        }

        if (($OriginalPayload['security_alert_stored'] ?? false) === true ||
            ($OriginalPayload['result'] ?? '') === 'Cooldown') {
            $OriginalPayload['cooldown_remaining_ms'] = Findsecurityalertcooldownremaining($conn, $Rfidid);
        }

        if (!$conn->commit()) {
            Sendcommunicationfailure('Could not read the stored event result.');
            exit;
        }
        $EventTransactionActive = false;
        // Preserve the original outcome, while reporting the current replay's
        // PHP/DB duration for the Stage 1 timing measurements.
        $OriginalPayload['php_db_us'] = Processingtimeus();
        echo json_encode($OriginalPayload);
        $conn->close();
        exit;
    }
} catch (Throwable $Exception) {
    Sendcommunicationfailure('Could not claim the event for processing.');
    $conn->close();
    exit;
}

// =====================================================================
// STEP 1: FIND OUT WHAT KIND OF TAG THIS IS
// rfid_tbl tells us if the scanned tag belongs to a Student, Employee, or
// a Book, plus whether its Active. This is what decides which check
// below actually runs.
// =====================================================================
$Tagquery = "
    SELECT Rfid.tag_type, Rfid.status, Book.book_id, Book.loan_type
    FROM rfid_tbl AS Rfid
    LEFT JOIN book_tbl AS Book ON Book.rfid_id = Rfid.rfid_id
    WHERE Rfid.rfid_id = ?
    LIMIT 1
";
$Tagstmt = $conn->prepare($Tagquery);
$Tagstmt->bind_param("s", $Rfidid);
$Tagstmt->execute();
$Tagresult = $Tagstmt->get_result();

if ($Tagresult->num_rows === 0) {
    Sendresponse(['type' => 'unknown', 'result' => 'Failed', 'message' => 'RFID tag is not registered.']);
    $Tagstmt->close();
    $conn->close();
    exit;
}

$Tagrow = $Tagresult->fetch_assoc();
$Tagstmt->close();

if (strtolower($Tagrow['status']) !== 'active') {
    Sendresponse(['type' => 'unknown', 'result' => 'Failed', 'message' => 'RFID tag is inactive.']);
    $conn->close();
    exit;
}

$Tagtype = Normalizetagtype((string)$Tagrow['tag_type']);

// Inserts an alert and then fills in the security-number fallback when no
// matching active loan transaction exists. The second update is needed
// because security_num is generated by the insert itself.
function Logsecurityalert(mysqli $conn, string $Rfidid, string $Description, ?string &$Activityreference, string $Fallbacksource, ?string $Possibleoffender, int &$CooldownRemainingMs, int &$Securitynum): bool {
    // This function uses the event transaction opened above. Keeping the
    // alert and deduplication result in one transaction prevents replayed
    // requests from creating duplicate security records.
    $CooldownRemainingMs = Findsecurityalertcooldownremaining($conn, $Rfidid);
    if ($CooldownRemainingMs > 0) {
        return false;
    }

    $Logquery = "INSERT INTO security_tbl (rfid_id, activity_reference, description, possible_offender) VALUES (?, 'pending', ?, ?)";
    $Logstmt = $conn->prepare($Logquery);
    $Logstmt->bind_param("sss", $Rfidid, $Description, $Possibleoffender);
    if (!$Logstmt->execute()) {
        $Logstmt->close();
        return false;
    }
    $Securitynum = (int)$conn->insert_id;
    $Logstmt->close();

    if ($Activityreference === null) {
        $Activityreference = $Fallbacksource . ':' . $Securitynum;
    }

    $Referencequery = "UPDATE security_tbl SET activity_reference = ? WHERE security_num = ?";
    $Referencestmt = $conn->prepare($Referencequery);
    $Referencestmt->bind_param("si", $Activityreference, $Securitynum);
    if (!$Referencestmt->execute()) {
        $Referencestmt->close();
        return false;
    }
    $Referencestmt->close();
    return true;
}

// Finds the most recent unreturned loan and keeps its table name in the
// reference so overlapping IDs in the three transaction tables stay unique.
function Findactiveactivityreference(mysqli $conn, string $Bookid): ?string {
    $Activityquery = "
        SELECT ActiveLoans.activity_reference
        FROM (
            SELECT CONCAT('circulation:', transaction_id) AS activity_reference, date_borrowed
            FROM circulation_tbl
            WHERE book_id = ? AND status IN ('Borrowed', 'Overdue') AND date_returned IS NULL
            UNION ALL
            SELECT CONCAT('manual:', transaction_id) AS activity_reference, date_borrowed
            FROM manual_transaction_tbl
            WHERE book_id = ? AND status IN ('Borrowed', 'Overdue') AND date_returned IS NULL
            UNION ALL
            SELECT CONCAT('outside:', transaction_num) AS activity_reference, date_borrowed
            FROM outside_transaction_tbl
            WHERE book_id = ? AND status = 'Borrowed' AND date_returned IS NULL
        ) AS ActiveLoans
        ORDER BY ActiveLoans.date_borrowed DESC, ActiveLoans.activity_reference ASC
        LIMIT 1
    ";
    $Activitystmt = $conn->prepare($Activityquery);
    $Activitystmt->bind_param("sss", $Bookid, $Bookid, $Bookid);
    $Activitystmt->execute();
    $Activityresult = $Activitystmt->get_result();
    $Activityrow = $Activityresult->fetch_assoc();
    $Activitystmt->close();

    return $Activityrow ? $Activityrow['activity_reference'] : null;
}

// =====================================================================
// STEP 2A: STUDENT OR EMPLOYEE -> ATTENDANCE TIME OUT CHECK
// every exit scan overwrites time_out on that person's most recent
// time_in FROM TODAY, even if time_out was already set earlier today.
// "Invalid Entry" fires only when there is no time_in for today.
// every other column in attendance_tbl is left untouched.
// =====================================================================
if ($Tagtype === 'Student' || $Tagtype === 'Employee') {

    // Match this person scan to nearby unborrowed-book alerts using the
    // ESP32 scan tick, not security_tbl.time (which may repeat within a day).
    if ($ScanTickMs !== null) {
        Updatenearbyunborrowedoffenders($conn, $EventId, $ScanTickMs);
    }

    $Checkquery = "
        SELECT attendance_id
        FROM attendance_tbl
        WHERE rfid_id = ?
          AND time_in >= CURDATE()
          AND time_in < CURDATE() + INTERVAL 1 DAY
        ORDER BY time_in DESC
        LIMIT 1
    ";
    $Checkstmt = $conn->prepare($Checkquery);
    $Checkstmt->bind_param("s", $Rfidid);
    $Checkstmt->execute();
    $Checkresult = $Checkstmt->get_result();

    if ($Checkresult->num_rows > 0) {
        $Openrow = $Checkresult->fetch_assoc();
        $Attendanceid = $Openrow['attendance_id'];

        $Updatequery = "UPDATE attendance_tbl SET time_out = NOW() WHERE attendance_id = ?";
        $Updatestmt = $conn->prepare($Updatequery);
        $Updatestmt->bind_param("i", $Attendanceid);

        if ($Updatestmt->execute()) {
            Sendresponse(['type' => 'attendance', 'result' => 'Success', 'message' => 'Time out recorded successfully.']);
        } else {
            Sendcommunicationfailure('Could not update the attendance time out.');
        }
        $Updatestmt->close();

    } else {
        // no time_in at all today for this card
        if (!Isinvalidentryenabled($conn)) {
            Sendresponse([
                'type' => 'attendance',
                'result' => 'Suppressed',
                'message' => 'Invalid Entry monitoring is turned off.'
            ]);
            $Checkstmt->close();
            $conn->close();
            exit;
        }

        $CooldownRemainingMs = 0;
        $Activityreference = null;
        $Securitynum = 0;
        $Possibleoffender = GetpersonnameByRfid($conn, $Rfidid);
        if (!Logsecurityalert($conn, $Rfidid, 'Invalid Entry', $Activityreference, 'attendance', $Possibleoffender, $CooldownRemainingMs, $Securitynum)) {
            if ($CooldownRemainingMs > 0) {
                Sendsecuritycooldownresponse('attendance', $CooldownRemainingMs);
                $Checkstmt->close();
                $conn->close();
                exit;
            }
            Sendcommunicationfailure('Could not record the invalid-entry alert.');
            $Checkstmt->close();
            $conn->close();
            exit;
        }
        Sendresponse([
            'type' => 'attendance',
            'result' => 'Invalid',
            'message' => 'No time in record found for today. Invalid Entry.',
            'security_alert_stored' => true,
            'security_num' => $Securitynum,
            'activity_reference' => $Activityreference,
            'cooldown_remaining_ms' => SECURITY_TAG_COOLDOWN_MS
        ]);
    }

    $Checkstmt->close();
    $conn->close();
    exit;
}

// =====================================================================
// shared by every denial in the book branch below: logs the scan to
// security_tbl as an Unauthorized Exit with its active loan reference,
// sends the denial to the esp32
// (which is what triggers its buzzer), then stops the script. defined
// once here so none of the checks below have to repeat this.
// =====================================================================
function Denybook(mysqli $conn, string $Rfidid, string $Reason, ?string $Activityreference = null): void {
    global $EventId, $ScanTickMs;

    $CooldownRemainingMs = 0;
    $Securitynum = 0;
    $Possibleoffender = GetpossibleoffenderByActivityreference($conn, $Activityreference);
    if ($Activityreference === null && $ScanTickMs !== null) {
        $Nearbyoffenders = Getnearestpersonoffenders($conn, $EventId, $Rfidid, $ScanTickMs);
        $Possibleoffender = $Nearbyoffenders ? implode(', ', $Nearbyoffenders) : null;
    }
    if (!Logsecurityalert($conn, $Rfidid, 'Unauthorized Exit', $Activityreference, 'unborrowed', $Possibleoffender, $CooldownRemainingMs, $Securitynum)) {
        if ($CooldownRemainingMs > 0) {
            Sendsecuritycooldownresponse('book', $CooldownRemainingMs);
            $conn->close();
            exit;
        }
        Sendcommunicationfailure('Could not record the unauthorized-exit alert.');
        $conn->close();
        exit;
    }

    Sendresponse([
        'type' => 'book',
        'result' => 'Unauthorized',
        'message' => $Reason,
        'security_alert_stored' => true,
        'security_num' => $Securitynum,
        'activity_reference' => $Activityreference,
        'cooldown_remaining_ms' => SECURITY_TAG_COOLDOWN_MS
    ]);
    $conn->close();
    exit;
}

// =====================================================================
// STEP 2B: BOOK -> full exit gate validation
// =====================================================================
if ($Tagtype === 'Book') {

    // The initial RFID lookup already joined the book row.
    if ($Tagrow['book_id'] === null) {
        if (!Isinvalidentryenabled($conn)) {
            Sendresponse([
                'type' => 'attendance',
                'result' => 'Suppressed',
                'message' => 'Invalid Entry monitoring is turned off.'
            ]);
            $conn->close();
            exit;
        }

        $CooldownRemainingMs = 0;
        $Activityreference = null;
        $Securitynum = 0;
        if (!Logsecurityalert($conn, $Rfidid, 'Invalid Entry', $Activityreference, 'attendance', null, $CooldownRemainingMs, $Securitynum)) {
            if ($CooldownRemainingMs > 0) {
                Sendsecuritycooldownresponse('attendance', $CooldownRemainingMs);
                $conn->close();
                exit;
            }
            Sendcommunicationfailure('Could not record the invalid-entry alert.');
            $conn->close();
            exit;
        }
        Sendresponse([
            'type' => 'attendance',
            'result' => 'Invalid',
            'message' => 'Book record not found. Invalid Entry.',
            'security_alert_stored' => true,
            'security_num' => $Securitynum,
            'activity_reference' => $Activityreference,
            'cooldown_remaining_ms' => SECURITY_TAG_COOLDOWN_MS
        ]);
        $conn->close();
        exit;
    }

    $Bookid = (string)$Tagrow['book_id'];

    if ($Tagrow['loan_type'] !== 'Home Use') {
        Denybook($conn, $Rfidid, 'This book is Library Use only.', Findactiveactivityreference($conn, $Bookid));
    }

    // Check the outside and campus loan sources together. Preserve the
    // existing authorization filters while retaining overdue rows only to
    // attach a useful alert reference when there is no current borrowed row.
    $Transactionquery = "
        SELECT ActiveLoans.loan_source, ActiveLoans.transaction_id,
               ActiveLoans.borrower_rfid, ActiveLoans.user_type,
               ActiveLoans.student_or_employee_num, ActiveLoans.loan_status,
               ActiveLoans.date_borrowed
        FROM (
            SELECT 'outside' AS loan_source, transaction_num AS transaction_id,
                   NULL AS borrower_rfid, NULL AS user_type,
                   NULL AS student_or_employee_num, status AS loan_status, date_borrowed
            FROM outside_transaction_tbl
            WHERE book_id = ? AND status = 'Borrowed' AND date_returned IS NULL
            UNION ALL
            SELECT 'circulation' AS loan_source, transaction_id,
                   borrower_rfid, NULL AS user_type,
                   NULL AS student_or_employee_num, status AS loan_status, date_borrowed
            FROM circulation_tbl
            WHERE book_id = ? AND status IN ('Borrowed', 'Overdue')
              AND date_returned IS NULL
            UNION ALL
            SELECT 'manual' AS loan_source, transaction_id,
                   NULL AS borrower_rfid, user_type,
                   student_or_employee_num, status AS loan_status, date_borrowed
            FROM manual_transaction_tbl
            WHERE book_id = ? AND status IN ('Borrowed', 'Overdue')
              AND date_returned IS NULL
        ) AS ActiveLoans
        ORDER BY ActiveLoans.date_borrowed DESC, ActiveLoans.loan_source ASC
    ";
    $Transactionstmt = $conn->prepare($Transactionquery);
    $Transactionstmt->bind_param("sss", $Bookid, $Bookid, $Bookid);
    $Transactionstmt->execute();
    $Transactionresult = $Transactionstmt->get_result();

    $OutsideTransaction = null;
    $CampusTransactions = [];
    $Fallbackactivityreference = null;
    while ($Transaction = $Transactionresult->fetch_assoc()) {
        $Currentreference = $Transaction['loan_source'] . ':' . $Transaction['transaction_id'];
        if ($Fallbackactivityreference === null) {
            $Fallbackactivityreference = $Currentreference;
        }

        if ($Transaction['loan_source'] === 'outside') {
            if ($OutsideTransaction === null) {
                $OutsideTransaction = $Transaction;
            }
        } elseif ($Transaction['loan_status'] === 'Borrowed') {
            $CampusTransactions[] = $Transaction;
        }
    }
    $Transactionstmt->close();

    // Outside loans are always an immediate denial, as before.
    if ($OutsideTransaction !== null) {
        Denybook(
            $conn,
            $Rfidid,
            'This book has an active outside transaction.',
            'outside:' . $OutsideTransaction['transaction_id']
        );
    }

    // A Home Use item must have exactly one current campus loan.
    if (count($CampusTransactions) !== 1) {
        Denybook($conn, $Rfidid, 'No single active campus transaction found for this book.', $Fallbackactivityreference);
    }

    // ---- 3. identify the borrower from whichever table had the one active row ----
    $Loan = $CampusTransactions[0];
    $Bookactivityreference = $Loan['loan_source'] . ':' . $Loan['transaction_id'];

    if ($Loan['loan_source'] === 'circulation') {
        $Borrowerrfid = $Loan['borrower_rfid'];
        $Borrowerquery = "
            SELECT BorrowerRfid.tag_type,
                   Student.student_num,
                   Student.borrow_limit AS student_borrow_limit,
                   Employee.employee_id,
                   Employee.borrow_limit AS employee_borrow_limit
            FROM rfid_tbl AS BorrowerRfid
            LEFT JOIN student_tbl AS Student ON Student.rfid_id = BorrowerRfid.rfid_id
            LEFT JOIN employee_tbl AS Employee ON Employee.rfid_id = BorrowerRfid.rfid_id
            WHERE BorrowerRfid.rfid_id = ?
            LIMIT 1
        ";
        $Borrowerstmt = $conn->prepare($Borrowerquery);
        $Borrowerstmt->bind_param("s", $Borrowerrfid);
        $Borrowerstmt->execute();
        $Borrowerresult = $Borrowerstmt->get_result();

        if ($Borrowerresult->num_rows === 0) {
            $Borrowerstmt->close();
            Denybook($conn, $Rfidid, 'Borrower tag not found.', $Bookactivityreference);
        }
        $Borrower = $Borrowerresult->fetch_assoc();
        $Borrowerstmt->close();
        $Borrowertype = $Borrower['tag_type'];

        if ($Borrowertype === 'Student') {
            if ($Borrower['student_num'] === null) {
                Denybook($conn, $Rfidid, 'Borrower record not found.', $Bookactivityreference);
            }
            $Bornum = $Borrower['student_num'];
            $Borrowlimit = $Borrower['student_borrow_limit'];
        } elseif ($Borrowertype === 'Employee') {
            if ($Borrower['employee_id'] === null) {
                Denybook($conn, $Rfidid, 'Borrower record not found.', $Bookactivityreference);
            }
            $Bornum = $Borrower['employee_id'];
            $Borrowlimit = $Borrower['employee_borrow_limit'];
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or employee.', $Bookactivityreference);
        }
    } else {
        $Borrowertype = $Loan['user_type'];
        $Bornum = $Loan['student_or_employee_num'];

        if ($Borrowertype === 'Student') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM student_tbl WHERE student_num = ? LIMIT 1";
        } elseif ($Borrowertype === 'Employee') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM employee_tbl WHERE employee_id = ? LIMIT 1";
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or employee.', $Bookactivityreference);
        }

        $Personstmt = $conn->prepare($Personquery);
        $Personstmt->bind_param("s", $Bornum);
        $Personstmt->execute();
        $Personresult = $Personstmt->get_result();

        if ($Personresult->num_rows === 0) {
            $Personstmt->close();
            Denybook($conn, $Rfidid, 'Borrower record not found.', $Bookactivityreference);
        }
        $Person = $Personresult->fetch_assoc();
        $Personstmt->close();
        $Borrowerrfid = $Person['rfid_id'];
        $Borrowlimit = $Person['borrow_limit'];
    }

    // ---- 4. borrower's total active campus loans (both tables, both loan types,
    //         including the book just scanned since its one of these active rows)
    //         must not exceed their borrow_limit ----
    $Loanlimitquery = "
        SELECT
            (SELECT COUNT(*) FROM circulation_tbl
             WHERE borrower_rfid = ? AND status = 'Borrowed' AND date_returned IS NULL)
            +
            (SELECT COUNT(*) FROM manual_transaction_tbl
             WHERE user_type = ? AND student_or_employee_num = ?
               AND status = 'Borrowed' AND date_returned IS NULL) AS Total
    ";
    $Loanlimitstmt = $conn->prepare($Loanlimitquery);
    $Loanlimitstmt->bind_param("sss", $Borrowerrfid, $Borrowertype, $Bornum);
    $Loanlimitstmt->execute();
    $Totalloans = (int)$Loanlimitstmt->get_result()->fetch_assoc()['Total'];
    $Loanlimitstmt->close();

    if ($Totalloans > (int) $Borrowlimit) {
        Denybook($conn, $Rfidid, 'Borrower has exceeded their borrowing limit.', $Bookactivityreference);
    }

    // ---- 5. every check passed, the book can leave ----
    Sendresponse(['type' => 'book', 'result' => 'Success', 'message' => 'Exit authorized.']);
    $conn->close();
    exit;
}

// =====================================================================
// FALLBACK: tag_type was something we dont recognize
// =====================================================================
Sendresponse(['type' => 'unknown', 'result' => 'Failed', 'message' => 'Unrecognized tag type.']);
$conn->close();
?>
