<?php
require_once __DIR__ . "/../../bootstrap.php";

/*
 * Helpers for rssi-member/exam_create.php (and the paper code on exam_allotment.php).
 *   GET  action=students   students a class group picks (classes / categories / centres, plus included, minus excluded)
 *   GET  action=prefill    subjects, examiners and full marks used last time for these classes
 *   POST action=check      checks a whole plan without saving (JSON body, see ec_plan())
 *   POST action=create     creates it: one exams row per subject per group, a marks row per student, emails to examiners
 *   POST action=paper_code sets or clears the paper code of one exam (exam_allotment.php)
 *   POST action=relink     Admin: undo Unlink (estatus back to active)
 *   POST action=delete_check / delete   Admin: delete an exam (not an unlinked one – relink it first) with its student entries, marks, marks history and removal log
 *                          (marks already entered → refused unless confirm=1)
 * A paper code is unique within one exam (exam type + academic year) across all subjects and classes
 * (migrations/exam_paper_code.sql adds the column and a unique index).
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
date_default_timezone_set('Asia/Kolkata');

$fail = function (int $code, string $msg, array $extra = []) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'message' => $msg] + $extra);
    exit;
};
$can = fn(string $page) => ($role ?? '') === 'Admin' || (class_exists('MenuConfig') && MenuConfig::canAccessPage($page));
$action = (string)($_GET['action'] ?? '');
$hasCode = (function () use ($con) {
    $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'exams' AND column_name = 'paper_code'");
    return $r && pg_num_rows($r) > 0;
})();
$arr = fn($v) => array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), (array)$v), fn($x) => $x !== '')));
$pgArr = fn(array $a) => '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $a)) . '}';

/** Students a group picks: active, matching all of the given classes / categories / centres, plus included IDs, minus excluded IDs. */
function ec_students($con, array $g, callable $pgArr): ?array
{
    $p = []; $f = [];
    if ($g['classes']) { $p[] = $pgArr($g['classes']); $f[] = 'class = ANY($' . count($p) . '::text[])'; }
    if ($g['categories']) { $p[] = $pgArr($g['categories']); $f[] = 'category = ANY($' . count($p) . '::text[])'; }
    if ($g['centres']) { $p[] = $pgArr($g['centres']); $f[] = 'preferredbranch::text = ANY($' . count($p) . '::text[])'; }
    $pick = $f ? '(' . implode(' AND ', $f) . ')' : 'FALSE';
    if ($g['include']) { $p[] = $pgArr($g['include']); $pick = "($pick OR student_id = ANY(\$" . count($p) . "::text[]))"; }
    $ex = '';
    if ($g['exclude']) { $p[] = $pgArr($g['exclude']); $ex = ' AND NOT (student_id = ANY($' . count($p) . '::text[]))'; }
    $r = @pg_query_params($con, "SELECT student_id, studentname, class, category FROM rssimyprofile_student
        WHERE filterstatus = 'Active' AND $pick$ex ORDER BY class, studentname", $p);
    if (!$r) { error_log('[exam_create] ' . pg_last_error($con)); return null; }
    return pg_fetch_all($r) ?: [];
}

function ec_group_in(array $raw, callable $arr): array
{
    return ['classes' => $arr($raw['classes'] ?? []), 'categories' => $arr($raw['categories'] ?? []), 'centres' => $arr($raw['centres'] ?? []),
            'include' => $arr($raw['include'] ?? []), 'exclude' => $arr($raw['exclude'] ?? [])];
}

if ($action === 'students') {
    if (!$can('exam_create.php')) $fail(403, 'You do not have access to create exams.');
    $g = ec_group_in($_GET, $arr);
    $s = ec_students($con, $g, $pgArr);
    if ($s === null) $fail(500, 'Could not read the students.');
    $by = [];
    foreach ($s as $x) $by[$x['class']] = ($by[$x['class']] ?? 0) + 1;
    echo json_encode(['ok' => true, 'n' => count($s), 'by_class' => $by,
        'students' => array_map(fn($x) => [$x['student_id'], $x['studentname'], $x['class'], $x['category']], array_slice($s, 0, 400))], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'prefill') {
    if (!$can('exam_create.php')) $fail(403, 'You do not have access to create exams.');
    $classes = $arr($_GET['classes'] ?? []);
    if (!$classes) { echo json_encode(['ok' => true, 'subjects' => [], 'last' => null]); exit; }
    // latest exam (type + year) these classes took, and per subject the examiner and full marks used last time
    $r = @pg_query_params($con, "SELECT DISTINCT ON (e.subject) e.subject, e.exam_type, e.academic_year,
               e.teacher_id_written, tw.fullname AS name_written, e.teacher_id_viva, tv.fullname AS name_viva,
               e.full_marks_written, e.full_marks_viva, COALESCE(e.exam_date_written, e.exam_date_viva) AS d
        FROM exams e
        LEFT JOIN rssimyaccount_members tw ON tw.associatenumber = e.teacher_id_written
        LEFT JOIN rssimyaccount_members tv ON tv.associatenumber = e.teacher_id_viva
        WHERE e.estatus IS DISTINCT FROM 'disabled'
          AND EXISTS (SELECT 1 FROM exam_marks_data d WHERE d.exam_id = e.exam_id AND d.class = ANY($1::text[]))
        ORDER BY e.subject, COALESCE(e.exam_date_written, e.exam_date_viva) DESC NULLS LAST", [$pgArr($classes)]);
    if (!$r) $fail(500, 'Could not read earlier exams.');
    $rows = pg_fetch_all($r) ?: [];
    $last = null;
    foreach ($rows as $x) if ($x['d'] && (!$last || $x['d'] > $last['d'])) $last = ['d' => $x['d'], 'exam_type' => $x['exam_type'], 'academic_year' => $x['academic_year']];
    $out = [];
    foreach ($rows as $x) {
        $out[] = ['subject' => $x['subject'], 'in_last' => $last && $x['exam_type'] === $last['exam_type'] && $x['academic_year'] === $last['academic_year'],
                  'written' => $x['teacher_id_written'] ? ['id' => $x['teacher_id_written'], 'text' => $x['teacher_id_written'] . ' - ' . $x['name_written']] : null,
                  'viva' => $x['teacher_id_viva'] ? ['id' => $x['teacher_id_viva'], 'text' => $x['teacher_id_viva'] . ' - ' . $x['name_viva']] : null,
                  'fw' => $x['full_marks_written'] !== null ? (float)$x['full_marks_written'] : null, 'fv' => $x['full_marks_viva'] !== null ? (float)$x['full_marks_viva'] : null];
    }
    echo json_encode(['ok' => true, 'subjects' => $out, 'last' => $last], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'paper_code') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EXAM'] ?? '') !== '1') $fail(400, 'Bad request.');
    if (!(($role ?? '') === 'Admin' || ($role ?? '') === 'Offline Manager' || $can('exam_create.php'))) $fail(403, 'You cannot change paper codes.');
    if (!$hasCode) $fail(409, 'Please run migrations/exam_paper_code.sql first.');
    $id = trim((string)($_POST['exam_id'] ?? ''));
    $code = trim(mb_substr((string)($_POST['paper_code'] ?? ''), 0, 40));
    $e = pg_query_params($con, "SELECT exam_type, academic_year FROM exams WHERE exam_id = $1", [$id]);
    $e = $e ? pg_fetch_assoc($e) : null;
    if (!$e) $fail(404, 'Exam not found.');
    if ($code !== '') {
        $d = pg_query_params($con, "SELECT subject FROM exams WHERE exam_type = $1 AND academic_year = $2 AND exam_id <> $3
            AND lower(btrim(paper_code)) = lower($4) AND estatus IS DISTINCT FROM 'disabled' LIMIT 1", [$e['exam_type'], $e['academic_year'], $id, $code]);
        if ($d && pg_num_rows($d) > 0) $fail(409, "Paper code $code is already used for " . pg_fetch_result($d, 0, 0) . " in {$e['exam_type']} {$e['academic_year']}.");
    }
    $r = @pg_query_params($con, "UPDATE exams SET paper_code = NULLIF($1, '') WHERE exam_id = $2", [$code, $id]);
    if (!$r) $fail(409, 'That paper code is already used in this exam.');
    echo json_encode(['ok' => true, 'paper_code' => $code]);
    exit;
}

if ($action === 'delete_check' || $action === 'delete') {
    // Admin only: delete one exam and everything attached to it (student entries and marks, marks history, removal log)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EXAM'] ?? '') !== '1') $fail(400, 'Bad request.');
    if (($role ?? '') !== 'Admin') $fail(403, 'Only admins can delete exams.');
    $id = trim((string)($_POST['exam_id'] ?? ''));
    $e = pg_query_params($con, "SELECT exam_id, exam_type, academic_year, subject, estatus FROM exams WHERE exam_id = $1", [$id]);
    $e = $e ? pg_fetch_assoc($e) : null;
    if (!$e) $fail(404, 'Exam not found – it may already be deleted.');
    if ($e['estatus'] === 'disabled') $fail(409, "This exam is unlinked (locked) and can't be deleted. Relink it first if it really has to go.");
    $reg = fn($t) => ($x = @pg_query_params($con, "SELECT to_regclass($1) IS NOT NULL", ['public.' . $t])) && pg_fetch_result($x, 0, 0) === 't';
    $cnt = fn($sql) => (int)(($x = @pg_query_params($con, $sql, [$id])) ? pg_fetch_result($x, 0, 0) : 0);
    $info = ['students' => $cnt("SELECT COUNT(*) FROM exam_marks_data WHERE exam_id = $1"),
             'marks' => $cnt("SELECT COUNT(*) FROM exam_marks_data WHERE exam_id = $1 AND (written_marks IS NOT NULL OR viva_marks IS NOT NULL)"),
             'history' => $reg('exam_update_history') ? $cnt("SELECT COUNT(*) FROM exam_update_history WHERE exam_id = $1") : 0,
             'removed' => $reg('exam_removal_log') ? $cnt("SELECT COUNT(*) FROM exam_removal_log WHERE exam_id = $1") : 0];
    if ($action === 'delete_check') { echo json_encode(['ok' => true] + $info); exit; }
    if ($info['marks'] > 0 && empty($_POST['confirm'])) $fail(409, 'Marks have already been entered for this exam. Confirm to delete them too.', ['needs_confirm' => true] + $info);
    pg_query($con, 'BEGIN');
    $ok = @pg_query_params($con, "DELETE FROM exam_marks_data WHERE exam_id = $1", [$id])
       && (!$reg('exam_update_history') || @pg_query_params($con, "DELETE FROM exam_update_history WHERE exam_id = $1", [$id]))
       && (!$reg('exam_removal_log') || @pg_query_params($con, "DELETE FROM exam_removal_log WHERE exam_id = $1", [$id]))
       && @pg_query_params($con, "DELETE FROM exams WHERE exam_id = $1", [$id]);
    if (!$ok) { $err = pg_last_error($con); pg_query($con, 'ROLLBACK'); error_log('[exam_delete] ' . $err); $fail(500, 'Could not delete the exam. Nothing was changed.'); }
    pg_query($con, 'COMMIT');
    $msg = "[exam] {$associatenumber} deleted exam $id ({$e['subject']}, {$e['exam_type']} {$e['academic_year']}): {$info['students']} students, {$info['marks']} with marks";
    if (function_exists('el_add')) el_add('warning', $msg); else error_log($msg);
    echo json_encode(['ok' => true] + $info);
    exit;
}

if ($action === 'relink') {
    // Admin only: undo "Unlink" – the exam is active again (teachers see it, marks can be entered, it can be deleted)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EXAM'] ?? '') !== '1') $fail(400, 'Bad request.');
    if (($role ?? '') !== 'Admin') $fail(403, 'Only admins can relink exams.');
    $id = trim((string)($_POST['exam_id'] ?? ''));
    $r = @pg_query_params($con, "UPDATE exams SET estatus = NULL WHERE exam_id = $1 AND estatus = 'disabled'", [$id]);
    if (!$r || pg_affected_rows($r) !== 1) $fail(404, 'Exam not found, or it is not unlinked.');
    $msg = "[exam] {$associatenumber} relinked exam $id";
    if (function_exists('el_add')) el_add('warning', $msg); else error_log($msg);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action !== 'check' && $action !== 'create') $fail(400, 'Unknown action.');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EXAM'] ?? '') !== '1') $fail(400, 'Bad request.');
if (!$can('exam_create.php')) $fail(403, 'You do not have access to create exams.');

/* ---------------------------------------------------------------- plan: check and create */
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $fail(400, 'Bad request.');
$type = trim((string)($in['exam_type'] ?? ''));
$year = trim((string)($in['academic_year'] ?? ''));
$modes = array_values(array_intersect(['Written', 'Viva'], (array)($in['modes'] ?? [])));
$errors = [];
if (!in_array($type, ['First Term', 'Half Yearly', 'Annual'], true)) $errors[] = 'Choose the exam type.';
if (!preg_match('/^(\d{4})-(\d{4})$/', $year, $m) || (int)$m[2] !== (int)$m[1] + 1) $errors[] = 'Choose the academic year.';
if (!$modes) $errors[] = 'Choose at least one exam mode.';
$W = in_array('Written', $modes, true); $V = in_array('Viva', $modes, true);
$isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);

$groups = []; $codes = []; $totalStudents = 0; $examCount = 0; $teachers = [];
foreach ((array)($in['groups'] ?? []) as $gi => $raw) {
    $g = ec_group_in($raw, $arr);
    $label = 'Group ' . ($gi + 1) . ($g['classes'] ? ' (' . implode(' + ', array_map(fn($c) => preg_match('/^class/i', $c) ? $c : 'Class ' . $c, $g['classes'])) . ')' : '');
    $st = ec_students($con, $g, $pgArr);
    if ($st === null) $fail(500, 'Could not read the students.');
    if (!$st) $errors[] = "$label: no active students match.";
    $subs = [];
    foreach ((array)($raw['subjects'] ?? []) as $sr) {
        $sub = trim(mb_substr((string)($sr['subject'] ?? ''), 0, 80));
        if ($sub === '') continue;
        $tw = trim((string)($sr['examiner'] ?? ''));
        $tv = trim((string)($sr['viva_teacher'] ?? '')) ?: $tw;   // same teacher unless a different viva teacher is given
        $fw = $sr['fw'] ?? null; $fv = $sr['fv'] ?? null; $dw = $sr['dw'] ?? null; $dv = $sr['dv'] ?? null;
        $code = trim(mb_substr((string)($sr['code'] ?? ''), 0, 40));
        $where = "$label · $sub";
        if ($tw === '') $errors[] = "$where: choose the examiner.";
        if ($W && (!is_numeric($fw) || $fw <= 0)) $errors[] = "$where: written full marks are missing.";
        if ($W && !$isDate($dw)) $errors[] = "$where: written exam date is missing.";
        if ($V && (!is_numeric($fv) || $fv <= 0)) $errors[] = "$where: viva full marks are missing.";
        if ($V && !$isDate($dv)) $errors[] = "$where: viva date is missing.";
        if (isset($subs[mb_strtolower($sub)])) $errors[] = "$where: subject added twice.";
        if ($code !== '') {
            $k = mb_strtolower($code);
            if (isset($codes[$k])) $errors[] = "Paper code $code is used twice ({$codes[$k]} and $where).";
            $codes[$k] = $where;
        }
        $subs[mb_strtolower($sub)] = ['subject' => $sub, 'tw' => $W ? $tw : null, 'tv' => $V ? $tv : null, 'fw' => $W ? (float)$fw : null, 'fv' => $V ? (float)$fv : null,
                                      'dw' => $W ? $dw : null, 'dv' => $V ? $dv : null, 'code' => $code];
        foreach ([$W ? $tw : '', $V ? $tv : ''] as $t) if ($t !== '') $teachers[$t] = true;
    }
    if (!$subs) $errors[] = "$label: add at least one subject.";
    $groups[] = ['label' => $label, 'g' => $g, 'students' => $st, 'subjects' => array_values($subs)];
    $totalStudents += count($st); $examCount += count($subs);
}
if (!$groups) $errors[] = 'Add at least one class group.';
// the same student must not get the same subject from two groups
$seen = [];
foreach ($groups as $G) foreach ($G['subjects'] as $s) foreach ($G['students'] as $x) {
    $k = $x['student_id'] . '|' . mb_strtolower($s['subject']);
    if (isset($seen[$k]) && $seen[$k] !== $G['label']) { $errors[] = "{$x['studentname']} ({$x['student_id']}) gets {$s['subject']} in both {$seen[$k]} and {$G['label']}."; }
    $seen[$k] = $G['label'];
}

// paper codes already used in this exam
if ($codes && $hasCode && !$errors) {
    $r = pg_query_params($con, "SELECT lower(btrim(paper_code)) AS k, paper_code, subject FROM exams WHERE exam_type = $1 AND academic_year = $2
        AND paper_code IS NOT NULL AND estatus IS DISTINCT FROM 'disabled' AND lower(btrim(paper_code)) = ANY($3::text[])", [$type, $year, $pgArr(array_keys($codes))]);
    foreach (pg_fetch_all($r) ?: [] as $x) $errors[] = "Paper code {$x['paper_code']} is already used for {$x['subject']} in $type $year.";
}
// teachers must be real people
if ($teachers && !$errors) {
    $r = pg_query_params($con, "SELECT associatenumber, fullname, email FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])", [$pgArr(array_keys($teachers))]);
    $known = array_column(pg_fetch_all($r) ?: [], null, 'associatenumber');
    foreach (array_keys($teachers) as $t) if (!isset($known[$t])) $errors[] = "Teacher $t was not found.";
}
if ($errors) $fail(422, 'Please fix these first.', ['errors' => array_slice(array_values(array_unique($errors)), 0, 60)]);

// students who already have this subject in this exam (warn, create only if confirmed)
$warnings = [];
foreach ($groups as $G) {
    $ids = array_column($G['students'], 'student_id');
    foreach ($G['subjects'] as $s) {
        $r = pg_query_params($con, "SELECT COUNT(DISTINCT d.student_id) FROM exams e JOIN exam_marks_data d ON d.exam_id = e.exam_id
            WHERE e.exam_type = $1 AND e.academic_year = $2 AND lower(e.subject) = lower($3) AND e.estatus IS DISTINCT FROM 'disabled'
              AND d.student_id = ANY($4::text[])", [$type, $year, $s['subject'], $pgArr($ids)]);
        $n = $r ? (int)pg_fetch_result($r, 0, 0) : 0;
        if ($n) $warnings[] = "{$G['label']} · {$s['subject']}: $n student" . ($n > 1 ? 's already have ' : ' already has ') . "$type $year " . $s['subject'] . '.';
    }
}
$summary = ['groups' => count($groups), 'exams' => $examCount, 'students' => $totalStudents, 'marks_rows' => array_sum(array_map(fn($G) => count($G['students']) * count($G['subjects']), $groups))];

if ($action === 'check' || ($warnings && empty($in['confirm']))) {
    echo json_encode(['ok' => true, 'checked' => true, 'summary' => $summary, 'warnings' => $warnings, 'needs_confirm' => (bool)$warnings], JSON_UNESCAPED_UNICODE);
    exit;
}

// create everything in one go
pg_query($con, 'BEGIN');
$created = [];
$modeArr = '{' . implode(',', $modes) . '}';
foreach ($groups as $G) {
    $ids = $pgArr(array_column($G['students'], 'student_id'));
    foreach ($G['subjects'] as $s) {
        $eid = uniqid();
        $cols = 'exam_type, academic_year, teacher_id_viva, teacher_id_written, subject, exam_mode, full_marks_written, full_marks_viva, exam_id, exam_date_written, exam_date_viva';
        $vals = [$type, $year, $s['tv'], $s['tw'], $s['subject'], $modeArr, $s['fw'], $s['fv'], $eid, $s['dw'], $s['dv']];
        if ($hasCode) { $cols .= ', paper_code'; $vals[] = $s['code'] !== '' ? $s['code'] : null; }
        $ph = implode(', ', array_map(fn($i) => '$' . $i, range(1, count($vals))));
        $ok = @pg_query_params($con, "INSERT INTO exams ($cols) VALUES ($ph)", $vals)
           && @pg_query_params($con, "INSERT INTO exam_marks_data (exam_id, student_id, category, class)
                SELECT $1, student_id, category, class FROM rssimyprofile_student WHERE student_id = ANY($2::text[])", [$eid, $ids]);
        if (!$ok) {
            $err = pg_last_error($con);
            pg_query($con, 'ROLLBACK');
            error_log('[exam_create] ' . $err);
            $fail(500, stripos($err, 'paper_code') !== false ? 'A paper code is already used in this exam. Nothing was created.' : 'Could not create the exams. Nothing was created.');
        }
        $created[] = ['exam_id' => $eid, 'group' => $G['label'], 'classes' => implode(' + ', array_unique(array_column($G['students'], 'class'))), 'subject' => $s['subject'],
                      'students' => count($G['students']), 'code' => $s['code']] + $s;
    }
}
pg_query($con, 'COMMIT');

// emails to examiners (after saving, so a mail problem never undoes the exams)
include_once("../../util/email.php");
$mailed = 0;
foreach ($created as $c) {
    $who = [];
    if ($c['tw']) $who[$c['tw']][] = 'Written';
    if ($c['tv']) $who[$c['tv']][] = 'Viva';
    foreach ($who as $t => $ms) {
        $k = $known[$t] ?? null;
        if (!$k || empty($k['email'])) continue;
        try {
            sendEmail("exam_create", ["exam_id" => $c['exam_id'], "exam_type" => $type, "academic_year" => $year, "subject" => $c['subject'], "class" => $c['classes'],
                "exam_mode" => implode(' + ', $ms), "full_marks_written" => $c['fw'], "full_marks_viva" => $c['fv'], "examiner_name" => $k['fullname']], $k['email'], false);
            $mailed++;
        } catch (Throwable $e) { error_log('[exam_create] mail: ' . $e->getMessage()); }
    }
}
echo json_encode(['ok' => true, 'created' => array_map(fn($c) => ['exam_id' => $c['exam_id'], 'group' => $c['group'], 'classes' => $c['classes'], 'subject' => $c['subject'],
    'students' => $c['students'], 'code' => $c['code']], $created), 'summary' => $summary, 'mailed' => $mailed], JSON_UNESCAPED_UNICODE);
