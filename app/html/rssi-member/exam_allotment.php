<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Exam allotment: find exams by type / year / subject / class / centre / teacher (or by exam ID) and see who examines them,
 * full marks, dates, paper code and how far marks entry has got.
 * Teachers see only exams they examine. Admins can unlink (disable) exams one by one or in bulk (payment-api.php, eclose),
 * edit them (exam_data_update.php) and delete them with everything attached (exam_create_api.php?action=delete).
 * Admins and Offline Managers can set the paper code (unique within one exam type + year; migrations/exam_paper_code.sql).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = $role === 'Admin';
$canAllTeachers = $role === 'Admin' || $role === 'Offline Manager';
$pcReady = (function () use ($con) {
    $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'exams' AND column_name = 'paper_code'");
    return $r && pg_num_rows($r) > 0;
})();
$pcCanEdit = $pcReady && $canAllTeachers;

$byId = isset($_GET['is_user']);
$g = fn($k) => trim((string)($_GET[$k] ?? ''));
$f = ['exam_id' => $byId ? $g('exam_id') : '', 'exam_type' => $byId ? '' : $g('exam_type'), 'academic_year' => $byId ? '' : $g('academic_year'),
      'subject' => $byId ? '' : $g('subject'), 'class' => $byId ? '' : $g('class'), 'location' => $byId ? '' : $g('location'),
      'teacher_id' => ($byId || !$canAllTeachers) ? '' : $g('teacher_id')];
$filterProvided = ($f['exam_id'] !== '' || $f['exam_type'] !== '' || $f['academic_year'] !== '' || $f['subject'] !== '' || $f['class'] !== '' || $f['location'] !== '');
$searched = $filterProvided;

$results = [];
$failed = false;
if ($filterProvided) {
    $p = []; $w = [];
    $add = function (string $sql, $v) use (&$p, &$w) { $p[] = $v; $w[] = str_replace('?', '$' . count($p), $sql); };   // every "?" in one condition is the same value
    if ($f['exam_id'] !== '') $add('e.exam_id = ?', $f['exam_id']);
    if ($f['exam_type'] !== '') $add('e.exam_type = ?', $f['exam_type']);
    if ($f['academic_year'] !== '') $add('e.academic_year = ?', $f['academic_year']);
    if ($f['subject'] !== '') $add('e.subject = ?', $f['subject']);
    if ($f['class'] !== '') $add('EXISTS (SELECT 1 FROM exam_marks_data emd2 WHERE emd2.exam_id = e.exam_id AND emd2.class = ?)', $f['class']);
    if ($f['location'] !== '') $add('EXISTS (SELECT 1 FROM exam_marks_data emd3 JOIN rssimyprofile_student rps ON emd3.student_id = rps.student_id WHERE emd3.exam_id = e.exam_id AND rps.preferredbranch::text = ?)', $f['location']);
    if (!$canAllTeachers) $add('(e.teacher_id_viva = ? OR e.teacher_id_written = ?)', $associatenumber);   // teachers: only their own
    if ($f['teacher_id'] !== '') $add('(e.teacher_id_viva = ? OR e.teacher_id_written = ?)', $f['teacher_id']);
    $sql = "SELECT e.exam_id, e.exam_type, e.exam_mode, e.academic_year, e.subject, e.full_marks_written, e.full_marks_viva,
                   e.exam_date_written, e.exam_date_viva, e.teacher_id_viva, e.teacher_id_written, e.estatus,
                   " . ($pcReady ? "e.paper_code" : "NULL::text") . " AS paper_code,
                   STRING_AGG(DISTINCT emd.class::text, ', ') AS classes,
                   COUNT(emd.id) AS students, COUNT(emd.written_marks) AS got_w, COUNT(emd.viva_marks) AS got_v,
                   a_viva.fullname AS fullname_viva, a_written.fullname AS fullname_written
            FROM exams e
            LEFT JOIN rssimyaccount_members a_viva ON e.teacher_id_viva = a_viva.associatenumber
            LEFT JOIN rssimyaccount_members a_written ON e.teacher_id_written = a_written.associatenumber
            JOIN exam_marks_data emd ON e.exam_id = emd.exam_id
            WHERE " . implode(' AND ', $w) . "
            GROUP BY e.exam_id, e.exam_type, e.exam_mode, e.academic_year, e.subject, e.full_marks_written, e.full_marks_viva, e.exam_date_written,
                     e.exam_date_viva, e.teacher_id_viva, e.teacher_id_written, e.estatus, a_viva.fullname, a_written.fullname" . ($pcReady ? ", e.paper_code" : "") . "
            ORDER BY e.academic_year DESC, e.exam_type, classes, e.subject";
    $r = @pg_query_params($con, $sql, $p);
    if ($r) $results = pg_fetch_all($r) ?: [];
    else { $failed = true; error_log('[exam_allotment] ' . pg_last_error($con)); }
}

