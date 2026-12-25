<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

$iexploreDir = realpath(__DIR__ . '/../iexplore');

if ($iexploreDir === false || !is_file($iexploreDir . '/certificate_config.php')) {
    http_response_code(500);
    echo "Could not locate iexplore/certificate_config.php. Looked for: "
        . htmlspecialchars(__DIR__ . '/../iexplore/certificate_config.php');
    exit;
}

require_once $iexploreDir . '/certificate_config.php';
require_once __DIR__ . '/../../util/iexplore_media.php';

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

function eac_eval_row(array $row, array $certConfig): array
{
    $isCert     = ($row['is_certification_course'] === 't');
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
        $certStatus      = 'eligible';
        $certStatusLabel = 'Certificate Issued';
        $certReason      = 'Candidate achieved ' . certFormatPercent($pct) . ' (required: ' . certFormatPercent((float)$row['mastery_score']) . ').';
    } elseif ($row['session_status'] !== 'submitted') {
        $certStatus      = 'in_progress';
        $certStatusLabel = 'Not Submitted';
        $certReason      = 'Exam session status is "' . $row['session_status'] . '".';
    } elseif (!$isCert) {
        $certStatus      = 'na';
        $certStatusLabel = 'N/A (Practice)';
        $certReason      = 'This exam is not configured as a Certification Course.';
    } elseif (!$hasMastery) {
        $certStatus      = 'na';
        $certStatusLabel = 'No Mastery Set';
        $certReason      = 'No Mastery Score (%) is configured on this certification course.';
    } else {
        $certStatus      = 'not_met';
        $certStatusLabel = 'Mastery Not Met';
        $certReason      = 'Achieved ' . ($pct !== null ? certFormatPercent($pct) : 'N/A')
            . ' (required: ' . certFormatPercent((float)$row['mastery_score']) . ').';
    }

    $certNo = $eligible ? eac_cert_no($certConfig['certificate_prefix'], $row['exam_id'], $row['attempt_id']) : '';

    return [
        'pct'            => $pct,
        'pct_text'       => $pct !== null ? certFormatPercent($pct) : '-',
        'mastery_text'   => $hasMastery ? certFormatPercent((float)$row['mastery_score']) : '-',
        'is_cert'        => $isCert,
        'section_wise'   => ($row['section_wise'] === 't'),
        'eligible'       => $eligible,
        'cert_status'    => $certStatus,
        'cert_label'     => $certStatusLabel,
        'cert_reason'    => $certReason,
        'cert_no'        => $certNo,
        'candidate_name' => !empty($row['candidate_name'])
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
        s.auth_code AS session_otp,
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
        u.user_type AS candidate_user_type" . (qb_has_table($con, 'test_exam_feedback') ? ",
        f.rating AS fb_rating, f.difficulty AS fb_difficulty, f.issues AS fb_issues, f.comments AS fb_comments, f.updated_at AS fb_date" : ",
        NULL AS fb_rating, NULL AS fb_difficulty, NULL AS fb_issues, NULL AS fb_comments, NULL AS fb_date") . "
    FROM test_user_exams uexam
    JOIN test_exams e ON uexam.exam_id = e.id
    JOIN test_user_sessions s ON s.user_exam_id = uexam.id
    LEFT JOIN test_exam_master tem ON tem.id = e.exam_master_id
    LEFT JOIN test_exam_groups teg ON teg.id = tem.group_id
    LEFT JOIN test_users u ON uexam.user_id = u.id" . (qb_has_table($con, 'test_exam_feedback') ? "
    LEFT JOIN test_exam_feedback f ON f.user_exam_id = uexam.id" : "") . "
";

/* =====================================================================
 * ADMIN CERTIFICATE PREVIEW / PRINT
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

    function eac_resolve_asset(string $raw, string $iexploreDir): string
    {
        $raw = trim($raw);
        if ($raw === '') return '';
        if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:')) return $raw;

        $raw = str_replace('\\', '/', $raw);          // Windows slashes -> /
        if ($raw[0] === '/') return is_file($raw) ? $raw : '';

        $abs = $iexploreDir . '/' . ltrim($raw, '/');
        return is_file($abs) ? $abs : '';
    }

    $certData = [
        'issuer_name'     => $certConfig['issuer_name'],
        'issuer_tagline'  => $certConfig['issuer_tagline'],
        'portal_name'     => $certConfig['portal_name'],
        'signatory_name'  => $certConfig['signatory_name'],
        'signatory_title' => $certConfig['signatory_title'],
        'logo_path'      => eac_resolve_asset((string)$certConfig['logo_path'],      $iexploreDir),
        'signature_path' => eac_resolve_asset((string)$certConfig['signature_path'], $iexploreDir),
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
    $templateDir = $iexploreDir . '/certificate_templates';
    $templateName = ($requestedTemplate !== '' && file_exists($templateDir . '/' . $requestedTemplate . '.php'))
        ? $requestedTemplate
        : preg_replace('/[^a-zA-Z0-9_-]/', '', $certConfig['active_template']);

    $templatePath = $templateDir . '/' . $templateName . '.php';
    if (!file_exists($templatePath)) {
        http_response_code(500);
        echo "Certificate template not found. Looked for: " . htmlspecialchars($templatePath);
        exit;
    }

    include $templatePath;
    exit;
}

/* =====================================================================
 * CERTIFICATE VERIFIER LOOKUP
 * ===================================================================== */
$verifyQuery  = trim((string)($_GET['cert_id'] ?? ''));
$verifyResult = null;
$verifyError  = null;

if ($verifyQuery !== '') {
    $vRow = false;
    $prefixEsc = preg_quote($certConfig['certificate_prefix'], '/');
    if (preg_match('/^(?:' . $prefixEsc . '-)?(\d+)-(\d+)$/i', $verifyQuery, $m)) {
        $vExamId    = (int)$m[1];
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
        $verifyResult = ['row' => $vRow, 'eval' => eac_eval_row($vRow, $certConfig)];
    }
}

/* =====================================================================
 * LOAD EXAM ATTEMPTS WITH SERVER-SIDE DATE RANGE
 * ===================================================================== */
$allTime   = isset($_GET['all_time']) && $_GET['all_time'] === '1';
$startDate = trim((string)($_GET['start_date'] ?? ''));
$endDate   = trim((string)($_GET['end_date'] ?? ''));

if (!$allTime && ($startDate === '' || $endDate === '')) {
    $endDate   = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime('-30 days'));
}

