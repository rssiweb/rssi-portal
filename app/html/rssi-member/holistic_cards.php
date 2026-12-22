<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/holistic_util.php';
require_once __DIR__ . '/config/menu_config.php';

$isAdmin = ($role === 'Admin' && $filterstatus === 'Active');
$seeAll = hc_sees_all();   // Admin and Offline Manager see every teacher's cards (read only), as on exam_allotment.php
$canReassign = MenuConfig::canAccessPage('holistic_reassign.php');
$canBulk = $isAdmin || $canReassign;
$canPrint = MenuConfig::canAccessPage('print-holistic.php');
$canAssign = MenuConfig::canAccessPage('holistic_assign.php');
$filterKeys = ['student_id', 'exam_type', 'academic_year', 'class', 'location', 'teacher_id', 'status', 'is_user'];
$backTo = 'holistic_cards.php?' . http_build_query(array_intersect_key($_GET, array_flip($filterKeys)));

/* ---------------- Admin: unlock / lock (one card or many) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['unlock', 'lock'], true)) {
    if (!$isAdmin) {
        $_SESSION['hc_flash'] = ['danger', 'Only Admin can lock or unlock holistic cards.'];
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [$_POST['id'] ?? 0])))));
        $ok = 0;
        $skipped = [];
        foreach ($ids as $cid) {
            if ($_POST['action'] === 'unlock') {
                $r = pg_query_params($con, "UPDATE holistic_cards SET status = 'Draft', unlocked_by = $1, unlocked_on = NOW(), unlock_count = unlock_count + 1
                    WHERE id = $2 AND status = 'Submitted'", [$associatenumber, $cid]);
                if ($r && pg_affected_rows($r) === 1) $ok++;
            } else {
                // Lock = submit on the teacher's behalf; only complete cards can be locked
                $c = hc_load($con, $cid);
                if (!$c || $c['status'] === 'Submitted') continue;
                if ($miss = hc_missing($c)) { $skipped[] = ($c['studentname'] ?: $c['student_id']) . ': ' . implode(', ', $miss); continue; }
                $r = pg_query_params($con, "UPDATE holistic_cards SET status = 'Submitted', submitted_on = NOW(), locked_by = $1, locked_on = NOW()
                    WHERE id = $2 AND status <> 'Submitted'", [$associatenumber, $cid]);
                if ($r && pg_affected_rows($r) === 1) $ok++;
            }
        }
        $verb = $_POST['action'] === 'unlock' ? 'Unlocked' : 'Locked';
        $msg = "$verb $ok card" . ($ok === 1 ? '' : 's') . '.';
        if ($_POST['action'] === 'unlock' && $ok) $msg .= ' The class teachers can edit and submit them again.';
        if ($skipped) $msg .= "\nNot locked because they are incomplete:\n- " . implode("\n- ", $skipped);
        $_SESSION['hc_flash'] = [$ok ? ($skipped ? 'warning' : 'success') : 'danger', $ok || $skipped ? $msg : "Nothing was $verb. Only " . ($_POST['action'] === 'unlock' ? 'submitted' : 'unsubmitted') . ' cards can be ' . strtolower($verb) . '.'];
    }
    header('Location: ' . $backTo);
    exit;
}
$flash = $_SESSION['hc_flash'] ?? null;
unset($_SESSION['hc_flash']);

/* ---------------- Filters (same as exam_allotment.php, without Subject) ---------------- */
$years = hc_academic_years(3);
$studentId = strtoupper(trim($_GET['student_id'] ?? ''));
$exam      = in_array($_GET['exam_type'] ?? '', HC_EXAM_TYPES, true) ? $_GET['exam_type'] : '';
$year      = in_array($_GET['academic_year'] ?? '', $years, true) ? $_GET['academic_year'] : $years[0];
$class     = trim($_GET['class'] ?? '');
$location  = ctype_digit((string)($_GET['location'] ?? '')) ? (string)$_GET['location'] : '';
$teacher   = $seeAll ? strtoupper(trim($_GET['teacher_id'] ?? '')) : '';
$status    = in_array($_GET['status'] ?? '', ['Assigned', 'Draft', 'Submitted', 'open'], true) ? $_GET['status'] : '';
$byStudent = isset($_GET['is_user']);   // "Search by Student ID": exam type not needed
$searched  = $exam !== '' || ($byStudent && $studentId !== '');

