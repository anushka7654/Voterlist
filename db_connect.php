<?php
// Pure DB connection file. Do NOT include this file from itself.
// Update credentials if needed.
$servername = 'localhost';
$username   = 'root';
$password   = '1234';
$dbname     = 'voter_new';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli($servername, $username, $password, $dbname);
$conn->set_charset('utf8mb4');
?>
