<?php
// Configuration settings for the application (example)
// Copy this file to config.php and fill in your local settings.

// Database connection parameters
define('DB_HOST', 'localhost');
define('DB_USER', 'your_db_username');
define('DB_PASS', 'your_db_password');
define('DB_NAME', 'your_db_name');

// Other global settings
define('SITE_NAME', 'Sales Management System');
// Update BASE_URL to your local/production base URL
define('BASE_URL', 'http://localhost/sales-management-system/');

function generateBarcode() {
    // Generate a 6-digit random barcode
    return str_pad(strval(rand(0, 999999)), 6, '0', STR_PAD_LEFT);
}

function formatIQD($amount) {
    return number_format($amount, 0, '.', ',') . ' IQD';
}
