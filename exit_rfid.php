<?php
// exit_rfid.php
// One rfid reader at the exit gate scans either a person (student/faculty)
// or a book. This script FIRST checks rfid_tbl to find out which kind of
// tag it is, then runs ONLY the matching check, and sends back ONE
// response with a "type" field so the esp32 knows how to read it.

header('Content-Type: application/json');
$ProcessingstartNs = function_exists('hrtime') ? hrtime(true) : null;
$EventId = null;
$EventTransactionActive = false;
const SECURITY_TAG_COOLDOWN_MS = 180000;
require_once __DIR__ . '/assets/dbconnection.php';

// Keep database exceptions fail-closed and return a transport-style response
// so the ESP32 retries the same event instead of treating it as authorization.
set_exception_handler(function (Throwable $Exception): void {
    global $EventId;
    Rollbackeventtransaction();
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
        WHERE rfid_id = ?
          AND completed_at IS NOT NULL
          AND completed_at >= NOW() - INTERVAL 3 MINUTE
          AND completed_at <= NOW()
          AND LOCATE('\"security_alert_stored\":true', response_json) > 0
        ORDER BY completed_at DESC
        LIMIT 1
        FOR UPDATE
    ";
    $Cooldownstmt = $conn->prepare($Cooldownquery);
    $Cooldownstmt->bind_param('s', $Rfidid);
    $Cooldownstmt->execute();
    $Cooldownrow = $Cooldownstmt->get_result()->fetch_assoc();
    $Cooldownstmt->close();

    return $Cooldownrow ? max(0, min(SECURITY_TAG_COOLDOWN_MS, (int)$Cooldownrow['cooldown_remaining_ms'])) : 0;
}

function Sendsecuritycooldownresponse(string $Type, int $CooldownRemainingMs): void {
    Sendresponse([
        'type' => $Type,
        'result' => 'Cooldown',
        'message' => 'A security alert for this RFID was already stored within the 3-minute cooldown.',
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Sendcommunicationfailure('Only POST is allowed.', 405);
    exit;
}

$Rfidid = trim($_POST['rfid_id'] ?? '');
$SubmittedEventId = strtolower(trim($_POST['event_id'] ?? ''));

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

// Claim the event before any business query or side effect. A duplicate
// blocks on the unique key until the first request commits or rolls back.
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('Could not start the event transaction.');
    }
    $EventTransactionActive = true;

    $Claimstmt = $conn->prepare("INSERT IGNORE INTO rfid_event_deduplication_tbl (event_id, rfid_id) VALUES (?, ?)");
    $Claimstmt->bind_param('ss', $EventId, $Rfidid);
    $Claimstmt->execute();
    $IsNewEvent = $conn->affected_rows === 1;
    $Claimstmt->close();

    if (!$IsNewEvent) {
        $Existingstmt = $conn->prepare("SELECT rfid_id, response_json FROM rfid_event_deduplication_tbl WHERE event_id = ? FOR UPDATE");
        $Existingstmt->bind_param('s', $EventId);
        $Existingstmt->execute();
        $Existingrow = $Existingstmt->get_result()->fetch_assoc();
        $Existingstmt->close();

        if (!$Existingrow || $Existingrow['rfid_id'] !== $Rfidid || $Existingrow['response_json'] === null) {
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
// rfid_tbl tells us if the scanned tag belongs to a Student, Faculty, or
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

$Tagtype = $Tagrow['tag_type'];

// Inserts an alert and then fills in the security-number fallback when no
// matching active loan transaction exists. The second update is needed
// because security_num is generated by the insert itself.
function Logsecurityalert(mysqli $conn, string $Rfidid, string $Description, ?string $Activityreference, string $Fallbacksource, int &$CooldownRemainingMs): bool {
    // This function uses the event transaction opened above. Keeping the
    // alert and deduplication result in one transaction prevents replayed
    // requests from creating duplicate security records.
    $CooldownRemainingMs = Findsecurityalertcooldownremaining($conn, $Rfidid);
    if ($CooldownRemainingMs > 0) {
        return false;
    }

    $Logquery = "INSERT INTO security_tbl (rfid_id, activity_reference, description) VALUES (?, 'pending', ?)";
    $Logstmt = $conn->prepare($Logquery);
    $Logstmt->bind_param("ss", $Rfidid, $Description);
    if (!$Logstmt->execute()) {
        $Logstmt->close();
        return false;
    }
    $Securitynum = $conn->insert_id;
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
// STEP 2A: STUDENT OR FACULTY -> ATTENDANCE TIME OUT CHECK
// every exit scan overwrites time_out on that person's most recent
// time_in FROM TODAY, even if time_out was already set earlier today.
// "Invalid Entry" fires only when there is no time_in for today.
// every other column in attendance_tbl is left untouched.
// =====================================================================
if ($Tagtype === 'Student' || $Tagtype === 'Faculty') {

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
        $CooldownRemainingMs = 0;
        if (!Logsecurityalert($conn, $Rfidid, 'Invalid Entry', null, 'attendance', $CooldownRemainingMs)) {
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
    $CooldownRemainingMs = 0;
    if (!Logsecurityalert($conn, $Rfidid, 'Unauthorized Exit', $Activityreference, 'unborrowed', $CooldownRemainingMs)) {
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
        $CooldownRemainingMs = 0;
        if (!Logsecurityalert($conn, $Rfidid, 'Invalid Entry', null, 'attendance', $CooldownRemainingMs)) {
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
               ActiveLoans.student_or_faculty_num, ActiveLoans.loan_status,
               ActiveLoans.date_borrowed
        FROM (
            SELECT 'outside' AS loan_source, transaction_num AS transaction_id,
                   NULL AS borrower_rfid, NULL AS user_type,
                   NULL AS student_or_faculty_num, status AS loan_status, date_borrowed
            FROM outside_transaction_tbl
            WHERE book_id = ? AND status = 'Borrowed' AND date_returned IS NULL
            UNION ALL
            SELECT 'circulation' AS loan_source, transaction_id,
                   borrower_rfid, NULL AS user_type,
                   NULL AS student_or_faculty_num, status AS loan_status, date_borrowed
            FROM circulation_tbl
            WHERE book_id = ? AND status IN ('Borrowed', 'Overdue')
              AND date_returned IS NULL
            UNION ALL
            SELECT 'manual' AS loan_source, transaction_id,
                   NULL AS borrower_rfid, user_type,
                   student_or_faculty_num, status AS loan_status, date_borrowed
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
                   Faculty.faculty_num,
                   Faculty.borrow_limit AS faculty_borrow_limit
            FROM rfid_tbl AS BorrowerRfid
            LEFT JOIN student_tbl AS Student ON Student.rfid_id = BorrowerRfid.rfid_id
            LEFT JOIN faculty_tbl AS Faculty ON Faculty.rfid_id = BorrowerRfid.rfid_id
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
        } elseif ($Borrowertype === 'Faculty') {
            if ($Borrower['faculty_num'] === null) {
                Denybook($conn, $Rfidid, 'Borrower record not found.', $Bookactivityreference);
            }
            $Bornum = $Borrower['faculty_num'];
            $Borrowlimit = $Borrower['faculty_borrow_limit'];
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or faculty.', $Bookactivityreference);
        }
    } else {
        $Borrowertype = $Loan['user_type'];
        $Bornum = $Loan['student_or_faculty_num'];

        if ($Borrowertype === 'Student') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM student_tbl WHERE student_num = ? LIMIT 1";
        } elseif ($Borrowertype === 'Faculty') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM faculty_tbl WHERE faculty_num = ? LIMIT 1";
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or faculty.', $Bookactivityreference);
        }

        $Personstmt = $conn->prepare($Personquery);
        $Personstmt->bind_param("i", $Bornum);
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
             WHERE user_type = ? AND student_or_faculty_num = ?
               AND status = 'Borrowed' AND date_returned IS NULL) AS Total
    ";
    $Loanlimitstmt = $conn->prepare($Loanlimitquery);
    $Loanlimitstmt->bind_param("ssi", $Borrowerrfid, $Borrowertype, $Bornum);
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
