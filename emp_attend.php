<?php
$pageTitle = 'Attendance Terminal';
require_once 'emp_header.php';

$userId = (int)$_SESSION['user_id'];
$today  = date('Y-m-d');
$success = '';
$error   = '';

// ============================================================================
// OFFICE GEOFENCE CONFIGURATION (Set your office GPS coordinates & radius)
// ============================================================================
define('OFFICE_NAME', 'HR2U Headquarter');
define('OFFICE_LAT', 2.127722);   // Update to your exact office latitude
define('OFFICE_LNG', 111.522556); // Update to your exact office longitude
define('OFFICE_RADIUS_METERS', 300); // Allowed check-in radius in meters
define('SHIFT_START_TIME', '08:00:59'); // After 08:00 AM = Late

/**
 * Calculate distance in meters between two GPS coordinates (Haversine Formula)
 */
function calculateDistanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $earthRadius = 6371000; // meters
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadius * $c;
}

// Fetch today's attendance record
$todayStmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND attendance_date = ? LIMIT 1");
$todayStmt->execute([$userId, $today]);
$todayAtt = $todayStmt->fetch();

// Handle Clock In / Clock Out POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ------------------------------------------------------------------------
    // 1. CLOCK IN WITH GPS GEOFENCE CHECK
    // ------------------------------------------------------------------------
    if ($action === 'clock_in') {
        if ($todayAtt) {
            $error = 'You have already clocked in for today.';
        } else {
            $lat = isset($_POST['latitude']) && $_POST['latitude'] !== '' ? (float)$_POST['latitude'] : null;
            $lng = isset($_POST['longitude']) && $_POST['longitude'] !== '' ? (float)$_POST['longitude'] : null;

            if ($lat === null || $lng === null) {
                $error = 'Location verification failed. Please enable GPS/Location access on your device to clock in.';
            } else {
                $distance = calculateDistanceMeters(OFFICE_LAT, OFFICE_LNG, $lat, $lng);

                if ($distance > OFFICE_RADIUS_METERS) {
                    $error = sprintf(
                        'Out of Office Range: You are currently %.0f meters away from %s (Max allowed: %dm).',
                        $distance,
                        OFFICE_NAME,
                        OFFICE_RADIUS_METERS
                    );
                } else {
                    $nowTime = date('H:i:s');
                    $status  = ($nowTime > SHIFT_START_TIME) ? 'late' : 'present';
                    $geoNote = sprintf('GPS Verified (%.0fm from HQ)', $distance);

                    $ins = $pdo->prepare("
                        INSERT INTO attendance (user_id, attendance_date, clock_in, status, remarks, latitude, longitude)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $ins->execute([$userId, $today, $nowTime, $status, $geoNote, $lat, $lng]);

                    logActivity($pdo, $userId, 'Clock In', "Employee clocked in at $nowTime ($status) - $geoNote.");
                    $success = ($status === 'late')
                        ? "Clocked in at " . date('h:i A', strtotime($nowTime)) . " — Marked as LATE (after 8:00 AM)."
                        : "Clocked in on time at " . date('h:i A', strtotime($nowTime)) . " — Office location verified.";

                    // Refresh today's record
                    $todayStmt->execute([$userId, $today]);
                    $todayAtt = $todayStmt->fetch();
                }
            }
        }
    }

    // ------------------------------------------------------------------------
    // 2. CLOCK OUT WITH OPTIONAL DEPARTURE REASON (Half-Day, Emergency, etc.)
    // ------------------------------------------------------------------------
    if ($action === 'clock_out') {
        if (!$todayAtt) {
            $error = 'Cannot clock out before clocking in.';
        } elseif (!empty($todayAtt['clock_out'])) {
            $error = 'You have already clocked out for today.';
        } else {
            $nowTime   = date('H:i:s');
            $outType   = trim($_POST['checkout_type'] ?? 'Regular Shift End');
            $outCustom = trim($_POST['checkout_note'] ?? '');

            $existingRemark = $todayAtt['remarks'] ?? '';
            $checkoutLabel  = 'Out: ' . $outType . ($outCustom !== '' ? " ($outCustom)" : '');
            $finalRemark    = $existingRemark ? "$existingRemark | $checkoutLabel" : $checkoutLabel;

            $upd = $pdo->prepare("UPDATE attendance SET clock_out = ?, remarks = ? WHERE id = ?");
            $upd->execute([$nowTime, $finalRemark, $todayAtt['id']]);

            logActivity($pdo, $userId, 'Clock Out', "Employee clocked out at $nowTime ($outType).");
            $success = "Clocked out at " . date('h:i A', strtotime($nowTime)) . " ($outType).";

            // Refresh today's record
            $todayStmt->execute([$userId, $today]);
            $todayAtt = $todayStmt->fetch();
        }
    }
}

