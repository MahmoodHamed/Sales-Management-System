<?php
// Database connection settings
$host = 'localhost'; // Database host
$user = 'mahmood'; // Database username
$password = 'sdklvn'; // Database password
$dbname = 'Salesdb'; // Database name

// Function to connect to the database
function dbConnect() {
    global $host, $user, $password, $dbname;
    
    $conn = new mysqli($host, $user, $password, $dbname);
    
    // Check connection
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    
    return $conn;
}


function getUsernameByRoleAndPassword($role, $password, $conn) {
    // نحضر اسم المستخدم المرتبط بهذا الدور وكلمة المرور
    $stmt = $conn->prepare("SELECT username FROM users WHERE role = ? AND password = ?");
    $stmt->bind_param("ss", $role, $password);
    $stmt->execute();
    $result = $stmt->get_result();

    // إذا وجدنا سطرًا، نرجع الاسم
    if ($row = $result->fetch_assoc()) {
        return $row['username'];
    }

    return false; // في حالة عدم التطابق
}


?>