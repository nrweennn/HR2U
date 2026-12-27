<?php
// config.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set timezone (Malaysia / Kuala Lumpur)
date_default_timezone_set('Asia/Kuala_Lumpur');

// Database Credentials (Default XAMPP/Laragon local settings)
define('DB_HOST', 'localhost');
define('DB_NAME', 'hr2u_db');
define('DB_USER', 'root');
define('DB_PASS', '');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

/**
 * Log user actions and source page into activity_logs table
 */
function logActivity(PDO $pdo, ?int $userId, string $action, string $description, ?string $pageName = null): void {
    $ip   = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
    $page = $pageName ?? basename($_SERVER['PHP_SELF'] ?? 'unknown');
    $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, action, page_name, description, ip_address) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$userId, $action, $page, $description, $ip]);
}

/**
 * Helper to safely escape HTML output
 */
function e(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Route Guards
 */
function requireAdmin(): void {
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
        header("Location: admin_login.php");
        exit;
    }
}

function requireEmployee(): void {
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'employee') {
        header("Location: login.php");
        exit;
    }
}

// Gmail SMTP Settings (Google App Password)
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', 'nurazrynnm@gmail.com');
define('SMTP_PASS', 'cnfo hquz lova kifu'); // Paste 16-character App Password with NO spaces
define('SMTP_FROM_NAME', 'HR2U Admin - Nur Azrin Azwa');

?>