<?php
date_default_timezone_set('Asia/Manila');
$conn = mysqli_connect("localhost", "u115680687_reads", "T1m_#M04mot-0nZ3|4r6.CPT", "u115680687_library");

if (!$conn) {
    die("ERROR! " . mysqli_connect_error());
}
$conn->query("SET time_zone = '+08:00'");
?>