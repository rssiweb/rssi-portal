<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/report_card.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Class Teachers: who is the class teacher of a class at a centre, for which dates.
 * One entry = centre + class + group (or all groups) + teacher + from/to dates.
 * For a report period (e.g. the Holistic Progress Card's session), the entries whose dates overlap the
 * period are considered and the one with the latest start date wins (see rc_class_teacher()).
 * Admins and Offline Managers can add, edit and remove entries; others with page access can only view.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$canEdit = ($role === 'Admin' || $role === 'Offline Manager');
$today = date('Y-m-d');
$fmt = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';

$tableOk = (bool) @pg_query($con, "SELECT 1 FROM class_teachers LIMIT 0");

/* ------------------------------------------------------------ lists */
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$locName = array_column($locations, 'name', 'id');
$classes = pg_fetch_all(pg_query($con, "SELECT value, class_name FROM school_classes WHERE COALESCE(value, '') <> '' ORDER BY id")) ?: [];
$className = [];
foreach ($classes as $c) $className[$c['value']] ??= $c['class_name'] ?: $c['value'];
$catSql = "SELECT DISTINCT category FROM rssimyprofile_student WHERE filterstatus = 'Active' AND COALESCE(category, '') <> ''"
    . ($tableOk ? " UNION SELECT DISTINCT category FROM class_teachers WHERE category IS NOT NULL" : '') . " ORDER BY 1";
$categories = pg_fetch_all_columns(pg_query($con, $catSql)) ?: [];
$teachers = pg_fetch_all(pg_query($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus = 'Active' ORDER BY fullname")) ?: [];
$teacherName = array_column($teachers, 'fullname', 'associatenumber');

function ct_back(string $msg, bool $ok = true): void
{
    $_SESSION['ct_flash'] = [$ok, $msg];
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: class_teachers.php' . ($qs ? '?' . $qs : ''));
    exit;
}
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));

/* ------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) ct_back('Only Admins and Offline Managers can change class teachers.', false);
    if (!$tableOk) ct_back('The class_teachers table is missing. Run migrations/class_teachers.sql first.', false);
    $p = fn($k) => trim((string) ($_POST[$k] ?? ''));
    $action = $p('action');

    if ($action === 'remove') {
        $r = pg_query_params($con, "UPDATE class_teachers SET is_active = false, updated_by = $1, updated_at = now() WHERE id = $2 AND is_active",
            [$associatenumber, (int) $p('id')]);
        ct_back($r && pg_affected_rows($r) ? 'Entry removed.' : 'Could not remove the entry.', $r && pg_affected_rows($r));
    }

    if ($action === 'save') {
        $id = (int) $p('id');
        $loc = $p('location_id');
        $classList = array_values(array_unique(array_filter(array_map('trim', (array) ($_POST['class'] ?? [])), 'strlen')));
        $cat = $p('category');
        $from = $p('valid_from');
        $to = $p('valid_to');
        // teacher comes from the search box as the associate number; also accept "Name (ID)" or "Name - ID"
        $tid = $p('teacher');
        if (preg_match('/(?:\(([^()]+)\)|\s-\s(\S+))\s*$/', $tid, $m)) $tid = trim($m[1] !== '' ? $m[1] : $m[2]);

        if (!isset($locName[$loc])) ct_back('Choose a centre.', false);
        if (!$classList) ct_back('Choose at least one class.', false);
        foreach ($classList as $c) if (!isset($className[$c])) ct_back('Choose classes from the list.', false);
        if ($id > 0 && count($classList) !== 1) ct_back('When editing, choose one class. Use “Add class teacher” for more classes.', false);
        if ($cat !== '' && !in_array($cat, $categories, true)) ct_back('Choose a group from the list.', false);
        if (!isset($teacherName[$tid])) ct_back('Choose the teacher from the list (active associates only).', false);
        if (!$validDate($from)) ct_back('Enter the start date.', false);
        if ($to !== '' && !$validDate($to)) ct_back('The end date is not valid.', false);
        if ($to !== '' && $to < $from) ct_back('The end date cannot be before the start date.', false);

        $remarks = $p('remarks') === '' ? null : mb_substr($p('remarks'), 0, 500);
        $catV = $cat === '' ? null : $cat;
        $toV = $to === '' ? null : $to;
        pg_query($con, 'BEGIN');
        $savedIds = [];
        foreach ($classList as $class) {
            $vals = [(int) $loc, $class, $catV, $tid, $from, $toV, $remarks, $associatenumber];
            if ($id > 0) {
                $vals[] = $id;
                $r = pg_query_params($con, "UPDATE class_teachers SET location_id = $1, class = $2, category = $3, teacher_id = $4, valid_from = $5,
                    valid_to = $6, remarks = $7, updated_by = $8, updated_at = now() WHERE id = $9 AND is_active RETURNING id", $vals);
            } else {
                $r = pg_query_params($con, "INSERT INTO class_teachers (location_id, class, category, teacher_id, valid_from, valid_to, remarks, created_by)
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8) RETURNING id", $vals);
            }
            if (!$r || !pg_num_rows($r)) {
                error_log('class_teachers save failed: ' . pg_last_error($con));
                pg_query($con, 'ROLLBACK');
                ct_back('Could not save. Nothing was changed. Please try again.', false);
            }
            $savedIds[$class] = (int) pg_fetch_result($r, 0, 0);
        }
        pg_query($con, 'COMMIT');

        // tell them where this overlaps another entry for the same class (the later start date wins there)
        $notes = [];
        foreach ($savedIds as $class => $newId) {
            $o = pg_query_params($con, "SELECT ct.teacher_id, ct.valid_from FROM class_teachers ct
                WHERE ct.is_active AND ct.id <> $1 AND ct.location_id = $2 AND ct.class = $3
                  AND (ct.category IS NULL OR $4::text IS NULL OR ct.category = $4)
                  AND ct.valid_from <= COALESCE($6::date, 'infinity') AND COALESCE(ct.valid_to, 'infinity') >= $5::date
                ORDER BY ct.valid_from", [$newId, (int) $loc, $class, $catV, $from, $toV]);
            $names = [];
            while ($o && ($x = pg_fetch_assoc($o))) $names[] = ($teacherName[$x['teacher_id']] ?? $x['teacher_id']) . ' (from ' . $fmt($x['valid_from']) . ')';
            if ($names) $notes[] = $className[$class] . ': ' . implode(', ', $names);
        }
        $n = count($savedIds);
        $msg = $id > 0 ? 'Entry updated.' : ($n === 1 ? 'Class teacher added.' : $teacherName[$tid] . ' added as class teacher of ' . $n . ' classes.');
        if ($notes) $msg .= ' The dates overlap with ' . implode('; ', $notes) . '. Where dates overlap, the entry with the later start date is used.';
        ct_back($msg);
    }
    ct_back('Unknown action.', false);
}

$flash = $_SESSION['ct_flash'] ?? null;
unset($_SESSION['ct_flash']);

/* ------------------------------------------------------------ filters + list */
$fLoc = (string) ($_GET['location'] ?? '');
$fClass = (string) ($_GET['class'] ?? '');
$fStatus = in_array($_GET['status'] ?? '', ['current', 'upcoming', 'ended', 'all'], true) ? $_GET['status'] : 'active';
$fSearch = trim((string) ($_GET['q'] ?? ''));

$rows = [];
if ($tableOk) {
    $w = ['ct.is_active'];
    $a = [];
    if ($fLoc !== '') { $a[] = $fLoc; $w[] = 'ct.location_id::text = $' . count($a); }
    if ($fClass !== '') { $a[] = $fClass; $w[] = 'ct.class = $' . count($a); }
    if ($fSearch !== '') { $a[] = '%' . $fSearch . '%'; $w[] = '(m.fullname ILIKE $' . count($a) . ' OR ct.teacher_id ILIKE $' . count($a) . ')'; }
    $r = pg_query_params($con, "SELECT ct.*, m.fullname, u.fullname AS by_name
        FROM class_teachers ct
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = ct.teacher_id
        LEFT JOIN rssimyaccount_members u ON u.associatenumber = COALESCE(ct.updated_by, ct.created_by)
        WHERE " . implode(' AND ', $w) . " ORDER BY ct.location_id, ct.class, ct.category NULLS FIRST, ct.valid_from DESC, ct.id DESC", $a);
    $rows = $r ? (pg_fetch_all($r) ?: []) : [];
}

// status of each entry + whether a later entry for the same class takes over part of its dates
// (compared with every active entry, not only the filtered ones)
$all = $tableOk ? (pg_fetch_all(pg_query($con, "SELECT id, location_id, class, category, teacher_id, valid_from, valid_to FROM class_teachers WHERE is_active")) ?: []) : [];
foreach ($rows as &$x) {
    $x['status'] = $x['valid_from'] > $today ? 'upcoming' : (($x['valid_to'] && $x['valid_to'] < $today) ? 'ended' : 'current');
    $x['replaced'] = null;
    foreach ($all as $y) {
        if ($y['id'] === $x['id'] || $y['location_id'] !== $x['location_id'] || $y['class'] !== $x['class']) continue;
        if ($y['category'] !== null && $x['category'] !== null && $y['category'] !== $x['category']) continue;
        if ($x['category'] === null && $y['category'] !== null) continue; // a group-specific entry only affects that group
        $later = $y['valid_from'] > $x['valid_from'] || ($y['valid_from'] === $x['valid_from'] && ($y['category'] !== null) > ($x['category'] !== null)) || ($y['valid_from'] === $x['valid_from'] && $y['category'] === $x['category'] && (int) $y['id'] > (int) $x['id']);
        $overlap = $y['valid_from'] <= ($x['valid_to'] ?: '9999-12-31') && ($y['valid_to'] ?: '9999-12-31') >= $x['valid_from'];
        if ($later && $overlap && (!$x['replaced'] || $y['valid_from'] < $x['replaced']['valid_from'])) $x['replaced'] = $y;
    }
    // already taken over by a later entry (for all groups it covered) = no longer current
    if ($x['status'] === 'current' && $x['replaced'] && $x['replaced']['valid_from'] <= $today && ($x['replaced']['category'] === $x['category'])) $x['status'] = 'ended';
}
unset($x);
$counts = ['current' => 0, 'upcoming' => 0, 'ended' => 0];
foreach ($rows as $x) $counts[$x['status']]++;
$rows = array_values(array_filter($rows, fn($x) => match ($fStatus) {
    'active' => $x['status'] !== 'ended', 'all' => true, default => $x['status'] === $fStatus,
}));
$classesCovered = count(array_unique(array_map(fn($x) => $x['location_id'] . '|' . $x['class'], array_filter($all, fn($x) => $x['valid_from'] <= $today && (!$x['valid_to'] || $x['valid_to'] >= $today)))));

/* ------------------------------------------------------------ "who is the class teacher?" check */
$chk = ['location' => (string) ($_GET['c_loc'] ?? ''), 'class' => (string) ($_GET['c_class'] ?? ''), 'category' => (string) ($_GET['c_cat'] ?? ''),
    'from' => (string) ($_GET['c_from'] ?? ''), 'to' => (string) ($_GET['c_to'] ?? '')];
$chkResult = null;
if ($chk['location'] !== '' && $chk['class'] !== '' && $tableOk) {
    $cf = $validDate($chk['from']) ? $chk['from'] : $today;
    $ctt = $validDate($chk['to']) && $chk['to'] >= $cf ? $chk['to'] : $cf;
    $chk['from'] = $cf;
    $chk['to'] = $ctt;
    $chkResult = rc_class_teacher($con, $chk['location'], $chk['class'], $chk['category'], $cf, $ctt);
}
$curStart = (int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1;
$keep = fn(array $extra = []) => http_build_query(array_filter(array_merge(['location' => $fLoc, 'class' => $fClass, 'status' => $fStatus === 'active' ? '' : $fStatus, 'q' => $fSearch], $extra), fn($v) => $v !== ''));
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <style>
        .ct-grid { display: grid; grid-template-columns: minmax(0, 1fr) 280px; gap: 16px; align-items: start; }
        @media (max-width: 1100px) { .ct-grid { grid-template-columns: 1fr; } }
        .ct-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ct-card > .hd { padding: 12px 16px; border-bottom: 1px solid var(--rm-line); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .ct-card > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .ct-card > .bd { padding: 14px 16px; }
        .ct-bar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; padding: 10px 16px; border-bottom: 1px solid var(--rm-line); }
        .ct-bar .form-select, .ct-bar .form-control { width: auto; }
        .ct-tabs { display: inline-flex; background: #f3f5f8; border-radius: 9px; padding: 3px; }
        .ct-tabs a { padding: 4px 11px; border-radius: 7px; font-size: .82rem; font-weight: 600; color: #5f6368; text-decoration: none; }
        .ct-tabs a.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .ct-table { margin: 0; font-size: .88rem; }
        .ct-table th { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; white-space: nowrap; }
        .ct-table td { vertical-align: middle; }
        .ct-table td:last-child { width: 1%; }
        .ct-table > :not(caption) > * > * { padding: .6rem .5rem; }
        .ct-table tr > :first-child { padding-left: 16px; }
        .ct-table tr > :last-child { padding-right: 12px; }
        .ct-acts { display: inline-flex; gap: 4px; }
        .ct-table tr.ended td { color: #8a94a3; }
        .ct-sub { font-size: .76rem; color: var(--rm-sub); }
        .ct-icon { width: 30px; height: 30px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; }
        .ct-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .ct-icon.del:hover { color: #b42318; background: #fdeeee; }
        .ct-res { margin-top: 12px; border-radius: 10px; padding: 12px 14px; background: var(--rm-brand-soft); }
        .ct-res .n { font-size: 1.05rem; font-weight: 650; color: var(--rm-ink); }
        .ct-res.none { background: #f6f7f9; color: var(--rm-sub); }
        .ct-rule { font-size: .8rem; color: var(--rm-sub); line-height: 1.5; }
        .ct-rule li { margin-bottom: 4px; }
        .ct-modal .form-label { font-size: .82rem; font-weight: 600; margin-bottom: 3px; }
        .ct-modal .form-text { font-size: .74rem; }
        .ct-modal .select2-container { width: 100% !important; }
        .ct-modal .is-invalid + .select2-container .select2-selection { border-color: #dc3545; }
        .ct-modal .select2-selection__choice { background: var(--rm-brand-soft) !important; border-color: #cfdcf8 !important; color: #1d4ab0 !important; }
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
            <?php if (!$tableOk): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> The <code>class_teachers</code> table is missing. Run <code>migrations/class_teachers.sql</code> first.</div><?php endif; ?>
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><i class="bi <?= $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat hl"><i class="bi bi-easel"></i><div class="k">Classes with a teacher today</div><div class="v"><?= $classesCovered ?></div></div>
                <div class="rm-stat"><i class="bi bi-person-check"></i><div class="k">Current</div><div class="v"><?= $counts['current'] ?></div></div>
                <div class="rm-stat"><i class="bi bi-calendar-plus"></i><div class="k">Upcoming</div><div class="v"><?= $counts['upcoming'] ?></div></div>
                <div class="rm-stat"><i class="bi bi-clock-history"></i><div class="k">Ended</div><div class="v"><?= $counts['ended'] ?></div></div>
            </div>

            <div class="ct-grid">
                <div class="ct-card">
                    <div class="hd">
                        <h2>Class teachers</h2>
                        <span class="ct-sub"><?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?></span>
                        <?php if ($canEdit && $tableOk): ?><button type="button" class="btn btn-primary btn-sm ms-auto js-add"><i class="bi bi-plus-lg"></i> Add class teacher</button><?php endif; ?>
                    </div>
                    <form method="get" class="ct-bar">
                        <select name="location" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Centre">
                            <option value="">All centres</option>
                            <?php foreach ($locations as $l): ?><option value="<?= $h($l['id']) ?>" <?= $fLoc === (string) $l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?>
                        </select>
                        <select name="class" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Class">
                            <option value="">All classes</option>
                            <?php foreach ($className as $v => $n): ?><option value="<?= $h($v) ?>" <?= $fClass === (string) $v ? 'selected' : '' ?>><?= $h($n) ?></option><?php endforeach; ?>
                        </select>
                        <input type="search" name="q" class="form-control form-control-sm" style="min-width:180px" placeholder="Teacher name or ID" value="<?= $h($fSearch) ?>">
                        <?php if ($fStatus !== 'active'): ?><input type="hidden" name="status" value="<?= $h($fStatus) ?>"><?php endif; ?>
                        <button class="btn btn-light btn-sm"><i class="bi bi-search"></i></button>
                        <span class="ct-tabs ms-auto">
                            <?php foreach (['active' => 'Current & upcoming', 'ended' => 'Ended', 'all' => 'All'] as $k => $lbl): ?>
                                <a href="?<?= $h($keep(['status' => $k === 'active' ? '' : $k])) ?>" class="<?= $fStatus === $k ? 'on' : '' ?>"><?= $lbl ?></a>
                            <?php endforeach; ?>
                        </span>
                    </form>
                    <?php if (!$rows): ?>
                        <div class="rm-empty py-5"><i class="bi bi-person-video3"></i><div>No class teachers here yet.</div><?php if ($canEdit && $tableOk): ?><div class="ct-sub">Use “Add class teacher” to set one.</div><?php endif; ?></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table ct-table">
                                <thead><tr><th>Class · centre</th><th>Group</th><th>Class teacher</th><th>Dates</th><th>Status</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
                                <tbody>
                                    <?php foreach ($rows as $x): ?>
                                        <tr class="<?= $x['status'] === 'ended' ? 'ended' : '' ?>">
                                            <td class="text-nowrap"><b><?= $h($className[$x['class']] ?? $x['class']) ?></b><div class="ct-sub"><?= $h($locName[$x['location_id']] ?? $x['location_id']) ?></div></td>
                                            <td class="text-nowrap"><?= $x['category'] !== null ? $h($x['category']) : '<span class="ct-sub">All groups</span>' ?></td>
                                            <td title="Updated <?= $fmt(substr((string) ($x['updated_at'] ?: $x['created_at']), 0, 10)) ?> by <?= $h($x['by_name'] ?: ($x['updated_by'] ?: $x['created_by'])) ?>"><b class="text-nowrap"><?= $h($x['fullname'] ?: $x['teacher_id']) ?></b><div class="ct-sub"><?= $h($x['teacher_id']) ?><?= $x['remarks'] ? ' · ' . $h($x['remarks']) : '' ?></div></td>
                                            <td class="text-nowrap"><?= $fmt($x['valid_from']) ?> –<br><?= $x['valid_to'] ? $fmt($x['valid_to']) : '<span class="ct-sub">till further notice</span>' ?></td>
                                            <td>
                                                <?php if ($x['status'] === 'current'): ?><span class="rm-pill ok">Current</span>
                                                <?php elseif ($x['status'] === 'upcoming'): ?><span class="rm-pill info">Upcoming</span>
                                                <?php else: ?><span class="rm-pill muted"><?= $x['replaced'] && $x['replaced']['valid_from'] <= $today ? 'Replaced' : 'Ended' ?></span><?php endif; ?>
                                                <?php if ($x['replaced']): ?><div class="ct-sub mt-1 text-nowrap" title="A later entry for the same class overlaps these dates, so from this date <?= $h($teacherName[$x['replaced']['teacher_id']] ?? $x['replaced']['teacher_id']) ?> is used">Until <?= $fmt(date('Y-m-d', strtotime($x['replaced']['valid_from'] . ' -1 day'))) ?> <i class="bi bi-info-circle"></i></div><?php endif; ?>
                                            </td>
                                            <?php if ($canEdit): ?>
                                                <td class="text-end"><span class="ct-acts">
                                                    <button type="button" class="ct-icon js-edit" title="Edit" aria-label="Edit"
                                                        data-id="<?= (int) $x['id'] ?>" data-location="<?= $h($x['location_id']) ?>" data-class="<?= $h($x['class']) ?>"
                                                        data-category="<?= $h($x['category']) ?>" data-teacher="<?= $h($x['teacher_id']) ?>" data-teacher-text="<?= $h(($teacherName[$x['teacher_id']] ?? $x['teacher_id']) . ' - ' . $x['teacher_id']) ?>"
                                                        data-from="<?= $h($x['valid_from']) ?>" data-to="<?= $h($x['valid_to']) ?>" data-remarks="<?= $h($x['remarks']) ?>"><i class="bi bi-pencil"></i></button>
                                                    <form method="post" class="d-inline" onsubmit="return confirm('Remove this class teacher entry?')">
                                                        <input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
                                                        <button class="ct-icon del" title="Remove" aria-label="Remove"><i class="bi bi-trash3"></i></button>
                                                    </form></span>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="d-flex flex-column gap-3">
                    <div class="ct-card">
                        <div class="hd"><h2><i class="bi bi-search"></i> Who is the class teacher?</h2></div>
                        <form method="get" class="bd">
                            <?php foreach (['location' => $fLoc, 'class' => $fClass, 'status' => $fStatus === 'active' ? '' : $fStatus, 'q' => $fSearch] as $k => $v) if ($v !== '') echo '<input type="hidden" name="' . $k . '" value="' . $h($v) . '">'; ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label small mb-1">Centre</label>
                                    <select name="c_loc" class="form-select form-select-sm" required>
                                        <option value="" disabled <?= $chk['location'] === '' ? 'selected' : '' ?>>Choose</option>
                                        <?php foreach ($locations as $l): ?><option value="<?= $h($l['id']) ?>" <?= $chk['location'] === (string) $l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?>
                                    </select></div>
                                <div class="col-6"><label class="form-label small mb-1">Class</label>
                                    <select name="c_class" class="form-select form-select-sm" required>
                                        <option value="" disabled <?= $chk['class'] === '' ? 'selected' : '' ?>>Choose</option>
                                        <?php foreach ($className as $v => $n): ?><option value="<?= $h($v) ?>" <?= $chk['class'] === (string) $v ? 'selected' : '' ?>><?= $h($n) ?></option><?php endforeach; ?>
                                    </select></div>
                                <div class="col-12"><label class="form-label small mb-1">Group</label>
                                    <select name="c_cat" class="form-select form-select-sm">
                                        <option value="">Any group</option>
                                        <?php foreach ($categories as $c): ?><option value="<?= $h($c) ?>" <?= $chk['category'] === $c ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?>
                                    </select></div>
                                <div class="col-6"><label class="form-label small mb-1">From</label><input type="date" name="c_from" class="form-control form-control-sm" value="<?= $h($chk['from'] ?: $curStart . '-04-01') ?>"></div>
                                <div class="col-6"><label class="form-label small mb-1">To</label><input type="date" name="c_to" class="form-control form-control-sm" value="<?= $h($chk['to'] ?: ($curStart + 1) . '-03-31') ?>"></div>
                            </div>
                            <button class="btn btn-outline-primary btn-sm w-100 mt-2" <?= $tableOk ? '' : 'disabled' ?>>Check</button>
                            <?php if ($chkResult !== null): ?>
                                <?php if ($chkResult['name'] !== ''): ?>
                                    <div class="ct-res"><div class="ct-sub">Class teacher for <?= $fmt($chk['from']) ?> – <?= $fmt($chk['to']) ?></div><div class="n"><?= $h($chkResult['name']) ?></div><div class="ct-sub"><?= $h($chkResult['id']) ?></div></div>
                                <?php else: ?>
                                    <div class="ct-res none">No class teacher is set for these dates. The HPC will use the teacher of the student's latest holistic card.</div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="ct-card">
                        <div class="hd"><h2><i class="bi bi-info-circle"></i> How it is used</h2></div>
                        <div class="bd">
                            <ul class="ct-rule ps-3 mb-0">
                                <li>The Holistic Progress Card (HPC) looks up the student's centre, class and group, and the session's dates (1 April – 31 March).</li>
                                <li>If more than one entry falls in those dates, the one with the <b>latest start date</b> is printed.</li>
                                <li>On the same start date, an entry for the student's group comes before one for all groups.</li>
                                <li>Leave “To” empty if the teacher continues until further notice.</li>
                                <li>If nothing is set, the HPC uses the teacher of the latest holistic card.</li>
                                <?php if (!$canEdit): ?><li>Only Admins and Offline Managers can make changes.</li><?php endif; ?>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php if ($canEdit && $tableOk): ?>
        <div class="modal fade ct-modal" id="ctModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" class="modal-content" id="ctForm">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" id="f_id">
                    <div class="modal-header"><h5 class="modal-title" id="ctTitle">Add class teacher</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label" for="f_loc">Centre</label>
                                <select name="location_id" id="f_loc" class="form-select" required>
                                    <option value="" disabled selected>Choose</option>
                                    <?php foreach ($locations as $l): ?><option value="<?= $h($l['id']) ?>"><?= $h($l['name']) ?></option><?php endforeach; ?>
                                </select></div>
                            <div class="col-12"><label class="form-label" for="f_class" id="f_class_lbl">Classes</label>
                                <select name="class[]" id="f_class" class="form-select" multiple data-placeholder="Choose one or more classes">
                                    <?php foreach ($className as $v => $n): ?><option value="<?= $h($v) ?>"><?= $h($n) ?></option><?php endforeach; ?>
                                </select>
                                <div class="invalid-feedback">Choose at least one class.</div>
                                <div class="form-text" id="f_class_help">Pick several classes to give them the same teacher and dates in one go. Each class is saved as its own entry.</div></div>
                            <div class="col-12"><label class="form-label" for="f_cat">Group</label>
                                <select name="category" id="f_cat" class="form-select">
                                    <option value="">All groups</option>
                                    <?php foreach ($categories as $c): ?><option value="<?= $h($c) ?>"><?= $h($c) ?></option><?php endforeach; ?>
                                </select>
                                <div class="form-text">Choose a group only if this class has a different teacher for that group.</div></div>
                            <div class="col-12"><label class="form-label" for="f_teacher">Class teacher</label>
                                <select name="teacher" id="f_teacher" class="form-select" data-placeholder="Search by name or associate number"></select>
                                <div class="invalid-feedback">Choose a teacher from the list.</div></div>
                            <div class="col-6"><label class="form-label" for="f_from">From</label><input type="date" name="valid_from" id="f_from" class="form-control" required></div>
                            <div class="col-6"><label class="form-label" for="f_to">To <span class="text-muted fw-normal">(optional)</span></label><input type="date" name="valid_to" id="f_to" class="form-control"><div class="form-text">Empty = till further notice</div></div>
                            <div class="col-12"><label class="form-label" for="f_rem">Remarks <span class="text-muted fw-normal">(optional)</span></label><input name="remarks" id="f_rem" class="form-control" maxlength="500"></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($canEdit && $tableOk): ?>
        <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
        <script>
            (() => {
                const f = document.getElementById('ctForm'), $id = id => document.getElementById(id);
                const modal = $('#ctModal'), cls = $('#f_class'), tch = $('#f_teacher');
                const s2 = { theme: 'bootstrap-5', dropdownParent: modal, width: '100%' };
                tch.select2({ ...s2, placeholder: tch.data('placeholder'), allowClear: true, minimumInputLength: 1,
                    ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250,
                        data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results || [] }) } });
                // classes: several when adding, one when editing an entry
                const initClasses = multi => {
                    if (cls.hasClass('select2-hidden-accessible')) cls.select2('destroy');
                    cls.prop('multiple', multi);
                    if (!multi && !cls.find('option[value=""]').length) cls.prepend('<option value=""></option>');
                    if (multi) cls.find('option[value=""]').remove();
                    cls.select2({ ...s2, placeholder: multi ? cls.data('placeholder') : 'Choose a class', closeOnSelect: !multi });
                    $id('f_class_lbl').textContent = multi ? 'Classes' : 'Class';
                    $id('f_class_help').classList.toggle('d-none', !multi);
                };
                const open = (d = {}) => {
                    f.reset();
                    $id('ctTitle').textContent = d.id ? 'Edit class teacher' : 'Add class teacher';
                    $id('f_id').value = d.id || '';
                    $id('f_loc').value = d.location || ''; $id('f_cat').value = d.category || '';
                    initClasses(!d.id);
                    cls.val(d.id ? d.class : []).trigger('change');
                    tch.empty();
                    if (d.teacher) tch.append(new Option(d.teacherText || d.teacher, d.teacher, true, true));
                    tch.trigger('change');
                    [cls, tch].forEach(x => x.removeClass('is-invalid'));
                    $id('f_from').value = d.from || ''; $id('f_to').value = d.to || ''; $id('f_rem').value = d.remarks || '';
                    $id('f_to').min = $id('f_from').value;
                    bootstrap.Modal.getOrCreateInstance('#ctModal').show();
                };
                document.querySelector('.js-add')?.addEventListener('click', () => open());
                document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => open(b.dataset)));
                $id('f_from').addEventListener('change', () => { $id('f_to').min = $id('f_from').value; });
                cls.on('change', () => cls.removeClass('is-invalid'));
                // after picking a class, clear any typed text so the full list shows again
                cls.on('select2:select', () => { cls.next('.select2-container').find('.select2-search__field').val('').trigger('input'); });
                tch.on('change', () => tch.removeClass('is-invalid'));
                f.addEventListener('submit', ev => {
                    const v = cls.val(), noClass = Array.isArray(v) ? !v.length : !v, noTeacher = !tch.val();
                    cls.toggleClass('is-invalid', noClass); tch.toggleClass('is-invalid', noTeacher);
                    if (noClass || noTeacher) { ev.preventDefault(); (noClass ? cls : tch).select2('open'); }
                });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
