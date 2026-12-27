<?php
$pageTitle = 'Departments';
require_once 'admin_header.php';

$msg = '';
$err = '';

// Add or Update Department
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $name = trim($_POST['department_name'] ?? '');
    $desc = trim($_POST['description'] ?? '');

    if ($action === 'add' && $name !== '') {
        try {
            $stmt = $pdo->prepare("INSERT INTO departments (department_name, description) VALUES (?, ?)");
            $stmt->execute([$name, $desc]);
            logActivity($pdo, $_SESSION['user_id'], 'Create Department', "Added department: $name");
            $msg = 'Department created successfully.';
        } catch (PDOException $e) {
            $err = 'Department name already exists.';
        }
    } elseif ($action === 'edit' && $name !== '') {
        $id = (int)$_POST['id'];
        $stmt = $pdo->prepare("UPDATE departments SET department_name = ?, description = ? WHERE id = ?");
        $stmt->execute([$name, $desc, $id]);
        logActivity($pdo, $_SESSION['user_id'], 'Update Department', "Updated department ID #$id ($name)");
        $msg = 'Department updated.';
    }
}

// Delete Department
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("DELETE FROM departments WHERE id = ?");
    $stmt->execute([$id]);
    logActivity($pdo, $_SESSION['user_id'], 'Delete Department', "Deleted department ID #$id");
    header("Location: admin_departments.php?deleted=1");
    exit;
}

if (isset($_GET['deleted'])) $msg = 'Department removed.';

$editDept = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM departments WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $editDept = $stmt->fetch();
}

$departments = $pdo->query("
    SELECT d.*, COUNT(u.id) AS emp_count 
    FROM departments d 
    LEFT JOIN users u ON d.id = u.department_id AND u.role = 'employee'
    GROUP BY d.id 
    ORDER BY d.department_name ASC
")->fetchAll();
?>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
    <div class="card">
    <div class="card-header">
        <h2><?= $editDept ? 'Edit Department' : 'New Department' ?></h2>
        <?php if ($editDept): ?>
            <a href="admin_departments.php" class="btn btn-ghost"><i class='bx bx-x'></i> Cancel</a>
        <?php endif; ?>
    </div>
    <form method="POST" action="admin_departments.php">
        <input type="hidden" name="action" value="<?= $editDept ? 'edit' : 'add' ?>">
        <?php if ($editDept): ?>
            <input type="hidden" name="id" value="<?= (int)$editDept['id'] ?>">
        <?php endif; ?>

        <div class="form-grid">
            <div class="form-group">
                <label>Department Name</label>
                <input type="text" name="department_name" class="form-control" required value="<?= e($editDept['department_name'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label>Description</label>
                <input type="text" name="description" class="form-control" value="<?= e($editDept['description'] ?? '') ?>">
            </div>
        </div>
        <button type="submit" class="btn btn-gold">
            <i class='bx <?= $editDept ? 'bx-check' : 'bx-plus' ?>'></i>
            <?= $editDept ? 'Update' : 'Add Department' ?>
        </button>
    </form>
</div>

<div class="card">
    <div class="card-header">
        <h2>All Departments</h2>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Description</th>
                    <th>Employees</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($departments as $dept): ?>
                    <tr>
                        <td><strong><?= e($dept['department_name']) ?></strong></td>
                        <td><?= e($dept['description']) ?></td>
                        <td><span class="badge badge-info"><?= (int)$dept['emp_count'] ?> Staff</span></td>
                        <td>
                            <a href="?edit=<?= (int)$dept['id'] ?>" class="btn btn-icon btn-gold" title="Edit"><i class='bx bx-edit-alt'></i></a>
                            <a href="?delete=<?= (int)$dept['id'] ?>" class="btn btn-icon btn-danger" title="Delete" onclick="return confirm('Delete this department?')"><i class='bx bx-trash'></i></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'admin_footer.php'; ?>