<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "../../iexplore/certificate_config.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/* =====================================================================
 * Helpers
 * ===================================================================== */
function eac_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function eac_cert_no($prefix, $examId, $attemptId): string
{
    return sprintf('%s-%04d-%04d', $prefix, (int)$examId, (int)$attemptId);
}

/**
 * Evaluate certificate status for a joined attempt row.
 */
function eac_eval_row(array $row, array $certConfig): array
{
    $isCert = ($row['is_certification_course'] === 't');
    $hasMastery = ($row['mastery_score'] !== null && $row['mastery_score'] !== '');
    $pct = ($row['session_status'] === 'submitted')
        ? certCalculatePercentage($row['score'], $row['total_questions'])
        : null;
    $eligible = certIsEligible(
        $row['session_status'],
        $row['is_certification_course'],
        $row['mastery_score'],
        $row['score'],
        $row['total_questions']
    );

    if ($eligible) {
        $certStatus = 'eligible';
        $certStatusLabel = 'Certificate Issued';
        $certReason = 'Candidate achieved ' . certFormatPercent($pct) . ' (required: ' . certFormatPercent((float)$row['mastery_score']) . ').';
    } elseif ($row['session_status'] !== 'submitted') {
        $certStatus = 'in_progress';
        $certStatusLabel = 'Not Submitted';
        $certReason = 'Exam session status is "' . $row['session_status'] . '".';
    } elseif (!$isCert) {
        $certStatus = 'na';
        $certStatusLabel = 'N/A (Practice)';
        $certReason = 'This exam is not configured as a Certification Course.';
    } elseif (!$hasMastery) {
        $certStatus = 'na';
        $certStatusLabel = 'No Mastery Set';
        $certReason = 'No Mastery Score (%) is configured on this certification course.';
    } else {
        $certStatus = 'not_met';
        $certStatusLabel = 'Mastery Not Met';
        $certReason = 'Achieved ' . ($pct !== null ? certFormatPercent($pct) : 'N/A') . ' (required: ' . certFormatPercent((float)$row['mastery_score']) . ').';
    }

    $certNo = $eligible ? eac_cert_no($certConfig['certificate_prefix'], $row['exam_id'], $row['attempt_id']) : '';

    return [
        'pct'             => $pct,
        'pct_text'        => $pct !== null ? certFormatPercent($pct) : '-',
        'mastery_text'    => $hasMastery ? certFormatPercent((float)$row['mastery_score']) : '-',
        'is_cert'         => $isCert,
        'section_wise'    => ($row['section_wise'] === 't'),
        'eligible'        => $eligible,
        'cert_status'     => $certStatus,
        'cert_label'      => $certStatusLabel,
        'cert_reason'     => $certReason,
        'cert_no'         => $certNo,
        'candidate_name'  => !empty($row['candidate_name'])
            ? $row['candidate_name']
            : explode('@', (string)($row['candidate_email'] ?: 'Candidate'))[0],
    ];
}

$baseSelect = "
    SELECT
        uexam.id AS attempt_id,
        uexam.user_id,
        uexam.score,
        uexam.created_at AS attempt_date,
        s.id AS session_id,
        s.status AS session_status,
        s.session_start,
        e.id AS exam_id,
        e.name AS exam_name,
        e.total_questions,
        e.total_duration,
        e.language,
        e.section_wise,
        e.mastery_score,
        e.is_certification_course,
        e.is_paid,
        e.is_restricted,
        tem.id AS master_id,
        tem.exam_name AS master_name,
        teg.id AS group_id,
        teg.group_name,
        u.name AS candidate_name,
        u.email AS candidate_email,
        u.contact AS candidate_contact,
        u.user_type AS candidate_user_type
    FROM test_user_exams uexam
    JOIN test_exams e ON uexam.exam_id = e.id
    JOIN test_user_sessions s ON s.user_exam_id = uexam.id
    LEFT JOIN test_exam_master tem ON tem.id = e.exam_master_id
    LEFT JOIN test_exam_groups teg ON teg.id = tem.group_id
    LEFT JOIN test_users u ON uexam.user_id = u.id
";

/* =====================================================================
 * ADMIN CERTIFICATE PREVIEW / PRINT (?print_cert=<session_id>)
 * ===================================================================== */
