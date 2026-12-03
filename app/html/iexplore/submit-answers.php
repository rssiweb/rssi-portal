<?php
// submit-answers.php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php"); // same login helper that exam.php uses

header('Content-Type: application/json; charset=utf-8');

// A submission that arrives later than (exam duration + this many seconds) is still finalised,
// but only the answers already saved by save-answer.php are counted (the browser payload is ignored).
const SA_SUBMIT_GRACE_SECONDS = 60;

function sa_fail($code, $message)
{
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

// Run a query inside the open transaction; on failure roll back and stop
function sa_query($con, $sql, $params = [])
{
    $res = pg_query_params($con, $sql, $params);
    if ($res === false) {
        error_log('submit-answers.php: ' . pg_last_error($con));
        pg_query($con, 'ROLLBACK');
        sa_fail(500, 'Could not submit the exam. Please try again.');
    }
    return $res;
}

// ---------- Authentication ----------
if (!isLoggedIn("eid")) {
    sa_fail(401, 'User is not logged in.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sa_fail(405, 'Method not allowed.');
}

// ---------- Input ----------
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    sa_fail(400, 'Invalid request.');
}
if (isset($data['form_type']) && $data['form_type'] !== 'exam') {
    sa_fail(400, 'Invalid form type.');
}

$user_exam_id = isset($data['user_exam_id']) ? (int)$data['user_exam_id'] : 0;
$answers = (isset($data['answers']) && is_array($data['answers'])) ? $data['answers'] : [];
if ($user_exam_id <= 0) {
    sa_fail(400, 'Missing user_exam_id.');
}

// The user is taken from the login session. user_id / exam_id sent by the browser are NOT trusted.
$ur = pg_query_params($con, "SELECT id, email, user_type FROM test_users WHERE email = $1", [$_SESSION['eid']]);
$user = $ur ? pg_fetch_assoc($ur) : false;
if (!$user) {
    sa_fail(403, 'User account not found.');
}

pg_query($con, 'BEGIN');

// Lock this attempt's session so a double submit (timer + button) cannot be processed twice.
// The attempt must belong to the logged-in user.
$res = sa_query($con, "
    SELECT tus.id AS session_id, tus.status, tus.session_start,
           ue.exam_id, ue.score,
           e.total_questions, e.course_id,
           (tus.session_start IS NOT NULL
            AND NOW() > tus.session_start + (e.total_duration * INTERVAL '1 minute') + make_interval(secs => $3::int)) AS too_late
    FROM test_user_exams ue
    JOIN test_user_sessions tus ON tus.user_exam_id = ue.id
    JOIN test_exams e ON e.id = ue.exam_id
    WHERE ue.id = $1 AND ue.user_id = $2
    FOR UPDATE OF tus
", [$user_exam_id, $user['id'], SA_SUBMIT_GRACE_SECONDS]);
$attempt = pg_fetch_assoc($res);

if (!$attempt) {
    pg_query($con, 'ROLLBACK');
    sa_fail(403, 'This exam attempt was not found for your account.');
}

// Already submitted: do not change anything, just return the stored score
if ($attempt['status'] === 'submitted') {
    pg_query($con, 'ROLLBACK');
    echo json_encode(['score' => (int)$attempt['score'], 'already_submitted' => true]);
    exit;
}
if ($attempt['status'] !== 'active') {
    pg_query($con, 'ROLLBACK');
    sa_fail(409, 'This exam session is not active.');
}
if ($attempt['session_start'] === null) {
    pg_query($con, 'ROLLBACK');
    sa_fail(409, 'This exam has not been started yet.');
}
$tooLate = ($attempt['too_late'] === 't');

// ---------- Save the final answers (only for questions that belong to this attempt) ----------
if (!$tooLate && $answers) {
    // question_id => [valid option keys] for this attempt
    $ores = sa_query($con, "
        SELECT ua.question_id, o.option_key
        FROM test_user_answers ua
        JOIN test_options o ON o.question_id = ua.question_id
        WHERE ua.user_exam_id = $1
    ", [$user_exam_id]);
    $validOptions = [];
    while ($r = pg_fetch_assoc($ores)) {
        $validOptions[(int)$r['question_id']][$r['option_key']] = true;
    }

    // one entry per question (the last one wins), so repeated ids cannot do anything
    $final = [];
    foreach ($answers as $a) {
        $qid = (int)($a['question_id'] ?? 0);
        if ($qid <= 0 || !isset($validOptions[$qid])) {
            continue; // not a question of this attempt
        }
        $sel = $a['selected_option'] ?? null;
        $sel = ($sel === null || $sel === '') ? null : (string)$sel;
        if ($sel !== null && !isset($validOptions[$qid][$sel])) {
            continue; // not a real option of that question
        }
        $final[$qid] = $sel;
    }

    foreach ($final as $qid => $sel) {
        sa_query($con, "
            UPDATE test_user_answers
            SET selected_option = $3
            WHERE user_exam_id = $1 AND question_id = $2
        ", [$user_exam_id, $qid, $sel]);
    }
}

// ---------- Score: calculated from the saved answers in the database ----------
$cres = sa_query($con, "
    SELECT COUNT(*) FILTER (WHERE ua.selected_option = q.correct_option) AS correct,
           COUNT(*) AS total
    FROM test_user_answers ua
    JOIN test_questions q ON q.id = ua.question_id
    WHERE ua.user_exam_id = $1
", [$user_exam_id]);
$counts = pg_fetch_assoc($cres);
$score = (int)$counts['correct'];
$total = (int)$counts['total'];

sa_query($con, "UPDATE test_user_exams SET score = $1 WHERE id = $2", [$score, $user_exam_id]);

// End the session
sa_query($con, "
    UPDATE test_user_sessions
    SET session_end = CURRENT_TIMESTAMP, status = 'submitted'
    WHERE id = $1 AND status = 'active'
", [$attempt['session_id']]);

// ---------- WBT status for linked courses (rssi-member only) ----------
$course_id = $attempt['course_id'];
if (!empty($course_id) && $user['user_type'] === 'rssi-member') {
    $mres = sa_query($con, "SELECT associatenumber FROM rssimyaccount_members WHERE email = $1", [$user['email']]);
    $member = pg_fetch_assoc($mres);

    if ($member) {
        // score divided by the number of questions this candidate actually received
        $denominator = $total > 0 ? $total : (int)$attempt['total_questions'];
        $f_score = $denominator > 0 ? ($score / $denominator) : 0;

        sa_query($con, "
            INSERT INTO wbt_status (associatenumber, courseid, timestamp, f_score, email)
            VALUES ($1, $2, CURRENT_TIMESTAMP, $3, $4)
        ", [$member['associatenumber'], $course_id, $f_score, $user['email']]);
    }
}

pg_query($con, 'COMMIT');

echo json_encode(['score' => $score, 'total' => $total]);