$rows = [];
if ($searched) {
    $where = [];
    $params = [];
    $p = function ($v) use (&$params) { $params[] = $v; return '$' . count($params); };
    if ($byStudent && $studentId !== '') {
        $where[] = 'hc.student_id = ' . $p($studentId);
    } else {
        $where[] = 'hc.exam_type = ' . $p($exam);
        $where[] = 'hc.academic_year = ' . $p($year);
        if ($studentId !== '') $where[] = 'hc.student_id = ' . $p($studentId);
    }
    if ($class !== '') $where[] = 'hc.class = ' . $p($class);
    if ($location !== '') $where[] = 'hc.location = ' . $p($location);
    if (!$seeAll) $where[] = 'hc.teacher_id = ' . $p((string)$associatenumber);
    elseif ($teacher !== '') $where[] = 'hc.teacher_id = ' . $p($teacher);
    if ($status === 'open') $where[] = "hc.status <> 'Submitted'";
    elseif ($status !== '') $where[] = 'hc.status = ' . $p($status);

    $r = pg_query_params($con, "SELECT hc.id, hc.exam_type, hc.academic_year, hc.student_id, hc.class, hc.category, hc.status, hc.ratings,
            hc.updated_on, hc.submitted_on, hc.teacher_id, s.studentname, t.fullname AS teacher_name, ol.name AS location_name
        FROM holistic_cards hc
        LEFT JOIN rssimyprofile_student s ON s.student_id = hc.student_id
        LEFT JOIN rssimyaccount_members t ON t.associatenumber = hc.teacher_id
        LEFT JOIN office_locations ol ON ol.id::text = hc.location
        WHERE " . implode(' AND ', $where) . "
        ORDER BY hc.academic_year DESC, hc.exam_type, hc.class, s.studentname", $params);
    if ($r) while ($row = pg_fetch_assoc($r)) $rows[] = $row;
}

// Summary per exam + class
$summary = [];
foreach ($rows as $row) {
    $k = $row['exam_type'] . '|' . $row['class'];
    $summary[$k] ??= ['exam' => $row['exam_type'], 'class' => $row['class'], 'total' => 0, 'Assigned' => 0, 'Draft' => 0, 'Submitted' => 0];
    $summary[$k]['total']++;
    $summary[$k][$row['status']]++;
}

// Dropdowns (as on exam_allotment.php)
$classOpts = [];
$cr = pg_query($con, "SELECT value, class_name FROM school_classes ORDER BY value");
if ($cr) while ($c = pg_fetch_assoc($cr)) $classOpts[] = $c;
$locOpts = [];
$lr = pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name");
if ($lr) while ($l = pg_fetch_assoc($lr)) $locOpts[] = $l;
$teacherName = '';
if ($teacher !== '') {
    $tr = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$teacher]);
    $teacherName = ($tr && pg_num_rows($tr)) ? pg_fetch_result($tr, 0, 0) : '';
}

