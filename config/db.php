<?php
$host = "mysql-chalachew.alwaysdata.net";
$user = "chalachew";
$pass = "Chacha_12@com";
$db   = "chalachew_motta_poly";

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die("Database connection failed: " . htmlspecialchars($conn->connect_error));
}
$conn->set_charset("utf8mb4");
