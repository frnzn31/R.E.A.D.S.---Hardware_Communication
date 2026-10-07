<?php
// exit_rfid.php
// One rfid reader at the exit gate scans either a person (student/faculty)
// or a book. This script FIRST checks rfid_tbl to find out which kind of
// tag it is, then runs ONLY the matching check, and sends back ONE
// response with a "type" field so the esp32 knows how to read it.

header('Content-Type: application/json');
require_once __DIR__ . '/dbconnection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['type' => 'unknown', 'result' => 'Failed', 'message' => 'Only post allowed.']);
    exit;
}

$Rfidid = trim($_POST['rfid_id'] ?? '');

if ($Rfidid === '') {
    echo json_encode(['type' => 'unknown', 'result' => 'Failed', 'message' => 'No rfid_id sent.']);
    exit;
}

// =====================================================================
// STEP 1: FIND OUT WHAT KIND OF TAG THIS IS
// rfid_tbl tells us if the scanned tag belongs to a Student, Faculty, or
// a Book, plus whether its Active. This is what decides which check
// below actually runs.
// =====================================================================
$Tagquery = "SELECT tag_type, status FROM rfid_tbl WHERE rfid_id = ? LIMIT 1";
$Tagstmt = $conn->prepare($Tagquery);
$Tagstmt->bind_param("s", $Rfidid);
$Tagstmt->execute();
$Tagresult = $Tagstmt->get_result();

if ($Tagresult->num_rows === 0) {
    echo json_encode(['type' => 'unknown', 'result' => 'Failed', 'message' => 'RFID tag is not registered.']);
    $Tagstmt->close();
    $conn->close();
    exit;
}

$Tagrow = $Tagresult->fetch_assoc();
$Tagstmt->close();

if (strtolower($Tagrow['status']) !== 'active') {
    echo json_encode(['type' => 'unknown', 'result' => 'Failed', 'message' => 'RFID tag is inactive.']);
    $conn->close();
    exit;
}

$Tagtype = $Tagrow['tag_type'];

// =====================================================================
// STEP 2A: STUDENT OR FACULTY -> ATTENDANCE TIME OUT CHECK
// every exit scan overwrites time_out on that person's most recent
// time_in FROM TODAY - it does not matter if time_out was already set
// earlier today, scanning again just replaces it with the new time.
// "Invalid Entry" only fires if there is no time_in at all for today.
// every other column in attendance_tbl is left untouched.
// =====================================================================
if ($Tagtype === 'Student' || $Tagtype === 'Faculty') {

    $Checkquery = "
        SELECT attendance_id
        FROM attendance_tbl
        WHERE rfid_id = ?
          AND DATE(time_in) = CURDATE()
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
            echo json_encode(['type' => 'attendance', 'result' => 'Success', 'message' => 'Time out recorded successfully.']);
        } else {
            echo json_encode(['type' => 'attendance', 'result' => 'Failed', 'message' => 'Could not update time out.']);
        }
        $Updatestmt->close();

    } else {
        // no time_in at all today for this card
        echo json_encode(['type' => 'attendance', 'result' => 'Invalid', 'message' => 'No time in record found for today. Invalid Entry.']);
    }

    $Checkstmt->close();
    $conn->close();
    exit;
}

// =====================================================================
// shared by every denial in the book branch below: logs the scan to
// security_tbl as an Unauthorized Exit, sends the denial to the esp32
// (which is what triggers its buzzer), then stops the script. defined
// once here so none of the checks below have to repeat this.
// =====================================================================
function Denybook($conn, $Rfidid, $Reason) {
    $Logquery = "INSERT INTO security_tbl (rfid_id, description) VALUES (?, 'Unauthorized Exit')";
    $Logstmt = $conn->prepare($Logquery);
    $Logstmt->bind_param("s", $Rfidid);
    $Logstmt->execute();
    $Logstmt->close();

    echo json_encode(['type' => 'book', 'result' => 'Unauthorized', 'message' => $Reason]);
    $conn->close();
    exit;
}

