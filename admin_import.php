<?php
$pageTitle = 'Data Import & Seeder';
require_once 'admin_header.php';

$adminId = (int)$_SESSION['user_id'];
$success = '';
$error   = '';

// ============================================================================
// 1. DOWNLOADABLE CSV TEMPLATES (GET ?template=employees|attendance|salaries|leaves)
// ============================================================================
if (isset($_GET['template'])) {
    $type = $_GET['template'];
    $templates = [
        'employees' => [
            'filename' => 'hr2u_employees_template.csv',
            'headers'  => ['full_name', 'email', 'password', 'department_name', 'position', 'phone', 'status'],
            'rows'     => [
                ['Aiman Hakim', 'aiman@hr2u.com', 'emp123', 'Engineering', 'Software Engineer', '+60 12-441 8821', 'active'],
                ['Nurul Izzah', 'nurul@hr2u.com', 'emp123', 'Human Resources', 'HR Specialist', '+60 13-772 1904', 'active'],
                ['Jason Tan', 'jason@hr2u.com', 'emp123', 'Finance & Payroll', 'Accounts Executive', '+60 16-309 5512', 'active'],
            ],
        ],
        'attendance' => [
            'filename' => 'hr2u_attendance_template.csv',
            'headers'  => ['employee_email', 'attendance_date', 'clock_in', 'clock_out', 'status', 'remarks'],
            'rows'     => [
                ['aiman@hr2u.com', date('Y-m-d', strtotime('-1 day')), '07:52:10', '17:05:00', 'present', 'GPS Verified (45m from HQ)'],
                ['nurul@hr2u.com', date('Y-m-d', strtotime('-1 day')), '08:14:22', '17:10:00', 'late', 'GPS Verified (60m from HQ)'],
            ],
        ],
        'salaries' => [
            'filename' => 'hr2u_salaries_template.csv',
            'headers'  => ['employee_email', 'salary_month', 'basic_salary', 'allowances', 'deductions', 'payment_status'],
            'rows'     => [
                ['aiman@hr2u.com', date('Y-m', strtotime('-1 month')), '5200.00', '450.00', '620.00', 'paid'],
                ['nurul@hr2u.com', date('Y-m', strtotime('-1 month')), '4300.00', '300.00', '510.00', 'paid'],
            ],
        ],
        'leaves' => [
            'filename' => 'hr2u_leaves_template.csv',
            'headers'  => ['employee_email', 'leave_type', 'start_date', 'end_date', 'total_days', 'reason', 'status'],
            'rows'     => [
                ['aiman@hr2u.com', 'Annual Leave', date('Y-m-d', strtotime('+7 days')), date('Y-m-d', strtotime('+8 days')), '2', 'Family trip to Penang', 'approved'],
                ['nurul@hr2u.com', 'Medical Leave', date('Y-m-d', strtotime('-3 days')), date('Y-m-d', strtotime('-3 days')), '1', 'Fever and clinic visit', 'approved'],
            ],
        ],
    ];

    if (isset($templates[$type])) {
        if (ob_get_length()) ob_end_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $templates[$type]['filename'] . '"');
        $out = fopen('php://output', 'w');
        fputcsv($out, $templates[$type]['headers']);
        foreach ($templates[$type]['rows'] as $r) {
            fputcsv($out, $r);
        }
        fclose($out);
        exit;
    }
}

// Helper: Get next sequential EMP-XXX code
function getNextEmpCode(PDO $pdo): string {
    $stmt = $pdo->query("SELECT MAX(CAST(SUBSTRING(employee_code, 5) AS UNSIGNED)) FROM users WHERE employee_code LIKE 'EMP-%'");
    $maxNum = (int)($stmt->fetchColumn() ?? 0);
    if ($maxNum === 0) {
        $maxNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM users")->fetchColumn();
    }
    return 'EMP-' . str_pad((string)($maxNum + 1), 3, '0', STR_PAD_LEFT);
}

