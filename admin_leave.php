<?php
$pageTitle = 'Leave Management & Calendar';
require_once 'admin_header.php';

$adminId = (int)$_SESSION['user_id'];
$success = '';
$error   = '';

// ============================================================================
// HANDLE APPROVE / REJECT LEAVE ACTION
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $leaveId = (int)($_POST['leave_id'] ?? 0);
    $remark  = trim($_POST['admin_remarks'] ?? '');

    if (in_array($action, ['approve', 'reject'], true) && $leaveId > 0) {
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';

        $chk = $pdo->prepare("
            SELECT lr.*, u.full_name, u.employee_code 
            FROM leave_requests lr 
            JOIN users u ON lr.user_id = u.id 
            WHERE lr.id = ? LIMIT 1
        ");
        $chk->execute([$leaveId]);
        $target = $chk->fetch();

        if ($target) {
            $upd = $pdo->prepare("
                UPDATE leave_requests 
                SET status = ?, admin_remarks = ?, reviewed_by = ?, reviewed_at = NOW() 
                WHERE id = ?
            ");
            $upd->execute([$newStatus, $remark !== '' ? $remark : null, $adminId, $leaveId]);

            logActivity(
                $pdo,
                $adminId,
                'Leave ' . ucfirst($newStatus),
                ucfirst($newStatus) . " {$target['leave_type']} (#$leaveId) for {$target['full_name']} ({$target['employee_code']})."
            );

            $success = "Leave request #$leaveId ({$target['full_name']}) has been marked as " . strtoupper($newStatus) . ".";
        } else {
            $error = 'Leave request not found.';
        }
    }
}

// ============================================================================
// CALENDAR MONTH / YEAR NAVIGATION & FILTER PARAMETERS
// ============================================================================
$calMonth     = isset($_GET['m']) ? max(1, min(12, (int)$_GET['m'])) : (int)date('m');
$calYear      = isset($_GET['y']) ? max(2020, min(2099, (int)$_GET['y'])) : (int)date('Y');
$statusFilter = $_GET['status'] ?? 'all';

$firstDayTs   = mktime(0, 0, 0, $calMonth, 1, $calYear);
$daysInMonth  = (int)date('t', $firstDayTs);
$startWeekday = (int)date('w', $firstDayTs); // 0 (Sun) - 6 (Sat)
$monthTitle   = date('F Y', $firstDayTs);

$prevMonth = $calMonth === 1 ? 12 : $calMonth - 1;
$prevYear  = $calMonth === 1 ? $calYear - 1 : $calYear;
$nextMonth = $calMonth === 12 ? 1 : $calMonth + 1;
$nextYear  = $calMonth === 12 ? $calYear + 1 : $calYear;

$monthStartStr = sprintf('%04d-%02d-01', $calYear, $calMonth);
$monthEndStr   = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $daysInMonth);

// ============================================================================
// FETCH ALL LEAVE REQUESTS & MAP ACTIVE LEAVES PER CALENDAR DAY
// ============================================================================
$sql = "
    SELECT lr.*, u.full_name, u.employee_code, u.position, u.email
    FROM leave_requests lr
    JOIN users u ON lr.user_id = u.id
    WHERE 1=1
";
$params = [];
if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
    $sql .= " AND lr.status = ?";
    $params[] = $statusFilter;
}
$sql .= " ORDER BY FIELD(lr.status, 'pending', 'approved', 'rejected'), lr.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$leaveList = $stmt->fetchAll();

// Fetch approved & pending leaves overlapping the selected calendar month
$calStmt = $pdo->prepare("
    SELECT lr.*, u.full_name, u.employee_code, u.position, u.email
    FROM leave_requests lr
    JOIN users u ON lr.user_id = u.id
    WHERE lr.status IN ('approved', 'pending')
      AND lr.start_date <= ?
      AND lr.end_date >= ?
    ORDER BY FIELD(lr.status, 'pending', 'approved'), u.employee_code ASC
");
$calStmt->execute([$monthEndStr, $monthStartStr]);
$calendarLeaves = $calStmt->fetchAll();

// Index leaves by ID and group by date string (YYYY-MM-DD)
$leavesById   = [];
$leavesByDate = [];

foreach ($leaveList as $row) {
    $leavesById[(int)$row['id']] = $row;
}

for ($d = 1; $d <= $daysInMonth; $d++) {
    $dateKey = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $d);
    $leavesByDate[$dateKey] = [];
}

