<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

function examFlash($type, $msg)
{
    $_SESSION['exam_flash'] = ['type' => $type, 'msg' => $msg];
    header("Location: " . strtok($_SERVER['REQUEST_URI'], '#'));
    exit;
}

/* =====================================================================
 * BULK UPDATE: change the same field(s) on many exams at once.
 * ===================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['bulk_update'])) {
    $ids = [];
    foreach ((array) ($_POST['exam_ids'] ?? []) as $v) {
        $v = (int) $v;
        if ($v > 0) $ids[$v] = $v;
    }
    $ids = array_values($ids);
    if (!$ids) examFlash('danger', 'No exams were selected.');

    $sets = [];
    $params = [];
    $labels = [];

    $masterId = $_POST['bulk_exam_master_id'] ?? '';
    if ($masterId !== '') {
        $masterId = (int) $masterId;
        $q = pg_query_params($con, "SELECT is_active FROM test_exam_master WHERE id = $1", [$masterId]);
        $r = $q ? pg_fetch_assoc($q) : false;
        if (!$r) examFlash('danger', 'The selected exam master does not exist.');
        if ($r['is_active'] !== 't') examFlash('danger', 'The selected exam master is inactive. Please choose an active one.');
        $params[] = $masterId;
        $sets[] = 'exam_master_id = $' . count($params);
        $labels[] = 'exam master';
    }

    $st = $_POST['bulk_status'] ?? '';
    if ($st === 'true' || $st === 'false') {
        $params[] = $st;
        $sets[] = 'is_active = $' . count($params);
        $labels[] = 'status';
    }

    $flagFields = [
        'bulk_show_answer'             => ['show_answer', 'show answers'],
        'bulk_is_restricted'           => ['is_restricted', 'restricted'],
        'bulk_is_paid'                 => ['is_paid', 'paid'],
        'bulk_section_wise'            => ['section_wise', 'section-wise'],
        'bulk_is_certification_course' => ['is_certification_course', 'certification course'],
    ];
    foreach ($flagFields as $post => $info) {
        $v = $_POST[$post] ?? '';
        if ($v === '1' || $v === '0') {
            $params[] = ($v === '1') ? 'true' : 'false';
            $sets[] = $info[0] . ' = $' . count($params);
            $labels[] = $info[1];
        }
    }

    $dur = trim((string) ($_POST['bulk_total_duration'] ?? ''));
    if ($dur !== '') {
        $dur = (int) $dur;
        if ($dur < 1) examFlash('danger', 'Total duration must be at least 1 minute.');
        $params[] = $dur;
        $sets[] = 'total_duration = $' . count($params);
        $labels[] = 'duration';
    }

    $clearMastery = ($_POST['bulk_clear_mastery_score'] ?? '') === '1';
    $msRaw = trim((string) ($_POST['bulk_mastery_score'] ?? ''));
    $bulkCert = $_POST['bulk_is_certification_course'] ?? '';
    $idArr = '{' . implode(',', $ids) . '}';

    if ($clearMastery && $bulkCert === '1') examFlash('danger', 'Mastery Score (%) is required for Certification Courses and cannot be cleared.');
    if ($clearMastery) {
        if ($bulkCert !== '0') {
            $chk = pg_query_params($con, "SELECT COUNT(*) FROM test_exams WHERE id = ANY($1::int[]) AND is_certification_course = TRUE", [$idArr]);
            if ($chk && (int) pg_fetch_result($chk, 0, 0) > 0) examFlash('danger', 'Cannot clear Mastery Score (%) on selected Certification Course exam(s).');
        }
        $sets[] = 'mastery_score = NULL';
        $labels[] = 'mastery score (cleared)';
    } elseif ($msRaw !== '') {
        if (!is_numeric($msRaw) || (float) $msRaw < 0 || (float) $msRaw > 100) examFlash('danger', 'Mastery Score (%) must be between 0 and 100.');
        $params[] = number_format((float) $msRaw, 2, '.', '');
        $sets[] = 'mastery_score = $' . count($params);
        $labels[] = 'mastery score (%)';
    } elseif ($bulkCert === '1') {
        $chk = pg_query_params($con, "SELECT COUNT(*) FROM test_exams WHERE id = ANY($1::int[]) AND mastery_score IS NULL", [$idArr]);
        if ($chk && (int) pg_fetch_result($chk, 0, 0) > 0) examFlash('danger', 'Please enter a Mastery Score (%) when marking selected exams as Certification Courses.');
    }

    $postedLangs = array_filter((array) ($_POST['bulk_language'] ?? []), 'strlen');
    if ($postedLangs) {
        $allowed = [];
        $lr = pg_query($con, "SELECT DISTINCT q_language FROM test_questions WHERE q_language IS NOT NULL");
        while ($lr && ($lrow = pg_fetch_assoc($lr))) $allowed[] = $lrow['q_language'];
        $langs = array_values(array_intersect($postedLangs, $allowed));
        if (!$langs) examFlash('danger', 'Invalid language selected.');
        $params[] = implode(',', $langs);
        $sets[] = 'language = $' . count($params);
        $labels[] = 'language';
    }

    if (!$sets) examFlash('warning', 'Nothing to update. Please change at least one field.');

    $params[] = $idArr;
    $res = pg_query_params($con, "UPDATE test_exams SET " . implode(', ', $sets) . " WHERE id = ANY($" . count($params) . "::int[])", $params);
    if (!$res) examFlash('danger', 'Bulk update failed: ' . pg_last_error($con));
    examFlash('success', pg_affected_rows($res) . ' exam(s) updated (' . implode(', ', $labels) . ').');
}

/* =====================================================================
 * DELETE one exam
 * ===================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['delete_exam'])) {
    $examId = (int) ($_POST['exam_id'] ?? 0);
    $used = pg_query_params($con, "SELECT COUNT(*) FROM test_user_exams WHERE exam_id = $1", [$examId]);
    $n = $used ? (int) pg_fetch_result($used, 0, 0) : 0;
    if ($n > 0) examFlash('danger', "This exam has $n attempt(s) by candidates, so it cannot be deleted. Make it inactive instead.");
    pg_query($con, 'BEGIN');
    pg_query_params($con, "DELETE FROM test_exam_categories WHERE exam_id = $1", [$examId]);
    $ok = pg_query_params($con, "DELETE FROM test_exams WHERE id = $1", [$examId]);
    pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    examFlash($ok ? 'success' : 'danger', $ok ? 'Exam deleted.' : 'Could not delete the exam.');
}

/* =====================================================================
 * ADD / EDIT one exam
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_exam'])) {
    $id = isset($_POST['id']) && $_POST['id'] !== '' ? (int) $_POST['id'] : null;
    $name = trim((string) ($_POST['name'] ?? ''));
    $courseId = trim((string) ($_POST['courseId'] ?? ''));
    $total_questions = (int) ($_POST['total_questions'] ?? 0);
    $total_duration = (int) ($_POST['total_duration'] ?? 0);
    $categories = array_values(array_unique(array_map('intval', (array) ($_POST['categories'] ?? []))));
    $question_counts = (array) ($_POST['question_count'] ?? []);
    $status = ($_POST['status'] ?? '') === 'true' ? 'true' : 'false';
    $examMasterId = (int) ($_POST['exam_master_id'] ?? 0);

    if ($name === '') examFlash('danger', 'Please enter the exam name.');
    if ($total_questions < 1 || $total_duration < 1) examFlash('danger', 'Total questions and duration must be at least 1.');
    if (!$categories) examFlash('danger', 'Choose at least one category.');

    $masterQuery = pg_query_params($con, "SELECT is_active FROM test_exam_master WHERE id = $1", [$examMasterId]);
    $masterRow = $masterQuery ? pg_fetch_assoc($masterQuery) : false;
    if (!$examMasterId || !$masterRow) examFlash('danger', 'Please select a valid exam master.');
    if ($masterRow['is_active'] !== 't') {
        $allowed = false;
        if ($id) {
            $curQuery = pg_query_params($con, "SELECT exam_master_id FROM test_exams WHERE id = $1", [$id]);
            $current = $curQuery ? pg_fetch_result($curQuery, 0, 0) : null;
            $allowed = ($current !== null && (int) $current === $examMasterId);
        }
        if (!$allowed) examFlash('danger', 'The selected exam master is inactive. Please choose an active one.');
    }

    $sum = 0;
    foreach ($categories as $cid) $sum += max(0, (int) ($question_counts[$cid] ?? 0));
    if ($sum !== $total_questions) examFlash('danger', "The questions per category add up to $sum, but the exam has $total_questions questions.");

    $languageString = implode(',', array_filter(array_map('trim', (array) ($_POST['language'] ?? [])), 'strlen'));
    if ($languageString === '') examFlash('danger', 'Choose at least one language.');

    $flag = fn($k) => ($_POST[$k] ?? '') === '1' ? 'true' : 'false';
    $show_answer = $flag('show_answer');
    $is_restricted = $flag('is_restricted');
    $is_paid = $flag('is_paid');
    $section_wise = $flag('section_wise');
    $is_certification_course = $flag('is_certification_course');

    $masteryRaw = trim((string) ($_POST['mastery_score'] ?? ''));
    if ($masteryRaw === '') {
        if ($is_certification_course === 'true') examFlash('danger', 'Mastery Score (%) is required when Certification Course is on.');
        $mastery_score = null;
    } else {
        if (!is_numeric($masteryRaw) || (float) $masteryRaw < 0 || (float) $masteryRaw > 100) examFlash('danger', 'Mastery Score (%) must be between 0 and 100.');
        $mastery_score = number_format((float) $masteryRaw, 2, '.', '');
    }

    pg_query($con, 'BEGIN');
    $ok = true;
    if ($id) {
        $ok = (bool) pg_query_params($con, "
            UPDATE test_exams
            SET name = $1, total_questions = $2, total_duration = $3, is_active = $4,
                language = $5, show_answer = $6, is_restricted = $7, is_paid = $8,
                course_id = $10, exam_master_id = $11, section_wise = $12,
                mastery_score = $13, is_certification_course = $14, created_at = CURRENT_TIMESTAMP
            WHERE id = $9", [$name, $total_questions, $total_duration, $status, $languageString, $show_answer, $is_restricted, $is_paid, $id, $courseId, $examMasterId, $section_wise, $mastery_score, $is_certification_course]);
        $ok = $ok && pg_query_params($con, "DELETE FROM test_exam_categories WHERE exam_id = $1", [$id]);
    } else {
        $res = pg_query_params($con, "
            INSERT INTO test_exams (name, total_questions, total_duration, is_active, language, show_answer, is_restricted, is_paid,
                                    created_at, course_id, exam_master_id, section_wise, mastery_score, is_certification_course)
            VALUES ($1,$2,$3,$4,$5,$6,$7,$8, CURRENT_TIMESTAMP, $9,$10,$11,$12,$13) RETURNING id",
            [$name, $total_questions, $total_duration, $status, $languageString, $show_answer, $is_restricted, $is_paid, $courseId, $examMasterId, $section_wise, $mastery_score, $is_certification_course]);
        $ok = (bool) $res;
        $id = $res ? (int) pg_fetch_result($res, 0, 0) : null;
    }
    foreach ($categories as $cid) {
        if (!$ok) break;
        $ok = (bool) pg_query_params($con, "INSERT INTO test_exam_categories (exam_id, category_id, question_count) VALUES ($1, $2, $3)", [$id, $cid, max(0, (int) ($question_counts[$cid] ?? 0))]);
    }
    if (!$ok) {
        $err = pg_last_error($con);
        pg_query($con, 'ROLLBACK');
        examFlash('danger', 'Could not save the exam. Nothing was changed. ' . $err);
    }
    pg_query($con, 'COMMIT');
    examFlash('success', '"' . $name . '" saved.');
}

$flash = $_SESSION['exam_flash'] ?? null;
unset($_SESSION['exam_flash']);

/* =====================================================================
 * Data for the page
 * ===================================================================== */