$where  = [];
$params = [];
$pIdx   = 1;

if (!$allTime && $startDate !== '') {
    $where[]  = "uexam.created_at >= $" . $pIdx++;
    $params[] = $startDate;
}
if (!$allTime && $endDate !== '') {
    $where[]  = "uexam.created_at < $" . $pIdx++;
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

$stats = [
    'total'         => count($rows),
    'submitted'     => 0,
    'in_progress'   => 0,
    'cert_attempts' => 0,
    'cert_issued'   => 0,
];
$groupOpts    = [];
$masterOpts   = [];
$examOpts     = [];
$userTypeOpts = [];
$evaluatedRows = [];

foreach ($rows as $r) {
    $ev = eac_eval_row($r, $certConfig);
    $evaluatedRows[] = ['row' => $r, 'eval' => $ev];

    if ($r['session_status'] === 'submitted') $stats['submitted']++;
    else                                     $stats['in_progress']++;
    if ($ev['is_cert'])  $stats['cert_attempts']++;
    if ($ev['eligible']) $stats['cert_issued']++;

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
    if ($ut !== '') $userTypeOpts[$ut] = $ut;
}

asort($groupOpts, SORT_NATURAL | SORT_FLAG_CASE);
asort($examOpts,  SORT_NATURAL | SORT_FLAG_CASE);
ksort($userTypeOpts);
?>
<?php
/* Rows for the page (plain values only; the browser builds the table) */
$data = [];
foreach ($evaluatedRows as $item) {
    $r = $item['row'];
    $ev = $item['eval'];
    $ts = strtotime($r['attempt_date']);
    $data[] = [
        'key' => (string) $r['session_id'],
        'attempt' => (int) $r['attempt_id'], 'session' => (string) $r['session_id'], 'status' => (string) $r['session_status'],
        'auth' => (string) ($r['session_otp'] ?? ''),
        'name' => $ev['candidate_name'], 'email' => (string) ($r['candidate_email'] ?? ''), 'contact' => (string) ($r['candidate_contact'] ?? ''), 'utype' => (string) ($r['candidate_user_type'] ?? ''),
        'exam_id' => (string) $r['exam_id'], 'exam' => (string) $r['exam_name'],
        'group_id' => (string) ($r['group_id'] ?? ''), 'group' => (string) ($r['group_name'] ?? ''),
        'master_id' => (string) ($r['master_id'] ?? ''), 'master' => (string) ($r['master_name'] ?? ''),
        'score' => ($r['score'] !== null && $r['score'] !== '') ? (string) $r['score'] : '', 'tq' => (int) $r['total_questions'],
        'pct' => $ev['pct'], 'pct_t' => $ev['pct_text'], 'mastery' => $ev['mastery_text'],
        'dur' => (int) $r['total_duration'], 'lang' => (string) ($r['language'] ?? ''),
        'cert' => $ev['is_cert'], 'section' => $ev['section_wise'],
        'cs' => $ev['cert_status'], 'cs_label' => $ev['cert_label'], 'reason' => $ev['cert_reason'], 'no' => $ev['cert_no'],
        'ts' => $ts, 'date' => date('d M Y, g:i a', $ts),
        'fb' => $r['fb_rating'] !== null ? (int) $r['fb_rating'] : null,
        'fb_diff' => (string) ($r['fb_difficulty'] ?? ''),
        'fb_issues' => ($r['fb_issues'] ?? '{}') === '{}' || $r['fb_issues'] === null ? [] : str_getcsv(trim($r['fb_issues'], '{}')),
        'fb_text' => (string) ($r['fb_comments'] ?? ''),
        'fb_date' => $r['fb_date'] ? date('d M Y', strtotime($r['fb_date'])) : '',
    ];
}
$fbReady = qb_has_table($con, 'test_exam_feedback');

/* Feedback summary per exam (for the attempts loaded on this page) */
$fbByExam = [];
foreach ($data as $d) {
    if ($d['fb'] === null) continue;
    $k = $d['exam_id'];
    $x = &$fbByExam[$k];
    $x = $x ?? ['exam_id' => $k, 'exam' => $d['exam'], 'n' => 0, 'sum' => 0, 'stars' => [1 => 0, 0, 0, 0, 0], 'diff' => ['easy' => 0, 'right' => 0, 'hard' => 0], 'issues' => [], 'comments' => 0, 'attempts' => 0];
    $x['n']++;
    $x['sum'] += $d['fb'];
    $x['stars'][$d['fb']]++;
    if (isset($x['diff'][$d['fb_diff']])) $x['diff'][$d['fb_diff']]++;
    foreach ($d['fb_issues'] as $i) $x['issues'][$i] = ($x['issues'][$i] ?? 0) + 1;
    if ($d['fb_text'] !== '') $x['comments']++;
    unset($x);
}
foreach ($data as $d) if (isset($fbByExam[$d['exam_id']]) && $d['status'] === 'submitted') $fbByExam[$d['exam_id']]['attempts']++;
usort($fbByExam, fn($a, $b) => $b['n'] <=> $a['n']);
$fbTotal = array_sum(array_column($fbByExam, 'n'));
$fbAvg = $fbTotal ? round(array_sum(array_column($fbByExam, 'sum')) / $fbTotal, 1) : null;
$fbStars = fn($v) => str_repeat('★', (int) round($v)) . '<span style="color:#d0d5dd">' . str_repeat('★', 5 - (int) round($v)) . '</span>';
$rangeQs = $allTime ? 'all_time=1' : 'start_date=' . urlencode($startDate) . '&end_date=' . urlencode($endDate);
$J = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0);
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
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .ea-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ea-bar .form-select, .ea-bar .form-control { width: auto; min-width: 140px; }
        .ea-bar .ea-q { flex: 1 1 220px; }
        .ea-sub { display: block; color: var(--rm-sub); font-size: .8rem; }
        .ea-tag { border: 1px solid var(--rm-line); border-radius: 999px; padding: 0 8px; font-size: .72rem; color: var(--rm-sub); white-space: nowrap; }
        .ea-tag.on { border-color: #cfdcf8; background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ea-verify { border-left: 3px solid var(--rm-brand); }
        .ea-dl { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 8px 18px; font-size: .88rem; }
        .ea-dl div span { display: block; color: var(--rm-sub); font-size: .74rem; text-transform: uppercase; letter-spacing: .03em; }
        .ea-bar2 { height: 6px; border-radius: 4px; background: #eef1f6; overflow: hidden; margin-top: 3px; width: 90px; }
        .ea-bar2 i { display: block; height: 100%; background: var(--rm-brand); }
        .ea-bar2 i.ok { background: var(--rm-ok); }
        .ea-bar2 i.no { background: #e0a43a; }
        .ea-stars { color: #f5a623; letter-spacing: 1px; white-space: nowrap; }
        .fb-tbl td { vertical-align: middle; font-size: .88rem; }
        .fb-split { display: flex; height: 8px; border-radius: 4px; overflow: hidden; width: 120px; background: #eef1f6; }
        .fb-split i { display: block; height: 100%; }
        .fb-quote { border-left: 3px solid var(--rm-line); padding: 2px 10px; margin: 6px 0; font-size: .88rem; white-space: pre-line; }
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
            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Attempts</div><div class="v"><?= (int) $stats['total'] ?></div><div class="n"><?= $allTime ? 'All time' : eac_h(date('d M Y', strtotime($startDate))) . ' – ' . eac_h(date('d M Y', strtotime($endDate))) ?></div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Submitted</div><div class="v"><?= (int) $stats['submitted'] ?></div><div class="n"><?= (int) $stats['in_progress'] ?> still open</div></div>
                <div class="rm-stat"><i class="bi bi-mortarboard"></i><div class="k">On certification courses</div><div class="v"><?= (int) $stats['cert_attempts'] ?></div><div class="n">Attempts that can earn a certificate</div></div>
                <div class="rm-stat hl"><i class="bi bi-award"></i><div class="k">Certificates issued</div><div class="v"><?= (int) $stats['cert_issued'] ?></div><div class="n"><?= $stats['cert_attempts'] > 0 ? round(($stats['cert_issued'] / $stats['cert_attempts']) * 100, 1) . '% pass rate' : 'No certification attempts' ?></div></div>
            </div>

            <!-- Verify a certificate -->
            <div class="card ea-verify">
                <div class="card-body">
                    <h5 class="card-title"><i class="bi bi-patch-check text-primary"></i> Check a certificate</h5>
                    <form method="GET" class="row g-2 align-items-end">
                        <?php if ($allTime): ?><input type="hidden" name="all_time" value="1"><?php else: ?><input type="hidden" name="start_date" value="<?= eac_h($startDate) ?>"><input type="hidden" name="end_date" value="<?= eac_h($endDate) ?>"><?php endif; ?>
                        <div class="col-md-7 col-lg-6">
                            <label for="certIdInput" class="form-label small text-muted mb-1">Certificate ID (like <code><?= eac_h($certConfig['certificate_prefix']) ?>-0012-0045</code>), session ID or attempt ID</label>
                            <input type="text" class="form-control" id="certIdInput" name="cert_id" placeholder="<?= eac_h($certConfig['certificate_prefix']) ?>-0001-0001" value="<?= eac_h($verifyQuery) ?>">
                        </div>
                        <div class="col-auto"><button class="btn btn-primary"><i class="bi bi-search"></i> Check</button></div>
                        <?php if ($verifyQuery !== ''): ?><div class="col-auto"><a href="?<?= eac_h($rangeQs) ?>" class="btn btn-light">Clear</a></div><?php endif; ?>
                    </form>

                    <?php if ($verifyError): ?>
                        <div class="alert alert-danger mt-3 mb-0"><i class="bi bi-x-octagon"></i> <?= eac_h($verifyError) ?></div>
                    <?php elseif ($verifyResult):
                        $vr = $verifyResult['row'];
                        $ve = $verifyResult['eval']; ?>
                        <div class="alert <?= $ve['eligible'] ? 'alert-success' : 'alert-warning' ?> mt-3 mb-0">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                <div>
                                    <b><?php if ($ve['eligible']): ?><i class="bi bi-patch-check-fill"></i> Valid certificate · <?= eac_h($ve['cert_no']) ?><?php else: ?><i class="bi bi-exclamation-triangle-fill"></i> No certificate · <?= eac_h($ve['cert_label']) ?><?php endif; ?></b>
                                    <div class="small"><?= eac_h($ve['cert_reason']) ?></div>
                                </div>
                                <?php if ($ve['eligible']): ?><a href="?print_cert=<?= urlencode($vr['session_id']) ?>" target="_blank" class="btn btn-success btn-sm"><i class="bi bi-printer"></i> View / print</a><?php endif; ?>
                            </div>
                            <div class="ea-dl bg-white rounded border p-3 mt-2 text-dark">
                                <div><span>Candidate</span><?= eac_h($ve['candidate_name']) ?></div>
                                <div><span>Email</span><?= eac_h($vr['candidate_email'] ?? '-') ?></div>
                                <div><span>Contact</span><?= eac_h($vr['candidate_contact'] ?? '-') ?></div>
                                <div><span>Exam</span><?= eac_h($vr['exam_name']) ?></div>
                                <div><span>Score</span><?= eac_h($vr['score'] ?? '-') ?> / <?= (int) $vr['total_questions'] ?> (<?= eac_h($ve['pct_text']) ?>)</div>
                                <div><span>Date</span><?= eac_h(date('d M Y, g:i a', strtotime($vr['attempt_date']))) ?></div>
                                <div><span>Session</span><?= eac_h($vr['session_id']) ?> (<?= eac_h($vr['session_status']) ?>)</div>
                                <div><span>Attempt</span>#<?= (int) $vr['attempt_id'] ?></div>
                                <div><span>Issued by</span><?= eac_h($certConfig['issuer_name']) ?></div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Candidate feedback -->
            <?php if ($fbReady): ?>
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h5 class="card-title mb-0">Candidate feedback <span>· for the attempts loaded below</span></h5>
                            <?php if ($fbTotal): ?><div class="small"><span class="ea-stars"><?= $fbStars($fbAvg) ?></span> <b><?= $fbAvg ?></b> average from <?= $fbTotal ?> response<?= $fbTotal === 1 ? '' : 's' ?></div><?php endif; ?>
                        </div>
                        <?php if (!$fbTotal): ?>
                            <div class="rm-empty py-4"><i class="bi bi-chat-square-heart"></i>No feedback in this period yet. Candidates are asked for it right after they submit an exam.</div>
                        <?php else: ?>
                            <div class="table-responsive mt-2">
                                <table class="table fb-tbl mb-0">
                                    <thead><tr><th>Exam</th><th>Rating</th><th>Responses</th><th>Difficulty</th><th>Problems reported</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($fbByExam as $x):
                                            $avg = $x['sum'] / $x['n'];
                                            $dn = max(1, array_sum($x['diff']));
                                            arsort($x['issues']); ?>
                                            <tr>
                                                <td><b><?= eac_h($x['exam']) ?></b></td>
                                                <td class="text-nowrap"><span class="ea-stars"><?= $fbStars($avg) ?></span> <?= number_format($avg, 1) ?></td>
                                                <td><?= $x['n'] ?> <span class="ea-sub"><?= $x['attempts'] ? round($x['n'] * 100 / $x['attempts']) . '% of submitted attempts' : '' ?></span></td>
                                                <td>
                                                    <div class="fb-split" title="Easy <?= $x['diff']['easy'] ?> · About right <?= $x['diff']['right'] ?> · Hard <?= $x['diff']['hard'] ?>">
                                                        <i style="width:<?= $x['diff']['easy'] * 100 / $dn ?>%;background:#7cc49a"></i><i style="width:<?= $x['diff']['right'] * 100 / $dn ?>%;background:#8fb0f0"></i><i style="width:<?= $x['diff']['hard'] * 100 / $dn ?>%;background:#e9a65a"></i>
                                                    </div>
                                                    <span class="ea-sub"><?= $x['diff']['hard'] ? round($x['diff']['hard'] * 100 / $dn) . '% found it hard' : ($x['diff']['easy'] ? round($x['diff']['easy'] * 100 / $dn) . '% found it easy' : 'Mostly about right') ?></span>
                                                </td>
                                                <td class="small"><?php if (!$x['issues']): ?><span class="text-muted">None</span><?php else: foreach (array_slice($x['issues'], 0, 3, true) as $k => $c): ?><div><?= eac_h(FB_ISSUES[$k] ?? $k) ?> <b><?= $c ?></b></div><?php endforeach; endif; ?></td>
                                                <td class="text-end"><button type="button" class="btn btn-sm btn-light" data-fbexam="<?= eac_h($x['exam_id']) ?>"><?= $x['comments'] ? $x['comments'] . ' comment' . ($x['comments'] === 1 ? '' : 's') : 'See responses' ?></button></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Attempts -->
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <h5 class="card-title mb-0">Attempts and certificates</h5>
                        <form method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                            <input type="date" name="start_date" class="form-control form-control-sm" style="width:auto" value="<?= eac_h($startDate) ?>" title="From" required>
                            <span class="small text-muted">to</span>
                            <input type="date" name="end_date" class="form-control form-control-sm" style="width:auto" value="<?= eac_h($endDate) ?>" title="To" required>
                            <button class="btn btn-sm btn-primary">Load</button>
                            <a href="?all_time=1" class="btn btn-sm <?= $allTime ? 'btn-primary' : 'btn-light' ?>">All time</a>
                            <button type="button" class="btn btn-sm btn-light" id="expBtn"><i class="bi bi-download"></i> CSV</button>
                        </form>
                    </div>

                    <div class="ea-bar mb-2">
                        <input type="search" class="form-control form-control-sm ea-q" id="q" placeholder="Search candidate, email, exam, certificate or session ID">
                        <select id="fCertStatus" class="form-select form-select-sm">
                            <option value="">Any certificate status</option>
                            <option value="eligible">Certificate issued</option>
                            <option value="not_met">Mastery not met</option>
                            <option value="in_progress">Not submitted</option>
                            <option value="na">Not applicable</option>
                        </select>
                        <select id="fSessionStatus" class="form-select form-select-sm">
                            <option value="">Any session status</option>
                            <option value="submitted">Submitted</option>
                            <option value="active">Active</option>
                            <option value="pending">Pending</option>
                        </select>
                        <?php if ($fbReady): ?>
                            <select id="fFeedback" class="form-select form-select-sm">
                                <option value="">Any feedback</option>
                                <option value="yes">Gave feedback</option>
                                <option value="no">No feedback</option>
                                <option value="low">Rated 1–2 stars</option>
                                <option value="text">Wrote a comment</option>
                                <option value="issue">Reported a problem</option>
                            </select>
                        <?php endif; ?>
                        <button class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#more"><i class="bi bi-sliders"></i> More filters <span class="badge bg-primary" id="moreN" hidden></span></button>
                    </div>
                    <div class="collapse" id="more">
                        <div class="ea-bar mb-2">
                            <select id="fGroup" class="form-select form-select-sm"><option value="">All groups</option><?php foreach ($groupOpts as $gid => $gname): ?><option value="<?= eac_h($gid) ?>"><?= eac_h($gname) ?></option><?php endforeach; ?></select>
                            <select id="fMaster" class="form-select form-select-sm"><option value="">All exam masters</option><?php foreach ($masterOpts as $mid => $m): ?><option value="<?= eac_h($mid) ?>" data-group="<?= eac_h($m['group_id']) ?>"><?= eac_h($m['name']) ?></option><?php endforeach; ?></select>
                            <select id="fExam" class="form-select form-select-sm"><option value="">All exams</option><?php foreach ($examOpts as $eid => $ename): ?><option value="<?= eac_h($eid) ?>"><?= eac_h($ename) ?></option><?php endforeach; ?></select>
                            <select id="fCourseType" class="form-select form-select-sm"><option value="">Certification and practice</option><option value="cert">Certification courses</option><option value="practice">Practice exams</option></select>
                            <select id="fUserType" class="form-select form-select-sm"><option value="">All user types</option><?php foreach ($userTypeOpts as $ut): ?><option value="<?= eac_h($ut) ?>"><?= eac_h($ut) ?></option><?php endforeach; ?></select>
                            <button class="btn btn-sm btn-link" id="clearFilters">Clear filters</button>
                        </div>
                    </div>

                    <div id="grid"></div>
                </div>
            </div>
        </section>
    </main>

    <!-- Details -->
    <div class="modal fade" id="detailModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Attempt #<span id="dNo"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body" id="dBody"></div>
                <div class="modal-footer">
                    <a href="#" id="dAnalysis" target="_blank" class="btn btn-light" hidden><i class="bi bi-graph-up"></i> Exam analysis</a>
                    <a href="#" id="dPrint" target="_blank" class="btn btn-success" hidden><i class="bi bi-award"></i> View / print certificate</a>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/rm-grid.js?v=1"></script>
    <script>
        (function() {
            const ROWS = <?= json_encode($data, $J) ?>;
            const FB_ISSUES = <?= json_encode(FB_ISSUES, $J) ?>;
            const FB_DIFF = <?= json_encode(FB_DIFFICULTY, $J) ?>;
            const FB_READY = <?= $fbReady ? 'true' : 'false' ?>;
            const stars = n => `<span class="ea-stars" title="${n} of 5">${'★'.repeat(n)}<span style="color:#d0d5dd">${'★'.repeat(5 - n)}</span></span>`;
            const RANGE = <?= json_encode($rangeQs, $J) ?>;
            const esc = RMGrid.esc, $ = id => document.getElementById(id);
            const F = [['fGroup', 'group_id'], ['fMaster', 'master_id'], ['fExam', 'exam_id'], ['fSessionStatus', 'status'], ['fCertStatus', 'cs'], ['fUserType', 'utype']];
            const certPill = r => ({ eligible: '<span class="rm-pill ok"><i class="bi bi-patch-check"></i> Issued</span>', not_met: '<span class="rm-pill wait">Mastery not met</span>', in_progress: '<span class="rm-pill muted">Not submitted</span>' }[r.cs] || `<span class="small text-muted">${esc(r.cs_label)}</span>`);
            const statusPill = s => `<span class="rm-pill ${s === 'submitted' ? 'ok' : s === 'active' ? 'info' : 'muted'}">${esc(s ? s[0].toUpperCase() + s.slice(1) : '')}</span>`;

            function match(r) {
                for (const [id, k] of F) { const v = $(id).value; if (v && String(r[k]) !== v) return false; }
                const ct = $('fCourseType').value;
                if (ct && (ct === 'cert') !== r.cert) return false;
                const fb = $('fFeedback') ? $('fFeedback').value : '';
                if (fb === 'yes' && r.fb === null) return false;
                if (fb === 'no' && r.fb !== null) return false;
                if (fb === 'low' && !(r.fb && r.fb <= 2)) return false;
                if (fb === 'text' && !r.fb_text) return false;
                if (fb === 'issue' && !r.fb_issues.length) return false;
                return true;
            }
            const grid = RMGrid({
                el: '#grid', rows: ROWS, key: 'key', search: '#q', filter: match, pageSize: 25, empty: 'No attempts match these filters.',
                text: r => [r.name, r.email, r.contact, r.exam, r.group, r.master, r.no, r.session, r.attempt].join(' '),
                columns: [
                    { label: 'Candidate', sort: r => r.name, html: r => `<b>${esc(r.name)}</b><span class="ea-sub">${esc(r.email || '—')}</span>${r.contact || r.utype ? `<span class="ea-sub">${esc(r.contact)} ${r.utype ? `<span class="ea-tag">${esc(r.utype)}</span>` : ''}</span>` : ''}` },
                    { label: 'Exam', sort: r => r.exam, html: r => `${esc(r.exam)}<span class="ea-sub">${esc([r.group, r.master].filter(Boolean).join(' › ') || '—')}</span>${r.cert ? '<span class="ea-tag on">Certification</span> ' : ''}${r.section ? '<span class="ea-tag">Section-wise</span>' : ''}` },
                    { label: 'Score', sort: r => r.pct, desc: true, cls: 'text-nowrap', html: r => r.status === 'submitted' ? `<b>${esc(r.score || '0')}</b> / ${r.tq} <span class="text-muted small">${esc(r.pct_t)}</span><div class="ea-bar2"><i class="${r.cs === 'eligible' ? 'ok' : r.cs === 'not_met' ? 'no' : ''}" style="width:${Math.max(0, Math.min(100, r.pct || 0))}%"></i></div>${r.mastery !== '-' ? `<span class="ea-sub">Pass ${esc(r.mastery)}</span>` : ''}` : '<span class="text-muted">—</span>' },
                    { label: 'Status', sort: r => r.status, html: r => statusPill(r.status) },
                    { label: 'Certificate', sort: r => r.cs, html: r => certPill(r) + (r.no ? `<span class="ea-sub"><code>${esc(r.no)}</code></span>` : '') },
                    ...(FB_READY ? [{ label: 'Feedback', sort: r => r.fb, desc: true, cls: 'text-nowrap', html: r => r.fb === null ? '<span class="text-muted small">—</span>' : `${stars(r.fb)}${r.fb_text ? ' <i class="bi bi-chat-left-text text-muted" title="Has a comment"></i>' : ''}${r.fb_issues.length ? ` <i class="bi bi-flag text-warning" title="${esc(r.fb_issues.map(i => FB_ISSUES[i] || i).join(', '))}"></i>` : ''}` }] : []),
                    { label: 'Taken', sort: r => r.ts, desc: true, cls: 'text-nowrap small', html: r => `${esc(r.date)}<span class="ea-sub">Session ${esc(r.session)}</span>` },
                    { label: '', cls: 'text-end text-nowrap', html: r => `<button class="btn btn-sm btn-light" data-view="${esc(r.key)}" title="Details"><i class="bi bi-eye"></i></button>${r.cs === 'eligible' ? ` <a class="btn btn-sm btn-light" href="?print_cert=${encodeURIComponent(r.session)}" target="_blank" title="View / print certificate"><i class="bi bi-award"></i></a>` : ''}` }
                ],
                csv: [['Certificate ID', r => r.no], ['Session', r => r.session], ['Attempt', r => r.attempt], ['Candidate', r => r.name], ['Email', r => r.email], ['Contact', r => r.contact], ['User Type', r => r.utype],
                    ['Exam', r => r.exam], ['Group', r => r.group], ['Exam Master', r => r.master], ['Certification Course', r => r.cert ? 'Yes' : 'No'], ['Status', r => r.status],
                    ['Score', r => r.score !== '' ? r.score + ' / ' + r.tq : ''], ['Percentage', r => r.pct_t], ['Mastery', r => r.mastery], ['Certificate', r => r.cs_label], ['Date Taken', r => r.date],
                    ['Feedback Rating', r => r.fb ?? ''], ['Difficulty', r => FB_DIFF[r.fb_diff] || ''], ['Problems Reported', r => r.fb_issues.map(i => FB_ISSUES[i] || i).join('; ')], ['Comment', r => r.fb_text]].map(([label, value]) => ({ label, value }))
            });

            const masterOpts = [...document.querySelectorAll('#fMaster option[data-group]')];
            const redraw = () => {
                const n = ['fGroup', 'fMaster', 'fExam', 'fCourseType', 'fUserType'].filter(id => $(id).value).length;
                $('moreN').hidden = !n;
                $('moreN').textContent = n;
                grid.refresh();
            };
            $('fGroup').addEventListener('change', () => {
                const g = $('fGroup').value;
                $('fMaster').value = '';
                masterOpts.forEach(o => o.hidden = !!(g && o.dataset.group !== g));
                redraw();
            });
            ['fMaster', 'fExam', 'fSessionStatus', 'fCourseType', 'fCertStatus', 'fUserType', 'fFeedback'].forEach(id => $(id) && $(id).addEventListener('change', redraw));
            // "See responses" in the feedback summary: show that exam's attempts that have feedback
            document.querySelectorAll('[data-fbexam]').forEach(b => b.addEventListener('click', () => {
                $('fExam').value = b.dataset.fbexam;
                $('fFeedback').value = 'yes';
                redraw();
                $('grid').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }));
            $('clearFilters').addEventListener('click', () => { [...F.map(f => f[0]), 'fCourseType', 'q', 'fFeedback'].forEach(id => $(id) && ($(id).value = '')); masterOpts.forEach(o => o.hidden = false); redraw(); });
            $('expBtn').addEventListener('click', () => grid.exportCsv('exam_attempts_certificates', false));

            $('grid').addEventListener('click', e => {
                const b = e.target.closest('[data-view]');
                if (!b) return;
                const d = grid.row(b.dataset.view);
                $('dNo').textContent = d.attempt;
                const item = (k, v) => `<div><span>${k}</span>${v}</div>`;
                $('dBody').innerHTML = `<div class="p-3 rounded border mb-3 ${d.cs === 'eligible' ? 'bg-light' : ''}">
                        <div class="d-flex flex-wrap justify-content-between gap-2"><div><b>Certificate</b> ${d.no ? `<code>${esc(d.no)}</code>` : ''}</div>${certPill(d)}</div>
                        <div class="small text-muted mt-1">${esc(d.reason)}</div></div>
                    <div class="ea-dl">
                        ${item('Candidate', esc(d.name))}${item('Email', esc(d.email || '—'))}${item('Contact', esc(d.contact || '—'))}${item('User type', esc(d.utype || '—'))}
                        ${item('Exam', esc(d.exam))}${item('Group › master', esc([d.group, d.master].filter(Boolean).join(' › ') || '—'))}
                        ${item('Score', d.score !== '' ? esc(d.score) + ' / ' + d.tq + ' (' + esc(d.pct_t) + ')' : '—')}${item('Mastery needed', esc(d.mastery))}
                        ${item('Session', esc(d.session) + ' · ' + esc(d.status))}${item('Attempt', '#' + d.attempt)}
                        ${item('Certification course', d.cert ? 'Yes' : 'No')}${item('Section-wise', d.section ? 'Yes' : 'No')}
                        ${item('Language · duration', esc(d.lang || '—') + ' · ' + d.dur + ' min')}${item('Taken', esc(d.date))}
                    </div>` + (FB_READY ? `<hr><div class="fw-semibold mb-2">Candidate feedback</div>` + (d.fb === null ? '<div class="small text-muted">No feedback for this attempt.</div>' :
                        `<div class="ea-dl">${item('Rating', stars(d.fb) + ' ' + d.fb + ' of 5')}${item('Difficulty', esc(FB_DIFF[d.fb_diff] || '—'))}${item('Sent', esc(d.fb_date))}</div>
                        ${d.fb_issues.length ? `<div class="mt-2 small"><b>Problems reported:</b> ${d.fb_issues.map(i => esc(FB_ISSUES[i] || i)).join(' · ')}</div>` : ''}
                        ${d.fb_text ? `<div class="fb-quote mt-2">${esc(d.fb_text)}</div>` : ''}`) : '');
                $('dPrint').hidden = d.cs !== 'eligible';
                $('dPrint').href = '?print_cert=' + encodeURIComponent(d.session);
                $('dAnalysis').hidden = !(d.status === 'submitted' && d.auth);
                $('dAnalysis').href = 'redirect_iexplore.php?path=exam_analysis&session_name=' + encodeURIComponent(d.session) + '&auth_code=' + encodeURIComponent(d.auth);
                bootstrap.Modal.getOrCreateInstance($('detailModal')).show();
            });
        })();
    </script>
</body>

</html>
