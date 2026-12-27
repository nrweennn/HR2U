<?php
$pageTitle = 'Edit Employee';
require_once 'admin_header.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'employee'");
$stmt->execute([$id]);
$emp = $stmt->fetch();

if (!$emp) {
    header("Location: admin_employees.php");
    exit;
}

$departments = $pdo->query("SELECT * FROM departments ORDER BY department_name ASC")->fetchAll();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code     = trim($_POST['employee_code'] ?? '');
    $name     = trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $deptId   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $position = trim($_POST['position'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $joined   = $_POST['date_joined'] ?? null;
    $salary   = (float)($_POST['basic_salary'] ?? 0);
    $status   = $_POST['status'] ?? 'active';
    $address  = trim($_POST['address'] ?? '');

    try {
        $sql = "UPDATE users SET employee_code=?, full_name=?, email=?, department_id=?, position=?, phone=?, date_joined=?, basic_salary=?, status=?, address=? WHERE id=?";
        $pdo->prepare($sql)->execute([$code, $name, $email, $deptId, $position, $phone, $joined, $salary, $status, $address, $id]);

        if (!empty($_POST['new_password'])) {
            $hash = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password=? WHERE id=?")->execute([$hash, $id]);
        }

        logActivity($pdo, $_SESSION['user_id'], 'Edit Employee', "Updated profile for $name ($code)");
        header("Location: admin_employees.php?msg=updated");
        exit;
    } catch (PDOException $e) {
        $error = 'Failed to update. Code or email may already be in use.';
    }
}
?>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header">
        <h2>Edit Employee: <?= e($emp['full_name']) ?></h2>
        <a href="admin_employees.php" class="btn btn-ghost"><i class='bx bx-arrow-back'></i> Back</a>
    </div>

    <form method="POST">
        <div class="form-grid">
            <div class="form-group">
                <label>Employee Code</label>
                <input type="text" name="employee_code" class="form-control" value="<?= e($emp['employee_code']) ?>" required>
            </div>
            <div class="form-group">
                <label>Full Name</label>
                <input type="text" name="full_name" class="form-control" value="<?= e($emp['full_name']) ?>" required>
            </div>
            <div class="form-group">
                <label>Email Address</label>
                <input type="email" name="email" class="form-control" value="<?= e($emp['email']) ?>" required>
            </div>
            <div class="form-group">
                <label>Reset Password (leave blank to keep)</label>
                <input type="password" name="new_password" class="form-control" placeholder="••••••••">
            </div>
            <div class="form-group">
                <label>Department</label>
                <select name="department_id" class="form-control">
                    <option value="">-- Unassigned --</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= $emp['department_id'] == $d['id'] ? 'selected' : '' ?>>
                            <?= e($d['department_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Position</label>
                <input type="text" name="position" class="form-control" value="<?= e($emp['position']) ?>">
            </div>
            <div class="form-group">
                <label>Phone</label>
                <input type="text" name="phone" class="form-control" value="<?= e($emp['phone']) ?>">
            </div>
            <div class="form-group">
                <label>Date Joined</label>
                <input type="date" name="date_joined" class="form-control" value="<?= e($emp['date_joined']) ?>">
            </div>
            <div class="form-group">
                <label>Basic Salary (RM)</label>
                <input type="number" step="0.01" name="basic_salary" class="form-control" value="<?= e($emp['basic_salary']) ?>">
            </div>
            <div class="form-group">
                <label>Account Status</label>
                <select name="status" class="form-control">
                    <option value="active" <?= $emp['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $emp['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label>Address</label>
            <textarea name="address" class="form-control" rows="2"><?= e($emp['address']) ?></textarea>
        </div>

        <button type="submit" class="btn btn-gold"><i class='bx bx-check'></i> Save Changes</button>
    </form>
</div>

<?php require_once 'admin_footer.php'; ?>