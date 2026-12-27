<?php
$pageTitle = 'Admin Profile';
require_once 'admin_header.php';

$adminId = (int)$_SESSION['user_id'];
$msg = '';
$err = '';

// Fetch latest admin record
$stmt = $pdo->prepare("
    SELECT u.*, d.department_name 
    FROM users u 
    LEFT JOIN departments d ON u.department_id = d.id 
    WHERE u.id = ? AND u.role = 'admin'
");
$stmt->execute([$adminId]);
$admin = $stmt->fetch();

if (!$admin) {
    header("Location: logout.php");
    exit;
}

// Ensure profile picture upload directory exists
$uploadDir = 'uploads/profile_pictures/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// 1. Update Personal Info & Profile Picture
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    $fullName = trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $address  = trim($_POST['address'] ?? '');
    $picPath  = $admin['profile_picture'];

    if ($fullName === '' || $email === '') {
        $err = 'Full Name and Email Address are required.';
    } else {
        // Handle Avatar Upload
        if (!empty($_FILES['profile_picture']['name']) && $_FILES['profile_picture']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['profile_picture']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $newFile = 'admin_' . $adminId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $target  = $uploadDir . $newFile;
                if (move_uploaded_file($_FILES['profile_picture']['tmp_name'], $target)) {
                    $picPath = $target;
                }
            } else {
                $err = 'Invalid image format. Allowed: JPG, PNG, WEBP.';
            }
        }

        if ($err === '') {
            try {
                $upd = $pdo->prepare("
                    UPDATE users 
                    SET full_name = ?, email = ?, phone = ?, address = ?, profile_picture = ? 
                    WHERE id = ?
                ");
                $upd->execute([$fullName, $email, $phone, $address, $picPath, $adminId]);

                // Sync session variables
                $_SESSION['full_name']       = $fullName;
                $_SESSION['email']           = $email;
                $_SESSION['profile_picture'] = $picPath;

                logActivity($pdo, $adminId, 'Edit Profile', 'Updated administrator profile details.');
                $msg = 'Administrator profile updated successfully.';

                // Refresh local array
                $stmt->execute([$adminId]);
                $admin = $stmt->fetch();
            } catch (PDOException $e) {
                $err = 'Email address is already in use by another account.';
            }
        }
    }
}

// 2. Change Password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    $currentPass = $_POST['current_password'] ?? '';
    $newPass     = $_POST['new_password'] ?? '';
    $confirmPass = $_POST['confirm_password'] ?? '';

    if (!password_verify($currentPass, $admin['password'])) {
        $err = 'Current password is incorrect.';
    } elseif (strlen($newPass) < 6) {
        $err = 'New password must be at least 6 characters.';
    } elseif ($newPass !== $confirmPass) {
        $err = 'New password and confirmation do not match.';
    } else {
        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$newHash, $adminId]);

        logActivity($pdo, $adminId, 'Change Password', 'Administrator changed account password.');
        $msg = 'Password updated successfully.';
    }
}

$initial = strtoupper(substr($admin['full_name'], 0, 1));
?>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>

<!-- Profile Identity Header Card -->
<div class="card">
    <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:18px;">
        <div style="display:flex; align-items:center; gap:18px;">
            <?php if (!empty($admin['profile_picture'])): ?>
                <img src="<?= e($admin['profile_picture']) ?>" alt="Admin Avatar"
                     style="width:74px; height:74px; border-radius:50%; object-fit:cover; border:2px solid var(--gold-bright);">
            <?php else: ?>
                <div style="width:74px; height:74px; border-radius:50%; background:var(--maroon-primary); color:var(--gold-bright); border:2px solid var(--gold-bright); display:flex; align-items:center; justify-content:center; font-family:'Orbitron',sans-serif; font-size:1.7rem; font-weight:800;">
                    <?= $initial ?>
                </div>
            <?php endif; ?>

            <div>
                <h2 style="font-size:1.2rem; color:var(--gold-bright); margin-bottom:4px;"><?= e($admin['full_name']) ?></h2>
                <p style="font-size:0.86rem; color:var(--text-muted);">
                    <?= e($admin['position'] ?? 'HR Administrator') ?> • <?= e($admin['department_name'] ?? 'Human Resources') ?>
                </p>
                <div style="margin-top:6px; display:flex; gap:8px; flex-wrap:wrap;">
                    <span class="badge badge-info"><?= e($admin['employee_code']) ?></span>
                    <span class="badge badge-success"><?= e($admin['status']) ?></span>
                </div>
            </div>
        </div>

        <div style="font-size:0.82rem; color:var(--text-muted); text-align:right;">
            <div>Member Since: <strong style="color:var(--text-main);"><?= e($admin['date_joined'] ?? '-') ?></strong></div>
            <div style="margin-top:4px;">Access Role: <strong style="color:var(--gold-bright);">SYSTEM ADMIN</strong></div>
        </div>
    </div>
</div>

<!-- Edit Profile Details Card -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-id-card'></i> Personal & Account Information</h2>
    </div>

    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="update_profile">

        <div class="form-grid">
            <div class="form-group">
                <label>Full Name *</label>
                <input type="text" name="full_name" class="form-control" required value="<?= e($admin['full_name']) ?>">
            </div>

            <div class="form-group">
                <label>Email Address *</label>
                <input type="email" name="email" class="form-control" required value="<?= e($admin['email']) ?>">
            </div>

            <div class="form-group">
                <label>Phone Number</label>
                <input type="text" name="phone" class="form-control" value="<?= e($admin['phone'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label>Update Profile Picture</label>
                <input type="file" name="profile_picture" class="form-control" accept="image/jpeg,image/png,image/webp">
            </div>
        </div>

        <div class="form-group">
            <label>Address</label>
            <textarea name="address" class="form-control" rows="2"><?= e($admin['address'] ?? '') ?></textarea>
        </div>

        <button type="submit" class="btn btn-gold"><i class='bx bx-save'></i> Save Profile</button>
    </form>
</div>

<!-- Security / Change Password Card -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-shield-quarter'></i> Security & Password</h2>
    </div>

    <form method="POST">
        <input type="hidden" name="action" value="change_password">

        <div class="form-grid">
            <div class="form-group">
                <label>Current Password *</label>
                <input type="password" name="current_password" class="form-control" placeholder="••••••••" required>
            </div>

            <div class="form-group">
                <label>New Password *</label>
                <input type="password" name="new_password" class="form-control" placeholder="Min. 6 characters" required>
            </div>

            <div class="form-group">
                <label>Confirm New Password *</label>
                <input type="password" name="confirm_password" class="form-control" placeholder="••••••••" required>
            </div>
        </div>

        <button type="submit" class="btn btn-maroon"><i class='bx bx-key'></i> Update Password</button>
    </form>
</div>


<?php require_once 'admin_footer.php'; ?>