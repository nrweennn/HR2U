<?php
require_once 'config.php';

if (isset($_SESSION['user_id'])) {
    header("Location: " . ($_SESSION['role'] === 'admin' ? 'admin_dashboard.php' : 'emp_dashboard.php'));
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = 'Please enter both admin email and password.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role = 'admin' LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['status'] !== 'active') {
                $error = 'This administrator account is disabled.';
            } else {
                $_SESSION['user_id']         = $user['id'];
                $_SESSION['full_name']       = $user['full_name'];
                $_SESSION['email']           = $user['email'];
                $_SESSION['role']            = $user['role'];
                $_SESSION['profile_picture'] = $user['profile_picture'];

                logActivity($pdo, $user['id'], 'Admin Login', 'Administrator logged into the Command Console.');
                header("Location: admin_dashboard.php");
                exit;
            }
        } else {
            $error = 'Invalid administrator credentials.';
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
    <title>Admin Console Login - HR2U</title>
    <link rel="stylesheet" href="auth.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
</head>
<body class="admin-bg">
    <div class="hud-controls">
        <button type="button" id="themeToggle" class="hud-pill icon-only" title="Toggle Light / Dark Mode">
            <i class='bx bx-sun' id="themeIcon"></i>
        </button>
        <a href="login.php" class="hud-pill" title="Switch to Employee Portal">
            <i class='bx bx-user'></i> Employee Portal
        </a>
    </div>

    <div class="auth-card admin-mode">
        <div class="auth-header">
            <div class="role-chip"><i class='bx bx-shield-alt-2'></i> Command Console</div>
            <div class="brand">HR2U</div>
            <p>Executive Human Resource Control</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST" action="">
            <div class="form-group">
                <label for="email">Administrator Email</label>
                <div class="input-wrap">
                    <i class='bx bx-envelope'></i>
                    <input type="email" id="email" name="email" class="form-control" placeholder="nurazrynnm@gmail.com" required value="<?= e($_POST['email'] ?? '') ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="password">Security Password</label>
                <div class="input-wrap">
                    <i class='bx bx-key'></i>
                    <input type="password" id="password" name="password" class="form-control" placeholder="••••••••" required>
                </div>
            </div>

            <button type="submit" class="btn-submit">
                    <i class='bx bx-log-in-circle'></i>
                    <span>Access Admin Portal</span>
            </button>
        </form>

        <div class="auth-footer">
            Staff member sign-in? <a href="login.php">Employee Portal <i class='bx bx-right-arrow-alt'></i></a>
        </div>
    </div>

    <script>
        (function() {
            const body = document.body;
            const toggleBtn = document.getElementById('themeToggle');
            const icon = document.getElementById('themeIcon');

            function applyTheme(mode) {
                if (mode === 'light') {
                    body.classList.add('light-mode');
                    icon.className = 'bx bx-moon';
                } else {
                    body.classList.remove('light-mode');
                    icon.className = 'bx bx-sun';
                }
            }

            applyTheme(localStorage.getItem('hr2u_theme') || 'dark');

            toggleBtn.addEventListener('click', () => {
                const next = body.classList.contains('light-mode') ? 'dark' : 'light';
                localStorage.setItem('hr2u_theme', next);
                applyTheme(next);
            });
        })();
    </script>
</body>
</html>