foreach ($calendarLeaves as $cl) {
    $leavesById[(int)$cl['id']] = $cl;
    $sTs = max(strtotime($monthStartStr), strtotime($cl['start_date']));
    $eTs = min(strtotime($monthEndStr), strtotime($cl['end_date']));

    for ($cur = $sTs; $cur <= $eTs; $cur += 86400) {
        $dateKey = date('Y-m-d', $cur);
        $leavesByDate[$dateKey][] = $cl;
    }
}

$todayStr = date('Y-m-d');
?>

<style>
/* ==========================================================================
   ADMIN LEAVE: FULL-WIDTH DESKTOP STACK + ZERO-SCROLL RESPONSIVE CALENDAR
   ========================================================================== */
.admin-leave-stack {
    display: flex;
    flex-direction: column;
    gap: 24px;
    width: 100%;
}

/* Calendar Grid fits 100% container width with zero horizontal scrolling */
.calendar-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 8px;
    width: 100%;
    min-width: 0 !important;
}

.calendar-day-header {
    text-align: center;
    padding: 9px 4px;
    font-size: 0.76rem;
    font-weight: 700;
    border-radius: 6px;
}

.day-label-short {
    display: none;
}

.calendar-cell {
    min-height: 92px;
    height: auto;
    padding: 8px;
    border-radius: 9px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 6px;
    min-width: 0;
    transition: border-color 0.2s, background 0.2s, transform 0.15s;
}

.calendar-cell.has-leaves {
    cursor: pointer;
}

.calendar-cell.has-leaves:hover {
    border-color: var(--gold-bright);
    transform: translateY(-1px);
}

/* Desktop Count Badges (Approved / Pending numbers) */
.desktop-counts {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin-top: auto;
}

.cal-count-chip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 4px;
    width: 100%;
    padding: 4px 8px;
    border-radius: 5px;
    font-size: 0.72rem;
    font-weight: 700;
    border: none;
    cursor: pointer;
    text-align: left;
    transition: filter 0.15s;
}

.cal-count-chip:hover {
    filter: brightness(1.12);
}

.cal-count-chip.approved {
    background: rgba(16, 185, 129, 0.18);
    color: #10b981;
    border-left: 3px solid #10b981;
}

.cal-count-chip.pending {
    background: rgba(245, 158, 11, 0.18);
    color: #f59e0b;
    border-left: 3px solid #f59e0b;
}

body.light-mode .cal-count-chip.approved {
    background: #dcfce7;
    color: #14532d;
}

body.light-mode .cal-count-chip.pending {
    background: #fef3c7;
    color: #78350f;
}

/* Mobile Bullet Indicators (hidden on desktop) */
.mobile-bullets {
    display: none;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 4px;
    margin-top: auto;
    padding-top: 2px;
}

.leave-bullet {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    display: inline-block;
    flex-shrink: 0;
}

.leave-bullet.approved {
    background: #10b981;
    box-shadow: 0 0 6px rgba(16, 185, 129, 0.6);
}

.leave-bullet.pending {
    background: #f59e0b;
    box-shadow: 0 0 6px rgba(245, 158, 11, 0.6);
}

/* Employee ID List Buttons inside Day Modal */
.emp-id-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.emp-id-btn {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    width: 100%;
    padding: 13px 16px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid var(--border-gold);
    color: var(--text-main);
    cursor: pointer;
    text-align: left;
    transition: all 0.2s ease;
}

.emp-id-btn:hover {
    border-color: var(--gold-bright);
    background: var(--gold-subtle);
    transform: translateX(2px);
}

body.light-mode .emp-id-btn {
    background: #faf6f7;
    border-color: rgba(122, 15, 48, 0.2);
}

body.light-mode .emp-id-btn:hover {
    background: #f3e6ea;
    border-color: #7a0f30;
}

.clickable-row {
    cursor: pointer;
}

.modal-close {
    position: relative;
    z-index: 20;
    touch-action: manipulation;
    flex-shrink: 0;
}

.modal-close i {
    pointer-events: none;
}

