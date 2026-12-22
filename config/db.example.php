<?php
// config/db.example.php
// Copy this file to Config/db.php and fill in your local database & SMTP credentials.
// Never commit Config/db.php to version control (.gitignore excludes it automatically).

date_default_timezone_set('Asia/Colombo');

$host = '127.0.0.1';
$db   = 'vimos';
$user = 'root';
$pass = ''; // Default XAMPP MySQL password is empty
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    exit('Database connection failed.');
}

// Application Base URL (change localhost to your laptop Wi-Fi IPv4 for mobile QR scanning)
define('BASE_URL', 'http://localhost/Vimos/public');

// Outgoing Gmail SMTP Configuration (used by Includes/mailer.php)
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', 'your_email@gmail.com');
define('SMTP_PASS', 'your_16_char_app_password');
define('SMTP_FROM_NAME', 'VimoS Reception');
