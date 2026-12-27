<?php
// includes/admin_header.php
require_once 'config.php';
requireAdmin();

$currentPage  = basename($_SERVER['PHP_SELF']);
$pageTitle    = $pageTitle ?? 'Admin Console';
$adminInitial = strtoupper(substr($_SESSION['full_name'] ?? 'A', 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="manifest" href="mobile.json">
    <meta name="theme-color" content="#1e3a8a">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <title><?= e($pageTitle) ?> - HR2U</title>
    <link rel="stylesheet" href="style.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
</head>
<body>
    <!-- Mobile Backdrop Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <aside class="sidebar" id="adminSidebar">
        <div class="sidebar-brand" style="display:flex; align-items:center; justify-content:space-between;">
            <div>HR2U <span>Admin</span></div>
            <button type="button" id="mobileCloseBtn" class="mobile-only-btn" aria-label="Close Menu">
                <i class='bx bx-x'></i>
            </button>
        </div>
        <ul class="sidebar-nav">
            <li><a href="admin_dashboard.php" class="<?= $currentPage === 'admin_dashboard.php' ? 'active' : '' ?>"><i class='bx bx-grid-alt'></i><span>Dashboard</span></a></li>
            <li><a href="admin_departments.php" class="<?= $currentPage === 'admin_departments.php' ? 'active' : '' ?>"><i class='bx bx-buildings'></i><span>Departments</span></a></li>
            <li><a href="admin_employees.php" class="<?= in_array($currentPage, ['admin_employees.php', 'admin_employees_add.php', 'admin_employees_edit.php', 'admin_employees_view.php']) ? 'active' : '' ?>"><i class='bx bx-group'></i><span>Employees</span></a></li>
            <li><a href="admin_attend.php" class="<?= $currentPage === 'admin_attend.php' ? 'active' : '' ?>"><i class='bx bx-time-five'></i><span>Attendance</span></a></li>
            <li><a href="admin_leave.php" class="<?= $currentPage === 'admin_leave.php' ? 'active' : '' ?>"><i class='bx bx-calendar-minus'></i><span>Leave Requests</span></a></li>
            <li><a href="admin_salary.php" class="<?= $currentPage === 'admin_salary.php' ? 'active' : '' ?>"><i class='bx bx-wallet'></i><span>Payroll / Salary</span></a></li>
            <li><a href="admin_announcements.php" class="<?= $currentPage === 'admin_announcements.php' ? 'active' : '' ?>"><i class='bx bx-broadcast'></i><span>Announcements</span></a></li>
            <li><a href="admin_activity_logs.php" class="<?= $currentPage === 'admin_activity_logs.php' ? 'active' : '' ?>"><i class='bx bx-history'></i><span>Activity Logs</span></a></li>
        </ul>
        <div class="sidebar-footer">
            <a href="logout.php" class="btn-logout"><i class='bx bx-log-out'></i><span>Logout</span></a>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar">
            <div style="display:flex; align-items:center; gap:12px;">
                <button type="button" id="mobileMenuBtn" class="mobile-only-btn" aria-label="Open Menu">
                    <i class='bx bx-menu'></i>
                </button>
                <h1><?= e($pageTitle) ?></h1>
            </div>

            <div style="display:flex; align-items:center; gap:10px;">
                <button type="button" id="themeToggle" class="btn btn-icon btn-gold" title="Toggle Light / Dark Mode">
                    <i class='bx bx-sun' id="themeIcon"></i>
                </button>
                <a href="admin_profile.php" class="user-pill <?= $currentPage === 'admin_profile.php' ? 'active' : '' ?>" style="text-decoration:none;" title="My Profile">
                    <?php if (!empty($_SESSION['profile_picture'])): ?>
                        <img src="<?= e($_SESSION['profile_picture']) ?>" alt="Avatar" class="user-avatar">
                    <?php else: ?>
                        <div class="user-avatar"><?= $adminInitial ?? 'A' ?></div>
                    <?php endif; ?>
                    <span class="user-pill-name"><?= e($_SESSION['full_name']) ?></span>
                </a>
            </div>
        </header>
        <main class="content">