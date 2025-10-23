<?php
// Configuration settings for the application

// Database connection parameters
define('DB_HOST', 'localhost');
define('DB_USER', 'mahmood');
define('DB_PASS', 'sdklvn');
define('DB_NAME', 'Salesdb');

// Other global settings
define('SITE_NAME', 'نظام إدارة مبيعات فريحة');
define('BASE_URL', 'http://localhost/sales-management-system/');

function generateBarcode() {
    // توليد باركود مكون من 6 أرقام عشوائية
    return str_pad(strval(rand(0, 999999)), 6, '0', STR_PAD_LEFT);
}


// دالة لتنسيق العملة بالدينار العراقي
function formatIQD($amount) {
    return number_format($amount, 0, '.', ',') . ' د.ع';
}

?>