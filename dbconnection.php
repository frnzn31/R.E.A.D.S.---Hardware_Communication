<?php
$conn = mysqli_connect("localhost", "u115680687_reads", "T1m_#M04mot-0nZ3|4r6.CPT", "u115680687_library");

if (!$conn) {
    die("ERROR! " . mysqli_connect_error());
}

echo "Database connection successful!";
?>