<?php
$pageTitle = 'Announcements & Broadcast';
require_once 'admin_header.php';

// 1. Load PHPMailer from C:\laragon\www\RMS\PHPMAILER\
$phpMailerDir = __DIR__ . '/PHPMAILER/';
if (file_exists($phpMailerDir . 'PHPMailer.php')) {
    require_once $phpMailerDir . 'Exception.php';
    require_once $phpMailerDir . 'PHPMailer.php';
    require_once $phpMailerDir . 'SMTP.php';
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$msg = '';
$err = '';

define('SYSTEM_SENDER_EMAIL', defined('SMTP_USER') ? SMTP_USER : 'nurazrynnm@gmail.com');
define('SYSTEM_SENDER_NAME', defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'HR2U Admin - Nur Azrin Azwa');

// Auto-create department_id column if not yet added
$annCols = $pdo->query("SHOW COLUMNS FROM announcements")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('department_id', $annCols, true)) {
    $pdo->exec("ALTER TABLE announcements ADD COLUMN department_id INT NULL AFTER posted_by");
}

/**
 * Auto-Archive Rule:
 * Any published announcement with an event_datetime that has passed by >= 30 minutes
 * is automatically moved to 'archived'.
 */
$autoArchivedStmt = $pdo->prepare("
    UPDATE announcements 
    SET status = 'archived' 
    WHERE status = 'published' 
      AND event_datetime IS NOT NULL 
      AND NOW() >= DATE_ADD(event_datetime, INTERVAL 30 MINUTE)
");
$autoArchivedStmt->execute();
$autoArchivedCount = $autoArchivedStmt->rowCount();
if ($autoArchivedCount > 0) {
    logActivity($pdo, $_SESSION['user_id'], 'Auto-Archive', "$autoArchivedCount announcement(s) auto-archived 30 mins after scheduled time.");
}

/**
 * Helper: Broadcast Announcement via PHPMailer SMTP (With CID Inline Cover Media)
 */
function broadcastAnnouncementEmail(
    PDO $pdo,
    string $title,
    string $content,
    ?string $eventDatetime,
    ?string $relativeImagePath = null,
    ?int $departmentId = null,
    string $departmentName = 'All Departments',
    string &$mailError = ''
): int {
    if (!class_exists(PHPMailer::class)) {
        $mailError = 'PHPMailer files not found in C:\\laragon\\www\\RMS\\PHPMAILER\\';
        return 0;
    }

    if ($departmentId !== null && $departmentId > 0) {
        $stmt = $pdo->prepare("
            SELECT DISTINCT email 
            FROM users 
            WHERE role = 'employee' 
              AND status = 'active' 
              AND department_id = ?
              AND email IS NOT NULL 
              AND email != ''
        ");
        $stmt->execute([$departmentId]);
        $empEmails = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $empEmails = $pdo->query("
            SELECT DISTINCT email 
            FROM users 
            WHERE role = 'employee' 
              AND status = 'active' 
              AND email IS NOT NULL 
              AND email != ''
        ")->fetchAll(PDO::FETCH_COLUMN);
    }

    $empEmails = array_values(array_filter($empEmails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    if (empty($empEmails)) {
        $mailError = ($departmentId !== null && $departmentId > 0)
            ? "No active employees with valid emails found in {$departmentName}."
            : 'No valid active employee email addresses found.';
        return 0;
    }

    if (!defined('SMTP_PASS') || trim(SMTP_PASS) === '') {
        $mailError = 'SMTP_PASS (16-character Gmail App Password) is not set in config.php.';
        return 0;
    }

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = SYSTEM_SENDER_EMAIL;
        $mail->Password   = str_replace(' ', '', SMTP_PASS);
        $mail->Port       = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
        $mail->SMTPSecure = ($mail->Port === 465)
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(SYSTEM_SENDER_EMAIL, SYSTEM_SENDER_NAME);
        $mail->addReplyTo(SYSTEM_SENDER_EMAIL, SYSTEM_SENDER_NAME);
        $mail->addAddress(SYSTEM_SENDER_EMAIL, SYSTEM_SENDER_NAME);

        foreach ($empEmails as $to) {
            $mail->addBCC($to);
        }

        // Resolve full disk path and embed cover image inline via CID
        $mediaHtml = '';
        if (!empty($relativeImagePath)) {
            $fullDiskPath = __DIR__ . '/' . ltrim($relativeImagePath, '/\\');
            if (file_exists($fullDiskPath) && is_file($fullDiskPath)) {
                $cid = 'announcement_media_' . md5($fullDiskPath);
                $mail->addEmbeddedImage($fullDiskPath, $cid, basename($fullDiskPath));
                $mediaHtml = '
                    <div style="margin: 16px 0; text-align: center;">
                        <img src="cid:' . $cid . '" alt="Announcement Media" style="max-width: 100%; height: auto; border-radius: 8px; border: 1px solid #e5e7eb; display: block; margin: 0 auto;">
                    </div>';
            }
        }

        $audienceLabel = ($departmentId !== null && $departmentId > 0) ? $departmentName : 'All Departments';
        $scheduleHtml = $eventDatetime
            ? '<p style="background:#fef9c3; padding:10px 14px; border-left:4px solid #eab308; font-weight:bold; color:#854d0e; margin:12px 0;">Scheduled Date &amp; Time: ' . date('d M Y, h:i A', strtotime($eventDatetime)) . '</p>'
            : '';

        $mail->isHTML(true);
        $mail->Subject = '[HR2U - ' . $audienceLabel . '] ' . $title;
        $mail->Body    = '
            <div style="font-family: Arial, sans-serif; max-width: 620px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 10px; overflow: hidden;">
                <div style="background: #881337; color: #fde047; padding: 18px 24px;">
                    <h2 style="margin: 0; font-size: 18px;">HR2U Official Announcement</h2>
                    <p style="margin: 4px 0 0; font-size: 12px; color: #fef08a;">Audience: ' . htmlspecialchars($audienceLabel) . '</p>
                </div>
                <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
                    <h3 style="margin-top: 0; color: #881337;">' . htmlspecialchars($title) . '</h3>
                    ' . $scheduleHtml . '
                    ' . $mediaHtml . '
                    <p style="white-space: pre-line;">' . htmlspecialchars($content) . '</p>
                    <hr style="border: none; border-top: 1px solid #e5e7eb; margin: 20px 0;">
                    <p style="font-size: 12px; color: #6b7280; margin: 0;">
                        Regards,<br><strong>' . htmlspecialchars(SYSTEM_SENDER_NAME) . '</strong> (' . htmlspecialchars(SYSTEM_SENDER_EMAIL) . ')
                    </p>
                </div>
            </div>';
        $mail->AltBody = "Audience: $audienceLabel\n\n"
            . strtoupper($title) . "\n"
            . ($eventDatetime ? "Scheduled Date & Time: " . date('d M Y, h:i A', strtotime($eventDatetime)) . "\n" : "")
            . "\n" . $content . "\n\nRegards,\n" . SYSTEM_SENDER_NAME;

        $mail->send();
        return count($empEmails);
    } catch (Exception $e) {
        $mailError = $mail->ErrorInfo;
        return 0;
    }
}

// Load Departments List for Dropdown & Badge Lookup
$departments = $pdo->query("SELECT id, department_name FROM departments ORDER BY department_name ASC")->fetchAll();
$deptMap = [];
foreach ($departments as $d) {
    $deptMap[(int)$d['id']] = $d['department_name'];
}

// Ensure upload directory exists
$uploadDir = 'uploads/announcements/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// 1. Handle Create or Update Post (Draft or Publish)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_post') {
    $editId        = (int)($_POST['edit_id'] ?? 0);
    $title         = trim($_POST['title'] ?? '');
    $content       = trim($_POST['content'] ?? '');
    $rawDeptId     = (int)($_POST['department_id'] ?? 0);
    $departmentId  = $rawDeptId > 0 ? $rawDeptId : null;
    $deptName      = $departmentId !== null ? ($deptMap[$departmentId] ?? 'Selected Department') : 'All Departments';
    $postStatus    = ($_POST['submit_type'] ?? 'published') === 'draft' ? 'draft' : 'published';
    $eventDatetime = !empty($_POST['event_datetime']) ? str_replace('T', ' ', $_POST['event_datetime']) . ':00' : null;
    $sendEmail     = isset($_POST['send_email']) && $postStatus === 'published';

    if ($title === '' || $content === '') {
        $err = 'Headline and message content are required.';
    } else {
        $imagePath = !empty($_POST['existing_image']) ? $_POST['existing_image'] : null;

        if (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $newFileName = 'announcement_' . bin2hex(random_bytes(10)) . '.' . $ext;
                $targetPath  = $uploadDir . $newFileName;
                if (move_uploaded_file($_FILES['image']['tmp_name'], $targetPath)) {
                    $imagePath = $targetPath;
                } else {
                    $err = 'Failed to save uploaded cover media.';
                }
            } else {
                $err = 'Invalid image format. Use JPG, PNG, WEBP, or GIF.';
            }
        }

        if ($err === '') {
            $emailSentFlag = 0;
            $sentTotal     = 0;
            $smtpError     = '';

            if ($sendEmail) {
                $sentTotal = broadcastAnnouncementEmail($pdo, $title, $content, $eventDatetime, $imagePath, $departmentId, $deptName, $smtpError);
                if ($sentTotal > 0) {
                    $emailSentFlag = 1;
                }
            }

            if ($editId > 0) {
                $stmt = $pdo->prepare("
                    UPDATE announcements 
                    SET title = ?, content = ?, image_path = ?, status = ?, event_datetime = ?, department_id = ?, email_sent = GREATEST(email_sent, ?)
                    WHERE id = ?
                ");
                $stmt->execute([$title, $content, $imagePath, $postStatus, $eventDatetime, $departmentId, $emailSentFlag, $editId]);
                logActivity($pdo, $_SESSION['user_id'], 'Update Announcement', "Updated announcement #$editId ($postStatus - $deptName)");
                $msg = $postStatus === 'draft' ? 'Draft updated.' : "Announcement published for $deptName!";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO announcements (title, content, image_path, status, event_datetime, department_id, email_sent, posted_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$title, $content, $imagePath, $postStatus, $eventDatetime, $departmentId, $emailSentFlag, $_SESSION['user_id']]);
                logActivity($pdo, $_SESSION['user_id'], 'Create Announcement', "Created $postStatus announcement ($deptName): $title");
                $msg = $postStatus === 'draft' ? 'Saved to Drafts.' : "Announcement published live for $deptName!";
            }

            if ($sendEmail) {
                if ($sentTotal > 0) {
                    $msg .= " Email broadcast" . ($imagePath ? " (with cover media)" : "") . " sent to $sentTotal employee(s) in $deptName.";
                } else {
                    $err = "Post saved, but email failed: " . $smtpError;
                }
            }
        }
    }
}

// 2. Quick Status Transitions (Publish Draft, Archive, Restore)
if (isset($_GET['set_status'], $_GET['id'])) {
    $id = (int)$_GET['id'];
    $newStatus = $_GET['set_status'];
    if (in_array($newStatus, ['published', 'archived', 'draft'], true)) {
        if ($newStatus === 'published') {
            $pdo->prepare("
                UPDATE announcements 
                SET status = 'published', 
                    event_datetime = IF(event_datetime IS NOT NULL AND NOW() >= DATE_ADD(event_datetime, INTERVAL 30 MINUTE), NULL, event_datetime)
                WHERE id = ?
            ")->execute([$id]);
        } else {
            $pdo->prepare("UPDATE announcements SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
        }
        logActivity($pdo, $_SESSION['user_id'], 'Announcement Status', "Moved announcement #$id to $newStatus");
        header("Location: admin_announcements.php?tab=" . urlencode($newStatus) . "&msg=status");
        exit;
    }
}

// 3. Quick Email Re-Broadcast Trigger via PHPMailer (Includes Cover Media & Target Department)
if (isset($_GET['blast_email'])) {
    $id = (int)$_GET['blast_email'];
    $stmt = $pdo->prepare("
        SELECT a.*, d.department_name 
        FROM announcements a 
        LEFT JOIN departments d ON a.department_id = d.id 
        WHERE a.id = ?
    ");
    $stmt->execute([$id]);
    $post = $stmt->fetch();
    if ($post) {
        $targetDeptId   = !empty($post['department_id']) ? (int)$post['department_id'] : null;
        $targetDeptName = !empty($post['department_name']) ? $post['department_name'] : 'All Departments';
        $postImage      = !empty($post['image_path']) ? $post['image_path'] : null;
        $smtpError      = '';

        $sentTotal = broadcastAnnouncementEmail($pdo, $post['title'], $post['content'], $post['event_datetime'], $postImage, $targetDeptId, $targetDeptName, $smtpError);
        if ($sentTotal > 0) {
            $pdo->prepare("UPDATE announcements SET email_sent = 1 WHERE id = ?")->execute([$id]);
            logActivity($pdo, $_SESSION['user_id'], 'Email Broadcast', "Sent announcement #$id to $sentTotal employee(s) ($targetDeptName)");
            header("Location: admin_announcements.php?tab=published&msg=emailed&count=" . $sentTotal . "&dept=" . urlencode($targetDeptName));
            exit;
        } else {
            $err = "Email broadcast failed: " . $smtpError;
        }
    }
}

// 4. Delete Announcement
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $imgStmt = $pdo->prepare("SELECT image_path FROM announcements WHERE id = ?");
    $imgStmt->execute([$id]);
    $oldImg = $imgStmt->fetchColumn();
    if ($oldImg && file_exists(__DIR__ . '/' . $oldImg)) {
        @unlink(__DIR__ . '/' . $oldImg);
    }

    $pdo->prepare("DELETE FROM announcements WHERE id = ?")->execute([$id]);
    logActivity($pdo, $_SESSION['user_id'], 'Delete Announcement', "Deleted announcement #$id");
    header("Location: admin_announcements.php?msg=deleted");
    exit;
}

if (($_GET['msg'] ?? '') === 'status')  $msg = 'Announcement status updated.';
if (($_GET['msg'] ?? '') === 'emailed') {
    $deptLabel = $_GET['dept'] ?? 'All Departments';
    $msg = 'Email broadcast (with media) sent to ' . (int)($_GET['count'] ?? 0) . ' active employee(s) (' . e($deptLabel) . ') from ' . SYSTEM_SENDER_EMAIL . '.';
}
if (($_GET['msg'] ?? '') === 'deleted') $msg = 'Announcement permanently deleted.';

// Load post if editing
$editPost = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare("SELECT * FROM announcements WHERE id = ?");
    $stmt->execute([(int)$_GET['edit']]);
    $editPost = $stmt->fetch();
}

// Feed Tab Filter ('published', 'draft', 'archived')
$activeTab = $_GET['tab'] ?? 'published';
if (!in_array($activeTab, ['published', 'draft', 'archived'], true)) {
    $activeTab = 'published';
}

// Tab Counts
$counts = ['published' => 0, 'draft' => 0, 'archived' => 0];
$countRows = $pdo->query("SELECT status, COUNT(*) AS total FROM announcements GROUP BY status")->fetchAll();
foreach ($countRows as $cr) {
    if (isset($counts[$cr['status']])) {
        $counts[$cr['status']] = (int)$cr['total'];
    }
}

// Fetch Posts for Active Tab with Author & Department Name
$stmt = $pdo->prepare("
    SELECT a.*, u.full_name AS author_name, u.profile_picture AS author_pic, d.department_name
    FROM announcements a
    LEFT JOIN users u ON a.posted_by = u.id
    LEFT JOIN departments d ON a.department_id = d.id
    WHERE a.status = ?
    ORDER BY a.created_at DESC
");
$stmt->execute([$activeTab]);
$posts = $stmt->fetchAll();
?>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>

<div class="feed-layout">
    <!-- Left Column: Social Media Post Composer -->
    <div class="card composer-card">
        <div class="card-header">
            <h2><i class='bx bx-edit'></i> <?= $editPost ? 'Edit Post' : 'Create Broadcast' ?></h2>
            <?php if ($editPost): ?>
                <a href="admin_announcements.php" class="btn btn-icon btn-ghost" title="Cancel Edit"><i class='bx bx-x'></i></a>
            <?php endif; ?>
        </div>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="save_post">
            <input type="hidden" name="edit_id" value="<?= (int)($editPost['id'] ?? 0) ?>">
            <input type="hidden" name="existing_image" value="<?= e($editPost['image_path'] ?? '') ?>">

            <div class="form-group">
                <label>Target Department / Audience *</label>
                <?php $selectedDept = (int)($editPost['department_id'] ?? 0); ?>
                <select name="department_id" id="departmentSelect" class="form-control">
                    <option value="0" <?= $selectedDept === 0 ? 'selected' : '' ?>>All Departments (Company-Wide)</option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= (int)$dept['id'] ?>" <?= $selectedDept === (int)$dept['id'] ? 'selected' : '' ?>>
                            <?= e($dept['department_name']) ?> Department Only
                        </option>
                    <?php endforeach; ?>
                </select>
                <small style="color:var(--text-muted); font-size:0.74rem; display:block; margin-top:4px;">
                    Controls both portal visibility and email broadcast recipients.
                </small>
            </div>

            <div class="form-group">
                <label>Headline / Topic *</label>
                <input type="text" name="title" class="form-control" placeholder="e.g. Townhall Meeting / Public Holiday" required
                       value="<?= e($editPost['title'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label>Message Body *</label>
                <textarea name="content" class="form-control" rows="5" placeholder="Write your announcement update for the team..." required><?= e($editPost['content'] ?? '') ?></textarea>
            </div>

            <div class="form-group">
                <label>Event Date & Time (Auto-Archives +30m After)</label>
                <?php
                $dtVal = '';
                if (!empty($editPost['event_datetime'])) {
                    $dtVal = date('Y-m-d\TH:i', strtotime($editPost['event_datetime']));
                }
                ?>
                <input type="datetime-local" name="event_datetime" class="form-control" value="<?= e($dtVal) ?>">
                <small style="color:var(--text-muted); font-size:0.74rem; display:block; margin-top:4px;">
                    Optional: Post automatically moves to Archive 30 mins past this time.
                </small>
            </div>

            <div class="form-group">
                <label>Cover Media (Optional — Embedded in Email too)</label>
                <input type="file" name="image" class="form-control" accept="image/*">
            </div>

            <label class="checkbox-tile">
                <input type="checkbox" name="send_email" value="1">
                <span>
                    <strong id="emailBlastLabel">Email Blast Selected Audience</strong><br>
                    <small style="color:var(--text-muted);">Sender: <?= e(SYSTEM_SENDER_EMAIL) ?></small>
                </span>
            </label>

            <div style="display:flex; gap:10px;">
                <button type="submit" name="submit_type" value="published" class="btn btn-gold" style="flex:1;">
                    <i class='bx bx-send'></i> Publish Now
                </button>
                <button type="submit" name="submit_type" value="draft" class="btn btn-ghost">
                    <i class='bx bx-save'></i> Save Draft
                </button>
            </div>
        </form>
    </div>

    <!-- Right Column: Social Feed Stream -->
    <div>
        <div class="composer-tabs">
            <a href="?tab=published" class="tab-pill <?= $activeTab === 'published' ? 'active' : '' ?>">
                <i class='bx bx-broadcast'></i> Live Feed <span class="count-chip"><?= $counts['published'] ?></span>
            </a>
            <a href="?tab=draft" class="tab-pill <?= $activeTab === 'draft' ? 'active' : '' ?>">
                <i class='bx bx-file'></i> Drafts <span class="count-chip"><?= $counts['draft'] ?></span>
            </a>
            <a href="?tab=archived" class="tab-pill <?= $activeTab === 'archived' ? 'active' : '' ?>">
                <i class='bx bx-archive'></i> Archived <span class="count-chip"><?= $counts['archived'] ?></span>
            </a>
        </div>

        <div class="post-feed">
            <?php if (empty($posts)): ?>
                <div class="card">
                    <p style="color:var(--text-muted); text-align:center; padding:20px 0;">
                        No <?= e($activeTab) ?> announcements right now.
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($posts as $post): ?>
                    <?php
                    $authorName  = $post['author_name'] ?? 'HR Admin';
                    $initial     = strtoupper(substr($authorName, 0, 1));
                    $archiveAt   = !empty($post['event_datetime']) ? strtotime($post['event_datetime']) + 1800 : null;
                    $targetLabel = !empty($post['department_name']) ? $post['department_name'] : 'All Departments';
                    ?>
                    <article class="social-post">
                        <div class="post-header">
                            <div class="post-author">
                                <?php if (!empty($post['author_pic'])): ?>
                                    <img src="<?= e($post['author_pic']) ?>" alt="" class="user-avatar">
                                <?php else: ?>
                                    <div class="user-avatar"><?= $initial ?></div>
                                <?php endif; ?>
                                <div class="post-author-meta">
                                    <h4><?= e($authorName) ?></h4>
                                    <span>Posted <?= date('d M Y, h:i A', strtotime($post['created_at'])) ?></span>
                                </div>
                            </div>

                            <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
                                <span class="badge <?= !empty($post['department_name']) ? 'badge-warning' : 'badge-info' ?>" title="Target Audience">
                                    <i class='bx bx-buildings'></i> <?= e($targetLabel) ?>
                                </span>
                                <?php if ((int)$post['email_sent'] === 1): ?>
                                    <span class="badge badge-success" title="Sent via <?= e(SYSTEM_SENDER_EMAIL) ?>"><i class='bx bx-mail-send'></i> Emailed</span>
                                <?php endif; ?>
                                <span class="badge <?= $post['status'] === 'published' ? 'badge-info' : ($post['status'] === 'draft' ? 'badge-warning' : 'badge-danger') ?>">
                                    <?= e($post['status']) ?>
                                </span>
                            </div>
                        </div>

                        <h3 class="post-title"><?= e($post['title']) ?></h3>
                        <div class="post-body"><?= e($post['content']) ?></div>

                        <?php if (!empty($post['image_path'])): ?>
                            <img src="<?= e($post['image_path']) ?>" alt="Announcement Media" class="post-media">
                        <?php endif; ?>

                        <div class="post-meta-bar">
                            <div>
                                <?php if (!empty($post['event_datetime'])): ?>
                                    <small style="color:var(--gold-dark);">
                                        <i class='bx bx-time'></i> Event: <strong><?= date('d M Y, h:i A', strtotime($post['event_datetime'])) ?></strong>
                                        <?php if ($post['status'] === 'published' && $archiveAt): ?>
                                            (Auto-archives at <?= date('h:i A', $archiveAt) ?>)
                                        <?php endif; ?>
                                    </small>
                                <?php else: ?>
                                    <small style="color:var(--text-muted);"><i class='bx bx-infinite'></i> No auto-archive timer</small>
                                <?php endif; ?>
                            </div>

                            <!-- Compact Icon Controls -->
                            <div style="display:flex; gap:6px;">
                                <?php if ($post['status'] === 'draft'): ?>
                                    <a href="?set_status=published&id=<?= (int)$post['id'] ?>" class="btn btn-icon btn-success" title="Publish Now"><i class='bx bx-send'></i></a>
                                <?php endif; ?>

                                <?php if ($post['status'] === 'published'): ?>
                                    <a href="?blast_email=<?= (int)$post['id'] ?>" class="btn btn-icon btn-gold" title="Send Email Blast to <?= e($targetLabel) ?>" onclick="return confirm('Send this announcement (including cover media) via email to <?= e($targetLabel) ?>?')"><i class='bx bx-envelope'></i></a>
                                    <a href="?set_status=archived&id=<?= (int)$post['id'] ?>" class="btn btn-icon btn-ghost" title="Archive Post"><i class='bx bx-archive-in'></i></a>
                                <?php endif; ?>

                                <?php if ($post['status'] === 'archived'): ?>
                                    <a href="?set_status=published&id=<?= (int)$post['id'] ?>" class="btn btn-icon btn-success" title="Restore to Live Feed"><i class='bx bx-archive-out'></i></a>
                                <?php endif; ?>

                                <a href="?tab=<?= e($activeTab) ?>&edit=<?= (int)$post['id'] ?>" class="btn btn-icon btn-gold" title="Edit Post"><i class='bx bx-edit-alt'></i></a>
                                <a href="?delete=<?= (int)$post['id'] ?>" class="btn btn-icon btn-danger" title="Delete" onclick="return confirm('Permanently delete this post?')"><i class='bx bx-trash'></i></a>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.getElementById('departmentSelect')?.addEventListener('change', function () {
    const label = document.getElementById('emailBlastLabel');
    if (!label) return;
    label.textContent = this.value === '0'
        ? 'Email Blast All Employees'
        : 'Email Blast ' + this.options[this.selectedIndex].text.replace(' Only', '');
});
</script>

<?php require_once 'admin_footer.php'; ?>