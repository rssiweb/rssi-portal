<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/iexplore_media.php";

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

date_default_timezone_set('Asia/Kolkata');
$isAdmin = ($role === 'Admin');
$hasImageCol = qb_has_col($con, 'test_questions', 'question_image');
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

function qd_flash($type, $msg)
{
    $_SESSION['qd_flash'] = [$type, $msg];
    $back = (string) ($_POST['back'] ?? '');
    header('Location: question_dashboard.php' . (preg_match('/^\?[\w=&%.+\-,]*$/', $back) ? $back : ''));
    exit;
}

/** Add one entry to a question's change history (all values passed as parameters). */
function qd_history_sql($idParam, $p)
{
    return "change_history = COALESCE(change_history, '[]'::jsonb) || jsonb_build_array(jsonb_build_object(
                'changed_by', \${$p[0]}::text, 'change_type', \${$p[1]}::text, 'old_value', \${$p[2]}::text,
                'new_value', \${$p[3]}::text, 'change_timestamp', \${$p[4]}::text, 'notes', \${$p[5]}::text))";
}

/* ---------- Change status of many questions (Admin) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['status'], $_POST['selected_ids'])) {
    if (!$isAdmin) qd_flash('danger', 'Only admins can change the status of questions.');
    $status = $_POST['status'] === 'active' ? 'active' : ($_POST['status'] === 'inactive' ? 'inactive' : '');
    $remarks = trim((string) ($_POST['remarks'] ?? ''));
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) $_POST['selected_ids']))));
    if (!$ids) qd_flash('warning', 'Please select at least one question.');
    if ($status === '') qd_flash('warning', 'Choose a status.');
    if ($remarks === '') qd_flash('warning', 'Please give a reason for the change.');
    $res = pg_query_params(
        $con,
        "UPDATE test_questions SET is_active = $1, " . qd_history_sql(1, [2, 3, 4, 5, 6, 7]) . " WHERE id = ANY($8::int[]) AND is_active IS DISTINCT FROM $1",
        [$status === 'active' ? 'true' : 'false', $associatenumber, 'status_change', $status === 'active' ? 'inactive' : 'active', $status, date('Y-m-d H:i:s'), $remarks, '{' . implode(',', $ids) . '}']
    );
    if (!$res) qd_flash('danger', 'Could not change the status. Please try again.');
    $n = pg_affected_rows($res);
    qd_flash('success', $n . ' question' . ($n === 1 ? '' : 's') . ' now ' . $status . ($n < count($ids) ? ' (' . (count($ids) - $n) . ' already were)' : '') . '.');
}

/* ---------- Edit one question (Admin or the person who added it) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_question'])) {
    $qid = (int) ($_POST['id'] ?? 0);
    $text = trim((string) ($_POST['question_text'] ?? ''));
    $cat = (int) ($_POST['category'] ?? 0);
    $correct = (string) ($_POST['correct_option'] ?? '');
    $opts = (array) ($_POST['options'] ?? []);
    $cur = pg_fetch_assoc(pg_query_params($con, "SELECT question_text, category_id, correct_option, created_by FROM test_questions WHERE id = $1", [$qid]) ?: null) ?: null;
    if (!$cur) qd_flash('danger', 'That question was not found.');
    if (!$isAdmin && $cur['created_by'] !== $associatenumber) qd_flash('danger', 'You can only edit questions you added.');
    if ($text === '') qd_flash('danger', 'The question text cannot be empty.');
    $keys = [];
    $r = pg_query_params($con, "SELECT option_key FROM test_options WHERE question_id = $1", [$qid]);
    while ($r && ($row = pg_fetch_row($r))) $keys[] = $row[0];
    if (!in_array($correct, $keys, true)) qd_flash('danger', 'Choose which option is the right answer.');
    foreach ($keys as $k) if (trim((string) ($opts[$k] ?? '')) === '') qd_flash('danger', "Option $k cannot be empty.");

    // Picture: keep, replace or remove
    $imgFile = $_FILES['question_image'] ?? null;
    [$okImg, $imgErr, $mime] = qb_check_image($imgFile);
    if (!$okImg) qd_flash('danger', $imgErr);
    $removeImage = !empty($_POST['remove_image']);
    $newImage = null;
    if (($mime || $removeImage) && !$hasImageCol) qd_flash('danger', 'Pictures cannot be saved yet: run migrations/iexplore_question_images_feedback.sql first.');

    $changes = [];
    if ($cur['question_text'] !== $text) $changes[] = 'Question text updated';
    if ((int) $cur['category_id'] !== $cat) $changes[] = "Category changed from {$cur['category_id']} to $cat";
    if ($cur['correct_option'] !== $correct) $changes[] = "Correct option changed from {$cur['correct_option']} to $correct";
    $now = date('Y-m-d H:i:s');
    if ($mime) {
        try {
            $newImage = qb_upload_image($imgFile, $mime, 'question_' . $qid . '_' . date('Ymd_His'));
        } catch (Throwable $e) {
            qd_flash('danger', 'The picture could not be saved. Nothing was changed.');
        }
        $changes[] = 'Picture ' . ($removeImage ? 'replaced' : 'added or replaced');
    } elseif ($removeImage) {
        $changes[] = 'Picture removed';
    }

    pg_query($con, 'BEGIN');
    $ok = (bool) pg_query_params(
        $con,
        "UPDATE test_questions SET question_text = $1, category_id = $2, correct_option = $3, created_at = $4, created_by = $5, " . qd_history_sql(0, [6, 7, 8, 9, 10, 11]) . " WHERE id = $12",
        [$text, $cat, $correct, $now, $associatenumber, $associatenumber, 'content_edit', 'Previous version', 'Updated content', $now, $changes ? implode(', ', $changes) : 'No content changes detected', $qid]
    );
    if ($ok && ($newImage || $removeImage)) {
        $ok = (bool) pg_query_params($con, "UPDATE test_questions SET question_image = $1 WHERE id = $2", [$newImage, $qid]);
    }
    foreach ($keys as $k) {
        if (!$ok) break;
        $ok = (bool) pg_query_params($con, "UPDATE test_options SET option_text = $1 WHERE question_id = $2 AND option_key = $3", [trim((string) $opts[$k]), $qid, $k]);
    }
    pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    qd_flash($ok ? 'success' : 'danger', $ok ? "Question #$qid saved." : 'Could not save the question. Nothing was changed.');
}

/* ---------- Filters (shared by the page and "load more") ---------- */
$today = date('Y-m-d');
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d);
$ignoreDate = $isAdmin && ($_GET['ignore_date'] ?? '') === '1';
$dateFrom = $isAdmin && $validDate($_GET['date_from'] ?? '') ? $_GET['date_from'] : $today;
$dateTo = $isAdmin && $validDate($_GET['date_to'] ?? '') ? $_GET['date_to'] : $today;
$categoryFilter = (int) ($_GET['category'] ?? 0);
$statusFilter = in_array($_GET['status'] ?? '', ['t', 'f'], true) ? $_GET['status'] : '';
$langFilter = trim((string) ($_GET['language'] ?? ''));
$idFilter = trim((string) ($_GET['question_ids'] ?? ''));
$perLoad = (int) ($_GET['records_per_load'] ?? 20);
if (!in_array($perLoad, [10, 20, 50, 100], true)) $perLoad = 20;

