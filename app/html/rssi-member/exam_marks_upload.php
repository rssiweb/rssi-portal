<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/report_card.php";   // rc_exam_attendance(): same absent rule as the report card

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Marks entry for one exam (exam_id). Admins and Offline Managers see every exam; a teacher sees exams they examine.
 * Saving works as before: only changed marks are written (empty = clear, not a number = ignored), each change goes to
 * exam_update_history. A disabled (unlinked) exam is read-only. Saving now also checks that the person may edit the exam.
 * Each written / viva box also shows the attendance on that exam date by the report card's rule (util/report_card.php):
 * absent there means the report card prints A and counts 0 whatever is typed, unless a re-exam is recorded (reexam.php).
 * Marks can still be entered – the page only explains what the report card will do.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$canAll = $role === 'Admin' || $role === 'Offline Manager';

/** May this person change marks of this exam? (examiner of it, or Admin / Offline Manager; and not disabled) */
function emu_can_edit($con, string $examId, bool $canAll, string $me): bool
{
    $r = pg_query_params($con, "SELECT estatus, teacher_id_written, teacher_id_viva FROM exams WHERE exam_id = $1", [$examId]);
    $e = $r ? pg_fetch_assoc($r) : null;
    if (!$e || $e['estatus'] === 'disabled') return false;
    return $canAll || $e['teacher_id_written'] === $me || $e['teacher_id_viva'] === $me;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post_exam_id = (string)($_POST['exam_id'] ?? '');
    if (!emu_can_edit($con, $post_exam_id, $canAll, (string)$associatenumber)) {
        header('Location: exam_marks_upload.php?exam_id=' . urlencode($post_exam_id) . '&err=denied');
        exit;
    }
    $written_marks_cases = []; $viva_marks_cases = []; $written_params = []; $viva_params = [];
    $written_param_index = 1; $viva_param_index = 1; $history_entries = [];

    /** [changed, newValue]: empty input clears (NULL); a non-number is ignored. */
    $resolveMark = function ($input, $current) {
        $input = trim((string)$input);
        if ($input === '') $new = null;
        elseif (is_numeric($input)) $new = $input;
        else return [false, null];
        if ($new === null && $current === null) return [false, null];
        if ($new === null || $current === null) return [true, $new];
        return [((float)$current != (float)$new), $new];
    };
    foreach (['written' => 'written_marks', 'viva' => 'viva_marks'] as $mode => $col) {
        foreach ((array)($_POST[$col] ?? []) as $key => $mark) {
            [$exam_id, $student_id] = array_pad(explode('_', (string)$key, 2), 2, '');
            if ($exam_id !== $post_exam_id) continue;   // only this exam's marks
            $r = pg_query_params($con, "SELECT $col FROM exam_marks_data WHERE exam_id = $1 AND student_id = $2", [$exam_id, $student_id]);
            if (!$r || !pg_num_rows($r)) continue;
            $current = pg_fetch_result($r, 0, 0);
            [$changed, $new] = $resolveMark($mark, $current);
            if (!$changed) continue;
            if ($mode === 'written') {
                $written_marks_cases[] = "WHEN exam_id = $" . $written_param_index . " AND student_id = $" . ($written_param_index + 1) . " THEN $" . ($written_param_index + 2) . "::numeric";
                array_push($written_params, $exam_id, $student_id, $new); $written_param_index += 3;
            } else {
                $viva_marks_cases[] = "WHEN exam_id = $" . $viva_param_index . " AND student_id = $" . ($viva_param_index + 1) . " THEN $" . ($viva_param_index + 2) . "::numeric";
                array_push($viva_params, $exam_id, $student_id, $new); $viva_param_index += 3;
            }
            $history_entries[] = [$exam_id, $student_id, $mode, $new, $associatenumber];
        }
    }
    $ok = true;
    foreach ([['written_marks', $written_marks_cases, $written_params], ['viva_marks', $viva_marks_cases, $viva_params]] as [$col, $cases, $params]) {
        if (!$cases) continue;
        $q = "UPDATE exam_marks_data SET $col = CASE " . implode(' ', $cases) . " ELSE $col END WHERE (exam_id, student_id) IN (";
        for ($i = 0; $i < count($params); $i += 3) $q .= "($" . ($i + 1) . ", $" . ($i + 2) . "),";
        $q = rtrim($q, ',') . ")";
        if (!pg_query_params($con, $q, $params)) { $ok = false; error_log('[marks] ' . pg_last_error($con)); }
    }
    if ($ok && $history_entries) {
        $q = "INSERT INTO exam_update_history (exam_id, student_id, mode_of_exam, marks, updated_by) VALUES ";
        $hp = []; $idx = 1;
        foreach ($history_entries as $entry) {
            $q .= "($" . $idx . ", $" . ($idx + 1) . ", $" . ($idx + 2) . ", $" . ($idx + 3) . ", $" . ($idx + 4) . "),";
            array_push($hp, ...$entry); $idx += 5;
        }
        if (!pg_query_params($con, rtrim($q, ','), $hp)) { $ok = false; error_log('[marks history] ' . pg_last_error($con)); }
    }
    header('Location: exam_marks_upload.php?exam_id=' . urlencode($post_exam_id) . ($ok ? '&saved=' . count($history_entries) : '&err=save'));
    exit;
}

