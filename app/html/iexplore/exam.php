<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/feedback_form.php";

if (!isLoggedIn("eid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// Start the exam clock. Called when the candidate clicks "I am ready to begin".
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_timer') {
    header('Content-Type: application/json');
    $sn = $_POST['session_name'] ?? '';

    $chk = pg_query_params($con, "
        SELECT te.user_id, tus.status, tus.session_start
        FROM test_user_sessions tus
        JOIN test_user_exams te ON tus.user_exam_id = te.id
        WHERE tus.id = $1", [$sn]);
    $srow = $chk ? pg_fetch_assoc($chk) : false;

    if (!$srow || (string)$srow['user_id'] !== (string)$id) {
        echo json_encode(['success' => false, 'error' => 'Unauthorized access to this exam session.']);
        exit;
    }
    if ($srow['status'] === 'submitted') {
        echo json_encode(['success' => false, 'error' => 'This session has already been submitted.']);
        exit;
    }
    if ($srow['status'] !== 'active') {
        echo json_encode(['success' => false, 'error' => 'This exam session is not active yet (OTP not verified).']);
        exit;
    }

    // Start the clock only once. A second call just returns the existing start time.
    pg_query_params($con, "UPDATE test_user_sessions SET session_start = NOW() WHERE id = $1 AND session_start IS NULL AND status = 'active'", [$sn]);
    $res = pg_query_params($con, "SELECT session_start FROM test_user_sessions WHERE id = $1", [$sn]);
    $start = $res ? pg_fetch_result($res, 0, 0) : null;

    if (!$start) {
        echo json_encode(['success' => false, 'error' => 'Could not start the exam timer.']);
        exit;
    }
    echo json_encode(['success' => true, 'session_start' => strtotime($start), 'server_now' => time()]);
    exit;
}

// Get parameters
$exam_id = isset($_GET['exam_id']) ? $_GET['exam_id'] : null;
$session_name = isset($_GET['session_name']) ? $_GET['session_name'] : null;
$auth_code = isset($_GET['auth_code']) ? $_GET['auth_code'] : null;
$login_redirect = isset($_GET['login_redirect']) ? $_GET['login_redirect'] : null;
$questions = [];
$total_duration = 0;
$session_start = null;   // filled from the DB only after the candidate clicks "I am ready to begin"
$timer_started = false;
$user_exam_id = null;

if ($session_name) {
    $query = "
    SELECT te.user_id
    FROM test_user_sessions tus
    JOIN test_user_exams te ON tus.user_exam_id = te.id
    WHERE tus.id = $1
";
    $result = pg_query_params($con, $query, [$session_name]);
    $session_data = pg_fetch_assoc($result);

    if (!$session_data || $id != $session_data['user_id']) {
        echo "<script>alert('Unauthorized Access: You do not have permission to access this exam. This may be because the exam session is not linked to your account or the session is invalid or expired. If you believe this is a mistake, please contact support for assistance.'); window.location.href = 'my_exam.php';</script>";
        exit();
    }
}

$show_form = !$exam_id;

if (!$exam_id) {
    echo "Error: Exam ID is missing.";
    exit;
}

// Fetch exam details
$exam_query = "SELECT name, is_restricted, total_duration, language, section_wise, mastery_score, is_certification_course FROM test_exams WHERE id = $1";
$exam_result = pg_query_params($con, $exam_query, array($exam_id));

if (!$exam_result) {
    echo "Database query failed: " . pg_last_error($con);
    exit;
}

$exam_row = pg_fetch_assoc($exam_result);
if (!$exam_row) {
    echo "Error: Exam not found.";
    exit;
}

$exam_name = !empty($exam_row['name']) ? $exam_row['name'] : ('Exam #' . $exam_id);
$is_restricted = $exam_row['is_restricted'];
$total_duration = (int) $exam_row['total_duration'];
$exam_language = $exam_row['language'];
$section_wise = ($exam_row['section_wise'] === 't');
$is_certification_course = ($exam_row['is_certification_course'] === 't');
$mastery_score = ($exam_row['mastery_score'] !== null && $exam_row['mastery_score'] !== '') ? (float) $exam_row['mastery_score'] : null;

if (!$show_form) {
    if ($session_name) {
        $session_query = "SELECT * FROM test_user_sessions WHERE id = $1";
        $session_result = pg_query_params($con, $session_query, array($session_name));
        $session_row = pg_fetch_assoc($session_result);

        if (!$session_row) {
            echo "Error: Invalid session ID.";
            exit;
        }

        $user_exam_id = $session_row['user_exam_id'];
        $status = $session_row['status'];

        if ($session_row['session_start'] !== null) {
            $session_start = strtotime($session_row['session_start']);
            $timer_started = true;   // exam was already begun (page reload / resume)
        }

        if ($status === 'submitted') {
            echo '
            <script type="text/javascript">
                alert("This session has already been completed and cannot be attempted again. You will be redirected to the My Exam page.");
                window.location.href = "my_exam.php?session_name=' . htmlspecialchars($session_name, ENT_QUOTES, 'UTF-8') . ($login_redirect ? '&login_redirect=true' : '') . '";
            </script>';
            exit;
        }

        // Fetch existing questions, category/section info, and user responses
        $order_by = $section_wise ? "ORDER BY c.name NULLS LAST, q.id, o.option_key" : "ORDER BY q.id, o.option_key";
        $imgSel = qb_has_col($con, 'test_questions', 'question_image') ? 'q.question_image' : 'NULL';
        $question_query = "
        SELECT q.id AS question_id, q.question_text, $imgSel AS question_image, q.category_id, COALESCE(c.name, 'General') AS category_name,
               o.option_key, o.option_text, ua.selected_option, ua.marked_for_review
        FROM test_user_answers ua
        JOIN test_questions q ON ua.question_id = q.id
        LEFT JOIN test_categories c ON q.category_id = c.id
        JOIN test_options o ON q.id = o.question_id
        WHERE ua.user_exam_id = $1
        $order_by";
        $result = pg_query_params($con, $question_query, array($user_exam_id));

        while ($row = pg_fetch_assoc($result)) {
            if (!isset($questions[$row['question_id']])) {
                $questions[$row['question_id']] = [
                    'question_text' => $row['question_text'],
                    'question_image' => qb_image_url($row['question_image'] ?? '', '../', 1200, 900),
                    'category_id' => (int) ($row['category_id'] ?? 0),
                    'category_name' => $row['category_name'],
                    'selected_option' => $row['selected_option'],
                    'marked_for_review' => $row['marked_for_review'],
                    'options' => []
                ];
            }
            $questions[$row['question_id']]['options'][] = [
                'option_key' => $row['option_key'],
                'option_text' => $row['option_text']
            ];
        }
    } else {
        // Create a new exam session
        $user_exam_query = "INSERT INTO test_user_exams (user_id, exam_id) VALUES ($1, $2) RETURNING id";
        $user_exam_result = pg_query_params($con, $user_exam_query, array($id, $exam_id));

        if (!$user_exam_result) {
            echo "Error inserting user exam: " . pg_last_error($con);
            exit;
        }

        $user_exam_row = pg_fetch_assoc($user_exam_result);
        $user_exam_id = $user_exam_row['id'];

        $auth_code = ($is_restricted === 't') ? str_pad(mt_rand(0, 999999), 6, '0', STR_PAD_LEFT) : null;
        $session_status = ($is_restricted === 't') ? 'pending' : 'active';

        // session_start stays NULL until the candidate clicks "I am ready to begin"
        $session_query = "INSERT INTO test_user_sessions (user_exam_id, status, auth_code) VALUES ($1, $2, $3) RETURNING id";
        $session_result = pg_query_params($con, $session_query, array($user_exam_id, $session_status, $auth_code));

        if (!$session_result) {
            echo "Error inserting session: " . pg_last_error($con);
            exit;
        }

        $session_row = pg_fetch_assoc($session_result);
        $session_name = $session_row['id'];

        $language = $exam_language;
        $language_filter = '';
        if ($language === 'Hindi') {
            $language_filter = "AND q_language = 'Hindi'";
        } elseif ($language === 'English') {
            $language_filter = "AND q_language = 'English'";
        } elseif ($language === 'Hindi,English' || $language === 'English,Hindi') {
            $language_filter = "AND q_language IN ('Hindi', 'English')";
        } else {
            echo "Error: Invalid language configuration for the exam.";
            exit;
        }

        $category_query = "
        SELECT ec.category_id, ec.question_count, COALESCE(c.name, 'General') AS category_name
        FROM test_exam_categories ec
        LEFT JOIN test_categories c ON c.id = ec.category_id
        WHERE ec.exam_id = $1
        ORDER BY c.name NULLS LAST";
        $category_result = pg_query_params($con, $category_query, array($exam_id));
        $category_data = [];
        while ($row = pg_fetch_assoc($category_result)) {
            $category_data[] = $row;
        }

        if (empty($category_data)) {
            echo "Error: No categories found for this exam.";
            exit;
        }

        $questions = [];
        foreach ($category_data as $category) {
            $category_id = $category['category_id'];
            $category_name = $category['category_name'];
            $question_count = $category['question_count'];

            if ($question_count > 0) {
                $question_query = "
        WITH random_questions AS (
            SELECT id AS question_id, question_text
            FROM test_questions
            WHERE category_id = $1
            AND is_active = TRUE
            $language_filter
            ORDER BY RANDOM()
            LIMIT $2
        )
        SELECT rq.question_id, rq.question_text, o.option_key, o.option_text
        FROM random_questions rq
        JOIN test_options o ON rq.question_id = o.question_id
        ORDER BY rq.question_id, o.option_key";
                $result = pg_query_params($con, $question_query, array($category_id, $question_count));

                if (!$result) {
                    echo "Error: Failed to fetch questions for category $category_id.";
                    exit;
                }

                while ($row = pg_fetch_assoc($result)) {
                    if (!isset($questions[$row['question_id']])) {
                        $questions[$row['question_id']] = [
                            'question_text' => $row['question_text'],
                            'category_id' => (int) $category_id,
                            'category_name' => $category_name,
                            'selected_option' => null,
                            'marked_for_review' => 'f',
                            'options' => []
                        ];
                    }
                    $questions[$row['question_id']]['options'][] = [
                        'option_key' => $row['option_key'],
                        'option_text' => $row['option_text']
                    ];
                }
            }
        }

        foreach ($questions as $question_id => $q_data) {
            $insert_answer_query = "INSERT INTO test_user_answers (user_exam_id, question_id, selected_option) VALUES ($1, $2, $3)";
            pg_query_params($con, $insert_answer_query, array($user_exam_id, $question_id, null));
        }

        header("Location: exam.php?exam_id=$exam_id&session_name=$session_name");
        exit;
    }

    if ($is_restricted === 't') {
        $session_query = "SELECT auth_code, status FROM test_user_sessions WHERE id = $1";
        $session_result = pg_query_params($con, $session_query, array($session_name));

        if (!$session_result) {
            echo "Database query failed: " . pg_last_error($con);
            exit;
        }

        $session_row = pg_fetch_assoc($session_result);
        if (!$session_row) {
            echo "Error: Session not found.";
            exit;
        }

        $stored_auth_code = $session_row['auth_code'];
        $session_status = $session_row['status'];

        if ($session_status === 'pending') {
            if (!$auth_code) {
                echo '
            <script type="text/javascript">
                var otp = prompt("This is a restricted exam. Please enter the 6-digit OTP to proceed.\\n\\nTo receive the OTP, please contact RSSI Support Team.");
                if (otp !== null) {
                    window.location.href = "exam.php?exam_id=' . $exam_id . '&session_name=' . $session_name . '&auth_code=" + otp;
                } else {
                    window.location.href = "my_exam.php";
                }
            </script>';
                exit;
            } else {
                if ($auth_code === $stored_auth_code) {
                    // OTP is correct: activate the session, but do NOT start the clock yet
                    $update_query = "UPDATE test_user_sessions SET status = 'active' WHERE id = $1";
                    $update_result = pg_query_params($con, $update_query, array($session_name));

                    if (!$update_result) {
                        echo "Database query failed: " . pg_last_error($con);
                        exit;
                    }
                } else {
                    echo "<script>alert('Invalid OTP. Please try again.'); window.location.href = 'exam.php?exam_id=$exam_id&session_name=$session_name';</script>";
                    exit;
                }
            }
        }
    }
}

// Get user display name safely
$email = $_SESSION['eid'];
$user_query = pg_query_params($con, "SELECT name FROM test_users WHERE email = $1", [$email]);
$user = $user_query ? pg_fetch_assoc($user_query) : null;
$displayName = $user['name'] ?? explode('@', $email)[0];
// Candidate photo (uploaded on iExplore, else staff record, else application), shown like an admit card
if (!function_exists('iex_user_photo')) require_once __DIR__ . '/../../util/iexplore_media.php';
$candPhoto = iex_user_photo($con, (string) $email, 240)['url'];
$candInitials = iex_initials((string) $displayName);
$avatarHtml = function (string $cls) use ($candPhoto, $candInitials) {
    $ini = htmlspecialchars($candInitials);
    if ($candPhoto === '') return '<div class="' . $cls . ' is-ini">' . $ini . '</div>';
    return '<div class="' . $cls . ' has-pic"><img src="' . htmlspecialchars($candPhoto) . '" alt="Candidate photo" draggable="false"'
        . ' onerror="this.parentNode.classList.replace(\'has-pic\',\'is-ini\');this.parentNode.textContent=\'' . $ini . '\'"></div>';
};

// Determine whether the user already has progress in this session (skip pre-exam screens on reload)
$hasProgress = false;
foreach ($questions as $q) {
    if ($q['selected_option'] !== null || $q['marked_for_review'] === 't') {
        $hasProgress = true;
        break;
    }
}
$totalQuestions = count($questions);
$skipIntro = $timer_started || $hasProgress;   // exam already begun: go straight to the questions

// Build sections for section-wise mode (or single "All Questions" section otherwise)
$sections = [];
$questionSectionMeta = []; // questionId => ['section_index' => int, 'section_seq' => int]
if ($section_wise && $totalQuestions > 0) {
    $secIndexByCat = [];
    $globalIdx = 0;
    foreach ($questions as $qId => $qData) {
        $catKey = (string) ($qData['category_id'] ?? 0);
        if (!isset($secIndexByCat[$catKey])) {
            $secIndexByCat[$catKey] = count($sections);
            $sections[] = [
                'id' => $catKey,
                'name' => $qData['category_name'] ?: 'General',
                'question_indices' => []
            ];
        }
        $sIdx = $secIndexByCat[$catKey];
        $sections[$sIdx]['question_indices'][] = $globalIdx;
        $questionSectionMeta[$qId] = [
            'section_index' => $sIdx,
            'section_seq' => count($sections[$sIdx]['question_indices'])
        ];
        $globalIdx++;
    }
} else {
    $sections[] = [
        'id' => 'all',
        'name' => 'All Questions',
        'question_indices' => $totalQuestions > 0 ? range(0, $totalQuestions - 1) : []
    ];
    $seq = 1;
    foreach ($questions as $qId => $qData) {
        $questionSectionMeta[$qId] = [
            'section_index' => 0,
            'section_seq' => $seq++
        ];
    }
}

function renderGeneralInstructions($total_duration, $totalQuestions)
{
?>
    <h5>Please read the instructions carefully</h5>

    <div class="inst-section-title">General Instructions:</div>
    <ol>
        <li>Total duration of examination is <strong><?= (int) $total_duration ?> minutes</strong>. Total questions: <strong><?= (int) $totalQuestions ?></strong>.</li>
        <li>The clock will be set at the server. The countdown timer in the top right corner of screen will display the remaining time available for you to complete the examination. When the timer reaches zero, the examination will end by itself. You will not be required to end or submit your examination.</li>
        <li>
            The Question Palette displayed on the right side of screen will show the status of each question using one of the following symbols:
            <ul class="inst-legend-list">
                <li>
                    <span class="q-badge q-badge-sm status-not-visited">1</span>
                    <span>You have not visited the question yet.</span>
                </li>
                <li>
                    <span class="q-badge q-badge-sm status-not-answered">2</span>
                    <span>You have not answered the question.</span>
                </li>
                <li>
                    <span class="q-badge q-badge-sm status-answered">3</span>
                    <span>You have answered the question.</span>
                </li>
                <li>
                    <span class="q-badge q-badge-sm status-marked">4</span>
                    <span>You have NOT answered the question, but have marked the question for review.</span>
                </li>
                <li>
                    <span class="q-badge q-badge-sm status-answered-marked">5</span>
                    <span>The question(s) "Answered and Marked for Review" will be considered for evaluation.</span>
                </li>
            </ul>
        </li>
        <li>The Marked for Review status for a question simply indicates that you would like to look at that question again.</li>
        <li>You can click on the "&lt;" / "&gt;" arrow which appears to the left of question palette to collapse the question palette thereby maximizing the question window.</li>
    </ol>

    <div class="inst-section-title mt-3">Navigating to a Question:</div>
    <ol start="6">
        <li>To answer a question, do the following:
            <ol type="a">
                <li>Click on the question number in the Question Palette at the right of your screen to go to that numbered question directly.</li>
                <li>Click on <strong>Save &amp; Next</strong> to save your answer for the current question and then go to the next question.</li>
                <li>Click on <strong>Mark for Review &amp; Next</strong> to save your answer for the current question, mark it for review, and then go to the next question.</li>
            </ol>
        </li>
    </ol>

    <div class="inst-section-title mt-3">Answering a Question:</div>
    <ol start="7">
        <li>Procedure for answering a multiple choice type question:
            <ol type="a">
                <li>To select your answer, click on the button of one of the options.</li>
                <li>To deselect your chosen answer, click on the <strong>Clear Response</strong> button.</li>
                <li>To change your chosen answer, click on the button of another option.</li>
                <li>To save your answer, you MUST click on the <strong>Save &amp; Next</strong> button.</li>
            </ol>
        </li>
    </ol>
<?php
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>iExplore - Assessment Examination Center</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            height: 100%;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
            color: #222;
            background: #fff;
            overflow: hidden;
        }

        .hidden-screen {
            display: none !important;
        }

        /* =========================================================
           PRE-EXAM SCREENS (Instructions & Other Important Info)
           ========================================================= */
        .inst-shell {
            display: flex;
            flex-direction: column;
            height: 100vh;
            width: 100vw;
        }

        .inst-top-bar {
            height: 44px;
            background: #2f5597;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            font-weight: 600;
            font-size: 14px;
            flex-shrink: 0;
        }

        .inst-main-grid {
            flex: 1;
            display: flex;
            min-height: 0;
            border-bottom: 1px solid #ccc;
        }

        .inst-left-col {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            border-right: 1px solid #999;
        }

        .inst-sub-header {
            background: #bce8f1;
            color: #3a6f8f;
            font-size: 18px;
            font-weight: 700;
            padding: 8px 14px;
            border-bottom: 1px solid #a6d5e0;
            flex-shrink: 0;
        }

        .inst-scroll-body {
            flex: 1;
            overflow-y: auto;
            padding: 20px 28px;
            line-height: 1.6;
            font-size: 13.5px;
        }

        .inst-scroll-body h5 {
            text-align: center;
            font-size: 16px;
            font-weight: 600;
            margin-bottom: 18px;
            font-family: Georgia, "Times New Roman", serif;
        }

        .inst-section-title {
            font-weight: 700;
            text-decoration: underline;
            margin-bottom: 10px;
        }

        .inst-legend-list {
            list-style: none;
            padding-left: 18px;
            margin: 10px 0 14px;
        }

        .inst-legend-list li {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 8px;
        }

        .inst-footer-actions {
            border-top: 1px solid #dcdcdc;
            padding: 12px 18px;
            background: #fff;
            flex-shrink: 0;
        }

        .inst-next-row {
            display: flex;
            justify-content: flex-end;
        }

        .inst-btn-outline {
            background: #fff;
            border: 1px solid #ccc;
            padding: 7px 20px;
            font-size: 14px;
            font-weight: 600;
            border-radius: 2px;
            cursor: pointer;
            color: #222;
        }

        .inst-btn-outline:hover {
            background: #f3f3f3;
        }

        .inst-declaration-row {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            font-size: 12px;
            line-height: 1.45;
            margin-bottom: 14px;
        }

        .inst-declaration-row input[type="checkbox"] {
            margin-top: 3px;
            width: 15px;
            height: 15px;
            cursor: pointer;
            flex-shrink: 0;
        }

        .inst-ready-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: relative;
        }

        .btn-ready-begin {
            background: #6fb2d9;
            color: #fff;
            border: none;
            padding: 9px 26px;
            font-size: 14px;
            font-weight: 600;
            border-radius: 2px;
            cursor: not-allowed;
            margin: 0 auto;
            transition: background 0.15s ease;
        }

        .btn-ready-begin.enabled {
            background: #2f7fc1;
            cursor: pointer;
        }

        .btn-ready-begin.enabled:hover {
            background: #2468a0;
        }

        .inst-right-col {
            width: 240px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            background: #fff;
        }

        .inst-right-top-band {
            width: 100%;
            height: 41px;
            background: #d9dde2;
            border-bottom: 1px solid #ccc;
        }

        .candidate-avatar-circle.has-pic, .mini-avatar.has-pic { overflow: hidden; padding: 0; background: #e9edf2; }
        .candidate-avatar-circle.has-pic img, .mini-avatar.has-pic img { width: 100%; height: 100%; object-fit: cover; display: block; pointer-events: none; }
        .candidate-avatar-circle.is-ini { font-size: 30px; font-weight: 700; }
        .mini-avatar.is-ini { font-size: 20px; font-weight: 700; }

        .candidate-avatar-box {
            margin-top: 22px;
            text-align: center;
        }

        .candidate-avatar-circle {
            width: 82px;
            height: 82px;
            margin: 0 auto 10px;
            border-radius: 6px;
            background: linear-gradient(145deg, #dce6f2, #b8cae0);
            border: 1px solid #9ab0c9;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #2c4a70;
            font-size: 46px;
        }

        .candidate-display-name {
            font-weight: 700;
            color: #2a568f;
            font-size: 14px;
        }

        .inst-bottom-strip {
            height: 24px;
            background: #5c717e;
            color: #fff;
            font-size: 11px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        /* =========================================================
           EXAM UI SHELL (TCS iON Layout)
           ========================================================= */
        .exam-shell {
            display: flex;
            flex-direction: column;
            height: 100vh;
            width: 100vw;
        }

        /* Top Dark Bar */
        .exam-top-bar {
            height: 36px;
            background: #363636;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 12px;
            font-size: 13px;
            flex-shrink: 0;
        }

        .exam-title-gold {
            color: #f4d03f;
            font-weight: 700;
            font-size: 13px;
        }

        .exam-top-links {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .exam-top-link {
            color: #fff;
            text-decoration: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12.5px;
            background: none;
            border: none;
            padding: 2px 4px;
        }

        .exam-top-link:hover {
            color: #f4d03f;
        }

        .icon-info-circle {
            color: #4aa3df;
            font-size: 15px;
        }

        .icon-paper-green {
            color: #7cc576;
            font-size: 15px;
        }

        /* Header Sub-grid (Left tabs/timer + Right Candidate) */
        .exam-header-grid {
            display: flex;
            border-bottom: 1px solid #c5c5c5;
            flex-shrink: 0;
            background: #fff;
        }

        .exam-header-left {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .paper-badge-row {
            background: #eeeeee;
            padding: 5px 10px;
            border-bottom: 1px solid #d5d5d5;
        }

        .paper-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #337ab7;
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 3px;
        }

        .sections-timer-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 4px 12px;
            border-bottom: 1px solid #dcdcdc;
            font-size: 12.5px;
        }

        .sections-label {
            color: #555;
            font-weight: 600;
        }

        .time-left-box {
            font-weight: 700;
            font-size: 13px;
            color: #111;
        }

        .time-left-box.warning {
            color: #c9302c;
        }

        .section-tabs-row {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            padding: 0 10px;
            background: #fafafa;
            border-bottom: 1px solid #d0d0d0;
            gap: 4px;
        }

        .section-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            font-size: 12.5px;
            font-weight: 700;
            border: 1px solid #ccc;
            border-bottom: none;
            background: #f5f5f5;
            color: #2f7fc1;
            cursor: pointer;
            margin-top: 3px;
            border-radius: 2px 2px 0 0;
        }

        .section-tab:hover {
            background: #e9eff7;
        }

        .section-tab.active {
            background: #337ab7;
            border-color: #2e6da4;
            color: #fff;
        }

        .section-tab .tab-info-icon {
            font-size: 13px;
            color: #2f7fc1;
        }

        .section-tab.active .tab-info-icon {
            color: #fff;
        }

        .exam-header-right {
            width: 260px;
            flex-shrink: 0;
            border-left: 1px solid #c5c5c5;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 6px 12px;
            background: #fff;
        }

        .mini-avatar {
            width: 58px;
            height: 62px;
            border-radius: 4px;
            background: linear-gradient(145deg, #dce6f2, #b8cae0);
            border: 1px solid #9ab0c9;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #2c4a70;
            font-size: 32px;
            flex-shrink: 0;
        }

        .mini-candidate-info {
            min-width: 0;
        }

        .mini-candidate-name {
            font-weight: 700;
            font-size: 13.5px;
            color: #222;
            word-break: break-word;
        }

        /* Main Split Workspace */
        .exam-workspace {
            flex: 1;
            display: flex;
            min-height: 0;
            position: relative;
        }

        /* Left Question Pane */
        .question-pane {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            background: #fff;
        }

        .q-meta-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 5px 12px;
            border-bottom: 1px solid #dcdcdc;
            font-size: 12px;
            font-weight: 700;
            background: #fff;
            flex-shrink: 0;
        }

        .q-number-bar {
            padding: 6px 12px;
            border-bottom: 1px solid #dcdcdc;
            font-weight: 700;
            font-size: 14px;
            background: #fff;
            flex-shrink: 0;
        }

        .q-scroll-area {
            flex: 1;
            overflow-y: auto;
            padding: 16px 22px;
            position: relative;
        }

        .q-watermark,
        .ion-qp-body {
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='260' height='160'%3E%3Ctext x='15' y='95' transform='rotate(-32 130 80)' font-family='Arial' font-size='14' font-weight='bold' fill='rgba(0,0,0,0.065)'%3E<?= rawurlencode(htmlspecialchars($displayName . ' | #' . $user_exam_id, ENT_QUOTES, 'UTF-8')) ?>%3C/text%3E%3C/svg%3E");
            background-repeat: repeat;
        }

        .q-watermark {
            position: absolute;
            inset: 0;
            pointer-events: none;
            user-select: none;
            z-index: 0;
        }

        .question-container {
            position: relative;
            z-index: 1;
        }

        .question-image { margin: 4px 0 14px; }
        .question-image img { max-width: 100%; max-height: 420px; border: 1px solid #e3e6ea; border-radius: 8px; background: #fff; cursor: zoom-in; }
        /* Result screens (after submitting) */
        body.result-mode { overflow: auto; height: auto; background: #f4f6fa; min-height: 100vh; }
        .rs-card .fbx, .rs-card .fbx-done { max-width: none !important; }
        .rs-hide { display: none !important; }
        .rs-wrap { max-width: 760px; margin: 0 auto; padding: 28px 16px 48px; font-size: 15px; }
        .rs-top { margin-bottom: 18px; }
        .rs-examname { text-align: center; font-size: .85rem; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; margin-bottom: 14px; }
        .rs-tl { list-style: none; display: flex; padding: 0; margin: 0; }
        .rs-tl li { flex: 1; position: relative; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 6px; }
        .rs-tl li::before { content: ''; position: absolute; top: 17px; left: -50%; right: 50%; height: 3px; background: #dfe4ec; z-index: 0; }
        .rs-tl li:first-child::before { display: none; }
        .rs-tl li.done::before, .rs-tl li.now::before { background: #2f6fed; }
        .rs-tl .dot { position: relative; z-index: 1; width: 36px; height: 36px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; background: #fff; border: 3px solid #dfe4ec; color: #9aa3b2; transition: all .3s; }
        .rs-tl li.done .dot { background: #2f6fed; border-color: #2f6fed; color: #fff; }
        .rs-tl li.now .dot { border-color: #2f6fed; color: #2f6fed; box-shadow: 0 0 0 5px rgba(47, 111, 237, .15); }
        .rs-tl b { display: block; font-size: .88rem; color: #1f2937; }
        .rs-tl small { display: block; font-size: .76rem; color: #8a93a3; }
        .rs-tl li:not(.done):not(.now) b { color: #9aa3b2; }
        .rs-card { background: #fff; border: 1px solid #e3e8ef; border-radius: 14px; padding: 26px 28px; box-shadow: 0 6px 24px rgba(20, 40, 80, .06); }
        .rs-intro { display: flex; gap: 16px; align-items: flex-start; padding-bottom: 18px; margin-bottom: 18px; border-bottom: 1px solid #eef1f5; }
        .rs-intro h4 { margin: 0 0 4px; font-size: 1.2rem; }
        .rs-intro p { margin: 0; color: #5b6472; font-size: .92rem; }
        .rs-icon { flex: none; width: 50px; height: 50px; border-radius: 14px; background: #eef3ff; color: #2f6fed; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; }
        .rs-thanks { text-align: center; color: #5b6472; font-size: .92rem; margin-bottom: 18px; }
        .rs-thanks i { color: #2f6fed; }
        .rs-result { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 28px; }
        .rs-ring { position: relative; width: 150px; height: 150px; }
        .rs-ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
        .rs-ring circle { fill: none; stroke-width: 11; }
        .rs-ring .bg { stroke: #edf0f5; }
        .rs-ring .fg { stroke: #2f6fed; stroke-linecap: round; stroke-dasharray: 326.73; stroke-dashoffset: 326.73; transition: stroke-dashoffset 1.1s ease; }
        .rs-ring.pass .fg { stroke: #1f9d61; }
        .rs-ring.fail .fg { stroke: #e08a2e; }
        .rs-pct { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
        .rs-pct b { font-size: 2rem; line-height: 1; color: #1f2937; }
        .rs-pct small { color: #8a93a3; font-size: .78rem; margin-top: 4px; }
        .rs-big { font-size: 2.4rem; font-weight: 700; color: #1f2937; line-height: 1.1; }
        .rs-big small { font-size: 1.3rem; color: #8a93a3; font-weight: 600; }
        .rs-sub { color: #6b7280; font-size: .9rem; margin-bottom: 10px; }
        .rs-chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .rs-chips span { border-radius: 20px; padding: 4px 12px; font-size: .84rem; background: #f4f6fa; color: #4b5563; }
        .rs-chips .ok i { color: #1f9d61; }
        .rs-chips .no i { color: #d9534f; }
        .rs-chips .skip i { color: #9aa3b2; }
        .rs-pass { margin: 20px 0 0; padding: 12px 16px; border-radius: 10px; font-size: .92rem; display: flex; gap: 10px; align-items: center; }
        .rs-pass.yes { background: #e8f6ef; color: #17734a; }
        .rs-pass.notyet { background: #fff5e8; color: #9a5a12; }
        .rs-pass i { font-size: 1.3rem; }
        .rs-actions { display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 24px; padding-top: 20px; border-top: 1px solid #eef1f5; }
        .rs-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 10px; border: 1px solid #d5dbe4; color: #1f2937; text-decoration: none; font-weight: 600; font-size: .92rem; background: #fff; }
        .rs-btn:hover { background: #f4f6fa; color: #1f2937; }
        .rs-btn.primary { background: #2f6fed; border-color: #2f6fed; color: #fff; }
        .rs-btn.primary:hover { background: #255fd0; color: #fff; }
        .rs-btn.cert { background: #1f9d61; border-color: #1f9d61; color: #fff; }
        .rs-fbsaved { margin-top: 20px; padding-top: 18px; border-top: 1px solid #eef1f5; }
        @media (max-width: 560px) { .rs-card { padding: 20px 16px; } .rs-tl small { display: none; } .rs-result { gap: 18px; } }

        /* Picture placeholder with a loader (slow connections) */
        .img-ph { position: relative; display: inline-block; vertical-align: top; max-width: 100%; }
        .img-ph.loading, .img-ph.failed { min-width: 220px; min-height: 140px; background: #f3f5f8; border-radius: 8px; }
        .img-ph.loading img, .img-ph.failed img { opacity: 0; }
        .img-ph.loading::after { content: ''; position: absolute; top: 50%; left: 50%; width: 30px; height: 30px; margin: -24px 0 0 -15px; border: 3px solid #d5dbe4; border-top-color: #2f6fed; border-radius: 50%; animation: imgph-spin .8s linear infinite; }
        .img-ph.loading::before { content: 'Loading picture…'; position: absolute; left: 0; right: 0; top: 50%; margin-top: 14px; text-align: center; font-size: .8rem; color: #6b7280; }
        .img-ph.failed::before { content: 'The picture did not load. Tap here to try again.'; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; text-align: center; padding: 10px; font-size: .82rem; color: #9a3412; cursor: pointer; }
        @keyframes imgph-spin { to { transform: rotate(360deg); } }
        .zoom-spin { position: absolute; top: 50%; left: 50%; width: 40px; height: 40px; margin: -20px 0 0 -20px; border: 4px solid rgba(255, 255, 255, .25); border-top-color: #fff; border-radius: 50%; animation: imgph-spin .8s linear infinite; display: none; }
        .img-zoom.busy .zoom-spin { display: block; }
        .img-zoom.busy img { visibility: hidden; }
        /* Enlarged picture on the same page (candidates must not leave the exam tab) */
        .img-zoom { position: fixed; inset: 0; z-index: 3000; background: rgba(15, 20, 30, .88); display: none; align-items: center; justify-content: center; padding: 24px; }
        .img-zoom.open { display: flex; }
        .img-zoom img { max-width: 100%; max-height: 100%; background: #fff; border-radius: 6px; box-shadow: 0 10px 40px rgba(0, 0, 0, .4); cursor: zoom-out; touch-action: pinch-zoom; }
        .img-zoom .zoom-close { position: absolute; top: 14px; right: 18px; border: 0; background: rgba(255, 255, 255, .15); color: #fff; font-size: 1.6rem; line-height: 1; width: 44px; height: 44px; border-radius: 50%; cursor: pointer; }
        .img-zoom .zoom-hint { position: absolute; bottom: 14px; left: 0; right: 0; text-align: center; color: rgba(255, 255, 255, .75); font-size: .85rem; }
        .ion-qp-img { display: block; max-width: 220px; max-height: 140px; margin: 6px 0; border: 1px solid #e3e6ea; border-radius: 6px; }

        .question-text {
            font-size: 14.5px;
            line-height: 1.65;
            margin-bottom: 18px;
            color: #111;
        }

        .options-container {
            display: flex;
            flex-direction: column;
            gap: 8px;
            max-width: 820px;
        }

        .option-label {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 7px 10px;
            border-radius: 3px;
            cursor: pointer;
            transition: background 0.15s;
            font-size: 14px;
        }

        .option-label:hover {
            background: #f3f7fb;
        }

        .option-input {
            margin-top: 4px;
            cursor: pointer;
        }

        .q-action-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 12px;
            border-top: 1px solid #cfcfcf;
            background: #fff;
            flex-shrink: 0;
            gap: 8px;
            flex-wrap: wrap;
        }

        .q-action-left {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .btn-ion-outline {
            background: #fff;
            border: 1px solid #c4c4c4;
            color: #222;
            padding: 6px 14px;
            font-size: 13px;
            border-radius: 2px;
            cursor: pointer;
        }

        .btn-ion-outline:hover:not(:disabled) {
            background: #f4f4f4;
            border-color: #999;
        }

        .btn-ion-outline:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        .btn-ion-primary {
            background: #2f7fc1;
            border: 1px solid #246aa5;
            color: #fff;
            padding: 6px 18px;
            font-size: 13px;
            font-weight: 700;
            border-radius: 2px;
            cursor: pointer;
        }

        .btn-ion-primary:hover {
            background: #2468a0;
        }

        /* Palette Collapse Handle */
        .palette-toggle-btn {
            position: absolute;
            right: 260px;
            top: 50%;
            transform: translateY(-50%);
            width: 16px;
            height: 44px;
            background: #222;
            color: #fff;
            border: none;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            z-index: 20;
            font-size: 11px;
            padding: 0;
            transition: right 0.2s ease;
        }

        .exam-workspace.palette-collapsed .palette-toggle-btn {
            right: 0;
        }

        .exam-workspace.palette-collapsed .palette-pane {
            display: none;
        }

        /* Right Palette Pane */
        .palette-pane {
            width: 260px;
            flex-shrink: 0;
            border-left: 1px solid #bdbdbd;
            background: #e5eef7;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }

        .legend-box {
            background: #fff;
            border-bottom: 1px solid #c5c5c5;
            padding: 8px 10px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px 8px;
            font-size: 11px;
            flex-shrink: 0;
        }

        .legend-item {
            display: flex;
            align-items: center;
            gap: 6px;
            line-height: 1.2;
        }

        .legend-item.full-span {
            grid-column: 1 / -1;
        }

        .palette-section-bar {
            background: #3c82be;
            color: #fff;
            font-weight: 700;
            font-size: 13px;
            padding: 6px 10px;
            flex-shrink: 0;
        }

        .palette-sub-title {
            padding: 6px 10px 4px;
            font-weight: 700;
            font-size: 12px;
            color: #222;
            flex-shrink: 0;
        }

        .palette-grid-wrap {
            flex: 1;
            overflow-y: auto;
            padding: 6px 10px 12px;
        }

        .palette-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
        }

        .palette-submit-bar {
            padding: 8px 12px;
            background: #e5eef7;
            border-top: 1px solid #c8d6e5;
            text-align: center;
            flex-shrink: 0;
        }

        .btn-ion-submit {
            background: #5fa8dc;
            border: 1px solid #4592ca;
            color: #fff;
            font-weight: 700;
            padding: 6px 26px;
            font-size: 13px;
            border-radius: 2px;
            cursor: pointer;
        }

        .btn-ion-submit:hover {
            background: #2f7fc1;
        }

        /* =========================================================
           TCS iON 5-STATE STATUS SHAPES (Legend + Palette Buttons)
           ========================================================= */
        .q-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            border: none;
            position: relative;
            user-select: none;
            flex-shrink: 0;
        }

        .q-badge-sm {
            width: 24px;
            height: 22px;
            font-size: 11px;
        }

        .q-badge-lg {
            width: 100%;
            height: 34px;
            font-size: 13px;
            cursor: pointer;
        }

        .q-badge-lg.current-q {
            outline: 2px solid #0b3c6f;
            outline-offset: 1px;
        }

        /* 1. Not Visited - Gray rounded square */
        .status-not-visited {
            background: linear-gradient(180deg, #f5f5f5 0%, #dcdcdc 100%);
            color: #222;
            border: 1px solid #b8b8b8;
            border-radius: 4px;
        }

        /* 2. Not Answered - Red downward shield */
        .status-not-answered {
            background: linear-gradient(180deg, #f05a30 0%, #c93312 100%);
            color: #fff;
            clip-path: polygon(0 0, 100% 0, 100% 70%, 50% 100%, 0 70%);
            border-radius: 3px 3px 0 0;
        }

        /* 3. Answered - Green upward shield */
        .status-answered {
            background: linear-gradient(180deg, #6dc148 0%, #3d8e25 100%);
            color: #fff;
            clip-path: polygon(50% 0, 100% 30%, 100% 100%, 0 100%, 0 30%);
            border-radius: 0 0 3px 3px;
        }

        /* 4. Marked for Review - Purple circle */
        .status-marked {
            background: radial-gradient(circle at 35% 30%, #8b5fc2 0%, #5b338c 100%);
            color: #fff;
            border-radius: 50%;
            width: 32px;
            margin: 0 auto;
        }

        .q-badge-sm.status-marked,
        .q-badge-sm.status-answered-marked {
            width: 24px;
            height: 24px;
            margin: 0;
        }

        /* 5. Answered & Marked for Review - Purple circle + green badge */
        .status-answered-marked {
            background: radial-gradient(circle at 35% 30%, #8b5fc2 0%, #5b338c 100%);
            color: #fff;
            border-radius: 50%;
            width: 32px;
            margin: 0 auto;
            overflow: visible;
        }

        .status-answered-marked::after {
            content: "";
            position: absolute;
            bottom: -1px;
            right: -1px;
            width: 10px;
            height: 10px;
            background: #4cae4c;
            border: 1.5px solid #fff;
            border-radius: 50%;
        }

        @media (max-width: 900px) {

            html,
            body {
                overflow: auto;
            }

            .inst-main-grid,
            .exam-workspace,
            .exam-header-grid {
                flex-direction: column;
            }

            .inst-right-col,
            .exam-header-right,
            .palette-pane {
                width: 100%;
                border-left: none;
                border-top: 1px solid #ccc;
            }

            .palette-toggle-btn {
                display: none;
            }
        }

        /* Anti-copy & print protection */
        #screen-instructions,
        #screen-other-instructions,
        #screen-exam,
        #questionPaperModal,
        #instructionsModal {
            -webkit-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
            user-select: none;
            -webkit-touch-callout: none;
        }

        @media print {
            body {
                display: none !important;
            }
        }

        /* TCS iON Modal Styling (Instructions & Exam Summary) */
        .ion-modal-content {
            border: 1px solid #2f7fc1;
            border-radius: 2px;
            overflow: hidden;
        }

        .ion-modal-header {
            background: #1e64b4;
            color: #fff;
            padding: 8px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .ion-modal-title {
            font-size: 14px;
            font-weight: 700;
            margin: 0;
        }

        .ion-modal-close {
            background: none;
            border: none;
            color: #fff;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            padding: 0 4px;
        }

        .ion-modal-close:hover {
            text-decoration: underline;
        }

        .ion-timer-note {
            color: #0000cc;
            font-size: 14.5px;
            margin-bottom: 10px;
        }

        .ion-inst-heading {
            text-align: center;
            color: #2f7fc1;
            font-weight: 700;
            font-size: 15px;
            margin-bottom: 12px;
        }

        .ion-qp-body {
            padding: 12px 24px 20px;
            background-color: #fff;
        }

        .ion-qp-section-title {
            color: #2f7fc1;
            font-size: 21px;
            font-weight: 400;
            margin: 10px 0 16px;
        }

        .ion-qp-item {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            padding: 12px 0;
            border-bottom: 1px solid #d8d8d8;
            font-size: 13.5px;
        }

        .ion-qp-num {
            min-width: 44px;
            color: #222;
            font-weight: 400;
            flex-shrink: 0;
        }

        .ion-qp-content {
            flex: 1;
            min-width: 0;
        }

        .ion-qp-qtext {
            color: #111;
            margin-bottom: 8px;
            line-height: 1.5;
        }

        .ion-qp-meta {
            font-size: 12.5px;
            font-style: italic;
            color: #222;
        }

        .ion-summary-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.45);
            display: flex;
            justify-content: center;
            align-items: center;
            z-index: 2000;
            padding: 16px;
        }

        .ion-summary-dialog {
            background: #fff;
            border: 1px solid #2f7fc1;
            border-radius: 2px;
            max-width: 760px;
            width: 100%;
            box-shadow: 0 6px 24px rgba(0, 0, 0, 0.25);
            overflow: hidden;
        }

        .ion-summary-body {
            padding: 18px 20px;
            background: #fff;
        }

        .ion-summary-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
            margin-bottom: 16px;
        }

        .ion-summary-table th,
        .ion-summary-table td {
            border: 1px solid #bfd1e5;
            padding: 8px 10px;
            text-align: center;
        }

        .ion-summary-table th {
            background: #e5eef7;
            color: #1f3b5c;
            font-weight: 700;
        }

        .ion-summary-table tfoot td {
            background: #f3f7fb;
            font-weight: 700;
            color: #1f3b5c;
        }

        .ion-summary-table td:first-child,
        .ion-summary-table th:first-child {
            text-align: left;
        }

        .ion-summary-prompt {
            text-align: center;
            font-size: 13.5px;
            font-weight: 600;
            color: #222;
            margin-bottom: 4px;
        }

        .ion-summary-sub {
            text-align: center;
            font-size: 12px;
            color: #666;
            margin-bottom: 14px;
        }

        .ion-summary-actions {
            display: flex;
            justify-content: center;
            gap: 12px;
        }
    </style>
</head>

<body>
    <?php if ($show_form): ?>
        <div class="container py-5" style="max-width: 500px;">
            <form method="GET" action="">
                <label for="exam_id" class="form-label">Exam ID:</label>
                <div class="input-group mb-3">
                    <input type="text" name="exam_id" class="form-control" placeholder="Enter Exam ID" required>
                    <button class="btn btn-primary" type="submit">Submit</button>
                </div>
            </form>
        </div>
    <?php else: ?>

        <!-- =========================================================
             PAGE 1: GENERAL INSTRUCTIONS
             ========================================================= -->
        <div id="screen-instructions" class="inst-shell <?= $skipIntro ? 'hidden-screen' : '' ?>">
            <div class="inst-top-bar">
                <span>Rina Shiksha Sahayak Foundation &ndash; Online Examination</span>
                <a href="logout.php" class="text-white text-decoration-none small"><i class="bi bi-box-arrow-right me-1"></i>Logout</a>
            </div>

            <div class="inst-main-grid">
                <div class="inst-left-col">
                    <div class="inst-sub-header">Instructions</div>
                    <div class="inst-scroll-body">
                        <?php renderGeneralInstructions($total_duration, $totalQuestions); ?>
                    </div>

                    <div class="inst-footer-actions">
                        <div class="inst-next-row">
                            <button type="button" id="btn-to-other-inst" class="inst-btn-outline">Next &gt;</button>
                        </div>
                    </div>
                </div>

                <div class="inst-right-col">
                    <div class="inst-right-top-band"></div>
                    <div class="candidate-avatar-box">
                        <?= $avatarHtml('candidate-avatar-circle') ?>
                        <div class="candidate-display-name"><?= htmlspecialchars($displayName) ?></div>
                    </div>
                </div>
            </div>

            <div class="inst-bottom-strip">iExplore Assessment Portal</div>
        </div>

        <!-- =========================================================
             PAGE 2: OTHER IMPORTANT INSTRUCTIONS & DECLARATION
             ========================================================= -->
        <div id="screen-other-instructions" class="inst-shell hidden-screen">
            <div class="inst-top-bar">
                <span>Rina Shiksha Sahayak Foundation &ndash; Online Examination</span>
                <a href="logout.php" class="text-white text-decoration-none small"><i class="bi bi-box-arrow-right me-1"></i>Logout</a>
            </div>

            <div class="inst-main-grid">
                <div class="inst-left-col">
                    <div class="inst-sub-header">Other Important Instructions</div>
                    <div class="inst-scroll-body">
                        <div class="inst-section-title">Examination Rules &amp; Important Guidelines:</div>
                        <ul>
                            <li>Exam: <strong><?= htmlspecialchars($exam_name) ?></strong></li>
                            <li>Exam Language: <strong><?= htmlspecialchars($exam_language) ?></strong></li>
                            <li>Total Questions: <strong><?= $totalQuestions ?></strong> &nbsp;|&nbsp; Total Duration: <strong><?= $total_duration ?> minutes</strong></li>
                            <?php if ($section_wise && count($sections) > 1): ?>
                                <li><strong>Section-wise Exam:</strong> This test is divided into <strong><?= count($sections) ?> sections</strong> (<?= htmlspecialchars(implode(', ', array_column($sections, 'name'))) ?>). You can switch between sections anytime using the section tabs at the top.</li>
                            <?php endif; ?>
                            <?php if ($is_certification_course): ?>
                                <li><strong>Certification Course:</strong><?= $mastery_score !== null ? ' Achieve at least <strong>' . rtrim(rtrim(number_format($mastery_score, 2, '.', ''), '0'), '.') . '%</strong> to qualify for certification.' : ' This assessment counts toward certification.' ?></li>
                            <?php elseif ($mastery_score !== null): ?>
                                <li><strong>Mastery Score:</strong> Required passing/mastery score is <strong><?= rtrim(rtrim(number_format($mastery_score, 2, '.', ''), '0'), '.') ?>%</strong>.</li>
                            <?php endif; ?>
                            <li><strong>Tab Switching Policy:</strong> Switching browser tabs or leaving the exam window during the test is strictly prohibited. After <strong>2 warnings</strong>, the 3rd tab switch will automatically submit your examination.</li>
                            <li>Do not refresh or close the browser tab once the examination starts.</li>
                            <li>Click the <strong>Submit</strong> button in the bottom-right palette panel when you finish, or wait for the timer to expire for automatic submission.</li>
                            <li><strong>The exam timer starts only when you click "I am ready to begin".</strong> Time spent reading these instructions is not counted.</li>
                        </ul>
                    </div>

                    <div class="inst-footer-actions">
                        <div class="inst-declaration-row">
                            <input type="checkbox" id="agree-instructions">
                            <label for="agree-instructions" style="cursor:pointer;">
                                I have read and understood the instructions. All computer hardware allotted to me are in proper working condition. I declare that I am not in possession of / not wearing / not carrying any prohibited gadget like mobile phone, bluetooth devices etc. / any prohibited material with me into the Examination Hall. I agree that in case of not adhering to the instructions, I shall be liable to be debarred from this Test and/or to disciplinary action, which may include ban from future Tests / Examinations.
                            </label>
                        </div>
                        <div class="inst-ready-row">
                            <button type="button" id="btn-back-inst" class="inst-btn-outline">&lt; Previous</button>
                            <button type="button" id="btn-ready-begin" class="btn-ready-begin" disabled>I am ready to begin</button>
                            <span style="width: 105px;"></span>
                        </div>
                    </div>
                </div>

                <div class="inst-right-col">
                    <div class="inst-right-top-band"></div>
                    <div class="candidate-avatar-box">
                        <?= $avatarHtml('candidate-avatar-circle') ?>
                        <div class="candidate-display-name"><?= htmlspecialchars($displayName) ?></div>
                    </div>
                </div>
            </div>

            <div class="inst-bottom-strip">iExplore Assessment Portal</div>
        </div>

        <!-- =========================================================
             PAGE 3: EXAM UI (TCS iON Style)
             ========================================================= -->
        <div id="screen-exam" class="exam-shell <?= $skipIntro ? '' : 'hidden-screen' ?>">
            <!-- Top Dark Bar -->
            <div class="exam-top-bar">
                <div class="exam-title-gold"><?= htmlspecialchars($exam_name) ?></div>
                <div class="exam-top-links">
                    <button type="button" class="exam-top-link" data-bs-toggle="modal" data-bs-target="#instructionsModal">
                        <i class="bi bi-info-circle-fill icon-info-circle"></i> Instructions
                    </button>
                    <button type="button" class="exam-top-link" data-bs-toggle="modal" data-bs-target="#questionPaperModal">
                        <i class="bi bi-file-earmark-text-fill icon-paper-green"></i> Question Paper
                    </button>
                </div>
            </div>

            <!-- Header Sub-grid -->
            <div class="exam-header-grid">
                <div class="exam-header-left">
                    <div class="paper-badge-row">
                        <span class="paper-pill">
                            <?= htmlspecialchars($exam_name) ?> <i class="bi bi-info-circle-fill"></i>
                        </span>
                    </div>
                    <div class="sections-timer-row">
                        <span class="sections-label">Sections</span>
                        <div id="timer-container" class="time-left-box">Time Left : --:--</div>
                    </div>
                    <div class="section-tabs-row" id="section-tabs-row">
                        <?php foreach ($sections as $sIdx => $sec): ?>
                            <button type="button"
                                class="section-tab <?= $sIdx === 0 ? 'active' : '' ?>"
                                data-section-index="<?= $sIdx ?>"
                                title="<?= htmlspecialchars($sec['name']) ?> (<?= count($sec['question_indices']) ?> questions)">
                                <span><?= htmlspecialchars($sec['name']) ?></span>
                                <i class="bi bi-info-circle-fill tab-info-icon"></i>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="exam-header-right">
                    <?= $avatarHtml('mini-avatar') ?>
                    <div class="mini-candidate-info">
                        <div class="mini-candidate-name"><?= htmlspecialchars($displayName) ?></div>
                    </div>
                </div>
            </div>

            <!-- Main Workspace -->
            <div class="exam-workspace" id="exam-workspace">
                <!-- Left Question Area -->
                <div class="question-pane" id="exam-form">
                    <div class="q-meta-bar">
                        <span>Question Type: MCQ</span>
                        <span><span id="q-section-label"><?= htmlspecialchars($sections[0]['name'] ?? 'All Questions') ?></span> &nbsp;|&nbsp; Question <span id="current-q-num">1</span> of <span id="section-q-total"><?= count($sections[0]['question_indices'] ?? []) ?></span></span>
                    </div>
                    <div class="q-number-bar">
                        Question No . <span id="q-no-heading">1</span>
                    </div>

                    <div class="q-scroll-area">
                        <div class="q-watermark"></div>
                        <input type="hidden" id="user_exam_id" value="<?= htmlspecialchars((string) $user_exam_id) ?>" />

                        <div id="questions-wrapper">
                            <?php
                            $sequenceNumber = 1;
                            foreach ($questions as $questionId => $question):
                                $qMeta = $questionSectionMeta[$questionId];
                            ?>
                                <div class="question-container"
                                    data-question-id="<?= $questionId ?>"
                                    data-seq="<?= $sequenceNumber ?>"
                                    data-section-index="<?= $qMeta['section_index'] ?>"
                                    data-section-seq="<?= $qMeta['section_seq'] ?>"
                                    style="<?= $sequenceNumber > 1 ? 'display:none;' : '' ?>">
                                    <div class="question-text"><?= nl2br($question['question_text']) ?></div>
                                    <?php if (!empty($question['question_image'])): ?>
                                        <div class="question-image"><span class="img-ph">
                                            <img src="<?= htmlspecialchars($question['question_image']) ?>"
                                                data-full="<?= htmlspecialchars(str_replace('w=1200&h=900', 'w=1600&h=1600', $question['question_image'])) ?>"
                                                alt="Picture for this question" title="Click to enlarge" loading="lazy" tabindex="0" role="button"></span>
                                        </div>
                                    <?php endif; ?>

                                    <div class="options-container">
                                        <?php foreach ($question['options'] as $option): ?>
                                            <label class="option-label">
                                                <input type="radio"
                                                    class="option-input"
                                                    name="question-<?= $questionId ?>"
                                                    value="<?= htmlspecialchars($option['option_key']) ?>">
                                                <span><?= $option['option_text'] ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php
                                $sequenceNumber++;
                            endforeach; ?>
                        </div>
                    </div>

                    <!-- Bottom Sticky Action Bar -->
                    <div class="q-action-bar">
                        <div class="q-action-left">
                            <button type="button" class="btn-ion-outline" id="btn-mark-next">Mark for Review &amp; Next</button>
                            <button type="button" class="btn-ion-outline" id="btn-clear-response">Clear Response</button>
                            <button type="button" class="btn-ion-outline" id="btn-prev-q" disabled>&lt; Previous</button>
                        </div>
                        <div>
                            <button type="button" class="btn-ion-primary" id="btn-save-next">Save &amp; Next</button>
                        </div>
                    </div>
                </div>

                <!-- Collapse/Expand Palette Handle -->
                <button type="button" class="palette-toggle-btn" id="palette-toggle-btn" title="Toggle Question Palette">
                    <i class="bi bi-chevron-right" id="palette-toggle-icon"></i>
                </button>

                <!-- Right Question Palette Sidebar -->
                <div class="palette-pane" id="palette-pane">
                    <div class="legend-box">
                        <div class="legend-item">
                            <span class="q-badge q-badge-sm status-answered" id="count-answered">0</span>
                            <span>Answered</span>
                        </div>
                        <div class="legend-item">
                            <span class="q-badge q-badge-sm status-not-answered" id="count-not-answered">0</span>
                            <span>Not Answered</span>
                        </div>
                        <div class="legend-item">
                            <span class="q-badge q-badge-sm status-not-visited" id="count-not-visited">0</span>
                            <span>Not Visited</span>
                        </div>
                        <div class="legend-item">
                            <span class="q-badge q-badge-sm status-marked" id="count-marked">0</span>
                            <span>Marked for Review</span>
                        </div>
                        <div class="legend-item full-span">
                            <span class="q-badge q-badge-sm status-answered-marked" id="count-answered-marked">0</span>
                            <span>Answered &amp; Marked for Review (will also be evaluated)</span>
                        </div>
                    </div>

                    <div class="palette-section-bar" id="palette-section-title"><?= htmlspecialchars($sections[0]['name'] ?? 'Questions') ?></div>
                    <div class="palette-sub-title">Choose a Question</div>

                    <div class="palette-grid-wrap">
                        <div class="palette-grid" id="status-list">
                            <?php
                            $sequenceNumber = 1;
                            foreach ($questions as $questionId => $question):
                                $qMeta = $questionSectionMeta[$questionId];
                            ?>
                                <button type="button"
                                    class="q-badge q-badge-lg status-not-visited palette-btn"
                                    data-index="<?= $sequenceNumber - 1 ?>"
                                    data-question-id="<?= $questionId ?>"
                                    data-section-index="<?= $qMeta['section_index'] ?>"
                                    data-section-seq="<?= $qMeta['section_seq'] ?>"
                                    style="<?= $qMeta['section_index'] === 0 ? '' : 'display:none;' ?>">
                                    <?= $qMeta['section_seq'] ?>
                                </button>
                            <?php
                                $sequenceNumber++;
                            endforeach; ?>
                        </div>
                    </div>

                    <div class="palette-submit-bar">
                        <button type="button" class="btn-ion-submit" id="btn-submit-exam">Submit</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- After submitting: (1) short feedback, then (2) the result -->
        <?php
        $fbGate = !empty($user_exam_id) && qb_has_table($con, 'test_exam_feedback');
        $fbSaved = $fbGate ? fb_load($con, $user_exam_id) : null;
        $askFb = $fbGate && !$fbSaved;
        ?>
        <div id="result-container" class="rs-wrap rs-hide">
            <div class="rs-top">
                <div class="rs-examname"><?= htmlspecialchars($exam_name) ?></div>
                <ol class="rs-tl" id="rs-tl">
                    <li class="done"><span class="dot"><i class="bi bi-check-lg"></i></span><div><b>Exam submitted</b><small>Your answers are saved</small></div></li>
                    <?php if ($fbGate): ?>
                        <li class="<?= $askFb ? 'now' : 'done' ?>" id="tl-fb"><span class="dot"><?= $askFb ? '2' : '<i class="bi bi-check-lg"></i>' ?></span><div><b>Quick feedback</b><small>Less than a minute</small></div></li>
                    <?php endif; ?>
                    <li class="<?= $askFb ? '' : 'now' ?>" id="tl-score"><span class="dot"><?= $fbGate ? '3' : '2' ?></span><div><b>Your result</b><small>Score and analysis</small></div></li>
                </ol>
            </div>

            <?php if ($askFb): ?>
                <div class="rs-card" id="step-feedback">
                    <div class="rs-intro">
                        <span class="rs-icon"><i class="bi bi-send-check"></i></span>
                        <div>
                            <h4>Your exam has been submitted</h4>
                            <p>Before you see your result, tell us how the exam went. It takes less than a minute and <b>does not change your score</b>. Feedback cannot be changed after you send it.</p>
                        </div>
                    </div>
                    <?php fb_render($user_exam_id, null, 'How would you rate this exam?', 'Submit feedback and see my result'); ?>
                </div>
            <?php endif; ?>

            <div class="rs-card <?= $askFb ? 'rs-hide' : '' ?>" id="step-score">
                <div class="rs-thanks" id="rs-thanks"><?= $askFb ? '' : '<i class="bi bi-clipboard-check"></i> Your exam has been submitted.' ?></div>
                <div class="rs-result">
                    <div class="rs-ring">
                        <svg viewBox="0 0 120 120" aria-hidden="true">
                            <circle cx="60" cy="60" r="52" class="bg"></circle>
                            <circle cx="60" cy="60" r="52" class="fg" id="rs-arc"></circle>
                        </svg>
                        <div class="rs-pct"><b id="rs-pct">0%</b><small>score</small></div>
                    </div>
                    <div class="rs-nums">
                        <div class="rs-big"><span id="score">0</span><small> / <span id="rs-total">0</span></small></div>
                        <div class="rs-sub">questions answered correctly</div>
                        <div class="rs-chips">
                            <span class="ok"><i class="bi bi-check-circle"></i> <b id="rs-ok">0</b> right</span>
                            <span class="no"><i class="bi bi-x-circle"></i> <b id="rs-no">0</b> wrong</span>
                            <span class="skip"><i class="bi bi-dash-circle"></i> <b id="rs-skip">0</b> not answered</span>
                        </div>
                    </div>
                </div>
                <div class="rs-pass" id="rs-pass" hidden></div>
                <div class="rs-actions">
                    <?php if (!empty($session_name)): ?><a href="exam_analysis.php?session_name=<?= urlencode($session_name) ?>" class="rs-btn primary"><i class="bi bi-bar-chart-line"></i> See detailed analysis</a><?php endif; ?>
                    <?php if (!empty($session_name) && $is_certification_course): ?><a href="certificate.php?session_name=<?= urlencode($session_name) ?>" target="_blank" class="rs-btn cert" id="rs-cert" hidden><i class="bi bi-award"></i> Download certificate</a><?php endif; ?>
                    <a href="my_exam.php" class="rs-btn"><i class="bi bi-journal-text"></i> Go to My Exams</a>
                </div>
                <?php if ($fbSaved): ?><div class="rs-fbsaved"><?php fb_render($user_exam_id, $fbSaved); ?></div><?php endif; ?>
            </div>
        </div>

        <!-- Enlarged question picture (stays on this page) -->
        <div class="img-zoom" id="img-zoom" aria-hidden="true">
            <button type="button" class="zoom-close" aria-label="Close">&times;</button>
            <div class="zoom-spin" aria-hidden="true"></div>
            <img alt="Enlarged picture for this question">
            <div class="zoom-hint">Click anywhere or press Esc to go back to the question</div>
        </div>
        <script>
            // Show a loader on each picture until it has loaded; offer a retry if it fails
            window.imgPh = function(root) {
                (root || document).querySelectorAll('.img-ph > img:not([data-ph])').forEach(img => {
                    img.dataset.ph = '1';
                    const ph = img.parentElement;
                    const done = () => ph.classList.remove('loading', 'failed');
                    const fail = () => { ph.classList.remove('loading'); ph.classList.add('failed'); };
                    img.addEventListener('load', done);
                    img.addEventListener('error', fail);
                    if (img.complete) { img.naturalWidth ? done() : fail(); } else ph.classList.add('loading');
                });
            };
            window.imgPhRetry = function(ph) {
                const img = ph.querySelector('img');
                const base = img.getAttribute('src').replace(/[?&]r=\d+$/, '');
                ph.classList.remove('failed');
                ph.classList.add('loading');
                img.src = base + (base.includes('?') ? '&' : '?') + 'r=' + Date.now();
            };
            imgPh();

            (function() {
                const box = document.getElementById('img-zoom');
                const big = box.querySelector('img');
                big.addEventListener('load', () => box.classList.remove('busy'));
                big.addEventListener('error', () => { box.classList.remove('busy'); big.alt = 'The picture did not load.'; });
                const open = img => {
                    box.classList.add('busy');
                    big.src = img.dataset.full || img.src;
                    if (big.complete && big.naturalWidth) box.classList.remove('busy');
                    box.classList.add('open');
                    box.setAttribute('aria-hidden', 'false');
                };
                const close = () => {
                    box.classList.remove('open', 'busy');
                    box.setAttribute('aria-hidden', 'true');
                    big.removeAttribute('src');
                };
                document.addEventListener('click', e => {
                    const failed = e.target.closest('.img-ph.failed');
                    if (failed) { e.preventDefault(); imgPhRetry(failed); return; }
                    const img = e.target.closest('.question-image img, .ion-qp-img');
                    if (img) { e.preventDefault(); open(img); return; }
                    if (box.classList.contains('open') && box.contains(e.target)) close();
                });
                document.addEventListener('keydown', e => {
                    if (box.classList.contains('open') && e.key === 'Escape') { e.stopPropagation(); close(); }
                    else if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('.question-image img')) { e.preventDefault(); open(e.target); }
                }, true);
            })();
        </script>

        <!-- Instructions Modal (Top Bar) -->
        <div class="modal fade" id="instructionsModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content ion-modal-content">
                    <div class="ion-modal-header">
                        <h6 class="ion-modal-title">Instructions</h6>
                        <button type="button" class="ion-modal-close" data-bs-dismiss="modal">Close &times;</button>
                    </div>
                    <div class="modal-body inst-scroll-body">
                        <p class="ion-timer-note">Note that the timer is ticking. Kindly close this window to attend to the questions.</p>
                        <div class="ion-inst-heading">Instructions</div>
                        <?php renderGeneralInstructions($total_duration, $totalQuestions); ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Question Paper Modal (Top Bar) -->
        <div class="modal fade" id="questionPaperModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content ion-modal-content">
                    <div class="ion-modal-header">
                        <h6 class="ion-modal-title">Question Paper</h6>
                        <button type="button" class="ion-modal-close" data-bs-dismiss="modal">Close &times;</button>
                    </div>
                    <div class="modal-body ion-qp-body">
                        <p class="ion-timer-note">Note that the timer is ticking while you read this question paper. Close this page to return to answering the questions.</p>
                        <?php
                        $lastSectionIdx = -1;
                        foreach ($questions as $questionId => $question):
                            $qMeta = $questionSectionMeta[$questionId];
                            if ($qMeta['section_index'] !== $lastSectionIdx):
                                $lastSectionIdx = $qMeta['section_index'];
                        ?>
                                <div class="ion-qp-section-title">
                                    <?= htmlspecialchars($sections[$lastSectionIdx]['name']) ?>
                                </div>
                            <?php endif; ?>
                            <div class="ion-qp-item">
                                <div class="ion-qp-num">Q.<?= $qMeta['section_seq'] ?>)</div>
                                <div class="ion-qp-content">
                                    <div class="ion-qp-qtext"><?= nl2br($question['question_text']) ?></div>
                                    <?php if (!empty($question['question_image'])): ?><span class="img-ph"><img class="ion-qp-img" src="<?= htmlspecialchars($question['question_image']) ?>" alt="Picture for this question" loading="lazy"></span><?php endif; ?>
                                    <div class="ion-qp-meta">Question Type: <strong>MCQ</strong></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Loading Modal -->
        <div class="modal fade" id="myModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-body text-center py-4">
                        <div class="spinner-border mb-2" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p id="loadingMessage" class="mb-0">Submission in progress. Please do not close or reload this page.</p>
                    </div>
                </div>
            </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.6.0/jquery.min.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const userExamId = <?= json_encode($user_exam_id) ?>;
                const examId = <?= json_encode((int) $exam_id) ?>;
                const userId = <?= json_encode((string) $id) ?>;
                const totalDurationInMinutes = <?= (int) $total_duration ?>;
                const sessionName = <?= json_encode($session_name) ?>;
                // The clock starts on the server when the candidate clicks "I am ready to begin".
                // sessionStartTime / sessionEndTime stay null until then (or are set from the DB when resuming).
                let sessionStartTime = <?= $timer_started ? ((int) $session_start * 1000) : 'null' ?>;
                let sessionEndTime = sessionStartTime !== null ? sessionStartTime + (totalDurationInMinutes * 60 * 1000) : null;
                // Difference between the server clock and this browser's clock, so a wrong device clock cannot stretch or shrink the exam
                let clockOffset = <?= time() * 1000 ?> - Date.now();
                const nowMs = () => Date.now() + clockOffset;
                const initialQuestions = <?= json_encode($questions) ?>;
                const sectionsData = <?= json_encode($sections) ?>;
                const isSectionWise = <?= $section_wise ? 'true' : 'false' ?>;
                const hasServerProgress = <?= $skipIntro ? 'true' : 'false' ?>;

                const escHtml = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                } [c]));

                // Screen elements
                const screenInst = document.getElementById('screen-instructions');
                const screenOtherInst = document.getElementById('screen-other-instructions');
                const screenExam = document.getElementById('screen-exam');
                const agreeCheckbox = document.getElementById('agree-instructions');
                const btnReadyBegin = document.getElementById('btn-ready-begin');

                const storageKeyStarted = `exam_started_${userExamId}`;
                let examStarted = hasServerProgress || sessionStorage.getItem(storageKeyStarted) === '1';

                if (examStarted) {
                    screenInst.classList.add('hidden-screen');
                    screenOtherInst.classList.add('hidden-screen');
                    screenExam.classList.remove('hidden-screen');
                }

                // Page 1 -> Page 2
                document.getElementById('btn-to-other-inst').addEventListener('click', () => {
                    screenInst.classList.add('hidden-screen');
                    screenOtherInst.classList.remove('hidden-screen');
                });

                // Page 2 -> Page 1
                document.getElementById('btn-back-inst').addEventListener('click', () => {
                    screenOtherInst.classList.add('hidden-screen');
                    screenInst.classList.remove('hidden-screen');
                });

                // Enable "I am ready to begin" only when checkbox is checked
                agreeCheckbox.addEventListener('change', () => {
                    btnReadyBegin.disabled = !agreeCheckbox.checked;
                    btnReadyBegin.classList.toggle('enabled', agreeCheckbox.checked);
                });

                // Page 2 -> Exam UI. The server starts the clock, then the questions appear.
                btnReadyBegin.addEventListener('click', async () => {
                    if (!agreeCheckbox.checked || btnReadyBegin.dataset.busy === '1') return;
                    btnReadyBegin.dataset.busy = '1';
                    const originalLabel = btnReadyBegin.textContent;
                    btnReadyBegin.textContent = 'Starting...';

                    try {
                        const body = new URLSearchParams({
                            action: 'start_timer',
                            session_name: sessionName
                        });
                        const res = await fetch('exam.php', {
                            method: 'POST',
                            body: body,
                            credentials: 'same-origin'
                        });
                        const data = await res.json();
                        if (!data.success) throw new Error(data.error || 'Could not start the exam.');

                        // Use the server's start time and clock
                        clockOffset = data.server_now * 1000 - Date.now();
                        sessionStartTime = data.session_start * 1000;
                        sessionEndTime = sessionStartTime + (totalDurationInMinutes * 60 * 1000);
                    } catch (err) {
                        alert('Unable to start the exam: ' + err.message + '\nPlease check your connection and try again.');
                        btnReadyBegin.dataset.busy = '0';
                        btnReadyBegin.textContent = originalLabel;
                        return;
                    }

                    examStarted = true;
                    sessionStorage.setItem(storageKeyStarted, '1');
                    screenOtherInst.classList.add('hidden-screen');
                    screenExam.classList.remove('hidden-screen');
                    startTimer();
                    if (document.documentElement.requestFullscreen) {
                        document.documentElement.requestFullscreen().catch(() => {});
                    }
                });

                // Anti-copy, right-click, drag, and shortcut protection
                ['contextmenu', 'copy', 'cut', 'dragstart', 'selectstart'].forEach(evt => {
                    document.addEventListener(evt, (e) => {
                        if (evt === 'selectstart' && e.target && ['INPUT', 'TEXTAREA'].includes(e.target.tagName)) {
                            return;
                        }
                        e.preventDefault();
                    });
                });

                document.addEventListener('keydown', (e) => {
                    const key = e.key.toLowerCase();
                    const ctrlOrCmd = e.ctrlKey || e.metaKey;
                    if (
                        e.key === 'F12' ||
                        (ctrlOrCmd && ['c', 'x', 'a', 'u', 's', 'p'].includes(key)) ||
                        (ctrlOrCmd && e.shiftKey && ['i', 'j', 'c'].includes(key))
                    ) {
                        e.preventDefault();
                    }
                });

                // Modals & Escape guard
                const loadingModal = new bootstrap.Modal(document.getElementById('myModal'), {
                    backdrop: 'static',
                    keyboard: false
                });
                document.body.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') event.preventDefault();
                });

                // State (committed/saved answers only update on Save & Next, Mark for Review & Next, or Clear Response)
                const questionContainers = Array.from(document.querySelectorAll('.question-container'));
                const paletteButtons = Array.from(document.querySelectorAll('.palette-btn'));
                const sectionTabs = Array.from(document.querySelectorAll('#section-tabs-row .section-tab'));
                const visitedIndices = new Set();
                const savedState = {};
                let currentQuestionIndex = 0;
                let currentSectionIndex = 0;
                let warningCount = 0;
                let isExamSubmitted = false;

                function syncDomToSavedState(container) {
                    const qId = container.dataset.questionId;
                    const state = savedState[qId] || {
                        selected_option: null,
                        marked_for_review: false
                    };
                    container.querySelectorAll('.option-input').forEach(radio => {
                        radio.checked = (state.selected_option !== null && radio.value === state.selected_option);
                    });
                    container.classList.toggle('marked-for-review', !!state.marked_for_review);
                }

                // Repopulate saved answers & marked-for-review state from server
                questionContainers.forEach((container, idx) => {
                    const qId = container.dataset.questionId;
                    const qData = initialQuestions[qId] || {};
                    const isMarked = qData.marked_for_review === 't';
                    const selectedOpt = qData.selected_option ?? null;

                    savedState[qId] = {
                        selected_option: selectedOpt,
                        marked_for_review: isMarked
                    };

                    if (selectedOpt !== null || isMarked) {
                        visitedIndices.add(idx);
                    }
                    syncDomToSavedState(container);
                });

                // Mark Question 1 as visited immediately
                if (questionContainers.length > 0) {
                    visitedIndices.add(0);
                }

                function getSelectedOption(container) {
                    const checked = container.querySelector('input[type="radio"]:checked');
                    return checked ? checked.value : null;
                }

                function saveAnswer(container, selectedOptionValue, markedForReview) {
                    const questionId = container.dataset.questionId;
                    fetch('save-answer.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json'
                            },
                            body: JSON.stringify({
                                user_exam_id: userExamId,
                                question_id: questionId,
                                selected_option: selectedOptionValue,
                                marked_for_review: markedForReview
                            })
                        })
                        .then(res => res.json())
                        .then(data => {
                            if (!data.success) console.error('Failed to save answer:', data.error);
                        })
                        .catch(err => console.error('Error saving answer:', err));
                }

                function getQuestionStatus(idx) {
                    const container = questionContainers[idx];
                    const qId = container.dataset.questionId;
                    const state = savedState[qId] || {
                        selected_option: null,
                        marked_for_review: false
                    };
                    const hasAnswer = state.selected_option !== null;
                    const isMarked = !!state.marked_for_review;
                    const isVisited = visitedIndices.has(idx);

                    if (!isVisited && !hasAnswer && !isMarked) return 'not-visited';
                    if (hasAnswer && isMarked) return 'answered-marked';
                    if (isMarked) return 'marked';
                    if (hasAnswer) return 'answered';
                    return 'not-answered';
                }

                function computeSectionStats(indices) {
                    const stats = {
                        total: indices.length,
                        answered: 0,
                        notAnswered: 0,
                        notVisited: 0,
                        marked: 0,
                        answeredMarked: 0
                    };
                    indices.forEach(idx => {
                        const status = getQuestionStatus(idx);
                        if (status === 'not-visited') stats.notVisited++;
                        else if (status === 'answered-marked') stats.answeredMarked++;
                        else if (status === 'marked') stats.marked++;
                        else if (status === 'answered') stats.answered++;
                        else stats.notAnswered++;
                    });
                    return stats;
                }

                function updatePaletteUI() {
                    const activeSection = sectionsData[currentSectionIndex] || {
                        name: 'Questions',
                        question_indices: []
                    };

                    // Update active section tab & palette section header
                    sectionTabs.forEach((tab, sIdx) => {
                        tab.classList.toggle('active', sIdx === currentSectionIndex);
                    });
                    document.getElementById('palette-section-title').textContent = activeSection.name;

                    // Update every palette button's status & show only active section's buttons
                    questionContainers.forEach((container, idx) => {
                        const btn = paletteButtons[idx];
                        const status = getQuestionStatus(idx);
                        const btnSecIdx = parseInt(btn.dataset.sectionIndex, 10);

                        btn.style.display = (btnSecIdx === currentSectionIndex) ? '' : 'none';
                        btn.classList.remove(
                            'status-not-visited',
                            'status-not-answered',
                            'status-answered',
                            'status-marked',
                            'status-answered-marked',
                            'current-q'
                        );
                        btn.classList.add('status-' + status);
                        if (idx === currentQuestionIndex) {
                            btn.classList.add('current-q');
                        }
                    });

                    // Legend counters reflect active section (or all questions if not section-wise)
                    const stats = computeSectionStats(activeSection.question_indices);
                    document.getElementById('count-answered').textContent = stats.answered;
                    document.getElementById('count-not-answered').textContent = stats.notAnswered;
                    document.getElementById('count-not-visited').textContent = stats.notVisited;
                    document.getElementById('count-marked').textContent = stats.marked;
                    document.getElementById('count-answered-marked').textContent = stats.answeredMarked;
                }

                function showQuestion(index) {
                    if (index < 0 || index >= questionContainers.length) return;
                    if (currentQuestionIndex !== index && questionContainers[currentQuestionIndex]) {
                        // Discard unsaved radio selection when navigating away without Save & Next
                        syncDomToSavedState(questionContainers[currentQuestionIndex]);
                    }
                    questionContainers.forEach((c, i) => {
                        c.style.display = i === index ? 'block' : 'none';
                    });
                    currentQuestionIndex = index;
                    visitedIndices.add(index);

                    const activeContainer = questionContainers[index];
                    syncDomToSavedState(activeContainer);

                    currentSectionIndex = parseInt(activeContainer.dataset.sectionIndex || '0', 10);
                    const activeSection = sectionsData[currentSectionIndex] || {
                        name: 'All Questions',
                        question_indices: []
                    };
                    const sectionSeq = activeContainer.dataset.sectionSeq || String(index + 1);

                    document.getElementById('q-section-label').textContent = activeSection.name;
                    document.getElementById('current-q-num').textContent = sectionSeq;
                    document.getElementById('section-q-total').textContent = activeSection.question_indices.length;
                    document.getElementById('q-no-heading').textContent = sectionSeq;
                    document.getElementById('btn-prev-q').disabled = (index === 0);

                    const saveNextBtn = document.getElementById('btn-save-next');
                    saveNextBtn.textContent = (index === questionContainers.length - 1) ? 'Save' : 'Save & Next';

                    updatePaletteUI();
                }

                // Section Tab Clicks
                sectionTabs.forEach(tab => {
                    tab.addEventListener('click', () => {
                        const sIdx = parseInt(tab.dataset.sectionIndex, 10);
                        const sec = sectionsData[sIdx];
                        if (sec && sec.question_indices.length > 0) {
                            showQuestion(sec.question_indices[0]);
                        }
                    });
                });

                // Save & Next (commits selected answer only when clicked)
                document.getElementById('btn-save-next').addEventListener('click', () => {
                    const container = questionContainers[currentQuestionIndex];
                    const qId = container.dataset.questionId;
                    const selected = getSelectedOption(container);

                    savedState[qId] = {
                        selected_option: selected,
                        marked_for_review: false
                    };
                    container.classList.remove('marked-for-review');
                    saveAnswer(container, selected, false);

                    if (currentQuestionIndex < questionContainers.length - 1) {
                        showQuestion(currentQuestionIndex + 1);
                    } else {
                        updatePaletteUI();
                    }
                });

                // Mark for Review & Next (commits review flag + selected answer)
                document.getElementById('btn-mark-next').addEventListener('click', () => {
                    const container = questionContainers[currentQuestionIndex];
                    const qId = container.dataset.questionId;
                    const selected = getSelectedOption(container);

                    savedState[qId] = {
                        selected_option: selected,
                        marked_for_review: true
                    };
                    container.classList.add('marked-for-review');
                    saveAnswer(container, selected, true);

                    if (currentQuestionIndex < questionContainers.length - 1) {
                        showQuestion(currentQuestionIndex + 1);
                    } else {
                        updatePaletteUI();
                    }
                });

                // Clear Response
                document.getElementById('btn-clear-response').addEventListener('click', () => {
                    const container = questionContainers[currentQuestionIndex];
                    const qId = container.dataset.questionId;
                    container.querySelectorAll('.option-input').forEach(r => r.checked = false);
                    const isMarked = !!savedState[qId]?.marked_for_review;
                    savedState[qId] = {
                        selected_option: null,
                        marked_for_review: isMarked
                    };
                    saveAnswer(container, null, isMarked);
                    updatePaletteUI();
                });

                // Previous Question
                document.getElementById('btn-prev-q').addEventListener('click', () => {
                    if (currentQuestionIndex > 0) {
                        showQuestion(currentQuestionIndex - 1);
                    }
                });

                // Palette Click
                paletteButtons.forEach(btn => {
                    btn.addEventListener('click', () => {
                        const idx = parseInt(btn.dataset.index, 10);
                        showQuestion(idx);
                    });
                });

                // Palette Collapse Toggle
                const workspace = document.getElementById('exam-workspace');
                const toggleIcon = document.getElementById('palette-toggle-icon');
                document.getElementById('palette-toggle-btn').addEventListener('click', () => {
                    const collapsed = workspace.classList.toggle('palette-collapsed');
                    toggleIcon.className = collapsed ? 'bi bi-chevron-left' : 'bi bi-chevron-right';
                });

                // Countdown Timer (runs only after the exam has begun)
                const timerContainer = document.getElementById('timer-container');
                let timerInterval = null;

                function tick() {
                    const timeLeft = sessionEndTime - nowMs();
                    if (timeLeft <= 0) {
                        clearInterval(timerInterval);
                        timerContainer.textContent = 'Time Left : 00:00';
                        submitAnswers();
                        return;
                    }
                    const totalSecs = Math.floor(timeLeft / 1000);
                    const mins = Math.floor(totalSecs / 60);
                    const secs = totalSecs % 60;
                    timerContainer.textContent = `Time Left : ${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
                    timerContainer.classList.toggle('warning', mins < 5);
                }

                function startTimer() {
                    if (timerInterval || sessionEndTime === null) return;
                    tick();
                    timerInterval = setInterval(tick, 1000);
                }

                // Tab Switch Detection (active once exam UI starts)
                document.addEventListener('visibilitychange', () => {
                    if (document.visibilityState === 'hidden' && examStarted && !isExamSubmitted) {
                        warningCount++;
                        if (warningCount <= 2) {
                            alert(`Warning ${warningCount}: You are not allowed to change tabs during the exam.`);
                        } else {
                            alert('You have changed tabs too many times. Your exam will now be submitted.');
                            submitAnswers();
                        }
                    }
                });

                // Submit confirmation modal (TCS iON Exam Summary style, per-section rows)
                function openSubmitConfirmation() {
                    if (isExamSubmitted) return;

                    const sectionRowsHtml = sectionsData.map(sec => {
                        const s = computeSectionStats(sec.question_indices);
                        return `
                            <tr>
                                <td><strong>${escHtml(sec.name)}</strong></td>
                                <td>${s.total}</td>
                                <td>${s.answered}</td>
                                <td>${s.notAnswered}</td>
                                <td>${s.marked}</td>
                                <td>${s.answeredMarked}</td>
                                <td>${s.notVisited}</td>
                            </tr>
                        `;
                    }).join('');

                    let totalRowHtml = '';
                    if (isSectionWise && sectionsData.length > 1) {
                        const allStats = computeSectionStats(questionContainers.map((_, i) => i));
                        totalRowHtml = `
                            <tfoot>
                                <tr>
                                    <td>Total</td>
                                    <td>${allStats.total}</td>
                                    <td>${allStats.answered}</td>
                                    <td>${allStats.notAnswered}</td>
                                    <td>${allStats.marked}</td>
                                    <td>${allStats.answeredMarked}</td>
                                    <td>${allStats.notVisited}</td>
                                </tr>
                            </tfoot>
                        `;
                    }

                    const modal = document.createElement('div');
                    modal.id = 'confirmation-modal';
                    modal.className = 'ion-summary-backdrop';
                    modal.innerHTML = `
                        <div class="ion-summary-dialog">
                            <div class="ion-modal-header">
                                <h6 class="ion-modal-title">Exam Summary</h6>
                                <button type="button" id="close-summary-btn" class="ion-modal-close">Close &times;</button>
                            </div>
                            <div class="ion-summary-body">
                                <div style="overflow-x:auto;">
                                    <table class="ion-summary-table">
                                        <thead>
                                            <tr>
                                                <th>Section Name</th>
                                                <th>No. of Questions</th>
                                                <th>Answered</th>
                                                <th>Not Answered</th>
                                                <th>Marked for Review</th>
                                                <th>Answered &amp; Marked for Review (will also be evaluated)</th>
                                                <th>Not Visited</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            ${sectionRowsHtml}
                                        </tbody>
                                        ${totalRowHtml}
                                    </table>
                                </div>
                                <div class="ion-summary-prompt">Are you sure you want to submit for final marking?</div>
                                <div class="ion-summary-sub">No changes will be allowed after submission.</div>
                                <div class="ion-summary-actions">
                                    <button type="button" id="confirm-submit-btn" class="btn-ion-primary">Yes</button>
                                    <button type="button" id="cancel-submit-btn" class="btn-ion-outline">No</button>
                                </div>
                            </div>
                        </div>
                    `;
                    document.body.appendChild(modal);

                    const closeModal = () => {
                        if (modal.parentNode) document.body.removeChild(modal);
                    };

                    modal.querySelector('#close-summary-btn').addEventListener('click', closeModal);
                    modal.querySelector('#cancel-submit-btn').addEventListener('click', closeModal);
                    modal.querySelector('#confirm-submit-btn').addEventListener('click', () => {
                        closeModal();
                        submitAnswers();
                    });
                }

                document.getElementById('btn-submit-exam').addEventListener('click', openSubmitConfirmation);

                function submitAnswers() {
                    if (isExamSubmitted) return;
                    isExamSubmitted = true;

                    const existingModal = document.getElementById('confirmation-modal');
                    if (existingModal) document.body.removeChild(existingModal);

                    const answers = questionContainers.map(container => {
                        const qId = container.dataset.questionId;
                        return {
                            question_id: qId,
                            selected_option: savedState[qId] ? savedState[qId].selected_option : null
                        };
                    });

                    loadingModal.show();

                    fetch('submit-answers.php', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json'
                            },
                            body: JSON.stringify({
                                user_id: userId,
                                exam_id: examId,
                                user_exam_id: userExamId,
                                answers: answers,
                                form_type: 'exam'
                            })
                        })
                        .then(res => res.json())
                        .then(result => {
                            loadingModal.hide();
                            if (result.error) {
                                isExamSubmitted = false;
                                alert('Submission Error: ' + result.error);
                                return;
                            }
                            if (result.score !== undefined) {
                                sessionStorage.removeItem(storageKeyStarted);
                                // A fast reply can arrive while the "submitting" box is still opening: close it once it has opened
                                const lm = document.getElementById('myModal');
                                if (lm) lm.addEventListener('shown.bs.modal', () => loadingModal.hide(), { once: true });
                                screenExam.classList.add('hidden-screen');
                                document.body.classList.add('result-mode');
                                document.getElementById('result-container').classList.remove('rs-hide');
                                window.scrollTo(0, 0);

                                // Result numbers
                                const total = Number(result.total) || questionContainers.length;
                                const score = Number(result.score) || 0;
                                const answered = questionContainers.filter(c => savedState[c.dataset.questionId] && savedState[c.dataset.questionId].selected_option).length;
                                const pct = total ? Math.round(score * 1000 / total) / 10 : 0;
                                const MASTERY = <?= json_encode($mastery_score) ?>;
                                const IS_CERT = <?= $is_certification_course ? 'true' : 'false' ?>;
                                document.getElementById('score').textContent = score;
                                document.getElementById('rs-total').textContent = total;
                                document.getElementById('rs-ok').textContent = score;
                                document.getElementById('rs-no').textContent = Math.max(0, answered - score);
                                document.getElementById('rs-skip').textContent = Math.max(0, total - Math.max(answered, score));
                                document.getElementById('rs-pct').textContent = pct + '%';
                                const ring = document.querySelector('.rs-ring');
                                if (MASTERY !== null) {
                                    const passed = pct >= MASTERY;
                                    ring.classList.add(passed ? 'pass' : 'fail');
                                    const box = document.getElementById('rs-pass');
                                    box.hidden = false;
                                    box.className = 'rs-pass ' + (passed ? 'yes' : 'notyet');
                                    box.innerHTML = passed ?
                                        `<i class="bi bi-trophy"></i><div><b>You passed.</b> The pass mark is ${MASTERY}%.${IS_CERT ? ' Your certificate is ready to download.' : ''}</div>` :
                                        `<i class="bi bi-flag"></i><div><b>Not passed this time.</b> The pass mark is ${MASTERY}%. Look at the detailed analysis to see what to practise.</div>`;
                                    const cert = document.getElementById('rs-cert');
                                    if (cert && passed) cert.hidden = false;
                                }
                                const showScore = () => {
                                    document.getElementById('step-score').classList.remove('rs-hide');
                                    setTimeout(() => { document.getElementById('rs-arc').style.strokeDashoffset = 326.73 * (1 - Math.min(100, pct) / 100); }, 80);
                                };

                                // Feedback first (when asked for), then the result
                                const fbStep = document.getElementById('step-feedback');
                                if (fbStep) {
                                    document.getElementById('fbForm').addEventListener('fb:saved', () => {
                                        setTimeout(() => {
                                            fbStep.classList.add('rs-hide');
                                            const tf = document.getElementById('tl-fb'), ts = document.getElementById('tl-score');
                                            tf.className = 'done';
                                            tf.querySelector('.dot').innerHTML = '<i class="bi bi-check-lg"></i>';
                                            ts.className = 'now';
                                            document.getElementById('rs-thanks').innerHTML = '<i class="bi bi-heart"></i> Thank you for your feedback. Here is your result.';
                                            showScore();
                                            window.scrollTo({ top: 0, behavior: 'smooth' });
                                        }, 700);
                                    });
                                } else {
                                    showScore();
                                }
                            }
                        })
                        .catch(err => {
                            loadingModal.hide();
                            isExamSubmitted = false;
                            console.error('Error submitting answers:', err);
                        });
                }

                // Initial render
                showQuestion(0);

                if (sessionEndTime !== null) {
                    // The exam was already begun (page reload): resume the same clock
                    if (nowMs() > sessionEndTime) {
                        alert('Session expired. Submitting the exam...');
                        submitAnswers();
                    } else {
                        startTimer();
                    }
                }
                // If the exam has not begun, the timer starts when "I am ready to begin" is clicked
            });
        </script>
    <?php endif; ?>
</body>

</html>