<?php
$pageTitle = 'Leave Management';
require_once 'emp_header.php';

$userId  = (int)$_SESSION['user_id'];
$today   = date('Y-m-d');
$min5Day = date('Y-m-d', strtotime('+5 days'));
$success = '';
$error   = '';

// ============================================================================
// [ORGANIZATION LEAVE ENTITLEMENT QUOTAS]
// Adjust designated annual days per leave category here:
// ============================================================================
$leaveQuotas = [
    'Annual Leave'        => ['total' => 14, 'icon' => 'bx-sun',         'same_day' => false],
    'Medical Leave'       => ['total' => 14, 'icon' => 'bx-plus-medical','same_day' => true],
    'Emergency Leave'     => ['total' => 5,  'icon' => 'bx-error-alt',   'same_day' => true],
    'Compassionate Leave' => ['total' => 3,  'icon' => 'bx-heart',       'same_day' => false],
    'Unpaid Leave'        => ['total' => 10, 'icon' => 'bx-calendar-x',  'same_day' => false],
];

// ============================================================================
// HANDLE FORM SUBMISSIONS (APPLY LEAVE OR WITHDRAW PENDING REQUEST)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. SUBMIT NEW LEAVE APPLICATION
    if ($action === 'apply_leave') {
        $leaveType = trim($_POST['leave_type'] ?? '');
        $startDate = trim($_POST['start_date'] ?? '');
        $endDate   = trim($_POST['end_date'] ?? '');
        $reason    = trim($_POST['reason'] ?? '');

        if (!isset($leaveQuotas[$leaveType])) {
            $error = 'Please select a valid leave type.';
        } elseif ($startDate === '' || $endDate === '' || $reason === '') {
            $error = 'Please complete all required fields (Leave Type, Dates, and Reason).';
        } elseif ($endDate < $startDate) {
            $error = 'End date cannot be earlier than the start date.';
        } else {
            $isSameDayAllowed = $leaveQuotas[$leaveType]['same_day'];
            $requiredMinDate  = $isSameDayAllowed ? $today : $min5Day;

            if ($startDate < $requiredMinDate) {
                $error = $isSameDayAllowed
                    ? 'Start date cannot be in the past.'
                    : "$leaveType requires at least 5 days advance notice (Earliest allowed date: " . date('d M Y', strtotime($min5Day)) . ").";
            } else {
                // Calculate inclusive days
                $d1 = new DateTime($startDate);
                $d2 = new DateTime($endDate);
                $totalDays = (int)$d1->diff($d2)->days + 1;

                // Check remaining balance for current year
                $usedStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(total_days), 0) 
                    FROM leave_requests 
                    WHERE user_id = ? AND leave_type = ? AND status IN ('approved', 'pending') AND YEAR(start_date) = YEAR(?)
                ");
                $usedStmt->execute([$userId, $leaveType, $startDate]);
                $alreadyUsedOrPending = (int)$usedStmt->fetchColumn();
                $remainingQuota = $leaveQuotas[$leaveType]['total'] - $alreadyUsedOrPending;

                if ($totalDays > $remainingQuota) {
                    $error = "Insufficient $leaveType balance. You requested $totalDays day(s), but only have $remainingQuota day(s) available.";
                } else {
                    // Check for overlapping pending/approved leave dates
                    $ovStmt = $pdo->prepare("
                        SELECT COUNT(*) FROM leave_requests 
                        WHERE user_id = ? 
                          AND status IN ('pending', 'approved')
                          AND (start_date <= ? AND end_date >= ?)
                    ");
                    $ovStmt->execute([$userId, $endDate, $startDate]);
                    if ((int)$ovStmt->fetchColumn() > 0) {
                        $error = 'You already have an approved or pending leave application overlapping with these dates.';
                    }
                }
            }
        }

        // Handle Supporting Document Upload (PDF, JPG, PNG, WEBP up to 5MB)
        $attachmentPath = null;
        if ($error === '' && !empty($_FILES['attachment']['name'])) {
            $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
            $fileMime     = mime_content_type($_FILES['attachment']['tmp_name']);
            $fileSize     = $_FILES['attachment']['size'];

            if (!in_array($fileMime, $allowedMimes, true)) {
                $error = 'Invalid file format. Only PDF, JPG, PNG, or WEBP documents are accepted.';
            } elseif ($fileSize > 5 * 1024 * 1024) {
                $error = 'Supporting document must not exceed 5MB.';
            } else {
                $uploadDir = __DIR__ . '/uploads/leaves/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }
                $ext      = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
                $fileName = 'leave_' . $userId . '_' . time() . '.' . $ext;
                if (move_uploaded_file($_FILES['attachment']['tmp_name'], $uploadDir . $fileName)) {
                    $attachmentPath = 'uploads/leaves/' . $fileName;
                } else {
                    $error = 'Failed to upload supporting document. Please try again.';
                }
            }
        } elseif ($error === '' && $leaveType === 'Medical Leave' && empty($_FILES['attachment']['name'])) {
            $error = 'Please upload your Medical Certificate (MC) or clinic receipt for Medical Leave.';
        }

        // Insert into database
        if ($error === '') {
            $ins = $pdo->prepare("
                INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, total_days, reason, attachment_path, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
            ");
            $ins->execute([$userId, $leaveType, $startDate, $endDate, $totalDays, $reason, $attachmentPath]);

            logActivity($pdo, $userId, 'Leave Application', "Applied for $leaveType ($totalDays day(s): $startDate to $endDate).");
            $success = "Your $leaveType application ($totalDays day(s)) has been submitted and is pending HR approval.";
        }
    }

    // 2. WITHDRAW PENDING APPLICATION
    if ($action === 'cancel_leave') {
        $leaveId = (int)($_POST['leave_id'] ?? 0);
        $chk = $pdo->prepare("SELECT * FROM leave_requests WHERE id = ? AND user_id = ? AND status = 'pending' LIMIT 1");
        $chk->execute([$leaveId, $userId]);
        $target = $chk->fetch();

        if ($target) {
            if (!empty($target['attachment_path']) && file_exists(__DIR__ . '/' . $target['attachment_path'])) {
                @unlink(__DIR__ . '/' . $target['attachment_path']);
            }
            $del = $pdo->prepare("DELETE FROM leave_requests WHERE id = ?");
            $del->execute([$leaveId]);

            logActivity($pdo, $userId, 'Leave Cancelled', "Withdrew pending {$target['leave_type']} request (#$leaveId).");
            $success = 'Pending leave application has been withdrawn.';
        } else {
            $error = 'Only pending leave applications can be withdrawn.';
        }
    }
}

