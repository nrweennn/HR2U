<?php
$pageTitle = 'Employee Dashboard';
require_once 'emp_header.php';

$userId = (int)$_SESSION['user_id'];
$today  = date('Y-m-d');

// Auto-archive expired announcements (+30 mins)
$pdo->query("
    UPDATE announcements 
    SET status = 'archived' 
    WHERE status = 'published' 
      AND event_datetime IS NOT NULL 
      AND NOW() >= DATE_ADD(event_datetime, INTERVAL 30 MINUTE)
");

// 1. Today's Attendance Status
$attStmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND attendance_date = ?");
$attStmt->execute([$userId, $today]);
$todayAtt = $attStmt->fetch();

// 2. KPI Totals
$leaveStmt = $pdo->prepare("SELECT COALESCE(SUM(total_days), 0) FROM leave_requests WHERE user_id = ? AND status = 'approved' AND YEAR(start_date) = YEAR(CURDATE())");
$leaveStmt->execute([$userId]);
$usedLeaves = (int)$leaveStmt->fetchColumn();

$pendStmt = $pdo->prepare("SELECT COUNT(*) FROM leave_requests WHERE user_id = ? AND status = 'pending'");
$pendStmt->execute([$userId]);
$pendingLeaves = (int)$pendStmt->fetchColumn();

$salStmt = $pdo->prepare("SELECT * FROM salaries WHERE user_id = ? ORDER BY salary_month DESC LIMIT 1");
$salStmt->execute([$userId]);
$latestSalary = $salStmt->fetch();

// 3. Recent Attendance Logs (Last 5)
$recentAttStmt = $pdo->prepare("
    SELECT * FROM attendance 
    WHERE user_id = ? 
    ORDER BY attendance_date DESC 
    LIMIT 5
");
$recentAttStmt->execute([$userId]);
$recentAttendance = $recentAttStmt->fetchAll();

// 4. Recent Leave Applications (Last 5)
$recentLeaveStmt = $pdo->prepare("
    SELECT * FROM leave_requests 
    WHERE user_id = ? 
    ORDER BY created_at DESC 
    LIMIT 5
");
$recentLeaveStmt->execute([$userId]);
$recentLeaves = $recentLeaveStmt->fetchAll();

// 5. Recent Payslips (Last 3)
$recentSalStmt = $pdo->prepare("
    SELECT * FROM salaries 
    WHERE user_id = ? 
    ORDER BY salary_month DESC 
    LIMIT 3
");
$recentSalStmt->execute([$userId]);
$recentSalaries = $recentSalStmt->fetchAll();

// 6. Recent Live Announcements (Last 3)
$announcements = $pdo->query("
    SELECT a.*, u.full_name AS author_name 
    FROM announcements a 
    LEFT JOIN users u ON a.posted_by = u.id 
    WHERE a.status = 'published' 
    ORDER BY a.created_at DESC 
    LIMIT 3
")->fetchAll();
?>

<!-- Welcome Logged-In Banner -->
<div class="welcome-banner">
    <div>
        <div class="welcome-badge">
            <i class='bx bx-id-card'></i> Employee Self-Service Terminal
        </div>
        <h2 class="welcome-title">Welcome back, <?= e($_SESSION['full_name']) ?></h2>
        <p class="welcome-sub">
            <?php if (!$todayAtt): ?>
                You have not clocked in yet for today. Ready to start your shift?
            <?php elseif (!$todayAtt['clock_out']): ?>
                Active shift in progress since <strong><?= date('h:i A', strtotime($todayAtt['clock_in'])) ?></strong>.
            <?php else: ?>
                Today's shift completed (<?= date('h:i A', strtotime($todayAtt['clock_in'])) ?> – <?= date('h:i A', strtotime($todayAtt['clock_out'])) ?>).
            <?php endif; ?>
        </p>
    </div>

    <div style="display:flex; align-items:center; gap:14px; flex-wrap:wrap;">
        <a href="emp_attend.php" class="btn btn-primary">
            <i class='bx bx-fingerprint'></i> <?= !$todayAtt ? 'Clock In Now' : (!$todayAtt['clock_out'] ? 'Clock Out' : 'Attendance Terminal') ?>
        </a>
        <div class="welcome-clock-box">
            <div class="live-clock" id="empLiveClock"><?= date('h:i:s A') ?></div>
            <div class="live-date"><?= date('l, d M Y') ?></div>
        </div>
    </div>
</div>

<!-- Personal KPI Summary -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Today's Shift</div>
        <div class="stat-value" style="font-size:1.32rem;">
            <?php if (!$todayAtt): ?>
                Not Clocked In
            <?php elseif (!$todayAtt['clock_out']): ?>
                In: <?= date('h:i A', strtotime($todayAtt['clock_in'])) ?>
            <?php else: ?>
                Completed
            <?php endif; ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Approved Leave Used</div>
        <div class="stat-value"><?= $usedLeaves ?> Days</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Pending Leave Requests</div>
        <div class="stat-value"><?= $pendingLeaves ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Latest Net Pay</div>
        <div class="stat-value">
            <?= $latestSalary ? 'RM ' . number_format((float)$latestSalary['net_salary'], 2) : 'N/A' ?>
        </div>
    </div>
</div>

<!-- Feature Overview Grid (Recent Attendance & Recent Leave) -->
<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(460px, 1fr)); gap:22px;">

    <!-- 1. Recent Attendance Records -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <h2><i class='bx bx-time-five'></i> Recent Attendance</h2>
            <a href="emp_attend.php" class="btn btn-accent">View All</a>
        </div>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Clock In</th>
                        <th>Clock Out</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentAttendance)): ?>
                        <tr><td colspan="4" style="color:var(--text-muted);">No attendance records logged yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentAttendance as $att): ?>
                            <?php
                                $attBadge = match($att['status']) {
                                    'present' => 'badge-success',
                                    'late'    => 'badge-warning',
                                    default   => 'badge-danger'
                                };
                            ?>
                            <tr>
                                <td><strong><?= date('d M Y', strtotime($att['attendance_date'])) ?></strong></td>
                                <td><?= $att['clock_in'] ? date('h:i A', strtotime($att['clock_in'])) : '-' ?></td>
                                <td><?= $att['clock_out'] ? date('h:i A', strtotime($att['clock_out'])) : 'Active' ?></td>
                                <td><span class="badge <?= $attBadge ?>"><?= e($att['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 2. Recent Leave Applications -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <h2><i class='bx bx-calendar-event'></i> Recent Leave Applications</h2>
            <a href="emp_leave.php" class="btn btn-accent">Apply / History</a>
        </div>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Duration</th>
                        <th>Days</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentLeaves)): ?>
                        <tr><td colspan="4" style="color:var(--text-muted);">No leave applications submitted yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentLeaves as $lv): ?>
                            <?php
                                $lvBadge = match($lv['status']) {
                                    'approved' => 'badge-success',
                                    'rejected' => 'badge-danger',
                                    default    => 'badge-warning'
                                };
                            ?>
                            <tr>
                                <td><strong><?= e($lv['leave_type']) ?></strong></td>
                                <td style="font-size:0.82rem;"><?= date('d M', strtotime($lv['start_date'])) ?> – <?= date('d M Y', strtotime($lv['end_date'])) ?></td>
                                <td><?= (int)$lv['total_days'] ?></td>
                                <td><span class="badge <?= $lvBadge ?>"><?= e($lv['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 3. Recent Payslips -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <h2><i class='bx bx-receipt'></i> Recent Payslips</h2>
            <a href="emp_salary.php" class="btn btn-accent">All Payslips</a>
        </div>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Month</th>
                        <th>Net Salary</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentSalaries)): ?>
                        <tr><td colspan="4" style="color:var(--text-muted);">No payslips generated yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentSalaries as $sal): ?>
                            <tr>
                                <td><strong><?= e($sal['salary_month']) ?></strong></td>
                                <td style="font-weight:700;">RM <?= number_format((float)$sal['net_salary'], 2) ?></td>
                                <td>
                                    <span class="badge <?= $sal['payment_status'] === 'paid' ? 'badge-success' : 'badge-warning' ?>">
                                        <?= e($sal['payment_status']) ?>
                                    </span>
                                </td>
                                <td><a href="emp_salary.php" class="btn btn-ghost" style="padding:5px 10px; font-size:0.78rem;">View</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 4. Recent Company Broadcasts -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <h2><i class='bx bx-broadcast'></i> Recent Announcements</h2>
            <a href="emp_announcement.php" class="btn btn-accent">View Feed</a>
        </div>
        <?php if (empty($announcements)): ?>
            <p style="color:var(--text-muted); font-size:0.88rem;">No active announcements at the moment.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:12px;">
                <?php foreach ($announcements as $ann): ?>
                    <div style="padding:12px 14px; border-radius:10px; background:var(--bg-input); border:1px solid var(--border-blue);">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:5px;">
                            <strong style="color:var(--cyan-accent); font-size:0.92rem;"><?= e($ann['title']) ?></strong>
                            <small style="color:var(--text-muted); font-size:0.76rem; white-space:nowrap;">
                                <?= date('d M Y', strtotime($ann['created_at'])) ?>
                            </small>
                        </div>
                        <p style="font-size:0.84rem; color:var(--text-main); line-height:1.45;">
                            <?= e(mb_strimwidth($ann['content'], 0, 120, '...')) ?>
                        </p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

</div>

<script>
setInterval(() => {
    const el = document.getElementById('empLiveClock');
    if (el) {
        el.textContent = new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
}, 1000);
</script>

<?php require_once 'emp_footer.php'; ?>