if (isset($_GET['print_cert']) && trim((string)$_GET['print_cert']) !== '') {
    $printSessionId = trim((string)$_GET['print_cert']);
    $res = pg_query_params($con, $baseSelect . " WHERE s.id = $1 LIMIT 1", [$printSessionId]);
    $row = $res ? pg_fetch_assoc($res) : false;

    if (!$row) {
        http_response_code(404);
        echo "Certificate record not found.";
        exit;
    }

    $eval = eac_eval_row($row, $certConfig);
    if (!$eval['eligible']) {
        http_response_code(403);
        echo "This attempt is not eligible for a certificate: " . eac_h($eval['cert_reason']);
        exit;
    }

    $certData = [
        'issuer_name'     => $certConfig['issuer_name'],
        'issuer_tagline'  => $certConfig['issuer_tagline'],
        'portal_name'     => $certConfig['portal_name'],
        'signatory_name'  => $certConfig['signatory_name'],
        'signatory_title' => $certConfig['signatory_title'],
        'logo_path'       => $certConfig['logo_path'],
        'signature_path'  => $certConfig['signature_path'],
        'certificate_no'  => $eval['cert_no'],
        'candidate_name'  => $eval['candidate_name'],
        'exam_name'       => $row['exam_name'],
        'score'           => $row['score'],
        'total_questions' => (int)$row['total_questions'],
        'percentage'      => $eval['pct'],
        'percentage_text' => $eval['pct_text'],
        'mastery_text'    => $eval['mastery_text'],
        'issued_date'     => !empty($row['attempt_date']) ? date('d F Y', strtotime($row['attempt_date'])) : date('d F Y'),
        'back_url'        => basename($_SERVER['PHP_SELF']),
        'back_label'      => 'Back to Verification Portal',
    ];

    $requestedTemplate = isset($_GET['template']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['template']) : '';
    $templateDir = __DIR__ . '/certificate_templates';
    $templateName = ($requestedTemplate !== '' && file_exists($templateDir . '/' . $requestedTemplate . '.php'))
        ? $requestedTemplate
        : preg_replace('/[^a-zA-Z0-9_-]/', '', $certConfig['active_template']);

    $templatePath = $templateDir . '/' . $templateName . '.php';
    if (!file_exists($templatePath)) {
        http_response_code(500);
        echo "Certificate template not found.";
        exit;
    }

    include $templatePath;
    exit;
}

/* =====================================================================
 * CERTIFICATE VERIFIER LOOKUP (?cert_id=...)
 * Accepts: RSSF-CERT-0012-0045, 12-45, session ID, or attempt ID
 * ===================================================================== */
$verifyQuery = trim((string)($_GET['cert_id'] ?? ''));
$verifyResult = null;
$verifyError = null;

if ($verifyQuery !== '') {
    $vRow = false;
    $prefixEsc = preg_quote($certConfig['certificate_prefix'], '/');
    if (preg_match('/^(?:' . $prefixEsc . '-)?(\d+)-(\d+)$/i', $verifyQuery, $m)) {
        $vExamId = (int)$m[1];
        $vAttemptId = (int)$m[2];
        $vr = pg_query_params($con, $baseSelect . " WHERE e.id = $1 AND uexam.id = $2 LIMIT 1", [$vExamId, $vAttemptId]);
        $vRow = $vr ? pg_fetch_assoc($vr) : false;
    } else {
        $vr = pg_query_params(
            $con,
            $baseSelect . " WHERE s.id::text = $1 OR uexam.id::text = $1 LIMIT 1",
            [$verifyQuery]
        );
        $vRow = $vr ? pg_fetch_assoc($vr) : false;
    }

    if (!$vRow) {
        $verifyError = 'No exam attempt or certificate found matching "' . $verifyQuery . '". Please check the Certificate ID, Session ID, or Attempt ID.';
    } else {
        $verifyResult = [
            'row'  => $vRow,
            'eval' => eac_eval_row($vRow, $certConfig),
        ];
    }
}

/* =====================================================================
 * LOAD EXAM ATTEMPTS WITH SERVER-SIDE DATE RANGE
 * ===================================================================== */
$allTime = isset($_GET['all_time']) && $_GET['all_time'] === '1';
$startDate = trim((string)($_GET['start_date'] ?? ''));
$endDate = trim((string)($_GET['end_date'] ?? ''));

if (!$allTime && ($startDate === '' || $endDate === '')) {
    $endDate = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime('-30 days'));
}

$where = [];
$params = [];
$pIdx = 1;

