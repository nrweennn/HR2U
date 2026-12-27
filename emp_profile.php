<?php
$pageTitle = 'My Profile';
require_once 'emp_header.php';

$userId  = (int)$_SESSION['user_id'];
$success = '';
$error   = '';

// Fetch fresh employee details with department name
$stmt = $pdo->prepare("
    SELECT u.*, d.department_name 
    FROM users u 
    LEFT JOIN departments d ON u.department_id = d.id 
    WHERE u.id = ? 
    LIMIT 1
");
$stmt->execute([$userId]);
$emp = $stmt->fetch();

if (!$emp) {
    header("Location: logout.php");
    exit;
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Update Personal Info & Avatar
    if ($action === 'update_profile') {
        $fullName = trim($_POST['full_name'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');

        if ($fullName === '') {
            $error = 'Full name cannot be empty.';
        } else {
            $avatarPath = $emp['profile_picture'];

            // Handle optional profile picture upload
            if (!empty($_FILES['profile_picture']['name'])) {
                $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
                $fileType     = $_FILES['profile_picture']['type'];
                $fileSize     = $_FILES['profile_picture']['size'];

                if (!in_array($fileType, $allowedTypes, true)) {
                    $error = 'Only JPG, PNG, or WEBP images are allowed.';
                } elseif ($fileSize > 3 * 1024 * 1024) {
                    $error = 'Profile picture must be under 3MB.';
                } else {
                    $uploadDir = __DIR__ . '/uploads/avatars/';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    $ext      = pathinfo($_FILES['profile_picture']['name'], PATHINFO_EXTENSION);
                    $fileName = 'emp_' . $userId . '_' . time() . '.' . strtolower($ext);
                    $destPath = $uploadDir . $fileName;

                    if (move_uploaded_file($_FILES['profile_picture']['tmp_name'], $destPath)) {
                        // Delete old local avatar if it exists
                        if (!empty($avatarPath) && str_starts_with($avatarPath, 'uploads/avatars/') && file_exists(__DIR__ . '/' . $avatarPath)) {
                            @unlink(__DIR__ . '/' . $avatarPath);
                        }
                        $avatarPath = 'uploads/avatars/' . $fileName;
                    } else {
                        $error = 'Failed to upload profile image.';
                    }
                }
            }

            if ($error === '') {
                $upd = $pdo->prepare("UPDATE users SET full_name = ?, phone = ?, profile_picture = ? WHERE id = ?");
                $upd->execute([$fullName, $phone, $avatarPath, $userId]);

                // Refresh session values immediately
                $_SESSION['full_name']       = $fullName;
                $_SESSION['profile_picture'] = $avatarPath;

                logActivity($pdo, $userId, 'Profile Update', 'Employee updated personal profile details.');
                $success = 'Your profile has been updated successfully.';

                // Reload updated record
                $stmt->execute([$userId]);
                $emp = $stmt->fetch();
            }
        }
    }

    // 2. Change Account Password
    if ($action === 'change_password') {
        $currentPass = $_POST['current_password'] ?? '';
        $newPass     = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        if ($currentPass === '' || $newPass === '' || $confirmPass === '') {
            $error = 'Please fill in all password fields.';
        } elseif (!password_verify($currentPass, $emp['password'])) {
            $error = 'Current password is incorrect.';
        } elseif (strlen($newPass) < 6) {
            $error = 'New password must be at least 6 characters long.';
        } elseif ($newPass !== $confirmPass) {
            $error = 'New password and confirmation do not match.';
        } else {
            $hashed = password_hash($newPass, PASSWORD_DEFAULT);
            $pwStmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $pwStmt->execute([$hashed, $userId]);

            logActivity($pdo, $userId, 'Password Change', 'Employee updated account password.');
            $success = 'Your password has been changed successfully.';
        }
    }
}

$initial = strtoupper(substr($emp['full_name'], 0, 1));
?>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <?= e($success) ?></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <?= e($error) ?></div>
<?php endif; ?>

<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap:22px; align-items:start;">

    <!-- Left Column: Digital Employee ID Card -->
    <div class="card" style="text-align:center;">
        <div style="margin-bottom:16px; display:flex; justify-content:center;">
            <?php if (!empty($emp['profile_picture'])): ?>
                <img src="<?= e($emp['profile_picture']) ?>" alt="Profile Picture"
                     style="width:110px; height:110px; border-radius:50%; object-fit:cover; border:3px solid var(--cyan-accent); box-shadow:0 0 22px rgba(56,189,248,0.35);">
            <?php else: ?>
                <div style="width:110px; height:110px; border-radius:50%; background:linear-gradient(135deg, var(--blue-primary), var(--cyan-accent)); color:#ffffff; font-family:'Plus Jakarta Sans',sans-serif; font-size:2.4rem; font-weight:800; display:flex; align-items:center; justify-content:center; border:3px solid var(--cyan-accent); box-shadow:0 0 22px rgba(56,189,248,0.35);">
                    <?= $initial ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="welcome-badge" style="margin-bottom:10px;">
            <i class='bx bx-badge-check'></i> <?= e($emp['employee_code'] ?? 'STAFF') ?>
        </div>

        <h2 style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.3rem; font-weight:700; margin-bottom:4px;">
            <?= e($emp['full_name']) ?>
        </h2>
        <p style="color:var(--cyan-accent); font-weight:600; font-size:0.9rem; margin-bottom:18px;">
            <?= e($emp['position'] ?? 'Staff Member') ?>
        </p>

        <div style="text-align:left; background:var(--bg-input); border:1px solid var(--border-blue); border-radius:10px; padding:14px 16px; display:flex; flex-direction:column; gap:10px; font-size:0.86rem;">
            <div style="display:flex; justify-content:space-between;">
                <span style="color:var(--text-muted);">Department</span>
                <strong><?= e($emp['department_name'] ?? 'Unassigned') ?></strong>
            </div>
            <div style="display:flex; justify-content:space-between;">
                <span style="color:var(--text-muted);">Work Email</span>
                <strong><?= e($emp['email']) ?></strong>
            </div>
            <div style="display:flex; justify-content:space-between;">
                <span style="color:var(--text-muted);">Date Joined</span>
                <?php $joined = $emp['join_date'] ?? $emp['created_at'] ?? null; ?>
                <strong><?= !empty($joined) ? date('d M Y', strtotime($joined)) : 'N/A' ?></strong>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <span style="color:var(--text-muted);">Account Status</span>
                <span class="badge <?= $emp['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>">
                    <?= e($emp['status']) ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Right Column: Profile Settings & Password Forms -->
    <div style="grid-column: span 2; min-width:300px;">

        <!-- Personal Details Form -->
        <div class="card">
            <div class="card-header">
                <h2><i class='bx bx-user-pin'></i> Personal Details &amp; Avatar</h2>
            </div>

            <form method="POST" action="" enctype="multipart/form-data">
                <input type="hidden" name="action" value="update_profile">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="full_name">Full Name</label>
                        <input type="text" id="full_name" name="full_name" class="form-control" required value="<?= e($emp['full_name']) ?>">
                    </div>

                    <div class="form-group">
                        <label for="phone">Phone Number</label>
                        <input type="text" id="phone" name="phone" class="form-control" placeholder="e.g. +60 12-345 6789" value="<?= e($emp['phone'] ?? '') ?>">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label>Official Work Email (Read-Only)</label>
                        <input type="email" class="form-control" value="<?= e($emp['email']) ?>" disabled style="opacity:0.72; cursor:not-allowed;">
                    </div>

                    <div class="form-group">
                        <label for="profile_picture">Update Profile Picture (JPG, PNG, WEBP • Max 3MB)</label>
                        <input type="file" id="profile_picture" name="profile_picture" class="form-control" accept="image/jpeg,image/png,image/webp">
                    </div>
                </div>

                <div style="margin-top:8px;">
                    <button type="submit" class="btn btn-primary">
                        <i class='bx bx-save'></i> Save Profile Changes
                    </button>
                </div>
            </form>
        </div>

        <!-- Change Password Form -->
        <div class="card">
            <div class="card-header">
                <h2><i class='bx bx-lock-alt'></i> Security &amp; Password</h2>
            </div>

            <form method="POST" action="">
                <input type="hidden" name="action" value="change_password">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="current_password">Current Password</label>
                        <input type="password" id="current_password" name="current_password" class="form-control" placeholder="••••••••" required>
                    </div>

                    <div class="form-group">
                        <label for="new_password">New Password (Min. 6 Characters)</label>
                        <input type="password" id="new_password" name="new_password" class="form-control" placeholder="••••••••" required>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">Confirm New Password</label>
                        <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="••••••••" required>
                    </div>
                </div>

                <div style="margin-top:8px;">
                    <button type="submit" class="btn btn-accent">
                        <i class='bx bx-key'></i> Update Password
                    </button>
                </div>
            </form>
        </div>

    </div>
</div>


<?php require_once 'emp_footer.php'; ?>