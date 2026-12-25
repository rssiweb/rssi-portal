<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/certificate_config.php";

if (!isLoggedIn("eid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$session_name = isset($_GET['session_name']) ? trim((string)$_GET['session_name']) : '';
if ($session_name === '') {
    http_response_code(400);
    echo "Error: Session ID is missing.";
    exit;
}

$query = "
    SELECT
        uexam.id AS attempt_id,
        uexam.score,
        uexam.created_at AS attempt_date,
        exam.id AS exam_id,
        exam.name AS exam_name,
        exam.total_questions,
        exam.mastery_score,
        exam.is_certification_course,
        s.id AS session_name,
        s.status AS session_status,
        u.name AS candidate_name,
        u.email AS candidate_email
    FROM test_user_exams uexam
    JOIN test_exams exam ON uexam.exam_id = exam.id
    JOIN test_user_sessions s ON s.user_exam_id = uexam.id
    LEFT JOIN test_users u ON uexam.user_id = u.id
    WHERE s.id = $1 AND uexam.user_id = $2
    LIMIT 1
";

$result = pg_query_params($con, $query, [$session_name, $id]);
$row = $result ? pg_fetch_assoc($result) : false;

if (!$row) {
    http_response_code(403);
    echo "<script>alert('Unauthorized or invalid exam session.'); window.location.href = 'my_exam.php';</script>";
    exit;
}

// The certificate, like the score, is shown after the candidate gives feedback on the attempt
require_once __DIR__ . "/feedback_form.php";
if ($row['session_status'] === 'submitted' && qb_has_table($con, 'test_exam_feedback') && !fb_load($con, $row['attempt_id'])) {
    header('Location: exam_analysis.php?session_name=' . urlencode($row['session_name']) . '#feedback');
    exit;
}

$percentage = certCalculatePercentage($row['score'], $row['total_questions']);
$eligible = certIsEligible(
    $row['session_status'],
    $row['is_certification_course'],
    $row['mastery_score'],
    $row['score'],
    $row['total_questions']
);

if (!$eligible) {
    $reason = 'This exam attempt does not qualify for a certificate.';
    if ($row['session_status'] !== 'submitted') {
        $reason = 'This exam has not been submitted yet.';
    } elseif ($row['is_certification_course'] !== 't') {
        $reason = 'This exam is not configured as a Certification Course.';
    } elseif ($row['mastery_score'] === null || $row['mastery_score'] === '') {
        $reason = 'No mastery score requirement is set for this certification course.';
    } elseif ($percentage !== null) {
        $reason = 'Achieved score (' . certFormatPercent($percentage) . ') is below the required mastery score (' . certFormatPercent((float)$row['mastery_score']) . ').';
    }
?>
    <!doctype html>
    <html lang="en">

    <head>
        <meta charset="utf-8">
        <title>Certificate Unavailable</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>

    <body class="bg-light">
        <div class="container py-5" style="max-width: 560px;">
            <div class="card border-warning shadow-sm">
                <div class="card-header bg-warning text-dark fw-semibold">Certificate Unavailable</div>
                <div class="card-body">
                    <p class="mb-3"><?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?></p>
                    <a href="my_exam.php" class="btn btn-primary">Back to My Exams</a>
                </div>
            </div>
        </div>
    </body>

    </html>
<?php
    exit;
}

$candidateName = !empty($row['candidate_name'])
    ? $row['candidate_name']
    : explode('@', (string)($row['candidate_email'] ?: ($_SESSION['eid'] ?? 'Candidate')))[0];

$issuedDate = !empty($row['attempt_date'])
    ? date('d F Y', strtotime($row['attempt_date']))
    : date('d F Y');

$certificateNo = sprintf(
    '%s-%04d-%04d',
    $certConfig['certificate_prefix'],
    (int)$row['exam_id'],
    (int)$row['attempt_id']
);

$certData = [
    'issuer_name'     => $certConfig['issuer_name'],
    'issuer_tagline'  => $certConfig['issuer_tagline'],
    'portal_name'     => $certConfig['portal_name'],
    'signatory_name'  => $certConfig['signatory_name'],
    'signatory_title' => $certConfig['signatory_title'],
    'logo_path'       => $certConfig['logo_path'],
    'signature_path'  => $certConfig['signature_path'],
    'certificate_no'  => $certificateNo,
    'candidate_name'  => $candidateName,
    'exam_name'       => $row['exam_name'],
    'score'           => $row['score'],
    'total_questions' => (int)$row['total_questions'],
    'percentage'      => $percentage,
    'percentage_text' => certFormatPercent($percentage),
    'mastery_text'    => certFormatPercent((float)$row['mastery_score']),
    'issued_date'     => $issuedDate,
];

// Pick template safely (default from certificate_config.php, optional ?template= override)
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