$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$locName = array_column($locations, 'name', 'id');
$classOpts = (function () use ($con) {
    $r = @pg_query($con, "SELECT value, class_name FROM school_classes ORDER BY value");
    if ($r) return array_map(fn($x) => [$x['value'], $x['class_name']], pg_fetch_all($r) ?: []);
    $r = pg_query($con, "SELECT DISTINCT class FROM rssimyprofile_student WHERE class IS NOT NULL AND class <> '' ORDER BY 1");
    return array_map(fn($x) => [$x['class'], $x['class']], pg_fetch_all($r) ?: []);
})();
$subjects = ['Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Art & Craft', 'Sulekh+Imla', 'Project', 'Bengali'];
foreach (pg_fetch_all(@pg_query($con, "SELECT DISTINCT subject FROM exams WHERE subject IS NOT NULL AND subject <> '' ORDER BY 1") ?: null) ?: [] as $x) if (!in_array($x['subject'], $subjects, true)) $subjects[] = $x['subject'];
$ay = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$years = [];
for ($y = $ay + 1; $y >= $ay - 4; $y--) $years[] = $y . '-' . ($y + 1);
$selYear = $f['academic_year'] !== '' ? $f['academic_year'] : ($ay . '-' . ($ay + 1));
$teacherLabel = '';
if ($f['teacher_id'] !== '') {
    $t = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$f['teacher_id']]);
    $teacherLabel = $f['teacher_id'] . (($t && pg_num_rows($t)) ? ' - ' . pg_fetch_result($t, 0, 0) : '');
}
$fmtD = fn($d) => $d ? date('d M Y', strtotime($d)) : '';
$modesOf = fn($m) => array_values(array_filter(['Written', 'Viva'], fn($x) => stripos((string)$m, $x) !== false));
// totals for the summary line
$tot = ['exams' => count($results), 'disabled' => 0, 'done' => 0, 'none' => 0];
foreach ($results as &$row) {
    $ms = $modesOf($row['exam_mode']);
    $need = 0; $got = 0;
    if (in_array('Written', $ms, true) && (float)$row['full_marks_written'] > 0) { $need += (int)$row['students']; $got += (int)$row['got_w']; }
    if (in_array('Viva', $ms, true) && (float)$row['full_marks_viva'] > 0) { $need += (int)$row['students']; $got += (int)$row['got_v']; }
    $row['need'] = $need; $row['got'] = $got;
    $row['state'] = $row['estatus'] === 'disabled' ? 'disabled' : ($need && $got >= $need ? 'done' : ($got ? 'partial' : 'none'));
    if ($row['state'] === 'disabled') $tot['disabled']++; elseif ($row['state'] === 'done') $tot['done']++; elseif ($row['state'] === 'none') $tot['none']++;
}
unset($row);
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <?= ui_css() ?>
    <style>
        .ea-filter { padding: 14px 16px; }
        .ea-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px 14px; }
        @media (max-width: 991px) { .ea-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 575px) { .ea-grid { grid-template-columns: 1fr; } }
        .ea-switch { display: inline-flex; background: #eef1f5; border-radius: 10px; padding: 3px; margin-bottom: 12px; }
        .ea-switch input { display: none; }
        .ea-switch span { display: inline-block; padding: 6px 14px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: var(--rm-sub); cursor: pointer; }
        .ea-switch input:checked + span { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .ea-actions { display: flex; gap: 8px; align-items: end; justify-content: flex-end; }
        .ea-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px 8px; flex-wrap: wrap; }
        .ea-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .ea-head .ui-sub { margin-left: 2px; }
        #eaTable td { vertical-align: top; }
        #eaTable td .meta { font-size: .76rem; color: var(--rm-sub); }
        #eaTable .subj { font-weight: 600; color: #111827; }
        #eaTable .ea-copy { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .78rem; background: #f3f6fb; border: 1px dashed #cdd8ea; color: #2a4a80; padding: 0 6px; border-radius: 4px; cursor: copy; white-space: nowrap; }
        #eaTable tr.off td { color: #9aa3af; }
        .ea-prog { display: block; width: 90px; height: 5px; border-radius: 3px; background: #eef1f5; margin-top: 5px; overflow: hidden; }
        .ea-prog i { display: block; height: 100%; background: #5cb88a; }
        .ea-pc { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; background: #f3f6fb; border-radius: 6px; padding: 2px 6px; }
        .ea-pc:empty { display: none; }
        .ea-icon { border: 0; background: none; color: #94a3b8; padding: 2px 4px; border-radius: 6px; }
        .ea-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .ea-bulk { display: none; align-items: center; gap: 10px; padding: 8px 16px; background: #fff8eb; border-top: 1px solid #f6e3b8; border-bottom: 1px solid #f6e3b8; font-size: .88rem; }
        .ea-bulk.on { display: flex; }
        .dt-container .dt-search input { border-radius: 9px; }
        .dt-container .dt-layout-row { padding: 4px 12px; }
        .select2-container--bootstrap-5 .select2-selection { border-radius: 8px; min-height: 38px; }
        .dropdown-menu .dropdown-item.text-danger:hover { background: #fdeeec; }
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
            <form id="filter_form" method="GET" class="ui-card ea-filter mb-3">
                <div class="ea-switch" role="radiogroup" aria-label="Search by">
                    <label><input type="radio" name="by" value="filters" <?= $byId ? '' : 'checked' ?>><span><i class="bi bi-funnel"></i> Filters</span></label>
                    <label><input type="radio" name="by" value="id" <?= $byId ? 'checked' : '' ?>><span><i class="bi bi-hash"></i> Exam ID</span></label>
                </div>
                <input type="checkbox" name="is_user" id="is_user" value="1" hidden <?= $byId ? 'checked' : '' ?>>
                <div class="ea-grid" data-by="id" <?= $byId ? '' : 'hidden' ?>>
                    <div style="grid-column: span 2"><label class="form-label" for="exam_id">Exam ID</label><input type="text" class="form-control" id="exam_id" name="exam_id" value="<?= $h($g('exam_id')) ?>" placeholder="e.g. 6b348fd068cbb"></div>
                    <div class="ea-actions" style="grid-column: span 2"><button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Search</button></div>
                </div>
                <div class="ea-grid" data-by="filters" <?= $byId ? 'hidden' : '' ?>>
                    <div><label class="form-label" for="exam_type">Exam type <span class="text-danger">*</span></label>
                        <select class="form-select" id="exam_type" name="exam_type"><option value="">Select exam type</option>
                            <?php foreach (['First Term', 'Half Yearly', 'Annual'] as $t): ?><option <?= $f['exam_type'] === $t ? 'selected' : '' ?>><?= $h($t) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="academic_year">Academic year</label>
                        <select class="form-select" id="academic_year" name="academic_year"><?php foreach ($years as $y): ?><option <?= $y === $selYear ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="subject">Subject</label>
                        <select class="form-select" id="subject" name="subject"><option value="">All subjects</option>
                            <?php foreach ($subjects as $s): ?><option <?= $f['subject'] === $s ? 'selected' : '' ?>><?= $h($s) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="class">Class</label>
                        <select class="form-select" id="class" name="class"><option value="">All classes</option>
                            <?php foreach ($classOpts as [$v, $l]): ?><option value="<?= $h($v) ?>" <?= $f['class'] === (string)$v ? 'selected' : '' ?>><?= $h($l) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="location">Centre</label>
                        <select class="form-select" id="location" name="location"><option value="">All centres</option>
                            <?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $f['location'] === (string)$l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                    <?php if ($canAllTeachers): ?>
                        <div><label class="form-label" for="teacher_id">Teacher</label>
                            <select class="form-select" id="teacher_id" name="teacher_id"><?php if ($f['teacher_id'] !== ''): ?><option value="<?= $h($f['teacher_id']) ?>" selected><?= $h($teacherLabel) ?></option><?php endif; ?></select></div>
                    <?php endif; ?>
                    <div class="ea-actions" style="grid-column: <?= $canAllTeachers ? 'span 2' : 'span 3' ?>">
                        <a href="exam_allotment.php" class="btn btn-light" title="Clear filters"><i class="bi bi-arrow-counterclockwise"></i></a>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Search</button>
                    </div>
                </div>
            </form>

            <?php if (!$searched): ?>
                <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-journal-check d-block mb-2" style="font-size:2rem"></i>Choose an exam type (or search by exam ID) to see the exams.</div></div>
            <?php elseif ($failed): ?>
                <div class="alert alert-danger">Couldn't load the exams right now. Please try again.</div>
            <?php elseif (!$results): ?>
                <div class="ui-card"><div class="rm-empty py-5">No exams match these filters<?= $canAllTeachers ? '' : ', or none of them is assigned to you' ?>.</div></div>
            <?php else: ?>
                <div class="rm-stats">
                    <div class="rm-stat hl"><i class="bi bi-journal-text"></i><div class="k">Exams</div><div class="v"><?= $tot['exams'] ?></div><div class="n"><?= array_sum(array_map(fn($r) => (int)$r['students'], $results)) ?> student entries</div></div>
                    <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Marks complete</div><div class="v"><?= $tot['done'] ?></div><div class="n">Every mark entered</div></div>
                    <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">In progress / not started</div><div class="v"><?= $tot['exams'] - $tot['done'] - $tot['disabled'] - $tot['none'] ?> / <?= $tot['none'] ?></div><div class="n">Marks still to enter</div></div>
                    <div class="rm-stat"><i class="bi bi-cloud-slash"></i><div class="k">Unlinked</div><div class="v"><?= $tot['disabled'] ?></div><div class="n">Disabled exams</div></div>
                </div>

                <div class="ui-card mb-4">
                    <div class="ea-head"><h2>Exams</h2><span class="ui-sub">Use Marks to enter marks · unlinked exams open read only.</span></div>
                    <?php if ($isAdmin): ?>
                        <div class="ea-bulk" id="eaBulk"><b><span id="bulk_count">0</span> selected</b>
                            <button type="button" id="bulk_disable_btn" class="btn btn-sm btn-outline-danger"><i class="bi bi-cloud-slash"></i> Unlink selected</button>
                            <button type="button" class="btn btn-sm btn-link" id="eaBulkClear">Clear</button></div>
                    <?php endif; ?>
                    <div class="table-responsive">
                        <table class="ui-t" id="eaTable">
                            <thead><tr>
                                <?php if ($isAdmin): ?><th style="width:30px"><input type="checkbox" class="form-check-input" id="select_all" title="Select all"></th><?php endif; ?>
                                <th>Subject</th><th>Class</th><th>Exam</th><th>Full marks</th><th>Dates</th><th>Examiner</th><th>Marks</th><th></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($results as $row):
                                    $off = $row['state'] === 'disabled'; $ms = $modesOf($row['exam_mode']);
                                    $same = $row['teacher_id_written'] && $row['teacher_id_written'] === $row['teacher_id_viva']; ?>
                                    <tr class="<?= $off ? 'off' : '' ?>" data-exam="<?= $h($row['exam_id']) ?>">
                                        <?php if ($isAdmin): ?><td><?php if (!$off): ?><input type="checkbox" class="form-check-input row-check" value="<?= $h($row['exam_id']) ?>"><?php endif; ?></td><?php endif; ?>
                                        <td><span class="subj"><?= $h($row['subject']) ?></span>
                                            <div class="mt-1"><span class="ea-pc pc-val"><?= $h($row['paper_code'] ?? '') ?></span>
                                                <?php if ($pcCanEdit && !$off): ?><button type="button" class="ea-icon pc-edit" data-exam="<?= $h($row['exam_id']) ?>" data-subject="<?= $h($row['subject']) ?>" title="<?= empty($row['paper_code']) ? 'Add paper code' : 'Change paper code' ?>"><i class="bi <?= empty($row['paper_code']) ? 'bi-upc' : 'bi-pencil' ?>"></i><?= empty($row['paper_code']) ? ' <small>code</small>' : '' ?></button><?php endif; ?></div></td>
                                        <td><?= $h($row['classes']) ?><div class="meta"><?= (int)$row['students'] ?> students</div></td>
                                        <td><?= $h($row['exam_type']) ?><div class="meta"><?= $h($row['academic_year']) ?> · <?= $h(implode(' + ', $ms)) ?></div>
                                            <div class="meta id"><span class="ea-copy" data-copy="<?= $h($row['exam_id']) ?>" title="Click to copy" role="button" tabindex="0"><?= $h($row['exam_id']) ?></span></div></td>
                                        <td><?= $row['full_marks_written'] !== null ? 'W ' . $h(+$row['full_marks_written']) : '' ?><?= $row['full_marks_viva'] !== null ? ($row['full_marks_written'] !== null ? ' · ' : '') . 'V ' . $h(+$row['full_marks_viva']) : '' ?></td>
                                        <td data-order="<?= $h($row['exam_date_written'] ?: $row['exam_date_viva']) ?>"><?= $row['exam_date_written'] ? 'W ' . $fmtD($row['exam_date_written']) : '' ?><?= $row['exam_date_viva'] ? '<div class="meta">V ' . $fmtD($row['exam_date_viva']) . '</div>' : '' ?></td>
                                        <td><?php if ($same): ?><?= $h($row['fullname_written']) ?><div class="meta"><?= $h($row['teacher_id_written']) ?> · written + viva</div>
                                            <?php else: ?>
                                                <?php if (in_array('Written', $ms, true)): ?><div><?= $row['teacher_id_written'] ? $h($row['fullname_written']) . ' <span class="meta">(' . $h($row['teacher_id_written']) . ') W</span>' : '<span class="text-danger">Written: not assigned</span>' ?></div><?php endif; ?>
                                                <?php if (in_array('Viva', $ms, true)): ?><div><?= $row['teacher_id_viva'] ? $h($row['fullname_viva']) . ' <span class="meta">(' . $h($row['teacher_id_viva']) . ') V</span>' : '<span class="text-danger">Viva: not assigned</span>' ?></div><?php endif; ?>
                                            <?php endif; ?></td>
                                        <td data-order="<?= $off ? -1 : ($row['need'] ? round($row['got'] / $row['need'], 3) : 0) ?>">
                                            <?php if ($off): ?><span class="rm-pill muted">Unlinked</span>
                                            <?php else: $pct = $row['need'] ? round(100 * $row['got'] / $row['need']) : 0; ?>
                                                <span class="rm-pill <?= $row['state'] === 'done' ? 'ok' : ($row['state'] === 'partial' ? 'wait' : 'muted') ?>"><?= $row['state'] === 'done' ? 'Complete' : ($row['state'] === 'partial' ? $pct . '%' : 'Not started') ?></span>
                                                <span class="ea-prog"><i style="width:<?= $pct ?>%"></i></span>
                                                <div class="meta"><?= in_array('Written', $ms, true) ? 'W ' . (int)$row['got_w'] . '/' . (int)$row['students'] : '' ?><?= in_array('Viva', $ms, true) ? ' V ' . (int)$row['got_v'] . '/' . (int)$row['students'] : '' ?></div>
                                            <?php endif; ?></td>
                                        <td class="text-end text-nowrap">
                                            <a class="btn btn-sm btn-light ea-marks" href="exam_marks_upload.php?exam_id=<?= urlencode($row['exam_id']) ?>" title="<?= $off ? 'View marks (read only)' : 'Enter marks' ?>"><?= $off ? '<i class="bi bi-eye"></i> View marks' : '<i class="bi bi-pencil-square"></i> Marks' ?></a>
                                            <?php if ($isAdmin): ?>
                                                <div class="dropdown d-inline-block">
                                                    <button class="btn btn-sm btn-light" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots-vertical"></i></button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <?php if ($row['estatus'] === null): ?><li><a class="dropdown-item" href="exam_data_update.php?fetch_exam_id=<?= urlencode($row['exam_id']) ?>" target="_blank"><i class="bi bi-gear"></i> Edit exam</a></li><?php endif; ?>
                                                        <?php if (!$off): ?>
                                                            <li><button type="button" class="dropdown-item ea-unlink" data-exam="<?= $h($row['exam_id']) ?>"><i class="bi bi-cloud-slash"></i> Unlink (lock)</button></li>
                                                            <li><hr class="dropdown-divider"></li>
                                                            <li><button type="button" class="dropdown-item text-danger ea-delete" data-exam="<?= $h($row['exam_id']) ?>" data-label="<?= $h($row['subject'] . ' · ' . $row['classes'] . ' · ' . $row['exam_type'] . ' ' . $row['academic_year']) ?>"><i class="bi bi-trash"></i> Delete exam…</button></li>
                                                        <?php else: ?>
                                                            <li><button type="button" class="dropdown-item ea-relink" data-exam="<?= $h($row['exam_id']) ?>"><i class="bi bi-cloud-check"></i> Relink (unlock)</button></li>
                                                            <li><span class="dropdown-item-text small text-muted">Unlinked exams can't be deleted.<br>Relink first if needed.</span></li>
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- paper code -->
    <div class="modal fade" id="pcModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="pcForm">
            <div class="modal-header"><h5 class="modal-title">Paper code</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div class="ui-sub mb-2" id="pcFor"></div>
                <input type="text" class="form-control" id="pcInput" maxlength="40" placeholder="e.g. HY-HIN-04" style="text-transform:uppercase" autocomplete="off">
                <div class="ui-sub mt-2">Must be different from every other paper in this exam (type + year). Leave empty to remove.</div>
                <div class="text-danger small mt-2" id="pcErr"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
        </form></div>
    </div>

    <!-- delete exam -->
    <div class="modal fade" id="delModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title text-danger"><i class="bi bi-trash"></i> Delete exam</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div class="fw-semibold mb-2" id="delFor"></div>
                <div id="delInfo" class="small">Checking…</div>
                <div class="form-check mt-3" id="delAckWrap" hidden><input class="form-check-input" type="checkbox" id="delAck"><label class="form-check-label small" for="delAck">I understand the marks already entered will be deleted too.</label></div>
                <div class="text-danger small mt-2" id="delErr"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="delGo" disabled>Delete permanently</button></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $id = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const modal = id => window.bootstrap ? bootstrap.Modal.getOrCreateInstance($id(id)) : null;

            // search by filters or by exam ID
            const form = $id('filter_form');
            const syncBy = () => {
                const byId = form.querySelector('input[name=by]:checked').value === 'id';
                $id('is_user').checked = byId;
                form.querySelectorAll('[data-by]').forEach(el => {
                    const on = (el.dataset.by === 'id') === byId;
                    el.hidden = !on;
                    el.querySelectorAll('input, select').forEach(i => i.disabled = !on);
                });
            };
            form.querySelectorAll('input[name=by]').forEach(r => r.addEventListener('change', syncBy));
            syncBy();
            form.addEventListener('submit', e => {
                const byId = $id('is_user').checked;
                if (byId ? !$id('exam_id').value.trim() : !$id('exam_type').value) {
                    e.preventDefault();
                    alert(byId ? 'Please type the exam ID.' : 'Please choose the exam type.');
                }
                form.querySelectorAll('input[name=by]').forEach(r => r.disabled = true);   // not needed in the address
            });

            if (window.jQuery && jQuery.fn.select2 && $id('teacher_id')) {
                jQuery('#teacher_id').select2({
                    theme: 'bootstrap-5', width: '100%', placeholder: 'Any teacher', allowClear: true, minimumInputLength: 2,
                    ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results || [] }), cache: true }
                });
            }
            let dt = null;
            if (window.jQuery && jQuery.fn.DataTable && $id('eaTable')) {
                dt = jQuery('#eaTable').DataTable({ paging: false, order: [], language: { search: '', searchPlaceholder: 'Search exams' },
                    columnDefs: [{ orderable: false, targets: <?= $isAdmin ? '[0, 8]' : '[7]' ?> }] });
            }
            const rows = () => dt ? dt.rows().nodes().toArray() : [...document.querySelectorAll('#eaTable tbody tr')];

            // exam ID: click to copy (same as the Ref no. on Enquiry portal)
            const copyId = cp => {
                navigator.clipboard?.writeText(cp.dataset.copy);
                cp.textContent = 'Copied';
                clearTimeout(cp._t); cp._t = setTimeout(() => cp.textContent = cp.dataset.copy, 900);
            };
            document.addEventListener('click', e => { const cp = e.target.closest('.ea-copy'); if (cp) copyId(cp); });
            document.addEventListener('keydown', e => { const cp = e.target.closest && e.target.closest('.ea-copy'); if (cp && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); copyId(cp); } });

            // paper code
            let pcBtn = null;
            document.addEventListener('click', e => {
                const b = e.target.closest('.pc-edit');
                if (!b) return;
                pcBtn = b;
                $id('pcFor').textContent = b.dataset.subject + ' · exam ' + b.dataset.exam;
                $id('pcInput').value = b.closest('td').querySelector('.pc-val').textContent.trim();
                $id('pcErr').textContent = '';
                const m = modal('pcModal');
                if (m) { m.show(); setTimeout(() => $id('pcInput').focus(), 300); }
            });
            $id('pcForm').addEventListener('submit', e => {
                e.preventDefault();
                const fd = new FormData();
                fd.append('exam_id', pcBtn.dataset.exam);
                fd.append('paper_code', $id('pcInput').value.trim().toUpperCase());
                fetch('exam_create_api.php?action=paper_code', { method: 'POST', credentials: 'same-origin', headers: { 'X-Exam': '1' }, body: fd })
                    .then(r => r.json().catch(() => ({ ok: false, message: 'Unexpected answer from the server.' })))
                    .then(d => {
                        if (!d.ok) { $id('pcErr').textContent = d.message; return; }
                        pcBtn.closest('td').querySelector('.pc-val').textContent = d.paper_code;
                        pcBtn.innerHTML = '<i class="bi ' + (d.paper_code ? 'bi-pencil' : 'bi-upc') + '"></i>' + (d.paper_code ? '' : ' <small>code</small>');
                        pcBtn.title = d.paper_code ? 'Change paper code' : 'Add paper code';
                        modal('pcModal').hide();
                    })
                    .catch(() => { $id('pcErr').textContent = "Couldn't save. Please try again."; });
            });

            <?php if ($isAdmin): ?>
            // unlink (disable) one or many – same as before, through payment-api.php
            const unlink = id => {
                const fd = new FormData(); fd.append('form-type', 'eclose'); fd.append('eid', id);
                return fetch('payment-api.php', { method: 'POST', credentials: 'same-origin', body: fd }).then(r => r.text()).then(t => t.trim() === 'success');
            };
            const markOff = id => {
                const tr = rows().find(r => r.dataset.exam === id);
                if (!tr) return;
                tr.classList.add('off');
                const c = tr.querySelector('.row-check'); if (c) c.remove();
                const menu = tr.querySelector('.dropdown-menu');   // locked: only Relink is offered (a reload shows it)
                if (menu) menu.innerHTML = '<li><span class="dropdown-item-text small text-muted">Unlinked. Reload the page to relink.</span></li>';
                const pc = tr.querySelector('.pc-edit'); if (pc) pc.remove();
                const mk = tr.querySelector('.ea-marks'); if (mk) { mk.innerHTML = '<i class="bi bi-eye"></i> View marks'; mk.title = 'View marks (read only)'; }
                const cell = tr.children[7]; if (cell) cell.innerHTML = '<span class="rm-pill muted">Unlinked</span>';
            };
            document.addEventListener('click', e => {
                const b = e.target.closest('.ea-unlink');
                if (!b) return;
                if (!confirm('Unlink (disable) this exam? Teachers will no longer see it for marks entry.')) return;
                unlink(b.dataset.exam).then(ok => ok ? markOff(b.dataset.exam) : alert('Could not unlink the exam. Please try again.'));
            });
            const bulk = $id('eaBulk');
            const checked = () => rows().map(r => r.querySelector('.row-check')).filter(c => c && c.checked);
            const syncBulk = () => { const n = checked().length; $id('bulk_count').textContent = n; bulk.classList.toggle('on', n > 0); };
            $id('select_all').addEventListener('change', function() {
                const vis = dt ? dt.rows({ search: 'applied' }).nodes().toArray() : rows();
                vis.forEach(r => { const c = r.querySelector('.row-check'); if (c) c.checked = this.checked; });
                syncBulk();
            });
            document.addEventListener('change', e => { if (e.target.classList.contains('row-check')) syncBulk(); });
            $id('eaBulkClear').addEventListener('click', () => { checked().forEach(c => c.checked = false); $id('select_all').checked = false; syncBulk(); });
            $id('bulk_disable_btn').addEventListener('click', async function() {
                const ids = checked().map(c => c.value);
                if (!ids.length || !confirm('Unlink (disable) ' + ids.length + ' selected exam(s)?')) return;
                this.disabled = true;
                const failed = [];
                for (const id of ids) { try { (await unlink(id)) ? markOff(id) : failed.push(id); } catch (e) { failed.push(id); } }
                this.disabled = false; $id('select_all').checked = false; syncBulk();
                alert((ids.length - failed.length) + ' exam(s) unlinked.' + (failed.length ? '\nFailed: ' + failed.join(', ') : ''));
            });

            // relink (unlock) an unlinked exam
            document.addEventListener('click', e => {
                const b = e.target.closest('.ea-relink');
                if (!b) return;
                if (!confirm('Relink this exam? Teachers will see it again and marks can be entered.')) return;
                const fd = new FormData(); fd.append('exam_id', b.dataset.exam);
                fetch('exam_create_api.php?action=relink', { method: 'POST', credentials: 'same-origin', headers: { 'X-Exam': '1' }, body: fd })
                    .then(r => r.json().catch(() => ({ ok: false, message: 'Unexpected answer from the server.' })))
                    .then(d => d.ok ? location.reload() : alert(d.message))
                    .catch(() => alert("Couldn't relink. Please try again."));
            });

            // delete an exam with everything attached; marks entered → warn and ask again
            let delId = null, delNeeds = false;
            document.addEventListener('click', e => {
                const b = e.target.closest('.ea-delete');
                if (!b) return;
                delId = b.dataset.exam; delNeeds = false;
                $id('delFor').textContent = b.dataset.label;
                $id('delInfo').textContent = 'Checking…'; $id('delErr').textContent = '';
                $id('delAckWrap').hidden = true; $id('delAck').checked = false; $id('delGo').disabled = true;
                modal('delModal').show();
                const fd = new FormData(); fd.append('exam_id', delId);
                fetch('exam_create_api.php?action=delete_check', { method: 'POST', credentials: 'same-origin', headers: { 'X-Exam': '1' }, body: fd })
                    .then(r => r.json()).then(d => {
                        if (!d.ok) { $id('delInfo').textContent = ''; $id('delErr').textContent = d.message; return; }
                        delNeeds = d.marks > 0;
                        $id('delInfo').innerHTML = `This removes the exam, its ${d.students} student entr${d.students === 1 ? 'y' : 'ies'}` +
                            (d.history ? `, ${d.history} marks-history record${d.history === 1 ? '' : 's'}` : '') + (d.removed ? ` and ${d.removed} removal-log record${d.removed === 1 ? '' : 's'}` : '') +
                            '. It cannot be undone.' + (delNeeds ? `<div class="alert alert-warning py-2 mt-2 mb-0"><i class="bi bi-exclamation-triangle"></i> <b>Marks have already been entered</b> for ${d.marks} student${d.marks === 1 ? '' : 's'}. They will be lost, and report cards will no longer show this subject.</div>` : '');
                        $id('delAckWrap').hidden = !delNeeds;
                        $id('delGo').disabled = delNeeds;
                    }).catch(() => { $id('delErr').textContent = "Couldn't check the exam. Please try again."; });
            });
            $id('delAck').addEventListener('change', e => { $id('delGo').disabled = !e.target.checked; });
            $id('delGo').addEventListener('click', () => {
                const fd = new FormData(); fd.append('exam_id', delId); if (delNeeds) fd.append('confirm', '1');
                $id('delGo').disabled = true;
                fetch('exam_create_api.php?action=delete', { method: 'POST', credentials: 'same-origin', headers: { 'X-Exam': '1' }, body: fd })
                    .then(r => r.json()).then(d => {
                        if (!d.ok) { $id('delErr').textContent = d.message; $id('delGo').disabled = false; return; }
                        modal('delModal').hide();
                        const tr = rows().find(r => r.dataset.exam === delId);
                        if (tr) { if (dt) dt.row(tr).remove().draw(false); else tr.remove(); }
                    }).catch(() => { $id('delErr').textContent = "Couldn't delete. Please try again."; $id('delGo').disabled = false; });
            });
            <?php endif; ?>
        })();
    </script>
</body>

</html>