if (!$allTime && $startDate !== '') {
    $where[] = "uexam.created_at >= $" . $pIdx++;
    $params[] = $startDate;
}
if (!$allTime && $endDate !== '') {
    $where[] = "uexam.created_at < $" . $pIdx++;
    $params[] = date('Y-m-d', strtotime($endDate . ' +1 day'));
}

$listSql = $baseSelect;
if ($where) {
    $listSql .= " WHERE " . implode(" AND ", $where);
}
$listSql .= " ORDER BY uexam.created_at DESC";

$result = pg_query_params($con, $listSql, $params);
if (!$result) {
    echo "An error occurred fetching exam attempts: " . eac_h(pg_last_error($con));
    exit;
}

$rows = pg_fetch_all($result) ?: [];

// Compute summary KPIs and filter dropdown lists from loaded rows
$stats = [
    'total'         => count($rows),
    'submitted'     => 0,
    'in_progress'   => 0,
    'cert_attempts' => 0,
    'cert_issued'   => 0,
];
$groupOpts = [];
$masterOpts = [];
$examOpts = [];
$userTypeOpts = [];
$evaluatedRows = [];

foreach ($rows as $r) {
    $ev = eac_eval_row($r, $certConfig);
    $evaluatedRows[] = ['row' => $r, 'eval' => $ev];

    if ($r['session_status'] === 'submitted') {
        $stats['submitted']++;
    } else {
        $stats['in_progress']++;
    }
    if ($ev['is_cert']) {
        $stats['cert_attempts']++;
    }
    if ($ev['eligible']) {
        $stats['cert_issued']++;
    }

    $gid = (string)($r['group_id'] ?? '');
    if ($gid !== '' && !isset($groupOpts[$gid])) {
        $groupOpts[$gid] = $r['group_name'] ?: 'Other';
    }
    $mid = (string)($r['master_id'] ?? '');
    if ($mid !== '' && !isset($masterOpts[$mid])) {
        $masterOpts[$mid] = ['name' => $r['master_name'] ?: 'Other', 'group_id' => $gid];
    }
    $eid = (string)$r['exam_id'];
    if (!isset($examOpts[$eid])) {
        $examOpts[$eid] = $r['exam_name'];
    }
    $ut = trim((string)($r['candidate_user_type'] ?? ''));
    if ($ut !== '') {
        $userTypeOpts[$ut] = $ut;
    }
}

asort($groupOpts, SORT_NATURAL | SORT_FLAG_CASE);
asort($examOpts, SORT_NATURAL | SORT_FLAG_CASE);
ksort($userTypeOpts);
?>

