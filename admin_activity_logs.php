<?php
$pageTitle = 'System Activity Logs';
require_once 'admin_header.php';

$adminId = (int)$_SESSION['user_id'];
$success = '';

// Optional: Clear logs older than 30 days to keep the table fast
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'prune_logs') {
    $pdo->exec("DELETE FROM activity_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    logActivity($pdo, $adminId, 'Pruned Logs', 'Cleared system activity logs older than 30 days.');
    $success = 'Activity logs older than 30 days have been cleared.';
}

// Search & Role Filter
$search = trim($_GET['q'] ?? '');
$roleFilter = $_GET['role'] ?? '';

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(u.full_name LIKE ? OR l.action LIKE ? OR l.description LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if (in_array($roleFilter, ['admin', 'employee'], true)) {
    $where[] = "u.role = ?";
    $params[] = $roleFilter;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Fetch latest 100 logs (fast indexed query, no heavy GROUP BY chart queries)
$stmt = $pdo->prepare("
    SELECT l.id, l.action, l.description, l.created_at, u.full_name, u.employee_code, u.role
    FROM activity_logs l
    LEFT JOIN users u ON l.user_id = u.id
    $whereSql
    ORDER BY l.created_at DESC
    LIMIT 100
");
$stmt->execute($params);
$logs = $stmt->fetchAll();

$totalLogs = (int)$pdo->query("SELECT COUNT(*) FROM activity_logs")->fetchColumn();
?>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <span><?= e($success) ?></span></div>
<?php endif; ?>

<div class="card">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <div>
            <h2><i class='bx bx-history'></i> System Audit &amp; Activity Logs</h2>
            <p style="font-size:0.82rem; color:var(--text-muted); margin-top:2px;">
                Showing latest <?= count($logs) ?> of <?= number_format($totalLogs) ?> recorded system events
            </p>
        </div>

        <form method="POST" action="" onsubmit="return confirm('Delete activity logs older than 30 days?');">
            <input type="hidden" name="action" value="prune_logs">
            <button type="submit" class="btn btn-ghost" style="font-size:0.8rem; padding:7px 13px;">
                <i class='bx bx-trash'></i> Clear Logs &gt; 30 Days
            </button>
        </form>
    </div>

    <!-- Lightweight Filter Bar -->
    <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:16px;">
        <input type="text"
               name="q"
               class="form-control"
               placeholder="Search by user, action, or details..."
               value="<?= e($search) ?>"
               style="max-width:300px;">

        <select name="role" class="form-control" style="max-width:170px;">
            <option value="">All Roles</option>
            <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin Only</option>
            <option value="employee" <?= $roleFilter === 'employee' ? 'selected' : '' ?>>Employee Only</option>
        </select>

        <button type="submit" class="btn btn-gold" style="padding:8px 16px;">
            <i class='bx bx-search'></i> Filter
        </button>

        <?php if ($search !== '' || $roleFilter !== ''): ?>
            <a href="admin_activity_logs.php" class="btn btn-ghost" style="padding:8px 14px;">Reset</a>
        <?php endif; ?>
    </form>

    <!-- Full-Width Audit Table -->
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th style="width:170px;">Timestamp</th>
                    <th style="width:210px;">User</th>
                    <th style="width:110px;">Role</th>
                    <th style="width:180px;">Action</th>
                    <th>Activity Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="5" style="text-align:center; padding:28px; color:var(--text-muted);">
                            No activity logs found matching your filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td style="font-size:0.82rem; color:var(--text-muted); white-space:nowrap;">
                                <?= date('d M Y, h:i A', strtotime($log['created_at'])) ?>
                            </td>
                            <td>
                                <strong><?= e($log['full_name'] ?? 'System') ?></strong>
                                <?php if (!empty($log['employee_code'])): ?>
                                    <div style="font-size:0.75rem; color:var(--text-muted);"><?= e($log['employee_code']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (($log['role'] ?? '') === 'admin'): ?>
                                    <span class="badge badge-warning">Admin</span>
                                <?php else: ?>
                                    <span class="badge badge-info">Employee</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span style="font-weight:600; color:var(--gold-bright);">
                                    <?= e($log['action']) ?>
                                </span>
                            </td>
                            <td style="font-size:0.86rem;">
                                <?= e($log['description'] ?? '') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once 'admin_footer.php'; ?>