/* ==========================================================================
   MOBILE VIEW (< 768px): COMPACT BULLET CALENDAR + CLEAN VERTICAL GAP
   ========================================================================== */
@media (max-width: 768px) {
    .admin-leave-stack {
        gap: 18px;
    }

    .calendar-grid {
        gap: 4px;
    }

    .day-label-full {
        display: none;
    }

    .day-label-short {
        display: inline;
    }

    .calendar-day-header {
        padding: 6px 2px;
        font-size: 0.7rem;
    }

    .calendar-cell {
        min-height: 52px;
        padding: 5px 3px;
        align-items: center;
        justify-content: flex-start;
        gap: 5px;
    }

    .calendar-date-num {
        font-size: 0.74rem;
        margin-bottom: 0;
    }

    .desktop-counts {
        display: none;
    }

    .mobile-bullets {
        display: flex;
    }
}
</style>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <?= e($success) ?></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <?= e($error) ?></div>
<?php endif; ?>

<div class="admin-leave-stack">
    <!-- 1. TOP: FULL-WIDTH CALENDAR (COUNTS ON DESKTOP, BULLETS ON MOBILE) -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <div>
                <h2><i class='bx bx-calendar'></i> <?= e($monthTitle) ?></h2>
                <div style="font-size:0.78rem; color:var(--text-muted); margin-top:2px;">
                    Click a highlighted date to view Employee IDs on leave
                </div>
            </div>

            <div class="calendar-controls">
                <a href="?m=<?= $prevMonth ?>&y=<?= $prevYear ?>&status=<?= e($statusFilter) ?>" class="btn btn-ghost btn-icon" title="Previous Month">
                    <i class='bx bx-chevron-left'></i>
                </a>
                <a href="?m=<?= (int)date('m') ?>&y=<?= (int)date('Y') ?>&status=<?= e($statusFilter) ?>" class="btn btn-gold" style="padding:6px 12px; font-size:0.78rem;">
                    Today
                </a>
                <a href="?m=<?= $nextMonth ?>&y=<?= $nextYear ?>&status=<?= e($statusFilter) ?>" class="btn btn-ghost btn-icon" title="Next Month">
                    <i class='bx bx-chevron-right'></i>
                </a>
            </div>
        </div>

        <div style="display:flex; gap:16px; align-items:center; flex-wrap:wrap; margin-bottom:12px; font-size:0.78rem; color:var(--text-muted);">
            <span style="display:inline-flex; align-items:center; gap:6px;">
                <span class="leave-bullet approved"></span> Approved
            </span>
            <span style="display:inline-flex; align-items:center; gap:6px;">
                <span class="leave-bullet pending"></span> Pending Review
            </span>
        </div>

        <div class="calendar-grid">
            <div class="calendar-day-header"><span class="day-label-full">Sun</span><span class="day-label-short">S</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Mon</span><span class="day-label-short">M</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Tue</span><span class="day-label-short">T</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Wed</span><span class="day-label-short">W</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Thu</span><span class="day-label-short">T</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Fri</span><span class="day-label-short">F</span></div>
            <div class="calendar-day-header"><span class="day-label-full">Sat</span><span class="day-label-short">S</span></div>

            <?php for ($blank = 0; $blank < $startWeekday; $blank++): ?>
                <div class="calendar-cell empty"></div>
            <?php endfor; ?>

            <?php for ($day = 1; $day <= $daysInMonth; $day++): ?>
                <?php
                    $cellDateStr = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day);
                    $isToday     = ($cellDateStr === $todayStr);
                    $dayLeaves   = $leavesByDate[$cellDateStr] ?? [];
                    $hasLeaves   = !empty($dayLeaves);

                    $approvedCnt = 0;
                    $pendingCnt  = 0;
                    foreach ($dayLeaves as $dl) {
                        if ($dl['status'] === 'approved') $approvedCnt++;
                        if ($dl['status'] === 'pending')  $pendingCnt++;
                    }
                ?>
                <div class="calendar-cell <?= $isToday ? 'today' : '' ?> <?= $hasLeaves ? 'has-leaves' : '' ?>"
                     <?php if ($hasLeaves): ?>
                         onclick="openDayEmployeeListModal('<?= e($cellDateStr) ?>')"
                     <?php endif; ?>>
                    <div class="calendar-date-num"><?= $day ?></div>

                    <?php if ($hasLeaves): ?>
                        <!-- DESKTOP: Count of Approved & Pending Requests -->
                        <div class="desktop-counts">
                            <?php if ($approvedCnt > 0): ?>
                                <button type="button" class="cal-count-chip approved" onclick="event.stopPropagation(); openDayEmployeeListModal('<?= e($cellDateStr) ?>', 'approved')">
                                    <span>Approved</span>
                                    <span><?= $approvedCnt ?></span>
                                </button>
                            <?php endif; ?>
                            <?php if ($pendingCnt > 0): ?>
                                <button type="button" class="cal-count-chip pending" onclick="event.stopPropagation(); openDayEmployeeListModal('<?= e($cellDateStr) ?>', 'pending')">
                                    <span>Pending</span>
                                    <span><?= $pendingCnt ?></span>
                                </button>
                            <?php endif; ?>
                        </div>

                        <!-- MOBILE: Clean Color-Coded Bullets -->
                        <div class="mobile-bullets">
                            <?php foreach ($dayLeaves as $dl): ?>
                                <span class="leave-bullet <?= e($dl['status']) ?>"></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endfor; ?>
        </div>
    </div>

    <!-- 2. BOTTOM: FULL-WIDTH LEAVE REQUESTS LIST UNDER THE CALENDAR -->
    <div class="card" style="margin-bottom:0;">
        <div class="card-header">
            <h2><i class='bx bx-list-check'></i> Leave Requests (<?= count($leaveList) ?>)</h2>

            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <a href="?m=<?= $calMonth ?>&y=<?= $calYear ?>&status=all" class="btn <?= $statusFilter === 'all' ? 'btn-maroon' : 'btn-ghost' ?>" style="padding:6px 12px; font-size:0.78rem;">All</a>
                <a href="?m=<?= $calMonth ?>&y=<?= $calYear ?>&status=pending" class="btn <?= $statusFilter === 'pending' ? 'btn-maroon' : 'btn-ghost' ?>" style="padding:6px 12px; font-size:0.78rem;">Pending</a>
                <a href="?m=<?= $calMonth ?>&y=<?= $calYear ?>&status=approved" class="btn <?= $statusFilter === 'approved' ? 'btn-maroon' : 'btn-ghost' ?>" style="padding:6px 12px; font-size:0.78rem;">Approved</a>
                <a href="?m=<?= $calMonth ?>&y=<?= $calYear ?>&status=rejected" class="btn <?= $statusFilter === 'rejected' ? 'btn-maroon' : 'btn-ghost' ?>" style="padding:6px 12px; font-size:0.78rem;">Rejected</a>
            </div>
        </div>

        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>Employee ID</th>
                        <th>Full Name</th>
                        <th>Leave Type</th>
                        <th>Dates</th>
                        <th>Days</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($leaveList)): ?>
                        <tr><td colspan="7" style="color:var(--text-muted); text-align:center; padding:24px;">No leave requests found for this filter.</td></tr>
                    <?php else: ?>
                        <?php foreach ($leaveList as $lr): ?>
                            <?php
                                $badgeCls = match($lr['status']) {
                                    'approved' => 'badge-success',
                                    'rejected' => 'badge-danger',
                                    default    => 'badge-warning'
                                };
                            ?>
                            <tr class="clickable-row" onclick="openLeaveDetailModal(<?= (int)$lr['id'] ?>)">
                                <td><strong><?= e($lr['employee_code']) ?></strong></td>
                                <td><?= e($lr['full_name']) ?></td>
                                <td><span class="badge badge-info"><?= e($lr['leave_type']) ?></span></td>
                                <td style="white-space:nowrap;">
                                    <?= date('d M Y', strtotime($lr['start_date'])) ?> → <?= date('d M Y', strtotime($lr['end_date'])) ?>
                                </td>
                                <td><strong><?= (int)$lr['total_days'] ?>d</strong></td>
                                <td><span class="badge <?= $badgeCls ?>"><?= ucfirst(e($lr['status'])) ?></span></td>
                                <td>
                                    <button type="button" class="btn btn-gold" style="padding:5px 11px; font-size:0.78rem;" onclick="event.stopPropagation(); openLeaveDetailModal(<?= (int)$lr['id'] ?>)">
                                        <i class='bx bx-show'></i> View
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ========================================================================
     MODAL 1: EMPLOYEE ID LIST FOR SELECTED CALENDAR DATE
     ======================================================================== -->
