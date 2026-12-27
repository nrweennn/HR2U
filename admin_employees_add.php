<?php
$pageTitle = 'Add Employee';
require_once 'admin_header.php';

// Fetch the highest existing EMP-XXX number to display the next automated Employee ID
$codeStmt = $pdo->query("
    SELECT MAX(CAST(SUBSTRING(employee_code, 5) AS UNSIGNED))
    FROM users
    WHERE employee_code LIKE 'EMP-%'
");
$maxNum = (int)($codeStmt->fetchColumn() ?? 0);

// Fallback to MAX(id) if existing rows don't follow the EMP-XXX format
if ($maxNum === 0) {
    $maxNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM users")->fetchColumn();
}

$autoEmpId = 'EMP-' . str_pad((string)($maxNum + 1), 3, '0', STR_PAD_LEFT);

$departments = $pdo->query("SELECT * FROM departments ORDER BY department_name ASC")->fetchAll();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code     = trim($_POST['employee_code'] ?? '');
    $name     = trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? 'password123';
    $deptId   = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $position = trim($_POST['position'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $joined   = $_POST['date_joined'] ?? date('Y-m-d');
    $salary   = (float)($_POST['basic_salary'] ?? 0);
    $address  = trim($_POST['address'] ?? '');

    if ($code === '' || $name === '' || $email === '') {
        $error = 'Employee Code, Full Name, and Email are required.';
    } else {
        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("
                INSERT INTO users (employee_code, full_name, email, password, role, department_id, position, phone, address, date_joined, basic_salary, status)
                VALUES (?, ?, ?, ?, 'employee', ?, ?, ?, ?, ?, ?, 'active')
            ");
            $stmt->execute([$code, $name, $email, $hash, $deptId, $position, $phone, $address, $joined, $salary]);

            logActivity($pdo, $_SESSION['user_id'], 'Add Employee', "Created employee $name ($code)");
            header("Location: admin_employees.php?msg=added");
            exit;
        } catch (PDOException $e) {
            $error = 'Employee Code or Email already exists.';
        }
    }
}
?>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header">
        <h2>Register New Employee</h2>
        <a href="admin_employees.php" class="btn btn-ghost"><i class='bx bx-arrow-back'></i> Back</a>
    </div>

    <form method="POST">
        <div class="form-grid">
            <div class="form-group">
                <label for="employee_code">Employee ID (Auto-Generated)</label>
                <input type="text"
                    id="employee_code"
                    name="employee_code"
                    class="form-control"
                    value="<?= e($autoEmpId) ?>"
                    readonly
                    style="font-weight:700; color:var(--gold-bright); cursor:not-allowed; opacity:0.9;">
            </div>
            <div class="form-group">
                <label>Full Name *</label>
                <input type="text" name="full_name" class="form-control" required>
            </div>
            <div class="form-group">
                <label>Email Address *</label>
                <input type="email" name="email" class="form-control" placeholder="name@gmail.com" required>
            </div>
            <div class="form-group">
                <label>Temporary Password *</label>
                <input type="text" name="password" class="form-control" value="password123" required>
            </div>
            <div class="form-group">
                <label>Department</label>
                <select name="department_id" class="form-control">
                    <option value="">-- Select Department --</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int)$d['id'] ?>"><?= e($d['department_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Position / Job Title</label>
                <input type="text" name="position" class="form-control">
            </div>
            <div class="form-group">
                <label>Phone Number</label>
                <input type="text" name="phone" class="form-control" placeholder="012-3456789">
            </div>
            <div class="form-group">
                <label>Date Joined</label>
                <input type="date" name="date_joined" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="form-group">
                <label>Basic Salary (RM)</label>
                <input type="number" step="0.01" name="basic_salary" class="form-control" value="3000.00">
            </div>
        </div>

        <div class="form-group">
            <label>Home Address</label>
            <textarea name="address" class="form-control" rows="2"></textarea>
        </div>

        <button type="submit" class="btn btn-gold"><i class='bx bx-save'></i> Save Employee</button>
    </form>
</div>

<?php require_once 'admin_footer.php'; ?>