$where = [];
$params = [];
$add = function ($sql, $v) use (&$where, &$params) {
    $params[] = $v;
    $where[] = str_replace('?', '$' . count($params), $sql);
};
if ($categoryFilter) $add('q.category_id = ?', $categoryFilter);
if ($statusFilter) $add('q.is_active = ?', $statusFilter);
if ($langFilter !== '') $add('q.q_language = ?', $langFilter);
if ($idFilter !== '') {
    $ids = [];
    $words = [];
    foreach (explode(',', $idFilter) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        ctype_digit($part) ? $ids[] = (int) $part : $words[] = $part;
    }
    $or = [];
    if ($ids) {
        $params[] = '{' . implode(',', $ids) . '}';
        $or[] = 'q.id = ANY($' . count($params) . '::int[])';
    }
    foreach ($words as $w) {
        $params[] = '%' . $w . '%';
        $or[] = 'q.question_text ILIKE $' . count($params);
    }
    if ($or) $where[] = '(' . implode(' OR ', $or) . ')';
}
if (!$ignoreDate) {
    $add('q.created_at >= ?::date', $dateFrom);
    $add("q.created_at < (?::date + 1)", $dateTo);
}
if (!$isAdmin) $add('q.created_by = ?', $associatenumber);
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

function qd_rows($con, $whereSql, $params, $limit, $offset)
{
    $imgSel = qb_has_col($con, 'test_questions', 'question_image') ? 'q.question_image' : 'NULL';
    $p = $params;
    $p[] = $limit;
    $p[] = $offset;
    $n = count($p);
    $r = pg_query_params($con, "
        SELECT q.id, q.question_text AS t, q.correct_option AS ok, q.created_by AS by, m.fullname AS by_name,
               to_char(q.created_at, 'DD Mon YYYY, HH12:MI am') AS at, q.is_active AS active, q.q_language AS lang,
               c.id AS cat_id, c.name AS cat, $imgSel AS img,
               COALESCE((SELECT json_agg(json_build_object('k', o.option_key, 't', o.option_text) ORDER BY o.option_key) FROM test_options o WHERE o.question_id = q.id), '[]') AS opts
        FROM test_questions q
        LEFT JOIN test_categories c ON c.id = q.category_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = q.created_by
        $whereSql
        ORDER BY q.created_at DESC, q.id DESC
        LIMIT $" . ($n - 1) . " OFFSET $" . $n, $p);
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) {
        $row['id'] = (int) $row['id'];
        $row['cat_id'] = $row['cat_id'] !== null ? (int) $row['cat_id'] : null;
        $row['active'] = $row['active'] === 't';
        $row['opts'] = json_decode($row['opts'], true) ?: [];
        $row['img'] = $row['img'] ? qb_image_url($row['img'], '../', 900, 700) : '';
        $out[] = $row;
    }
    return $out;
}