$exam_id = trim((string)($_GET['exam_id'] ?? ''));
// "Back to exams": the Exam allotment list the person came from (keeps its filters), else the plain page
$backUrl = 'exam_allotment.php';
$ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)
    && preg_match('~/exam_allotment\.php(\?[^#]*)?$~', (string)parse_url($ref, PHP_URL_PATH) . (parse_url($ref, PHP_URL_QUERY) ? '?' . parse_url($ref, PHP_URL_QUERY) : ''), $m)) {
    $backUrl = 'exam_allotment.php' . ($m[1] ?? '');
    $_SESSION['emu_back'] = $backUrl;
} elseif (!empty($_SESSION['emu_back'])) {
    $backUrl = $_SESSION['emu_back'];   // after saving, the address no longer comes from the list
}
$results = [];
$exam = null;
if ($exam_id !== '') {
    $params = [$exam_id];
    $q = "SELECT e.exam_id, e.exam_type, e.exam_mode, e.academic_year, e.subject, e.teacher_id_viva, e.teacher_id_written,
                 e.full_marks_written, e.full_marks_viva, e.exam_date_written, e.exam_date_viva, e.estatus,
                 emd.id, emd.student_id, emd.viva_marks, emd.written_marks, s.studentname, emd.category, emd.class,
                 viva_teacher.fullname AS fullname_viva, written_teacher.fullname AS fullname_written
          FROM exams e
          JOIN exam_marks_data emd ON e.exam_id = emd.exam_id
          JOIN rssimyprofile_student s ON emd.student_id = s.student_id
          LEFT JOIN rssimyaccount_members viva_teacher ON e.teacher_id_viva = viva_teacher.associatenumber
          LEFT JOIN rssimyaccount_members written_teacher ON e.teacher_id_written = written_teacher.associatenumber
          WHERE e.exam_id = $1";
    if (!$canAll) { $q .= " AND (e.teacher_id_viva = $2 OR e.teacher_id_written = $2)"; $params[] = $associatenumber; }
    $r = pg_query_params($con, $q . " ORDER BY emd.class, s.studentname, emd.id", $params);
    $results = $r ? (pg_fetch_all($r) ?: []) : [];
    $exam = $results[0] ?? null;
    if ($exam) {
        $lu = pg_query_params($con, "SELECT h.update_timestamp, h.updated_by, m.fullname FROM exam_update_history h
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = h.updated_by WHERE h.exam_id = $1 ORDER BY h.update_timestamp DESC LIMIT 1", [$exam_id]);
        $last = $lu ? pg_fetch_assoc($lu) : null;
    }
}
$readOnly = $exam && $exam['estatus'] === 'disabled';
$W = $exam && stripos((string)$exam['exam_mode'], 'Written') !== false;
$V = $exam && stripos((string)$exam['exam_mode'], 'Viva') !== false;
$fw = $exam ? (float)$exam['full_marks_written'] : 0; $fv = $exam ? (float)$exam['full_marks_viva'] : 0;
$num = fn($v) => $v === null || $v === '' ? '' : (strpos((string)$v, '.') !== false ? rtrim(rtrim((string)$v, '0'), '.') : (string)$v);   // 80.00 → 80, 0 stays 0
$att = $exam ? rc_exam_attendance($con, $exam_id) : [];
$cnt = ['w' => ['A' => 0, 'R' => 0], 'v' => ['A' => 0, 'R' => 0]];
foreach ($results as $r) foreach (['w', 'v'] as $m) { $c = $att[$r['student_id']][$m] ?? null; if (isset($cnt[$m][$c])) $cnt[$m][$c]++; }
$fmtShort = fn($d) => $d ? date('j M', strtotime($d)) : '';
/** small line under a marks box: only for absent / re-exam / holiday – nothing for the usual case */
$attNote = function (?string $code, ?string $date) use ($fmtShort): string {
    switch ($code) {
        case 'A': return '<div class="att a" data-att="A">Absent on ' . $fmtShort($date) . '</div>';
        case 'R': return '<div class="att">Re-exam recorded</div>';
        case 'H': return '<div class="att">Holiday / no class that day</div>';
        default: return '';
    }
};
$gotW = count(array_filter($results, fn($r) => $r['written_marks'] !== null));
$gotV = count(array_filter($results, fn($r) => $r['viva_marks'] !== null));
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
    <?= ui_css() ?>
    <style>
        .mu-find { display: flex; gap: 8px; padding: 12px 16px; align-items: center; flex-wrap: wrap; }
        .mu-find .form-control { max-width: 300px; }
        .mu-hero { padding: 16px 18px; display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .mu-hero { grid-template-columns: 1fr; } }
        .mu-hero h2 { font-size: 1.25rem; font-weight: 700; margin: 0; color: #111827; }
        .mu-hero .sub { color: var(--rm-sub); font-size: .88rem; margin-top: 2px; }
        .mu-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .mu-facts div { background: #f6f8fb; border-radius: 10px; padding: 8px 12px; }
        .mu-facts .k { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .mu-facts .v { font-weight: 600; font-size: .9rem; }
        .mu-prog { display: flex; gap: 16px; flex-wrap: wrap; margin-top: 12px; }
        .mu-prog .bar { width: 150px; height: 6px; background: #eef1f5; border-radius: 3px; overflow: hidden; margin-top: 4px; }
        .mu-prog .bar i { display: block; height: 100%; background: #5cb88a; transition: width .2s; }
        .mu-tools { display: flex; gap: 8px; padding: 10px 16px; align-items: center; flex-wrap: wrap; border-bottom: 1px solid var(--rm-line); }
        .mu-tools .form-control { max-width: 260px; }
        table.ui-t.mu td { padding: 6px 12px; }
        table.ui-t.mu input.mk { width: 96px; text-align: right; font-variant-numeric: tabular-nums; }
        table.ui-t.mu input.mk.chg { border-color: #f0a330; background: #fff8eb; }
        table.ui-t.mu input.mk.bad { border-color: #e5534b; background: #fff1f0; }
        table.ui-t.mu .of { font-size: .76rem; color: var(--rm-sub); margin-left: 4px; }
        table.ui-t.mu td .meta { font-size: .76rem; color: var(--rm-sub); }
        table.ui-t.mu .tot { font-weight: 600; font-variant-numeric: tabular-nums; }
        .mu-bar { position: sticky; bottom: 0; z-index: 20; background: rgba(255, 255, 255, .96); backdrop-filter: blur(6px); border-top: 1px solid var(--rm-line); padding: 10px 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; border-radius: 0 0 var(--rm-radius) var(--rm-radius); }
        .mu-bar .chg { color: #8a5a00; font-size: .86rem; }
        .mu-bar .last { margin-left: auto; font-size: .8rem; color: var(--rm-sub); }
        table.ui-t.mu .att { font-size: .72rem; color: var(--rm-sub); margin-top: 3px; text-align: right; padding-right: 30px; white-space: nowrap; }
        table.ui-t.mu .att.a { color: #b3261e; }
        table.ui-t.mu .att.warn { color: #8a5a00; white-space: normal; max-width: 230px; margin-left: auto; }
        table.ui-t.mu .att.warn a { color: inherit; text-decoration: underline; }
        table.ui-t.mu input.mk.absent-typed { border-color: #f0a330; }
        .mu-att { font-size: .8rem; color: var(--rm-sub); margin-top: 10px; }
        .mu-att b { color: #374151; font-weight: 600; }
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
            <form method="GET" class="ui-card mu-find mb-3" id="filter_form">
                <label class="form-label m-0" for="exam_id">Exam ID</label>
                <input type="text" class="form-control" id="exam_id" name="exam_id" value="<?= $h($exam_id) ?>" placeholder="e.g. 6b348fd068cbb" required>
                <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Open</button>
                <a href="<?= $h($backUrl) ?>" class="btn btn-light ms-auto"><i class="bi bi-arrow-left"></i> Back to exams</a>
            </form>

            <?php if (isset($_GET['saved'])): ?>
                <div class="alert alert-success py-2 alert-dismissible fade show"><i class="bi bi-check-circle"></i> <?= (int)$_GET['saved'] ? 'Saved ' . (int)$_GET['saved'] . ' change' . ((int)$_GET['saved'] === 1 ? '' : 's') . '.' : 'Nothing had changed.' ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
            <?php elseif (($_GET['err'] ?? '') === 'denied'): ?>
                <div class="alert alert-danger py-2">You can't change marks for this exam (it may be unlinked, or not assigned to you).</div>
            <?php elseif (($_GET['err'] ?? '') === 'save'): ?>
                <div class="alert alert-danger py-2">Some marks could not be saved. Please try again.</div>
            <?php endif; ?>

            <?php if ($exam_id === ''): ?>
                <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-pencil-square d-block mb-2" style="font-size:2rem"></i>Type an exam ID, or open an exam from <a href="exam_allotment.php">Exam allotment</a>.</div></div>
            <?php elseif (!$exam): ?>
                <div class="ui-card"><div class="rm-empty py-5">No exam found with this ID, or it isn't assigned to you.</div></div>
            <?php else: ?>
                <div class="ui-card mb-3 mu-hero">
                    <div>
                        <h2><?= $h($exam['subject']) ?> <?php if ($readOnly): ?><span class="rm-pill muted align-middle">Unlinked · read only</span><?php endif; ?></h2>
                        <div class="sub"><?= $h($exam['exam_type']) ?> · <?= $h($exam['academic_year']) ?> · Class <?= $h(implode(', ', array_unique(array_column($results, 'class')))) ?> · <?= count($results) ?> students · <span class="font-monospace"><?= $h($exam['exam_id']) ?></span></div>
                        <div class="mu-prog">
                            <?php if ($W): ?><div><div class="ui-sub">Written entered <b id="pW"><?= $gotW ?></b> / <?= count($results) ?></div><div class="bar"><i id="bW" style="width:<?= count($results) ? round(100 * $gotW / count($results)) : 0 ?>%"></i></div></div><?php endif; ?>
                            <?php if ($V): ?><div><div class="ui-sub">Viva entered <b id="pV"><?= $gotV ?></b> / <?= count($results) ?></div><div class="bar"><i id="bV" style="width:<?= count($results) ? round(100 * $gotV / count($results)) : 0 ?>%"></i></div></div><?php endif; ?>
                        </div>
                        <?php $parts = [];
                        foreach (['w' => $W ? 'Written' : null, 'v' => $V ? 'Viva' : null] as $m => $lbl) {
                            if (!$lbl || (!$cnt[$m]['A'] && !$cnt[$m]['R'])) continue;
                            $parts[] = '<b>' . $lbl . '</b> ' . implode(' · ', array_filter([$cnt[$m]['A'] ? $cnt[$m]['A'] . ' absent' : '', $cnt[$m]['R'] ? $cnt[$m]['R'] . ' re-exam' : '']));
                        }
                        if ($parts): ?>
                            <div class="mu-att">Attendance on the exam date: <?= implode(' &nbsp;·&nbsp; ', $parts) ?>. Absent students show <b>A</b> on the report card and get 0, unless a re-exam is recorded.</div>
                        <?php endif; ?>
                    </div>
                    <div class="mu-facts">
                        <?php if ($W): ?>
                            <div><div class="k">Written</div><div class="v">Full marks <?= $h($num($exam['full_marks_written'])) ?><?= $exam['exam_date_written'] ? ' · ' . date('d M Y', strtotime($exam['exam_date_written'])) : '' ?></div></div>
                            <div><div class="k">Written examiner</div><div class="v"><?= $exam['teacher_id_written'] ? $h($exam['fullname_written']) . ' <span class="ui-sub">(' . $h($exam['teacher_id_written']) . ')</span>' : '<span class="text-danger">Not assigned</span>' ?></div></div>
                        <?php endif; ?>
                        <?php if ($V): ?>
                            <div><div class="k">Viva</div><div class="v">Full marks <?= $h($num($exam['full_marks_viva'])) ?><?= $exam['exam_date_viva'] ? ' · ' . date('d M Y', strtotime($exam['exam_date_viva'])) : '' ?></div></div>
                            <div><div class="k">Viva examiner</div><div class="v"><?= $exam['teacher_id_viva'] ? $h($exam['fullname_viva']) . ' <span class="ui-sub">(' . $h($exam['teacher_id_viva']) . ')</span>' : '<span class="text-danger">Not assigned</span>' ?></div></div>
                        <?php endif; ?>
                    </div>
                </div>

                <form method="POST" action="exam_marks_upload.php" class="ui-card mb-4" id="muForm">
                    <input type="hidden" name="exam_id" value="<?= $h($exam['exam_id']) ?>">
                    <div class="mu-tools">
                        <input type="search" class="form-control form-control-sm" id="muSearch" placeholder="Find a student" aria-label="Find a student">
                        <?php if ($cnt['w']['A'] || $cnt['v']['A']): ?><label class="form-check-label small d-inline-flex align-items-center gap-1"><input type="checkbox" class="form-check-input m-0" id="muAbsent"> Show only absent</label><?php endif; ?>
                        <span class="ui-sub ms-auto">Enter moves to the next box · leave a box empty to clear a mark</span>
                    </div>
                    <fieldset <?= $readOnly ? 'disabled' : '' ?>>
                        <div class="table-responsive">
                            <table class="ui-t mu">
                                <thead><tr><th>#</th><th>Student</th><th>Class</th>
                                    <?php if ($W): ?><th class="num">Written</th><?php endif; ?>
                                    <?php if ($V): ?><th class="num">Viva</th><?php endif; ?>
                                    <?php if ($W && $V): ?><th class="num">Total</th><?php endif; ?></tr></thead>
                                <tbody>
                                    <?php foreach ($results as $i => $row): $k = $h($row['exam_id'] . '_' . $row['student_id']);
                                        $aw = $W ? ($att[$row['student_id']]['w'] ?? null) : null; $av = $V ? ($att[$row['student_id']]['v'] ?? null) : null; ?>
                                        <tr data-absent="<?= ($aw === 'A' || $av === 'A') ? 1 : 0 ?>" data-find="<?= $h(mb_strtolower($row['student_id'] . ' ' . $row['studentname'])) ?>">
                                            <td class="ui-sub"><?= $i + 1 ?></td>
                                            <td><?= $h($row['studentname']) ?><div class="meta"><?= $h($row['student_id']) ?> · <?= $h($row['category']) ?></div></td>
                                            <td><?= $h($row['class']) ?></td>
                                            <?php if ($W): ?><td class="num text-nowrap"><input type="number" step="0.01" min="0" max="<?= $h($num($exam['full_marks_written'])) ?>" class="form-control form-control-sm d-inline-block mk" data-m="w" data-orig="<?= $h($num($row['written_marks'])) ?>" name="written_marks[<?= $k ?>]" value="<?= $h($num($row['written_marks'])) ?>"<?= $aw === 'A' ? ' placeholder="A" data-absent="1"' : '' ?> aria-label="Written marks for <?= $h($row['studentname']) ?>"><span class="of">/ <?= $h($num($exam['full_marks_written'])) ?></span><?= $attNote($aw, $exam['exam_date_written']) ?></td><?php endif; ?>
                                            <?php if ($V): ?><td class="num text-nowrap"><input type="number" step="0.01" min="0" max="<?= $h($num($exam['full_marks_viva'])) ?>" class="form-control form-control-sm d-inline-block mk" data-m="v" data-orig="<?= $h($num($row['viva_marks'])) ?>" name="viva_marks[<?= $k ?>]" value="<?= $h($num($row['viva_marks'])) ?>"<?= $av === 'A' ? ' placeholder="A" data-absent="1"' : '' ?> aria-label="Viva marks for <?= $h($row['studentname']) ?>"><span class="of">/ <?= $h($num($exam['full_marks_viva'])) ?></span><?= $attNote($av, $exam['exam_date_viva']) ?></td><?php endif; ?>
                                            <?php if ($W && $V): ?><td class="num tot"></td><?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="mu-bar">
                            <button type="submit" class="btn btn-primary" id="submit"><i class="bi bi-cloud-arrow-up"></i> Save marks</button>
                            <span class="chg" id="muChg"></span>
                            <span class="last">Last updated by <?= !empty($last) ? $h($last['fullname'] ?: $last['updated_by']) . ' on ' . date('d M Y, h:i A', strtotime($last['update_timestamp'])) : '–' ?></span>
                        </div>
                    </fieldset>
                </form>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const form = document.getElementById('muForm');
            if (!form) return;
            const inputs = [...form.querySelectorAll('input.mk')];
            let dirty = false;
            const refresh = () => {
                let chg = 0, bad = 0, w = 0, v = 0;
                inputs.forEach(i => {
                    const val = i.value.trim(), max = parseFloat(i.max);
                    const isBad = val !== '' && (isNaN(+val) || +val < 0 || (!isNaN(max) && +val > max));
                    i.classList.toggle('bad', isBad); if (isBad) bad++;
                    const changed = val !== i.dataset.orig && !(val !== '' && i.dataset.orig !== '' && +val === +i.dataset.orig);
                    i.classList.toggle('chg', changed && !isBad); if (changed) chg++;
                    if (val !== '') { if (i.dataset.m === 'w') w++; else v++; }
                    // absent by attendance but a mark typed: say what the report card will do
                    if (i.dataset.absent) {
                        const note = i.parentElement.querySelector('.att');
                        const typed = val !== '';
                        i.classList.toggle('absent-typed', typed);
                        if (note) {
                            if (!note.dataset.base) note.dataset.base = note.textContent;
                            note.className = 'att ' + (typed ? 'warn' : 'a');
                            note.innerHTML = typed ? note.dataset.base + ' – the report card will show A, not this mark. Record a <a href="reexam.php" target="_blank">re-exam</a> or correct the attendance.' : note.dataset.base;
                        }
                    }
                });
                form.querySelectorAll('tbody tr').forEach(tr => {
                    const t = tr.querySelector('.tot'); if (!t) return;
                    const a = tr.querySelectorAll('input.mk'), s = [...a].reduce((x, i) => x + (i.value.trim() === '' ? 0 : +i.value || 0), 0);
                    t.textContent = [...a].some(i => i.value.trim() !== '') ? (+s.toFixed(2)).toString() : '';
                });
                const n = form.querySelectorAll('tbody tr').length;
                [['pW', 'bW', w], ['pV', 'bV', v]].forEach(([p, b, c]) => { const pe = document.getElementById(p); if (pe) { pe.textContent = c; document.getElementById(b).style.width = (n ? Math.round(100 * c / n) : 0) + '%'; } });
                dirty = chg > 0;
                document.getElementById('muChg').textContent = bad ? bad + ' mark' + (bad > 1 ? 's are' : ' is') + ' above full marks or not a number' : (chg ? chg + ' unsaved change' + (chg > 1 ? 's' : '') : '');
                document.getElementById('submit').disabled = bad > 0;
            };
            inputs.forEach(i => {
                i.addEventListener('input', refresh);
                i.addEventListener('keydown', e => {   // Enter: next box in the same column
                    if (e.key !== 'Enter') return;
                    e.preventDefault();
                    const col = inputs.filter(x => x.dataset.m === i.dataset.m && x.closest('tr').style.display !== 'none');
                    const nx = col[col.indexOf(i) + 1];
                    if (nx) { nx.focus(); nx.select(); }
                });
                i.addEventListener('wheel', e => { if (document.activeElement === i) e.preventDefault(); }, { passive: false });   // no accidental scroll changes
            });
            const filterRows = () => {
                const q = document.getElementById('muSearch').value.trim().toLowerCase(), ab = document.getElementById('muAbsent');
                form.querySelectorAll('tbody tr').forEach(tr => tr.style.display = (!q || tr.dataset.find.includes(q)) && (!ab || !ab.checked || tr.dataset.absent === '1') ? '' : 'none');
            };
            document.getElementById('muSearch').addEventListener('input', filterRows);
            if (document.getElementById('muAbsent')) document.getElementById('muAbsent').addEventListener('change', filterRows);
            form.addEventListener('submit', () => { dirty = false; });
            window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
            refresh();
        })();
    </script>
</body>

</html>