<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());

        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        @media (min-width:767px) {
            .left {
                margin-left: 2%;
            }
        }

        .kpi-card {
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            padding: 1rem 1.15rem;
            background: #fff;
            height: 100%;
        }

        .kpi-label {
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #6c757d;
            margin-bottom: 0.25rem;
        }

        .kpi-value {
            font-size: 1.55rem;
            font-weight: 700;
            line-height: 1.2;
        }

        .filter-bar .form-label {
            font-size: .8rem;
            margin-bottom: .15rem;
            color: #6c757d;
        }

        .verify-box {
            border-left: 4px solid #0d6efd;
            background: #f8faff;
        }
    </style>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">

                    <!-- ===================== KPI SUMMARY CARDS ===================== -->
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-lg-3">
                            <div class="kpi-card">
                                <div class="kpi-label"><i class="bi bi-people me-1"></i>Total Attempts</div>
                                <div class="kpi-value text-dark"><?= (int)$stats['total'] ?></div>
                                <div class="small text-muted"><?= $allTime ? 'All time' : eac_h($startDate) . ' to ' . eac_h($endDate) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="kpi-card">
                                <div class="kpi-label"><i class="bi bi-check2-circle me-1"></i>Submitted / Active</div>
                                <div class="kpi-value text-primary"><?= (int)$stats['submitted'] ?> <span class="fs-6 fw-normal text-muted">/ <?= (int)$stats['in_progress'] ?> open</span></div>
                                <div class="small text-muted">Completed vs active/pending</div>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="kpi-card">
                                <div class="kpi-label"><i class="bi bi-mortarboard me-1"></i>Certification Attempts</div>
                                <div class="kpi-value text-info"><?= (int)$stats['cert_attempts'] ?></div>
                                <div class="small text-muted">Attempts on certification courses</div>
                            </div>
                        </div>
                        <div class="col-6 col-lg-3">
                            <div class="kpi-card">
                                <div class="kpi-label"><i class="bi bi-award me-1"></i>Certificates Issued</div>
                                <div class="kpi-value text-success"><?= (int)$stats['cert_issued'] ?></div>
                                <div class="small text-muted">
                                    <?= $stats['cert_attempts'] > 0 ? round(($stats['cert_issued'] / $stats['cert_attempts']) * 100, 1) . '% pass rate' : 'No certification attempts' ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ===================== CERTIFICATE VERIFIER ===================== -->
                    <div class="card mb-3 verify-box">
                        <div class="card-body pt-3">
                            <h5 class="card-title pb-1"><i class="bi bi-patch-check text-primary me-2"></i>Verify Issued Certificate</h5>
                            <form method="GET" class="row g-2 align-items-end">
                                <?php if ($allTime): ?>
                                    <input type="hidden" name="all_time" value="1">
                                <?php else: ?>
                                    <input type="hidden" name="start_date" value="<?= eac_h($startDate) ?>">
                                    <input type="hidden" name="end_date" value="<?= eac_h($endDate) ?>">
                                <?php endif; ?>
                                <div class="col-md-7 col-lg-6">
                                    <label for="certIdInput" class="form-label small text-muted mb-1">
                                        Enter Certificate ID (e.g. <code><?= eac_h($certConfig['certificate_prefix']) ?>-0012-0045</code>), Session ID, or Attempt ID
                                    </label>
                                    <input type="text" class="form-control" id="certIdInput" name="cert_id"
                                        placeholder="<?= eac_h($certConfig['certificate_prefix']) ?>-0001-0001"
                                        value="<?= eac_h($verifyQuery) ?>">
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-search me-1"></i>Verify Certificate
                                    </button>
                                </div>
                                <?php if ($verifyQuery !== ''): ?>
                                    <div class="col-auto">
                                        <a href="<?= eac_h(basename($_SERVER['PHP_SELF'])) ?>" class="btn btn-outline-secondary">Clear</a>
                                    </div>
                                <?php endif; ?>
                            </form>

                            <?php if ($verifyError): ?>
                                <div class="alert alert-danger mt-3 mb-0">
                                    <i class="bi bi-x-octagon-fill me-2"></i><?= eac_h($verifyError) ?>
                                </div>
                            <?php elseif ($verifyResult):
                                $vr = $verifyResult['row'];
                                $ve = $verifyResult['eval'];
                                $alertClass = $ve['eligible'] ? 'alert-success' : 'alert-warning';
                            ?>
                                <div class="alert <?= $alertClass ?> mt-3 mb-0">
                                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                        <div>
                                            <h6 class="fw-bold mb-1">
                                                <?php if ($ve['eligible']): ?>
                                                    <i class="bi bi-patch-check-fill me-1"></i>VERIFIED &mdash; Valid Certificate (<?= eac_h($ve['cert_no']) ?>)
                                                <?php else: ?>
                                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>NOT ELIGIBLE &mdash; <?= eac_h($ve['cert_label']) ?>
                                                <?php endif; ?>
                                            </h6>
                                            <div class="small mb-2"><?= eac_h($ve['cert_reason']) ?></div>
                                        </div>
                                        <?php if ($ve['eligible']): ?>
                                            <a href="?print_cert=<?= urlencode($vr['session_id']) ?>" target="_blank" class="btn btn-success btn-sm">
                                                <i class="bi bi-printer me-1"></i>View / Print Certificate
                                            </a>
                                        <?php endif; ?>
                                    </div>

                                    <div class="row g-2 small bg-white rounded p-2 border mt-1 text-dark">
                                        <div class="col-md-4"><strong>Candidate:</strong> <?= eac_h($ve['candidate_name']) ?></div>
                                        <div class="col-md-4"><strong>Email:</strong> <?= eac_h($vr['candidate_email'] ?? '-') ?></div>
                                        <div class="col-md-4"><strong>Contact:</strong> <?= eac_h($vr['candidate_contact'] ?? '-') ?></div>
                                        <div class="col-md-4"><strong>Exam:</strong> <?= eac_h($vr['exam_name']) ?></div>
                                        <div class="col-md-4"><strong>Score:</strong> <?= eac_h($vr['score'] ?? '-') ?> / <?= (int)$vr['total_questions'] ?> (<?= eac_h($ve['pct_text']) ?>)</div>
                                        <div class="col-md-4"><strong>Date:</strong> <?= eac_h(date('d/m/Y h:i A', strtotime($vr['attempt_date']))) ?></div>
                                        <div class="col-md-4"><strong>Session ID:</strong> <?= eac_h($vr['session_id']) ?> (<?= eac_h($vr['session_status']) ?>)</div>
                                        <div class="col-md-4"><strong>Attempt ID:</strong> #<?= (int)$vr['attempt_id'] ?></div>
                                        <div class="col-md-4"><strong>Issuer:</strong> <?= eac_h($certConfig['issuer_name']) ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- ===================== EXAM ATTEMPTS & CERTIFICATES TABLE ===================== -->
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-center pt-3 mb-3 gap-2">
                                <h5 class="card-title m-0 p-0">Exam Attempts &amp; Certificate Records</h5>
                                <div class="d-flex gap-2 flex-wrap">
                                    <button type="button" class="btn btn-outline-success btn-sm" id="exportCsvBtn">
                                        <i class="bi bi-download me-1"></i>Export Filtered CSV
                                    </button>
                                </div>
                            </div>

                            <!-- Date Range (Server-side) + Quick Filters (Client-side) -->
                            <div class="card card-body bg-light mb-3 filter-bar">
                                <form method="GET" class="row g-2 align-items-end pb-2 mb-2 border-bottom">
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="startDate">From Date</label>
                                        <input type="date" id="startDate" name="start_date" class="form-control form-control-sm" value="<?= eac_h($startDate) ?>">
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="endDate">To Date</label>
                                        <input type="date" id="endDate" name="end_date" class="form-control form-control-sm" value="<?= eac_h($endDate) ?>">
                                    </div>
                                    <div class="col-auto">
                                        <button type="submit" class="btn btn-primary btn-sm">Load Date Range</button>
                                    </div>
                                    <div class="col-auto">
                                        <a href="?all_time=1" class="btn btn-outline-secondary btn-sm <?= $allTime ? 'active' : '' ?>">Show All Time</a>
                                    </div>
                                </form>

                                <div class="row g-2">
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fGroup">Exam Group</label>
                                        <select id="fGroup" class="form-select form-select-sm">
                                            <option value="">All groups</option>
                                            <?php foreach ($groupOpts as $gid => $gname): ?>
                                                <option value="<?= eac_h($gid) ?>"><?= eac_h($gname) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fMaster">Exam Master</label>
                                        <select id="fMaster" class="form-select form-select-sm">
                                            <option value="">All exam masters</option>
                                            <?php foreach ($masterOpts as $mid => $mdata): ?>
                                                <option value="<?= eac_h($mid) ?>" data-group="<?= eac_h($mdata['group_id']) ?>"><?= eac_h($mdata['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fExam">Exam</label>
                                        <select id="fExam" class="form-select form-select-sm">
                                            <option value="">All exams</option>
                                            <?php foreach ($examOpts as $eid => $ename): ?>
                                                <option value="<?= eac_h($eid) ?>"><?= eac_h($ename) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fSessionStatus">Session Status</label>
                                        <select id="fSessionStatus" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="submitted">Submitted</option>
                                            <option value="active">Active</option>
                                            <option value="pending">Pending</option>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fCourseType">Course Type</label>
                                        <select id="fCourseType" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="cert">Certification Course</option>
                                            <option value="practice">Practice Exam</option>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fCertStatus">Certificate Status</label>
                                        <select id="fCertStatus" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="eligible">Certificate Issued</option>
                                            <option value="not_met">Mastery Not Met</option>
                                            <option value="in_progress">Not Submitted</option>
                                            <option value="na">N/A</option>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fUserType">User Type</label>
                                        <select id="fUserType" class="form-select form-select-sm">
                                            <option value="">All user types</option>
                                            <?php foreach ($userTypeOpts as $ut): ?>
                                                <option value="<?= eac_h($ut) ?>"><?= eac_h($ut) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3 d-flex align-items-end">
                                        <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="clearFiltersBtn">Clear Filters</button>
                                    </div>
                                </div>
                            </div>

                            <!-- DataTable -->
                            <div class="table-responsive">
                                <table class="table table-hover align-middle" id="table-id">
                                    <thead>
                                        <tr>
                                            <th>Certificate ID</th>
                                            <th>Session / Attempt</th>
                                            <th>Candidate</th>
                                            <th>Exam</th>
                                            <th>Status</th>
                                            <th>Score</th>
                                            <th>Certificate</th>
                                            <th>Date Taken</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($evaluatedRows as $item):
                                            $r = $item['row'];
                                            $ev = $item['eval'];
                                            $detailPayload = [
                                                'cert_no'      => $ev['cert_no'] ?: '-',
                                                'cert_label'   => $ev['cert_label'],
                                                'cert_reason'  => $ev['cert_reason'],
                                                'eligible'     => $ev['eligible'],
                                                'session_id'   => $r['session_id'],
                                                'attempt_id'   => $r['attempt_id'],
                                                'status'       => $r['session_status'],
                                                'candidate'    => $ev['candidate_name'],
                                                'email'        => $r['candidate_email'] ?? '-',
                                                'contact'      => $r['candidate_contact'] ?? '-',
                                                'user_type'    => $r['candidate_user_type'] ?? '-',
                                                'exam_name'    => $r['exam_name'],
                                                'group_name'   => $r['group_name'] ?: '-',
                                                'master_name'  => $r['master_name'] ?: '-',
                                                'score'        => ($r['score'] !== null && $r['score'] !== '') ? ($r['score'] . ' / ' . (int)$r['total_questions']) : '-',
                                                'percentage'   => $ev['pct_text'],
                                                'mastery'      => $ev['mastery_text'],
                                                'duration'     => (int)$r['total_duration'] . ' min',
                                                'language'     => $r['language'] ?? '-',
                                                'section_wise' => $ev['section_wise'] ? 'Yes' : 'No',
                                                'cert_course'  => $ev['is_cert'] ? 'Yes' : 'No',
                                                'attempt_date' => date('d/m/Y h:i A', strtotime($r['attempt_date'])),
                                            ];
                                        ?>
                                            <tr data-group-id="<?= eac_h($r['group_id'] ?? '') ?>"
                                                data-master-id="<?= eac_h($r['master_id'] ?? '') ?>"
                                                data-exam-id="<?= eac_h($r['exam_id']) ?>"
                                                data-session-status="<?= eac_h($r['session_status']) ?>"
                                                data-course-type="<?= $ev['is_cert'] ? 'cert' : 'practice' ?>"
                                                data-cert-status="<?= eac_h($ev['cert_status']) ?>"
                                                data-user-type="<?= eac_h($r['candidate_user_type'] ?? '') ?>">
                                                <td>
                                                    <?php if ($ev['eligible']): ?>
                                                        <code class="fw-semibold text-success"><?= eac_h($ev['cert_no']) ?></code>
                                                    <?php else: ?>
                                                        <span class="text-muted">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="small fw-semibold">Sess #<?= eac_h($r['session_id']) ?></div>
                                                    <div class="small text-muted">Attempt #<?= (int)$r['attempt_id'] ?></div>
                                                </td>
                                                <td>
                                                    <div class="fw-semibold"><?= eac_h($ev['candidate_name']) ?></div>
                                                    <div class="small text-muted"><?= eac_h($r['candidate_email'] ?? '-') ?></div>
                                                    <?php if (!empty($r['candidate_contact']) || !empty($r['candidate_user_type'])): ?>
                                                        <div class="small text-muted">
                                                            <?= eac_h($r['candidate_contact'] ?? '') ?>
                                                            <?php if (!empty($r['candidate_user_type'])): ?>
                                                                <span class="badge bg-light text-dark border"><?= eac_h($r['candidate_user_type']) ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="fw-semibold"><?= eac_h($r['exam_name']) ?></div>
                                                    <div class="small text-muted">
                                                        <?= eac_h(trim(($r['group_name'] ?: '') . (!empty($r['master_name']) ? ' / ' . $r['master_name'] : ''))) ?: '-' ?>
                                                    </div>
                                                    <div>
                                                        <?php if ($ev['is_cert']): ?>
                                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Certification</span>
                                                        <?php endif; ?>
                                                        <?php if ($ev['section_wise']): ?>
                                                            <span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle">Section-wise</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <?php
                                                    $stClass = $r['session_status'] === 'submitted' ? 'bg-success' : ($r['session_status'] === 'active' ? 'bg-primary' : 'bg-secondary');
                                                    ?>
                                                    <span class="badge <?= $stClass ?>"><?= eac_h(ucfirst($r['session_status'])) ?></span>
                                                </td>
                                                <td>
                                                    <?php if ($r['session_status'] === 'submitted'): ?>
                                                        <div class="fw-semibold"><?= eac_h($r['score'] ?? '0') ?> / <?= (int)$r['total_questions'] ?></div>
                                                        <div class="small text-muted">
                                                            <?= eac_h($ev['pct_text']) ?>
                                                            <?php if ($ev['mastery_text'] !== '-'): ?>
                                                                &bull; Pass: <?= eac_h($ev['mastery_text']) ?>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <span class="text-muted">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($ev['cert_status'] === 'eligible'): ?>
                                                        <span class="badge bg-success"><i class="bi bi-patch-check me-1"></i>Issued</span>
                                                    <?php elseif ($ev['cert_status'] === 'not_met'): ?>
                                                        <span class="badge bg-warning text-dark">Mastery Not Met</span>
                                                    <?php elseif ($ev['cert_status'] === 'in_progress'): ?>
                                                        <span class="badge bg-light text-secondary border">In Progress</span>
                                                    <?php else: ?>
                                                        <span class="text-muted small"><?= eac_h($ev['cert_label']) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="small"><?= eac_h(date("d/m/Y h:i A", strtotime($r['attempt_date']))) ?></td>
                                                <td>
                                                    <div class="d-flex flex-wrap gap-1">
                                                        <button type="button" class="btn btn-outline-primary btn-sm view-attempt-btn"
                                                            data-details="<?= eac_h(json_encode($detailPayload, JSON_UNESCAPED_UNICODE)) ?>">
                                                            <i class="bi bi-eye"></i>
                                                        </button>
                                                        <?php if ($ev['eligible']): ?>
                                                            <a href="?cert_id=<?= urlencode($ev['cert_no']) ?><?= $allTime ? '&all_time=1' : '&start_date=' . urlencode($startDate) . '&end_date=' . urlencode($endDate) ?>"
                                                                class="btn btn-outline-info btn-sm" title="Verify Certificate">
                                                                <i class="bi bi-patch-check"></i>
                                                            </a>
                                                            <a href="?print_cert=<?= urlencode($r['session_id']) ?>" target="_blank"
                                                                class="btn btn-success btn-sm" title="View / Print Certificate">
                                                                <i class="bi bi-award"></i>
                                                            </a>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <!-- Attempt & Certificate Details Modal -->
    <div class="modal fade" id="attemptDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Attempt &amp; Certificate Details</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="attemptDetailBody"></div>
                <div class="modal-footer">
                    <a href="#" id="modalPrintCertBtn" target="_blank" class="btn btn-success d-none">
                        <i class="bi bi-award me-1"></i>View / Print Certificate
                    </a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            } [c]));

            function cellText(html) {
                const d = document.createElement('div');
                d.innerHTML = html == null ? '' : String(html);
                return d.textContent.replace(/\s+/g, ' ').trim();
            }

            // Custom DataTables filter
            $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                if (settings.nTable.id !== 'table-id') return true;
                const tr = settings.aoData[dataIndex].nTr;
                if (!tr) return true;
                const ds = tr.dataset;

                const g = $('#fGroup').val();
                if (g && ds.groupId !== g) return false;

                const m = $('#fMaster').val();
                if (m && ds.masterId !== m) return false;

                const e = $('#fExam').val();
                if (e && ds.examId !== e) return false;

                const ss = $('#fSessionStatus').val();
                if (ss && ds.sessionStatus !== ss) return false;

                const ct = $('#fCourseType').val();
                if (ct && ds.courseType !== ct) return false;

                const cs = $('#fCertStatus').val();
                if (cs && ds.certStatus !== cs) return false;

                const ut = $('#fUserType').val();
                if (ut && ds.userType !== ut) return false;

                return true;
            });

            const table = $('#table-id').DataTable({
                "order": [],
                "pageLength": 25,
                "columnDefs": [{
                    targets: [-1],
                    orderable: false,
                    searchable: false
                }]
            });

            // Filter Exam Master options by selected Group
            const masterOptions = Array.from(document.querySelectorAll('#fMaster option[value!=""]'));
            $('#fGroup').on('change', function() {
                const g = this.value;
                $('#fMaster').val('');
                masterOptions.forEach(opt => {
                    opt.hidden = Boolean(g && opt.dataset.group !== g);
                });
                table.draw();
            });

            $('#fMaster, #fExam, #fSessionStatus, #fCourseType, #fCertStatus, #fUserType').on('change', function() {
                table.draw();
            });

            $('#clearFiltersBtn').on('click', function() {
                $('#fGroup, #fMaster, #fExam, #fSessionStatus, #fCourseType, #fCertStatus, #fUserType').val('');
                masterOptions.forEach(opt => opt.hidden = false);
                table.search('').draw();
            });

            // Detail modal
            const detailModal = new bootstrap.Modal(document.getElementById('attemptDetailModal'));
            $('#table-id tbody').on('click', '.view-attempt-btn', function() {
                const d = JSON.parse(this.dataset.details);
                const statusBadge = d.eligible ?
                    `<span class="badge bg-success">${esc(d.cert_label)}</span>` :
                    `<span class="badge bg-secondary">${esc(d.cert_label)}</span>`;

                document.getElementById('attemptDetailBody').innerHTML = `
                    <div class="mb-3 p-2 rounded border bg-light">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div><strong>Certificate ID:</strong> <code>${esc(d.cert_no)}</code></div>
                            <div>${statusBadge}</div>
                        </div>
                        <div class="small text-muted mt-1">${esc(d.cert_reason)}</div>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-md-6"><strong>Candidate Name:</strong> ${esc(d.candidate)}</div>
                        <div class="col-md-6"><strong>Email:</strong> ${esc(d.email)}</div>
                        <div class="col-md-6"><strong>Contact:</strong> ${esc(d.contact)}</div>
                        <div class="col-md-6"><strong>User Type:</strong> ${esc(d.user_type)}</div>
                        <div class="col-12"><hr class="my-1"></div>
                        <div class="col-md-6"><strong>Exam:</strong> ${esc(d.exam_name)}</div>
                        <div class="col-md-6"><strong>Group / Master:</strong> ${esc(d.group_name)} / ${esc(d.master_name)}</div>
                        <div class="col-md-6"><strong>Session ID / Attempt ID:</strong> ${esc(d.session_id)} / #${esc(d.attempt_id)}</div>
                        <div class="col-md-6"><strong>Session Status:</strong> ${esc(d.status)}</div>
                        <div class="col-md-6"><strong>Score:</strong> ${esc(d.score)} (${esc(d.percentage)})</div>
                        <div class="col-md-6"><strong>Required Mastery:</strong> ${esc(d.mastery)}</div>
                        <div class="col-md-6"><strong>Certification Course:</strong> ${esc(d.cert_course)}</div>
                        <div class="col-md-6"><strong>Section-wise:</strong> ${esc(d.section_wise)}</div>
                        <div class="col-md-6"><strong>Language / Duration:</strong> ${esc(d.language)} / ${esc(d.duration)}</div>
                        <div class="col-md-6"><strong>Date Taken:</strong> ${esc(d.attempt_date)}</div>
                    </div>
                `;

                const printBtn = document.getElementById('modalPrintCertBtn');
                if (d.eligible) {
                    printBtn.href = '?print_cert=' + encodeURIComponent(d.session_id);
                    printBtn.classList.remove('d-none');
                } else {
                    printBtn.classList.add('d-none');
                }
                detailModal.show();
            });

            // Export filtered CSV
            function csvCell(v) {
                v = String(v == null ? '' : v).trim();
                if (/^[=+@]/.test(v) || /^-\D/.test(v)) v = "'" + v;
                return '"' + v.replace(/"/g, '""') + '"';
            }

            document.getElementById('exportCsvBtn').addEventListener('click', function() {
                const headers = $('#table-id thead th').map(function() {
                    return $(this).text().trim();
                }).get().slice(0, -1); // exclude Actions

                const rows = table.rows({
                    search: 'applied',
                    order: 'applied'
                }).data().toArray();
                if (!rows.length) {
                    alert('No rows match the current filters.');
                    return;
                }

                const lines = [headers.map(csvCell).join(',')];
                rows.forEach(r => lines.push(r.slice(0, -1).map(c => csvCell(cellText(c))).join(',')));

                const blob = new Blob(['\uFEFF' + lines.join('\r\n')], {
                    type: 'text/csv;charset=utf-8;'
                });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'exam_attempts_certificates_' + new Date().toISOString().slice(0, 10) + '.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                URL.revokeObjectURL(url);
            });
        });
    </script>
</body>

</html>