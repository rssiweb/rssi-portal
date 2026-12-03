<?php
// save-answer.php
require_once __DIR__ . "/../../bootstrap.php"; // database connection and session
include("../../util/login_util_iexplore.php");   // same login helper that exam.php uses

header('Content-Type: application/json; charset=utf-8');

// Answers are accepted until (exam duration + this many seconds), to allow for network delay
const SA_SAVE_GRACE_SECONDS = 30;

function sv_fail($code, $message)
{
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

// ---------- Authentication ----------
if (!isLoggedIn("eid")) {
    sv_fail(401, 'User is not logged in.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sv_fail(405, 'Method not allowed.');
}

// ---------- Input ----------
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    sv_fail(400, 'Invalid request.');
}

$user_exam_id = isset($data['user_exam_id']) ? (int)$data['user_exam_id'] : 0;
$question_id = isset($data['question_id']) ? (int)$data['question_id'] : 0;
if ($user_exam_id <= 0 || $question_id <= 0) {
    sv_fail(400, 'Missing user_exam_id or question_id.');
}

$selected_option = $data['selected_option'] ?? null;
$selected_option = ($selected_option === null || $selected_option === '') ? null : (string)$selected_option;
$marked_for_review = filter_var($data['marked_for_review'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';

// ---------- The attempt must belong to the logged-in user ----------
$ur = pg_query_params($con, "SELECT id FROM test_users WHERE email = $1", [$_SESSION['eid']]);
$user = $ur ? pg_fetch_assoc($ur) : false;
if (!$user) {
    sv_fail(403, 'User account not found.');
}

$res = pg_query_params($con, "
    SELECT tus.status, tus.session_start,
           (tus.session_start IS NOT NULL
            AND NOW() > tus.session_start + (e.total_duration * INTERVAL '1 minute') + make_interval(secs => $3::int)) AS too_late
    FROM test_user_exams ue
    JOIN test_user_sessions tus ON tus.user_exam_id = ue.id
    JOIN test_exams e ON e.id = ue.exam_id
    WHERE ue.id = $1 AND ue.user_id = $2
", [$user_exam_id, $user['id'], SA_SAVE_GRACE_SECONDS]);
$attempt = $res ? pg_fetch_assoc($res) : false;

if (!$attempt) {
    sv_fail(403, 'This exam attempt was not found for your account.');
}
if ($attempt['status'] !== 'active') {
    sv_fail(409, 'This exam session is not active (it may already be submitted).');
}
if ($attempt['session_start'] === null) {
    sv_fail(409, 'The exam has not been started yet.');
}
if ($attempt['too_late'] === 't') {
    sv_fail(409, 'The exam time is over. Answers can no longer be changed.');
}

// ---------- The question must belong to this attempt, and the option must be a real option of it ----------
$qres = pg_query_params($con, "SELECT 1 FROM test_user_answers WHERE user_exam_id = $1 AND question_id = $2", [$user_exam_id, $question_id]);
if (!$qres || pg_num_rows($qres) === 0) {
    sv_fail(404, 'This question is not part of your exam.');
}

if ($selected_option !== null) {
    $ores = pg_query_params($con, "SELECT 1 FROM test_options WHERE question_id = $1 AND option_key = $2", [$question_id, $selected_option]);
    if (!$ores || pg_num_rows($ores) === 0) {
        sv_fail(400, 'Invalid option.');
    }
}

// ---------- Save ----------
$result = pg_query_params($con, "
    UPDATE test_user_answers
    SET selected_option = $1, marked_for_review = $2
    WHERE user_exam_id = $3 AND question_id = $4
", [$selected_option, $marked_for_review, $user_exam_id, $question_id]);

if (!$result || pg_affected_rows($result) !== 1) {
    error_log('save-answer.php: ' . pg_last_error($con));
    sv_fail(500, 'Failed to save the answer.');
}

echo json_encode(['success' => true]);