// =====================================================================
// STEP 2B: BOOK -> full exit gate validation
// =====================================================================
if ($Tagtype === 'Book') {

    // ---- 1. book must exist and be a Home Use item ----
    $Bookquery = "SELECT book_id, loan_type FROM book_tbl WHERE rfid_id = ? LIMIT 1";
    $Bookstmt = $conn->prepare($Bookquery);
    $Bookstmt->bind_param("s", $Rfidid);
    $Bookstmt->execute();
    $Bookresult = $Bookstmt->get_result();

    if ($Bookresult->num_rows === 0) {
        Denybook($conn, $Rfidid, 'Book record not found.');
    }

    $Book = $Bookresult->fetch_assoc();
    $Bookstmt->close();
    $Bookid = $Book['book_id'];

    if ($Book['loan_type'] !== 'Home Use') {
        Denybook($conn, $Rfidid, 'This book is Library Use only.');
    }

    // ---- 2. an active outside transaction for this book is an instant deny ----
    $Outsidequery = "SELECT transaction_num FROM outside_transaction_tbl WHERE book_id = ? AND status = 'Borrowed' LIMIT 1";
    $Outsidestmt = $conn->prepare($Outsidequery);
    $Outsidestmt->bind_param("i", $Bookid);
    $Outsidestmt->execute();
    $Outsideresult = $Outsidestmt->get_result();

    if ($Outsideresult->num_rows > 0) {
        Denybook($conn, $Rfidid, 'This book has an active outside transaction.');
    }
    $Outsidestmt->close();

    // ---- 2b. must have EXACTLY one active campus transaction, in either table ----
    $Circquery = "SELECT transaction_id, borrower_rfid FROM circulation_tbl WHERE book_id = ? AND status = 'Borrowed' AND date_returned IS NULL";
    $Circstmt = $conn->prepare($Circquery);
    $Circstmt->bind_param("i", $Bookid);
    $Circstmt->execute();
    $Circresult = $Circstmt->get_result();
    $Circcount = $Circresult->num_rows;

    $Manualquery = "SELECT transaction_id, user_type, student_or_faculty_num FROM manual_transaction_tbl WHERE book_id = ? AND status = 'Borrowed' AND date_returned IS NULL";
    $Manualstmt = $conn->prepare($Manualquery);
    $Manualstmt->bind_param("i", $Bookid);
    $Manualstmt->execute();
    $Manualresult = $Manualstmt->get_result();
    $Manualcount = $Manualresult->num_rows;

    if (($Circcount + $Manualcount) !== 1) {
        Denybook($conn, $Rfidid, 'No single active campus transaction found for this book.');
    }

    // ---- 3. identify the borrower from whichever table had the one active row ----
    if ($Circcount === 1) {

        $Circrow = $Circresult->fetch_assoc();
        $Circstmt->close();
        $Manualstmt->close();

        $Borrowerrfid = $Circrow['borrower_rfid'];

        $Typequery = "SELECT tag_type FROM rfid_tbl WHERE rfid_id = ? LIMIT 1";
        $Typestmt = $conn->prepare($Typequery);
        $Typestmt->bind_param("s", $Borrowerrfid);
        $Typestmt->execute();
        $Typeresult = $Typestmt->get_result();

        if ($Typeresult->num_rows === 0) {
            Denybook($conn, $Rfidid, 'Borrower tag not found.');
        }
        $Borrowertype = $Typeresult->fetch_assoc()['tag_type'];
        $Typestmt->close();

        if ($Borrowertype === 'Student') {
            $Personquery = "SELECT student_num AS num, borrow_limit FROM student_tbl WHERE rfid_id = ? LIMIT 1";
        } elseif ($Borrowertype === 'Faculty') {
            $Personquery = "SELECT faculty_num AS num, borrow_limit FROM faculty_tbl WHERE rfid_id = ? LIMIT 1";
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or faculty.');
        }

        $Personstmt = $conn->prepare($Personquery);
        $Personstmt->bind_param("s", $Borrowerrfid);
        $Personstmt->execute();
        $Personresult = $Personstmt->get_result();

        if ($Personresult->num_rows === 0) {
            Denybook($conn, $Rfidid, 'Borrower record not found.');
        }
        $Person = $Personresult->fetch_assoc();
        $Personstmt->close();

        $Bornum = $Person['num'];
        $Borrowlimit = $Person['borrow_limit'];

    } else {

        $Manualrow = $Manualresult->fetch_assoc();
        $Circstmt->close();
        $Manualstmt->close();

        $Borrowertype = $Manualrow['user_type'];
        $Bornum = $Manualrow['student_or_faculty_num'];

        if ($Borrowertype === 'Student') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM student_tbl WHERE student_num = ? LIMIT 1";
        } elseif ($Borrowertype === 'Faculty') {
            $Personquery = "SELECT rfid_id, borrow_limit FROM faculty_tbl WHERE faculty_num = ? LIMIT 1";
        } else {
            Denybook($conn, $Rfidid, 'Borrower tag is not a student or faculty.');
        }

        $Personstmt = $conn->prepare($Personquery);
        $Personstmt->bind_param("i", $Bornum);
        $Personstmt->execute();
        $Personresult = $Personstmt->get_result();

        if ($Personresult->num_rows === 0) {
            Denybook($conn, $Rfidid, 'Borrower record not found.');
        }
        $Person = $Personresult->fetch_assoc();
        $Personstmt->close();

        $Borrowerrfid = $Person['rfid_id'];
        $Borrowlimit = $Person['borrow_limit'];
    }

    // ---- 4. borrower's total active campus loans (both tables, both loan types,
    //         including the book just scanned since its one of these active rows)
    //         must not exceed their borrow_limit ----
    $Circactivequery = "SELECT COUNT(*) AS Total FROM circulation_tbl WHERE borrower_rfid = ? AND status = 'Borrowed' AND date_returned IS NULL";
    $Circactivestmt = $conn->prepare($Circactivequery);
    $Circactivestmt->bind_param("s", $Borrowerrfid);
    $Circactivestmt->execute();
    $Circactivecount = (int) $Circactivestmt->get_result()->fetch_assoc()['Total'];
    $Circactivestmt->close();

    $Manualactivequery = "SELECT COUNT(*) AS Total FROM manual_transaction_tbl WHERE user_type = ? AND student_or_faculty_num = ? AND status = 'Borrowed' AND date_returned IS NULL";
    $Manualactivestmt = $conn->prepare($Manualactivequery);
    $Manualactivestmt->bind_param("si", $Borrowertype, $Bornum);
    $Manualactivestmt->execute();
    $Manualactivecount = (int) $Manualactivestmt->get_result()->fetch_assoc()['Total'];
    $Manualactivestmt->close();

    $Totalloans = $Circactivecount + $Manualactivecount;

    if ($Totalloans > (int) $Borrowlimit) {
        Denybook($conn, $Rfidid, 'Borrower has exceeded their borrowing limit.');
    }

    // ---- 5. every check passed, the book can leave ----
    echo json_encode(['type' => 'book', 'result' => 'Success', 'message' => 'Exit authorized.']);
    $conn->close();
    exit;
}

// =====================================================================
// FALLBACK: tag_type was something we dont recognize
// =====================================================================
echo json_encode(['type' => 'unknown', 'result' => 'Failed', 'message' => 'Unrecognized tag type.']);
$conn->close();
?>