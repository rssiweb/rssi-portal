<?php
/* Save a candidate's feedback about an exam attempt (one per attempt; sending again updates it). */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/../../util/iexplore_media.php";

header('Content-Type: application/json');
function fb_fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fb_fail(405, 'Use POST.');
if (!isLoggedIn("eid")) fb_fail(401, 'Your session has ended. Please sign in again.');
if (!qb_has_table($con, 'test_exam_feedback')) fb_fail(503, 'Feedback is not set up yet.');

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) fb_fail(400, 'Nothing was sent.');

// The candidate is taken from the login session, never from the browser
$ur = pg_query_params($con, "SELECT id FROM test_users WHERE email = $1", [$_SESSION['eid'] ?? '']);
$uid = $ur && pg_num_rows($ur) ? pg_fetch_result($ur, 0, 0) : null;
if ($uid === null) fb_fail(401, 'Your session has ended. Please sign in again.');

$attempt = (int) ($in['user_exam_id'] ?? 0);
$r = pg_query_params($con, "SELECT ue.exam_id, s.id AS session_id, s.status
                            FROM test_user_exams ue JOIN test_user_sessions s ON s.user_exam_id = ue.id
                            WHERE ue.id = $1 AND ue.user_id = $2 LIMIT 1", [$attempt, $uid]);
$a = $r ? pg_fetch_assoc($r) : null;
if (!$a) fb_fail(404, 'This exam attempt was not found in your account.');
if ($a['status'] !== 'submitted') fb_fail(409, 'You can give feedback after you submit the exam.');

// Feedback is final: one per attempt, no changes afterwards
$ex = pg_query_params($con, "SELECT 1 FROM test_exam_feedback WHERE user_exam_id = $1", [$attempt]);
if ($ex && pg_num_rows($ex) > 0) fb_fail(409, 'You have already sent feedback for this exam. It cannot be changed.');

$rating = (int) ($in['rating'] ?? 0);
if ($rating < 1 || $rating > 5) fb_fail(422, 'Please choose a star rating.');
$difficulty = (string) ($in['difficulty'] ?? '');
if (!isset(FB_DIFFICULTY[$difficulty])) $difficulty = null;
$issues = array_values(array_intersect(array_map('strval', (array) ($in['issues'] ?? [])), array_keys(FB_ISSUES)));
$comments = trim(mb_substr((string) ($in['comments'] ?? ''), 0, 1000));

$ok = pg_query_params(
    $con,
    "INSERT INTO test_exam_feedback (user_exam_id, session_id, exam_id, user_id, rating, difficulty, issues, comments)
     VALUES ($1, $2, $3, $4, $5, $6, $7, NULLIF($8, ''))
     ON CONFLICT (user_exam_id) DO NOTHING",
    [$attempt, $a['session_id'], (int) $a['exam_id'], $uid, $rating, $difficulty, '{' . implode(',', $issues) . '}', $comments]
);
if (!$ok) {
    error_log('save-feedback: ' . pg_last_error($con));
    fb_fail(500, 'Could not save your feedback. Please try again.');
}
echo json_encode(['ok' => true]);
