<?php
$pageTitle = 'My Payslips';
require_once 'emp_header.php';

$userId = (int)$_SESSION['user_id'];

// Fetch Employee Profile + Department so Payslip matches Admin Payroll records exactly
$empStmt = $pdo->prepare("
    SELECT u.full_name, u.employee_code, u.email, u.position, d.department_name
    FROM users u
    LEFT JOIN departments d ON u.department_id = d.id
    WHERE u.id = ?
    LIMIT 1
");
$empStmt->execute([$userId]);
$empInfo = $empStmt->fetch();

// Fetch All Salary Records for this Employee (Newest First)
$salStmt = $pdo->prepare("
    SELECT * FROM salaries 
    WHERE user_id = ? 
    ORDER BY salary_month DESC, id DESC
");
$salStmt->execute([$userId]);
$salaries = $salStmt->fetchAll();

// Calculate Summary KPIs
$latestPayslip = $salaries[0] ?? null;
$ytdNetTotal   = 0.0;
$paidCount     = 0;
$currentYear   = date('Y');

foreach ($salaries as $s) {
    if (str_starts_with($s['salary_month'], $currentYear)) {
        $ytdNetTotal += (float)$s['net_salary'];
    }
    if ($s['payment_status'] === 'paid') {
        $paidCount++;
    }
}

// Helper to prepare JSON payload for modal view & PDF print
function buildPayslipPayload(array $sal, array $emp): string {
    $basic      = (float)$sal['basic_salary'];
    $allowances = (float)$sal['allowances'];
    $deductions = (float)$sal['deductions'];
    $gross      = $basic + $allowances;
    $net        = (float)$sal['net_salary'];
    $monthLabel = date('F Y', strtotime($sal['salary_month'] . '-01'));
    $paidDate   = !empty($sal['paid_at'])
        ? date('d M Y, h:i A', strtotime($sal['paid_at']))
        : (!empty($sal['created_at']) ? date('d M Y', strtotime($sal['created_at'])) : date('d M Y'));

    return htmlspecialchars(json_encode([
        'ref_no'       => 'HR2U-PS-' . str_replace('-', '', $sal['salary_month']) . '-' . str_pad((string)$sal['id'], 4, '0', STR_PAD_LEFT),
        'month_raw'    => $sal['salary_month'],
        'month_label'  => $monthLabel,
        'basic'        => number_format($basic, 2),
        'allowances'   => number_format($allowances, 2),
        'gross'        => number_format($gross, 2),
        'deductions'   => number_format($deductions, 2),
        'net'          => number_format($net, 2),
        'status'       => strtoupper($sal['payment_status']),
        'paid_date'    => $paidDate,
        'emp_name'     => $emp['full_name'] ?? 'Employee',
        'emp_code'     => $emp['employee_code'] ?? 'N/A',
        'emp_dept'     => $emp['department_name'] ?? 'General',
        'emp_pos'      => $emp['position'] ?? 'Staff',
        'emp_email'    => $emp['email'] ?? '',
    ]), ENT_QUOTES, 'UTF-8');
}
?>

<!-- 1. SALARY DISBURSEMENT NOTIFICATION BANNER -->
<?php if ($latestPayslip): ?>
    <?php
        $isPaid = ($latestPayslip['payment_status'] === 'paid');
        $latestMonthName = date('F Y', strtotime($latestPayslip['salary_month'] . '-01'));
        $latestJson = buildPayslipPayload($latestPayslip, $empInfo);
    ?>
    <div class="disbursement-banner <?= $isPaid ? '' : 'pending' ?>">
        <div style="display:flex; align-items:center; gap:14px;">
            <div style="width:46px; height:46px; border-radius:12px; background:<?= $isPaid ? 'rgba(16,185,129,0.2)' : 'rgba(245,158,11,0.2)' ?>; color:<?= $isPaid ? '#10b981' : '#f59e0b' ?>; display:flex; align-items:center; justify-content:center; font-size:1.55rem; flex-shrink:0;">
                <i class='bx <?= $isPaid ? 'bx-bell-ring' : 'bx-time-five' ?>'></i>
            </div>
            <div>
                <div style="font-size:0.74rem; font-weight:700; text-transform:uppercase; letter-spacing:0.8px; color:<?= $isPaid ? '#10b981' : '#f59e0b' ?>;">
                    <?= $isPaid ? 'Salary Disbursement Notification' : 'Payroll Processing Notice' ?>
                </div>
                <div style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.05rem; font-weight:700; margin:2px 0;">
                    <?php if ($isPaid): ?>
                        Your <?= e($latestMonthName) ?> salary of <strong>RM <?= number_format((float)$latestPayslip['net_salary'], 2) ?></strong> has been disbursed!
                    <?php else: ?>
                        Your <?= e($latestMonthName) ?> salary statement (<strong>RM <?= number_format((float)$latestPayslip['net_salary'], 2) ?></strong>) is generated and awaiting bank disbursement.
                    <?php endif; ?>
                </div>
                <div style="font-size:0.82rem; color:var(--text-muted);">
                    Reference: HR2U-PS-<?= str_replace('-', '', e($latestPayslip['salary_month'])) ?>-<?= str_pad((string)$latestPayslip['id'], 4, '0', STR_PAD_LEFT) ?>
                </div>
            </div>
        </div>

        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <button type="button" class="btn btn-accent" onclick="openPayslipModal(<?= $latestJson ?>, false)">
                <i class='bx bx-show'></i> View Payslip
            </button>
            <button type="button" class="btn btn-primary" onclick="openPayslipModal(<?= $latestJson ?>, true)">
                <i class='bx bxs-file-pdf'></i> Download PDF
            </button>
        </div>
    </div>
<?php endif; ?>

<!-- 2. SALARY SUMMARY KPIS -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Latest Net Salary</div>
        <div class="stat-value">
            <?= $latestPayslip ? 'RM ' . number_format((float)$latestPayslip['net_salary'], 2) : 'RM 0.00' ?>
        </div>
    </div>
    <div class="stat-card">
        <div class="stat-label"><?= $currentYear ?> Total Net Earnings</div>
        <div class="stat-value">RM <?= number_format($ytdNetTotal, 2) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Disbursed Payslips</div>
        <div class="stat-value"><?= $paidCount ?> / <?= count($salaries) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Employee Payroll ID</div>
        <div class="stat-value" style="font-size:1.35rem;"><?= e($empInfo['employee_code'] ?? 'N/A') ?></div>
    </div>
</div>

<!-- 3. PAYSLIP HISTORY TABLE -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-receipt'></i> Monthly Salary &amp; Payslip Statements</h2>
        <span class="badge badge-info">Synced with HR Payroll</span>
    </div>

    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Salary Month</th>
                    <th>Basic Salary</th>
                    <th>Allowances</th>
                    <th>Deductions</th>
                    <th>Net Salary</th>
                    <th>Status</th>
                    <th>Payslip Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($salaries)): ?>
                    <tr><td colspan="7" style="color:var(--text-muted);">No salary records have been issued to your account yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($salaries as $sal): ?>
                        <?php
                            $rowJson = buildPayslipPayload($sal, $empInfo);
                            $paid    = ($sal['payment_status'] === 'paid');
                        ?>
                        <tr>
                            <td>
                                <strong><?= date('F Y', strtotime($sal['salary_month'] . '-01')) ?></strong>
                                <div style="font-size:0.75rem; color:var(--text-muted);"><?= e($sal['salary_month']) ?></div>
                            </td>
                            <td>RM <?= number_format((float)$sal['basic_salary'], 2) ?></td>
                            <td style="color:#10b981;">+ RM <?= number_format((float)$sal['allowances'], 2) ?></td>
                            <td style="color:#f87171;">- RM <?= number_format((float)$sal['deductions'], 2) ?></td>
                            <td style="font-weight:800; font-size:0.95rem;">RM <?= number_format((float)$sal['net_salary'], 2) ?></td>
                            <td>
                                <span class="badge <?= $paid ? 'badge-success' : 'badge-warning' ?>">
                                    <?= $paid ? 'Disbursed (Paid)' : 'Pending' ?>
                                </span>
                            </td>
                            <td style="white-space:nowrap;">
                                <button type="button" class="btn btn-ghost" style="padding:6px 11px; font-size:0.8rem;" onclick="openPayslipModal(<?= $rowJson ?>, false)">
                                    <i class='bx bx-show'></i> View
                                </button>
                                <button type="button" class="btn btn-primary" style="padding:6px 11px; font-size:0.8rem;" onclick="openPayslipModal(<?= $rowJson ?>, true)">
                                    <i class='bx bxs-file-pdf'></i> PDF
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 4. OFFICIAL DECORATED PAYSLIP MODAL & PDF EXPORT TEMPLATE -->
<div class="hr-modal-backdrop" id="payslipModal" onclick="if(event.target===this) closePayslipModal()">
    <div class="hr-modal">
        <div class="hr-modal-header">
            <h3 style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.05rem; font-weight:700;">
                <i class='bx bx-file-blank' style="color:var(--cyan-accent);"></i> Official Salary Statement Preview
            </h3>
            <div style="display:flex; gap:8px; align-items:center;">
                <button type="button" class="btn btn-primary" onclick="window.print()">
                    <i class='bx bxs-file-pdf'></i> Save / Print PDF
                </button>
                <button type="button" class="btn btn-ghost btn-icon" onclick="closePayslipModal()">
                    <i class='bx bx-x'></i>
                </button>
            </div>
        </div>

        <div class="hr-modal-body">
            <div class="payslip-paper" id="payslipPrintable">
                <!-- Company Letterhead -->
                <div class="ps-header">
                    <div>
                        <div class="ps-company-name">HR2U ENTERPRISE SDN. BHD.</div>
                        <div style="font-size:0.78rem; color:#475569; margin-top:3px;">
                            Human Capital &amp; Payroll Division • Kuala Lumpur, Malaysia
                        </div>
                    </div>
                    <div style="text-align:right;">
                        <div class="ps-doc-badge">Official Payslip</div>
                        <div style="font-size:0.76rem; color:#475569; margin-top:6px; font-weight:600;" id="psRefNo">
                            REF: HR2U-PS-0000
                        </div>
                    </div>
                </div>

                <!-- Employee & Pay Period Metadata -->
                <div class="ps-meta-grid">
                    <div class="ps-meta-row"><span>Employee Name</span><strong id="psEmpName">-</strong></div>
                    <div class="ps-meta-row"><span>Pay Period</span><strong id="psMonthLabel">-</strong></div>
                    <div class="ps-meta-row"><span>Employee ID</span><strong id="psEmpCode">-</strong></div>
                    <div class="ps-meta-row"><span>Payment Status</span><strong id="psStatus">-</strong></div>
                    <div class="ps-meta-row"><span>Department</span><strong id="psEmpDept">-</strong></div>
                    <div class="ps-meta-row"><span>Issue / Payout Date</span><strong id="psPaidDate">-</strong></div>
                    <div class="ps-meta-row"><span>Designation</span><strong id="psEmpPos">-</strong></div>
                    <div class="ps-meta-row"><span>Currency</span><strong>MYR (RM)</strong></div>
                </div>

                <!-- Earnings vs Deductions Breakdown -->
                <div class="ps-ledger-grid">
                    <!-- Earnings Box -->
                    <div class="ps-box">
                        <div class="ps-box-title">Earnings &amp; Allowances</div>
                        <div class="ps-line">
                            <span>Basic Monthly Salary</span>
                            <strong>RM <span id="psBasic">0.00</span></strong>
                        </div>
                        <div class="ps-line">
                            <span>Fixed &amp; Performance Allowances</span>
                            <strong>RM <span id="psAllowances">0.00</span></strong>
                        </div>
                        <div class="ps-line total">
                            <span>Gross Earnings</span>
                            <span>RM <span id="psGross">0.00</span></span>
                        </div>
                    </div>

                    <!-- Deductions Box -->
                    <div class="ps-box">
                        <div class="ps-box-title deduct">Statutory &amp; Other Deductions</div>
                        <div class="ps-line">
                            <span>EPF / SOCSO / EIS / Tax Deductions</span>
                            <strong>RM <span id="psDeductions">0.00</span></strong>
                        </div>
                        <div class="ps-line">
                            <span>Unpaid Leave / Adjustments</span>
                            <strong>RM 0.00</strong>
                        </div>
                        <div class="ps-line total">
                            <span>Total Deductions</span>
                            <span>RM <span id="psDeductionsTotal">0.00</span></span>
                        </div>
                    </div>
                </div>

                <!-- Net Take-Home Pay Banner -->
                <div class="ps-net-banner">
                    <div>
                        <div style="font-size:0.75rem; text-transform:uppercase; letter-spacing:1px; opacity:0.85;">
                            Net Take-Home Salary (Credited to Bank)
                        </div>
                        <div style="font-size:0.8rem; opacity:0.9; margin-top:2px;">
                            Verified &amp; Approved by HR2U Payroll Administration
                        </div>
                    </div>
                    <div class="ps-net-amount">
                        RM <span id="psNet">0.00</span>
                    </div>
                </div>

                <!-- Authorized Footer -->
                <div class="ps-footer">
                    <div>
                        This is a computer-generated salary statement from the HR2U Enterprise System.<br>
                        No physical signature is required.
                    </div>
                    <div style="text-align:right; font-weight:700; color:#0f2347;">
                        CONFIDENTIAL • EMPLOYEE COPY
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function openPayslipModal(data, autoPrint = false) {
    document.getElementById('psRefNo').textContent          = 'REF: ' + data.ref_no;
    document.getElementById('psEmpName').textContent        = data.emp_name;
    document.getElementById('psMonthLabel').textContent     = data.month_label;
    document.getElementById('psEmpCode').textContent        = data.emp_code;
    document.getElementById('psStatus').textContent         = data.status;
    document.getElementById('psEmpDept').textContent        = data.emp_dept;
    document.getElementById('psPaidDate').textContent       = data.paid_date;
    document.getElementById('psEmpPos').textContent         = data.emp_pos;

    document.getElementById('psBasic').textContent           = data.basic;
    document.getElementById('psAllowances').textContent      = data.allowances;
    document.getElementById('psGross').textContent           = data.gross;
    document.getElementById('psDeductions').textContent      = data.deductions;
    document.getElementById('psDeductionsTotal').textContent = data.deductions;
    document.getElementById('psNet').textContent             = data.net;

    document.getElementById('payslipModal').classList.add('open');

    if (autoPrint) {
        setTimeout(() => {
            window.print();
        }, 250);
    }
}

function closePayslipModal() {
    document.getElementById('payslipModal').classList.remove('open');
}
</script>

<?php require_once 'emp_footer.php'; ?>