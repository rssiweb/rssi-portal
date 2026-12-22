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
$canTracker = MenuConfig::canAccessPage('holistic_cards.php');
$canPrint   = MenuConfig::canAccessPage('print-holistic.php');

/* Locations for the filter */
$locations = [];
$lr = pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name");
if ($lr) while ($row = pg_fetch_assoc($lr)) $locations[] = $row;

$flash = $_SESSION['hc_flash'] ?? null;
unset($_SESSION['hc_flash']);

/* ---------------- Assign (step 2) ---------------- */
if (($_POST['form-type'] ?? '') === 'assign') {
    $examType = $_POST['exam_type'] ?? '';
    $year     = $_POST['academic_year'] ?? '';
    $teacher  = strtoupper(trim($_POST['teacher_id'] ?? ''));
    $replace  = !empty($_POST['replace_teacher']);
    $students = $_SESSION['hc_filtered'] ?? [];
    $err = null;
    if (!in_array($examType, HC_EXAM_TYPES, true)) $err = 'Please choose the exam.';
    elseif (!in_array($year, hc_academic_years(), true)) $err = 'Please choose the academic year.';
    elseif ($teacher === '') $err = 'Please choose the class teacher.';
    elseif (!$students) $err = 'Please filter the students again.';
    if (!$err) {
        $t = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1 AND filterstatus = 'Active'", [$teacher]);
        if (!$t || !pg_num_rows($t)) $err = 'The selected class teacher is not an active associate.';
    }
    if ($err) {
        $_SESSION['hc_flash'] = ['danger', $err];
    } else {
        $new = $moved = $kept = 0;
        pg_query($con, "BEGIN");
        foreach ($students as $s) {
            $r = pg_query_params($con, "INSERT INTO holistic_cards (exam_type, academic_year, student_id, class, category, location, teacher_id, assigned_by)
                VALUES ($1, $2, $3, $4, $5, $6, $7, $8) ON CONFLICT (exam_type, academic_year, student_id) DO NOTHING",
                [$examType, $year, $s['student_id'], $s['class'], $s['category'], $s['preferredbranch'], $teacher, $associatenumber]);
            if ($r && pg_affected_rows($r) === 1) { $new++; continue; }
            if ($replace) {
                // Already assigned: hand it to the new teacher unless it is already submitted
                $u = pg_query_params($con, "UPDATE holistic_cards SET teacher_id = $1, assigned_by = $2, assigned_on = NOW()
                    WHERE exam_type = $3 AND academic_year = $4 AND student_id = $5 AND status <> 'Submitted' AND teacher_id <> $1",
                    [$teacher, $associatenumber, $examType, $year, $s['student_id']]);
                if ($u && pg_affected_rows($u) === 1) { $moved++; continue; }
            }
            $kept++;
        }
        pg_query($con, "COMMIT");
        $msg = "Assigned $new new card" . ($new === 1 ? '' : 's') . " to " . pg_fetch_result($t, 0, 0) . " ($teacher).";
        if ($moved) $msg .= " Moved $moved card" . ($moved === 1 ? '' : 's') . " from another teacher.";
        if ($kept) $msg .= " $kept already had a card for this exam and " . ($kept === 1 ? 'was' : 'were') . " left as " . ($kept === 1 ? 'it was' : 'they were')
            . ($replace ? ' (submitted, or already with this teacher).' : '. Tick "Move to this teacher" to change their teacher.');
        $_SESSION['hc_flash'] = ['success', $msg];
        unset($_SESSION['hc_filtered']);
    }
    header('Location: holistic_assign.php');
    exit;
}

/* ---------------- Filter students (step 1) ---------------- */
$resultArr = null;
if (($_POST['form-type'] ?? '') === 'filter') {
    $class    = (array)($_POST['class'] ?? []);
    $category = (array)($_POST['category'] ?? []);
    $inc      = (array)($_POST['student_ids'] ?? []);
    $exc      = (array)($_POST['excluded_ids'] ?? []);
    $loc      = array_values(array_filter(array_map('intval', (array)($_POST['location'] ?? []))));
    $where = ["filterstatus = 'Active'"];
    $params = [];
    $add = function ($sql, array $vals) use (&$where, &$params) {
        if (!$vals) return;
        $params[] = '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"', $vals)) . '}';
        $where[] = sprintf($sql, '$' . count($params));
    };
    $add('class = ANY(%s::text[])', $class);
    $add('category = ANY(%s::text[])', $category);
    $add('student_id = ANY(%s::text[])', $inc);
    $add('NOT (student_id = ANY(%s::text[]))', $exc);
    $add('preferredbranch::text = ANY(%s::text[])', $loc);
    if (count($where) > 1) {
        $r = pg_query_params($con, "SELECT student_id, studentname, category, class, preferredbranch FROM rssimyprofile_student WHERE "
            . implode(' AND ', $where) . " ORDER BY class, studentname", $params);
        $resultArr = $r ? (pg_fetch_all($r) ?: []) : [];
        $_SESSION['hc_filtered'] = $resultArr;
    } else {
        $flash = ['warning', 'Choose at least one filter.'];
    }
}

