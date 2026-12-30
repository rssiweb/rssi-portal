<?php
// The original marks sheet is kept as it was: exam_summary_report.php?view=sheet
if (($_GET['view'] ?? '') === 'sheet') { require __DIR__ . '/exam_summary_report_sheet.php'; exit; }

require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/report_card.php";

if (!isLoggedIn("aid")) {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Your session has expired. Please log in again.']); exit; }
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Exam Summary Report – is marks entry on track?
 * For each exam paper (exams row: subject + class group) and each part (written / viva) it compares who attended
 * (same attendance rule as the report card and the marks page: rc_att_case_sql – P present, R re-exam, A absent,
 * H holiday, N not counted, F still to come) with the marks entered (exam_marks_data).
 *   Attended but no marks  = P or R and no mark          -> the teacher still has to enter them
 *   Absent but marks       = A and a mark is there       -> check the entry
 *   Not due yet / Not started / In progress / Complete; Needs attention = not complete ES_GRACE days after the exam date
 * Admin and Offline Manager can remind the examiners (email from the portal, or a ready WhatsApp message);
 * reminders are logged in exam_marks_reminders (migrations/exam_marks_reminders.sql).
 */
const ES_GRACE = 7;   // days after the exam date before an unfinished paper needs attention
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$canRemind = in_array($role ?? '', ['Admin', 'Offline Manager'], true);
$me = (string)$associatenumber;
$q = function (string $sql, array $p = []) use ($con): array {
    $r = $p ? @pg_query_params($con, $sql, $p) : @pg_query($con, $sql);
    if (!$r) error_log('[exam_summary_report] ' . pg_last_error($con));
    return $r ? (pg_fetch_all($r) ?: []) : [];
};
$logReady = (bool)$q("SELECT 1 FROM information_schema.tables WHERE table_name = 'exam_marks_reminders'");
$TYPES = ['First Term', 'Half Yearly', 'Annual'];
$CLASSES = ['Nursery', 'LKG', 'UKG', 'Pre-school', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', 'Vocational training'];

/* ------------------------------------------------------------ filters */
$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$years = array_column($q("SELECT DISTINCT academic_year FROM exams WHERE academic_year IS NOT NULL ORDER BY academic_year DESC"), 'academic_year');
$latest = $q("SELECT exam_type, academic_year FROM exams WHERE COALESCE(estatus, '') <> 'disabled' ORDER BY GREATEST(exam_date_written, exam_date_viva) DESC NULLS LAST LIMIT 1")[0] ?? [];
$examType = in_array($src['exam_type'] ?? '', $TYPES, true) ? $src['exam_type'] : ($latest['exam_type'] ?? 'First Term');
$year = in_array($src['academic_year'] ?? '', $years, true) ? $src['academic_year'] : ($latest['academic_year'] ?? ($years[0] ?? ''));
$classF = array_values(array_intersect((array)($src['get_class'] ?? []), $CLASSES));
$locF = array_values(array_filter(array_map('strval', (array)($src['get_location'] ?? [])), 'ctype_digit'));
$locations = $q("SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name");
$filterQs = http_build_query(array_filter(['exam_type' => $examType, 'academic_year' => $year, 'get_class' => $classF, 'get_location' => $locF]));

/**
 * Every part (written / viva) of every exam matching the filters, with its counts and status.
 * Returns [exam_id => paper], paper['parts']['W'|'V'] = unit.
 */
function es_papers($con, string $type, string $year, array $classes, array $locs): array
{
    $present = "EXISTS (SELECT 1 FROM attendance a WHERE TRIM(a.user_id::text) = TRIM(student.student_id::text) AND a.punch_in >= d.dt AND a.punch_in < (d.dt + 1))";
    $p = [$type, $year]; $w = "exams.exam_type = $1 AND exams.academic_year = $2 AND COALESCE(exams.estatus, '') <> 'disabled'";
    if ($classes) { $p[] = '{' . implode(',', array_map(fn($c) => '"' . str_replace('"', '', $c) . '"', $classes)) . '}'; $w .= ' AND emd.class = ANY($' . count($p) . '::text[])'; }
    if ($locs) { $p[] = '{' . implode(',', $locs) . '}'; $w .= ' AND student.preferredbranch::text = ANY($' . count($p) . '::text[])'; }
    static $pc = null;
    if ($pc === null) { $c = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'exams' AND column_name = 'paper_code'"); $pc = $c && pg_num_rows($c) > 0; }
    $r = @pg_query_params($con, "
        SELECT exams.exam_id, exams.subject, " . ($pc ? 'exams.paper_code' : 'NULL') . " AS paper_code, exams.exam_date_written::date AS dw, exams.exam_date_viva::date AS dv,
               COALESCE(exams.full_marks_written, 0) AS fw, COALESCE(exams.full_marks_viva, 0) AS fv,
               exams.teacher_id_written AS tw, exams.teacher_id_viva AS tv,
               emd.student_id, student.studentname, emd.class, emd.written_marks, emd.viva_marks, att.w, att.v
        FROM exam_marks_data emd
        JOIN exams ON exams.exam_id = emd.exam_id
        JOIN rssimyprofile_student student ON student.student_id = emd.student_id
        LEFT JOIN LATERAL (
            SELECT MAX(s.status) FILTER (WHERE d.kind = 'W') AS w, MAX(s.status) FILTER (WHERE d.kind = 'V') AS v
            FROM (VALUES ('W', exams.exam_date_written::date), ('V', exams.exam_date_viva::date)) AS d(kind, dt)
            CROSS JOIN LATERAL (SELECT CASE WHEN d.dt IS NULL THEN NULL ELSE " . rc_att_case_sql('d.dt', $present, 'emd.student_id') . " END AS status) s
        ) att ON true
        WHERE $w
        ORDER BY exams.subject, emd.class, student.studentname", $p);
    if (!$r) { error_log('[exam_summary_report] ' . pg_last_error($con)); return []; }
    $today = date('Y-m-d');
    $papers = [];
    while ($x = pg_fetch_assoc($r)) {
        $id = $x['exam_id'];
        if (!isset($papers[$id])) {
            $papers[$id] = ['id' => $id, 'subject' => $x['subject'], 'code' => $x['paper_code'] ?? '', 'classes' => [], 'parts' => []];
            foreach (['W' => ['dw', 'fw', 'tw', 'Written'], 'V' => ['dv', 'fv', 'tv', 'Viva']] as $k => [$dk, $fk, $tk, $label]) {
                if (!$x[$dk] || (float)$x[$fk] <= 0) continue;   // this exam has no such part
                $papers[$id]['parts'][$k] = ['part' => $k, 'label' => $label, 'date' => $x[$dk], 'full' => (float)$x[$fk], 'teacher' => (string)$x[$tk],
                    'students' => 0, 'attended' => 0, 'entered' => 0, 'missing' => 0, 'absent_marks' => 0, 'absent' => 0, 'missing_list' => [], 'absent_list' => []];
            }
        }
        $pp = &$papers[$id];
        $pp['classes'][$x['class']] = true;
        foreach ($pp['parts'] as $k => &$u) {
            $st = $k === 'W' ? $x['w'] : $x['v'];
            $mark = $k === 'W' ? $x['written_marks'] : $x['viva_marks'];
            $has = $mark !== null && $mark !== '';
            $u['students']++;
            if ($has) $u['entered']++;
            if ($st === 'P' || $st === 'R') {
                $u['attended']++;
                if (!$has) { $u['missing']++; $u['missing_list'][] = ['id' => $x['student_id'], 'name' => $x['studentname'], 'class' => $x['class'], 're' => $st === 'R']; }
            } elseif ($st === 'A') {
                $u['absent']++;
                if ($has) { $u['absent_marks']++; $u['absent_list'][] = ['id' => $x['student_id'], 'name' => $x['studentname'], 'class' => $x['class'], 'mark' => $mark]; }
            }
        }
        unset($u, $pp);
    }
    foreach ($papers as &$pp) {
        $pp['classes'] = implode(', ', array_keys($pp['classes']));
        foreach ($pp['parts'] as &$u) {
            $late = $u['date'] < $today ? (int)floor((strtotime($today) - strtotime($u['date'])) / 86400) : 0;
            $u['days'] = $late;
            if ($u['date'] >= $today) $u['status'] = 'due';                    // today's exam: marks are not expected yet
            elseif ($u['attended'] === 0) $u['status'] = 'empty';             // nobody attended: no marks to enter
            elseif ($u['missing'] === 0) $u['status'] = 'done';
            elseif ($late > ES_GRACE) $u['status'] = 'attention';
            elseif ($u['entered'] === 0) $u['status'] = 'none';
            else $u['status'] = 'progress';
        }
        unset($u);
        $order = ['attention' => 0, 'none' => 1, 'progress' => 2, 'due' => 3, 'done' => 4, 'empty' => 5];
        $worst = 'empty';
        foreach ($pp['parts'] as $u) if ($order[$u['status']] < $order[$worst]) $worst = $u['status'];
        $pp['status'] = $pp['parts'] ? $worst : 'due';
    }
    unset($pp);
    return $papers;
}

/** Pending work per examiner: [teacher_id => ['units' => [...], 'missing' => n, 'days' => max days overdue]] (date passed, marks missing). */
function es_by_teacher(array $papers): array
{
    $out = [];
    foreach ($papers as $pp) foreach ($pp['parts'] as $u) {
        if (in_array($u['status'], ['due', 'done', 'empty'], true) || $u['teacher'] === '') continue;
        $t = &$out[$u['teacher']];
        $t = $t ?? ['units' => [], 'missing' => 0, 'days' => 0, 'attention' => 0, 'exam_ids' => []];
        $t['units'][] = $u + ['exam_id' => $pp['id'], 'subject' => $pp['subject'], 'classes' => $pp['classes']];
        $t['missing'] += $u['missing'];
        $t['days'] = max($t['days'], $u['days']);
        if ($u['status'] === 'attention') $t['attention']++;
        $t['exam_ids'][$pp['id']] = true;
        unset($t);
    }
    uasort($out, fn($a, $b) => [$b['attention'], $b['days'], $b['missing']] <=> [$a['attention'], $a['days'], $a['missing']]);
    return $out;
}

/* ------------------------------------------------------------ reminders (fetch, JSON) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; };
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') $out(['ok' => false, 'message' => 'Invalid request.'], 400);
    if (!$canRemind) $out(['ok' => false, 'message' => 'Only Admins and Offline Managers can send reminders.'], 403);
    if (!$logReady) $out(['ok' => false, 'message' => 'Please run migrations/exam_marks_reminders.sql first.'], 409);
    $tid = trim((string)($_POST['teacher'] ?? ''));
    $channel = ($_POST['channel'] ?? '') === 'whatsapp' ? 'whatsapp' : 'email';
    $note = trim(mb_substr(str_replace("\r\n", "\n", (string)($_POST['note'] ?? '')), 0, 600));
    $pend = es_by_teacher(es_papers($con, $examType, $year, $classF, $locF))[$tid] ?? null;   // worked out again here, not taken from the page
    if (!$pend) $out(['ok' => false, 'message' => 'Nothing is pending for this teacher any more.'], 409);
    $t = $q("SELECT fullname, email, phone FROM rssimyaccount_members WHERE associatenumber = $1", [$tid])[0] ?? null;
    if (!$t) $out(['ok' => false, 'message' => 'Teacher not found.'], 404);
    $label = $examType . ' ' . $year;
    $link = 'https://login.rssi.in/rssi-member/exam_allotment.php?' . http_build_query(['exam_type' => $examType, 'academic_year' => $year]);
    if ($channel === 'email') {
        if (!filter_var((string)$t['email'], FILTER_VALIDATE_EMAIL)) $out(['ok' => false, 'message' => $t['fullname'] . ' has no valid email address.'], 422);
        require_once __DIR__ . '/../../util/email.php';
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($pend['units'] as $u) {
            $url = 'https://login.rssi.in/rssi-member/exam_marks_upload.php?exam_id=' . rawurlencode($u['exam_id']);
            $cell = 'style="border: 1px solid #dde2ea;"';
            $rows .= "<tr><td $cell>" . $e($u['subject']) . "</td><td $cell>" . $e($u['classes']) . "</td><td $cell>" . $e($u['label']) . "</td><td $cell>" . $e(date('j M Y', strtotime($u['date']))) . "</td>"
                . "<td $cell align=\"right\">" . (int)$u['missing'] . "</td><td $cell><a href=\"" . $e($url) . "\">Enter marks</a></td></tr>";
        }
        sendEmail('exam_marks_reminder', [
            'subject' => 'Reminder: exam marks pending – ' . $label,
            'teacher_name' => $e($t['fullname']), 'exam_label' => $e($label), 'rows_html' => $rows,
            'note_html' => $note !== '' ? nl2br($e($note)) : '', 'link' => $e($link), 'sender_name' => $e($fullname ?? ''),
        ], $t['email'], false);
    }
    @pg_query_params($con, "INSERT INTO exam_marks_reminders (teacher_id, channel, exam_type, academic_year, exam_ids, missing, sent_by) VALUES ($1, $2, $3, $4, $5::text[], $6, $7)",
        [$tid, $channel, $examType, $year, '{' . implode(',', array_map(fn($i) => '"' . $i . '"', array_keys($pend['exam_ids']))) . '}', $pend['missing'], $me]);
    $out(['ok' => true, 'message' => $channel === 'email' ? 'Reminder emailed to ' . $t['fullname'] . '.' : 'WhatsApp reminder noted.', 'last' => 'just now by you']);
}

/* ------------------------------------------------------------ page data */
$papers = $year !== '' ? es_papers($con, $examType, $year, $classF, $locF) : [];
$byT = es_by_teacher($papers);
$cnt = ['done' => 0, 'progress' => 0, 'none' => 0, 'attention' => 0, 'due' => 0, 'empty' => 0];
$tot = ['attended' => 0, 'missing' => 0, 'absent_marks' => 0, 'expected' => 0, 'filled' => 0];
foreach ($papers as $pp) {
    $cnt[$pp['status']]++;
    foreach ($pp['parts'] as $u) {
        if ($u['status'] === 'due') continue;
        $tot['attended'] += $u['attended']; $tot['missing'] += $u['missing']; $tot['absent_marks'] += $u['absent_marks'];
        $tot['expected'] += $u['attended']; $tot['filled'] += $u['attended'] - $u['missing'];
    }
}
$pct = $tot['expected'] ? round($tot['filled'] * 100 / $tot['expected']) : null;
// teachers: names, contacts, last reminder
$tids = array_values(array_unique(array_filter(array_merge(array_keys($byT), ...array_map(fn($pp) => array_column($pp['parts'], 'teacher'), array_values($papers))))));
$people = [];
foreach ($tids ? $q("SELECT associatenumber, fullname, email, phone FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])", ['{' . implode(',', array_map(fn($i) => '"' . str_replace('"', '', $i) . '"', $tids)) . '}']) : [] as $x) $people[$x['associatenumber']] = $x;
$last = [];
if ($logReady && $byT) foreach ($q("SELECT DISTINCT ON (r.teacher_id) r.teacher_id, r.channel, r.sent_at, COALESCE(m.fullname, r.sent_by) AS by_name
        FROM exam_marks_reminders r LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.sent_by
        WHERE r.exam_type = $1 AND r.academic_year = $2 ORDER BY r.teacher_id, r.sent_at DESC", [$examType, $year]) as $x) $last[$x['teacher_id']] = $x;
$ago = function (string $ts): string {
    $d = (int)floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', strtotime($ts)))) / 86400);
    return $d <= 0 ? 'today' : ($d === 1 ? 'yesterday' : "$d days ago");
};
$tName = fn($id) => $people[$id]['fullname'] ?? ($id !== '' ? $id : 'No examiner');
$waLink = function (string $tid, array $pend) use ($people, $examType, $year, $fullname): string {
    $ph = preg_replace('/\D/', '', (string)($people[$tid]['phone'] ?? ''));
    if (strlen($ph) === 10) $ph = '91' . $ph;
    if (strlen($ph) < 11) return '';
    $lines = array_map(fn($u) => '• ' . $u['subject'] . ' (' . $u['classes'] . ') – ' . $u['label'] . ', ' . $u['missing'] . ' missing', $pend['units']);
    $msg = 'Dear ' . ($people[$tid]['fullname'] ?? '') . ",\nThe marks below for $examType $year are not complete yet:\n" . implode("\n", $lines)
        . "\nPlease enter them on the portal: https://login.rssi.in/rssi-member/exam_allotment.php?" . http_build_query(['exam_type' => $examType, 'academic_year' => $year])
        . "\n\nRegards,\n" . ($fullname ?? '') . "\nRSSI";
    return 'https://wa.me/' . $ph . '?text=' . rawurlencode($msg);
};
$S = ['attention' => ['Needs attention', 'bad'], 'none' => ['Not started', 'wait'], 'progress' => ['In progress', 'info'], 'done' => ['Complete', 'ok'], 'due' => ['Not due yet', 'muted'], 'empty' => ['No one attended', 'muted']];
$dt = fn($d) => date('j M Y', strtotime($d));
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
    <?= ui_css() ?>
    <style>
        .es-bar { padding: 12px 16px; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1.4fr) auto; gap: 12px; align-items: end; }
        .es-bar > div { min-width: 0; }
        @media (max-width: 991px) { .es-bar { grid-template-columns: 1fr 1fr; } }
        @media (max-width: 575px) { .es-bar { grid-template-columns: 1fr; } }
        .rm-stats.es5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
        @media (max-width: 991px) { .rm-stats.es5 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .es-head { display: flex; align-items: center; gap: 10px; padding: 12px 16px 6px; flex-wrap: wrap; }
        .es-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .ui-t td .meta { font-size: .76rem; color: var(--rm-sub); }
        .ui-t th.ck, .ui-t td.ck { width: 34px; padding-right: 0; }
        .es-units { margin: 0; padding: 0; list-style: none; font-size: .82rem; }
        .es-units li { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; padding: 1px 0; }
        .es-units .n { font-weight: 700; color: #b3261e; }
        .es-prog { height: 6px; border-radius: 3px; background: #edf0f5; overflow: hidden; min-width: 80px; }
        .es-prog i { display: block; height: 100%; background: #18794e; }
        .es-prog.part i { background: #3567d6; }
        .es-last { font-size: .76rem; color: var(--rm-sub); }
        .es-more summary { cursor: pointer; font-size: .78rem; color: var(--rm-brand); list-style: none; }
        .es-more summary::-webkit-details-marker { display: none; }
        .es-more ul { margin: 4px 0 0; padding-left: 16px; font-size: .8rem; }
        .es-sel { position: sticky; bottom: 12px; z-index: 5; margin: 10px 16px 14px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .select2-container--bootstrap-5 .select2-selection { border-radius: 8px; min-height: 38px; }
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
            <div class="ui-card mb-3">
                <div class="ui-tabs">
                    <a href="exam_summary_report.php?<?= $h($filterQs) ?>" class="on">Marks entry progress</a>
                    <a href="exam_summary_report.php?<?= $h($filterQs . '&view=sheet') ?>">Marks sheet</a>
                </div>
                <form method="get" class="es-bar" id="esForm">
                    <div><label class="form-label" for="et">Exam</label>
                        <select class="form-select" id="et" name="exam_type"><?php foreach ($TYPES as $t): ?><option <?= $t === $examType ? 'selected' : '' ?>><?= $h($t) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="ay">Academic year</label>
                        <select class="form-select" id="ay" name="academic_year"><?php foreach ($years as $y): ?><option <?= $y === $year ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="gc">Class</label>
                        <select class="form-select" id="gc" name="get_class[]" multiple data-placeholder="All classes"><?php foreach ($CLASSES as $c): ?><option <?= in_array($c, $classF, true) ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label" for="gl">Centre</label>
                        <select class="form-select" id="gl" name="get_location[]" multiple data-placeholder="All centres"><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= in_array((string)$l['id'], $locF, true) ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                    <div><button class="btn btn-primary" type="submit" id="esGo"><i class="bi bi-funnel"></i> Show</button></div>
                </form>
            </div>

            <?php if (!$papers): ?>
                <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-clipboard-data d-block mb-2" style="font-size:2rem"></i>No exams for <?= $h($examType . ' ' . $year) ?><?= $classF || $locF ? ' with these filters' : '' ?>.</div></div>
            <?php else: ?>
                <div class="rm-stats es5">
                    <div class="rm-stat hl"><i class="bi bi-pie-chart"></i><div class="k">Marks entered</div><div class="v"><?= $pct !== null ? $pct . '%' : '–' ?></div><div class="n"><?= $tot['filled'] ?> of <?= $tot['expected'] ?> students who attended</div></div>
                    <div class="rm-stat"><i class="bi bi-person-exclamation"></i><div class="k">Attended, no marks</div><div class="v<?= $tot['missing'] ? ' text-danger' : '' ?>"><?= $tot['missing'] ?></div><div class="n">marks the teachers still have to enter</div></div>
                    <div class="rm-stat"><i class="bi bi-exclamation-triangle"></i><div class="k">Needs attention</div><div class="v<?= $cnt['attention'] ? ' text-danger' : '' ?>"><?= $cnt['attention'] ?></div><div class="n">papers more than <?= ES_GRACE ?> days late</div></div>
                    <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Not started · in progress</div><div class="v"><?= $cnt['none'] ?> · <?= $cnt['progress'] ?></div><div class="n"><?= $cnt['due'] ? $cnt['due'] . ' not due yet' : 'papers' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Complete</div><div class="v"><?= $cnt['done'] ?></div><div class="n">of <?= count($papers) ?> papers<?= $cnt['empty'] ? ' · ' . $cnt['empty'] . ' with no one present' : '' ?><?= $tot['absent_marks'] ? ' · ' . $tot['absent_marks'] . ' absent with marks' : '' ?></div></div>
                </div>

                <div class="ui-card mb-3">
                    <div class="es-head"><h2>By teacher</h2>
                        <span class="ui-sub">Examiners with marks still missing after the exam date<?= $canRemind ? ' – remind them by email or WhatsApp' : '' ?>.</span></div>
                    <?php if (!$byT): ?>
                        <div class="rm-empty py-4"><i class="bi bi-check2-all d-block mb-1" style="font-size:1.6rem"></i>Every teacher is up to date – nothing is missing for exams already held.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="ui-t" id="tTable">
                                <thead><tr><?php if ($canRemind): ?><th class="ck"><input type="checkbox" class="form-check-input" id="ckAll" aria-label="Select all"></th><?php endif; ?>
                                    <th>Teacher</th><th>Pending papers</th><th class="num">Missing</th><th>Late</th><?php if ($canRemind): ?><th>Reminder</th><?php endif; ?></tr></thead>
                                <tbody>
                                    <?php foreach ($byT as $tid => $t): $pp = $people[$tid] ?? []; $wa = $canRemind ? $waLink($tid, $t) : ''; $l = $last[$tid] ?? null; ?>
                                        <tr data-t="<?= $h($tid) ?>" data-name="<?= $h($tName($tid)) ?>">
                                            <?php if ($canRemind): ?><td class="ck"><input type="checkbox" class="form-check-input pk" value="<?= $h($tid) ?>" <?= filter_var($pp['email'] ?? '', FILTER_VALIDATE_EMAIL) ? '' : 'disabled title="No email address"' ?>></td><?php endif; ?>
                                            <td><b><?= $h($tName($tid)) ?></b><div class="meta"><?= $h($tid) ?><?= !empty($pp['phone']) ? ' · ' . $h($pp['phone']) : '' ?></div></td>
                                            <td><ul class="es-units"><?php foreach ($t['units'] as $u): ?>
                                                <li><span><?= $h($u['subject']) ?> <span class="meta">(<?= $h($u['classes']) ?>) · <?= $h($u['label']) ?> · <?= $h($dt($u['date'])) ?></span></span>
                                                    <span class="n"><?= $u['missing'] ?> missing</span><span class="rm-pill <?= $S[$u['status']][1] ?>"><?= $S[$u['status']][0] ?></span></li>
                                            <?php endforeach; ?></ul></td>
                                            <td class="num"><b><?= $t['missing'] ?></b></td>
                                            <td><?= $t['days'] ?> day<?= $t['days'] === 1 ? '' : 's' ?></td>
                                            <?php if ($canRemind): ?>
                                                <td class="text-nowrap">
                                                    <div class="dropdown d-inline-block">
                                                        <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" type="button"><i class="bi bi-bell"></i> Remind</button>
                                                        <ul class="dropdown-menu dropdown-menu-end">
                                                            <li><button class="dropdown-item js-email" type="button" <?= filter_var($pp['email'] ?? '', FILTER_VALIDATE_EMAIL) ? '' : 'disabled' ?>><i class="bi bi-envelope me-2"></i>Email<?= filter_var($pp['email'] ?? '', FILTER_VALIDATE_EMAIL) ? '' : ' (no email)' ?></button></li>
                                                            <li><?php if ($wa): ?><a class="dropdown-item js-wa" href="<?= $h($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp me-2"></i>WhatsApp</a><?php else: ?><span class="dropdown-item disabled"><i class="bi bi-whatsapp me-2"></i>WhatsApp (no phone)</span><?php endif; ?></li>
                                                        </ul>
                                                    </div>
                                                    <div class="es-last"><?= $l ? 'Last: ' . $h(ucfirst($l['channel'])) . ', ' . $h($ago($l['sent_at'])) . ' by ' . $h($l['by_name']) : 'Not reminded yet' ?></div>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($canRemind): ?>
                            <div class="es-sel" id="esSel" hidden><span><b id="selN"></b> selected</span>
                                <button class="btn btn-sm btn-light ms-auto" type="button" id="selClear">Clear</button>
                                <button class="btn btn-sm btn-primary" type="button" id="selEmail"><i class="bi bi-envelope"></i> Email selected</button></div>
                            <?php if (!$logReady): ?><div class="alert alert-warning m-3 small">Reminders are switched off until <code>migrations/exam_marks_reminders.sql</code> is run.</div><?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="ui-card mb-3">
                    <div class="es-head"><h2>By paper</h2><span class="ui-sub">Each subject and part, with the students who attended but have no marks.</span>
                        <div class="ms-auto d-flex gap-1 flex-wrap" id="pFilter">
                            <button type="button" class="btn btn-sm btn-primary" data-s="">All <?= count($papers) ?></button>
                            <?php foreach (['attention', 'none', 'progress', 'due', 'done', 'empty'] as $k): if (!$cnt[$k]) continue; ?><button type="button" class="btn btn-sm btn-light" data-s="<?= $k ?>"><?= $S[$k][0] ?> <?= $cnt[$k] ?></button><?php endforeach; ?>
                        </div></div>
                    <div class="table-responsive">
                        <table class="ui-t" id="pTable">
                            <thead><tr><th>Paper</th><th>Part</th><th>Exam date</th><th>Examiner</th><th>Attended</th><th>Marks entered</th><th class="num">Missing</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($papers as $pp): $first = true; $parts = $pp['parts'] ?: [null]; foreach ($parts as $u): ?>
                                    <tr data-s="<?= $h($pp['status']) ?>">
                                        <?php if ($first): ?><td rowspan="<?= count($parts) ?>"><b><?= $h($pp['subject']) ?></b><div class="meta"><?= $h($pp['classes']) ?><?= $pp['code'] ? ' · ' . $h($pp['code']) : '' ?></div></td><?php endif; ?>
                                        <?php if (!$u): ?><td colspan="7" class="ui-sub">No written or viva date set</td><td></td>
                                        <?php else: $done = $u['attended'] - $u['missing']; $w = $u['attended'] ? round($done * 100 / $u['attended']) : 0; ?>
                                            <td><?= $h($u['label']) ?></td>
                                            <td><?= $h($dt($u['date'])) ?><?php if ($u['status'] !== 'due' && $u['days']): ?><div class="meta"><?= $u['days'] ?> day<?= $u['days'] === 1 ? '' : 's' ?> ago</div><?php endif; ?></td>
                                            <td><?= $h($tName($u['teacher'])) ?></td>
                                            <td><?= $u['status'] === 'due' ? '<span class="meta">–</span>' : $u['attended'] . ' <span class="meta">of ' . $u['students'] . '</span>' ?></td>
                                            <td style="min-width:120px"><?php if ($u['status'] !== 'due'): ?><?= $done ?> / <?= $u['attended'] ?><div class="es-prog<?= $w < 100 ? ' part' : '' ?>"><i style="width:<?= $w ?>%"></i></div><?php else: ?><span class="meta">–</span><?php endif; ?></td>
                                            <td class="num"><?= $u['missing'] ? '<b class="text-danger">' . $u['missing'] . '</b>' : '<span class="meta">0</span>' ?></td>
                                            <td><span class="rm-pill <?= $S[$u['status']][1] ?>"><?= $S[$u['status']][0] ?></span>
                                                <?php if ($u['missing_list'] && $u['status'] !== 'due'): ?><details class="es-more mt-1"><summary>Who is missing</summary><ul><?php foreach ($u['missing_list'] as $s): ?><li><?= $h($s['name']) ?> <span class="meta"><?= $h($s['id']) ?> · <?= $h($s['class']) ?><?= $s['re'] ? ' · re-exam' : '' ?></span></li><?php endforeach; ?></ul></details><?php endif; ?>
                                                <?php if ($u['absent_list']): ?><details class="es-more mt-1"><summary class="text-warning"><?= count($u['absent_list']) ?> absent with marks</summary><ul><?php foreach ($u['absent_list'] as $s): ?><li><?= $h($s['name']) ?> <span class="meta"><?= $h($s['id']) ?> · mark <?= $h($s['mark']) ?></span></li><?php endforeach; ?></ul></details><?php endif; ?></td>
                                            <?php if ($first): ?><td rowspan="<?= count($parts) ?>" class="text-end"><a class="btn btn-sm btn-light" href="exam_marks_upload.php?exam_id=<?= urlencode($pp['id']) ?>" title="Open marks entry"><i class="bi bi-pencil-square"></i></a></td><?php endif; ?>
                                        <?php endif; ?>
                                    </tr>
                                <?php $first = false; endforeach; endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <p class="ui-sub small">Attendance follows the report card rule: present on the exam date or a re-exam counts as attended; holidays and days before admission are not counted. A paper needs attention when marks are still missing <?= ES_GRACE ?> days after the exam date.</p>
            <?php endif; ?>
        </section>
    </main>

    <div class="toast-container position-fixed top-0 start-50 translate-middle-x p-3" style="z-index:1090"><div class="toast align-items-center border-0 text-white" id="esToast" role="status"><div class="d-flex"><div class="toast-body" id="esToastMsg"></div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div></div></div>

    <?php if ($canRemind && $byT): ?>
        <div class="modal fade" id="mailModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Email reminder</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <p class="mb-2" id="mWho"></p>
                    <div class="ui-sub mb-2">Each teacher gets their own pending papers with links to the marks entry page.</div>
                    <label class="form-label" for="mNote">Personal note <span class="ui-sub">(optional)</span></label>
                    <textarea class="form-control" id="mNote" rows="2" maxlength="600" placeholder="e.g. Report cards go out on 15 January."></textarea>
                    <div class="small mt-2" id="mProg"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-primary" id="mGo">Send</button></div>
            </div></div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $id = id => document.getElementById(id);
            if (window.jQuery && jQuery.fn.select2) jQuery('#gc, #gl').each(function() { jQuery(this).select2({ theme: 'bootstrap-5', width: '100%', placeholder: this.dataset.placeholder, allowClear: true, closeOnSelect: false }); });
            $id('esForm').addEventListener('submit', () => { $id('esGo').disabled = true; $id('esGo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading…'; });
            const toast = (msg, bad) => { const t = $id('esToast'); t.className = 'toast align-items-center border-0 text-white ' + (bad ? 'bg-danger' : 'bg-success'); $id('esToastMsg').textContent = msg; bootstrap.Toast.getOrCreateInstance(t, { delay: bad ? 7000 : 3000 }).show(); };

            // paper status filter
            document.querySelectorAll('#pFilter [data-s]').forEach(b => b.addEventListener('click', () => {
                document.querySelectorAll('#pFilter [data-s]').forEach(x => { x.classList.toggle('btn-primary', x === b); x.classList.toggle('btn-light', x !== b); });
                document.querySelectorAll('#pTable tbody tr').forEach(tr => tr.hidden = !!b.dataset.s && tr.dataset.s !== b.dataset.s);
            }));

            if (!$id('mailModal')) return;
            const FILTERS = <?= json_encode(['exam_type' => $examType, 'academic_year' => $year, 'get_class' => $classF, 'get_location' => $locF]) ?>;
            const post = (teacher, channel, note) => {
                const f = new FormData();
                Object.entries(FILTERS).forEach(([k, v]) => Array.isArray(v) ? v.forEach(x => f.append(k + '[]', x)) : f.append(k, v));
                f.append('teacher', teacher); f.append('channel', channel); f.append('note', note || '');
                return fetch('exam_summary_report.php', { method: 'POST', body: f, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                    .then(r => r.json().catch(() => ({ ok: false, message: 'Unexpected answer from the server.' }))).catch(() => ({ ok: false, message: 'Could not reach the server.' }));
            };
            const setLast = (tid, txt) => { const tr = document.querySelector(`tr[data-t="${CSS.escape(tid)}"] .es-last`); if (tr) tr.textContent = 'Last: ' + txt; };
            // selection
            const picks = () => [...document.querySelectorAll('.pk:checked')];
            const upd = () => { $id('esSel').hidden = !picks().length; $id('selN').textContent = picks().length; };
            document.addEventListener('change', e => { if (e.target.classList.contains('pk')) upd(); });
            $id('ckAll').addEventListener('change', e => { document.querySelectorAll('.pk:not(:disabled)').forEach(c => c.checked = e.target.checked); upd(); });
            $id('selClear').addEventListener('click', () => { document.querySelectorAll('.pk, #ckAll').forEach(c => c.checked = false); upd(); });
            // email: one teacher or the selected ones, sent one after another with progress
            let queue = [];
            const open = list => {
                queue = list;
                $id('mWho').innerHTML = '<b>To:</b> ' + list.map(t => t.name.replace(/[&<>"]/g, '')).join(', ');
                $id('mNote').value = ''; $id('mProg').textContent = ''; $id('mGo').disabled = false; $id('mGo').textContent = 'Send ' + list.length + ' email' + (list.length === 1 ? '' : 's');
                bootstrap.Modal.getOrCreateInstance($id('mailModal')).show();
            };
            document.querySelectorAll('.js-email').forEach(b => b.addEventListener('click', () => { const tr = b.closest('tr'); open([{ id: tr.dataset.t, name: tr.dataset.name }]); }));
            $id('selEmail').addEventListener('click', () => open(picks().map(c => { const tr = c.closest('tr'); return { id: tr.dataset.t, name: tr.dataset.name }; })));
            $id('mGo').addEventListener('click', async () => {
                $id('mGo').disabled = true; const note = $id('mNote').value; let ok = 0; const bad = [];
                for (let i = 0; i < queue.length; i++) {
                    $id('mProg').innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span>Sending ${i + 1} of ${queue.length} – ${queue[i].name.replace(/[&<>"]/g, '')}…`;
                    const d = await post(queue[i].id, 'email', note);
                    if (d.ok) { ok++; setLast(queue[i].id, 'Email, just now by you'); } else bad.push(queue[i].name + ': ' + d.message);
                }
                $id('mProg').innerHTML = `<span class="text-success">${ok} sent.</span>` + (bad.length ? '<div class="text-danger mt-1">' + bad.map(x => x.replace(/[&<>"]/g, '')).join('<br>') + '</div>' : '');
                $id('mGo').textContent = 'Done';
                if (ok) toast(ok + ' reminder email' + (ok === 1 ? '' : 's') + ' sent.'); else if (bad.length) toast(bad[0], true);
                document.querySelectorAll('.pk, #ckAll').forEach(c => c.checked = false); upd();
            });
            // WhatsApp opens the chat with the message; the reminder is noted here
            document.querySelectorAll('.js-wa').forEach(a => a.addEventListener('click', () => {
                const tid = a.closest('tr').dataset.t;
                post(tid, 'whatsapp').then(d => d.ok ? setLast(tid, 'WhatsApp, just now by you') : toast(d.message, true));
            }));
        })();
    </script>
</body>

</html>
