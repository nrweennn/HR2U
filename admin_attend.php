<?php
// Load database & session configuration BEFORE any HTML output so exports stay uncorrupted
require_once 'config.php'; // Ensure this initializes $pdo, session_start(), e(), and logActivity()

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verify admin access before processing exports or actions
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$success = '';
$error   = '';

// ============================================================================
// 1. CAPTURE FILTER PARAMETERS (Shared by Table View & All Export Formats)
// ============================================================================
$empFilter    = trim($_GET['emp_id'] ?? '');
$deptFilter   = (int)($_GET['department'] ?? 0);
$statusFilter = trim($_GET['status'] ?? '');
$dateFrom     = trim($_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days')));
$dateTo       = trim($_GET['date_to'] ?? date('Y-m-d'));

$where  = [];
$params = [];

if ($empFilter !== '') {
    $where[]  = "(u.employee_code LIKE ? OR u.full_name LIKE ?)";
    $like     = "%$empFilter%";
    $params[] = $like;
    $params[] = $like;
}

if ($deptFilter > 0) {
    $where[]  = "u.department_id = ?";
    $params[] = $deptFilter;
}

if (in_array($statusFilter, ['present', 'late', 'absent'], true)) {
    $where[]  = "a.status = ?";
    $params[] = $statusFilter;
}

if ($dateFrom !== '') {
    $where[]  = "a.attendance_date >= ?";
    $params[] = $dateFrom;
}

if ($dateTo !== '') {
    $where[]  = "a.attendance_date <= ?";
    $params[] = $dateTo;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// ============================================================================
// 2. HANDLE CSV, EXCEL & PDF EXPORTS BEFORE ANY HTML OUTPUT (?export=csv|excel|pdf)
// ============================================================================
$exportFormat = $_GET['export'] ?? '';

if (in_array($exportFormat, ['csv', 'excel', 'pdf'], true)) {
    $exportStmt = $pdo->prepare("
        SELECT u.employee_code,
               u.full_name,
               COALESCE(d.department_name, 'Unassigned') AS department_name,
               a.attendance_date,
               COALESCE(a.clock_in, '-') AS clock_in,
               COALESCE(a.clock_out, '-') AS clock_out,
               UPPER(a.status) AS status,
               COALESCE(a.remarks, '') AS remarks
        FROM attendance a
        JOIN users u ON a.user_id = u.id
        LEFT JOIN departments d ON u.department_id = d.id
        $whereSql
        ORDER BY a.attendance_date DESC, u.employee_code ASC
    ");
    $exportStmt->execute($params);
    $exportRows = $exportStmt->fetchAll();

    if (ob_get_length()) {
        ob_end_clean();
    }

    $fileTag = ($empFilter !== '' ? preg_replace('/[^A-Za-z0-9\-]/', '', $empFilter) . '_' : '')
             . ($dateFrom !== '' ? $dateFrom : 'all') . '_to_' . ($dateTo !== '' ? $dateTo : 'all');

    // A. CSV EXPORT
    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hr2u_attendance_' . $fileTag . '.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Employee ID', 'Full Name', 'Department', 'Date', 'Clock In', 'Clock Out', 'Status', 'Remarks']);

        foreach ($exportRows as $r) {
            fputcsv($out, [
                $r['employee_code'],
                $r['full_name'],
                $r['department_name'],
                $r['attendance_date'],
                $r['clock_in'],
                $r['clock_out'],
                $r['status'],
                $r['remarks'],
            ]);
        }
        fclose($out);
        exit;
    }

    // B. EXCEL (.XLS) EXPORT
    if ($exportFormat === 'excel') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="hr2u_attendance_' . $fileTag . '.xls"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
        echo '<head><meta charset="UTF-8"><style>
                table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
                th { background-color: #881337; color: #facc15; font-weight: bold; border: 1px solid #4c0519; padding: 8px 12px; text-align: left; }
                td { border: 1px solid #d1d5db; padding: 6px 10px; mso-number-format:"\@"; }
              </style></head><body>';

        echo '<table>';
        echo '<tr><th colspan="8" style="font-size:13pt; background-color:#4c0519; color:#ffffff;">HR2U Attendance Report (' . htmlspecialchars($fileTag) . ')</th></tr>';
        echo '<tr>
                <th>Employee ID</th>
                <th>Full Name</th>
                <th>Department</th>
                <th>Date</th>
                <th>Clock In</th>
                <th>Clock Out</th>
                <th>Status</th>
                <th>Remarks</th>
              </tr>';

        foreach ($exportRows as $r) {
            $statusColor = match ($r['status']) {
                'PRESENT' => '#dcfce7',
                'LATE'    => '#fef3c7',
                'ABSENT'  => '#fee2e2',
                default   => '#ffffff',
            };

            echo '<tr>';
            echo '<td>' . htmlspecialchars($r['employee_code']) . '</td>';
            echo '<td>' . htmlspecialchars($r['full_name']) . '</td>';
            echo '<td>' . htmlspecialchars($r['department_name']) . '</td>';
            echo '<td>' . htmlspecialchars($r['attendance_date']) . '</td>';
            echo '<td>' . htmlspecialchars($r['clock_in']) . '</td>';
            echo '<td>' . htmlspecialchars($r['clock_out']) . '</td>';
            echo '<td style="background-color:' . $statusColor . '; font-weight:bold;">' . htmlspecialchars($r['status']) . '</td>';
            echo '<td>' . htmlspecialchars($r['remarks']) . '</td>';
            echo '</tr>';
        }

        echo '</table></body></html>';
        exit;
    }

    // C. PDF PRINTABLE REPORT EXPORT (Zero External Libraries, Instant Browser PDF)
    if ($exportFormat === 'pdf') {
        $presentCnt = 0;
        $lateCnt    = 0;
        $absentCnt  = 0;
        foreach ($exportRows as $r) {
            if ($r['status'] === 'PRESENT') $presentCnt++;
            elseif ($r['status'] === 'LATE') $lateCnt++;
            elseif ($r['status'] === 'ABSENT') $absentCnt++;
        }
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <title>HR2U Attendance Report - <?= htmlspecialchars($fileTag) ?></title>
            <style>
                @page { size: A4 landscape; margin: 12mm; }
                * { box-sizing: border-box; margin: 0; padding: 0; }
                body { font-family: 'Segoe UI', Arial, sans-serif; color: #1f2937; background: #fff; font-size: 11px; }
                .report-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #881337; padding-bottom: 10px; margin-bottom: 14px; }
                .report-title h1 { font-size: 18px; color: #881337; letter-spacing: 0.3px; }
                .report-title p { font-size: 11px; color: #6b7280; margin-top: 2px; }
                .report-meta { text-align: right; font-size: 10.5px; color: #4b5563; line-height: 1.5; }
                .summary-strip { display: flex; gap: 14px; margin-bottom: 14px; }
                .summary-pill { border: 1px solid #e5e7eb; border-left: 4px solid #881337; padding: 6px 12px; border-radius: 4px; background: #f9fafb; }
                .summary-pill strong { font-size: 13px; color: #111827; margin-left: 4px; }
                table { width: 100%; border-collapse: collapse; }
                th { background: #881337; color: #fde047; text-align: left; padding: 7px 8px; font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.4px; border: 1px solid #4c0519; }
                td { padding: 6px 8px; border: 1px solid #d1d5db; vertical-align: middle; }
                tr:nth-child(even) td { background: #f9fafb; }
                .badge { padding: 2px 6px; border-radius: 3px; font-weight: 700; font-size: 9.5px; display: inline-block; }
                .b-present { background: #dcfce7; color: #166534; }
                .b-late { background: #fef3c7; color: #92400e; }
                .b-absent { background: #fee2e2; color: #991b1b; }
                .no-print { background: #4c0519; color: #fff; padding: 10px 16px; display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; border-radius: 6px; }
                .no-print button { background: #eab308; color: #1f2937; border: none; padding: 6px 14px; font-weight: 700; border-radius: 4px; cursor: pointer; }
                @media print { .no-print { display: none; } }
            </style>
        </head>
        <body onload="window.print()">
            <div class="no-print">
                <span><strong>PDF Print Preview Ready</strong> — Select "Save as PDF" in the print dialog.</span>
                <button onclick="window.print()">Save / Print PDF</button>
            </div>

            <div class="report-header">
                <div class="report-title">
                    <h1>HR2U ATTENDANCE REPORT</h1>
                    <p>Filter Scope: <?= htmlspecialchars($empFilter !== '' ? $empFilter : 'All Employees') ?> | Period: <?= htmlspecialchars(($dateFrom ?: 'Start') . ' to ' . ($dateTo ?: 'Present')) ?></p>
                </div>
                <div class="report-meta">
                    <div><strong>Generated:</strong> <?= date('d M Y, h:i A') ?></div>
                    <div><strong>Total Records:</strong> <?= count($exportRows) ?></div>
                </div>
            </div>

            <div class="summary-strip">
                <div class="summary-pill">Total Logs: <strong><?= count($exportRows) ?></strong></div>
                <div class="summary-pill" style="border-left-color:#10b981;">On-Time Present: <strong><?= $presentCnt ?></strong></div>
                <div class="summary-pill" style="border-left-color:#f59e0b;">Late Check-Ins: <strong><?= $lateCnt ?></strong></div>
                <div class="summary-pill" style="border-left-color:#ef4444;">Absent: <strong><?= $absentCnt ?></strong></div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th style="width:9%;">Emp ID</th>
                        <th style="width:18%;">Full Name</th>
                        <th style="width:14%;">Department</th>
                        <th style="width:10%;">Date</th>
                        <th style="width:9%;">Clock In</th>
                        <th style="width:9%;">Clock Out</th>
                        <th style="width:9%;">Status</th>
                        <th style="width:22%;">Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($exportRows)): ?>
                        <tr><td colspan="8" style="text-align:center; padding:18px;">No records found for the selected filter criteria.</td></tr>
                    <?php else: ?>
                        <?php foreach ($exportRows as $r):
                            $cls = match ($r['status']) {
                                'PRESENT' => 'b-present',
                                'LATE'    => 'b-late',
                                default   => 'b-absent',
                            };
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($r['employee_code']) ?></strong></td>
                                <td><?= htmlspecialchars($r['full_name']) ?></td>
                                <td><?= htmlspecialchars($r['department_name']) ?></td>
                                <td><?= htmlspecialchars($r['attendance_date']) ?></td>
                                <td><?= $r['clock_in'] !== '-' ? date('h:i A', strtotime($r['clock_in'])) : '-' ?></td>
                                <td><?= $r['clock_out'] !== '-' ? date('h:i A', strtotime($r['clock_out'])) : '-' ?></td>
                                <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($r['status']) ?></span></td>
                                <td><?= htmlspecialchars($r['remarks']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </body>
        </html>
        <?php
        exit;
    }
}

// ============================================================================
// 3. LOAD ADMIN HEADER LAYOUT FOR NORMAL PAGE RENDER
// ============================================================================
$pageTitle = 'Attendance Management';
require_once 'admin_header.php';

// ============================================================================
// 4. HANDLE POST ACTIONS (MANUAL ADD SINGLE ATTENDANCE LOG)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_attendance') {
    $userId   = (int)($_POST['user_id'] ?? 0);
    $attDate  = trim($_POST['attendance_date'] ?? '');
    $clockIn  = trim($_POST['clock_in'] ?? '');
    $clockOut = trim($_POST['clock_out'] ?? '');
    $status   = trim($_POST['status'] ?? 'present');
    $remarks  = trim($_POST['remarks'] ?? '');

    if ($userId <= 0 || $attDate === '') {
        $error = 'Please select an employee and attendance date.';
    } else {
        $chk = $pdo->prepare("SELECT id FROM attendance WHERE user_id = ? AND attendance_date = ? LIMIT 1");
        $chk->execute([$userId, $attDate]);

        if ($chk->fetch()) {
            $error = 'An attendance log already exists for this employee on ' . e($attDate) . '.';
        } else {
            $st = in_array($status, ['present', 'late', 'absent'], true) ? $status : 'present';
            $ins = $pdo->prepare("
                INSERT INTO attendance (user_id, attendance_date, clock_in, clock_out, status, remarks)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $userId,
                $attDate,
                $clockIn !== '' ? $clockIn : null,
                $clockOut !== '' ? $clockOut : null,
                $st,
                $remarks !== '' ? $remarks : 'Added manually by Admin'
            ]);

            logActivity($pdo, $adminId, 'Add Attendance', "Recorded $st attendance for user #$userId on $attDate.");
            $success = "Attendance record for <strong>" . e($attDate) . "</strong> added successfully.";
        }
    }
}

// ============================================================================
// 5. FETCH FILTERED SUMMARY METRICS & TABLE ROWS
// ============================================================================
$summaryStmt = $pdo->prepare("
    SELECT COUNT(*) AS total_rows,
           COALESCE(SUM(a.status = 'present'), 0) AS present_cnt,
           COALESCE(SUM(a.status = 'late'), 0) AS late_cnt,
           COALESCE(SUM(a.status = 'absent'), 0) AS absent_cnt
    FROM attendance a
    JOIN users u ON a.user_id = u.id
    $whereSql
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch();

$listStmt = $pdo->prepare("
    SELECT a.*, u.employee_code, u.full_name, COALESCE(d.department_name, 'Unassigned') AS department_name
    FROM attendance a
    JOIN users u ON a.user_id = u.id
    LEFT JOIN departments d ON u.department_id = d.id
    $whereSql
    ORDER BY a.attendance_date DESC, a.clock_in DESC
    LIMIT 150
");
$listStmt->execute($params);
$records = $listStmt->fetchAll();

// Dropdown options
$allEmployees = $pdo->query("SELECT id, employee_code, full_name FROM users WHERE role = 'employee' AND status = 'active' ORDER BY employee_code ASC")->fetchAll();
$departments  = $pdo->query("SELECT id, department_name FROM departments ORDER BY department_name ASC")->fetchAll();

// Build dynamic export URLs preserving subfolder path & active filters
$baseScript = htmlspecialchars($_SERVER['PHP_SELF']);

$csvQuery           = $_GET;
$csvQuery['export'] = 'csv';
$csvExportUrl       = $baseScript . '?' . http_build_query($csvQuery);

$excelQuery           = $_GET;
$excelQuery['export'] = 'excel';
$excelExportUrl       = $baseScript . '?' . http_build_query($excelQuery);

$pdfQuery           = $_GET;
$pdfQuery['export'] = 'pdf';
$pdfExportUrl       = $baseScript . '?' . http_build_query($pdfQuery);
?>

<style>
/* Lightweight Export Dropdown (Zero backdrop-filter lag) */
.export-dropdown { position: relative; display: inline-block; }
.export-menu {
    display: none;
    position: absolute;
    right: 0;
    top: calc(100% + 6px);
    min-width: 185px;
    background: var(--card-bg, #1f0a12);
    border: 1px solid var(--border-gold, rgba(212, 175, 55, 0.35));
    border-radius: 8px;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.35);
    z-index: 50;
    overflow: hidden;
}
.export-menu.open { display: block; }
.export-menu a {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 10px 14px;
    font-size: 0.84rem;
    font-weight: 600;
    color: var(--text-main, #f3edf0);
    text-decoration: none;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}
.export-menu a:last-child { border-bottom: none; }
.export-menu a:hover { background: rgba(212, 175, 55, 0.14); color: var(--gold-bright, #facc15); }
</style>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <span><?= $success ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <span><?= e($error) ?></span></div>
<?php endif; ?>

<!-- Filtered KPI Summary -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Matching Logs</div>
        <div class="stat-value"><?= number_format((int)$summary['total_rows']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">On-Time Present</div>
        <div class="stat-value" style="color:#10b981;"><?= number_format((int)$summary['present_cnt']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Late Check-Ins</div>
        <div class="stat-value" style="color:#f59e0b;"><?= number_format((int)$summary['late_cnt']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Absent</div>
        <div class="stat-value" style="color:#ef4444;"><?= number_format((int)$summary['absent_cnt']) ?></div>
    </div>
</div>

<!-- Manual Add Attendance Form -->
<div class="card" style="margin-bottom:22px;">
    <div class="card-header">
        <h2><i class='bx bx-plus-circle'></i> Add Attendance Record</h2>
        <span class="badge badge-info">Manual Entry</span>
    </div>

    <form method="POST" action="">
        <input type="hidden" name="action" value="add_attendance">

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px;">
            <div class="form-group">
                <label for="user_id">Employee *</label>
                <select id="user_id" name="user_id" class="form-control" required>
                    <option value="">-- Select Employee --</option>
                    <?php foreach ($allEmployees as $emp): ?>
                        <option value="<?= (int)$emp['id'] ?>">
                            <?= e($emp['employee_code']) ?> — <?= e($emp['full_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="attendance_date">Date *</label>
                <input type="date" id="attendance_date" name="attendance_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
            </div>

            <div class="form-group">
                <label for="clock_in">Clock In</label>
                <input type="time" id="clock_in" name="clock_in" class="form-control" value="07:55">
            </div>

            <div class="form-group">
                <label for="clock_out">Clock Out</label>
                <input type="time" id="clock_out" name="clock_out" class="form-control" value="17:05">
            </div>

            <div class="form-group">
                <label for="status">Status *</label>
                <select id="status" name="status" class="form-control">
                    <option value="present">Present</option>
                    <option value="late">Late</option>
                    <option value="absent">Absent</option>
                </select>
            </div>
        </div>

        <div style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
            <div class="form-group" style="flex:1; min-width:250px; margin-bottom:0;">
                <label for="remarks">Remarks / Location Note</label>
                <input type="text" id="remarks" name="remarks" class="form-control" placeholder="e.g., GPS Verified (40m from HQ) | Regular Shift">
            </div>

            <button type="submit" class="btn btn-maroon">
                <i class='bx bx-save'></i> Save Attendance Log
            </button>
        </div>
    </form>
</div>

<!-- Filter & Single-Button Multi-Format Export Card -->
<div class="card">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <div>
            <h2><i class='bx bx-filter-alt'></i> Attendance Logs &amp; Selective Export</h2>
            <p style="font-size:0.8rem; color:var(--text-muted); margin-top:2px;">
                Filter by Employee ID, Department, Status, or Date Range — then click Export to download in PDF, Excel, or CSV.
            </p>
        </div>

        <!-- Single Compact Export Button with Format Picker -->
        <div class="export-dropdown" id="exportDropdown">
            <button type="button"
                    class="btn btn-gold"
                    style="padding:7px 14px; font-size:0.84rem;"
                    onclick="document.getElementById('exportMenu').classList.toggle('open')">
                <i class='bx bx-export'></i> Export (<?= number_format((int)$summary['total_rows']) ?>) <i class='bx bx-chevron-down'></i>
            </button>
            <div class="export-menu" id="exportMenu">
                <a href="<?= e($pdfExportUrl) ?>" target="_blank">
                    <i class='bx bxs-file-pdf' style="color:#ef4444; font-size:1.1rem;"></i> Export as PDF
                </a>
                <a href="<?= e($excelExportUrl) ?>">
                    <i class='bx bxs-spreadsheet' style="color:#10b981; font-size:1.1rem;"></i> Export as Excel (.xls)
                </a>
                <a href="<?= e($csvExportUrl) ?>">
                    <i class='bx bx-file' style="color:#eab308; font-size:1.1rem;"></i> Export as CSV (.csv)
                </a>
            </div>
        </div>
    </div>

    <!-- Category Filter Form -->
    <form method="GET" action="" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap:12px; align-items:end; margin-bottom:18px;">
        <div class="form-group" style="margin-bottom:0;">
            <label for="emp_id">Employee ID / Name</label>
            <input type="text"
                   id="emp_id"
                   name="emp_id"
                   class="form-control"
                   placeholder="e.g. EMP-001 or Aiman"
                   value="<?= e($empFilter) ?>">
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="department">Department</label>
            <select id="department" name="department" class="form-control">
                <option value="0">All Departments</option>
                <?php foreach ($departments as $d): ?>
                    <option value="<?= (int)$d['id'] ?>" <?= $deptFilter === (int)$d['id'] ? 'selected' : '' ?>>
                        <?= e($d['department_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="filter_status">Status</label>
            <select id="filter_status" name="status" class="form-control">
                <option value="">All Statuses</option>
                <option value="present" <?= $statusFilter === 'present' ? 'selected' : '' ?>>Present</option>
                <option value="late" <?= $statusFilter === 'late' ? 'selected' : '' ?>>Late</option>
                <option value="absent" <?= $statusFilter === 'absent' ? 'selected' : '' ?>>Absent</option>
            </select>
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="date_from">From Date</label>
            <input type="date" id="date_from" name="date_from" class="form-control" value="<?= e($dateFrom) ?>">
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="date_to">To Date</label>
            <input type="date" id="date_to" name="date_to" class="form-control" value="<?= e($dateTo) ?>">
        </div>

        <div style="display:flex; gap:8px;">
            <button type="submit" class="btn btn-maroon" style="flex:1; justify-content:center;">
                <i class='bx bx-search'></i> Filter
            </button>
            <a href="<?= $baseScript ?>?date_from=&date_to=" class="btn btn-ghost" title="Show All Records">
                All
            </a>
        </div>
    </form>

    <!-- Attendance Table -->
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Employee ID</th>
                    <th>Employee Name</th>
                    <th>Department</th>
                    <th>Date</th>
                    <th>Clock In</th>
                    <th>Clock Out</th>
                    <th>Status</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($records)): ?>
                    <tr>
                        <td colspan="8" style="text-align:center; padding:26px; color:var(--text-muted);">
                            No attendance records found for the selected filter criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($records as $row): ?>
                        <tr>
                            <td><strong style="color:var(--gold-bright);"><?= e($row['employee_code']) ?></strong></td>
                            <td><strong><?= e($row['full_name']) ?></strong></td>
                            <td style="font-size:0.84rem;"><?= e($row['department_name']) ?></td>
                            <td style="white-space:nowrap;"><?= e($row['attendance_date']) ?></td>
                            <td><?= $row['clock_in'] ? date('h:i A', strtotime($row['clock_in'])) : '—' ?></td>
                            <td><?= $row['clock_out'] ? date('h:i A', strtotime($row['clock_out'])) : '—' ?></td>
                            <td>
                                <?php if ($row['status'] === 'present'): ?>
                                    <span class="badge badge-success">Present</span>
                                <?php elseif ($row['status'] === 'late'): ?>
                                    <span class="badge badge-warning">Late</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Absent</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:0.82rem; color:var(--text-muted);"><?= e($row['remarks'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ((int)$summary['total_rows'] > 150): ?>
        <div style="margin-top:12px; font-size:0.8rem; color:var(--text-muted);">
            Showing the latest 150 records on screen for fast performance. Use the <strong>Export</strong> menu above to download all <strong><?= number_format((int)$summary['total_rows']) ?></strong> matching rows.
        </div>
    <?php endif; ?>
</div>

<script>
// Close export dropdown when clicking outside
document.addEventListener('click', function(e) {
    const dropdown = document.getElementById('exportDropdown');
    const menu = document.getElementById('exportMenu');
    if (dropdown && menu && !dropdown.contains(e.target)) {
        menu.classList.remove('open');
    }
});
</script>

<?php require_once 'admin_footer.php'; ?>