// Helper: Resolve or create department ID by name
function getOrCreateDepartment(PDO $pdo, string $deptName): ?int {
    $deptName = trim($deptName);
    if ($deptName === '') return null;
    $stmt = $pdo->prepare("SELECT id FROM departments WHERE department_name = ? LIMIT 1");
    $stmt->execute([$deptName]);
    $id = $stmt->fetchColumn();
    if ($id) return (int)$id;

    $ins = $pdo->prepare("INSERT INTO departments (department_name) VALUES (?)");
    $ins->execute([$deptName]);
    return (int)$pdo->lastInsertId();
}

// Helper: Lookup user ID by email
function getUserIdByEmail(PDO $pdo, string $email): ?int {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([trim($email)]);
    $id = $stmt->fetchColumn();
    return $id ? (int)$id : null;
}

// ============================================================================
// 2. HANDLE POST ACTIONS (ONE-CLICK SEEDER, CSV IMPORT, OR RESET)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ------------------------------------------------------------------------
    // A. ONE-CLICK FULL DEMO DATA SEEDER (52 EMPLOYEES & 4 MONTHS OF PAYROLL)
    // ------------------------------------------------------------------------
    if ($action === 'seed_demo_data') {
        try {
            $pdo->beginTransaction();

            // 1. Seed 8 Departments
            $deptNames = [
                'Engineering',
                'Human Resources',
                'Finance & Payroll',
                'Operations',
                'Marketing & Brand',
                'Sales & Business Dev',
                'Customer Success',
                'Product & Design'
            ];
            $deptMap = [];
            foreach ($deptNames as $dn) {
                $deptMap[$dn] = getOrCreateDepartment($pdo, $dn);
            }

            // 2. Seed 52 Realistic Malaysian Employees
            $firstNames = [
                'Aiman', 'Nurul', 'Jason', 'Priya', 'Daniel', 'Siti', 'Kevin', 'Farah', 'Marcus', 'Aishah',
                'Brandon', 'Hafiz', 'Mei Ling', 'Arjun', 'Zulaikha', 'Ryan', 'Amirul', 'Chloe', 'Vikram', 'Nadia',
                'Darren', 'Syafiq', 'Rachel', 'Kavita', 'Irfan', 'Stephanie', 'Hakim', 'Michelle', 'Deepak', 'Intan',
                'Kelvin', 'Balqis', 'Jonathan', 'Shalini', 'Danish', 'Vivian', 'Faiz', 'Joanne', 'Suresh', 'Nabila',
                'Terence', 'Anis', 'Nicholas', 'Divya', 'Zulhilmi', 'Melissa', 'Harith', 'Gavin', 'Puteri', 'Desmond',
                'Khairul', 'Sabrina'
            ];
            $lastNames = [
                'Hakim', 'Izzah', 'Tan', 'Nair', 'Lim', 'Aminah', 'Wong', 'Nadia', 'Chong', 'Zainal',
                'Lee', 'Roslan', 'Ng', 'Menon', 'Ismail', 'Ong', 'Zulkifli', 'Teoh', 'Pillai', 'Hashim',
                'Goh', 'Rahman', 'Lau', 'Subramaniam', 'Mansor', 'Koh', 'Aziz', 'Cheah', 'Krishnan', 'Sofea',
                'Yap', 'Yusof', 'Sim', 'Devi', 'Ibrahim', 'Chan', 'Omar', 'Liew', 'Rao', 'Kamal',
                'Ho', 'Ghani', 'Ooi', 'Shankar', 'Razak', 'Chin', 'Saad', 'Low', 'Zulkarnain', 'Foo',
                'Anuar', 'Baharom'
            ];
            $positionsByDept = [
                'Engineering'          => ['Senior Software Engineer', 'Backend Developer', 'Frontend Engineer', 'DevOps Specialist', 'QA Automation Engineer'],
                'Human Resources'      => ['HR Operations Specialist', 'Talent Acquisition Lead', 'People Partner', 'Compensation Analyst'],
                'Finance & Payroll'    => ['Payroll & Accounts Analyst', 'Senior Accountant', 'Financial Controller', 'Accounts Executive'],
                'Operations'           => ['Operations Coordinator', 'Logistics Lead', 'Facilities Executive', 'Supply Chain Planner'],
                'Marketing & Brand'    => ['Brand Communications Lead', 'Digital Marketing Specialist', 'Content Strategist', 'Growth Analyst'],
                'Sales & Business Dev' => ['Enterprise Account Executive', 'Business Development Manager', 'Sales Operations Lead', 'Client Partner'],
                'Customer Success'     => ['Customer Success Manager', 'Technical Support Specialist', 'Onboarding Lead', 'Client Experience Executive'],
                'Product & Design'     => ['Senior Product Manager', 'UI/UX Designer', 'Product Analyst', 'Design Systems Lead']
            ];

            $defaultHash = password_hash('emp123', PASSWORD_DEFAULT);
            $addedStaffCount = 0;

            for ($i = 0; $i < 52; $i++) {
                $fName    = $firstNames[$i];
                $lName    = $lastNames[$i];
                $fullName = "$fName $lName";
                $email    = strtolower($fName . '.' . str_replace(' ', '', $lName)) . ($i + 1) . '@hr2u.com';
                $deptName = $deptNames[$i % count($deptNames)];
                $posList  = $positionsByDept[$deptName];
                $position = $posList[$i % count($posList)];
                $phone    = sprintf('+60 1%d-%03d %04d', ($i % 9) + 1, rand(100, 999), rand(1000, 9999));

                if (!getUserIdByEmail($pdo, $email)) {
                    $code = getNextEmpCode($pdo);
                    $insUser = $pdo->prepare("
                        INSERT INTO users (employee_code, full_name, email, password, role, department_id, position, phone, status)
                        VALUES (?, ?, ?, ?, 'employee', ?, ?, ?, 'active')
                    ");
                    $insUser->execute([$code, $fullName, $email, $defaultHash, $deptMap[$deptName], $position, $phone]);
                    $addedStaffCount++;
                }
            }

            // Fetch all active employees (including Yumae & any existing staff)
            $allEmps = $pdo->query("SELECT id, full_name, email, department_id FROM users WHERE role = 'employee' AND status = 'active'")->fetchAll();

            // 3. Seed Last 30 Working Days of Attendance for All Active Employees
            $attInserted = 0;
            $chkAtt = $pdo->prepare("SELECT id FROM attendance WHERE user_id = ? AND attendance_date = ? LIMIT 1");
            $insAtt = $pdo->prepare("
                INSERT INTO attendance (user_id, attendance_date, clock_in, clock_out, status, remarks)
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            $checkoutOptions = [
                'Regular Shift End',
                'Regular Shift End',
                'Regular Shift End',
                'Half-Day Leave',
                'Off-Site Duty',
                'Medical / Clinic'
            ];

            for ($d = 30; $d >= 1; $d--) {
                $ts = strtotime("-$d days");
                $dow = (int)date('N', $ts); // Skip Saturday (6) & Sunday (7)
                if ($dow >= 6) continue;

                $dateStr = date('Y-m-d', $ts);
                foreach ($allEmps as $emp) {
                    $chkAtt->execute([$emp['id'], $dateStr]);
                    if (!$chkAtt->fetch()) {
                        $isLate   = (rand(1, 100) <= 18); // ~18% late arrivals
                        $clockIn  = $isLate
                            ? sprintf('08:%02d:%02d', rand(2, 35), rand(10, 59))
                            : sprintf('07:%02d:%02d', rand(38, 59), rand(10, 59));
                        $outLabel = $checkoutOptions[array_rand($checkoutOptions)];
                        $clockOut = ($outLabel === 'Half-Day Leave')
                            ? sprintf('13:%02d:%02d', rand(0, 20), rand(10, 59))
                            : sprintf('17:%02d:%02d', rand(1, 30), rand(10, 59));
                        $status   = $isLate ? 'late' : 'present';
                        $remark   = 'GPS Verified (' . rand(15, 240) . 'm from HQ) | Out: ' . $outLabel;

                        $insAtt->execute([$emp['id'], $dateStr, $clockIn, $clockOut, $status, $remark]);
                        $attInserted++;
                    }
                }
            }

            // 4. Seed 4 Months of Payroll / Salaries (From 3 Months Ago Up to Current Month)
            $salInserted = 0;
            $months = [
                date('Y-m', strtotime('-3 months')) => 'paid',
                date('Y-m', strtotime('-2 months')) => 'paid',
                date('Y-m', strtotime('-1 month'))  => 'paid',
                date('Y-m')                         => 'pending',
            ];

            $chkSal = $pdo->prepare("SELECT id FROM salaries WHERE user_id = ? AND salary_month = ? LIMIT 1");
            $insSal = $pdo->prepare("
                INSERT INTO salaries (user_id, salary_month, basic_salary, allowances, deductions, net_salary, payment_status)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($allEmps as $idx => $emp) {
                $basic  = 3500 + (($idx % 8) * 550);
                $allow  = 250 + (($idx % 4) * 150);
                $deduct = round(($basic + $allow) * 0.11, 2); // ~11% statutory EPF/SOCSO/EIS
                $net    = $basic + $allow - $deduct;

                foreach ($months as $mStr => $pStatus) {
                    $chkSal->execute([$emp['id'], $mStr]);
                    if (!$chkSal->fetch()) {
                        $insSal->execute([$emp['id'], $mStr, $basic, $allow, $deduct, $net, $pStatus]);
                        $salInserted++;
                    }
                }
            }

            // 5. Seed 65+ Leave Applications Across Employees
            $leaveInserted = 0;
            $insLeave = $pdo->prepare("
                INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, total_days, reason, status)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $leaveTemplates = [
                ['annual',    '+8 days',  '+10 days', 3, 'Planned family holiday in Langkawi',         'approved'],
                ['medical',   '-6 days',  '-6 days',  1, 'Outpatient clinic visit — MC attached',      'approved'],
                ['emergency', '-12 days', '-12 days', 1, 'Urgent home plumbing & electrical repair',   'approved'],
                ['annual',    '+14 days', '+15 days', 2, 'Attending sibling wedding ceremony',         'pending'],
                ['unpaid',    '-18 days', '-19 days', 2, 'Family personal matter',                     'approved'],
                ['annual',    '+6 days',  '+6 days',  1, 'Personal bank & documentation errands',      'pending'],
                ['medical',   '-2 days',  '-2 days',  1, 'Migraine and fever rest day',                'approved'],
                ['unpaid',    '+20 days', '+21 days', 2, 'Extended personal travel arrangement',       'rejected'],
            ];

            foreach ($allEmps as $i => $emp) {
                $t1 = $leaveTemplates[$i % count($leaveTemplates)];
                $insLeave->execute([
                    $emp['id'],
                    $t1[0],
                    date('Y-m-d', strtotime($t1[1])),
                    date('Y-m-d', strtotime($t1[2])),
                    $t1[3],
                    $t1[4],
                    $t1[5]
                ]);
                $leaveInserted++;

                if ($i % 3 === 0) {
                    $t2 = $leaveTemplates[($i + 3) % count($leaveTemplates)];
                    $insLeave->execute([
                        $emp['id'],
                        $t2[0],
                        date('Y-m-d', strtotime($t2[1])),
                        date('Y-m-d', strtotime($t2[2])),
                        $t2[3],
                        $t2[4],
                        $t2[5]
                    ]);
                    $leaveInserted++;
                }
            }

            $pdo->commit();
            logActivity($pdo, $adminId, 'Demo Data Seeded', "Seeded $addedStaffCount staff, $attInserted attendance logs, $salInserted payslips (4 months), and $leaveInserted leave requests.");
            $success = "Large demo dataset populated! Added <strong>$addedStaffCount</strong> new employee(s), <strong>$attInserted</strong> attendance logs, <strong>$salInserted</strong> salary records (covering the last 3 months + current month), and <strong>$leaveInserted</strong> leave requests.";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Seeding failed: ' . $e->getMessage();
        }
    }

    // ------------------------------------------------------------------------
    // B. CSV BULK UPLOAD IMPORTER
    // ------------------------------------------------------------------------
    if ($action === 'import_csv') {
        $importType = $_POST['import_type'] ?? '';

        if (empty($_FILES['csv_file']['tmp_name'])) {
            $error = 'Please choose a CSV file to upload.';
        } else {
            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$handle) {
                $error = 'Unable to read the uploaded CSV file.';
            } else {
                $headers = fgetcsv($handle);
                $imported = 0;
                $skipped  = 0;

                try {
                    $pdo->beginTransaction();

                    while (($row = fgetcsv($handle)) !== false) {
                        if (count(array_filter($row)) === 0) continue;

                        if ($importType === 'employees' && count($row) >= 2) {
                            [$fullName, $email, $rawPass, $deptName, $pos, $phone, $status] = array_pad($row, 7, '');
                            if ($email === '' || getUserIdByEmail($pdo, $email)) {
                                $skipped++;
                                continue;
                            }
                            $deptId = getOrCreateDepartment($pdo, $deptName);
                            $code   = getNextEmpCode($pdo);
                            $hash   = password_hash($rawPass !== '' ? $rawPass : 'emp123', PASSWORD_DEFAULT);
                            $st     = in_array(strtolower(trim($status)), ['active', 'inactive'], true) ? strtolower(trim($status)) : 'active';

                            $stmt = $pdo->prepare("
                                INSERT INTO users (employee_code, full_name, email, password, role, department_id, position, phone, status)
                                VALUES (?, ?, ?, ?, 'employee', ?, ?, ?, ?)
                            ");
                            $stmt->execute([$code, trim($fullName), trim($email), $hash, $deptId, trim($pos), trim($phone), $st]);
                            $imported++;

                        } elseif ($importType === 'attendance' && count($row) >= 3) {
                            [$email, $attDate, $clockIn, $clockOut, $status, $remarks] = array_pad($row, 6, '');
                            $uid = getUserIdByEmail($pdo, $email);
                            if (!$uid || $attDate === '') {
                                $skipped++;
                                continue;
                            }
                            $chk = $pdo->prepare("SELECT id FROM attendance WHERE user_id = ? AND attendance_date = ? LIMIT 1");
                            $chk->execute([$uid, trim($attDate)]);
                            if ($chk->fetch()) {
                                $skipped++;
                                continue;
                            }
                            $st = in_array(strtolower(trim($status)), ['present', 'late', 'absent'], true) ? strtolower(trim($status)) : 'present';
                            $stmt = $pdo->prepare("
                                INSERT INTO attendance (user_id, attendance_date, clock_in, clock_out, status, remarks)
                                VALUES (?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([
                                $uid,
                                trim($attDate),
                                $clockIn !== '' ? trim($clockIn) : null,
                                $clockOut !== '' ? trim($clockOut) : null,
                                $st,
                                trim($remarks)
                            ]);
                            $imported++;

                        } elseif ($importType === 'salaries' && count($row) >= 3) {
                            [$email, $month, $basic, $allow, $deduct, $pStatus] = array_pad($row, 6, '');
                            $uid = getUserIdByEmail($pdo, $email);
                            if (!$uid || $month === '') {
                                $skipped++;
                                continue;
                            }
                            $bVal = (float)$basic;
                            $aVal = (float)$allow;
                            $dVal = (float)$deduct;
                            $net  = $bVal + $aVal - $dVal;
                            $st   = in_array(strtolower(trim($pStatus)), ['paid', 'pending'], true) ? strtolower(trim($pStatus)) : 'pending';

                            $stmt = $pdo->prepare("
                                INSERT INTO salaries (user_id, salary_month, basic_salary, allowances, deductions, net_salary, payment_status)
                                VALUES (?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([$uid, trim($month), $bVal, $aVal, $dVal, $net, $st]);
                            $imported++;

                        } elseif ($importType === 'leaves' && count($row) >= 5) {
                            [$email, $lType, $start, $end, $days, $reason, $status] = array_pad($row, 7, '');
                            $uid = getUserIdByEmail($pdo, $email);
                            if (!$uid || $start === '' || $end === '') {
                                $skipped++;
                                continue;
                            }
                            $st = in_array(strtolower(trim($status)), ['pending', 'approved', 'rejected'], true) ? strtolower(trim($status)) : 'pending';
                            $stmt = $pdo->prepare("
                                INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, total_days, reason, status)
                                VALUES (?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([$uid, trim($lType), trim($start), trim($end), max(1, (int)$days), trim($reason), $st]);
                            $imported++;
                        }
                    }

                    $pdo->commit();
                    fclose($handle);
                    logActivity($pdo, $adminId, 'CSV Bulk Import', "Imported $imported $importType row(s) ($skipped skipped).");
                    $success = "CSV Import Complete: <strong>$imported</strong> record(s) imported into <strong>" . ucfirst($importType) . "</strong> ($skipped duplicate/unmatched row(s) skipped).";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    fclose($handle);
                    $error = 'CSV Import Error: ' . $e->getMessage();
                }
            }
        }
    }

    // ------------------------------------------------------------------------
    // C. CLEAR TRANSACTIONAL DATA (OPTIONAL RESET)
    // ------------------------------------------------------------------------
    if ($action === 'clear_transactional') {
        $pdo->exec("DELETE FROM attendance");
        $pdo->exec("DELETE FROM leave_requests");
        $pdo->exec("DELETE FROM salaries");
        logActivity($pdo, $adminId, 'Reset Transactional Data', 'Cleared attendance, leave requests, and salary records.');
        $success = 'All attendance, leave, and salary records have been cleared (user accounts & departments preserved).';
    }
}

// Current Database Record Counts
$counts = [
    'employees'   => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'employee'")->fetchColumn(),
    'departments' => (int)$pdo->query("SELECT COUNT(*) FROM departments")->fetchColumn(),
    'attendance'  => (int)$pdo->query("SELECT COUNT(*) FROM attendance")->fetchColumn(),
    'leaves'      => (int)$pdo->query("SELECT COUNT(*) FROM leave_requests")->fetchColumn(),
    'salaries'    => (int)$pdo->query("SELECT COUNT(*) FROM salaries")->fetchColumn(),
];
?>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <span><?= $success ?></span></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <span><?= e($error) ?></span></div>
<?php endif; ?>

<!-- Live Database Population Overview -->
<div class="stats-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));">
    <div class="stat-card">
        <div class="stat-label">Employees</div>
        <div class="stat-value"><?= $counts['employees'] ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Departments</div>
        <div class="stat-value"><?= $counts['departments'] ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Attendance Logs</div>
        <div class="stat-value"><?= $counts['attendance'] ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Leave Requests</div>
        <div class="stat-value"><?= $counts['leaves'] ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Salary Payslips</div>
        <div class="stat-value"><?= $counts['salaries'] ?></div>
    </div>
</div>

<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap:22px; align-items:start;">

    <!-- 1. ONE-CLICK DEMO DATA GENERATOR -->
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-bolt-circle'></i> One-Click Full System Seeder</h2>
            <span class="badge badge-info">Instant Setup</span>
        </div>

        <p style="font-size:0.9rem; color:var(--text-muted); line-height:1.6; margin-bottom:16px;">
            Populate your HR2U system in one click so dashboards, analytics charts, attendance logs, leave balances, and historical payslips are rich and active immediately:
        </p>

        <ul style="list-style:none; display:flex; flex-direction:column; gap:9px; font-size:0.86rem; margin-bottom:20px; color:var(--text-main);">
            <li><i class='bx bx-check' style="color:#10b981;"></i> <strong>8 Departments</strong> &amp; <strong>52 Sample Employees</strong> (Default password: <code>emp123</code>)</li>
            <li><i class='bx bx-check' style="color:#10b981;"></i> <strong>30 Working Days of Attendance</strong> (1,100+ On-time &amp; Late logs across all staff)</li>
            <li><i class='bx bx-check' style="color:#10b981;"></i> <strong>4 Months of Payroll Statements</strong> (From 3 months ago up to the current month)</li>
            <li><i class='bx bx-check' style="color:#10b981;"></i> <strong>65+ Leave Requests</strong> (Approved, Pending &amp; Rejected records)</li>
        </ul>

        <div style="display:flex; gap:12px; flex-wrap:wrap; align-items:center;">
            <form method="POST" action="">
                <input type="hidden" name="action" value="seed_demo_data">
                <button type="submit" class="btn btn-maroon">
                    <i class='bx bx-rocket'></i> Populate Full Demo Data Now
                </button>
            </form>

            <form method="POST" action="" onsubmit="return confirm('Clear all attendance, leave, and salary records? User accounts will remain intact.');">
                <input type="hidden" name="action" value="clear_transactional">
                <button type="submit" class="btn btn-ghost" style="color:#f87171;">
                    <i class='bx bx-trash'></i> Clear Records
                </button>
            </form>
        </div>
    </div>

    <!-- 2. BULK CSV SPREADSHEET IMPORTER -->
    <div class="card">
        <div class="card-header">
            <h2><i class='bx bx-spreadsheet'></i> Bulk CSV Spreadsheet Importer</h2>
            <span class="badge badge-warning">Custom Data</span>
        </div>

        <form method="POST" action="" enctype="multipart/form-data">
            <input type="hidden" name="action" value="import_csv">

            <div class="form-group">
                <label for="import_type">Select Target Module *</label>
                <select id="import_type" name="import_type" class="form-control" required>
                    <option value="employees">Employees (Users &amp; Departments)</option>
                    <option value="attendance">Attendance Logs (Clock-In / Clock-Out)</option>
                    <option value="salaries">Payroll &amp; Salary Statements</option>
                    <option value="leaves">Leave Applications History</option>
                </select>
            </div>

            <div class="form-group">
                <label for="csv_file">Upload CSV File (.csv) *</label>
                <input type="file" id="csv_file" name="csv_file" class="form-control" accept=".csv,text/csv" required>
            </div>

            <button type="submit" class="btn btn-gold" style="margin-bottom:18px;">
                <i class='bx bx-upload'></i> Upload &amp; Import CSV
            </button>
        </form>

        <div style="border-top:1px solid var(--border-gold); padding-top:14px;">
            <div style="font-size:0.78rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); margin-bottom:10px;">
                Download Sample CSV Templates:
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="?template=employees" class="btn btn-ghost" style="padding:6px 11px; font-size:0.78rem;">
                    <i class='bx bx-download'></i> Employees.csv
                </a>
                <a href="?template=attendance" class="btn btn-ghost" style="padding:6px 11px; font-size:0.78rem;">
                    <i class='bx bx-download'></i> Attendance.csv
                </a>
                <a href="?template=salaries" class="btn btn-ghost" style="padding:6px 11px; font-size:0.78rem;">
                    <i class='bx bx-download'></i> Salaries.csv
                </a>
                <a href="?template=leaves" class="btn btn-ghost" style="padding:6px 11px; font-size:0.78rem;">
                    <i class='bx bx-download'></i> Leaves.csv
                </a>
            </div>
        </div>
    </div>

</div>

<?php require_once 'admin_footer.php'; ?>