// ============================================================================
// FETCH ALL LEAVE HISTORY & COMPUTE BALANCES PER CATEGORY
// ============================================================================
$allStmt = $pdo->prepare("
    SELECT * FROM leave_requests 
    WHERE user_id = ? 
    ORDER BY created_at DESC
");
$allStmt->execute([$userId]);
$allLeaves = $allStmt->fetchAll();

$currentYear = date('Y');
$balanceSummary = [];
$groupedByType  = [];

foreach ($leaveQuotas as $typeName => $meta) {
    $balanceSummary[$typeName] = [
        'total'     => $meta['total'],
        'approved'  => 0,
        'pending'   => 0,
        'remaining' => $meta['total'],
        'icon'      => $meta['icon'],
        'same_day'  => $meta['same_day'],
    ];
    $groupedByType[$typeName] = [];
}

foreach ($allLeaves as $row) {
    $t = $row['leave_type'];
    if (!isset($groupedByType[$t])) {
        $groupedByType[$t] = [];
    }
    $groupedByType[$t][] = $row;

    if (isset($balanceSummary[$t]) && date('Y', strtotime($row['start_date'])) === $currentYear) {
        if ($row['status'] === 'approved') {
            $balanceSummary[$t]['approved'] += (int)$row['total_days'];
        } elseif ($row['status'] === 'pending') {
            $balanceSummary[$t]['pending'] += (int)$row['total_days'];
        }
        $balanceSummary[$t]['remaining'] = max(
            0,
            $balanceSummary[$t]['total'] - $balanceSummary[$t]['approved'] - $balanceSummary[$t]['pending']
        );
    }
}
?>

<style>
/* Interactive Leave Quota Cards */
.quota-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}