<div class="modal-backdrop" id="dayEmpListModal">
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h3 class="modal-title" id="dayListTitle">
                <i class='bx bx-group'></i> Employees on Leave
            </h3>
            <button type="button" class="modal-close" onclick="closeAdminLeaveModal('dayEmpListModal')" aria-label="Close">
                <i class='bx bx-x'></i>
            </button>
        </div>

        <div class="modal-body" id="dayListBody">
            <!-- Populated with Employee IDs via JS -->
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-ghost" onclick="closeAdminLeaveModal('dayEmpListModal')">Close</button>
        </div>
    </div>
</div>

<!-- ========================================================================
     MODAL 2: FULL LEAVE REQUEST DETAIL & APPROVAL POPUP
     ======================================================================== -->
<div class="modal-backdrop" id="leaveDetailModal" style="z-index:2100;">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h3 class="modal-title" id="ldModalTitle">
                <i class='bx bx-calendar-event'></i> Leave Request Details
            </h3>
            <button type="button" class="modal-close" onclick="closeAdminLeaveModal('leaveDetailModal')" aria-label="Close">
                <i class='bx bx-x'></i>
            </button>
        </div>

        <div class="modal-body" id="ldModalBody">
            <!-- Populated dynamically via JS -->
        </div>

        <div class="modal-footer" id="ldModalFooter">
            <!-- Dynamic Approve / Reject Form -->
        </div>
    </div>
