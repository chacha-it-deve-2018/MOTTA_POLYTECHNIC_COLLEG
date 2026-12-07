<?php
$DB_HOST = 'mysql-chalachew.alwaysdata.net';
$DB_USER = 'chalachew';
$DB_PASS = 'Chacha_12@com';
$DB_NAME = 'chalachew_motta_poly';
$conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
if ($conn->connect_error) { die("DB Connection failed: " . $conn->connect_error); }
$conn->set_charset("utf8mb4");