.quota-card {
    background: var(--bg-card);
    border: 1px solid var(--border-blue);
    border-top: 3px solid var(--cyan-accent);
    border-radius: var(--radius);
    padding: 18px 20px;
    cursor: pointer;
    position: relative;
    transition: all 0.22s ease;
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.22);
}

.quota-card:hover {
    transform: translateY(-3px);
    border-color: var(--cyan-accent);
    box-shadow: 0 12px 28px rgba(37, 99, 235, 0.25);
}

body.light-mode .quota-card {
    border-top-color: #1e40af;
    box-shadow: 0 6px 18px rgba(11, 21, 40, 0.05);
}

.quota-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 10px;
}

.quota-icon {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: var(--cyan-subtle);
    color: var(--cyan-accent);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
}

body.light-mode .quota-icon {
    color: #1e40af;
}

.quota-days {
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 1.75rem;
    font-weight: 800;
    color: var(--text-main);
    line-height: 1.1;
}

.quota-days span {
    font-size: 0.85rem;
    font-weight: 600;
    color: var(--text-muted);
}

.quota-bar {
    height: 6px;
    border-radius: 999px;
    background: rgba(148, 163, 184, 0.18);
    overflow: hidden;
    margin: 10px 0 8px;
}

.quota-bar-fill {
    height: 100%;
    background: linear-gradient(90deg, #2563eb, #38bdf8);
    border-radius: 999px;
}

.quota-hint {
    font-size: 0.74rem;
    color: var(--cyan-accent);
    font-weight: 600;
    display: flex;
    align-items: center;
    justify-content: space-between;
}

body.light-mode .quota-hint {
    color: #1e40af;
}

.notice-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 8px;
    font-size: 0.8rem;
    font-weight: 600;
    background: var(--cyan-subtle);
    color: var(--cyan-accent);
    border: 1px solid var(--border-cyan);
}

body.light-mode .notice-pill {
    color: #1e3a8a;
}

/* Ensure close icon never blocks mobile tap on the button */
.modal-close {
    position: relative;
    z-index: 10;
    touch-action: manipulation;
}

.modal-close i {
    pointer-events: none;
}
</style>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <?= e($success) ?></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <?= e($error) ?></div>
<?php endif; ?>

<!-- 1. CLICKABLE LEAVE BALANCE CARDS -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; flex-wrap:wrap; gap:8px;">
    <h2 style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.05rem; font-weight:700;">
        <i class='bx bx-pie-chart-alt-2' style="color:var(--cyan-accent);"></i> <?= $currentYear ?> Organization Leave Balances
    </h2>
    <span style="font-size:0.8rem; color:var(--text-muted);">
        <i class='bx bx-pointer'></i> Click any leave card to view its history &amp; attached reference documents
    </span>
</div>

