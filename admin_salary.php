<?php
// Load database & session configuration BEFORE any HTML output so exports stay uncorrupted
require_once 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$success = '';
$error   = '';

// ============================================================================
// 1. HELPER: TALLY WORKING HOURS, LEAVES & STATUTORY DEDUCTIONS (EPF/SOCSO/EIS)
// ============================================================================
function calculateEmployeePayrollMetrics(PDO $pdo, int $userId, string $salaryMonth, float $basicSalary, float $allowances): array
{
    $monthStart = $salaryMonth . '-01';
    $monthEnd   = date('Y-m-t', strtotime($monthStart));
    $today      = date('Y-m-d');
    $evalEnd    = ($monthEnd > $today && $salaryMonth === date('Y-m')) ? $today : $monthEnd;

    $scheduledWorkDays = 0;
    $cursor = strtotime($monthStart);
    $endTs  = strtotime($evalEnd);
    while ($cursor <= $endTs) {
        if ((int)date('N', $cursor) <= 5) {
            $scheduledWorkDays++;
        }
        $cursor = strtotime('+1 day', $cursor);
    }
    $standardMonthDays = 22;

    // Tally Attendance Logs & Actual Working Hours
    $attStmt = $pdo->prepare("
        SELECT attendance_date, clock_in, clock_out, status
        FROM attendance
        WHERE user_id = ?
          AND attendance_date BETWEEN ? AND ?
    ");
    $attStmt->execute([$userId, $monthStart, $monthEnd]);
    $attRows = $attStmt->fetchAll();

    $daysWorked   = 0;
    $totalSeconds = 0;

    foreach ($attRows as $r) {
        if (in_array($r['status'], ['present', 'late'], true)) {
            $daysWorked++;
            if (!empty($r['clock_in']) && !empty($r['clock_out'])) {
                $inTs  = strtotime($r['attendance_date'] . ' ' . $r['clock_in']);
                $outTs = strtotime($r['attendance_date'] . ' ' . $r['clock_out']);
                if ($outTs > $inTs) {
                    $shiftSec = $outTs - $inTs;
                    if ($shiftSec > 18000) {
                        $shiftSec -= 3600;
                    }
                    $totalSeconds += max(0, $shiftSec);
                }
            } else {
                $totalSeconds += 28800;
            }
        }
    }
    $workedHours = round($totalSeconds / 3600, 1);

    // Tally Approved Leaves Overlapping This Month
    $leaveStmt = $pdo->prepare("
        SELECT leave_type, start_date, end_date
        FROM leave_requests
        WHERE user_id = ?
          AND status = 'approved'
          AND start_date <= ?
          AND end_date >= ?
    ");
    $leaveStmt->execute([$userId, $monthEnd, $monthStart]);
    $leaveRows = $leaveStmt->fetchAll();

    $paidLeaveDays   = 0;
    $unpaidLeaveDays = 0;

    foreach ($leaveRows as $lv) {
        $ovStart = max(strtotime($monthStart), strtotime($lv['start_date']));
        $ovEnd   = min(strtotime($monthEnd), strtotime($lv['end_date']));
        $daysInMonth = 0;

        for ($ts = $ovStart; $ts <= $ovEnd; $ts = strtotime('+1 day', $ts)) {
            if ((int)date('N', $ts) <= 5) {
                $daysInMonth++;
            }
        }

        if (stripos($lv['leave_type'], 'unpaid') !== false) {
            $unpaidLeaveDays += $daysInMonth;
        } else {
            $paidLeaveDays += $daysInMonth;
        }
    }

    // Unexcused Absences & Unpaid Wage Deduction
    $accountedDays     = $daysWorked + $paidLeaveDays + $unpaidLeaveDays;
    $unexcusedAbsences = max(0, $scheduledWorkDays - $accountedDays);
    $totalUnpaidDays   = $unpaidLeaveDays + $unexcusedAbsences;

    $dailyRate       = $basicSalary / $standardMonthDays;
    $unpaidDeduction = round($dailyRate * $totalUnpaidDays, 2);

    // Malaysian Statutory Calculations (EPF, SOCSO, EIS)
    $grossSubjectToStatutory = max(0, ($basicSalary - $unpaidDeduction) + $allowances);
    $cappedSoscoWage         = min($grossSubjectToStatutory, 6000.00);

    $epfEmployee   = (float)ceil($grossSubjectToStatutory * 0.11);
    $socsoEmployee = round($cappedSoscoWage * 0.005, 2);
    $eisEmployee   = round($cappedSoscoWage * 0.002, 2);

    $epfEmployerRate = ($basicSalary <= 5000) ? 0.13 : 0.12;
    $epfEmployer     = (float)ceil($grossSubjectToStatutory * $epfEmployerRate);
    $socsoEmployer   = round($cappedSoscoWage * 0.0175, 2);
    $eisEmployer     = round($cappedSoscoWage * 0.002, 2);

    $totalDeductions = round($epfEmployee + $socsoEmployee + $eisEmployee + $unpaidDeduction, 2);
    $netSalary       = max(0, round(($basicSalary + $allowances) - $totalDeductions, 2));

    return [
        'scheduled_days'     => $scheduledWorkDays,
        'days_worked'        => $daysWorked,
        'worked_hours'       => $workedHours,
        'paid_leave_days'    => $paidLeaveDays,
        'unpaid_leave_days'  => $unpaidLeaveDays,
        'unexcused_absences' => $unexcusedAbsences,
        'unpaid_deduction'   => $unpaidDeduction,
        'epf_employee'       => $epfEmployee,
        'socso_employee'     => $socsoEmployee,
        'eis_employee'       => $eisEmployee,
        'epf_employer'       => $epfEmployer,
        'socso_employer'     => $socsoEmployer,
        'eis_employer'       => $eisEmployer,
        'total_deductions'   => $totalDeductions,
        'net_salary'         => $netSalary,
    ];
}

// ============================================================================
// 2. HANDLE FILTERS & CSV / EXCEL / PDF EXPORTS BEFORE HTML OUTPUT
// ============================================================================
$selectedMonth = trim($_GET['month'] ?? date('Y-m'));
$empFilter     = trim($_GET['emp_id'] ?? '');
$statusFilter  = trim($_GET['status'] ?? '');

$where  = [];
$params = [];

if ($selectedMonth !== '') {
    $where[]  = "s.salary_month = ?";
    $params[] = $selectedMonth;
}
if ($empFilter !== '') {
    $where[]  = "(u.employee_code LIKE ? OR u.full_name LIKE ?)";
    $like     = "%$empFilter%";
    $params[] = $like;
    $params[] = $like;
}
if (in_array($statusFilter, ['paid', 'pending'], true)) {
    $where[]  = "s.payment_status = ?";
    $params[] = $statusFilter;
}

$whereSql     = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$exportFormat = $_GET['export'] ?? '';

if (in_array($exportFormat, ['csv', 'excel', 'pdf'], true)) {
    $expStmt = $pdo->prepare("
        SELECT s.*, u.employee_code, u.full_name, COALESCE(d.department_name, 'Unassigned') AS department_name
        FROM salaries s
        JOIN users u ON s.user_id = u.id
        LEFT JOIN departments d ON u.department_id = d.id
        $whereSql
        ORDER BY s.salary_month DESC, u.employee_code ASC
    ");
    $expStmt->execute($params);
    $expRows = $expStmt->fetchAll();

    if (ob_get_length()) ob_end_clean();
    $fileTag = ($selectedMonth ?: 'all_months') . ($empFilter !== '' ? '_' . preg_replace('/[^A-Za-z0-9\-]/', '', $empFilter) : '');

    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="hr2u_payroll_' . $fileTag . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Employee ID', 'Full Name', 'Department', 'Month', 'Basic (RM)', 'Allowances (RM)', 'Deductions (RM)', 'Net Salary (RM)', 'Status']);
        foreach ($expRows as $r) {
            fputcsv($out, [
                $r['employee_code'],
                $r['full_name'],
                $r['department_name'],
                $r['salary_month'],
                number_format((float)$r['basic_salary'], 2, '.', ''),
                number_format((float)$r['allowances'], 2, '.', ''),
                number_format((float)$r['deductions'], 2, '.', ''),
                number_format((float)$r['net_salary'], 2, '.', ''),
                strtoupper($r['payment_status']),
            ]);
        }
        fclose($out);
        exit;
    }

    if ($exportFormat === 'excel') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="hr2u_payroll_' . $fileTag . '.xls"');
        echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"><head><meta charset="UTF-8"><style>
                table { border-collapse: collapse; font-family: Calibri, Arial, sans-serif; font-size: 11pt; }
                th { background: #881337; color: #facc15; border: 1px solid #4c0519; padding: 8px 10px; }
                td { border: 1px solid #d1d5db; padding: 6px 10px; }
              </style></head><body><table>';
        echo '<tr><th colspan="9" style="background:#4c0519; color:#fff;">HR2U Payroll Report (' . htmlspecialchars($fileTag) . ')</th></tr>';
        echo '<tr><th>Emp ID</th><th>Full Name</th><th>Department</th><th>Month</th><th>Basic (RM)</th><th>Allowances (RM)</th><th>Deductions (RM)</th><th>Net Salary (RM)</th><th>Status</th></tr>';
        foreach ($expRows as $r) {
            echo '<tr>';
            echo '<td style="mso-number-format:\'\@\'">' . htmlspecialchars($r['employee_code']) . '</td>';
            echo '<td>' . htmlspecialchars($r['full_name']) . '</td>';
            echo '<td>' . htmlspecialchars($r['department_name']) . '</td>';
            echo '<td style="mso-number-format:\'\@\'">' . htmlspecialchars($r['salary_month']) . '</td>';
            echo '<td>' . number_format((float)$r['basic_salary'], 2) . '</td>';
            echo '<td>' . number_format((float)$r['allowances'], 2) . '</td>';
            echo '<td>' . number_format((float)$r['deductions'], 2) . '</td>';
            echo '<td><strong>' . number_format((float)$r['net_salary'], 2) . '</strong></td>';
            echo '<td>' . strtoupper(htmlspecialchars($r['payment_status'])) . '</td>';
            echo '</tr>';
        }
        echo '</table></body></html>';
        exit;
    }

    if ($exportFormat === 'pdf') {
        $sumNet = array_sum(array_column($expRows, 'net_salary'));
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <title>HR2U Payroll Report - <?= htmlspecialchars($fileTag) ?></title>
            <style>
                @page { size: A4 landscape; margin: 12mm; }
                body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 11px; color: #1f2937; }
                .hdr { display: flex; justify-content: space-between; border-bottom: 3px solid #881337; padding-bottom: 10px; margin-bottom: 14px; }
                .hdr h1 { color: #881337; font-size: 18px; margin: 0; }
                table { width: 100%; border-collapse: collapse; }
                th { background: #881337; color: #fde047; padding: 7px 8px; text-align: left; border: 1px solid #4c0519; }
                td { padding: 6px 8px; border: 1px solid #d1d5db; }
                tr:nth-child(even) td { background: #f9fafb; }
                .no-print { background: #4c0519; color: #fff; padding: 10px 14px; margin-bottom: 12px; display: flex; justify-content: space-between; border-radius: 5px; }
                .no-print button { background: #eab308; border: none; padding: 6px 12px; font-weight: 700; cursor: pointer; border-radius: 4px; }
                @media print { .no-print { display: none; } }
            </style>
        </head>
        <body onload="window.print()">
            <div class="no-print">
                <span><strong>Payroll PDF Preview</strong> — Choose "Save as PDF" in your print dialog.</span>
                <button onclick="window.print()">Save / Print PDF</button>
            </div>
            <div class="hdr">
                <div><h1>HR2U PAYROLL REPORT</h1><div>Period: <?= htmlspecialchars($selectedMonth ?: 'All Months') ?> | Net Total: <strong>RM <?= number_format($sumNet, 2) ?></strong></div></div>
                <div style="text-align:right;">Generated: <?= date('d M Y, h:i A') ?><br>Records: <?= count($expRows) ?></div>
            </div>
            <table>
                <thead><tr><th>Emp ID</th><th>Full Name</th><th>Department</th><th>Month</th><th>Basic (RM)</th><th>Allowances (RM)</th><th>Deductions (RM)</th><th>Net Pay (RM)</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($expRows as $r): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($r['employee_code']) ?></strong></td>
                            <td><?= htmlspecialchars($r['full_name']) ?></td>
                            <td><?= htmlspecialchars($r['department_name']) ?></td>
                            <td><?= htmlspecialchars($r['salary_month']) ?></td>
                            <td><?= number_format((float)$r['basic_salary'], 2) ?></td>
                            <td><?= number_format((float)$r['allowances'], 2) ?></td>
                            <td><?= number_format((float)$r['deductions'], 2) ?></td>
                            <td><strong><?= number_format((float)$r['net_salary'], 2) ?></strong></td>
                            <td><?= strtoupper(htmlspecialchars($r['payment_status'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </body>
        </html>
        <?php
        exit;
    }
}

// ============================================================================
// 3. LOAD ADMIN HEADER LAYOUT
// ============================================================================
$pageTitle = 'Payroll & Statutory Management';
require_once 'admin_header.php';

// ============================================================================
// 4. HANDLE POST ACTIONS
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_single_payroll') {
        $userId      = (int)($_POST['user_id'] ?? 0);
        $salaryMonth = trim($_POST['salary_month'] ?? date('Y-m'));
        $basicSalary = max(0, (float)($_POST['basic_salary'] ?? 0));
        $allowances  = max(0, (float)($_POST['allowances'] ?? 0));
        $payStatus   = in_array($_POST['payment_status'] ?? '', ['paid', 'pending'], true) ? $_POST['payment_status'] : 'pending';

        if ($userId <= 0 || $basicSalary <= 0) {
            $error = 'Please select an employee and enter a valid basic salary.';
        } else {
            $calc = calculateEmployeePayrollMetrics($pdo, $userId, $salaryMonth, $basicSalary, $allowances);

            $chk = $pdo->prepare("SELECT id FROM salaries WHERE user_id = ? AND salary_month = ? LIMIT 1");
            $chk->execute([$userId, $salaryMonth]);
            $existingId = $chk->fetchColumn();

            if ($existingId) {
                $upd = $pdo->prepare("UPDATE salaries SET basic_salary = ?, allowances = ?, deductions = ?, net_salary = ?, payment_status = ? WHERE id = ?");
                $upd->execute([$basicSalary, $allowances, $calc['total_deductions'], $calc['net_salary'], $payStatus, $existingId]);
                $msgVerb = 'updated';
            } else {
                $ins = $pdo->prepare("INSERT INTO salaries (user_id, salary_month, basic_salary, allowances, deductions, net_salary, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $ins->execute([$userId, $salaryMonth, $basicSalary, $allowances, $calc['total_deductions'], $calc['net_salary'], $payStatus]);
                $msgVerb = 'generated';
            }

            logActivity($pdo, $adminId, 'Payroll Saved', "Payslip $msgVerb for user #$userId ($salaryMonth) — Net RM {$calc['net_salary']}.");
            $success = "Payslip $msgVerb for <strong>$salaryMonth</strong> (Net Pay: <strong>RM " . number_format($calc['net_salary'], 2) . "</strong>).";
        }
    }

    if ($action === 'batch_generate_payroll') {
        $batchMonth  = trim($_POST['batch_month'] ?? date('Y-m'));
        $batchStatus = in_array($_POST['batch_status'] ?? '', ['paid', 'pending'], true) ? $_POST['batch_status'] : 'pending';

        try {
            $pdo->beginTransaction();

            $activeStaff = $pdo->query("SELECT id FROM users WHERE role = 'employee' AND status = 'active' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            $lastSalStmt = $pdo->prepare("SELECT basic_salary, allowances FROM salaries WHERE user_id = ? ORDER BY salary_month DESC LIMIT 1");
            $chkSalStmt  = $pdo->prepare("SELECT id FROM salaries WHERE user_id = ? AND salary_month = ? LIMIT 1");
            $insSalStmt  = $pdo->prepare("INSERT INTO salaries (user_id, salary_month, basic_salary, allowances, deductions, net_salary, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $updSalStmt  = $pdo->prepare("UPDATE salaries SET basic_salary = ?, allowances = ?, deductions = ?, net_salary = ?, payment_status = ? WHERE id = ?");

            $processed = 0;
            foreach ($activeStaff as $idx => $uid) {
                $lastSalStmt->execute([$uid]);
                $prev = $lastSalStmt->fetch();

                $basic = $prev ? (float)$prev['basic_salary'] : (3800 + (($idx % 6) * 500));
                $allow = $prev ? (float)$prev['allowances'] : (300 + (($idx % 3) * 150));

                $calc = calculateEmployeePayrollMetrics($pdo, (int)$uid, $batchMonth, $basic, $allow);

                $chkSalStmt->execute([$uid, $batchMonth]);
                $existId = $chkSalStmt->fetchColumn();

                if ($existId) {
                    $updSalStmt->execute([$basic, $allow, $calc['total_deductions'], $calc['net_salary'], $batchStatus, $existId]);
                } else {
                    $insSalStmt->execute([$uid, $batchMonth, $basic, $allow, $calc['total_deductions'], $calc['net_salary'], $batchStatus]);
                }
                $processed++;
            }

            $pdo->commit();
            logActivity($pdo, $adminId, 'Batch Payroll Sync', "Synced $processed payslips for $batchMonth.");
            $success = "Synced <strong>$processed</strong> payslip(s) for <strong>$batchMonth</strong>.";
            $selectedMonth = $batchMonth;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Batch payroll error: ' . $e->getMessage();
        }
    }

    if ($action === 'mark_paid') {
        $salId = (int)($_POST['salary_id'] ?? 0);
        if ($salId > 0) {
            $pdo->prepare("UPDATE salaries SET payment_status = 'paid' WHERE id = ?")->execute([$salId]);
            logActivity($pdo, $adminId, 'Salary Disbursed', "Marked salary #$salId as Paid.");
            $success = 'Payslip marked as <strong>Paid</strong>.';
        }
    }

    if ($action === 'delete_salary') {
        $salId = (int)($_POST['salary_id'] ?? 0);
        if ($salId > 0) {
            $pdo->prepare("DELETE FROM salaries WHERE id = ?")->execute([$salId]);
            logActivity($pdo, $adminId, 'Delete Payslip', "Deleted salary #$salId.");
            $success = 'Payslip record deleted.';
        }
    }
}

// ============================================================================
// 5. FETCH PAYROLL RECORDS & TALLIES
// ============================================================================
$listStmt = $pdo->prepare("
    SELECT s.*, u.employee_code, u.full_name, COALESCE(d.department_name, 'Unassigned') AS department_name
    FROM salaries s
    JOIN users u ON s.user_id = u.id
    LEFT JOIN departments d ON u.department_id = d.id
    $whereSql
    ORDER BY s.salary_month DESC, u.employee_code ASC
    LIMIT 150
");
$listStmt->execute($params);
$salaries = $listStmt->fetchAll();

$totalNetPayroll = 0.0;
$totalDeductions = 0.0;
$paidCount       = 0;
$pendingCount    = 0;

foreach ($salaries as &$row) {
    $row['tally'] = calculateEmployeePayrollMetrics(
        $pdo,
        (int)$row['user_id'],
        $row['salary_month'],
        (float)$row['basic_salary'],
        (float)$row['allowances']
    );
    $totalNetPayroll += (float)$row['net_salary'];
    $totalDeductions += (float)$row['deductions'];
    if ($row['payment_status'] === 'paid') {
        $paidCount++;
    } else {
        $pendingCount++;
    }
}
unset($row);

$allEmployees = $pdo->query("SELECT id, employee_code, full_name FROM users WHERE role = 'employee' AND status = 'active' ORDER BY employee_code ASC")->fetchAll();
$previewMonth = $selectedMonth !== '' ? $selectedMonth : date('Y-m');
$empSnapshots = [];

$lastPayLookup = $pdo->query("
    SELECT s1.user_id, s1.basic_salary, s1.allowances
    FROM salaries s1
    INNER JOIN (
        SELECT user_id, MAX(salary_month) AS max_m FROM salaries GROUP BY user_id
    ) s2 ON s1.user_id = s2.user_id AND s1.salary_month = s2.max_m
")->fetchAll(PDO::FETCH_UNIQUE);

foreach ($allEmployees as $emp) {
    $uid  = (int)$emp['id'];
    $defB = isset($lastPayLookup[$uid]) ? (float)$lastPayLookup[$uid]['basic_salary'] : 4000.00;
    $defA = isset($lastPayLookup[$uid]) ? (float)$lastPayLookup[$uid]['allowances'] : 300.00;
    $snap = calculateEmployeePayrollMetrics($pdo, $uid, $previewMonth, $defB, $defA);
    $snap['default_basic'] = $defB;
    $snap['default_allow'] = $defA;
    $empSnapshots[$uid] = $snap;
}

$baseScript = htmlspecialchars($_SERVER['PHP_SELF']);
$pdfUrl     = $baseScript . '?' . http_build_query(array_merge($_GET, ['export' => 'pdf']));
$excelUrl   = $baseScript . '?' . http_build_query(array_merge($_GET, ['export' => 'excel']));
$csvUrl     = $baseScript . '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));
?>

<style>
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
.calc-breakdown-box {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(135px, 1fr));
    gap: 10px;
    padding: 12px;
    border-radius: 8px;
    background: rgba(136, 19, 55, 0.14);
    border: 1px solid rgba(212, 175, 55, 0.25);
    margin: 12px 0 16px;
    font-size: 0.82rem;
}
.calc-item span { display: block; color: var(--text-muted); font-size: 0.74rem; }
.calc-item strong { font-size: 0.94rem; color: var(--text-main); }
</style>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <span><?= $success ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <span><?= e($error) ?></span></div>
<?php endif; ?>

<!-- Payroll KPI Overview -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Net Payroll</div>
        <div class="stat-value">RM <?= number_format($totalNetPayroll, 2) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Deductions</div>
        <div class="stat-value" style="color:#f59e0b;">RM <?= number_format($totalDeductions, 2) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Paid</div>
        <div class="stat-value" style="color:#10b981;"><?= $paidCount ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Pending</div>
        <div class="stat-value" style="color:#ef4444;"><?= $pendingCount ?></div>
    </div>
</div>

<!-- Top Row: Payslip Calculator & Batch Sync -->
<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap:20px; margin-bottom:22px;">

    <!-- 1. Single Employee Payslip Calculator -->
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-calculator'></i> Payslip Calculator</h2>
            <span class="badge badge-info">Auto EPF/SOCSO/EIS</span>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="action" value="save_single_payroll">

            <div style="display:grid; grid-template-columns: 1.3fr 1fr; gap:12px;">
                <div class="form-group">
                    <label for="calc_user_id">Employee *</label>
                    <select id="calc_user_id" name="user_id" class="form-control" required onchange="loadEmployeeSnapshot()">
                        <option value="">-- Choose Staff --</option>
                        <?php foreach ($allEmployees as $emp): ?>
                            <option value="<?= (int)$emp['id'] ?>">
                                <?= e($emp['employee_code']) ?> — <?= e($emp['full_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="calc_month">Month *</label>
                    <input type="month" id="calc_month" name="salary_month" class="form-control" value="<?= e($previewMonth) ?>" required>
                </div>
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:12px;">
                <div class="form-group">
                    <label for="calc_basic">Basic (RM) *</label>
                    <input type="number" step="0.01" min="0" id="calc_basic" name="basic_salary" class="form-control" value="4000.00" required oninput="recalcPayrollPreview()">
                </div>

                <div class="form-group">
                    <label for="calc_allow">Allowances (RM)</label>
                    <input type="number" step="0.01" min="0" id="calc_allow" name="allowances" class="form-control" value="300.00" oninput="recalcPayrollPreview()">
                </div>

                <div class="form-group">
                    <label for="calc_status">Status</label>
                    <select id="calc_status" name="payment_status" class="form-control">
                        <option value="pending">Pending</option>
                        <option value="paid">Paid</option>
                    </select>
                </div>
            </div>

            <div class="calc-breakdown-box">
                <div class="calc-item">
                    <span>Worked Hours / Days</span>
                    <strong id="pv_hours">0.0 hrs (0d)</strong>
                </div>
                <div class="calc-item">
                    <span>Leaves</span>
                    <strong id="pv_leaves">0d Paid / 0d Unpaid</strong>
                </div>
                <div class="calc-item">
                    <span>EPF + SOCSO + EIS</span>
                    <strong id="pv_statutory" style="color:#f59e0b;">RM 0.00</strong>
                </div>
                <div class="calc-item">
                    <span>Unpaid Ded.</span>
                    <strong id="pv_unpaid_ded" style="color:#f87171;">RM 0.00</strong>
                </div>
                <div class="calc-item">
                    <span>Employer Share</span>
                    <strong id="pv_employer" style="color:var(--text-muted);">RM 0.00</strong>
                </div>
                <div class="calc-item">
                    <span>Net Pay</span>
                    <strong id="pv_net" style="color:#10b981; font-size:1.05rem;">RM 0.00</strong>
                </div>
            </div>

            <button type="submit" class="btn btn-maroon">
                <i class='bx bx-check-shield'></i> Calculate &amp; Save
            </button>
        </form>
    </div>

    <!-- 2. Batch Monthly Payroll Sync -->
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-sync'></i> Batch Payroll Sync</h2>
            <span class="badge badge-warning">All Active Staff</span>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="action" value="batch_generate_payroll">

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                <div class="form-group">
                    <label for="batch_month">Payroll Month *</label>
                    <input type="month" id="batch_month" name="batch_month" class="form-control" value="<?= e($previewMonth) ?>" required>
                </div>

                <div class="form-group">
                    <label for="batch_status">Status</label>
                    <select id="batch_status" name="batch_status" class="form-control">
                        <option value="pending">Pending</option>
                        <option value="paid">Paid</option>
                    </select>
                </div>
            </div>

            <button type="submit" class="btn btn-gold" style="margin-top:8px;">
                <i class='bx bx-bolt-circle'></i> Auto-Calculate All Staff
            </button>
        </form>
    </div>

</div>

<!-- Payroll Ledger Card -->
<div class="card">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <h2><i class='bx bx-receipt'></i> Payroll Statements</h2>

        <div class="export-dropdown" id="payrollExportDropdown">
            <button type="button"
                    class="btn btn-gold"
                    style="padding:7px 14px; font-size:0.84rem;"
                    onclick="document.getElementById('payrollExportMenu').classList.toggle('open')">
                <i class='bx bx-export'></i> Export (<?= count($salaries) ?>) <i class='bx bx-chevron-down'></i>
            </button>
            <div class="export-menu" id="payrollExportMenu">
                <a href="<?= e($pdfUrl) ?>" target="_blank">
                    <i class='bx bxs-file-pdf' style="color:#ef4444; font-size:1.1rem;"></i> Export as PDF
                </a>
                <a href="<?= e($excelUrl) ?>">
                    <i class='bx bxs-spreadsheet' style="color:#10b981; font-size:1.1rem;"></i> Export as Excel (.xls)
                </a>
                <a href="<?= e($csvUrl) ?>">
                    <i class='bx bx-file' style="color:#eab308; font-size:1.1rem;"></i> Export as CSV (.csv)
                </a>
            </div>
        </div>
    </div>

    <!-- Filter Bar -->
    <form method="GET" action="" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap:12px; align-items:end; margin-bottom:18px;">
        <div class="form-group" style="margin-bottom:0;">
            <label for="filter_month">Month</label>
            <input type="month" id="filter_month" name="month" class="form-control" value="<?= e($selectedMonth) ?>">
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="filter_emp">Employee ID / Name</label>
            <input type="text" id="filter_emp" name="emp_id" class="form-control" placeholder="e.g. EMP-001" value="<?= e($empFilter) ?>">
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label for="filter_status">Status</label>
            <select id="filter_status" name="status" class="form-control">
                <option value="">All Statuses</option>
                <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
            </select>
        </div>

        <div style="display:flex; gap:8px;">
            <button type="submit" class="btn btn-maroon" style="flex:1; justify-content:center;">
                <i class='bx bx-search'></i> Filter
            </button>
            <a href="<?= $baseScript ?>?month=" class="btn btn-ghost">All</a>
        </div>
    </form>

    <!-- Payroll Table -->
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Employee</th>
                    <th>Month</th>
                    <th>Hours &amp; Leaves</th>
                    <th>Basic + Allow.</th>
                    <th>Deductions</th>
                    <th>Net Salary</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($salaries)): ?>
                    <tr>
                        <td colspan="8" style="text-align:center; padding:26px; color:var(--text-muted);">
                            No payroll records found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($salaries as $s):
                        $t = $s['tally'];
                    ?>
                        <tr>
                            <td>
                                <strong style="color:var(--gold-bright);"><?= e($s['employee_code']) ?></strong> — <strong><?= e($s['full_name']) ?></strong>
                                <div style="font-size:0.75rem; color:var(--text-muted);"><?= e($s['department_name']) ?></div>
                            </td>
                            <td style="white-space:nowrap; font-weight:600;"><?= e($s['salary_month']) ?></td>
                            <td style="font-size:0.8rem; line-height:1.45;">
                                <div><strong><?= $t['worked_hours'] ?> hrs</strong> (<?= $t['days_worked'] ?>/<?= $t['scheduled_days'] ?>d)</div>
                                <div style="color:var(--text-muted);">
                                    Paid: <?= $t['paid_leave_days'] ?>d • Unpaid/Abs: <?= $t['unpaid_leave_days'] + $t['unexcused_absences'] ?>d
                                </div>
                            </td>
                            <td style="font-size:0.84rem;">
                                <div>RM <?= number_format((float)$s['basic_salary'], 2) ?></div>
                                <div style="font-size:0.75rem; color:#10b981;">+ RM <?= number_format((float)$s['allowances'], 2) ?></div>
                            </td>
                            <td style="font-size:0.8rem; line-height:1.4;">
                                <strong style="color:#f59e0b;">- RM <?= number_format((float)$s['deductions'], 2) ?></strong>
                                <div style="font-size:0.72rem; color:var(--text-muted);">
                                    EPF: <?= number_format($t['epf_employee'], 0) ?> | SOCSO: <?= number_format($t['socso_employee'], 2) ?> | EIS: <?= number_format($t['eis_employee'], 2) ?>
                                    <?php if ($t['unpaid_deduction'] > 0): ?>
                                        <br><span style="color:#f87171;">Unpaid: RM <?= number_format($t['unpaid_deduction'], 2) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <strong style="font-size:0.96rem; color:var(--gold-bright);">
                                    RM <?= number_format((float)$s['net_salary'], 2) ?>
                                </strong>
                            </td>
                            <td>
                                <?php if ($s['payment_status'] === 'paid'): ?>
                                    <span class="badge badge-success">Paid</span>
                                <?php else: ?>
                                    <span class="badge badge-warning">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <div style="display:flex; gap:6px;">
                                    <?php if ($s['payment_status'] !== 'paid'): ?>
                                        <form method="POST" action="" style="display:inline;">
                                            <input type="hidden" name="action" value="mark_paid">
                                            <input type="hidden" name="salary_id" value="<?= (int)$s['id'] ?>">
                                            <button type="submit" class="btn btn-gold" style="padding:5px 9px; font-size:0.75rem;" title="Mark Paid">
                                                <i class='bx bx-check'></i> Pay
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" action="" style="display:inline;" onsubmit="return confirm('Delete this payslip?');">
                                        <input type="hidden" name="action" value="delete_salary">
                                        <input type="hidden" name="salary_id" value="<?= (int)$s['id'] ?>">
                                        <button type="submit" class="btn btn-ghost" style="padding:5px 8px; font-size:0.75rem; color:#f87171;" title="Delete">
                                            <i class='bx bx-trash'></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const empSnapshots = <?= json_encode($empSnapshots) ?>;

function loadEmployeeSnapshot() {
    const uid = document.getElementById('calc_user_id').value;
    if (uid && empSnapshots[uid]) {
        document.getElementById('calc_basic').value = empSnapshots[uid].default_basic.toFixed(2);
        document.getElementById('calc_allow').value = empSnapshots[uid].default_allow.toFixed(2);
    }
    recalcPayrollPreview();
}

function recalcPayrollPreview() {
    const uid   = document.getElementById('calc_user_id').value;
    const basic = Math.max(0, parseFloat(document.getElementById('calc_basic').value) || 0);
    const allow = Math.max(0, parseFloat(document.getElementById('calc_allow').value) || 0);

    const snap = (uid && empSnapshots[uid]) ? empSnapshots[uid] : {
        worked_hours: 0,
        days_worked: 0,
        scheduled_days: 22,
        paid_leave_days: 0,
        unpaid_leave_days: 0,
        unexcused_absences: 0
    };

    const totalUnpaidDays = snap.unpaid_leave_days + snap.unexcused_absences;
    const unpaidDed       = +((basic / 22) * totalUnpaidDays).toFixed(2);
    const grossStatutory  = Math.max(0, (basic - unpaidDed) + allow);
    const cappedSosco     = Math.min(grossStatutory, 6000);

    const epfEmp   = Math.ceil(grossStatutory * 0.11);
    const socsoEmp = +(cappedSosco * 0.005).toFixed(2);
    const eisEmp   = +(cappedSosco * 0.002).toFixed(2);

    const epfErRate = basic <= 5000 ? 0.13 : 0.12;
    const epfEr     = Math.ceil(grossStatutory * epfErRate);
    const socsoEr   = +(cappedSosco * 0.0175).toFixed(2);
    const eisEr     = +(cappedSosco * 0.002).toFixed(2);

    const statutoryTotal = +(epfEmp + socsoEmp + eisEmp).toFixed(2);
    const netPay         = Math.max(0, +((basic + allow) - statutoryTotal - unpaidDed).toFixed(2));

    document.getElementById('pv_hours').textContent      = `${snap.worked_hours} hrs (${snap.days_worked}/${snap.scheduled_days}d)`;
    document.getElementById('pv_leaves').textContent     = `${snap.paid_leave_days}d Paid / ${totalUnpaidDays}d Unpaid`;
    document.getElementById('pv_statutory').textContent  = `RM ${statutoryTotal.toFixed(2)} (EPF ${epfEmp})`;
    document.getElementById('pv_unpaid_ded').textContent = `RM ${unpaidDed.toFixed(2)}`;
    document.getElementById('pv_employer').textContent   = `RM ${(epfEr + socsoEr + eisEr).toFixed(2)}`;
    document.getElementById('pv_net').textContent        = `RM ${netPay.toFixed(2)}`;
}

recalcPayrollPreview();

document.addEventListener('click', function(e) {
    const dd = document.getElementById('payrollExportDropdown');
    const menu = document.getElementById('payrollExportMenu');
    if (dd && menu && !dd.contains(e.target)) {
        menu.classList.remove('open');
    }
});
</script>

<?php require_once 'admin_footer.php'; ?>