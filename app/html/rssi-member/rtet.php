<?php
/*
 * Create RTET – set up the online test for an applicant.
 *   Pick the applicant and an exam; the page makes the test user (if new), the exam attempt with random questions
 *   per category and language, and a session with an OTP (restricted exams). signup.rtet_session_id / exam_id are
 *   updated so the applicant sees "Start the test" in the candidate portal (tap/assessment.php).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$json = function ($d) { header('Content-Type: application/json'); echo json_encode($d); exit; };

// Exams that can be given here (active, restricted – same rule as before)
$exams = pg_fetch_all(pg_query($con, "SELECT id, name, total_questions, total_duration, language, is_restricted FROM test_exams WHERE is_active = TRUE AND is_restricted = TRUE ORDER BY name")) ?: [];
$examById = array_column($exams, null, 'id');

// The test already set up for an applicant (if any)
function rt_current($con, $app)
{
    $r = pg_query_params($con, "SELECT s.rtet_session_id, s.exam_id, e.name AS exam_name, ue.created_at, ue.score, ts.status AS session_status, ts.session_start, ts.session_end
        FROM signup s LEFT JOIN test_user_sessions ts ON ts.id::text = s.rtet_session_id::text LEFT JOIN test_user_exams ue ON ue.id = ts.user_exam_id
        LEFT JOIN test_exams e ON e.id::text = s.exam_id::text WHERE s.application_number = $1 AND COALESCE(s.rtet_session_id::text, '') <> ''", [$app]);
    $c = $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
    if (!$c) return null;
    $taken = $c['session_end'] || $c['score'] !== null;
    return ['session' => $c['rtet_session_id'], 'exam' => $c['exam_name'] ?: ('Exam ' . $c['exam_id']), 'on' => $c['created_at'] ? date('d M Y, h:i A', strtotime($c['created_at'])) : '',
        'state' => $taken ? 'Test taken' . ($c['score'] !== null ? ' · score ' . rtrim(rtrim((string)$c['score'], '0'), '.') : '') : ($c['session_start'] ? 'Test started' : 'Not started yet')];
}

// ---------- Applicant search (type-ahead) ----------
if (($_GET['action'] ?? '') === 'searchApplicant') {
    $q = trim((string)($_GET['query'] ?? ''));
    if (mb_strlen($q) < 2) $json(['status' => 'error', 'message' => 'Type at least 2 letters.']);
    $rows = pg_fetch_all(pg_query_params($con, "SELECT applicant_name, application_number, email, telephone, post_select, applicant_photo, COALESCE(rtet_session_id::text, '') <> '' AS has_test
        FROM signup WHERE (applicant_name ILIKE $1 OR application_number ILIKE $1 OR email ILIKE $1) AND is_active = TRUE ORDER BY applicant_name LIMIT 15", ['%' . $q . '%'])) ?: [];
    foreach ($rows as &$r) { $r['has_test'] = $r['has_test'] === 't'; $r['current'] = $r['has_test'] ? rt_current($con, $r['application_number']) : null; }
    $json(['status' => $rows ? 'success' : 'error', 'data' => $rows, 'message' => $rows ? '' : 'No applicants found.']);
}

// ---------- Create the test ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $examId = (int)($_POST['exam_id'] ?? 0);
    $app = trim((string)($_POST['application_number'] ?? ''));
    $fail = function ($m) { $_SESSION['rtet_msg'] = $m; header('Location: rtet.php'); exit; };
    if (!$examId || $app === '') $fail('Please choose the applicant and the exam.');
    if (!isset($examById[$examId])) $fail('That exam cannot be given here.');
    $sr = pg_query_params($con, "SELECT applicant_name, email, telephone FROM signup WHERE application_number = $1", [$app]);
    $s = $sr && pg_num_rows($sr) ? pg_fetch_assoc($sr) : null;
    if (!$s) $fail('Applicant not found.');
    if (rt_current($con, $app) && empty($_POST['replace'])) $fail('This applicant already has a test. Tick "Create a new test" to replace it.');
    $exam = $examById[$examId];
    $lang = str_replace(' ', '', (string)$exam['language']);
    $langs = ['Hindi' => ['Hindi'], 'English' => ['English'], 'Hindi,English' => ['Hindi', 'English'], 'English,Hindi' => ['Hindi', 'English']][$lang] ?? null;
    if (!$langs) $fail('This exam has no valid language set up.');
    $cats = pg_fetch_all(pg_query_params($con, "SELECT category_id, question_count FROM test_exam_categories WHERE exam_id = $1 AND question_count > 0", [$examId])) ?: [];
    if (!$cats) $fail('This exam has no question categories set up.');

    pg_query($con, 'BEGIN');
    try {
        $u = pg_query_params($con, "SELECT id FROM test_users WHERE email = $1 LIMIT 1", [$s['email']]);
        $userId = $u && pg_num_rows($u) ? pg_fetch_result($u, 0, 0) : null;
        if (!$userId) {
            $userId = str_pad((string)random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
            if (!pg_query_params($con, "INSERT INTO test_users (id, name, email, created_at, user_type, contact) VALUES ($1, $2, $3, NOW(), 'tap', $4)", [$userId, $s['applicant_name'], $s['email'], $s['telephone']])) throw new Exception('test user');
        }
        $ue = pg_query_params($con, "INSERT INTO test_user_exams (user_id, exam_id) VALUES ($1, $2) RETURNING id", [$userId, $examId]);
        if (!$ue) throw new Exception('exam attempt');
        $userExamId = (int)pg_fetch_result($ue, 0, 0);
        $restricted = $exam['is_restricted'] === 't';
        $otp = $restricted ? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT) : null;
        $ss = pg_query_params($con, "INSERT INTO test_user_sessions (user_exam_id, auth_code, status) VALUES ($1, $2, $3) RETURNING id", [$userExamId, $otp, $restricted ? 'pending' : 'active']);
        if (!$ss) throw new Exception('session');
        $sessionId = pg_fetch_result($ss, 0, 0);
        if (!pg_query_params($con, "UPDATE signup SET rtet_session_id = $1, exam_id = $2 WHERE application_number = $3", [$sessionId, $examId, $app])) throw new Exception('signup');
        $n = 0;
        foreach ($cats as $c) {
            $q = pg_query_params($con, "INSERT INTO test_user_answers (user_exam_id, question_id, selected_option)
                    SELECT $1, id, NULL FROM (SELECT id FROM test_questions WHERE category_id = $2 AND q_language = ANY($3::text[]) ORDER BY RANDOM() LIMIT $4) x",
                [$userExamId, (int)$c['category_id'], '{' . implode(',', $langs) . '}', (int)$c['question_count']]);
            if (!$q) throw new Exception('questions');
            $n += pg_affected_rows($q);
        }
        if (!$n) throw new Exception('no questions found for this exam');
        pg_query($con, 'COMMIT');
        $_SESSION['rtet_done'] = ['session' => $sessionId, 'otp' => $otp, 'app' => $app, 'exam' => $examId, 'questions' => $n];
        header('Location: rtet.php?done=' . urlencode($sessionId));
        exit;
    } catch (Throwable $e) {
        pg_query($con, 'ROLLBACK');
        $fail('Could not create the test (' . $e->getMessage() . '). Nothing was saved. Please try again.');
    }
}

// ---------- Page data ----------
$msg = $_SESSION['rtet_msg'] ?? null;
unset($_SESSION['rtet_msg']);
$done = null;
if (isset($_GET['done'], $_SESSION['rtet_done']) && $_SESSION['rtet_done']['session'] === $_GET['done']) {
    $d = $_SESSION['rtet_done'];
    $s = pg_fetch_assoc(pg_query_params($con, "SELECT applicant_name, email, telephone, post_select FROM signup WHERE application_number = $1", [$d['app']])) ?: [];
    $done = $d + ['name' => $s['applicant_name'] ?? '', 'email' => $s['email'] ?? '', 'phone' => $s['telephone'] ?? '', 'post' => $s['post_select'] ?? '', 'x' => $examById[$d['exam']] ?? null];
}
$recent = pg_fetch_all(pg_query($con, "SELECT s.applicant_name, s.application_number, e.name AS exam, ue.created_at, ue.score, ts.session_end, ts.session_start
    FROM signup s JOIN test_user_sessions ts ON ts.id::text = s.rtet_session_id::text JOIN test_user_exams ue ON ue.id = ts.user_exam_id LEFT JOIN test_exams e ON e.id::text = s.exam_id::text
    WHERE COALESCE(s.rtet_session_id::text, '') <> '' ORDER BY ue.created_at DESC NULLS LAST LIMIT 12")) ?: [];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .rt-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 16px; align-items: start; }
        @media (max-width: 1100px) { .rt-grid { grid-template-columns: 1fr; } }
        .rt-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 18px; }
        .rt-card h6 { font-weight: 700; margin-bottom: 4px; }
        .rt-step { display: flex; gap: 10px; align-items: center; font-weight: 650; margin: 4px 0 10px; }
        .rt-step span { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-size: .8rem; }
        .rt-sub { font-size: .78rem; color: var(--rm-sub); }
        .rt-search { position: relative; }
        .rt-drop { position: absolute; left: 0; right: 0; top: 100%; z-index: 20; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; box-shadow: 0 10px 30px rgba(15, 23, 42, .12); max-height: 340px; overflow: auto; display: none; margin-top: 4px; }
        .rt-drop.on { display: block; }
        .rt-opt { display: flex; gap: 10px; align-items: center; padding: 8px 12px; cursor: pointer; }
        .rt-opt:hover, .rt-opt.act { background: #f3f7ff; }
        .rt-ph { width: 34px; height: 34px; border-radius: 50%; object-fit: cover; background: #eef2f8; display: inline-flex; align-items: center; justify-content: center; color: #8a94a6; flex: none; }
        .rt-sel { display: flex; gap: 12px; align-items: center; border: 1px solid var(--rm-line); border-radius: 12px; padding: 10px 12px; background: #fafcff; }
        .rt-exams { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; }
        .rt-exams input { display: none; }
        .rt-exams label { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px; cursor: pointer; margin: 0; display: block; height: 100%; }
        .rt-exams label:hover { border-color: #b9c8ee; }
        .rt-exams input:checked + label { border-color: var(--rm-brand); background: var(--rm-brand-soft); box-shadow: 0 0 0 1px var(--rm-brand) inset; }
        .rt-exams b { display: block; margin-bottom: 4px; }
        .rt-otp { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 2rem; letter-spacing: .25em; font-weight: 700; color: var(--rm-brand); }
        .rt-kv { display: grid; grid-template-columns: 140px 1fr; gap: 6px 12px; font-size: .9rem; }
        .rt-kv dt { color: var(--rm-sub); font-weight: 500; }
        .rt-kv dd { margin: 0; }
        .rt-done { border-color: #b7e2c4; background: linear-gradient(180deg, #f3fbf5, #fff 120px); }
        .rt-recent li { display: flex; justify-content: space-between; gap: 8px; padding: 8px 0; border-bottom: 1px solid var(--rm-line); font-size: .84rem; }
        .rt-recent li:last-child { border-bottom: 0; }
        #slip { display: none; }
        @media print {
            body > *:not(#slip) { display: none !important; }
            body { background: #fff !important; padding: 0 !important; margin: 0 !important; }
            #slip { display: block !important; }
            @page { size: A4; margin: 16mm; }
        }
        .slip { font-family: Arial, sans-serif; color: #111; }
        .slip .hd { display: flex; align-items: center; justify-content: space-between; border-bottom: 2px solid #1f3b73; padding-bottom: 10px; margin-bottom: 18px; }
        .slip table { width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 13px; }
        .slip th, .slip td { border: 1px solid #cfd6e2; padding: 7px 10px; text-align: left; }
        .slip th { width: 34%; background: #f3f6fb; }
        .slip .otp { font-size: 26px; letter-spacing: 6px; font-weight: 700; }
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
            <?php if ($msg): ?><div class="alert alert-danger alert-dismissible fade show"><?= $h($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rt-grid">
                <div>
                    <?php if ($done): $x = $done['x']; ?>
                        <div class="rt-card rt-done mb-3">
                            <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-3">
                                <div><h6 class="mb-0 text-success"><i class="bi bi-check-circle-fill"></i> Test created</h6><div class="rt-sub">The applicant can now start it from the candidate portal (Assessment).</div></div>
                                <div class="d-flex gap-2"><button class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print slip</button><a class="btn btn-light btn-sm" href="rtet.php">Create another</a></div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-7">
                                    <dl class="rt-kv">
                                        <dt>Applicant</dt><dd><b><?= $h($done['name']) ?></b><div class="rt-sub"><?= $h($done['app']) ?><?= $done['post'] ? ' · ' . $h($done['post']) : '' ?></div></dd>
                                        <dt>Email</dt><dd><?= $h($done['email']) ?: '–' ?></dd>
                                        <dt>Exam</dt><dd><?= $h($x['name'] ?? '') ?><div class="rt-sub"><?= (int)$done['questions'] ?> questions · <?= (int)($x['total_duration'] ?? 0) ?> minutes · <?= $h($x['language'] ?? '') ?></div></dd>
                                        <dt>Session ID</dt><dd class="fw-semibold"><?= $h($done['session']) ?></dd>
                                    </dl>
                                </div>
                                <div class="col-md-5 text-md-center">
                                    <?php if ($done['otp']): ?><div class="rt-sub">OTP to start the test</div><div class="rt-otp"><?= $h($done['otp']) ?></div><div class="rt-sub">Give this to the applicant only at the test.</div>
                                    <?php else: ?><div class="rt-sub">No OTP is needed for this exam.</div><?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <form method="post" class="rt-card" id="rtForm" autocomplete="off">
                        <h6>Create a test</h6>
                        <div class="rt-sub mb-3">Sets up the online test for one applicant. Questions are picked at random for each category of the exam.</div>

                        <div class="rt-step"><span>1</span> Applicant</div>
                        <div class="rt-search mb-2" id="srchBox">
                            <div class="input-group"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                                <input type="search" class="form-control" id="srch" placeholder="Type the name, application number or email"></div>
                            <div class="rt-drop" id="drop"></div>
                        </div>
                        <div id="selBox" class="mb-3"></div>
                        <input type="hidden" name="application_number" id="appNo" required>

                        <div class="rt-step mt-3"><span>2</span> Exam</div>
                        <?php if (!$exams): ?>
                            <div class="rm-empty py-3"><i class="bi bi-journal-x"></i>No exams are available. An exam must be active and set as restricted.</div>
                        <?php else: ?>
                            <div class="rt-exams mb-3">
                                <?php foreach ($exams as $i => $e): ?>
                                    <input type="radio" name="exam_id" id="ex<?= (int)$e['id'] ?>" value="<?= (int)$e['id'] ?>" <?= count($exams) === 1 ? 'checked' : '' ?>>
                                    <label for="ex<?= (int)$e['id'] ?>"><b><?= $h($e['name']) ?></b><span class="rt-sub"><?= (int)$e['total_questions'] ?> questions · <?= (int)$e['total_duration'] ?> min · <?= $h($e['language']) ?><?= $e['is_restricted'] === 't' ? ' · OTP' : '' ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div class="alert alert-warning py-2 small" id="replaceBox" hidden>
                            <div id="replaceText"></div>
                            <label class="form-check mt-1 mb-0"><input class="form-check-input" type="checkbox" name="replace" value="1" id="replace"> Create a new test and replace this one</label>
                        </div>
                        <button class="btn btn-primary" id="goBtn" <?= $exams ? '' : 'disabled' ?>><i class="bi bi-plus-lg"></i> Create test</button>
                    </form>
                </div>

                <div class="rt-card">
                    <h6>Recently created</h6>
                    <?php if (!$recent): ?><div class="rt-sub">No tests yet.</div><?php else: ?>
                        <ul class="list-unstyled mb-0 rt-recent">
                            <?php foreach ($recent as $r): $taken = $r['session_end'] || $r['score'] !== null; ?>
                                <li><span><b><?= $h($r['applicant_name']) ?></b><br><span class="rt-sub"><?= $h($r['application_number']) ?> · <?= $h($r['exam']) ?><?= $r['created_at'] ? ' · ' . date('d M', strtotime($r['created_at'])) : '' ?></span></span>
                                    <span class="rm-pill <?= $taken ? 'ok' : ($r['session_start'] ? 'info' : 'wait') ?>" style="align-self:center"><?= $taken ? 'Taken' : ($r['session_start'] ? 'Started' : 'Not started') ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <?php if ($done): $x = $done['x']; ?>
                        <!-- printable slip -->
                        <div id="slip" class="slip">
                            <div class="hd"><img src="../img/logo_bg.png" alt="RSSI" style="height:54px"><div style="text-align:right"><div style="font-size:18px;font-weight:700">Online Test – RTET</div><div style="font-size:12px;color:#555">Printed <?= date('d M Y, h:i A') ?></div></div></div>
                            <table>
                                <tr><th>Applicant name</th><td><?= $h($done['name']) ?></td></tr>
                                <tr><th>Application number</th><td><?= $h($done['app']) ?></td></tr>
                                <tr><th>Email</th><td><?= $h($done['email']) ?></td></tr>
                                <tr><th>Exam</th><td><?= $h($x['name'] ?? '') ?></td></tr>
                                <tr><th>Questions · Duration · Language</th><td><?= (int)$done['questions'] ?> · <?= (int)($x['total_duration'] ?? 0) ?> minutes · <?= $h($x['language'] ?? '') ?></td></tr>
                                <tr><th>Session ID</th><td><b><?= $h($done['session']) ?></b></td></tr>
                                <?php if ($done['otp']): ?><tr><th>OTP</th><td class="otp"><?= $h($done['otp']) ?></td></tr><?php endif; ?>
                            </table>
                            <div style="font-size:13px;line-height:1.6"><b>How to take the test</b><br>1. Sign in to the RSSI candidate portal with your application number.<br>2. Open <b>Assessment</b> and press <b>Start the test</b>.<?= $done['otp'] ? '<br>3. Enter the OTP above when asked.' : '' ?></div>
                        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const srch = document.getElementById('srch'), drop = document.getElementById('drop'), sel = document.getElementById('selBox'), app = document.getElementById('appNo');
            const repBox = document.getElementById('replaceBox'), form = document.getElementById('rtForm');
            let list = [], act = -1, t = null;
            const ph = a => a.applicant_photo ? `<img class="rt-ph" src="${esc(a.applicant_photo)}" alt="" onerror="this.outerHTML='<span class=&quot;rt-ph&quot;><i class=&quot;bi bi-person&quot;></i></span>'">` : '<span class="rt-ph"><i class="bi bi-person"></i></span>';
            const render = () => {
                drop.innerHTML = list.length ? list.map((a, i) => `<div class="rt-opt ${i === act ? 'act' : ''}" data-i="${i}">${ph(a)}<div><b>${esc(a.applicant_name)}</b><div class="rt-sub">${esc(a.application_number)} · ${esc(a.email || '')}${a.has_test ? ' · <span class="text-warning">has a test</span>' : ''}</div></div></div>`).join('')
                    : '<div class="p-3 rt-sub">No applicants found.</div>';
                drop.classList.add('on');
            };
            srch.addEventListener('input', () => {
                clearTimeout(t);
                const q = srch.value.trim();
                if (q.length < 2) { drop.classList.remove('on'); return; }
                t = setTimeout(() => fetch('rtet.php?action=searchApplicant&query=' + encodeURIComponent(q)).then(r => r.json()).then(d => { list = d.data || []; act = -1; render(); }), 250);
            });
            srch.addEventListener('keydown', e => {
                if (!drop.classList.contains('on') || !list.length) return;
                if (e.key === 'ArrowDown') { act = Math.min(list.length - 1, act + 1); render(); e.preventDefault(); }
                else if (e.key === 'ArrowUp') { act = Math.max(0, act - 1); render(); e.preventDefault(); }
                else if (e.key === 'Enter' && act >= 0) { e.preventDefault(); choose(list[act]); }
            });
            drop.addEventListener('mousedown', e => { const o = e.target.closest('[data-i]'); if (o) { e.preventDefault(); choose(list[+o.dataset.i]); } });
            document.addEventListener('click', e => { if (!e.target.closest('#srchBox')) drop.classList.remove('on'); });
            function choose(a) {
                app.value = a.application_number;
                drop.classList.remove('on'); srch.value = '';
                document.getElementById('srchBox').hidden = true;
                sel.innerHTML = `<div class="rt-sel">${ph(a)}<div class="flex-grow-1"><b>${esc(a.applicant_name)}</b><div class="rt-sub">${esc(a.application_number)}${a.post_select ? ' · ' + esc(a.post_select) : ''}${a.email ? ' · ' + esc(a.email) : ''}</div></div><button type="button" class="btn btn-sm btn-light" id="chg">Change</button></div>`;
                document.getElementById('chg').onclick = () => { app.value = ''; sel.innerHTML = ''; repBox.hidden = true; document.getElementById('srchBox').hidden = false; srch.focus(); };
                const c = a.current;
                repBox.hidden = !c;
                document.getElementById('replace').checked = false;
                if (c) document.getElementById('replaceText').innerHTML = `<b>This applicant already has a test:</b> ${esc(c.exam)} · session ${esc(c.session)}${c.on ? ' · created ' + esc(c.on) : ''} · <b>${esc(c.state)}</b>.`;
            }
            form.addEventListener('submit', e => {
                if (!app.value) { e.preventDefault(); alert('Please choose the applicant.'); srch.focus(); return; }
                if (!form.querySelector('[name=exam_id]:checked')) { e.preventDefault(); alert('Please choose the exam.'); return; }
                if (!repBox.hidden && !document.getElementById('replace').checked) { e.preventDefault(); alert('This applicant already has a test. Tick "Create a new test and replace this one" to go ahead.'); return; }
                const b = document.getElementById('goBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Creating…';
            });
        })();
    </script>
</body>

</html>
