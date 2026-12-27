<?php
$pageTitle = 'System Overview';
require_once 'admin_header.php';

$today = date('Y-m-d');

// 1. Core KPI Metrics
$totalEmployees = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'employee' AND status = 'active'")->fetchColumn();
$totalDepts     = (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn();

$presentStmt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE attendance_date = ? AND status IN ('present', 'late')");
$presentStmt->execute([$today]);
$presentToday = (int)$presentStmt->fetchColumn();

$pendingLeaves = (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'")->fetchColumn();

// 2. Single-Query 7-Day Attendance Breakdown (On-Time vs Late)
$att7Stmt = $pdo->query("
    SELECT attendance_date,
           SUM(status = 'present') AS on_time_cnt,
           SUM(status = 'late') AS late_cnt
    FROM attendance
    WHERE attendance_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY attendance_date
");
$attMap = [];
foreach ($att7Stmt->fetchAll() as $row) {
    $attMap[$row['attendance_date']] = [
        'present' => (int)$row['on_time_cnt'],
        'late'    => (int)$row['late_cnt']
    ];
}

$days7 = [];
$maxDaily = 1;
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $p = $attMap[$d]['present'] ?? 0;
    $l = $attMap[$d]['late'] ?? 0;
    $maxDaily = max($maxDaily, $p, $l);
    $days7[] = [
        'label'   => date('D', strtotime($d)),
        'date'    => date('d M', strtotime($d)),
        'present' => $p,
        'late'    => $l,
        'isToday' => ($d === $today)
    ];
}

// 3. Staff Count by Department
$deptStats = $pdo->query("
    SELECT d.department_name, COUNT(u.id) AS emp_count
    FROM departments d
    LEFT JOIN users u ON u.department_id = d.id AND u.role = 'employee' AND u.status = 'active'
    GROUP BY d.id, d.department_name
    ORDER BY emp_count DESC, d.department_name ASC
")->fetchAll();

// 4. Recent Leave Applications (Compact 5 rows)
$recentLeaves = $pdo->query("
    SELECT lr.id, lr.leave_type, lr.start_date, lr.end_date, lr.total_days, lr.status,
           u.full_name, u.employee_code
    FROM leave_requests lr
    JOIN users u ON lr.user_id = u.id
    ORDER BY lr.created_at DESC
    LIMIT 5
")->fetchAll();

// 5. Minimalist Recent Activity Logs (Uses employee_code instead of full_name)
$recentLogs = $pdo->query("
    SELECT al.action, al.page_name, al.created_at,
           u.employee_code, u.full_name
    FROM activity_logs al
    LEFT JOIN users u ON al.user_id = u.id
    ORDER BY al.created_at DESC
    LIMIT 6
")->fetchAll();
?>

<style>
/* Minimalist Dashboard Layout Enhancements */
.dash-welcome {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    padding: 16px 20px;
    margin-bottom: 20px;
    border-radius: 12px;
    background: linear-gradient(135deg, rgba(136, 19, 55, 0.28), rgba(24, 10, 16, 0.65));
    border: 1px solid rgba(212, 175, 55, 0.25);
}
.dash-welcome h2 {
    margin: 0;
    font-size: 1.15rem;
    color: var(--gold-bright, #facc15);
}
.dash-welcome p {
    margin: 3px 0 0;
    font-size: 0.82rem;
    color: var(--text-muted);
}
.welcome-clock-box {
    text-align: right;
}
.live-clock {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--gold-bright, #facc15);
    letter-spacing: 0.5px;
}
.live-date {
    font-size: 0.76rem;
    color: var(--text-muted);
}

.dash-grid-2 {
    display: grid;
    grid-template-columns: 1.25fr 1fr;
    gap: 20px;
    margin-bottom: 20px;
}
.dash-grid-bottom {
    display: grid;
    grid-template-columns: 1.35fr 1fr;
    gap: 20px;
}

/* Pure CSS 7-Day Bar Chart */
.css-bar-chart {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 10px;
    align-items: end;
    height: 185px;
    padding-top: 18px;
}
.bar-day-col {
    display: flex;
    flex-direction: column;
    align-items: center;
    height: 100%;
    justify-content: flex-end;
}
.bar-pair {
    display: flex;
    align-items: flex-end;
    gap: 4px;
    height: 135px;
    width: 100%;
    justify-content: center;
}
.bar-col {
    width: 12px;
    border-radius: 4px 4px 0 0;
    min-height: 4px;
    position: relative;
    transition: height 0.25s ease;
}
.bar-col.present { background: linear-gradient(180deg, #e11d48, #881337); }
.bar-col.late    { background: linear-gradient(180deg, #facc15, #b48a3e); }
.bar-day-label {
    margin-top: 8px;
    font-size: 0.74rem;
    font-weight: 600;
    color: var(--text-muted);
}
.bar-day-col.today .bar-day-label {
    color: var(--gold-bright, #facc15);
}

/* Department Progress Bars */
.dept-row {
    margin-bottom: 12px;
}
.dept-row:last-child { margin-bottom: 0; }
.dept-row-top {
    display: flex;
    justify-content: space-between;
    font-size: 0.82rem;
    margin-bottom: 5px;
}
.dept-track {
    height: 7px;
    background: rgba(255, 255, 255, 0.08);
    border-radius: 999px;
    overflow: hidden;
}
.dept-fill {
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #9f1239, #eab308);
}

/* Minimalist Emp ID Pill & Compact Table */
.emp-id-pill {
    display: inline-block;
    font-family: 'Consolas', 'Courier New', monospace;
    font-size: 0.75rem;
    font-weight: 700;
    letter-spacing: 0.4px;
    padding: 2px 7px;
    border-radius: 5px;
    background: rgba(212, 175, 55, 0.14);
    color: var(--gold-bright, #facc15);
    border: 1px solid rgba(212, 175, 55, 0.32);
    white-space: nowrap;
}
.compact-table th,
.compact-table td {
    padding: 9px 10px;
    font-size: 0.82rem;
    vertical-align: middle;
}

@media (max-width: 1024px) {
    .dash-grid-2,
    .dash-grid-bottom {
        grid-template-columns: 1fr;
    }
    .welcome-clock-box { text-align: left; }
}
</style>

<!-- Compact Welcome Strip -->
<div class="dash-welcome">
    <div>
        <h2>Welcome back, <?= e($_SESSION['full_name'] ?? 'Admin') ?></h2>
        <p>Workforce attendance, leave approvals, and live system telemetry at a glance.</p>
    </div>
    <div class="welcome-clock-box">
        <div class="live-clock" id="liveClock"><?= date('h:i:s A') ?></div>
        <div class="live-date"><?= date('l, d F Y') ?></div>
    </div>
</div>

<!-- 4 KPI Stat Cards -->
<div class="stats-grid" style="margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-label">Active Employees</div>
        <div class="stat-value"><?= $totalEmployees ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Present Today</div>
        <div class="stat-value"><?= $presentToday ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Pending Leaves</div>
        <div class="stat-value"><?= $pendingLeaves ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Departments</div>
        <div class="stat-value"><?= $totalDepts ?></div>
    </div>
</div>

<!-- Analytics Row: 7-Day Attendance + Department Headcount -->
<div class="dash-grid-2">
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-bar-chart-alt-2'></i> 7-Day Attendance</h2>
            <div style="display:flex; gap:12px; font-size:0.75rem; color:var(--text-muted);">
                <span><span style="display:inline-block;width:9px;height:9px;background:#e11d48;border-radius:2px;margin-right:4px;"></span>On-Time</span>
                <span><span style="display:inline-block;width:9px;height:9px;background:#facc15;border-radius:2px;margin-right:4px;"></span>Late</span>
            </div>
        </div>

        <div class="css-bar-chart">
            <?php foreach ($days7 as $d): ?>
                <?php
                $pPct = round(($d['present'] / $maxDaily) * 100);
                $lPct = round(($d['late'] / $maxDaily) * 100);
                ?>
                <div class="bar-day-col <?= $d['isToday'] ? 'today' : '' ?>" title="<?= e($d['date']) ?>: <?= $d['present'] ?> On-Time, <?= $d['late'] ?> Late">
                    <div class="bar-pair">
                        <div class="bar-col present" style="height: <?= max(4, $pPct) ?>%;"></div>
                        <div class="bar-col late" style="height: <?= max(4, $lPct) ?>%;"></div>
                    </div>
                    <span class="bar-day-label"><?= e($d['label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-buildings'></i> Staff by Department (<?= $totalDepts ?>)</h2>
            <a href="admin_departments.php" class="btn btn-ghost" style="padding:5px 10px; font-size:0.78rem;">Manage</a>
        </div>

        <?php if (empty($deptStats)): ?>
            <p style="color:var(--text-muted); font-size:0.84rem;">No departments configured.</p>
        <?php else: ?>
            <?php foreach ($deptStats as $dept): ?>
                <?php
                $cnt = (int)$dept['emp_count'];
                $pct = $totalEmployees > 0 ? round(($cnt / $totalEmployees) * 100) : 0;
                ?>
                <div class="dept-row">
                    <div class="dept-row-top">
                        <span><?= e($dept['department_name']) ?></span>
                        <strong style="color:var(--gold-bright, #facc15);"><?= $cnt ?> <small style="color:var(--text-muted); font-weight:400;">(<?= $pct ?>%)</small></strong>
                    </div>
                    <div class="dept-track">
                        <div class="dept-fill" style="width: <?= $pct ?>%;"></div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Bottom Operational Row: Recent Leave Applications + Minimalist Activity Logs -->
<div class="dash-grid-bottom">
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-calendar-minus'></i> Recent Leave Requests</h2>
            <a href="admin_leave.php" class="btn btn-gold" style="padding:5px 11px; font-size:0.78rem;">Manage All</a>
        </div>
        <div class="table-responsive">
            <table class="compact-table">
                <thead>
                    <tr>
                        <th>Emp ID</th>
                        <th>Type</th>
                        <th>Dates</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentLeaves)): ?>
                        <tr><td colspan="4" style="color:var(--text-muted);">No leave applications found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentLeaves as $leave): ?>
                            <?php
                            $badge = $leave['status'] === 'approved' ? 'badge-success'
                                   : ($leave['status'] === 'rejected' ? 'badge-danger' : 'badge-warning');
                            ?>
                            <tr>
                                <td>
                                    <span class="emp-id-pill" title="<?= e($leave['full_name']) ?>">
                                        <?= e($leave['employee_code'] ?: 'N/A') ?>
                                    </span>
                                </td>
                                <td><?= e($leave['leave_type']) ?></td>
                                <td style="white-space:nowrap;">
                                    <?= date('d M', strtotime($leave['start_date'])) ?> – <?= date('d M', strtotime($leave['end_date'])) ?>
                                    <small style="color:var(--text-muted);">(<?= (int)$leave['total_days'] ?>d)</small>
                                </td>
                                <td><span class="badge <?= $badge ?>"><?= e($leave['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Minimalist Recent Activity Logs (Emp ID Only) -->
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-pulse'></i> Recent Activity</h2>
            <a href="admin_activity_logs.php" class="btn btn-ghost" style="padding:5px 10px; font-size:0.78rem;">Full Logs</a>
        </div>
        <div class="table-responsive">
            <table class="compact-table">
                <thead>
                    <tr>
                        <th>Emp ID</th>
                        <th>Action</th>
                        <th>Page</th>
                        <th>Time</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentLogs)): ?>
                        <tr><td colspan="4" style="color:var(--text-muted);">No recent activity logged.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentLogs as $lg): ?>
                            <?php
                            $empCode  = !empty($lg['employee_code']) ? $lg['employee_code'] : 'SYS';
                            $fullName = !empty($lg['full_name']) ? $lg['full_name'] : 'System Process';
                            ?>
                            <tr>
                                <td>
                                    <span class="emp-id-pill" title="<?= e($fullName) ?>">
                                        <?= e($empCode) ?>
                                    </span>
                                </td>
                                <td><span class="badge badge-info"><?= e($lg['action']) ?></span></td>
                                <td><span class="page-chip"><?= e($lg['page_name'] ?? 'system') ?></span></td>
                                <td style="font-size:0.76rem; color:var(--text-muted); white-space:nowrap;">
                                    <?= date('h:i A', strtotime($lg['created_at'])) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
// Live Clock Updater
setInterval(() => {
    const el = document.getElementById('liveClock');
    if (el) {
        el.textContent = new Date().toLocaleTimeString('en-US', {
            hour: '2-digit', minute: '2-digit', second: '2-digit'
        });
    }
}, 1000);
</script>

<?php require_once 'admin_footer.php'; ?>