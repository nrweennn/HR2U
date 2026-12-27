<?php
$pageTitle = 'Employees';
require_once 'admin_header.php';

$msg = '';
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'employee'");
    $stmt->execute([$id]);
    logActivity($pdo, $_SESSION['user_id'], 'Delete Employee', "Removed employee ID #$id");
    header("Location: admin_employees.php?msg=deleted");
    exit;
}
if (($_GET['msg'] ?? '') === 'deleted') $msg = 'Employee record deleted.';
if (($_GET['msg'] ?? '') === 'added')   $msg = 'New employee added successfully.';
if (($_GET['msg'] ?? '') === 'updated') $msg = 'Employee record updated.';

$search = trim($_GET['search'] ?? '');
$sql = "SELECT u.*, d.department_name FROM users u LEFT JOIN departments d ON u.department_id = d.id WHERE u.role = 'employee'";
$params = [];

if ($search !== '') {
    $sql .= " AND (u.full_name LIKE ? OR u.employee_code LIKE ? OR u.email LIKE ?)";
    $like = "%$search%";
    $params = [$like, $like, $like];
}
$sql .= " ORDER BY u.employee_code ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$employees = $stmt->fetchAll();
?>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>

<div class="card">
    <div class="card-header">
        <h2>Employee Directory</h2>
        <a href="admin_employees_add.php" class="btn btn-gold"><i class='bx bx-user-plus'></i> Add Employee</a>
    </div>

    <form method="GET" style="display:flex; gap:10px; margin-bottom:18px; max-width:420px;">
        <input type="text" name="search" class="form-control" placeholder="Search name, ID, or email..." value="<?= e($search) ?>">
        <button type="submit" class="btn btn-maroon"><i class='bx bx-search'></i></button>
        <?php if ($search !== ''): ?>
            <a href="admin_employees.php" class="btn btn-ghost"><i class='bx bx-reset'></i></a>
        <?php endif; ?>
    </form>

    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Name</th>
                    <th>Department</th>
                    <th>Position</th>
                    <th>Basic Salary</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($employees)): ?>
                    <tr><td colspan="7">No employees found.</td></tr>
                <?php else: ?>
                    <?php foreach ($employees as $emp): ?>
                        <tr>
                            <td><strong><?= e($emp['employee_code']) ?></strong></td>
                            <td>
                                <?= e($emp['full_name']) ?><br>
                                <small style="color:var(--text-muted);"><?= e($emp['email']) ?></small>
                            </td>
                            <td><?= e($emp['department_name'] ?? 'Unassigned') ?></td>
                            <td><?= e($emp['position']) ?></td>
                            <td>RM <?= number_format((float)$emp['basic_salary'], 2) ?></td>
                            <td>
                                <span class="badge <?= $emp['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>">
                                    <?= e($emp['status']) ?>
                                </span>
                            </td>
                            <td>
                                <a href="admin_employees_view.php?id=<?= (int)$emp['id'] ?>" class="btn btn-icon btn-ghost" title="View"><i class='bx bx-show'></i></a>
                                <a href="admin_employees_edit.php?id=<?= (int)$emp['id'] ?>" class="btn btn-icon btn-gold" title="Edit"><i class='bx bx-edit-alt'></i></a>
                                <a href="?delete=<?= (int)$emp['id'] ?>" class="btn btn-icon btn-danger" title="Delete" onclick="return confirm('Delete this employee?')"><i class='bx bx-trash'></i></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'admin_footer.php'; ?>