// Monthly Summary KPIs
$currentMonth = date('Y-m');
$statsStmt = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_days,
        SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) AS on_time_days,
        SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) AS late_days
    FROM attendance 
    WHERE user_id = ? AND DATE_FORMAT(attendance_date, '%Y-%m') = ?
");
$statsStmt->execute([$userId, $currentMonth]);
$monthStats = $statsStmt->fetch();

// Fetch Attendance History (Last 30 Records)
$histStmt = $pdo->prepare("
    SELECT * FROM attendance 
    WHERE user_id = ? 
    ORDER BY attendance_date DESC 
    LIMIT 30
");
$histStmt->execute([$userId]);
$history = $histStmt->fetchAll();

// Calculate Shift Progress Percentage (8:00 AM to 5:00 PM = 9 hours / 32400 seconds)
$shiftStartTs = strtotime($today . ' 08:00:00');
$shiftEndTs   = strtotime($today . ' 17:00:00');
$nowTs        = time();
$progressPct  = 0;
if ($nowTs > $shiftStartTs) {
    $progressPct = min(100, max(0, round((($nowTs - $shiftStartTs) / ($shiftEndTs - $shiftStartTs)) * 100)));
}
?>

<style>
/* Creative Attendance Terminal Styling */
.terminal-grid {
    display: grid;
    grid-template-columns: 1.15fr 1fr;
    gap: 22px;
    margin-bottom: 24px;
}
@media (max-width: 960px) {
    .terminal-grid { grid-template-columns: 1fr; }
}

.hud-terminal {
    background: linear-gradient(145deg, rgba(13, 25, 48, 0.94) 0%, rgba(6, 12, 26, 0.98) 100%);
    border: 1px solid var(--border-cyan);
    border-radius: var(--radius);
    padding: 26px;
    position: relative;
    overflow: hidden;
    box-shadow: 0 14px 36px rgba(0, 0, 0, 0.35);
}
body.light-mode .hud-terminal {
    background: linear-gradient(145deg, #ffffff 0%, #f1f6fe 100%);
    border-color: rgba(2, 132, 199, 0.32);
    box-shadow: 0 10px 28px rgba(15, 35, 71, 0.08);
}

/* Corner Brackets */
.hud-terminal::before, .hud-terminal::after {
    content: "";
    position: absolute;
    width: 20px;
    height: 20px;
    border-color: var(--cyan-accent);
    border-style: solid;
    pointer-events: none;
}
.hud-terminal::before { top: 0; left: 0; border-width: 2px 0 0 2px; border-top-left-radius: var(--radius); }
.hud-terminal::after  { bottom: 0; right: 0; border-width: 0 2px 2px 0; border-bottom-right-radius: var(--radius); }

.digital-readout {
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 2.45rem;
    font-weight: 800;
    color: var(--cyan-accent);
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.03em;
    line-height: 1.1;
}
body.light-mode .digital-readout { color: #1e3a8a; }

.geo-radar-box {
    margin-top: 16px;
    padding: 13px 16px;
    border-radius: 10px;
    background: rgba(56, 189, 248, 0.08);
    border: 1px dashed var(--border-cyan);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    font-size: 0.84rem;
}

.pulse-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #38bdf8;
    box-shadow: 0 0 0 0 rgba(56, 189, 248, 0.7);
    animation: pulseRadar 1.8s infinite;
    flex-shrink: 0;
}
.pulse-dot.verified { background: #10b981; box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
.pulse-dot.outside  { background: #ef4444; box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.7); }

@keyframes pulseRadar {
    0%   { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(56, 189, 248, 0.7); }
    70%  { transform: scale(1);    box-shadow: 0 0 0 8px rgba(56, 189, 248, 0); }
    100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(56, 189, 248, 0); }
}

.shift-bar-wrap {
    margin: 18px 0;
}
.shift-bar-track {
    height: 9px;
    border-radius: 999px;
    background: rgba(148, 163, 184, 0.18);
    overflow: hidden;
    margin-top: 6px;
}
.shift-bar-fill {
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #2563eb 0%, #38bdf8 100%);
    transition: width 0.5s ease;
}

/* Red Highlighting for Late Clock-Ins */
.late-alert-box {
    background: rgba(220, 38, 38, 0.14) !important;
    border: 1px solid rgba(248, 113, 113, 0.45) !important;
    color: #fca5a5;
}
body.light-mode .late-alert-box {
    background: #fee2e2 !important;
    border-color: #f87171 !important;
    color: #991b1b;
}

tr.row-late td {
    background: rgba(220, 38, 38, 0.11);
}
tr.row-late td.time-late {
    color: #f87171;
    font-weight: 800;
}
body.light-mode tr.row-late td {
    background: #fef2f2;
}
body.light-mode tr.row-late td.time-late {
    color: #dc2626;
}

/* Departure Option Pills */
.checkout-options {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(155px, 1fr));
    gap: 8px;
    margin-bottom: 12px;
}
.checkout-pill {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 9px 11px;
    border-radius: 9px;
    background: var(--bg-input);
    border: 1px solid var(--border-blue);
    cursor: pointer;
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--text-main);
    transition: all 0.2s ease;
}
.checkout-pill:has(input:checked) {
    border-color: var(--cyan-accent);
    background: var(--cyan-subtle);
    color: var(--cyan-accent);
}
body.light-mode .checkout-pill:has(input:checked) {
    color: #1e40af;
    border-color: #2563eb;
}
</style>

<?php if ($success): ?>
    <div class="alert alert-success"><i class='bx bx-check-circle'></i> <?= e($success) ?></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-danger"><i class='bx bx-error-circle'></i> <?= e($error) ?></div>
<?php endif; ?>

<!-- Top Terminal & Shift Status Grid -->
<div class="terminal-grid">

    <!-- Left: Live Biometric & GPS Clock-In/Out Terminal -->
    <div class="hud-terminal">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
            <div>
                <div class="welcome-badge" style="margin-bottom:8px;">
                    <i class='bx bx-radar'></i> Official Shift: 08:00 AM – 05:00 PM
                </div>
                <div class="digital-readout" id="terminalClock"><?= date('h:i:s A') ?></div>
                <div style="font-size:0.85rem; color:var(--text-muted); margin-top:4px;">
                    <?= date('l, d F Y') ?> • <?= e(OFFICE_NAME) ?>
                </div>
            </div>

            <?php if ($todayAtt): ?>
                <span class="badge <?= $todayAtt['status'] === 'late' ? 'badge-danger' : 'badge-success' ?>" style="font-size:0.82rem; padding:6px 14px;">
                    <?= $todayAtt['status'] === 'late' ? 'LATE CHECK-IN' : 'ON TIME' ?>
                </span>
            <?php else: ?>
                <span class="badge badge-info" style="font-size:0.82rem; padding:6px 14px;">AWAITING CHECK-IN</span>
            <?php endif; ?>
        </div>

        <!-- Shift Timeline Progress Bar -->
        <div class="shift-bar-wrap">
            <div style="display:flex; justify-content:space-between; font-size:0.76rem; color:var(--text-muted); font-weight:600;">
                <span>08:00 AM (Start)</span>
                <span>Shift Timeline: <?= $progressPct ?>%</span>
                <span>05:00 PM (End)</span>
            </div>
            <div class="shift-bar-track">
                <div class="shift-bar-fill" style="width: <?= $progressPct ?>%;"></div>
            </div>
        </div>

        <!-- ACTION STATE 1: NOT CLOCKED IN YET -->
        <?php if (!$todayAtt): ?>
            <div class="geo-radar-box" id="geoStatusBox">
                <div style="display:flex; align-items:center; gap:10px;">
                    <span class="pulse-dot" id="geoDot"></span>
                    <div>
                        <strong id="geoTitle">Acquiring Device GPS Telemetry...</strong>
                        <div id="geoDetail" style="font-size:0.78rem; color:var(--text-muted);">
                            Verifying proximity to <?= e(OFFICE_NAME) ?> (within <?= OFFICE_RADIUS_METERS ?>m)
                        </div>
                    </div>
                </div>
                <button type="button" onclick="detectOfficeLocation()" class="btn btn-ghost" style="padding:6px 11px; font-size:0.78rem;">
                    <i class='bx bx-refresh'></i> Re-Scan
                </button>
            </div>

            <form method="POST" action="" id="clockInForm" style="margin-top:16px;">
                <input type="hidden" name="action" value="clock_in">
                <input type="hidden" name="latitude" id="latInput">
                <input type="hidden" name="longitude" id="lngInput">

                <button type="submit" id="btnClockIn" class="btn btn-primary" style="width:100%; padding:13px; font-size:0.95rem;" disabled>
                    <i class='bx bx-fingerprint'></i> Waiting for Office Location Lock...
                </button>
            </form>

        <!-- ACTION STATE 2: CLOCKED IN, ACTIVE SHIFT (SHOW CLOCK OUT OPTIONS) -->
        <?php elseif (empty($todayAtt['clock_out'])): ?>
            <div class="<?= $todayAtt['status'] === 'late' ? 'late-alert-box' : '' ?>"
                 style="padding:12px 15px; border-radius:10px; background:var(--cyan-subtle); border:1px solid var(--border-cyan); margin-bottom:16px; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <div style="font-size:0.76rem; text-transform:uppercase; font-weight:700; opacity:0.85;">Clocked In At</div>
                    <div style="font-size:1.25rem; font-weight:800; color:<?= $todayAtt['status'] === 'late' ? '#ef4444' : 'var(--cyan-accent)' ?>;">
                        <?= date('h:i:s A', strtotime($todayAtt['clock_in'])) ?>
                        <?php if ($todayAtt['status'] === 'late'): ?>
                            <span style="font-size:0.78rem; font-weight:700;">(Late Arrival)</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="text-align:right; font-size:0.78rem; color:var(--text-muted);">
                    <i class='bx bx-check-shield' style="color:#10b981;"></i> <?= e($todayAtt['remarks'] ?? 'Location Verified') ?>
                </div>
            </div>

            <form method="POST" action="">
                <input type="hidden" name="action" value="clock_out">

                <label style="margin-bottom:8px;">Select Clock-Out Status / Reason (Optional):</label>
                <div class="checkout-options">
                    <label class="checkout-pill">
                        <input type="radio" name="checkout_type" value="Regular Shift End" checked>
                        <span>Regular Shift End</span>
                    </label>
                    <label class="checkout-pill">
                        <input type="radio" name="checkout_type" value="Half-Day Leave">
                        <span>Half-Day Leave</span>
                    </label>
                    <label class="checkout-pill">
                        <input type="radio" name="checkout_type" value="Emergency Leave">
                        <span>Emergency Leave</span>
                    </label>
                    <label class="checkout-pill">
                        <input type="radio" name="checkout_type" value="Medical / Clinic">
                        <span>Medical / Clinic</span>
                    </label>
                    <label class="checkout-pill">
                        <input type="radio" name="checkout_type" value="Off-Site Duty">
                        <span>Off-Site Duty</span>
                    </label>
                </div>

                <div class="form-group" style="margin-bottom:12px;">
                    <input type="text" name="checkout_note" class="form-control" placeholder="Optional note (e.g., Half-day PM approved, dental appointment)...">
                </div>

                <button type="submit" class="btn" style="width:100%; padding:13px; font-size:0.95rem; background:linear-gradient(135deg, #dc2626 0%, #991b1b 100%); color:#ffffff; border-color:#f87171;">
                    <i class='bx bx-log-out-circle'></i> Confirm Clock Out
                </button>
            </form>

        <!-- ACTION STATE 3: SHIFT COMPLETED -->
        <?php else: ?>
            <div style="padding:16px; border-radius:10px; background:var(--bg-input); border:1px solid var(--border-blue); display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                <div>
                    <div style="font-size:0.75rem; color:var(--text-muted); text-transform:uppercase;">Clock In</div>
                    <div style="font-size:1.2rem; font-weight:800; color:<?= $todayAtt['status'] === 'late' ? '#ef4444' : '#10b981' ?>;">
                        <?= date('h:i A', strtotime($todayAtt['clock_in'])) ?>
                    </div>
                </div>
                <div>
                    <div style="font-size:0.75rem; color:var(--text-muted); text-transform:uppercase;">Clock Out</div>
                    <div style="font-size:1.2rem; font-weight:800; color:var(--cyan-accent);">
                        <?= date('h:i A', strtotime($todayAtt['clock_out'])) ?>
                    </div>
                </div>
                <div style="grid-column:span 2; font-size:0.82rem; color:var(--text-muted); border-top:1px solid var(--border-blue); padding-top:8px;">
                    <i class='bx bx-info-circle'></i> <?= e($todayAtt['remarks'] ?? 'Shift completed.') ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Right: Monthly Punctuality Analytics -->
    <div style="display:flex; flex-direction:column; gap:18px;">
        <div class="stats-grid" style="grid-template-columns: repeat(3, 1fr); margin-bottom:0;">
            <div class="stat-card">
                <div class="stat-label">Logged Days</div>
                <div class="stat-value"><?= (int)($monthStats['total_days'] ?? 0) ?></div>
            </div>
            <div class="stat-card" style="border-top-color:#10b981;">
                <div class="stat-label">On-Time (≤8 AM)</div>
                <div class="stat-value" style="color:#10b981;"><?= (int)($monthStats['on_time_days'] ?? 0) ?></div>
            </div>
            <div class="stat-card" style="border-top-color:#ef4444;">
                <div class="stat-label">Late Check-Ins</div>
                <div class="stat-value" style="color:#ef4444;"><?= (int)($monthStats['late_days'] ?? 0) ?></div>
            </div>
        </div>

        <div class="card" style="margin-bottom:0; flex:1;">
            <div class="card-header">
                <h2><i class='bx bx-shield-quarter'></i> Attendance Rules &amp; Telemetry</h2>
            </div>
            <ul style="list-style:none; display:flex; flex-direction:column; gap:11px; font-size:0.86rem; color:var(--text-muted);">
                <li style="display:flex; align-items:flex-start; gap:9px;">
                    <i class='bx bx-map-pin' style="color:var(--cyan-accent); font-size:1.15rem; margin-top:2px;"></i>
                    <span><strong>Office Geofence:</strong> Your browser verifies device coordinates within <strong><?= OFFICE_RADIUS_METERS ?>m</strong> of HQ before unlocking Clock-In.</span>
                </li>
                <li style="display:flex; align-items:flex-start; gap:9px;">
                    <i class='bx bx-time' style="color:#ef4444; font-size:1.15rem; margin-top:2px;"></i>
                    <span><strong>Punctuality Threshold:</strong> Standard hours are <strong>8:00 AM – 5:00 PM</strong>. Check-ins after 8:00 AM are automatically flagged in <strong style="color:#ef4444;">red</strong>.</span>
                </li>
                <li style="display:flex; align-items:flex-start; gap:9px;">
                    <i class='bx bx-exit' style="color:var(--cyan-accent); font-size:1.15rem; margin-top:2px;"></i>
                    <span><strong>Early / Special Departure:</strong> Tag Half-Day, Emergency Leave, or Off-Site Duty directly when clocking out so HR has real-time context.</span>
                </li>
            </ul>
        </div>
    </div>

</div>

<!-- Attendance History Log Table -->
<div class="card">
    <div class="card-header">
        <h2><i class='bx bx-history'></i> My Attendance Log (Last 30 Shifts)</h2>
        <span class="badge badge-info"><?= date('F Y') ?></span>
    </div>

    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Clock In</th>
                    <th>Clock Out</th>
                    <th>Duration</th>
                    <th>Status</th>
                    <th>Location &amp; Departure Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($history)): ?>
                    <tr><td colspan="6" style="color:var(--text-muted);">No attendance records found yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($history as $row): ?>
                        <?php
                            $isLate = ($row['status'] === 'late');
                            $badgeClass = match($row['status']) {
                                'present' => 'badge-success',
                                'late'    => 'badge-danger',
                                default   => 'badge-warning'
                            };

                            $durationStr = 'In Progress';
                            if (!empty($row['clock_in']) && !empty($row['clock_out'])) {
                                $diffSec = strtotime($row['clock_out']) - strtotime($row['clock_in']);
                                if ($diffSec > 0) {
                                    $hrs  = floor($diffSec / 3600);
                                    $mins = floor(($diffSec % 3600) / 60);
                                    $durationStr = "{$hrs}h {$mins}m";
                                }
                            }
                        ?>
                        <tr class="<?= $isLate ? 'row-late' : '' ?>">
                            <td><strong><?= date('D, d M Y', strtotime($row['attendance_date'])) ?></strong></td>
                            <td class="<?= $isLate ? 'time-late' : '' ?>">
                                <?= $row['clock_in'] ? date('h:i:s A', strtotime($row['clock_in'])) : '-' ?>
                                <?php if ($isLate): ?>
                                    <i class='bx bx-error-circle' title="Late check-in (After 8:00 AM)"></i>
                                <?php endif; ?>
                            </td>
                            <td><?= $row['clock_out'] ? date('h:i:s A', strtotime($row['clock_out'])) : '<span style="color:var(--cyan-accent); font-weight:600;">Active Shift</span>' ?></td>
                            <td><?= $durationStr ?></td>
                            <td>
                                <span class="badge <?= $badgeClass ?>">
                                    <?= $isLate ? 'Late' : e($row['status']) ?>
                                </span>
                            </td>
                            <td style="font-size:0.82rem; color:var(--text-muted);"><?= e($row['remarks'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
// 1. Live Digital Clock
setInterval(() => {
    const el = document.getElementById('terminalClock');
    if (el) {
        el.textContent = new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
}, 1000);

// 2. Device GPS Geofence Detection
const OFFICE_LAT = <?= OFFICE_LAT ?>;
const OFFICE_LNG = <?= OFFICE_LNG ?>;
const MAX_RADIUS = <?= OFFICE_RADIUS_METERS ?>;

function calcDistanceMeters(lat1, lon1, lat2, lon2) {
    const R = 6371000;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLon = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
              Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
              Math.sin(dLon / 2) * Math.sin(dLon / 2);
    return R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
}

function detectOfficeLocation() {
    const dot    = document.getElementById('geoDot');
    const title  = document.getElementById('geoTitle');
    const detail = document.getElementById('geoDetail');
    const btn    = document.getElementById('btnClockIn');
    const latIn  = document.getElementById('latInput');
    const lngIn  = document.getElementById('lngInput');

    if (!btn) return; // Already clocked in

    if (!navigator.geolocation) {
        dot.className = 'pulse-dot outside';
        title.textContent = 'Geolocation Not Supported';
        detail.textContent = 'Your browser does not support device location verification.';
        return;
    }

    title.textContent = 'Scanning Device GPS Coordinates...';
    detail.textContent = 'Please allow location permission if prompted by your browser.';

    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const userLat = pos.coords.latitude;
            const userLng = pos.coords.longitude;
            const acc     = Math.round(pos.coords.accuracy);
            const dist    = Math.round(calcDistanceMeters(OFFICE_LAT, OFFICE_LNG, userLat, userLng));

            latIn.value = userLat.toFixed(7);
            lngIn.value = userLng.toFixed(7);

            if (dist <= MAX_RADIUS) {
                dot.className = 'pulse-dot verified';
                title.innerHTML = `<span style="color:#10b981;">Office Location Verified (${dist}m from HQ)</span>`;
                detail.textContent = `GPS Lock: ${userLat.toFixed(5)}, ${userLng.toFixed(5)} (±${acc}m accuracy)`;
                btn.disabled = false;
                btn.innerHTML = `<i class='bx bx-fingerprint'></i> Clock In Now (Office Verified)`;
            } else {
                dot.className = 'pulse-dot outside';
                title.innerHTML = `<span style="color:#ef4444;">Outside Office Geofence (${dist}m away)</span>`;
                detail.textContent = `You must be within ${MAX_RADIUS}m of <?= e(OFFICE_NAME) ?> to clock in.`;
                btn.disabled = true;
                btn.innerHTML = `<i class='bx bx-lock-alt'></i> Clock-In Locked (Out of Range)`;
            }
        },
        (err) => {
            dot.className = 'pulse-dot outside';
            title.innerHTML = `<span style="color:#ef4444;">Location Access Denied / Unavailable</span>`;
            detail.textContent = 'Enable Location Services in your browser settings and click Re-Scan.';
            btn.disabled = true;
            btn.innerHTML = `<i class='bx bx-error'></i> Enable Location to Clock In`;
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
}

// Run GPS scan automatically on page load if awaiting clock-in
document.addEventListener('DOMContentLoaded', detectOfficeLocation);
</script>

<?php require_once 'emp_footer.php'; ?>