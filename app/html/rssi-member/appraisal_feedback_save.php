<?php
/**
 * Saves the appraisee's feedback on the appraisal discussion (asked on appraisee_response.php
 * after the IPF is released and before the IPF is shown). One answer per goal sheet; it can't be changed.
 * POST (fetch, header X-Requested-With: fetch):
 *   goalsheetid, discussion_held = yes|no,
 *   overall_rating 1-5, explained / guidance / heard = yes|partly|no   (only when discussion_held = yes)
 *   comments (optional, up to 2000 characters)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/ipf_util.php";

header('Content-Type: application/json');

function af_out($ok, $message, $code = 200)
{
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

if (!isLoggedIn("aid")) af_out(false, 'Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') af_out(false, 'Invalid request.', 400);

$goalsheetid = trim($_POST['goalsheetid'] ?? '');
$sheet = $goalsheetid !== '' ? ipf_load_sheet($con, $goalsheetid) : null;
if (!$sheet) af_out(false, 'Goal sheet not found.', 404);
if ((string)$sheet['appraisee_associatenumber'] !== (string)$associatenumber) af_out(false, 'Only the appraisee can share this feedback.', 403);

$existing = ipf_discussion_feedback($con, $goalsheetid);
if ($existing === false) af_out(false, 'Feedback is not set up yet. Please contact the admin.', 500);
if ($existing !== null) af_out(true, 'Thank you. Your feedback was already recorded.');
if (($sheet['reviewer_response_complete'] ?? '') !== 'yes') af_out(false, 'The IPF has not been released yet.', 409);
if (!empty($sheet['ipf_process_closed_on'])) af_out(false, 'This goal sheet process is closed.', 409);

$held = $_POST['discussion_held'] ?? '';
if (!in_array($held, ['yes', 'no'], true)) af_out(false, 'Please tell us whether the appraisal discussion took place.', 422);

$three = ['yes', 'partly', 'no'];
$rating = $explained = $guidance = $heard = null;
if ($held === 'yes') {
    $rating = filter_var($_POST['overall_rating'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    if ($rating === false) af_out(false, 'Please rate how the discussion went.', 422);
    foreach (['explained', 'guidance', 'heard'] as $k) {
        $v = $_POST[$k] ?? '';
        if (!in_array($v, $three, true)) af_out(false, 'Please answer all the questions.', 422);
        $$k = $v;
    }
}

$comments = trim(str_replace("\r\n", "\n", (string)($_POST['comments'] ?? '')));
if (mb_strlen($comments) > 2000) af_out(false, 'Please keep your comments under 2000 characters.', 422);

$ok = @pg_query_params($con, "INSERT INTO appraisal_discussion_feedback
        (goalsheetid, associatenumber, discussion_held, overall_rating, explained, guidance, heard, comments, submitted_on)
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, NOW())
        ON CONFLICT (goalsheetid) DO NOTHING",
    [$goalsheetid, $associatenumber, $held === 'yes' ? 't' : 'f', $rating, $explained, $guidance, $heard, $comments === '' ? null : $comments]);
if (!$ok) {
    error_log('[appraisal_feedback_save] ' . pg_last_error($con));
    af_out(false, 'Could not save your feedback. Please try again.', 500);
}
af_out(true, 'Thank you for your feedback.');
