<?php
$host = "mysql-chalachew.alwaysdata.net";
$user = "chalachew";
$pass = "Chacha_12@com";
$dbname = "chalachew_poly";

$conn = new mysqli($host, $user, $pass, $dbname);
if ($conn->connect_errno) {
    die("Database connection failed: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");

if (!function_exists("e")) {
    function e($val) {
        return htmlspecialchars((string)($val ?? ""), ENT_QUOTES, "UTF-8");
    }
}