/* ---------- JSON: next page / history ---------- */
if (($_GET['ajax'] ?? '') === 'list') {
    header('Content-Type: application/json');
    $off = max(0, (int) ($_GET['offset'] ?? 0));
    echo json_encode(['rows' => qd_rows($con, $whereSql, $params, $perLoad, $off)], JSON_UNESCAPED_UNICODE);
    exit;
}
if (($_GET['ajax'] ?? '') === 'history') {
    header('Content-Type: application/json');
    if (!$isAdmin) { echo '[]'; exit; }
    $r = pg_query_params($con, "SELECT change_history FROM test_questions WHERE id = $1", [(int) ($_GET['id'] ?? 0)]);
    $hist = $r && pg_num_rows($r) ? (json_decode((string) pg_fetch_result($r, 0, 0), true) ?: []) : [];
    usort($hist, fn($a, $b) => strtotime($b['change_timestamp'] ?? '') <=> strtotime($a['change_timestamp'] ?? ''));
    echo json_encode($hist, JSON_UNESCAPED_UNICODE);
    exit;
}

$flash = $_SESSION['qd_flash'] ?? null;
unset($_SESSION['qd_flash']);

$cnt = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE q.is_active) AS active FROM test_questions q $whereSql", $params)) ?: ['total' => 0, 'active' => 0];
$total = (int) $cnt['total'];
$first = qd_rows($con, $whereSql, $params, $perLoad, 0);

$categories = pg_fetch_all(pg_query($con, "SELECT id, name FROM test_categories WHERE is_active = true ORDER BY name")) ?: [];
$languages = [];
$lr = pg_query($con, "SELECT DISTINCT q_language FROM test_questions WHERE q_language IS NOT NULL AND q_language <> '' ORDER BY 1");
while ($lr && ($l = pg_fetch_row($lr))) $languages[] = $l[0];