$qs = fn(array $over) => 'holistic_cards.php?' . http_build_query(array_filter(array_merge(
    ['student_id' => $studentId, 'exam_type' => $exam, 'academic_year' => $year, 'class' => $class, 'location' => $location, 'teacher_id' => $teacher, 'status' => $status, 'is_user' => $byStudent ? '1' : ''], $over), fn($v) => $v !== ''));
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .hc-sum { border: 1px solid #e6e9f2; border-radius: 12px; padding: .7rem .9rem; background: #fff; height: 100%; text-decoration: none; color: inherit; display: block; }
        .hc-sum:hover { border-color: #4154f1; }
        .hc-sum.active { border-color: #4154f1; background: #f5f7ff; }
        .hc-sum .t { font-weight: 600; color: #18214d; }
        .hc-bar { height: 6px; background: #eef0f5; border-radius: 4px; overflow: hidden; display: flex; margin: .45rem 0 .3rem; }
        .hc-bar span { display: block; height: 100%; }
        .hc-prog { font-size: 12px; color: #6b7280; }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dashboard">
            <div class="card">
                <div class="card-body pt-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h5 class="mb-0"><?= $isAdmin ? 'All holistic progress cards' : 'Holistic progress cards assigned to you' ?></h5>
                            <div class="text-muted small">One card per student per exam. Open a student, fill the card, then save a draft or submit it.</div>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if ($canAssign): ?><a href="holistic_assign.php" class="btn btn-sm btn-primary"><i class="bi bi-person-plus"></i> Assign cards</a><?php endif; ?>
                            <?php if ($canPrint): ?><a href="print-holistic.php" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="bi bi-printer"></i> Print holistic card</a><?php endif; ?>
                        </div>
                    </div>

                    <?php if ($flash): ?><div class="alert alert-<?= hc_e($flash[0]) ?>" style="white-space:pre-line"><?= hc_e($flash[1]) ?></div><?php endif; ?>

                    <form method="get" id="filter_form" class="row g-3 align-items-end mb-3">
                        <div class="col-md-3">
                            <label for="student_id" class="form-label">Student ID</label>
                            <input type="text" class="form-control" id="student_id" name="student_id" value="<?= hc_e($studentId) ?>">
                        </div>
                        <div class="col-md-3">
                            <label for="exam_type" class="form-label">Exam Type</label>
                            <select class="form-select" id="exam_type" name="exam_type" <?= $byStudent ? '' : 'required' ?>>
                                <option value="" disabled <?= $exam === '' ? 'selected' : '' ?>>Select Exam Type</option>
                                <?php foreach (HC_EXAM_TYPES as $x): ?><option value="<?= hc_e($x) ?>" <?= $x === $exam ? 'selected' : '' ?>><?= hc_e($x) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="academic_year" class="form-label">Academic Year</label>
                            <select class="form-select" id="academic_year" name="academic_year">
                                <?php foreach ($years as $y): ?><option <?= $y === $year ? 'selected' : '' ?>><?= hc_e($y) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="class" class="form-label">Class</label>
                            <select class="form-select" id="class" name="class">
                                <option value="">All Classes</option>
                                <?php foreach ($classOpts as $c): ?><option value="<?= hc_e($c['value']) ?>" <?= (string)$c['value'] === $class ? 'selected' : '' ?>><?= hc_e($c['class_name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="location" class="form-label">Location</label>
                            <select class="form-select" id="location" name="location">
                                <option value="">All Locations</option>
                                <?php foreach ($locOpts as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (string)$l['id'] === $location ? 'selected' : '' ?>><?= hc_e($l['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($seeAll): ?>
                            <div class="col-md-3">
                                <label for="teacher_id" class="form-label">Teacher ID</label>
                                <select class="form-select" id="teacher_id" name="teacher_id">
                                    <?php if ($teacher !== ''): ?><option value="<?= hc_e($teacher) ?>" selected><?= hc_e(trim($teacherName . ' (' . $teacher . ')')) ?></option><?php endif; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <div class="col-md-3">
                            <label for="status" class="form-label">Status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach (['' => 'All', 'open' => 'Not submitted', 'Assigned' => 'Not started', 'Draft' => 'Draft', 'Submitted' => 'Submitted'] as $k => $t): ?>
                                    <option value="<?= $k ?>" <?= $k === $status ? 'selected' : '' ?>><?= $t ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="is_user" id="is_user" value="1" <?= $byStudent ? 'checked' : '' ?>>
                                <label class="form-check-label" for="is_user" style="font-weight:400">Search by Student ID</label>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-search"></i>&nbsp;Search</button>
                        </div>
                    </form>

                    <?php if (!$searched): ?>
                        <div class="alert alert-info"><i class="bi bi-funnel"></i> Select an exam type and click Search<?= $byStudent ? '' : ', or tick "Search by Student ID" to find one student\'s cards' ?>.</div>
                    <?php endif; ?>

                    <?php if ($summary): ?>
                        <div class="row g-2 mb-3">
                            <?php foreach ($summary as $s):
                                $pct = fn($n) => $s['total'] ? round($n * 100 / $s['total'], 1) : 0; ?>
                                <div class="col-6 col-md-3 col-xl-2">
                                    <a class="hc-sum <?= ($class === (string)$s['class'] && $exam === $s['exam']) ? 'active' : '' ?>" href="<?= hc_e($qs(['class' => (string)$s['class'], 'exam_type' => $s['exam'], 'is_user' => ''])) ?>">
                                        <div class="t"><?= hc_e($s['class'] ?: 'No class') ?></div>
                                        <div class="small text-muted"><?= hc_e($s['exam']) ?></div>
                                        <div class="hc-bar"><span style="width:<?= $pct($s['Submitted']) ?>%;background:#198754"></span><span style="width:<?= $pct($s['Draft']) ?>%;background:#ffc107"></span></div>
                                        <div class="hc-prog"><?= $s['Submitted'] ?>/<?= $s['total'] ?> submitted<?= $s['Draft'] ? ' · ' . $s['Draft'] . ' draft' : '' ?></div>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($canBulk && $rows): ?>
                        <form method="post" action="<?= hc_e($qs([])) ?>" id="bulkForm" class="d-flex flex-wrap align-items-center gap-2 mb-2 p-2 rounded border bg-light">
                            <span class="small" id="bulkCount">None selected</span>
                            <?php if ($isAdmin): ?>
                                <button type="submit" name="action" value="unlock" class="btn btn-sm btn-outline-warning bulk-btn" disabled title="Submitted cards go back to draft for the teacher"><i class="bi bi-unlock"></i> Unlock selected</button>
                                <button type="submit" name="action" value="lock" class="btn btn-sm btn-outline-success bulk-btn" disabled title="Complete cards are submitted on the teacher's behalf"><i class="bi bi-lock"></i> Lock selected</button>
                            <?php endif; ?>
                            <?php if ($canReassign): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary bulk-btn" id="bulkReassign" disabled title="Give the selected cards to another class teacher"><i class="bi bi-arrow-left-right"></i> Reassign selected</button>
                            <?php endif; ?>
                            <span class="small text-muted ms-auto">Select cards in the list, then choose an action.</span>
                        </form>
                    <?php endif; ?>
                    <?php if ($searched): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead class="table-light">
                                <tr>
                                    <?php if ($canBulk): ?><th style="width:32px"><input type="checkbox" class="form-check-input" id="select_all" title="Select all"></th><?php endif; ?>
                                    <th>Student</th><th>Class</th><th>Exam</th>
                                    <?php if ($seeAll): ?><th>Class teacher</th><?php endif; ?>
                                    <th>Progress</th><th>Status</th><th>Last update</th><th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$rows): ?>
                                    <tr><td colspan="9" class="text-center text-muted py-4"><?= $seeAll ? 'No holistic cards match these filters.' : 'No holistic cards are assigned to you for these filters.' ?></td></tr>
                                <?php endif; ?>
                                <?php foreach ($rows as $row):
                                    [$done, $total] = hc_progress(json_decode($row['ratings'] ?: '{}', true) ?: []);
                                    $mine = (string)$row['teacher_id'] === (string)$associatenumber; ?>
                                    <tr>
                                        <?php if ($canBulk): ?><td><input type="checkbox" class="form-check-input row-check" value="<?= (int)$row['id'] ?>" data-status="<?= hc_e($row['status']) ?>" data-name="<?= hc_e($row['studentname'] ?: $row['student_id']) ?>" aria-label="Select <?= hc_e($row['studentname'] ?: $row['student_id']) ?>"></td><?php endif; ?>
                                        <td><strong><?= hc_e($row['studentname'] ?: $row['student_id']) ?></strong><div class="small text-muted"><?= hc_e($row['student_id']) ?><?= $row['location_name'] ? ' · ' . hc_e($row['location_name']) : '' ?></div></td>
                                        <td><?= hc_e($row['class']) ?><div class="small text-muted"><?= hc_e($row['category']) ?></div></td>
                                        <td><?= hc_e($row['exam_type']) ?><div class="small text-muted"><?= hc_e($row['academic_year']) ?></div></td>
                                        <?php if ($seeAll): ?><td><?= hc_e($row['teacher_name'] ?: $row['teacher_id']) ?><div class="small text-muted"><?= hc_e($row['teacher_id']) ?></div></td><?php endif; ?>
                                        <td style="min-width:110px">
                                            <div class="hc-bar mb-1"><span style="width:<?= $total ? round($done * 100 / $total) : 0 ?>%;background:#4154f1"></span></div>
                                            <span class="hc-prog"><?= $done ?>/<?= $total ?> rated</span>
                                        </td>
                                        <td><?= hc_status_badge($row['status']) ?></td>
                                        <td class="small text-muted"><?= $row['submitted_on'] ? 'Submitted ' . hc_e(date('d M, g:i A', strtotime($row['submitted_on']))) : ($row['updated_on'] ? hc_e(date('d M, g:i A', strtotime($row['updated_on']))) : '-') ?></td>
                                        <td class="text-end text-nowrap">
                                            <a href="holistic_card_edit.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm <?= ($mine && $row['status'] !== 'Submitted') ? 'btn-primary' : 'btn-outline-primary' ?>">
                                                <?= ($mine && $row['status'] !== 'Submitted') ? '<i class="bi bi-pencil-square"></i> ' . ($row['status'] === 'Assigned' ? 'Start' : 'Continue') : '<i class="bi bi-eye"></i> View' ?>
                                            </a>
                                            <?php if ($row['status'] === 'Submitted' && $canPrint): ?>
                                                <a href="print-holistic.php?<?= hc_e(http_build_query(['student_id' => $row['student_id'], 'exam_type' => $row['exam_type'], 'academic_year' => $row['academic_year']])) ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="Print"><i class="bi bi-printer"></i></a>
                                            <?php endif; ?>
                                            <?php if ($canReassign && $row['status'] !== 'Submitted'): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary row-reassign" data-id="<?= (int)$row['id'] ?>" data-name="<?= hc_e($row['studentname'] ?: $row['student_id']) ?>" title="Reassign to another class teacher"><i class="bi bi-arrow-left-right"></i></button>
                                            <?php endif; ?>
                                            <?php if ($isAdmin && $row['status'] === 'Submitted'): ?>
                                                <form method="post" action="<?= hc_e($qs([])) ?>" class="d-inline" onsubmit="return confirm('Unlock this card so the class teacher can edit it again?');">
                                                    <input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                                    <button class="btn btn-sm btn-outline-warning" title="Unlock for corrections"><i class="bi bi-unlock"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($canReassign): ?>
        <!-- Reassign to another class teacher (holistic_reassign.php) -->
        <div class="modal fade" id="reassignModal" tabindex="-1" aria-labelledby="reassignTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="post" action="holistic_reassign.php" id="reassignForm">
                        <input type="hidden" name="back" value="<?= hc_e($qs([])) ?>">
                        <div id="reassignIds"></div>
                        <div class="modal-header">
                            <h5 class="modal-title" id="reassignTitle">Reassign cards</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-2" id="reassignSummary"></p>
                            <ul class="small text-muted mb-3" id="reassignList" style="max-height:160px;overflow:auto"></ul>
                            <label class="form-label" for="reassign_teacher">New class teacher</label>
                            <select class="form-select" id="reassign_teacher" name="teacher_id" required></select>
                            <div class="form-text">Drafts move with everything already filled in. Submitted cards are not moved; unlock them first.</div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary" id="reassignBtn"><i class="bi bi-arrow-left-right"></i> Reassign</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($seeAll || $canReassign): ?>
        <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
        <script>
            $('#reassign_teacher').select2({
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results }), cache: true },
                minimumInputLength: 2, placeholder: 'Search the class teacher', width: '100%', dropdownParent: $('#reassignModal')
            });
            $('#teacher_id').select2({
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results }), cache: true },
                minimumInputLength: 2, placeholder: 'Select associate', allowClear: true, width: '100%'
            });
        </script>
    <?php endif; ?>
    <script>
        // "Search by Student ID": the exam type is not needed
        (function() {
            const cb = document.getElementById('is_user'), et = document.getElementById('exam_type'), sid = document.getElementById('student_id');
            const sync = () => { et.required = !cb.checked; sid.required = cb.checked; };
            cb.addEventListener('change', sync); sync();
        })();
        <?php if ($canBulk): ?>
        // Bulk lock / unlock (Admin) and reassign (Access Panel)
        (function() {
            const form = document.getElementById('bulkForm');
            if (!form) return;
            const boxes = () => Array.from(document.querySelectorAll('.row-check'));
            const all = document.getElementById('select_all');
            const btn = v => form.querySelector('[value="' + v + '"]');
            function sync() {
                const sel = boxes().filter(b => b.checked);
                const sub = sel.filter(b => b.dataset.status === 'Submitted').length;
                document.getElementById('bulkCount').textContent = sel.length ? sel.length + ' selected (' + sub + ' submitted, ' + (sel.length - sub) + ' not submitted)' : 'None selected';
                if (btn('unlock')) btn('unlock').disabled = !sub;
                if (btn('lock')) btn('lock').disabled = !(sel.length - sub);
                const ra = document.getElementById('bulkReassign');
                if (ra) ra.disabled = !(sel.length - sub);
                all.checked = sel.length > 0 && sel.length === boxes().length;
                all.indeterminate = sel.length > 0 && sel.length < boxes().length;
            }
            all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); sync(); });
            document.addEventListener('change', e => { if (e.target.classList.contains('row-check')) sync(); });
            form.addEventListener('submit', e => {
                const action = e.submitter ? e.submitter.value : '';
                const sel = boxes().filter(b => b.checked && (action === 'unlock' ? b.dataset.status === 'Submitted' : b.dataset.status !== 'Submitted'));
                const msg = action === 'unlock'
                    ? 'Unlock ' + sel.length + ' submitted card(s)? The class teachers will be able to edit them again.'
                    : 'Lock ' + sel.length + ' card(s)? Complete cards are submitted on the teacher\'s behalf; incomplete ones are skipped.';
                if (!sel.length || !confirm(msg)) { e.preventDefault(); return; }
                form.querySelectorAll('input[name="ids[]"], input[name="action"]').forEach(i => i.remove());
                sel.forEach(b => { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'ids[]'; h.value = b.value; form.appendChild(h); });
                const a = document.createElement('input'); a.type = 'hidden'; a.name = 'action'; a.value = action; form.appendChild(a);
            });
            sync();

            // Reassign: selected cards (bulk) or one row
            const modalEl = document.getElementById('reassignModal');
            function openReassign(cards) {
                if (!modalEl || !cards.length) return;
                document.getElementById('reassignIds').innerHTML = cards.map(c => '<input type="hidden" name="ids[]" value="' + parseInt(c.id, 10) + '">').join('');
                document.getElementById('reassignTitle').textContent = 'Reassign ' + cards.length + ' card' + (cards.length === 1 ? '' : 's');
                document.getElementById('reassignSummary').textContent = 'These cards will move to the class teacher you choose:';
                const ul = document.getElementById('reassignList');
                ul.innerHTML = '';
                cards.forEach(c => { const li = document.createElement('li'); li.textContent = c.name; ul.appendChild(li); });
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
            const ra = document.getElementById('bulkReassign');
            if (ra) ra.addEventListener('click', () => openReassign(boxes().filter(b => b.checked && b.dataset.status !== 'Submitted').map(b => ({ id: b.value, name: b.dataset.name }))));
            document.querySelectorAll('.row-reassign').forEach(b => b.addEventListener('click', () => openReassign([{ id: b.dataset.id, name: b.dataset.name }])));
            const rf = document.getElementById('reassignForm');
            if (rf) rf.addEventListener('submit', e => {
                if (!document.getElementById('reassign_teacher').value) { e.preventDefault(); alert('Please choose the new class teacher.'); return; }
                const b = document.getElementById('reassignBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Reassigning...';
            });
        })();
        <?php endif; ?>
    </script>
</body>

</html>