</div>

<script>
const LEAVES_DATA     = <?= json_encode($leavesById, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const LEAVES_BY_DATE  = <?= json_encode($leavesByDate, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function showAdminLeaveModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeAdminLeaveModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('active');
    if (!document.querySelector('.modal-backdrop.active')) {
        document.body.style.overflow = '';
    }
}

document.getElementById('dayEmpListModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeAdminLeaveModal('dayEmpListModal');
});

document.getElementById('leaveDetailModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeAdminLeaveModal('leaveDetailModal');
});

// STEP 1: Open list of Employee IDs for the clicked date
function openDayEmployeeListModal(dateStr, filterStatus = 'all') {
    const allForDay = LEAVES_BY_DATE[dateStr] || [];
    const filtered  = filterStatus === 'all'
        ? allForDay
        : allForDay.filter(item => item.status === filterStatus);

    if (filtered.length === 0) return;

    const titleEl = document.getElementById('dayListTitle');
    const bodyEl  = document.getElementById('dayListBody');

    const statusLabel = filterStatus === 'all' ? '' : ` (${filterStatus.toUpperCase()})`;
    titleEl.innerHTML = `<i class='bx bx-calendar-check'></i> ${escHtml(dateStr)}${statusLabel}`;

    const listHtml = filtered.map(item => {
        const badgeCls = item.status === 'approved' ? 'badge-success' : 'badge-warning';
        return `
            <button type="button" class="emp-id-btn" onclick="openLeaveDetailModal(${item.id})">
                <div>
                    <div style="font-weight:800; font-size:0.95rem; color:var(--gold-bright);">
                        ${escHtml(item.employee_code)}
                    </div>
                    <div style="font-size:0.78rem; color:var(--text-muted); margin-top:2px;">
                        ${escHtml(item.full_name)} • ${escHtml(item.leave_type)}
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <span class="badge ${badgeCls}">${escHtml(item.status)}</span>
                    <i class='bx bx-chevron-right' style="font-size:1.2rem; color:var(--gold-dark);"></i>
                </div>
            </button>
        `;
    }).join('');

    bodyEl.innerHTML = `
        <p style="font-size:0.8rem; color:var(--text-muted); margin-bottom:12px;">
            Tap an Employee ID below to view full request details:
        </p>
        <div class="emp-id-list">${listHtml}</div>
    `;

    showAdminLeaveModal('dayEmpListModal');
}

