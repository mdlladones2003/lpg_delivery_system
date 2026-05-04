<?php
define('BASE_URL', 'http://localhost/lpg_delivery_system/');
define('BASE_PATH', __DIR__ . '/../');

// Database credentials (XAMPP defaults)
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');          // XAMPP default: no password
define('DB_NAME', 'lpg_delivery_system');
 
// Mysqli connection
$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
 
if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}
 
$conn->set_charset("utf8mb4");
 
// Session start (once, globally)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