<div class="quota-grid">
    <?php foreach ($balanceSummary as $type => $info): ?>
        <?php $pct = $info['total'] > 0 ? round(($info['remaining'] / $info['total']) * 100) : 0; ?>
        <div class="quota-card" onclick="openCategoryModal(<?= htmlspecialchars(json_encode($type), ENT_QUOTES, 'UTF-8') ?>)">
            <div class="quota-top">
                <div class="quota-icon"><i class='bx <?= e($info['icon']) ?>'></i></div>
                <span class="badge <?= $info['same_day'] ? 'badge-warning' : 'badge-info' ?>" style="font-size:0.68rem;">
                    <?= $info['same_day'] ? 'Same-Day Eligible' : '5-Day Notice' ?>
                </span>
            </div>

            <div style="font-size:0.84rem; font-weight:700; color:var(--text-main); margin-bottom:4px;">
                <?= e($type) ?>
            </div>

            <div class="quota-days">
                <?= $info['remaining'] ?> <span>/ <?= $info['total'] ?> days left</span>
            </div>

            <div class="quota-bar">
                <div class="quota-bar-fill" style="width: <?= $pct ?>%;"></div>
            </div>

            <div class="quota-hint">
                <span>Used: <?= $info['approved'] ?> • Pending: <?= $info['pending'] ?></span>
                <span>History <i class='bx bx-chevron-right'></i></span>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 2. LEAVE APPLICATION FORM -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-calendar-plus'></i> Submit Leave Application</h2>
        <div class="notice-pill" id="policyNotice">
            <i class='bx bx-info-circle'></i> Select a leave category to check notice period rules
        </div>
    </div>

    <form method="POST" action="" enctype="multipart/form-data">
        <input type="hidden" name="action" value="apply_leave">

        <div class="form-grid">
            <div class="form-group">
                <label for="leave_type">Leave Category *</label>
                <select id="leave_type" name="leave_type" class="form-control" required onchange="updateDateConstraints()">
                    <option value="">-- Choose Leave Type --</option>
                    <?php foreach ($balanceSummary as $type => $info): ?>
                        <option value="<?= e($type) ?>"
                                data-sameday="<?= $info['same_day'] ? '1' : '0' ?>"
                                data-remaining="<?= $info['remaining'] ?>">
                            <?= e($type) ?> (<?= $info['remaining'] ?> days left)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="start_date">Start Date *</label>
                <input type="date" id="start_date" name="start_date" class="form-control" min="<?= $today ?>" required onchange="calculateLeaveDays()">
            </div>

            <div class="form-group">
                <label for="end_date">End Date *</label>
                <input type="date" id="end_date" name="end_date" class="form-control" min="<?= $today ?>" required onchange="calculateLeaveDays()">
            </div>

            <div class="form-group">
                <label>Calculated Duration</label>
                <div id="durationDisplay" class="form-control" style="font-weight:700; color:var(--cyan-accent); display:flex; align-items:center;">
                    0 Day(s)
                </div>
            </div>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label for="reason">Reason / Justification *</label>
                <textarea id="reason" name="reason" rows="2" class="form-control" placeholder="State your reason for leave..." required></textarea>
            </div>

            <div class="form-group">
                <label for="attachment">
                    Supporting Document / Reference (PDF, JPG, PNG, WEBP • Max 5MB)
                    <span id="mcRequiredTag" style="color:#ef4444; display:none;">* Required for Medical Leave</span>
                </label>
                <input type="file" id="attachment" name="attachment" class="form-control" accept=".pdf,image/jpeg,image/png,image/webp">
            </div>
        </div>

        <button type="submit" class="btn btn-primary">
            <i class='bx bx-send'></i> Submit Leave Application
        </button>
    </form>
</div>

