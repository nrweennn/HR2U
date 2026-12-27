<?php
$pageTitle = 'Company Feed & Broadcasts';
require_once 'config.php';
requireEmployee();

$userId = (int)$_SESSION['user_id'];

// ============================================================================
// HANDLE BOOKMARK / FAVOURITE TOGGLE (Must run BEFORE emp_header.php outputs HTML)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_bookmark') {
    if (ob_get_length()) {
        ob_clean();
    }
    header('Content-Type: application/json; charset=utf-8');

    $annId = (int)($_POST['announcement_id'] ?? 0);

    if ($annId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid announcement ID']);
        exit;
    }

    try {
        $chk = $pdo->prepare("SELECT id FROM announcement_bookmarks WHERE user_id = ? AND announcement_id = ? LIMIT 1");
        $chk->execute([$userId, $annId]);
        $existing = $chk->fetch();

        if ($existing) {
            $del = $pdo->prepare("DELETE FROM announcement_bookmarks WHERE id = ?");
            $del->execute([$existing['id']]);
            $isSaved = false;
            if (function_exists('logActivity')) {
                logActivity($pdo, $userId, 'Unbookmarked Announcement', "Removed announcement #$annId from saved items.");
            }
        } else {
            $ins = $pdo->prepare("INSERT INTO announcement_bookmarks (user_id, announcement_id) VALUES (?, ?)");
            $ins->execute([$userId, $annId]);
            $isSaved = true;
            if (function_exists('logActivity')) {
                logActivity($pdo, $userId, 'Bookmarked Announcement', "Saved announcement #$annId to favourites.");
            }
        }

        echo json_encode(['success' => true, 'saved' => $isSaved]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

require_once 'emp_header.php';

$userId = (int)$_SESSION['user_id'];

// Auto-archive expired event broadcasts (+30 mins)
$pdo->query("
    UPDATE announcements 
    SET status = 'archived' 
    WHERE status = 'published' 
      AND event_datetime IS NOT NULL 
      AND NOW() >= DATE_ADD(event_datetime, INTERVAL 30 MINUTE)
");

// ============================================================================
// FILTER & SEARCH PARAMETERS (Keyword, Department, Date Range, Saved Only)
// ============================================================================
$searchQuery = trim($_GET['q'] ?? '');
$deptFilter  = trim($_GET['department'] ?? '');
$dateFrom    = trim($_GET['date_from'] ?? '');
$dateTo      = trim($_GET['date_to'] ?? '');
$tabView     = ($_GET['tab'] ?? 'all') === 'saved' ? 'saved' : 'all';

// Fetch all departments for dropdown filter
$departments = $pdo->query("SELECT id, department_name FROM departments ORDER BY department_name ASC")->fetchAll();

// Check whether `department_id` exists on `announcements` table for full backward compatibility
$hasDeptCol = false;
$colCheck = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'department_id'")->fetch();
if ($colCheck) {
    $hasDeptCol = true;
}

// Build Dynamic Feed Query
$sql = "
    SELECT 
        a.*,
        u.full_name AS author_name,
        u.position AS author_position,
        " . ($hasDeptCol ? "COALESCE(d.department_name, 'All Departments')" : "'All Departments'") . " AS target_department,
        CASE WHEN ab.id IS NOT NULL THEN 1 ELSE 0 END AS is_saved
    FROM announcements a
    LEFT JOIN users u ON a.posted_by = u.id
    " . ($hasDeptCol ? "LEFT JOIN departments d ON a.department_id = d.id" : "") . "
    LEFT JOIN announcement_bookmarks ab ON ab.announcement_id = a.id AND ab.user_id = ?
    WHERE a.status = 'published'
";

$params = [$userId];

if ($tabView === 'saved') {
    $sql .= " AND ab.id IS NOT NULL";
}

if ($searchQuery !== '') {
    $sql .= " AND (a.title LIKE ? OR a.content LIKE ?)";
    $params[] = "%$searchQuery%";
    $params[] = "%$searchQuery%";
}

if ($deptFilter !== '' && $hasDeptCol) {
    if ($deptFilter === 'general') {
        $sql .= " AND a.department_id IS NULL";
    } else {
        $sql .= " AND a.department_id = ?";
        $params[] = (int)$deptFilter;
    }
}

if ($dateFrom !== '') {
    $sql .= " AND DATE(a.created_at) >= ?";
    $params[] = $dateFrom;
}

if ($dateTo !== '') {
    $sql .= " AND DATE(a.created_at) <= ?";
    $params[] = $dateTo;
}

$sql .= " ORDER BY a.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$posts = $stmt->fetchAll();

// Count total bookmarked announcements for badge counter
$savedCountStmt = $pdo->prepare("
    SELECT COUNT(*) 
    FROM announcement_bookmarks ab
    JOIN announcements a ON ab.announcement_id = a.id
    WHERE ab.user_id = ? AND a.status = 'published'
");
$savedCountStmt->execute([$userId]);
$totalSavedCount = (int)$savedCountStmt->fetchColumn();
?>

<div class="feed-layout">

    <!-- LEFT STICKY FILTER & SEARCH SIDEBAR -->
    <aside class="feed-sidebar">
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header" style="margin-bottom:14px;">
                <h2><i class='bx bx-filter-alt'></i> Feed Filters</h2>
            </div>

            <!-- Feed View Tabs (All Feed vs Saved/Favourites) -->
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:16px;">
                <a href="emp_announcement.php?<?= http_build_query(array_merge($_GET, ['tab' => 'all'])) ?>"
                   class="btn <?= $tabView === 'all' ? 'btn-primary' : 'btn-ghost' ?>"
                   style="padding:8px 10px; font-size:0.8rem;">
                    <i class='bx bx-news'></i> All Feed
                </a>
                <a href="emp_announcement.php?<?= http_build_query(array_merge($_GET, ['tab' => 'saved'])) ?>"
                   class="btn <?= $tabView === 'saved' ? 'btn-primary' : 'btn-ghost' ?>"
                   style="padding:8px 10px; font-size:0.8rem;">
                    <i class='bx bxs-bookmark-star'></i> Saved (<span id="savedBadgeCount"><?= $totalSavedCount ?></span>)
                </a>
            </div>

            <form method="GET" action="">
                <input type="hidden" name="tab" value="<?= e($tabView) ?>">

                <div class="form-group">
                    <label for="q">Search Keyword</label>
                    <input type="text" id="q" name="q" class="form-control" placeholder="Title or content..." value="<?= e($searchQuery) ?>">
                </div>

                <div class="form-group">
                    <label for="department">Department</label>
                    <select id="department" name="department" class="form-control">
                        <option value="">All Departments</option>
                        <option value="general" <?= $deptFilter === 'general' ? 'selected' : '' ?>>Company-Wide (General)</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= (int)$dept['id'] ?>" <?= (string)$deptFilter === (string)$dept['id'] ? 'selected' : '' ?>>
                                <?= e($dept['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="date_from">From Date</label>
                    <input type="date" id="date_from" name="date_from" class="form-control" value="<?= e($dateFrom) ?>">
                </div>

                <div class="form-group">
                    <label for="date_to">To Date</label>
                    <input type="date" id="date_to" name="date_to" class="form-control" value="<?= e($dateTo) ?>">
                </div>

                <div style="display:flex; gap:8px; margin-top:14px;">
                    <button type="submit" class="btn btn-primary" style="flex:1;">
                        <i class='bx bx-search'></i> Apply
                    </button>
                    <a href="emp_announcement.php?tab=<?= e($tabView) ?>" class="btn btn-ghost" title="Reset Filters">
                        <i class='bx bx-reset'></i>
                    </a>
                </div>
            </form>
        </div>
    </aside>

    <!-- RIGHT SCROLLABLE SOCIAL MEDIA TIMELINE -->
    <section>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; flex-wrap:wrap; gap:10px;">
            <div>
                <h2 style="font-family:'Plus Jakarta Sans',sans-serif; font-size:1.15rem; font-weight:700;">
                    <?= $tabView === 'saved' ? 'Saved & Important Broadcasts' : 'Company Newsfeed & Announcements' ?>
                </h2>
                <p style="font-size:0.82rem; color:var(--text-muted);">
                    Showing <strong><?= count($posts) ?></strong> active post(s) • Scroll down to browse updates
                </p>
            </div>
        </div>

        <div class="feed-scroll-container">
            <?php if (empty($posts)): ?>
                <div class="card" style="text-align:center; padding:42px 24px;">
                    <i class='bx bx-broadcast' style="font-size:2.6rem; color:var(--cyan-accent); margin-bottom:10px;"></i>
                    <h3 style="font-family:'Plus Jakarta Sans',sans-serif; margin-bottom:6px;">No Announcements Found</h3>
                    <p style="color:var(--text-muted); font-size:0.88rem;">
                        <?= $tabView === 'saved'
                            ? 'You have not bookmarked any announcements yet. Click "Save" on any post to keep it here.'
                            : 'No broadcasts match your selected date or department filters.' ?>
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($posts as $post): ?>
                    <?php
                        $authorName = $post['author_name'] ?? 'HR Administration';
                        $authorInit = strtoupper(substr($authorName, 0, 1));
                        $isSaved    = ((int)$post['is_saved'] === 1);
                        $postDate   = date('d M Y • h:i A', strtotime($post['created_at']));
                    ?>
                    <article class="social-post-card <?= $isSaved ? 'is-saved' : '' ?>" id="post-card-<?= (int)$post['id'] ?>">
                        <!-- Post Header (Author + Department Pill) -->
                        <div class="post-author-row">
                            <div style="display:flex; align-items:center; gap:12px;">
                                <div class="post-avatar"><?= $authorInit ?></div>
                                <div>
                                    <div style="font-weight:700; font-size:0.94rem; color:var(--text-main);">
                                        <?= e($authorName) ?>
                                    </div>
                                    <div style="font-size:0.78rem; color:var(--text-muted);">
                                        <?= e($post['author_position'] ?? 'Management') ?> • <?= $postDate ?>
                                    </div>
                                </div>
                            </div>

                            <span class="badge badge-info">
                                <i class='bx bx-buildings'></i> <?= e($post['target_department']) ?>
                            </span>
                        </div>

                        <!-- Post Title & Content -->
                        <h3 class="post-title"><?= e($post['title']) ?></h3>
                        <div class="post-body"><?= e($post['content']) ?></div>

                        <!-- Optional Attached Image -->
                        <?php if (!empty($post['image_path'])): ?>
                            <img src="<?= e($post['image_path']) ?>" alt="Announcement Media" class="post-media">
                        <?php endif; ?>

                        <!-- Post Footer (Event Schedule Pill + Favourite/Save Toggle) -->
                        <div class="post-footer">
                            <div>
                                <?php if (!empty($post['event_datetime'])): ?>
                                    <span class="badge badge-warning">
                                        <i class='bx bx-calendar-event'></i> Event: <?= date('d M Y, h:i A', strtotime($post['event_datetime'])) ?>
                                    </span>
                                <?php else: ?>
                                    <span style="font-size:0.78rem; color:var(--text-muted);">
                                        <i class='bx bx-check-double' style="color:var(--cyan-accent);"></i> Official Broadcast
                                    </span>
                                <?php endif; ?>
                            </div>

                            <button type="button"
                                    class="btn-bookmark <?= $isSaved ? 'saved' : '' ?>"
                                    id="bm-btn-<?= (int)$post['id'] ?>"
                                    onclick="toggleSaveAnnouncement(<?= (int)$post['id'] ?>)">
                                <i class='bx <?= $isSaved ? 'bxs-bookmark-star' : 'bx-bookmark' ?>'></i>
                                <span><?= $isSaved ? 'Saved' : 'Save Important' ?></span>
                            </button>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

</div>

<script>
function toggleSaveAnnouncement(annId) {
    const btn   = document.getElementById('bm-btn-' + annId);
    const card  = document.getElementById('post-card-' + annId);
    const badge = document.getElementById('savedBadgeCount');

    const formData = new FormData();
    formData.append('action', 'toggle_bookmark');
    formData.append('announcement_id', annId);

    fetch('emp_announcement.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) return;

        let currentCount = parseInt(badge.textContent || '0', 10);

        if (data.saved) {
            btn.classList.add('saved');
            btn.innerHTML = `<i class='bx bxs-bookmark-star'></i><span>Saved</span>`;
            card.classList.add('is-saved');
            badge.textContent = currentCount + 1;
        } else {
            btn.classList.remove('saved');
            btn.innerHTML = `<i class='bx bx-bookmark'></i><span>Save Important</span>`;
            card.classList.remove('is-saved');
            badge.textContent = Math.max(0, currentCount - 1);

            // If viewing the "Saved" tab, smoothly hide the unbookmarked post
            if (new URLSearchParams(window.location.search).get('tab') === 'saved') {
                card.style.opacity = '0.4';
                setTimeout(() => card.remove(), 220);
            }
        }
    })
    .catch(err => console.error('Bookmark error:', err));
}
</script>

<?php require_once 'emp_footer.php'; ?>