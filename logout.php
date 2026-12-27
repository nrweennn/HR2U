<?php
require_once 'config.php';

$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$role   = $_SESSION['role'] ?? 'employee';

// Record logout activity before destroying the session
if ($userId !== null) {
    $actionLabel = ($role === 'admin') ? 'Admin Logout' : 'Logout';
    $descLabel   = ($role === 'admin')
        ? 'Administrator logged out of the Command Console.'
        : 'Employee logged out of the Employee Portal.';

    logActivity($pdo, $userId, $actionLabel, $descLabel);
}

// Clear all session variables
$_SESSION = [];

// Delete the session cookie if active
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// Destroy the session completely
session_destroy();

// Redirect back to the appropriate portal login page
$redirect = ($role === 'admin') ? 'admin_login.php' : 'login.php';
header("Location: " . $redirect);
exit;