/* Existing cards for the filtered students (any exam this year), to show what is already assigned */
$existing = [];
if ($resultArr) {
    $ids = '{' . implode(',', array_map(fn($s) => '"' . str_replace('"', '', $s['student_id']) . '"', $resultArr)) . '}';
    $er = pg_query_params($con, "SELECT hc.student_id, hc.exam_type, hc.academic_year, hc.status, t.fullname
        FROM holistic_cards hc LEFT JOIN rssimyaccount_members t ON t.associatenumber = hc.teacher_id
        WHERE hc.student_id = ANY($1::text[]) AND hc.academic_year = ANY($2::text[])", [$ids, '{' . implode(',', hc_academic_years()) . '}']);
    if ($er) while ($e = pg_fetch_assoc($er)) $existing[$e['student_id']][] = $e;
}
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
        .asterisk { color: red; margin-left: 3px; }
        .hc-chip { font-size: 11.5px; border-radius: 999px; padding: 1px 8px; background: #eef1f8; color: #4b5675; white-space: nowrap; display: inline-block; margin: 1px 2px; }
        .step { display: inline-flex; width: 26px; height: 26px; border-radius: 50%; background: #4154f1; color: #fff; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; margin-right: 6px; }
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
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <div class="container mt-4">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                    <h4 class="mb-0"><span class="step">1</span>Select students</h4>
                                    <div class="d-flex gap-2">
                                        <?php if ($canTracker): ?><a href="holistic_cards.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-list-check"></i> Holistic card tracker</a><?php endif; ?>
                                        <?php if ($canPrint): ?><a href="print-holistic.php" class="btn btn-outline-secondary btn-sm" target="_blank"><i class="bi bi-printer"></i> Print holistic card</a><?php endif; ?>
                                    </div>
                                </div>
                                <p class="text-muted small">Holistic progress cards are one per student per exam (not subject-wise). Pick the students, the exam and the class teacher who will prepare them.</p>

                                <?php if ($flash): ?>
                                    <div class="alert alert-<?= hc_e($flash[0]) ?>"><?= hc_e($flash[1]) ?></div>
                                <?php endif; ?>

                                <form method="post" class="row g-2 align-items-end mb-4">
                                    <input type="hidden" name="form-type" value="filter">
                                    <div class="col-xl-2 col-lg-3 col-md-4 col-sm-6">
                                        <label for="classes" class="form-label small mb-1">Class</label>
                                        <select class="form-select" id="classes" name="class[]" multiple></select>
                                    </div>
                                    <div class="col-xl-2 col-lg-3 col-md-4 col-sm-6">
                                        <label for="categories" class="form-label small mb-1">Category</label>
                                        <select class="form-select" id="categories" name="category[]" multiple></select>
                                    </div>
                                    <div class="col-xl-3 col-lg-3 col-md-4 col-sm-6">
                                        <label for="student_ids" class="form-label small mb-1">Include Student IDs</label>
                                        <select class="form-select" id="student_ids" name="student_ids[]" multiple></select>
                                    </div>
                                    <div class="col-xl-3 col-lg-3 col-md-4 col-sm-6">
                                        <label for="excluded_ids" class="form-label small mb-1">Exclude Student IDs</label>
                                        <select class="form-select" id="excluded_ids" name="excluded_ids[]" multiple></select>
                                    </div>
                                    <div class="col-xl-2 col-lg-3 col-md-4 col-sm-6">
                                        <label for="locations" class="form-label small mb-1">Location</label>
                                        <select class="form-select" id="locations" name="location[]" multiple>
                                            <?php $selLoc = array_map('strval', (array)($_POST['location'] ?? [])); ?>
                                            <?php foreach ($locations as $loc): ?>
                                                <option value="<?= (int)$loc['id'] ?>" <?= in_array((string)$loc['id'], $selLoc, true) ? 'selected' : '' ?>><?= hc_e($loc['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-xl-2 col-lg-3 col-md-4 col-sm-6">
                                        <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill me-1"></i> Filter</button>
                                    </div>
                                </form>

                                <?php if ($resultArr !== null): ?>
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h5 class="mb-0">Students</h5>
                                        <span>Total: <?= count($resultArr) ?></span>
                                    </div>
                                    <div class="table-responsive mb-4" style="max-height: 420px; overflow:auto;">
                                        <table class="table table-sm table-bordered table-hover align-middle">
                                            <thead class="table-light" style="position: sticky; top: 0;">
                                                <tr><th>Student ID</th><th>Student Name</th><th>Category</th><th>Class</th><th>Holistic cards this year</th></tr>
                                            </thead>
                                            <tbody>
                                                <?php if ($resultArr): foreach ($resultArr as $s): ?>
                                                    <tr>
                                                        <td><?= hc_e($s['student_id']) ?></td>
                                                        <td><?= hc_e($s['studentname']) ?></td>
                                                        <td><?= hc_e($s['category']) ?></td>
                                                        <td><?= hc_e($s['class']) ?></td>
                                                        <td>
                                                            <?php foreach ($existing[$s['student_id']] ?? [] as $e): ?>
                                                                <span class="hc-chip" title="<?= hc_e($e['academic_year'] . ' · ' . $e['status']) ?>"><?= hc_e($e['exam_type']) ?>: <?= hc_e($e['fullname'] ?: '-') ?> (<?= hc_e(strtolower($e['status'])) ?>)</span>
                                                            <?php endforeach; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; else: ?>
                                                    <tr><td colspan="5" class="text-center py-3">No active students match these filters.</td></tr>
                                                <?php endif; ?>
                                            </tbody>
                                        </table>
                                    </div>

                                    <?php if ($resultArr): ?>
                                        <h4 class="mb-3"><span class="step">2</span>Exam and class teacher</h4>
                                        <form method="post" id="assignForm" class="row g-3">
                                            <input type="hidden" name="form-type" value="assign">
                                            <div class="col-md-3">
                                                <label class="form-label" for="exam_type">Exam<span class="asterisk">*</span></label>
                                                <select class="form-select" id="exam_type" name="exam_type" required>
                                                    <option value="" disabled selected>Select exam</option>
                                                    <?php foreach (HC_EXAM_TYPES as $x): ?><option><?= hc_e($x) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label" for="academic_year">Academic year<span class="asterisk">*</span></label>
                                                <select class="form-select" id="academic_year" name="academic_year" required>
                                                    <?php foreach (hc_academic_years() as $y): ?><option><?= hc_e($y) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label" for="teacher_id">Class teacher<span class="asterisk">*</span></label>
                                                <select class="form-select" id="teacher_id" name="teacher_id" required></select>
                                                <div class="form-text">The teacher sees these students under Holistic Cards and in the notification bell.</div>
                                            </div>
                                            <div class="col-md-12">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="replace_teacher" value="1" id="replace_teacher">
                                                    <label class="form-check-label" for="replace_teacher">Move to this teacher if a student already has a card for this exam (cards that are already submitted are never moved)</label>
                                                </div>
                                            </div>
                                            <div class="col-12 text-end">
                                                <button type="submit" class="btn btn-primary" id="assignBtn"><i class="bi bi-person-check"></i> Assign <?= count($resultArr) ?> card<?= count($resultArr) === 1 ? '' : 's' ?></button>
                                            </div>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        $(function() {
            const ajax = (url, min, ph) => ({
                ajax: { url, dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results }), cache: true },
                placeholder: ph, width: '100%', minimumInputLength: min, multiple: true
            });
            $('#student_ids').select2(ajax('fetch_students.php?isActive=true', 2, 'Search by name or ID'));
            $('#excluded_ids').select2(ajax('fetch_students.php?isActive=true', 2, 'Search by name or ID'));
            $('#categories').select2(ajax('fetch_category.php', 1, 'Search by category'));
            $('#classes').select2(ajax('fetch_class.php', 1, 'Search by class'));
            $('#locations').select2({ placeholder: 'Select location(s)', width: '100%' });
            $('#teacher_id').select2({
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isShiftPlanner: true }), processResults: d => ({ results: d.results }), cache: true },
                minimumInputLength: 2, placeholder: 'Search the class teacher', width: '100%'
            });

            // Keep the chosen filters after Filter
            const pre = (sel, vals, url) => (vals || []).forEach(v => $.getJSON(url, { q: v }).then(d => {
                const m = (d.results || []).find(o => o.id == v);
                if (m) $(sel).append(new Option(m.text, m.id, true, true)).trigger('change');
            }));
            pre('#classes', <?= json_encode($_POST['class'] ?? []) ?>, 'fetch_class.php');
            pre('#categories', <?= json_encode($_POST['category'] ?? []) ?>, 'fetch_category.php');
            pre('#student_ids', <?= json_encode($_POST['student_ids'] ?? []) ?>, 'fetch_students.php?isActive=true');
            pre('#excluded_ids', <?= json_encode($_POST['excluded_ids'] ?? []) ?>, 'fetch_students.php?isActive=true');

            $('#assignForm').on('submit', function() {
                $('#assignBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Assigning...');
            });
        });
    </script>
</body>

</html>
