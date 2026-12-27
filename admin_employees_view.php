<?php
$pageTitle = 'Employee Profile';
require_once 'admin_header.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("
    SELECT u.*, d.department_name 
    FROM users u 
    LEFT JOIN departments d ON u.department_id = d.id 
    WHERE u.id = ? AND u.role = 'employee'
");
$stmt->execute([$id]);
$emp = $stmt->fetch();

if (!$emp) {
    header("Location: admin_employees.php");
    exit;
}
?>

<div class="card">
    <div class="card-header">
        <h2><?= e($emp['full_name']) ?> (<?= e($emp['employee_code']) ?>)</h2>
        <div style="display:flex; gap:8px;">
            <a href="admin_employees_edit.php?id=<?= (int)$emp['id'] ?>" class="btn btn-gold"><i class='bx bx-edit-alt'></i> Edit</a>
            <a href="admin_employees.php" class="btn btn-ghost"><i class='bx bx-arrow-back'></i> Back</a>
        </div>
    </div>

    <div class="table-responsive">
        <table>
            <tr><th style="width:220px;">Full Name</th><td><?= e($emp['full_name']) ?></td></tr>
            <tr><th>Employee Code</th><td><?= e($emp['employee_code']) ?></td></tr>
            <tr><th>Email Address</th><td><?= e($emp['email']) ?></td></tr>
            <tr><th>Department</th><td><?= e($emp['department_name'] ?? 'Unassigned') ?></td></tr>
            <tr><th>Position</th><td><?= e($emp['position']) ?></td></tr>
            <tr><th>Phone</th><td><?= e($emp['phone']) ?></td></tr>
            <tr><th>Date Joined</th><td><?= e($emp['date_joined']) ?></td></tr>
            <tr><th>Basic Salary</th><td>RM <?= number_format((float)$emp['basic_salary'], 2) ?></td></tr>
            <tr><th>Status</th><td><span class="badge <?= $emp['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>"><?= e($emp['status']) ?></span></td></tr>
            <tr><th>Address</th><td><?= e($emp['address']) ?></td></tr>
        </table>
    </div>
</div>

<?php require_once 'admin_footer.php'; ?>