// STEP 2: Open Full Leave Request Detail Popup
function openLeaveDetailModal(leaveId) {
    const item = LEAVES_DATA[leaveId];
    if (!item) return;

    const title  = document.getElementById('ldModalTitle');
    const body   = document.getElementById('ldModalBody');
    const footer = document.getElementById('ldModalFooter');

    const statusBadge = item.status === 'approved'
        ? `<span class="badge badge-success">Approved</span>`
        : (item.status === 'rejected'
            ? `<span class="badge badge-danger">Rejected</span>`
            : `<span class="badge badge-warning">Pending Review</span>`);

    title.innerHTML = `<i class='bx bx-calendar-event'></i> ${escHtml(item.employee_code)} — ${escHtml(item.leave_type)}`;

    let attachmentHtml = `<span style="color:var(--text-muted);">No supporting document attached</span>`;
    if (item.attachment_path) {
        const ext = item.attachment_path.split('.').pop().toLowerCase();
        const isImg = ['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext);
        attachmentHtml = `
            <div style="display:flex; flex-direction:column; gap:10px; margin-top:4px;">
                <a href="${escAttr(item.attachment_path)}" target="_blank" class="btn btn-gold" style="align-self:flex-start;">
                    <i class='bx bx-link-external'></i> Open Attachment (${ext.toUpperCase()})
                </a>
                ${isImg ? `<img src="${escAttr(item.attachment_path)}" alt="Attachment" style="max-width:100%; max-height:220px; object-fit:contain; border-radius:8px; border:1px solid var(--border-gold);">` : ''}
            </div>
        `;
    }

    body.innerHTML = `
        <div class="detail-grid">
            <div class="detail-item">
                <div class="detail-label">Employee</div>
                <div class="detail-value">${escHtml(item.full_name)} (${escHtml(item.employee_code)})</div>
            </div>
            <div class="detail-item">
                <div class="detail-label">Position &amp; Email</div>
                <div class="detail-value">${escHtml(item.position || 'Staff')} • ${escHtml(item.email || 'N/A')}</div>
            </div>
            <div class="detail-item">
                <div class="detail-label">Leave Category</div>
                <div class="detail-value">${escHtml(item.leave_type)}</div>
            </div>
            <div class="detail-item">
                <div class="detail-label">Current Status</div>
                <div class="detail-value">${statusBadge}</div>
            </div>
            <div class="detail-item">
                <div class="detail-label">Leave Dates</div>
                <div class="detail-value">${escHtml(item.start_date)} → ${escHtml(item.end_date)}</div>
            </div>
            <div class="detail-item">
                <div class="detail-label">Total Duration</div>
                <div class="detail-value">${item.total_days} Day(s)</div>
            </div>
            <div class="detail-item full">
                <div class="detail-label">Employee Reason / Justification</div>
                <div class="detail-value" style="font-weight:400; line-height:1.55; white-space:pre-line;">${escHtml(item.reason)}</div>
            </div>
            <div class="detail-item full">
                <div class="detail-label">Supporting Document / MC</div>
                <div class="detail-value">${attachmentHtml}</div>
            </div>
            ${item.admin_remarks ? `
            <div class="detail-item full">
                <div class="detail-label">HR Review Note</div>
                <div class="detail-value" style="color:var(--gold-bright);">${escHtml(item.admin_remark)}</div>
            </div>` : ''}
        </div>
    `;

    footer.innerHTML = `
        <form method="POST" action="" style="display:flex; flex-wrap:wrap; gap:10px; width:100%; align-items:center; justify-content:space-between;">
            <input type="hidden" name="leave_id" value="${item.id}">
            <input type="text" name="admin_remarks" class="form-control" placeholder="Optional HR note / remark..." value="${escAttr(item.admin_remarks || '')}" style="flex:1; min-width:200px;">
            <div style="display:flex; gap:8px; flex-wrap:wrap; width:100%; justify-content:flex-end;">
                <button type="submit" name="action" value="approve" class="btn btn-success">
                    <i class='bx bx-check'></i> Approve
                </button>
                <button type="submit" name="action" value="reject" class="btn btn-danger">
                    <i class='bx bx-x'></i> Reject
                </button>
                <button type="button" class="btn btn-ghost" onclick="closeAdminLeaveModal('leaveDetailModal')">
                    Close
                </button>
            </div>
        </form>
    `;

    showAdminLeaveModal('leaveDetailModal');
}

function escHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function escAttr(str) {
    return String(str ?? '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
}
</script>

<?php require_once 'admin_footer.php'; ?>