$qsNow = '?' . http_build_query(array_filter([
    'category' => $categoryFilter ?: '', 'status' => $statusFilter, 'language' => $langFilter, 'question_ids' => $idFilter,
    'date_from' => $isAdmin ? $dateFrom : '', 'date_to' => $isAdmin ? $dateTo : '', 'ignore_date' => $ignoreDate ? '1' : '', 'records_per_load' => $perLoad,
], fn($v) => $v !== '' && $v !== null));
$J = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .qd-card { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 12px 14px; margin-bottom: 10px; background: #fff; display: flex; gap: 12px; }
        .qd-card.sel { background: var(--rm-brand-soft); border-color: #cfdcf8; }
        .qd-card.off { opacity: .75; }
        .qd-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: .78rem; color: var(--rm-sub); margin-bottom: 4px; }
        .qd-meta b { color: var(--rm-ink); }
        .qd-text { font-size: .95rem; margin-bottom: 6px; white-space: pre-line; }
        .qd-opts { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 4px 14px; font-size: .86rem; }
        .qd-opts .ok { color: var(--rm-ok); font-weight: 600; }
        .qd-act { display: flex; flex-direction: column; gap: 4px; }
        .qd-tl { border-left: 2px solid var(--rm-line); padding-left: 14px; margin-left: 6px; }
        .qd-tl > div { position: relative; padding-bottom: 14px; }
        .qd-tl > div::before { content: ''; position: absolute; left: -20px; top: 5px; width: 10px; height: 10px; border-radius: 50%; background: var(--rm-brand); }
        .qd-eopt { display: flex; gap: 8px; align-items: center; margin-bottom: 6px; }
        .qd-eopt .k { width: 26px; font-weight: 700; color: var(--rm-sub); }
        .qd-eopt label { font-size: .8rem; white-space: nowrap; margin: 0; cursor: pointer; }
        .qd-img { max-width: 260px; max-height: 170px; border: 1px solid var(--rm-line); border-radius: 8px; margin-bottom: 8px; display: block; background: #fafafa; cursor: zoom-in; }
        /* Picture placeholder with a loader (slow connections) */
        .img-ph { position: relative; display: inline-block; vertical-align: top; max-width: 100%; }
        .img-ph.loading, .img-ph.failed { min-width: 220px; min-height: 140px; background: #f3f5f8; border-radius: 8px; }
        .img-ph.loading img, .img-ph.failed img { opacity: 0; }
        .img-ph.loading::after { content: ''; position: absolute; top: 50%; left: 50%; width: 30px; height: 30px; margin: -24px 0 0 -15px; border: 3px solid #d5dbe4; border-top-color: #2f6fed; border-radius: 50%; animation: imgph-spin .8s linear infinite; }
        .img-ph.loading::before { content: 'Loading picture…'; position: absolute; left: 0; right: 0; top: 50%; margin-top: 14px; text-align: center; font-size: .8rem; color: #6b7280; }
        .img-ph.failed::before { content: 'The picture did not load. Tap here to try again.'; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; text-align: center; padding: 10px; font-size: .82rem; color: #9a3412; cursor: pointer; }
        @keyframes imgph-spin { to { transform: rotate(360deg); } }
        .zoom-spin { position: absolute; top: 50%; left: 50%; width: 40px; height: 40px; margin: -20px 0 0 -20px; border: 4px solid rgba(255, 255, 255, .25); border-top-color: #fff; border-radius: 50%; animation: imgph-spin .8s linear infinite; display: none; }
        .img-zoom.busy .zoom-spin { display: block; }
        .img-zoom.busy img { visibility: hidden; }
        .img-zoom { position: fixed; inset: 0; z-index: 3000; background: rgba(15, 20, 30, .88); display: none; align-items: center; justify-content: center; padding: 24px; }
        .img-zoom.open { display: flex; }
        .img-zoom img { max-width: 100%; max-height: 100%; background: #fff; border-radius: 6px; cursor: zoom-out; }
        .img-zoom button { position: absolute; top: 14px; right: 18px; border: 0; background: rgba(255, 255, 255, .15); color: #fff; font-size: 1.6rem; line-height: 1; width: 44px; height: 44px; border-radius: 50%; }
        #eImgNow img { max-width: 200px; max-height: 140px; border: 1px solid var(--rm-line); border-radius: 8px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($flash): ?>
                <div class="alert alert-<?php echo $h($flash[0]); ?> alert-dismissible"><?php echo $h($flash[1]); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat hl"><i class="bi bi-question-circle"></i><div class="k">Questions found</div><div class="v"><?php echo $total; ?></div><div class="n"><?php echo $ignoreDate ? 'Any date' : ($dateFrom === $dateTo ? ($dateFrom === $today ? 'Added today' : 'On ' . date('d M Y', strtotime($dateFrom))) : date('d M', strtotime($dateFrom)) . ' – ' . date('d M Y', strtotime($dateTo))); ?></div></div>
                <div class="rm-stat"><i class="bi bi-check-circle"></i><div class="k">Active</div><div class="v"><?php echo (int) $cnt['active']; ?></div><div class="n">Can appear in exams</div></div>
                <div class="rm-stat"><i class="bi bi-slash-circle"></i><div class="k">Inactive</div><div class="v"><?php echo $total - (int) $cnt['active']; ?></div><div class="n">Kept but not used</div></div>
                <div class="rm-stat"><i class="bi bi-plus-circle"></i><div class="k">Add more</div><div class="v" style="font-size:1rem;margin-top:8px"><a href="add_question.php">Add questions</a></div><div class="n"><?php echo $isAdmin ? 'You see everyone\'s questions' : 'You see the questions you added today'; ?></div></div>
            </div>

            <div class="card">
                <div class="card-body">
                    <h5 class="card-title">Find questions</h5>
                    <form method="GET" class="row g-2 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small mb-0" for="question_ids">IDs or words</label>
                            <input type="search" id="question_ids" name="question_ids" class="form-control form-control-sm" value="<?php echo $h($idFilter); ?>" placeholder="e.g. 12, 15 or algebra, river">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-0" for="category">Category</label>
                            <select id="category" name="category" class="form-select form-select-sm">
                                <option value="">All categories</option>
                                <?php foreach ($categories as $c): ?><option value="<?php echo (int) $c['id']; ?>" <?php echo $categoryFilter === (int) $c['id'] ? 'selected' : ''; ?>><?php echo $h($c['name']); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small mb-0" for="status">Status</label>
                            <select id="status" name="status" class="form-select form-select-sm">
                                <option value="">Any</option>
                                <option value="t" <?php echo $statusFilter === 't' ? 'selected' : ''; ?>>Active</option>
                                <option value="f" <?php echo $statusFilter === 'f' ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label small mb-0" for="language">Language</label>
                            <select id="language" name="language" class="form-select form-select-sm">
                                <option value="">Any</option>
                                <?php foreach ($languages as $l): ?><option <?php echo $langFilter === $l ? 'selected' : ''; ?>><?php echo $h($l); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-1">
                            <label class="form-label small mb-0" for="records_per_load">Show</label>
                            <select id="records_per_load" name="records_per_load" class="form-select form-select-sm">
                                <?php foreach ([10, 20, 50, 100] as $n): ?><option <?php echo $perLoad === $n ? 'selected' : ''; ?>><?php echo $n; ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($isAdmin): ?>
                            <div class="col-6 col-md-2">
                                <label class="form-label small mb-0" for="date_from">Added from</label>
                                <input type="date" id="date_from" name="date_from" class="form-control form-control-sm" value="<?php echo $h($dateFrom); ?>" <?php echo $ignoreDate ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label small mb-0" for="date_to">to</label>
                                <input type="date" id="date_to" name="date_to" class="form-control form-control-sm" value="<?php echo $h($dateTo); ?>" <?php echo $ignoreDate ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-md-2">
                                <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="ignore_date" name="ignore_date" value="1" <?php echo $ignoreDate ? 'checked' : ''; ?>><label class="form-check-label small" for="ignore_date">Any date</label></div>
                            </div>
                        <?php endif; ?>
                        <div class="col-md-auto ms-auto d-flex gap-2">
                            <a class="btn btn-sm btn-light" href="question_dashboard.php">Reset</a>
                            <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i> Search</button>
                        </div>
                    </form>
                </div>
            </div>

            <?php if ($isAdmin): ?>
                <div class="d-flex flex-wrap gap-2 align-items-center p-2 rounded mb-2" style="background:var(--rm-brand-soft)" id="selBar" hidden>
                    <b><span id="selN">0</span> selected</b>
                    <button class="btn btn-sm btn-primary" id="statusBtn"><i class="bi bi-toggle-on"></i> Change status</button>
                    <button class="btn btn-sm btn-link" id="selAllShown">Select all shown</button>
                    <button class="btn btn-sm btn-link ms-auto" id="clearSel">Clear selection</button>
                </div>
            <?php endif; ?>

            <div id="list"></div>
            <div class="rm-empty" id="empty" <?php echo $first ? 'hidden' : ''; ?>><i class="bi bi-inbox"></i><?php echo $isAdmin ? 'No questions match these filters.' : 'You have not added any questions today that match.'; ?></div>
            <div class="d-flex justify-content-between align-items-center my-3">
                <span class="small text-muted" id="shown"></span>
                <button class="btn btn-light" id="moreBtn" hidden>Show <?php echo $perLoad; ?> more</button>
            </div>
        </section>
    </main>

    <!-- Edit -->
    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form method="POST" class="modal-content" id="editForm" enctype="multipart/form-data">
                <input type="hidden" name="edit_question" value="1">
                <input type="hidden" name="back" value="<?php echo $h($qsNow); ?>">
                <input type="hidden" name="id" id="eId">
                <div class="modal-header"><h5 class="modal-title">Edit question <span id="eNo"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label class="form-label" for="eText">Question</label>
                    <textarea class="form-control" id="eText" name="question_text" rows="3" required></textarea>
                    <label class="form-label mt-3" for="eCat">Category</label>
                    <select id="eCat" name="category" class="form-select" required>
                        <?php foreach ($categories as $c): ?><option value="<?php echo (int) $c['id']; ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($hasImageCol): ?>
                        <label class="form-label mt-3">Picture <span class="text-muted small">(optional)</span></label>
                        <div id="eImgNow" class="d-flex gap-3 align-items-start mb-2"></div>
                        <input type="file" class="form-control form-control-sm" name="question_image" id="eImg" accept="image/jpeg,image/png,image/webp,image/gif">
                        <div class="form-text">Choose a file to add or replace the picture (up to 5 MB).</div>
                    <?php endif; ?>
                    <label class="form-label mt-3">Options <span class="text-muted small">(tick the right answer)</span></label>
                    <div id="eOpts"></div>
                    <p class="small text-muted mb-0">Saving records the change in the question's history.</p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>

    <!-- History -->
    <div class="modal fade" id="historyModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">History <span id="hNo"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body" id="hBody"></div>
            </div>
        </div>
    </div>

    <!-- Status -->
    <div class="modal fade" id="statusModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content" id="statusForm">
                <input type="hidden" name="selected_ids" id="sIds">
                <input type="hidden" name="back" value="<?php echo $h($qsNow); ?>">
                <div class="modal-header"><h5 class="modal-title">Change status of <span id="sN">0</span> question(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label class="form-label" for="sStatus">New status</label>
                    <select id="sStatus" name="status" class="form-select" required>
                        <option value="">Choose</option>
                        <option value="active">Active: can appear in exams</option>
                        <option value="inactive">Inactive: not used in exams</option>
                    </select>
                    <label class="form-label mt-3" for="sRemarks">Reason</label>
                    <textarea class="form-control" id="sRemarks" name="remarks" rows="3" required placeholder="Why the change? It is kept in each question's history."></textarea>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>

    <!-- Enlarged picture -->
    <div class="img-zoom" id="imgZoom"><button type="button" aria-label="Close">&times;</button><div class="zoom-spin" aria-hidden="true"></div><img alt="Enlarged question picture"></div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            // Show a loader on each picture until it has loaded; offer a retry if it fails
            window.imgPh = function(root) {
                (root || document).querySelectorAll('.img-ph > img:not([data-ph])').forEach(img => {
                    img.dataset.ph = '1';
                    const ph = img.parentElement;
                    const done = () => ph.classList.remove('loading', 'failed');
                    const fail = () => { ph.classList.remove('loading'); ph.classList.add('failed'); };
                    img.addEventListener('load', done);
                    img.addEventListener('error', fail);
                    if (img.complete) { img.naturalWidth ? done() : fail(); } else ph.classList.add('loading');
                });
            };
            window.imgPhRetry = function(ph) {
                const img = ph.querySelector('img');
                const base = img.getAttribute('src').replace(/[?&]r=\d+$/, '');
                ph.classList.remove('failed');
                ph.classList.add('loading');
                img.src = base + (base.includes('?') ? '&' : '?') + 'r=' + Date.now();
            };
            imgPh();

            const IS_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
            const ME = <?php echo json_encode((string) $associatenumber, $J); ?>;
            const TOTAL = <?php echo $total; ?>;
            const PER = <?php echo $perLoad; ?>;
            const QS = <?php echo json_encode($qsNow, $J); ?>;
            const rows = <?php echo json_encode($first, $J); ?>;
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const sel = new Set();
            const byId = {};

            function card(q) {
                byId[q.id] = q;
                const canEdit = IS_ADMIN || q.by === ME;
                const opts = q.opts.map(o => `<div class="${o.k === q.ok ? 'ok' : ''}">${esc(o.k)}. ${esc(o.t)}${o.k === q.ok ? ' <i class="bi bi-check-lg"></i>' : ''}</div>`).join('') || '<span class="text-muted">No options</span>';
                return `<div class="qd-card ${q.active ? '' : 'off'} ${sel.has(q.id) ? 'sel' : ''}" data-id="${q.id}">
                    ${IS_ADMIN ? `<div><input type="checkbox" class="form-check-input" data-sel ${sel.has(q.id) ? 'checked' : ''} aria-label="Select question ${q.id}"></div>` : ''}
                    <div class="flex-grow-1 min-w-0">
                        <div class="qd-meta"><b>#${q.id}</b><span>·</span><span>${esc(q.cat || 'No category')}</span>${q.lang ? `<span>·</span><span>${esc(q.lang)}</span>` : ''}
                            <span class="rm-pill ${q.active ? 'ok' : 'muted'}">${q.active ? 'Active' : 'Inactive'}</span>
                            <span class="ms-auto">Last saved ${esc(q.at)} by ${esc(q.by_name ? q.by_name + ' (' + q.by + ')' : q.by)}</span></div>
                        <div class="qd-text">${esc(q.t)}</div>
                        ${q.img ? `<div class="mb-2"><span class="img-ph"><img class="qd-img mb-0" src="${esc(q.img)}" data-full="${esc(q.img.replace('w=900&h=700', 'w=1600&h=1600'))}" alt="Question picture" title="Click to enlarge" loading="lazy"></span></div>` : ''}
                        <div class="qd-opts">${opts}</div>
                    </div>
                    <div class="qd-act">
                        ${canEdit ? `<button class="btn btn-sm btn-light" data-edit title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                        ${IS_ADMIN ? `<button class="btn btn-sm btn-light" data-hist title="History"><i class="bi bi-clock-history"></i></button>` : ''}
                    </div></div>`;
            }
            function add(list) {
                $('list').insertAdjacentHTML('beforeend', list.map(card).join(''));
                imgPh($('list'));
                const shown = Object.keys(byId).length;
                $('shown').textContent = shown ? `Showing ${shown} of ${TOTAL}` : '';
                $('moreBtn').hidden = shown >= TOTAL;
            }
            function syncSel() {
                if (!IS_ADMIN) return;
                $('selN').textContent = sel.size;
                $('selBar').hidden = sel.size === 0;
            }
            add(rows);

            $('moreBtn').addEventListener('click', async () => {
                const b = $('moreBtn');
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Loading…';
                try {
                    const r = await fetch('question_dashboard.php' + (QS.length > 1 ? QS + '&' : '?') + 'ajax=list&offset=' + Object.keys(byId).length);
                    const out = await r.json();
                    add(out.rows || []);
                    if (!out.rows || !out.rows.length) b.hidden = true;
                } catch (e) { alert('Could not load more. Please try again.'); }
                b.disabled = false;
                b.textContent = 'Show ' + PER + ' more';
            });

            $('list').addEventListener('change', e => {
                if (!e.target.matches('[data-sel]')) return;
                const c = e.target.closest('.qd-card'), id = +c.dataset.id;
                e.target.checked ? sel.add(id) : sel.delete(id);
                c.classList.toggle('sel', e.target.checked);
                syncSel();
            });
            if (IS_ADMIN) {
                $('selAllShown').addEventListener('click', () => { document.querySelectorAll('#list [data-sel]').forEach(cb => { cb.checked = true; sel.add(+cb.closest('.qd-card').dataset.id); cb.closest('.qd-card').classList.add('sel'); }); syncSel(); });
                $('clearSel').addEventListener('click', () => { sel.clear(); document.querySelectorAll('#list [data-sel]').forEach(cb => { cb.checked = false; cb.closest('.qd-card').classList.remove('sel'); }); syncSel(); });
                $('statusBtn').addEventListener('click', () => {
                    $('statusForm').reset();
                    $('sIds').value = [...sel].join(',');
                    $('sN').textContent = sel.size;
                    bootstrap.Modal.getOrCreateInstance($('statusModal')).show();
                });
                $('statusForm').addEventListener('submit', e => { if (!confirm(`Change the status of ${sel.size} question(s)?`)) e.preventDefault(); });
            }

            // Pictures open enlarged on this page; click anywhere or press Esc to close
            const zoom = $('imgZoom');
            const closeZoom = () => { zoom.classList.remove('open', 'busy'); zoom.querySelector('img').removeAttribute('src'); };
            zoom.querySelector('img').addEventListener('load', () => zoom.classList.remove('busy'));
            zoom.querySelector('img').addEventListener('error', () => zoom.classList.remove('busy'));
            zoom.addEventListener('click', closeZoom);
            document.addEventListener('keydown', e => { if (e.key === 'Escape' && zoom.classList.contains('open')) closeZoom(); });

            $('list').addEventListener('click', async e => {
                const failed = e.target.closest('.img-ph.failed');
                if (failed) { imgPhRetry(failed); return; }
                const pic = e.target.closest('.qd-img');
                if (pic) {
                    const big = zoom.querySelector('img');
                    zoom.classList.add('busy');
                    big.src = pic.dataset.full || pic.src;
                    if (big.complete && big.naturalWidth) zoom.classList.remove('busy');
                    zoom.classList.add('open');
                    return;
                }
                const c = e.target.closest('.qd-card');
                if (!c) return;
                const q = byId[c.dataset.id];
                if (e.target.closest('[data-edit]')) {
                    $('eId').value = q.id;
                    $('eNo').textContent = '#' + q.id;
                    $('eText').value = q.t;
                    if (q.cat_id) $('eCat').value = q.cat_id;
                    if ($('eImgNow')) {
                        $('eImg').value = '';
                        $('eImgNow').innerHTML = q.img ? `<img src="${esc(q.img)}" alt=""><label class="small"><input type="checkbox" class="form-check-input" name="remove_image" value="1"> Remove this picture</label>` : '<span class="small text-muted">No picture</span>';
                    }
                    $('eOpts').innerHTML = q.opts.map(o => `<div class="qd-eopt"><span class="k">${esc(o.k)}</span>
                        <input type="text" class="form-control form-control-sm" name="options[${esc(o.k)}]" value="${esc(o.t)}" required>
                        <label><input type="radio" class="form-check-input" name="correct_option" value="${esc(o.k)}" ${o.k === q.ok ? 'checked' : ''} required> Right</label></div>`).join('');
                    bootstrap.Modal.getOrCreateInstance($('editModal')).show();
                }
                if (e.target.closest('[data-hist]')) {
                    $('hNo').textContent = '#' + q.id;
                    $('hBody').innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></div>';
                    bootstrap.Modal.getOrCreateInstance($('historyModal')).show();
                    try {
                        const list = await (await fetch('question_dashboard.php?ajax=history&id=' + q.id)).json();
                        $('hBody').innerHTML = list.length ? '<div class="qd-tl">' + list.map(h => `<div>
                            <b>${esc(String(h.change_type || '').replace('_', ' '))}</b>
                            <div class="small text-muted">${esc(h.changed_by)} · ${esc(h.change_timestamp ? new Date(String(h.change_timestamp).replace(' ', 'T')).toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : '')}</div>
                            ${h.notes ? `<div class="small">${esc(h.notes)}</div>` : ''}
                            ${h.change_type === 'status_change' ? `<div class="small">From <span class="text-danger">${esc(h.old_value)}</span> to <span class="text-success">${esc(h.new_value)}</span></div>` : ''}</div>`).join('') + '</div>' :
                            '<div class="rm-empty py-3">No changes recorded for this question.</div>';
                    } catch (err) { $('hBody').innerHTML = '<div class="alert alert-danger small">Could not load the history.</div>'; }
                }
            });

            const ign = $('ignore_date');
            if (ign) ign.addEventListener('change', () => { $('date_from').disabled = $('date_to').disabled = ign.checked; });
        })();
    </script>
</body>

</html>