$result = pg_query($con, "
    SELECT te.id, te.name, te.total_questions, te.total_duration, te.is_active, te.created_at, te.language,
           te.show_answer, te.is_restricted, te.is_paid, te.section_wise, te.mastery_score, te.is_certification_course, te.course_id,
           tem.id AS master_id, tem.exam_name AS master_name, teg.id AS group_id, teg.group_name,
           COALESCE(json_agg(json_build_object('id', tc.id, 'name', tc.name, 'n', tec.question_count) ORDER BY tc.name) FILTER (WHERE tc.id IS NOT NULL), '[]') AS cats,
           (SELECT COUNT(*) FROM test_user_exams ue WHERE ue.exam_id = te.id) AS attempts
    FROM test_exams te
    LEFT JOIN test_exam_master tem ON te.exam_master_id = tem.id
    LEFT JOIN test_exam_groups teg ON tem.group_id = teg.id
    LEFT JOIN test_exam_categories tec ON te.id = tec.exam_id
    LEFT JOIN test_categories tc ON tec.category_id = tc.id
    GROUP BY te.id, tem.id, teg.id
    ORDER BY te.created_at DESC NULLS LAST");
if (!$result) die("Error in query: " . $h(pg_last_error($con)));

$t = fn($v) => $v === 't';
$exams = [];
while ($r = pg_fetch_assoc($result)) {
    $ms = ($r['mastery_score'] !== null && $r['mastery_score'] !== '') ? rtrim(rtrim(number_format((float) $r['mastery_score'], 2, '.', ''), '0'), '.') : '';
    $exams[] = [
        'id' => (int) $r['id'], 'name' => $r['name'], 'course' => (string) $r['course_id'],
        'tq' => (int) $r['total_questions'], 'dur' => (int) $r['total_duration'],
        'active' => $t($r['is_active']), 'paid' => $t($r['is_paid']), 'restricted' => $t($r['is_restricted']),
        'answers' => $t($r['show_answer']), 'section' => $t($r['section_wise']), 'cert' => $t($r['is_certification_course']),
        'mastery' => $ms, 'lang' => array_values(array_filter(array_map('trim', explode(',', (string) $r['language'])), 'strlen')),
        'group_id' => $r['group_id'] ? (int) $r['group_id'] : null, 'group' => (string) $r['group_name'],
        'master_id' => $r['master_id'] ? (int) $r['master_id'] : null, 'master' => (string) $r['master_name'],
        'cats' => json_decode($r['cats'], true) ?: [],
        'attempts' => (int) $r['attempts'],
        'saved' => $r['created_at'] ? date('d M Y, g:i a', strtotime($r['created_at'])) : '',
        'saved_ts' => $r['created_at'] ? strtotime($r['created_at']) : 0,
    ];
}

$categoryList = [];
$cr = pg_query($con, "SELECT c.id, c.name, COUNT(q.id) FILTER (WHERE q.is_active) AS n
                      FROM test_categories c LEFT JOIN test_questions q ON q.category_id = c.id
                      WHERE c.is_active = true GROUP BY c.id ORDER BY c.name");
while ($cr && ($c = pg_fetch_assoc($cr))) $categoryList[] = ['id' => (int) $c['id'], 'name' => $c['name'], 'n' => (int) $c['n']];

$languageList = [];
$lr = pg_query($con, "SELECT DISTINCT q_language FROM test_questions WHERE q_language IS NOT NULL AND q_language <> '' ORDER BY q_language");
while ($lr && ($l = pg_fetch_assoc($lr))) $languageList[] = $l['q_language'];

$examGroups = [];
$gr = pg_query($con, "SELECT id, group_name, is_active FROM test_exam_groups ORDER BY group_name");
while ($gr && ($g = pg_fetch_assoc($gr))) $examGroups[] = ['id' => (int) $g['id'], 'name' => $g['group_name'], 'is_active' => $g['is_active'] === 't'];

$examMasters = [];
$mr = pg_query($con, "SELECT id, group_id, exam_name, is_active FROM test_exam_master ORDER BY exam_name");
while ($mr && ($m = pg_fetch_assoc($mr))) $examMasters[] = ['id' => (int) $m['id'], 'group_id' => (int) $m['group_id'], 'name' => $m['exam_name'], 'is_active' => $m['is_active'] === 't'];

$nActive = count(array_filter($exams, fn($e) => $e['active']));
$nCert = count(array_filter($exams, fn($e) => $e['cert']));
$nPaid = count(array_filter($exams, fn($e) => $e['paid']));
$nNoMaster = count(array_filter($exams, fn($e) => !$e['master_id']));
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
        .ex-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ex-bar .form-select, .ex-bar .form-control { width: auto; min-width: 150px; }
        .ex-bar .ex-q { flex: 1 1 220px; }
        .ex-name b { font-weight: 600; }
        .ex-name small, .ex-sub { display: block; color: var(--rm-sub); font-size: .8rem; }
        .ex-tags { display: flex; flex-wrap: wrap; gap: 4px; }
        .ex-tag { border: 1px solid var(--rm-line); border-radius: 999px; padding: 0 8px; font-size: .74rem; color: var(--rm-sub); background: #fff; white-space: nowrap; }
        .ex-tag.on { border-color: #cfdcf8; background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ex-sec { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); margin: 18px 0 8px; font-weight: 600; }
        .ex-sec:first-child { margin-top: 0; }
        .ex-cats { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); max-height: 280px; overflow: auto; }
        .ex-cat { display: flex; align-items: center; gap: 10px; padding: 6px 10px; border-top: 1px solid var(--rm-line); }
        .ex-cat:first-child { border-top: 0; }
        .ex-cat label { flex: 1; margin: 0; cursor: pointer; font-size: .9rem; }
        .ex-cat label small { color: var(--rm-sub); }
        .ex-cat input[type=number] { width: 86px; }
        .ex-cat.on { background: var(--rm-brand-soft); }
        .ex-sum { font-size: .85rem; }
        .ex-switches { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 6px 16px; }
        .ex-switches .form-check { margin: 0; }
        .ex-switches small { display: block; color: var(--rm-sub); }
        .ex-langs { display: flex; flex-wrap: wrap; gap: 6px; }
        .ex-langs label { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 12px; cursor: pointer; margin: 0; font-size: .88rem; }
        .ex-langs input { display: none; }
        .ex-langs label:has(input:checked) { border-color: var(--rm-brand); background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 600; }
        #moreFilters .form-select { min-width: 140px; }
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
                <div class="alert alert-<?php echo $h($flash['type']); ?> alert-dismissible"><?php echo $h($flash['msg']); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-journal-check"></i><div class="k">Exams</div><div class="v"><?php echo count($exams); ?></div><div class="n"><?php echo $nActive; ?> active · <?php echo count($exams) - $nActive; ?> inactive</div></div>
                <div class="rm-stat"><i class="bi bi-award"></i><div class="k">Certification courses</div><div class="v"><?php echo $nCert; ?></div><div class="n">Give a certificate at the mastery score</div></div>
                <div class="rm-stat"><i class="bi bi-currency-rupee"></i><div class="k">Paid</div><div class="v"><?php echo $nPaid; ?></div><div class="n"><?php echo count($exams) - $nPaid; ?> free</div></div>
                <div class="rm-stat"><i class="bi bi-diagram-3"></i><div class="k">No exam master</div><div class="v"><?php echo $nNoMaster; ?></div><div class="n"><a href="exam_groups_masters.php">Groups &amp; masters</a></div></div>
            </div>

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h5 class="card-title mb-0">Exams</h5>
                        <div class="d-flex flex-wrap gap-2">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-download"></i> Export</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" href="#" id="expAll">CSV: all that match the filters</a></li>
                                    <li><a class="dropdown-item" href="#" id="expSel">CSV: selected only</a></li>
                                </ul>
                            </div>
                            <button class="btn btn-sm btn-primary" id="addExamBtn"><i class="bi bi-plus-lg"></i> New exam</button>
                        </div>
                    </div>

                    <div class="ex-bar mb-2">
                        <input type="search" class="form-control form-control-sm ex-q" id="q" placeholder="Search name, ID, course ID or category">
                        <select id="fGroup" class="form-select form-select-sm"></select>
                        <select id="fMaster" class="form-select form-select-sm"></select>
                        <select id="fStatus" class="form-select form-select-sm">
                            <option value="">Active and inactive</option>
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                        <button class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#moreFilters"><i class="bi bi-sliders"></i> More filters <span class="badge bg-primary" id="moreN" hidden></span></button>
                    </div>
                    <div class="collapse" id="moreFilters">
                        <div class="ex-bar mb-2">
                            <select id="fCategory" class="form-select form-select-sm"></select>
                            <select id="fLanguage" class="form-select form-select-sm"></select>
                            <?php foreach (['paid' => 'Paid', 'restricted' => 'Restricted', 'answers' => 'Shows answers', 'section' => 'Section-wise', 'cert' => 'Certification'] as $k => $lab): ?>
                                <select class="form-select form-select-sm" data-flag="<?php echo $k; ?>">
                                    <option value=""><?php echo $lab; ?>: any</option>
                                    <option value="1"><?php echo $lab; ?>: yes</option>
                                    <option value="0"><?php echo $lab; ?>: no</option>
                                </select>
                            <?php endforeach; ?>
                            <button class="btn btn-sm btn-link" id="clearFilters">Clear filters</button>
                        </div>
                    </div>

                    <div class="ap-bulk d-flex flex-wrap gap-2 align-items-center p-2 rounded mb-2" id="selBar" style="background:var(--rm-brand-soft)" hidden>
                        <b><span id="selN">0</span> selected</b>
                        <button class="btn btn-sm btn-primary" id="bulkBtn"><i class="bi bi-pencil-square"></i> Change selected</button>
                        <button class="btn btn-sm btn-link ms-auto" id="clearSel">Clear selection</button>
                    </div>

                    <div id="grid"></div>
                </div>
            </div>
        </section>
    </main>

    <!-- Add / edit exam -->
    <div class="modal fade" id="examModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="examForm" method="post" autocomplete="off">
                <input type="hidden" name="save_exam" value="1">
                <input type="hidden" name="id" id="examId">
                <div class="modal-header">
                    <h5 class="modal-title" id="examTitle">New exam</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="ex-sec">Where it belongs</div>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label" for="examGroup">Exam group</label>
                            <select class="form-select" id="examGroup" required></select>
                            <div class="form-text">e.g. Civil Services, Banking, IT</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="examMaster">Exam master</label>
                            <select class="form-select" id="examMaster" name="exam_master_id" required></select>
                            <div class="form-text">e.g. UPSC CSE, SBI PO, TCS NQT</div>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="examName">Exam name</label>
                            <input type="text" class="form-control" id="examName" name="name" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="courseId">Course ID <span class="text-muted">(optional)</span></label>
                            <input type="text" class="form-control" id="courseId" name="courseId">
                            <div class="form-text">Links it to an iExplore Learner course</div>
                        </div>
                    </div>

                    <div class="ex-sec">Questions</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label" for="totalQuestions">Total questions</label>
                            <input type="number" min="1" class="form-control" id="totalQuestions" name="total_questions" required>
                        </div>
                        <div class="col-md-8"><div class="ex-sum" id="sumNote"></div></div>
                    </div>
                    <label class="form-label mt-2">Categories and how many questions from each</label>
                    <input type="search" class="form-control form-control-sm mb-1" id="catQ" placeholder="Find a category">
                    <div class="ex-cats" id="catList"></div>
                    <div class="form-text">The number after each name is how many active questions it has.</div>

                    <div class="ex-sec">Rules</div>
                    <div class="row g-2">
                        <div class="col-md-4">
                            <label class="form-label" for="totalDuration">Duration (minutes)</label>
                            <input type="number" min="1" class="form-control" id="totalDuration" name="total_duration" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="masteryScore">Mastery score <span class="text-danger" id="msStar" hidden>*</span></label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="100" class="form-control" id="masteryScore" name="mastery_score" placeholder="e.g. 75">
                                <span class="input-group-text">%</span>
                            </div>
                            <div class="form-text" id="msHelp">Pass mark. Needed for certification courses.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="status">Status</label>
                            <select class="form-select" id="status" name="status">
                                <option value="true">Active</option>
                                <option value="false">Inactive</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Languages</label>
                            <div class="ex-langs" id="langBox">
                                <?php foreach ($languageList as $l): ?><label><input type="checkbox" name="language[]" value="<?php echo $h($l); ?>"><?php echo $h($l); ?></label><?php endforeach; ?>
                                <?php if (!$languageList): ?><span class="small text-muted">No questions yet, so no languages to choose.</span><?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="ex-sec">Options</div>
                    <div class="ex-switches">
                        <?php foreach ([
                            ['show_answer', 'showAnswer', 'Show answers after the exam', 'Candidates see the right answers'],
                            ['is_restricted', 'isRestricted', 'Restricted', 'Only invited candidates can take it'],
                            ['is_paid', 'isPaid', 'Paid exam', 'Candidates pay to take it'],
                            ['section_wise', 'sectionWise', 'Section-wise', 'Questions grouped by category'],
                            ['is_certification_course', 'isCert', 'Certification course', 'Certificate at the mastery score'],
                        ] as [$n, $id, $lab, $hint]): ?>
                            <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="<?php echo $id; ?>" name="<?php echo $n; ?>" value="1"><label class="form-check-label" for="<?php echo $id; ?>"><?php echo $lab; ?><small><?php echo $hint; ?></small></label></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="alert alert-warning small mt-3 mb-0" id="attemptNote" hidden></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary" id="saveExamBtn">Save exam</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Bulk change -->
    <div class="modal fade" id="bulkModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form class="modal-content" id="bulkForm" method="post">
                <input type="hidden" name="bulk_update" value="1">
                <div id="bulkIds"></div>
                <div class="modal-header"><h5 class="modal-title">Change <span id="bulkN">0</span> exam(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <p class="small text-muted">Only the fields you change are updated. Everything else stays as it is.</p>
                    <details class="mb-3"><summary class="small">Show the selected exams</summary><ul id="bulkList" class="small mb-0 mt-2" style="max-height:140px;overflow:auto"></ul></details>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="bulkGroup">Exam group</label><select id="bulkGroup" class="form-select"></select><div class="form-text">Pick a group to choose its exam master.</div></div>
                        <div class="col-md-6"><label class="form-label" for="bulkMaster">Exam master</label><select id="bulkMaster" name="bulk_exam_master_id" class="form-select"></select></div>
                        <div class="col-md-4"><label class="form-label" for="bulkStatus">Status</label><select id="bulkStatus" name="bulk_status" class="form-select"><option value="">No change</option><option value="true">Active</option><option value="false">Inactive</option></select></div>
                        <div class="col-md-4"><label class="form-label" for="bulkDuration">Duration (minutes)</label><input type="number" min="1" id="bulkDuration" name="bulk_total_duration" class="form-control" placeholder="No change"></div>
                        <div class="col-md-4">
                            <label class="form-label" for="bulkMastery">Mastery score</label>
                            <div class="input-group"><input type="number" step="0.01" min="0" max="100" id="bulkMastery" name="bulk_mastery_score" class="form-control" placeholder="No change"><span class="input-group-text">%</span></div>
                            <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="bulkClear" name="bulk_clear_mastery_score" value="1"><label class="form-check-label small" for="bulkClear">Remove the mastery score</label></div>
                        </div>
                        <?php foreach ([['bulk_show_answer', 'Show answers'], ['bulk_is_restricted', 'Restricted'], ['bulk_is_paid', 'Paid'], ['bulk_section_wise', 'Section-wise'], ['bulk_is_certification_course', 'Certification course']] as [$n, $lab]): ?>
                            <div class="col-md-4"><label class="form-label"><?php echo $lab; ?></label><select name="<?php echo $n; ?>" class="form-select" data-lab="<?php echo $lab; ?>"><option value="">No change</option><option value="1">Yes</option><option value="0">No</option></select></div>
                        <?php endforeach; ?>
                        <div class="col-12">
                            <label class="form-label">Languages</label>
                            <div class="ex-langs" id="bulkLangs"><?php foreach ($languageList as $l): ?><label><input type="checkbox" name="bulk_language[]" value="<?php echo $h($l); ?>"><?php echo $h($l); ?></label><?php endforeach; ?></div>
                            <div class="form-text">Leave all unticked for no change. Ticked languages replace the current ones.</div>
                        </div>
                    </div>
                    <p class="small text-muted mt-3 mb-0">Name, course ID, categories and question counts are changed one exam at a time.</p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="bulkSubmit">Apply to selected exams</button></div>
            </form>
        </div>
    </div>

    <form method="post" id="delForm" hidden><input type="hidden" name="delete_exam" value="1"><input type="hidden" name="exam_id" id="delId"></form>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/rm-grid.js?v=1"></script>
    <script>
        (function() {
            const EXAMS = <?php echo json_encode($exams, $J); ?>;
            const GROUPS = <?php echo json_encode($examGroups, $J); ?>;
            const MASTERS = <?php echo json_encode($examMasters, $J); ?>;
            const CATS = <?php echo json_encode($categoryList, $J); ?>;
            const LANGS = <?php echo json_encode($languageList, $J); ?>;
            const esc = RMGrid.esc, $ = id => document.getElementById(id);
            const opt = (v, t) => `<option value="${esc(v)}">${esc(t)}</option>`;
            const gName = id => (GROUPS.find(g => g.id === id) || {}).name || '';

            /* ---------- Filters ---------- */
            $('fGroup').innerHTML = opt('', 'All groups') + GROUPS.map(g => opt(g.id, g.name + (g.is_active ? '' : ' (inactive)'))).join('') + opt('none', 'No group');
            function fillMasterFilter() {
                const g = $('fGroup').value;
                const list = g === 'none' ? [] : MASTERS.filter(m => !g || String(m.group_id) === g);
                $('fMaster').innerHTML = opt('', 'All exam masters') + list.map(m => opt(m.id, m.name + (g ? '' : ' · ' + gName(m.group_id)))).join('') + opt('none', 'No exam master');
            }
            fillMasterFilter();
            $('fCategory').innerHTML = opt('', 'Any category') + CATS.map(c => opt(c.id, c.name)).join('');
            $('fLanguage').innerHTML = opt('', 'Any language') + LANGS.map(l => opt(l, l)).join('');
            const flagSel = [...document.querySelectorAll('[data-flag]')];

            function match(e) {
                const g = $('fGroup').value, m = $('fMaster').value, s = $('fStatus').value, c = $('fCategory').value, l = $('fLanguage').value;
                if (g === 'none' ? e.group_id : (g && String(e.group_id) !== g)) return false;
                if (m === 'none' ? e.master_id : (m && String(e.master_id) !== m)) return false;
                if (s && e.active !== (s === '1')) return false;
                if (c && !e.cats.some(x => String(x.id) === c)) return false;
                if (l && !e.lang.includes(l)) return false;
                return flagSel.every(f => !f.value || e[f.dataset.flag] === (f.value === '1'));
            }

            const yes = v => v ? 'Yes' : 'No';
            const grid = RMGrid({
                el: '#grid', rows: EXAMS, key: 'id', select: true, search: '#q', filter: match, pageSize: 25,
                empty: 'No exam matches these filters.',
                text: e => [e.id, e.name, e.course, e.group, e.master, e.cats.map(c => c.name).join(' ')].join(' '),
                columns: [
                    { label: 'Exam', sort: e => e.name, html: e => `<div class="ex-name"><b>${esc(e.name)}</b><small>#${e.id}${e.course ? ' · Course ' + esc(e.course) : ''}</small><small>${e.group ? esc(e.group) + ' › ' + esc(e.master) : '<span class="text-warning">No exam master</span>'}</small></div>` },
                    { label: 'Questions', sort: e => e.tq, cls: 'text-nowrap', html: e => `<b>${e.tq}</b> · ${e.dur} min<span class="ex-sub">${e.cats.length} categor${e.cats.length === 1 ? 'y' : 'ies'}</span>` },
                    { label: 'Categories', html: e => { const n = e.cats.length; const first = e.cats.slice(0, 2).map(c => `${esc(c.name)} <small class="text-muted">(${c.n})</small>`).join(', '); return n ? `<span title="${esc(e.cats.map(c => c.name + ' (' + c.n + ')').join(', '))}">${first}${n > 2 ? ` <small class="text-muted">+${n - 2} more</small>` : ''}</span>` : '<span class="text-muted">—</span>'; } },
                    { label: 'Settings', html: e => `<div class="ex-tags">${e.cert ? `<span class="ex-tag on">Certificate${e.mastery ? ' ≥ ' + esc(e.mastery) + '%' : ''}</span>` : (e.mastery ? `<span class="ex-tag">Pass ${esc(e.mastery)}%</span>` : '')}${e.paid ? '<span class="ex-tag on">Paid</span>' : '<span class="ex-tag">Free</span>'}${e.restricted ? '<span class="ex-tag on">Restricted</span>' : ''}${e.answers ? '<span class="ex-tag">Shows answers</span>' : ''}${e.section ? '<span class="ex-tag">Section-wise</span>' : ''}${e.lang.map(l => `<span class="ex-tag">${esc(l)}</span>`).join('')}</div>` },
                    { label: 'Status', sort: e => e.active ? 0 : 1, html: e => `<span class="rm-pill ${e.active ? 'ok' : 'muted'}">${e.active ? 'Active' : 'Inactive'}</span>${e.attempts ? `<span class="ex-sub">${e.attempts} attempt${e.attempts === 1 ? '' : 's'}</span>` : ''}` },
                    { label: 'Saved', sort: e => e.saved_ts, desc: true, cls: 'text-nowrap small', html: e => esc(e.saved) },
                    { label: '', cls: 'text-end text-nowrap', html: e => `<button class="btn btn-sm btn-light" data-edit="${e.id}" title="Edit"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-light" data-del="${e.id}" title="${e.attempts ? 'Has attempts: make it inactive instead' : 'Delete'}" ${e.attempts ? 'disabled' : ''}><i class="bi bi-trash"></i></button>` }
                ],
                csv: [
                    ['ID', e => e.id], ['Course ID', e => e.course], ['Group', e => e.group], ['Exam Master', e => e.master], ['Name', e => e.name],
                    ['Total Questions', e => e.tq], ['Categories', e => e.cats.map(c => c.name + ' (' + c.n + ')').join(', ')], ['Total Duration (min)', e => e.dur],
                    ['Status', e => e.active ? 'Active' : 'Inactive'], ['Language', e => e.lang.join(',')], ['Show Answers', e => yes(e.answers)], ['Restricted', e => yes(e.restricted)],
                    ['Paid', e => yes(e.paid)], ['Section-wise', e => yes(e.section)], ['Mastery Score (%)', e => e.mastery], ['Certification', e => yes(e.cert)], ['Attempts', e => e.attempts], ['Saved', e => e.saved]
                ].map(([label, value]) => ({ label, value })),
                onChange: g => {
                    $('selN').textContent = g.selected.size;
                    $('selBar').hidden = g.selected.size === 0;
                }
            });
            const redraw = () => {
                const n = [$('fCategory'), $('fLanguage'), ...flagSel].filter(s => s.value).length;
                $('moreN').hidden = !n;
                $('moreN').textContent = n;
                grid.refresh();
            };
            $('fGroup').addEventListener('change', () => { fillMasterFilter(); redraw(); });
            ['fMaster', 'fStatus', 'fCategory', 'fLanguage'].forEach(id => $(id).addEventListener('change', redraw));
            flagSel.forEach(s => s.addEventListener('change', redraw));
            $('clearFilters').addEventListener('click', () => {
                ['fGroup', 'fStatus', 'fCategory', 'fLanguage'].forEach(id => $(id).value = '');
                flagSel.forEach(s => s.value = '');
                $('q').value = '';
                fillMasterFilter();
                redraw();
            });
            $('clearSel').addEventListener('click', () => grid.clearSelection());
            $('expAll').addEventListener('click', e => { e.preventDefault(); grid.exportCsv('exams', false); });
            $('expSel').addEventListener('click', e => { e.preventDefault(); grid.exportCsv('exams', true); });

            /* ---------- Add / edit ---------- */
            const modal = new bootstrap.Modal($('examModal'));
            const counts = {}; // category id -> count while editing
            function fillGroups(sel) {
                $('examGroup').innerHTML = opt('', GROUPS.some(g => g.is_active) ? 'Choose a group' : 'Create a group first') +
                    GROUPS.filter(g => g.is_active || String(g.id) === String(sel)).map(g => opt(g.id, g.name + (g.is_active ? '' : ' (inactive)'))).join('');
                $('examGroup').value = sel ? String(sel) : '';
            }
            function fillMasters(gid, sel) {
                const list = MASTERS.filter(m => String(m.group_id) === String(gid) && (m.is_active || String(m.id) === String(sel)));
                $('examMaster').innerHTML = gid ? opt('', list.length ? 'Choose an exam master' : 'No exam master in this group') + list.map(m => opt(m.id, m.name + (m.is_active ? '' : ' (inactive)'))).join('') : opt('', 'Choose a group first');
                $('examMaster').value = sel ? String(sel) : '';
            }
            $('examGroup').addEventListener('change', () => fillMasters($('examGroup').value, ''));

            function drawCats() {
                const q = $('catQ').value.trim().toLowerCase();
                // chosen categories first, then the rest
                const list = CATS.slice().sort((a, b) => ((b.id in counts) - (a.id in counts)) || a.name.localeCompare(b.name));
                $('catList').innerHTML = list.filter(c => (c.id in counts) || !q || c.name.toLowerCase().includes(q)).map(c => {
                    const on = c.id in counts;
                    return `<div class="ex-cat ${on ? 'on' : ''}"><input class="form-check-input m-0" type="checkbox" id="c${c.id}" name="categories[]" value="${c.id}" ${on ? 'checked' : ''}>
                        <label for="c${c.id}">${esc(c.name)} <small>${c.n} active</small></label>
                        ${on ? `<input type="number" min="0" class="form-control form-control-sm" name="question_count[${c.id}]" value="${counts[c.id]}" data-cnt="${c.id}" required title="Questions from ${esc(c.name)}">` : ''}</div>`;
                }).join('') || '<div class="p-3 small text-muted">No category matches.</div>';
                sum();
            }
            function sum() {
                const total = +$('totalQuestions').value || 0;
                const s = Object.values(counts).reduce((a, b) => a + (+b || 0), 0);
                const n = Object.keys(counts).length;
                const over = Object.keys(counts).filter(id => (+counts[id] || 0) > (CATS.find(c => c.id === +id) || { n: Infinity }).n);
                $('sumNote').innerHTML = !n ? '<span class="text-muted">Tick at least one category below.</span>' :
                    (s === total ? `<span class="text-success"><i class="bi bi-check-circle"></i> ${s} questions from ${n} categor${n === 1 ? 'y' : 'ies'}, matching the total.</span>` :
                        `<span class="text-danger"><i class="bi bi-exclamation-circle"></i> The categories add up to ${s}; the total is ${total}.</span>`) +
                    (over.length ? `<div class="text-warning small">${over.length} categor${over.length === 1 ? 'y asks' : 'ies ask'} for more questions than it has.</div>` : '');
            }
            $('catList').addEventListener('change', e => {
                if (e.target.name === 'categories[]') {
                    const id = +e.target.value;
                    if (e.target.checked) counts[id] = 0; else delete counts[id];
                    drawCats();
                    const inp = $('catList').querySelector(`[data-cnt="${id}"]`);
                    if (inp) inp.focus();
                }
            });
            $('catList').addEventListener('input', e => { if (e.target.dataset.cnt) { counts[e.target.dataset.cnt] = e.target.value; sum(); } });
            $('catQ').addEventListener('input', drawCats);
            $('totalQuestions').addEventListener('input', sum);

            function syncCert() {
                const c = $('isCert').checked;
                $('masteryScore').required = c;
                $('msStar').hidden = !c;
                $('msHelp').textContent = c ? 'Required: the score needed to earn the certificate.' : 'Pass mark. Needed for certification courses.';
            }
            $('isCert').addEventListener('change', syncCert);

            function open(e) {
                $('examForm').reset();
                Object.keys(counts).forEach(k => delete counts[k]);
                $('examTitle').textContent = e ? 'Edit exam #' + e.id : 'New exam';
                $('examId').value = e ? e.id : '';
                $('examName').value = e ? e.name : '';
                $('courseId').value = e ? e.course : '';
                $('totalQuestions').value = e ? e.tq : '';
                $('totalDuration').value = e ? e.dur : '';
                $('masteryScore').value = e ? e.mastery : '';
                $('status').value = !e || e.active ? 'true' : 'false';
                fillGroups(e ? e.group_id : '');
                fillMasters(e ? e.group_id : '', e ? e.master_id : '');
                document.querySelectorAll('#langBox input').forEach(i => i.checked = e ? e.lang.includes(i.value) : LANGS.length === 1);
                [['showAnswer', 'answers'], ['isRestricted', 'restricted'], ['isPaid', 'paid'], ['sectionWise', 'section'], ['isCert', 'cert']].forEach(([id, k]) => $(id).checked = e ? e[k] : false);
                if (e) e.cats.forEach(c => counts[c.id] = c.n);
                $('catQ').value = '';
                $('attemptNote').hidden = !(e && e.attempts);
                $('attemptNote').textContent = e && e.attempts ? `${e.attempts} candidate attempt(s) already exist for this exam. Changes apply to new attempts.` : '';
                syncCert();
                drawCats();
                modal.show();
            }
            $('addExamBtn').addEventListener('click', () => open(null));
            $('grid').addEventListener('click', e => {
                const ed = e.target.closest('[data-edit]'), del = e.target.closest('[data-del]');
                if (ed) open(grid.row(ed.dataset.edit));
                if (del) {
                    const x = grid.row(del.dataset.del);
                    if (confirm(`Delete the exam "${x.name}"? This cannot be undone.`)) { $('delId').value = x.id; $('delForm').submit(); }
                }
            });
            $('examForm').addEventListener('submit', e => {
                const total = +$('totalQuestions').value || 0, s = Object.values(counts).reduce((a, b) => a + (+b || 0), 0);
                let err = '';
                if (!Object.keys(counts).length) err = 'Tick at least one category.';
                else if (s !== total) err = `The questions per category add up to ${s}, but the total is ${total}.`;
                else if (!document.querySelector('#langBox input:checked')) err = 'Choose at least one language.';
                if (err) { e.preventDefault(); alert(err); return; }
                setTimeout(() => { $('saveExamBtn').disabled = true; $('saveExamBtn').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…'; }, 0);
            });

            /* ---------- Bulk ---------- */
            const bulkModal = new bootstrap.Modal($('bulkModal'));
            $('bulkGroup').addEventListener('change', () => {
                const g = $('bulkGroup').value;
                $('bulkMaster').innerHTML = opt('', 'No change') + (g ? MASTERS.filter(m => m.is_active && String(m.group_id) === g).map(m => opt(m.id, m.name)).join('') : '');
            });
            $('bulkClear').addEventListener('change', e => { $('bulkMastery').disabled = e.target.checked; if (e.target.checked) $('bulkMastery').value = ''; });
            $('bulkBtn').addEventListener('click', () => {
                $('bulkForm').reset();
                $('bulkMastery').disabled = false;
                $('bulkGroup').innerHTML = opt('', 'No change') + GROUPS.filter(g => g.is_active).map(g => opt(g.id, g.name)).join('');
                $('bulkMaster').innerHTML = opt('', 'No change');
                const rows = grid.chosen();
                $('bulkN').textContent = rows.length;
                $('bulkList').innerHTML = rows.map(r => `<li>#${r.id} ${esc(r.name)}</li>`).join('');
                $('bulkSubmit').disabled = false;
                $('bulkSubmit').textContent = 'Apply to selected exams';
                bulkModal.show();
            });
            $('bulkForm').addEventListener('submit', e => {
                const ch = [];
                const pick = (el, lab) => { if (el.value !== '') ch.push(lab + ': ' + el.options[el.selectedIndex].text); };
                pick($('bulkMaster'), 'Exam master');
                pick($('bulkStatus'), 'Status');
                document.querySelectorAll('#bulkForm select[data-lab]').forEach(s => pick(s, s.dataset.lab));
                if ($('bulkDuration').value.trim()) ch.push('Duration: ' + $('bulkDuration').value + ' min');
                const cert = document.querySelector('[name=bulk_is_certification_course]').value;
                if ($('bulkClear').checked) {
                    if (cert === '1') { e.preventDefault(); alert('Certification courses need a mastery score, so it cannot be removed.'); return; }
                    ch.push('Mastery score: removed');
                } else if ($('bulkMastery').value.trim()) {
                    const v = +$('bulkMastery').value;
                    if (isNaN(v) || v < 0 || v > 100) { e.preventDefault(); alert('Mastery score must be between 0 and 100.'); return; }
                    ch.push('Mastery score: ' + v + '%');
                }
                const langs = [...document.querySelectorAll('#bulkLangs input:checked')].map(i => i.value);
                if (langs.length) ch.push('Languages: ' + langs.join(', '));
                if (!ch.length) { e.preventDefault(); alert('Change at least one field.'); return; }
                const n = grid.selected.size;
                if (!confirm(`Update ${n} exam(s)?\n\n${ch.join('\n')}\n\nAll other fields stay as they are.`)) { e.preventDefault(); return; }
                $('bulkIds').innerHTML = [...grid.selected].map(id => `<input type="hidden" name="exam_ids[]" value="${esc(id)}">`).join('');
                setTimeout(() => { $('bulkSubmit').disabled = true; $('bulkSubmit').textContent = 'Updating…'; }, 0);
            });
        })();
    </script>
</body>

</html>