<!-- 3. COMPLETE LEAVE APPLICATION HISTORY TABLE -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-history'></i> My Leave Application History</h2>
        <span class="badge badge-info"><?= count($allLeaves) ?> Total Record(s)</span>
    </div>

    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Leave Type</th>
                    <th>Dates</th>
                    <th>Days</th>
                    <th>Reason</th>
                    <th>Reference File</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($allLeaves)): ?>
                    <tr><td colspan="7" style="color:var(--text-muted);">No leave applications submitted yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($allLeaves as $lv): ?>
                        <?php
                            $stBadge = match($lv['status']) {
                                'approved' => 'badge-success',
                                'rejected' => 'badge-danger',
                                default    => 'badge-warning'
                            };
                        ?>
                        <tr>
                            <td><strong><?= e($lv['leave_type']) ?></strong></td>
                            <td style="font-size:0.84rem; white-space:nowrap;">
                                <?= date('d M Y', strtotime($lv['start_date'])) ?> → <?= date('d M Y', strtotime($lv['end_date'])) ?>
                            </td>
                            <td><strong><?= (int)$lv['total_days'] ?></strong></td>
                            <td style="max-width:240px; font-size:0.84rem;">
                                <?= e($lv['reason']) ?>
                                <?php if (!empty($lv['admin_remark'])): ?>
                                    <div style="font-size:0.76rem; color:var(--cyan-accent); margin-top:3px;">
                                        HR Note: <?= e($lv['admin_remark']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($lv['attachment_path'])): ?>
                                    <button type="button"
                                            class="btn btn-accent"
                                            style="padding:5px 11px; font-size:0.78rem;"
                                            onclick="openFilePreview(<?= htmlspecialchars(json_encode($lv['attachment_path']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($lv['leave_type'] . ' (' . $lv['start_date'] . ')'), ENT_QUOTES, 'UTF-8') ?>)">
                                        <i class='bx bx-file-find'></i> View File
                                    </button>
                                <?php else: ?>
                                    <span style="color:var(--text-muted); font-size:0.8rem;">No file</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $stBadge ?>">
                                    <?= ucfirst(e($lv['status'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($lv['status'] === 'pending'): ?>
                                    <form method="POST" action="" onsubmit="return confirm('Withdraw this pending leave request?');" style="display:inline;">
                                        <input type="hidden" name="action" value="cancel_leave">
                                        <input type="hidden" name="leave_id" value="<?= (int)$lv['id'] ?>">
                                        <button type="submit" class="btn btn-ghost" style="padding:5px 10px; font-size:0.76rem; color:#f87171;">
                                            <i class='bx bx-trash'></i> Withdraw
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span style="color:var(--text-muted); font-size:0.78rem;">Locked</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL 1: LEAVE CATEGORY HISTORY POPUP -->
<div class="modal-backdrop" id="categoryModal">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h3 class="modal-title" id="catModalTitle">
                <i class='bx bx-folder-open'></i> Leave Category History
            </h3>
            <button type="button" class="modal-close" onclick="hideLeaveModal('categoryModal')" aria-label="Close">
                <i class='bx bx-x'></i>
            </button>
        </div>
        <div class="modal-body" id="catModalBody">
            <!-- Populated dynamically by JS -->
        </div>
    </div>
</div>

<!-- MODAL 2: DOCUMENT / REFERENCE PREVIEW POPUP -->
<div class="modal-backdrop" id="fileModal" style="z-index:2050;">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h3 class="modal-title" id="fileModalTitle">
                <i class='bx bx-file-find'></i> Reference Document
            </h3>
            <div style="display:flex; gap:8px; align-items:center;">
                <a id="fileDownloadLink" href="#" target="_blank" class="btn btn-accent" style="padding:6px 12px; font-size:0.8rem;">
                    <i class='bx bx-link-external'></i> Open
                </a>
                <button type="button" class="modal-close" onclick="hideLeaveModal('fileModal')" aria-label="Close">
                    <i class='bx bx-x'></i>
                </button>
            </div>
        </div>
        <div class="modal-body" id="fileModalBody" style="text-align:center; background:#040812;">
            <!-- PDF iframe or Image rendered here -->
        </div>
    </div>
</div>

<script>
const TODAY_STR      = <?= json_encode($today) ?>;
const MIN_5DAY_STR   = <?= json_encode($min5Day) ?>;
const GROUPED_LEAVES = <?= json_encode($groupedByType) ?>;

// Collision-proof Modal Helpers
function showLeaveModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('active');
    document.body.style.overflow = 'hidden';
}

function hideLeaveModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('active');
    if (!document.querySelector('.modal-backdrop.active')) {
        document.body.style.overflow = '';
    }
}

document.getElementById('categoryModal')?.addEventListener('click', function(e) {
    if (e.target === this) hideLeaveModal('categoryModal');
});

document.getElementById('fileModal')?.addEventListener('click', function(e) {
    if (e.target === this) hideLeaveModal('fileModal');
});

// 1. Enforce Same-Day vs 5-Day Advance Notice Dynamically
function updateDateConstraints() {
    const select   = document.getElementById('leave_type');
    const opt      = select.options[select.selectedIndex];
    const startIn  = document.getElementById('start_date');
    const endIn    = document.getElementById('end_date');
    const notice   = document.getElementById('policyNotice');
    const mcTag    = document.getElementById('mcRequiredTag');
    const fileIn   = document.getElementById('attachment');

    if (!opt || !opt.value) {
        notice.innerHTML = `<i class='bx bx-info-circle'></i> Select a leave category to check notice period rules`;
        mcTag.style.display = 'none';
        fileIn.required = false;
        return;
    }

    const isSameDay  = opt.dataset.sameday === '1';
    const minAllowed = isSameDay ? TODAY_STR : MIN_5DAY_STR;

    startIn.min = minAllowed;
    if (startIn.value && startIn.value < minAllowed) {
        startIn.value = minAllowed;
    }
    endIn.min = startIn.value || minAllowed;

    if (isSameDay) {
        notice.innerHTML = `<i class='bx bx-check-shield' style="color:#10b981;"></i> <strong>${opt.value}:</strong> Same-day application permitted (from Today).`;
    } else {
        notice.innerHTML = `<i class='bx bx-time-five' style="color:#fbbf24;"></i> <strong>${opt.value}:</strong> Requires at least <strong>5 days advance notice</strong> (Earliest: ${MIN_5DAY_STR}).`;
    }

    if (opt.value === 'Medical Leave') {
        mcTag.style.display = 'inline';
        fileIn.required = true;
    } else {
        mcTag.style.display = 'none';
        fileIn.required = false;
    }

    calculateLeaveDays();
}

// 2. Live Duration Calculation
function calculateLeaveDays() {
    const startIn = document.getElementById('start_date');
    const endIn   = document.getElementById('end_date');
    const display = document.getElementById('durationDisplay');

    if (startIn.value) {
        endIn.min = startIn.value;
        if (!endIn.value || endIn.value < startIn.value) {
            endIn.value = startIn.value;
        }
    }

    if (startIn.value && endIn.value) {
        const d1 = new Date(startIn.value);
        const d2 = new Date(endIn.value);
        const diffDays = Math.round((d2 - d1) / (1000 * 60 * 60 * 24)) + 1;
        display.textContent = diffDays > 0 ? `${diffDays} Day(s)` : '0 Day(s)';
    } else {
        display.textContent = '0 Day(s)';
    }
}

// 3. Open Category History Modal on Balance Card Click
function openCategoryModal(category) {
    const titleEl = document.getElementById('catModalTitle');
    const bodyEl  = document.getElementById('catModalBody');
    const records = GROUPED_LEAVES[category] || [];

    titleEl.innerHTML = `<i class='bx bx-folder-open'></i> ${escapeHtml(category)} — History &amp; References`;

    if (records.length === 0) {
        bodyEl.innerHTML = `<p style="color:var(--text-muted); text-align:center; padding:24px 0;">No applications recorded under <strong>${escapeHtml(category)}</strong> yet.</p>`;
    } else {
        let rowsHtml = records.map(r => {
            const badgeClass = r.status === 'approved' ? 'badge-success' : (r.status === 'rejected' ? 'badge-danger' : 'badge-warning');
            const fileBtn = r.attachment_path
                ? `<button type="button" class="btn btn-accent" style="padding:4px 10px; font-size:0.76rem;" onclick="openFilePreview('${escapeAttr(r.attachment_path)}', '${escapeAttr(category + ' (' + r.start_date + ')')}')"><i class='bx bx-file-find'></i> View Reference</button>`
                : `<span style="color:var(--text-muted); font-size:0.78rem;">None</span>`;

            return `
                <tr>
                    <td style="white-space:nowrap;"><strong>${escapeHtml(r.start_date)}</strong> → ${escapeHtml(r.end_date)}</td>
                    <td><strong>${r.total_days}</strong></td>
                    <td style="font-size:0.83rem;">${escapeHtml(r.reason)}</td>
                    <td>${fileBtn}</td>
                    <td><span class="badge ${badgeClass}">${escapeHtml(r.status)}</span></td>
                </tr>
            `;
        }).join('');

        bodyEl.innerHTML = `
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Dates</th>
                            <th>Days</th>
                            <th>Reason</th>
                            <th>Reference File</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>${rowsHtml}</tbody>
                </table>
            </div>
        `;
    }

    showLeaveModal('categoryModal');
}

// 4. Open Document Reference Popup (Supports PDF & Images)
function openFilePreview(filePath, titleLabel) {
    const titleEl = document.getElementById('fileModalTitle');
    const bodyEl  = document.getElementById('fileModalBody');
    const dlLink  = document.getElementById('fileDownloadLink');

    titleEl.innerHTML = `<i class='bx bx-file-find'></i> Reference: ${escapeHtml(titleLabel)}`;
    dlLink.href = filePath;

    const ext = filePath.split('.').pop().toLowerCase();
    if (ext === 'pdf') {
        bodyEl.innerHTML = `<iframe src="${escapeAttr(filePath)}" style="width:100%; height:68vh; border:none; border-radius:8px; background:#ffffff;"></iframe>`;
    } else {
        bodyEl.innerHTML = `<img src="${escapeAttr(filePath)}" alt="Leave Reference" style="max-width:100%; max-height:68vh; border-radius:10px; border:1px solid var(--border-cyan);">`;
    }

    showLeaveModal('fileModal');
}

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function escapeAttr(str) {
    return String(str ?? '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
}
</script>

<?php require_once 'emp_footer.php'; ?>