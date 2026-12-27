<?php
require_once 'config.php';

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    header("Location: " . ($_SESSION['role'] === 'admin' ? 'admin_dashboard.php' : 'emp_dashboard.php'));
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = 'Please enter both your work email and password.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role = 'employee' LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['status'] !== 'active') {
                $error = 'Your employee account is currently inactive. Please contact HR.';
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id']         = $user['id'];
                $_SESSION['full_name']       = $user['full_name'];
                $_SESSION['email']           = $user['email'];
                $_SESSION['role']            = $user['role'];
                $_SESSION['profile_picture'] = $user['profile_picture'] ?? null;

                logActivity($pdo, (int)$user['id'], 'Login', 'Employee logged into the Staff Portal.');
                header("Location: emp_dashboard.php");
                exit;
            }
        } else {
            $error = 'Invalid employee email or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="manifest" href="mobile.json">
    <meta name="theme-color" content="#1e3a8a">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <title>Employee Portal Login - HR2U</title>
    <link rel="stylesheet" href="auth.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
</head>
<body class="emp-bg emp-theme">
    <script>if(localStorage.getItem('hr2u_theme')==='light')document.body.classList.add('light-mode');</script>

    <!-- Top-Right Controls: Portal Switcher + Light/Dark Mode Toggle -->
    <div style="position:fixed; top:20px; right:24px; z-index:50; display:flex; align-items:center; gap:10px;">
        <button type="button" id="authThemeToggle" title="Toggle Light / Dark Mode"
                style="width:40px; height:40px; border-radius:50%; border:1px solid var(--border-gold); background:var(--pill-bg); color:var(--gold-bright); cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:1.15rem; box-shadow:0 4px 14px rgba(0,0,0,0.22); backdrop-filter:blur(10px);">
            <i class='bx bx-sun' id="authThemeIcon"></i>
        </button>
        
        <a href="admin_login.php" title="Switch to Admin Console"
           style="height:40px; padding:0 15px; border-radius:999px; border:1px solid var(--border-gold); background:var(--pill-bg); color:var(--text-main); text-decoration:none; font-family:'Inter',sans-serif; font-size:0.82rem; font-weight:600; display:inline-flex; align-items:center; gap:7px; box-shadow:0 4px 14px rgba(0,0,0,0.22); backdrop-filter:blur(10px); transition:all 0.2s ease;">
            <i class='bx bx-shield-alt-2' style="color:var(--gold-bright); font-size:1.05rem;"></i>
            <span>ADMIN PORTAL</span>
        </a>
    </div>

    <div class="auth-container">
        <div class="auth-card">
            <div class="auth-header">
                <div class="role-badge">
                     <div class="role-chip"><i class='bx bx-shield-alt-2'></i> Employee HR Manager</div>
                </div>
                <div class="brand">HR2U</div>
                <p>Sign in to access your attendance, leave &amp; payslips</p>
            </div>

            <?php if ($error): ?>
                <div class="alert-danger">
                    <i class='bx bx-error-circle'></i> <?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">
                <div class="form-group">
                    <label for="email">Email Address</label>
                    <div class="input-wrap">
                        <i class='bx bx-envelope'></i>
                        <input type="email" id="email" name="email" class="form-control" placeholder="@gmail.com" required value="<?= e($_POST['email'] ?? '') ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrap">
                        <i class='bx bx-lock-alt'></i>
                        <input type="password" id="password" name="password" class="form-control" placeholder="••••••••" required>
                    </div>
                </div>

                <button type="submit" class="btn-submit">
                    <i class='bx bx-log-in-circle'></i>
                    <span>Access Employee Portal</span>
                </button>
            </form>
            <div class="auth-footer">
            An admin? <a href="admin_login.php"> Admin Portal <i class='bx bx-right-arrow-alt'></i></a>
        </div>
        </div>
    </div>

    <script>
        (function() {
            const body = document.body;
            const btn  = document.getElementById('authThemeToggle');
            const icon = document.getElementById('authThemeIcon');

            function syncIcon() {
                icon.className = body.classList.contains('light-mode') ? 'bx bx-moon' : 'bx bx-sun';
            }
            syncIcon();

            btn.addEventListener('click', () => {
                body.classList.toggle('light-mode');
                localStorage.setItem('hr2u_theme', body.classList.contains('light-mode') ? 'light' : 'dark');
                syncIcon();
            });
        })();
    </script>
</body>
</html>