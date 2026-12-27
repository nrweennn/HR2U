<?php
// includes/emp_header.php
require_once 'config.php';
requireEmployee();

$currentPage = basename($_SERVER['PHP_SELF']);
$pageTitle = $pageTitle ?? 'Employee Portal';
$empInitial = strtoupper(substr($_SESSION['full_name'] ?? 'E', 0, 1));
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
    <link rel="stylesheet" href="emp_style.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
</head>
<body>
    <script>if(localStorage.getItem('hr2u_theme')==='light')document.body.classList.add('light-mode');</script>

    <!-- Backdrop overlay to close sidebar on outside tap -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <aside class="sidebar" id="empSidebar">
        <div class="sidebar-brand">
            <div>HR2U <span>Staff</span></div>
            <button type="button" id="mobileCloseBtn" class="mobile-only-btn" aria-label="Close Menu">
                <i class='bx bx-x'></i>
            </button>
        </div>
        <ul class="sidebar-nav">
            <li><a href="emp_dashboard.php" class="<?= $currentPage === 'emp_dashboard.php' ? 'active' : '' ?>"><i class='bx bx-grid-alt'></i><span>Dashboard</span></a></li>
            <li><a href="emp_attend.php" class="<?= $currentPage === 'emp_attend.php' ? 'active' : '' ?>"><i class='bx bx-time-five'></i><span>My Attendance</span></a></li>
            <li><a href="emp_leave.php" class="<?= $currentPage === 'emp_leave.php' ? 'active' : '' ?>"><i class='bx bx-calendar-plus'></i><span>Apply Leave</span></a></li>
            <li><a href="emp_salary.php" class="<?= $currentPage === 'emp_salary.php' ? 'active' : '' ?>"><i class='bx bx-receipt'></i><span>My Payslips</span></a></li>
            <li><a href="emp_announcement.php" class="<?= $currentPage === 'emp_announcement.php' ? 'active' : '' ?>"><i class='bx bx-broadcast'></i><span>Announcements</span></a></li>
        </ul>
        <div class="sidebar-footer">
            <a href="logout.php" class="btn-logout"><i class='bx bx-log-out'></i><span>Logout</span></a>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar">
            <div style="display:flex; align-items:center; gap:12px; min-width:0;">
                <button type="button" id="mobileMenuBtn" class="mobile-only-btn" aria-label="Open Navigation">
                    <i class='bx bx-menu'></i>
                </button>
                <h1><?= e($pageTitle) ?></h1>
            </div>

            <div style="display:flex; align-items:center; gap:10px; flex-shrink:0;">
                <button type="button" id="themeToggle" class="btn btn-icon btn-gold" title="Toggle Light / Dark Mode">
                    <i class='bx bx-sun' id="themeIcon"></i>
                </button>
                <a href="emp_profile.php" class="user-pill user-pill-icon-only <?= $currentPage === 'emp_profile.php' ? 'active' : '' ?>" title="<?= e($_SESSION['full_name']) ?> - My Profile">
                    <?php if (!empty($_SESSION['profile_picture'])): ?>
                        <img src="<?= e($_SESSION['profile_picture']) ?>" alt="Profile" class="user-avatar">
                    <?php else: ?>
                        <div class="user-avatar"><?= $empInitial ?></div>
                    <?php endif; ?>
                </a>
            </div>
        </header>
        <main class="content">