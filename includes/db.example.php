<?php
// Database connection settings (example)
// Copy this file to db.php and fill in your local settings.

$host = 'localhost'; // Database host
$user = 'your_db_username'; // Database username
$password = 'your_db_password'; // Database password
$dbname = 'your_db_name'; // Database name

function dbConnect() {
    global $host, $user, $password, $dbname;

    $conn = new mysqli($host, $user, $password, $dbname);

    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }

    return $conn;
}
