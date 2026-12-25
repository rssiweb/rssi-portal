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

$session_name = isset($_GET['session_name']) ? $_GET['session_name'] : null;
$show_form = !$session_name;

if ($session_name) {
    // Fetch user_id, user_exam_id, and session details using a JOIN
    $query = "
        SELECT te.user_id, tus.user_exam_id, tus.session_start, tus.session_end, tus.auth_code
        FROM test_user_sessions tus
        JOIN test_user_exams te ON tus.user_exam_id = te.id
        WHERE tus.id = $1
    ";
    $result = pg_query_params($con, $query, [$session_name]);

    if (!$result || pg_num_rows($result) === 0) {
        echo "<script>alert('Invalid session ID or session not found.'); window.location.href = 'my_exam.php';</script>";
        exit();
    }

    $session_data = pg_fetch_assoc($result);

    // Check if the session belongs to the user
    // if ($id != $session_data['user_id']) {
    //     echo "<script>alert('Unauthorized Access: You do not have permission to access this exam. This may be because the exam session is not linked to your account or the session is invalid or expired. If you believe this is a mistake, please contact support for assistance.'); window.location.href = 'my_exam.php';</script>";
    //     exit();
    // }

    // Check if auth_code is present in the URL
    if (isset($_GET['auth_code']) && $_GET['auth_code'] === $session_data['auth_code']) {
        // Allow access without checking user ID
    } else {
        // Check if the session belongs to the user
        if ($id != $session_data['user_id']) {
            echo "<script>alert('Unauthorized Access: You do not have permission to access this exam. This may be because the exam session is not linked to your account or the session is invalid or expired. If you believe this is a mistake, please contact support for assistance.'); window.location.href = 'my_exam.php';</script>";
            exit();
        }
    }

    $user_exam_id = $session_data['user_exam_id'];


    /* ---------- The attempt ---------- */
    $exam_result = pg_query_params($con, "
        SELECT ue.id AS user_exam_id, ue.score, u.name AS user_name, u.id AS user_id,
               e.id AS exam_id, e.name AS exam_name, e.total_duration, e.show_answer, e.mastery_score, e.is_certification_course,
               ue.created_at AS exam_date, s.id AS session_name, s.status AS session_status,
               (SELECT COUNT(*) FROM test_user_answers ua WHERE ua.user_exam_id = ue.id) AS total_questions
        FROM test_user_exams ue
        JOIN test_users u ON u.id = ue.user_id
        JOIN test_exams e ON e.id = ue.exam_id
        JOIN test_user_sessions s ON s.user_exam_id = ue.id
        WHERE ue.id = $1
        LIMIT 1", [$user_exam_id]);
    $exam_details = $exam_result ? pg_fetch_assoc($exam_result) : null;
    if (!$exam_details) {
        echo "<script>alert('This exam attempt could not be found.'); window.location.href = 'my_exam.php';</script>";
        exit;
    }
    $exam_id = (int) $exam_details['exam_id'];
    $submitted = $exam_details['session_status'] === 'submitted';
    $showAnswers = $exam_details['show_answer'] === 't';
    $mastery = ($exam_details['mastery_score'] !== null && $exam_details['mastery_score'] !== '') ? (float) $exam_details['mastery_score'] : null;
    $isCert = $exam_details['is_certification_course'] === 't';

    /* ---------- Questions with the candidate's answers ---------- */
    $imgSel = qb_has_col($con, 'test_questions', 'question_image') ? 'q.question_image' : 'NULL';
    $qr = pg_query_params($con, "
        SELECT q.id AS qid, q.question_text, $imgSel AS question_image, q.correct_option, ua.selected_option,
               COALESCE(c.name, 'General') AS category, o.option_key, o.option_text
        FROM test_user_answers ua
        JOIN test_questions q ON q.id = ua.question_id
        LEFT JOIN test_categories c ON c.id = q.category_id
        JOIN test_options o ON o.question_id = q.id
        WHERE ua.user_exam_id = $1
        ORDER BY ua.id, o.option_key", [$user_exam_id]);
    $questions = [];
    while ($qr && ($row = pg_fetch_assoc($qr))) {
        $k = $row['qid'];
        if (!isset($questions[$k])) {
            $sel = $row['selected_option'];
            $questions[$k] = [
                'text' => $row['question_text'],
                'image' => qb_image_url($row['question_image'] ?? '', '../', 1000, 800),
                'correct' => $row['correct_option'],
                'answer' => ($sel === null || $sel === '') ? null : $sel,
                'category' => $row['category'],
                'options' => [],
            ];
            $questions[$k]['state'] = $questions[$k]['answer'] === null ? 'skipped' : ($questions[$k]['answer'] === $row['correct_option'] ? 'right' : 'wrong');
        }
        $questions[$k]['options'][] = ['key' => $row['option_key'], 'text' => $row['option_text']];
    }
    $total = count($questions) ?: (int) $exam_details['total_questions'];
    $nRight = count(array_filter($questions, fn($q) => $q['state'] === 'right'));
    $nWrong = count(array_filter($questions, fn($q) => $q['state'] === 'wrong'));
    $nSkip = count(array_filter($questions, fn($q) => $q['state'] === 'skipped'));
    $score = $exam_details['score'] !== null ? (float) $exam_details['score'] : $nRight;
    $pct = $total ? round($score * 100 / $total, 1) : 0;
    $attemptedAcc = ($nRight + $nWrong) ? round($nRight * 100 / ($nRight + $nWrong)) : 0;
    $passed = $mastery !== null ? $pct >= $mastery : null;

    /* ---------- By category ---------- */
    $cats = [];
    foreach ($questions as $q) {
        $c = &$cats[$q['category']];
        $c = $c ?? ['name' => $q['category'], 'total' => 0, 'right' => 0, 'wrong' => 0, 'skipped' => 0];
        $c['total']++;
        $c[$q['state']]++;
        unset($c);
    }
    foreach ($cats as &$c) $c['pct'] = $c['total'] ? round($c['right'] * 100 / $c['total']) : 0;
    unset($c);
    usort($cats, fn($a, $b) => $b['pct'] <=> $a['pct'] ?: strcmp($a['name'], $b['name']));
    $strong = $cats && count($cats) > 1 ? $cats[0] : null;
    $practise = array_values(array_filter($cats, fn($c) => $c['pct'] < max(60, $mastery ?? 0)));
    usort($practise, fn($a, $b) => $a['pct'] <=> $b['pct']);

    /* ---------- Compared with others (submitted attempts only) ---------- */
    // Each attempt's percentage uses its own number of questions, so changes to the exam over time do not skew it
    $myPct = $pct;
    $cmp = pg_fetch_assoc(pg_query_params($con, "
        WITH a AS (
            SELECT LEAST(100, ue.score * 100.0 / NULLIF((SELECT COUNT(*) FROM test_user_answers x WHERE x.user_exam_id = ue.id), 0)) AS p
            FROM test_user_exams ue JOIN test_user_sessions s ON s.user_exam_id = ue.id
            WHERE ue.exam_id = $1 AND s.status = 'submitted' AND ue.score IS NOT NULL
        )
        SELECT COUNT(*) AS n, AVG(p) AS avg, MAX(p) AS top,
               COUNT(*) FILTER (WHERE p > $2::numeric + 0.05) AS above,
               COUNT(*) FILTER (WHERE p < $2::numeric - 0.05) AS below
        FROM a WHERE p IS NOT NULL", [$exam_id, $myPct])) ?: ['n' => 0, 'avg' => null, 'top' => null, 'above' => 0, 'below' => 0];
    $nPeople = (int) $cmp['n'];
    $rank = (int) $cmp['above'] + 1;
    $avgPct = $nPeople ? (int) round((float) $cmp['avg']) : null;
    $topPct = $nPeople ? (int) round((float) $cmp['top']) : null;
    $betterThan = $nPeople > 1 ? round((int) $cmp['below'] * 100 / ($nPeople - 1)) : null;

    /* ---------- This candidate's attempts at the same exam ---------- */
    $hist = [];
    $hr = pg_query_params($con, "
        SELECT s.id AS session_name, ue.score, ue.created_at
        FROM test_user_exams ue JOIN test_user_sessions s ON s.user_exam_id = ue.id
        WHERE ue.exam_id = $1 AND ue.user_id = $2 AND s.status = 'submitted'
        ORDER BY ue.created_at", [$exam_id, $exam_details['user_id']]);
    while ($hr && ($row = pg_fetch_assoc($hr))) $hist[] = $row;
    $prev = null;
    foreach ($hist as $i => $h) if ($h['session_name'] === $exam_details['session_name'] && $i > 0) $prev = $hist[$i - 1];

    /* ---------- Time ---------- */
    $timeSec = null;
    if (!empty($session_data['session_start']) && !empty($session_data['session_end'])) {
        $timeSec = max(0, strtotime($session_data['session_end']) - strtotime($session_data['session_start']));
    }
    $fmtTime = function ($sec) {
        if ($sec === null) return 'Not available';
        $m = intdiv($sec, 60);
        $s = $sec % 60;
        return $m >= 60 ? intdiv($m, 60) . ' h ' . ($m % 60) . ' min' : ($m ? $m . ' min ' . ($s ? $s . ' s' : '') : $s . ' s');
    };
    $allowedSec = (int) $exam_details['total_duration'] * 60;
    $perQ = ($timeSec !== null && $total) ? (int) round($timeSec / $total) : null;

    $isOwner = (string) $id === (string) $exam_details['user_id'];
    $certReady = $isCert && $passed && $submitted;
}

// Score, analysis and answers stay hidden from the candidate until they give feedback on the attempt
$fbLocked = false;
if (!empty($session_data) && (string) $id === (string) $session_data['user_id'] && !empty($session_data['session_end'])
    && qb_has_table($con, 'test_exam_feedback') && !fb_load($con, $user_exam_id)) {
    $fbLocked = true;
}
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$fmtNum = fn($n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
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
    <title><?= !empty($exam_details) ? $e($exam_details['exam_name']) . ' · ' : '' ?>Exam Analysis</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .an { --ink: #1f2937; --sub: #6b7280; --line: #e5e9f0; --brand: #2f6fed; --brand-soft: #eef3ff; --ok: #1f9d61; --ok-soft: #e8f6ef; --bad: #d64545; --bad-soft: #fdeeee; --warn: #b7791f; --warn-soft: #fff5e6; color: var(--ink); }
        .an .box { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 22px 24px; margin-bottom: 18px; }
        .an h5.t { font-size: 1rem; font-weight: 700; margin: 0 0 14px; }
        .an h5.t span { font-weight: 400; color: var(--sub); font-size: .85rem; }
        .an .muted { color: var(--sub); }
        /* Hero */
        .an .hero { display: flex; flex-wrap: wrap; gap: 26px; align-items: center; }
        .an .hero .info { flex: 1 1 280px; }
        .an .crumb { font-size: .78rem; color: var(--sub); text-transform: uppercase; letter-spacing: .05em; }
        .an .hero h1 { font-size: 1.5rem; font-weight: 700; margin: 4px 0 6px; }
        .an .meta { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: .86rem; color: var(--sub); }
        .an .ring { position: relative; width: 140px; height: 140px; flex: none; }
        .an .ring svg { width: 100%; height: 100%; transform: rotate(-90deg); }
        .an .ring circle { fill: none; stroke-width: 11; }
        .an .ring .bg { stroke: #edf0f5; }
        .an .ring .fg { stroke: var(--brand); stroke-linecap: round; stroke-dasharray: 326.73; }
        .an .ring.pass .fg { stroke: var(--ok); }
        .an .ring.fail .fg { stroke: #e08a2e; }
        .an .ring .mid { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
        .an .ring b { font-size: 1.9rem; line-height: 1; }
        .an .ring small { color: var(--sub); font-size: .76rem; margin-top: 4px; }
        .an .verdict { margin-top: 12px; display: inline-flex; gap: 8px; align-items: center; padding: 7px 12px; border-radius: 10px; font-size: .9rem; }
        .an .verdict.yes { background: var(--ok-soft); color: #17734a; }
        .an .verdict.no { background: var(--warn-soft); color: #8a5a14; }
        .an .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
        .an .btn-soft { border: 1px solid var(--line); background: #fff; border-radius: 10px; padding: 7px 14px; font-weight: 600; font-size: .88rem; color: var(--ink); text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .an .btn-soft:hover { background: #f5f7fb; color: var(--ink); }
        .an .btn-soft.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
        .an .btn-soft.green { background: var(--ok); border-color: var(--ok); color: #fff; }
        /* Stat tiles */
        .an .tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
        @media (max-width: 767px) { .an .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .an .tile { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; }
        .an .tile .k { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); }
        .an .tile .v { font-size: 1.45rem; font-weight: 700; margin-top: 2px; }
        .an .tile .n { font-size: .78rem; color: var(--sub); }
        .an .tile i { float: right; color: #c3cfe2; font-size: 1.2rem; }
        /* Answer split bar */
        .an .split { display: flex; height: 12px; border-radius: 6px; overflow: hidden; background: #edf0f5; margin: 6px 0 10px; }
        .an .split i { display: block; height: 100%; }
        .an .legend { display: flex; flex-wrap: wrap; gap: 14px; font-size: .86rem; }
        .an .legend span::before { content: ''; display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 6px; background: var(--c); }
        /* Categories */
        .an .cat { display: grid; grid-template-columns: minmax(120px, 1.2fr) 2fr 70px; gap: 12px; align-items: center; padding: 9px 0; border-top: 1px solid #f0f2f6; font-size: .9rem; }
        .an .cat:first-of-type { border-top: 0; }
        .an .cat .bar { height: 9px; border-radius: 5px; background: #edf0f5; overflow: hidden; }
        .an .cat .bar i { display: block; height: 100%; border-radius: 5px; }
        .an .cat small { display: block; color: var(--sub); font-size: .76rem; }
        .an .tip { display: flex; gap: 10px; padding: 10px 12px; border-radius: 10px; background: #f7f9fc; font-size: .9rem; margin-top: 10px; }
        .an .tip i { color: var(--brand); font-size: 1.1rem; }
        /* Compare */
        .an .scale { position: relative; height: 10px; border-radius: 5px; background: linear-gradient(90deg, #f6d9b8, #cfe0fb, #c9ecd9); margin: 30px 6px 26px; }
        .an .scale .pin { position: absolute; top: -26px; transform: translateX(-50%); font-size: .72rem; white-space: nowrap; text-align: center; }
        .an .scale .pin::after { content: ''; display: block; width: 2px; height: 16px; margin: 2px auto 0; background: currentColor; }
        .an .scale .pin.me { color: var(--brand); font-weight: 700; }
        .an .scale .pin.avg { color: var(--sub); }
        .an .scale .ends { position: absolute; top: 14px; font-size: .72rem; color: var(--sub); }
        /* History */
        .an .hist { display: flex; align-items: flex-end; gap: 8px; height: 110px; padding-top: 8px; }
        .an .hist a { flex: 1; max-width: 56px; text-align: center; text-decoration: none; color: var(--sub); font-size: .72rem; }
        .an .hist a span { display: block; background: #cfdcf8; border-radius: 6px 6px 0 0; margin-bottom: 4px; min-height: 4px; }
        .an .hist a.cur span { background: var(--brand); }
        .an .hist a.cur { color: var(--ink); font-weight: 700; }
        /* Review */
        .an .filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
        .an .filters button { border: 1px solid var(--line); background: #fff; border-radius: 20px; padding: 4px 12px; font-size: .85rem; }
        .an .filters button.on { background: var(--brand-soft); border-color: #c9d8fb; color: #1d4ab0; font-weight: 600; }
        .an .qnav { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 14px; }
        .an .qnav a { width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; font-size: .8rem; font-weight: 600; text-decoration: none; border: 1px solid transparent; }
        .an .qnav a.right { background: var(--ok-soft); color: var(--ok); }
        .an .qnav a.wrong { background: var(--bad-soft); color: var(--bad); }
        .an .qnav a.skipped { background: #f1f3f7; color: var(--sub); }
        .an .q { border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px; scroll-margin-top: 80px; }
        .an .q.right { border-left: 4px solid var(--ok); }
        .an .q.wrong { border-left: 4px solid var(--bad); }
        .an .q.skipped { border-left: 4px solid #c7ced9; }
        .an .q .head { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: .78rem; color: var(--sub); margin-bottom: 6px; }
        .an .pill { border-radius: 20px; padding: 2px 10px; font-size: .75rem; font-weight: 600; }
        .an .pill.right { background: var(--ok-soft); color: var(--ok); }
        .an .pill.wrong { background: var(--bad-soft); color: var(--bad); }
        .an .pill.skipped { background: #f1f3f7; color: var(--sub); }
        .an .q .text { font-size: .98rem; margin-bottom: 8px; white-space: pre-line; }
        .an .opt { display: flex; gap: 10px; align-items: flex-start; padding: 7px 10px; border-radius: 8px; border: 1px solid #eef1f5; margin-bottom: 6px; font-size: .92rem; }
        .an .opt .k { font-weight: 700; color: var(--sub); width: 18px; }
        .an .opt.is-correct { background: var(--ok-soft); border-color: #bfe5cf; }
        .an .opt.is-wrong { background: var(--bad-soft); border-color: #f3c4c4; }
        .an .opt .tag { margin-left: auto; font-size: .74rem; font-weight: 600; white-space: nowrap; }
        .an .opt.is-correct .tag { color: var(--ok); }
        .an .opt.is-wrong .tag { color: var(--bad); }
        .an .qimg { max-width: 100%; max-height: 320px; border: 1px solid var(--line); border-radius: 8px; cursor: zoom-in; }
        .img-zoom { position: fixed; inset: 0; z-index: 3000; background: rgba(15, 20, 30, .88); display: none; align-items: center; justify-content: center; padding: 24px; }
        .img-zoom.open { display: flex; }
        .img-zoom img { max-width: 100%; max-height: 100%; background: #fff; border-radius: 6px; cursor: zoom-out; }
        .img-zoom button { position: absolute; top: 14px; right: 18px; border: 0; background: rgba(255, 255, 255, .15); color: #fff; font-size: 1.6rem; width: 44px; height: 44px; border-radius: 50%; }
        @media print {
            nav, footer, .navbar, .no-print, #back-to-top, .filters, .qnav { display: none !important; }
            .an .box, .an .tile { break-inside: avoid; }
            .an .q.d-none { display: block !important; }
        }
    </style>
</head>

<body>
    <?php include 'header.php'; ?>
    <main class="container py-4 an">
        <?php if ($show_form): ?>
            <div class="box mx-auto" style="max-width:520px">
                <h5 class="t">Open an exam analysis</h5>
                <form method="GET">
                    <div class="input-group">
                        <input type="text" name="session_name" class="form-control" placeholder="Session ID (shown in My Exams)" required>
                        <button class="btn btn-primary">Open</button>
                    </div>
                </form>
                <div class="small muted mt-2">Or open it from <a href="my_exam.php">My Exams</a>.</div>
            </div>

        <?php elseif ($fbLocked): ?>
            <div class="box mx-auto" style="max-width:660px" id="feedback">
                <div class="text-center mb-3">
                    <div class="crumb"><?= $e($exam_details['exam_name']) ?></div>
                    <h4 class="mt-1 mb-1">Your result is ready</h4>
                    <p class="muted mb-0">Give quick feedback on this exam to see your score and analysis. It takes less than a minute and <b>does not change your score</b>. Feedback cannot be changed after you send it.</p>
                </div>
                <hr>
                <?php fb_render($user_exam_id, null, 'How would you rate this exam?', 'Submit feedback and see my result'); ?>
                <script>document.getElementById('fbForm').addEventListener('fb:saved', () => setTimeout(() => location.reload(), 600));</script>
            </div>

        <?php else: ?>
            <!-- Summary -->
            <div class="box">
                <div class="hero">
                    <div class="ring <?= $passed === null ? '' : ($passed ? 'pass' : 'fail') ?>">
                        <svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52" class="bg"></circle><circle cx="60" cy="60" r="52" class="fg" style="stroke-dashoffset: <?= 326.73 * (1 - min(100, max(0, $pct)) / 100) ?>"></circle></svg>
                        <div class="mid"><b><?= $fmtNum($pct) ?>%</b><small><?= $fmtNum($score) ?> / <?= $total ?></small></div>
                    </div>
                    <div class="info">
                        <div class="crumb"><a href="my_exam.php" class="text-decoration-none muted no-print"><i class="bi bi-arrow-left"></i> My Exams</a> · Exam analysis</div>
                        <h1><?= $e($exam_details['exam_name']) ?></h1>
                        <div class="meta">
                            <span><i class="bi bi-person"></i> <?= $e($exam_details['user_name']) ?></span>
                            <span><i class="bi bi-calendar3"></i> <?= $e(date('d M Y, g:i a', strtotime($exam_details['exam_date']))) ?></span>
                            <span><i class="bi bi-hash"></i> Session <?= $e($exam_details['session_name']) ?></span>
                        </div>
                        <?php if (!$submitted): ?>
                            <div class="verdict no"><i class="bi bi-hourglass-split"></i> This exam has not been submitted yet.</div>
                        <?php elseif ($passed !== null): ?>
                            <div class="verdict <?= $passed ? 'yes' : 'no' ?>">
                                <i class="bi <?= $passed ? 'bi-trophy' : 'bi-flag' ?>"></i>
                                <span><?= $passed ? '<b>Passed.</b>' : '<b>Not passed this time.</b>' ?> The pass mark is <?= $fmtNum($mastery) ?>%<?= $passed ? '' : '; you needed ' . max(1, (int) ceil($mastery * $total / 100 - $score)) . ' more right answer' . (max(1, (int) ceil($mastery * $total / 100 - $score)) === 1 ? '' : 's') ?>.</span>
                            </div>
                        <?php endif; ?>
                        <div class="actions no-print">
                            <?php if ($certReady && $isOwner): ?><a class="btn-soft green" href="certificate.php?session_name=<?= urlencode($exam_details['session_name']) ?>" target="_blank"><i class="bi bi-award"></i> Download certificate</a><?php endif; ?>
                            <?php if ($showAnswers && $questions): ?><a class="btn-soft primary" href="#review"><i class="bi bi-list-check"></i> Review answers</a><?php endif; ?>
                            <button type="button" class="btn-soft" onclick="window.print()"><i class="bi bi-printer"></i> Print or save as PDF</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Key numbers -->
            <div class="tiles">
                <div class="tile"><i class="bi bi-bullseye"></i><div class="k">Accuracy</div><div class="v"><?= $attemptedAcc ?>%</div><div class="n">Of the <?= $nRight + $nWrong ?> you answered</div></div>
                <div class="tile"><i class="bi bi-stopwatch"></i><div class="k">Time taken</div><div class="v" style="font-size:1.15rem;margin-top:6px"><?= $e($fmtTime($timeSec)) ?></div><div class="n">of <?= (int) $exam_details['total_duration'] ?> min<?= $perQ !== null ? ' · about ' . $e($fmtTime($perQ)) . ' per question' : '' ?></div></div>
                <div class="tile"><i class="bi bi-people"></i><div class="k">Rank</div><div class="v"><?= $submitted && $nPeople ? '#' . $rank : '—' ?></div><div class="n"><?= $nPeople ? 'among ' . $nPeople . ' candidate' . ($nPeople === 1 ? '' : 's') : 'No other attempts yet' ?></div></div>
                <div class="tile"><i class="bi bi-graph-up-arrow"></i><div class="k">Compared to last time</div>
                    <?php if ($prev): $d = round($pct - ((float) $prev['score'] * 100 / max(1, $total)), 1); ?>
                        <div class="v" style="color:<?= $d >= 0 ? 'var(--ok)' : 'var(--bad)' ?>"><?= $d >= 0 ? '+' : '' ?><?= $fmtNum($d) ?>%</div><div class="n">Last attempt <?= $e(date('d M Y', strtotime($prev['created_at']))) ?></div>
                    <?php else: ?>
                        <div class="v">—</div><div class="n"><?= count($hist) > 1 ? 'This was your first attempt' : 'First attempt at this exam' ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-7">
                    <!-- Answers split -->
                    <div class="box">
                        <h5 class="t">Your answers</h5>
                        <div class="split" role="img" aria-label="<?= $nRight ?> right, <?= $nWrong ?> wrong, <?= $nSkip ?> not answered">
                            <i style="width:<?= $total ? $nRight * 100 / $total : 0 ?>%;background:var(--ok)"></i>
                            <i style="width:<?= $total ? $nWrong * 100 / $total : 0 ?>%;background:var(--bad)"></i>
                            <i style="width:<?= $total ? $nSkip * 100 / $total : 0 ?>%;background:#c7ced9"></i>
                        </div>
                        <div class="legend">
                            <span style="--c:var(--ok)"><b><?= $nRight ?></b> right</span>
                            <span style="--c:var(--bad)"><b><?= $nWrong ?></b> wrong</span>
                            <span style="--c:#c7ced9"><b><?= $nSkip ?></b> not answered</span>
                        </div>
                        <?php if ($nSkip && $nWrong === 0): ?>
                            <div class="tip"><i class="bi bi-lightbulb"></i><span>Everything you answered was right. Answering the <?= $nSkip ?> you left out could raise your score.</span></div>
                        <?php elseif ($nSkip > $total / 4): ?>
                            <div class="tip"><i class="bi bi-lightbulb"></i><span>You left <?= $nSkip ?> question<?= $nSkip === 1 ? '' : 's' ?> unanswered. Try to plan your time so you reach every question.</span></div>
                        <?php elseif ($nWrong > $nRight): ?>
                            <div class="tip"><i class="bi bi-lightbulb"></i><span>More answers were wrong than right. Go through the review below and revise the topics marked "Practise".</span></div>
                        <?php endif; ?>
                    </div>

                    <!-- Categories -->
                    <div class="box">
                        <h5 class="t">By topic <span>· how you did in each category</span></h5>
                        <?php if (!$cats): ?>
                            <div class="muted small">No topic data for this attempt.</div>
                        <?php else: foreach ($cats as $c):
                            $col = $c['pct'] >= 75 ? 'var(--ok)' : ($c['pct'] >= 50 ? 'var(--brand)' : '#e08a2e'); ?>
                            <div class="cat">
                                <div><b><?= $e($c['name']) ?></b><small><?= $c['right'] ?> of <?= $c['total'] ?> right<?= $c['skipped'] ? ' · ' . $c['skipped'] . ' not answered' : '' ?></small></div>
                                <div class="bar"><i style="width:<?= $c['pct'] ?>%;background:<?= $col ?>"></i></div>
                                <div class="text-end"><b><?= $c['pct'] ?>%</b></div>
                            </div>
                        <?php endforeach; endif; ?>
                        <?php if ($strong && $strong['pct'] >= 60): ?><div class="tip"><i class="bi bi-star"></i><span>Your strongest topic: <b><?= $e($strong['name']) ?></b> (<?= $strong['pct'] ?>%).</span></div><?php endif; ?>
                        <?php if ($practise): ?><div class="tip"><i class="bi bi-journal-bookmark"></i><span>Practise: <b><?= $e(implode(', ', array_column(array_slice($practise, 0, 3), 'name'))) ?></b><?= count($practise) > 3 ? ' and ' . (count($practise) - 3) . ' more' : '' ?>.</span></div><?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-5">
                    <!-- Compared with others -->
                    <div class="box">
                        <h5 class="t">Compared with others</h5>
                        <?php if ($nPeople > 1 && $submitted): ?>
                            <div class="scale">
                                <div class="pin avg" style="left:<?= $avgPct ?>%">Average <?= $avgPct ?>%</div>
                                <div class="pin me" style="left:<?= min(100, max(0, $pct)) ?>%;top:auto;bottom:-30px">You <?= $fmtNum($pct) ?>%</div>
                                <span class="ends" style="left:0;top:-22px">0%</span><span class="ends" style="right:0;top:-22px">100%</span>
                            </div>
                            <div class="small mt-4">
                                <?php if ($betterThan !== null): ?><div>You did better than <b><?= $betterThan ?>%</b> of the other candidates.</div><?php endif; ?>
                                <div class="muted">Top score: <?= $topPct ?>% · Average: <?= $avgPct ?>% · <?= $nPeople ?> candidates</div>
                            </div>
                        <?php else: ?>
                            <div class="muted small">Not enough other attempts yet to compare.</div>
                        <?php endif; ?>
                    </div>

                    <!-- History -->
                    <?php if (count($hist) > 1): ?>
                        <div class="box">
                            <h5 class="t">Your attempts at this exam</h5>
                            <div class="hist">
                                <?php foreach ($hist as $h): $hp = $total ? round((float) $h['score'] * 100 / $total) : 0; ?>
                                    <a href="?session_name=<?= urlencode($h['session_name']) ?>" class="<?= $h['session_name'] === $exam_details['session_name'] ? 'cur' : '' ?>" title="<?= $e(date('d M Y', strtotime($h['created_at']))) ?>: <?= $hp ?>%">
                                        <span style="height:<?= max(4, $hp * 0.8) ?>px"></span><?= $hp ?>%<br><?= $e(date('d M', strtotime($h['created_at']))) ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Feedback (read-only once sent) -->
                    <?php if ($isOwner && $submitted && qb_has_table($con, 'test_exam_feedback')): $fbSaved = fb_load($con, $user_exam_id); ?>
                        <div class="box" id="feedback">
                            <?php fb_render($user_exam_id, $fbSaved, 'How was this exam?'); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Review -->
            <div class="box" id="review">
                <h5 class="t">Review your answers</h5>
                <?php if (!$showAnswers): ?>
                    <div class="muted small"><i class="bi bi-eye-slash"></i> The answers for this exam are not shown. Use the topic results above to see what to practise.</div>
                <?php elseif (!$questions): ?>
                    <div class="muted small">No questions found for this attempt.</div>
                <?php else: ?>
                    <div class="filters no-print" id="qFilters">
                        <button type="button" class="on" data-f="all">All <?= $total ?></button>
                        <button type="button" data-f="wrong">Wrong <?= $nWrong ?></button>
                        <button type="button" data-f="skipped">Not answered <?= $nSkip ?></button>
                        <button type="button" data-f="right">Right <?= $nRight ?></button>
                    </div>
                    <div class="qnav no-print">
                        <?php $n = 0; foreach ($questions as $qid => $q): $n++; ?><a href="#q<?= $n ?>" class="<?= $q['state'] ?>" title="Question <?= $n ?>: <?= $q['state'] === 'right' ? 'right' : ($q['state'] === 'wrong' ? 'wrong' : 'not answered') ?>"><?= $n ?></a><?php endforeach; ?>
                    </div>
                    <?php $n = 0; foreach ($questions as $qid => $q): $n++; ?>
                        <div class="q <?= $q['state'] ?>" id="q<?= $n ?>" data-state="<?= $q['state'] ?>">
                            <div class="head">
                                <b style="color:var(--ink)">Question <?= $n ?></b><span>·</span><span><?= $e($q['category']) ?></span>
                                <span class="pill <?= $q['state'] ?> ms-auto"><?= $q['state'] === 'right' ? '<i class="bi bi-check-lg"></i> Right' : ($q['state'] === 'wrong' ? '<i class="bi bi-x-lg"></i> Wrong' : 'Not answered') ?></span>
                            </div>
                            <div class="text"><?= $e($q['text']) ?></div>
                            <?php if ($q['image']): ?>
                                <div class="mb-2"><span class="img-ph"><img class="qimg" src="<?= $e($q['image']) ?>" data-full="<?= $e(str_replace('w=1000&h=800', 'w=1600&h=1600', $q['image'])) ?>" alt="Picture for this question" loading="lazy" title="Click to enlarge"></span></div>
                            <?php endif; ?>
                            <?php foreach ($q['options'] as $o):
                                $isC = $o['key'] === $q['correct'];
                                $isMine = $o['key'] === $q['answer']; ?>
                                <div class="opt <?= $isC ? 'is-correct' : ($isMine ? 'is-wrong' : '') ?>">
                                    <span class="k"><?= $e($o['key']) ?></span>
                                    <span><?= $e($o['text']) ?></span>
                                    <?php if ($isC && $isMine): ?><span class="tag"><i class="bi bi-check-circle-fill"></i> Your answer, correct</span>
                                    <?php elseif ($isC): ?><span class="tag"><i class="bi bi-check-circle"></i> Correct answer</span>
                                    <?php elseif ($isMine): ?><span class="tag"><i class="bi bi-x-circle-fill"></i> Your answer</span><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="muted small text-center" id="qEmpty" hidden>No questions in this group.</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>

    <div class="img-zoom" id="imgZoom"><button type="button" aria-label="Close">&times;</button><img alt="Enlarged picture"></div>
    <style>
        .img-ph { position: relative; display: inline-block; vertical-align: top; max-width: 100%; }
        .img-ph.loading, .img-ph.failed { min-width: 220px; min-height: 140px; background: #f3f5f8; border-radius: 8px; }
        .img-ph.loading img, .img-ph.failed img { opacity: 0; }
        .img-ph.loading::after { content: ''; position: absolute; top: 50%; left: 50%; width: 30px; height: 30px; margin: -24px 0 0 -15px; border: 3px solid #d5dbe4; border-top-color: #2f6fed; border-radius: 50%; animation: imgph-spin .8s linear infinite; }
        .img-ph.loading::before { content: 'Loading picture…'; position: absolute; left: 0; right: 0; top: 50%; margin-top: 14px; text-align: center; font-size: .8rem; color: #6b7280; }
        .img-ph.failed::before { content: 'The picture did not load. Tap here to try again.'; position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; text-align: center; padding: 10px; font-size: .82rem; color: #9a3412; cursor: pointer; }
        @keyframes imgph-spin { to { transform: rotate(360deg); } }
    </style>
    <script>
        (function() {
            // Picture loaders with retry
            document.querySelectorAll('.img-ph > img').forEach(img => {
                const ph = img.parentElement;
                const done = () => ph.classList.remove('loading', 'failed');
                const fail = () => { ph.classList.remove('loading'); ph.classList.add('failed'); };
                img.addEventListener('load', done);
                img.addEventListener('error', fail);
                if (img.complete) { img.naturalWidth ? done() : fail(); } else ph.classList.add('loading');
            });
            // Enlarge pictures on the same page
            const zoom = document.getElementById('imgZoom');
            const close = () => { zoom.classList.remove('open'); zoom.querySelector('img').removeAttribute('src'); };
            zoom.addEventListener('click', close);
            document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
            document.addEventListener('click', e => {
                const failed = e.target.closest('.img-ph.failed');
                if (failed) {
                    const img = failed.querySelector('img'), base = img.getAttribute('src').replace(/[?&]r=\d+$/, '');
                    failed.classList.replace('failed', 'loading');
                    img.src = base + '&r=' + Date.now();
                    return;
                }
                const pic = e.target.closest('.qimg');
                if (pic) { zoom.querySelector('img').src = pic.dataset.full || pic.src; zoom.classList.add('open'); }
            });
            // Filter the review
            const bar = document.getElementById('qFilters');
            if (bar) bar.addEventListener('click', e => {
                const b = e.target.closest('[data-f]');
                if (!b) return;
                bar.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b));
                let shown = 0;
                document.querySelectorAll('.an .q').forEach(q => { const ok = b.dataset.f === 'all' || q.dataset.state === b.dataset.f; q.classList.toggle('d-none', !ok); shown += ok; });
                document.getElementById('qEmpty').hidden = shown > 0;
            });
        })();
    </script>
    <?php include 'footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>
