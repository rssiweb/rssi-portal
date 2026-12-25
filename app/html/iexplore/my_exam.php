<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/certificate_config.php";
require_once __DIR__ . "/../../util/iexplore_media.php";

if (!isLoggedIn("eid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();

// Has the feedback table been created? (migrations/iexplore_question_images_feedback.sql)
$fbReady = qb_has_table($con, 'test_exam_feedback');

// All of this candidate's attempts (filtering happens on the page)
$result = pg_query_params($con, "
    SELECT uexam.id AS attempt_id, exam.id AS exam_id, exam.name AS exam_name,
           exam.total_questions, exam.total_duration, exam.mastery_score, exam.is_certification_course,
           uexam.score, uexam.created_at,
           (SELECT COUNT(*) FROM test_user_answers ua WHERE ua.user_exam_id = uexam.id) AS answers,
           s.id AS session_name, s.status AS session_status,
           " . ($fbReady ? "(SELECT f.rating FROM test_exam_feedback f WHERE f.user_exam_id = uexam.id)" : "NULL") . " AS fb_rating
    FROM test_user_exams uexam
    JOIN test_exams exam ON uexam.exam_id = exam.id
    JOIN test_user_sessions s ON s.user_exam_id = uexam.id
    WHERE uexam.user_id = $1
    ORDER BY uexam.created_at DESC", [$id]);
if (!$result) {
    echo "Error in fetching exam data.";
    exit;
}

$rows = [];
$st = ['taken' => 0, 'done' => 0, 'sum' => 0, 'best' => null, 'best_exam' => '', 'certs' => 0, 'feedback' => 0, 'open' => 0];
while ($r = pg_fetch_assoc($result)) {
    $submitted = $r['session_status'] === 'submitted';
    $total = (int) $r['answers'] ?: (int) $r['total_questions'];
    $locked = $fbReady && $submitted && !$r['fb_rating'];          // result waits for feedback
    $pct = ($submitted && !$locked && $total) ? round((float) $r['score'] * 100 / $total, 1) : null;
    $mastery = ($r['mastery_score'] !== null && $r['mastery_score'] !== '') ? (float) $r['mastery_score'] : null;
    $isCert = $r['is_certification_course'] === 't';
    $certOk = !$locked && certIsEligible($r['session_status'], $r['is_certification_course'], $r['mastery_score'], $r['score'], $r['total_questions']);
    $state = !$submitted ? 'open' : ($locked ? 'feedback' : 'done');
    $rows[] = [
        'session' => $r['session_name'], 'exam_id' => $r['exam_id'], 'exam' => $r['exam_name'],
        'date' => $r['created_at'], 'status' => $r['session_status'], 'state' => $state,
        'score' => $r['score'], 'total' => $total, 'pct' => $pct, 'mastery' => $mastery,
        'passed' => ($pct !== null && $mastery !== null) ? $pct >= $mastery : null,
        'cert' => $isCert, 'cert_ok' => $certOk, 'rating' => (int) $r['fb_rating'], 'dur' => (int) $r['total_duration'],
    ];
    $st['taken']++;
    if ($state === 'open') $st['open']++;
    if ($state === 'feedback') $st['feedback']++;
    if ($pct !== null) {
        $st['done']++;
        $st['sum'] += $pct;
        if ($st['best'] === null || $pct > $st['best']) { $st['best'] = $pct; $st['best_exam'] = $r['exam_name']; }
    }
    if ($certOk) $st['certs']++;
}
$avg = $st['done'] ? round($st['sum'] / $st['done']) : null;
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$num = fn($n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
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
    <title>My Exams</title>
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
        .me { --ink: #1f2937; --sub: #6b7280; --line: #e5e9f0; --brand: #2f6fed; --brand-soft: #eef3ff; --ok: #1f9d61; --ok-soft: #e8f6ef; --warn: #b7791f; --warn-soft: #fff5e6; color: var(--ink); }
        .me h1 { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .me .muted { color: var(--sub); }
        .me .tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin: 18px 0; }
        @media (max-width: 767px) { .me .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .me .tile { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; }
        .me .tile .k { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); }
        .me .tile .v { font-size: 1.45rem; font-weight: 700; margin-top: 2px; }
        .me .tile .n { font-size: .78rem; color: var(--sub); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .me .tile i { float: right; color: #c3cfe2; font-size: 1.2rem; }
        .me .todo { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; background: var(--warn-soft); border: 1px solid #f3dcb4; color: #7a4f10; border-radius: 12px; padding: 12px 16px; margin-bottom: 16px; font-size: .92rem; }
        .me .todo i { font-size: 1.2rem; }
        .me .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
        .me .bar .search { flex: 1 1 240px; }
        .me .chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .me .chips button { border: 1px solid var(--line); background: #fff; border-radius: 20px; padding: 5px 12px; font-size: .86rem; }
        .me .chips button.on { background: var(--brand-soft); border-color: #c9d8fb; color: #1d4ab0; font-weight: 600; }
        .me .chips button b { font-weight: 600; margin-left: 2px; }
        .me .card-x { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 16px 18px; margin-bottom: 12px; display: flex; flex-wrap: wrap; gap: 16px; align-items: center; }
        .me .card-x.feedback { border-left: 4px solid #e0a43a; }
        .me .card-x.open { border-left: 4px solid var(--brand); }
        .me .card-x .main { flex: 1 1 260px; min-width: 0; }
        .me .card-x h3 { font-size: 1.02rem; font-weight: 700; margin: 0 0 3px; }
        .me .card-x .meta { font-size: .8rem; color: var(--sub); display: flex; flex-wrap: wrap; gap: 4px 12px; }
        .me .pill { display: inline-block; border-radius: 20px; padding: 2px 10px; font-size: .74rem; font-weight: 600; }
        .me .pill.done { background: var(--ok-soft); color: var(--ok); }
        .me .pill.open { background: var(--brand-soft); color: var(--brand); }
        .me .pill.feedback { background: var(--warn-soft); color: var(--warn); }
        .me .pill.cert { background: #f1ecff; color: #6a4bd1; }
        .me .score { flex: 0 0 200px; }
        .me .score .big { font-size: 1.35rem; font-weight: 700; }
        .me .score .big small { font-size: .85rem; color: var(--sub); font-weight: 600; }
        .me .track { position: relative; height: 8px; border-radius: 4px; background: #edf0f5; margin: 6px 0 3px; }
        .me .track i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 4px; background: var(--brand); }
        .me .track i.pass { background: var(--ok); }
        .me .track i.fail { background: #e08a2e; }
        .me .track .mark { position: absolute; top: -4px; bottom: -4px; width: 2px; background: #6b7280; }
        .me .score small.s { font-size: .76rem; color: var(--sub); }
        .me .acts { display: flex; flex-wrap: wrap; gap: 6px; flex: 0 0 auto; }
        .me .b { border: 1px solid var(--line); background: #fff; border-radius: 10px; padding: 7px 13px; font-weight: 600; font-size: .86rem; color: var(--ink); text-decoration: none; display: inline-flex; gap: 6px; align-items: center; white-space: nowrap; }
        .me .b:hover { background: #f5f7fb; color: var(--ink); }
        .me .b.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
        .me .b.warn { background: #f0a92e; border-color: #f0a92e; color: #3b2500; }
        .me .b.green { background: var(--ok); border-color: var(--ok); color: #fff; }
        .me .stars { color: #f5a623; font-size: .8rem; letter-spacing: 1px; }
        .me .empty { text-align: center; padding: 50px 10px; color: var(--sub); background: #fff; border: 1px dashed var(--line); border-radius: 14px; }
        .me .empty i { font-size: 2.2rem; display: block; color: #c3cfe2; margin-bottom: 6px; }
        @media (max-width: 575px) { .me .score { flex: 1 1 100%; } .me .acts { width: 100%; } .me .acts .b { flex: 1; justify-content: center; } }
    </style>
</head>

<body>
    <?php include 'header.php'; ?>
    <main class="container py-4 me">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2">
            <div>
                <h1>My Exams</h1>
                <div class="muted">Every exam you have taken, with your scores, analysis and certificates.</div>
            </div>
            <a href="home.php" class="b primary"><i class="bi bi-plus-lg"></i> Take an exam</a>
        </div>

        <div class="tiles">
            <div class="tile"><i class="bi bi-journal-check"></i><div class="k">Exams taken</div><div class="v"><?= $st['taken'] ?></div><div class="n"><?= $st['open'] ? $st['open'] . ' not finished' : 'All finished' ?></div></div>
            <div class="tile"><i class="bi bi-graph-up"></i><div class="k">Average score</div><div class="v"><?= $avg !== null ? $avg . '%' : '—' ?></div><div class="n"><?= $st['done'] ? 'Across ' . $st['done'] . ' result' . ($st['done'] === 1 ? '' : 's') : 'No results yet' ?></div></div>
            <div class="tile"><i class="bi bi-trophy"></i><div class="k">Best score</div><div class="v"><?= $st['best'] !== null ? $num($st['best']) . '%' : '—' ?></div><div class="n" title="<?= $e($st['best_exam']) ?>"><?= $st['best_exam'] ? $e($st['best_exam']) : 'Your best result shows here' ?></div></div>
            <div class="tile"><i class="bi bi-award"></i><div class="k">Certificates</div><div class="v"><?= $st['certs'] ?></div><div class="n">Ready to download</div></div>
        </div>

        <?php if ($st['feedback'] || $st['open']): ?>
            <div class="todo">
                <i class="bi bi-bell"></i>
                <span>
                    <?php if ($st['feedback']): ?><b><?= $st['feedback'] ?> result<?= $st['feedback'] === 1 ? ' is' : 's are' ?> waiting for you.</b> Give quick feedback to see <?= $st['feedback'] === 1 ? 'it' : 'them' ?>.<?php endif; ?>
                    <?php if ($st['open']): ?> <b><?= $st['open'] ?> exam<?= $st['open'] === 1 ? '' : 's' ?> not finished.</b> You can carry on where you left off.<?php endif; ?>
                </span>
                <button type="button" class="b ms-auto" data-jump="<?= $st['feedback'] ? 'feedback' : 'open' ?>">Show <?= $st['feedback'] ? 'them' : 'them' ?></button>
            </div>
        <?php endif; ?>

        <?php if ($rows): ?>
            <div class="bar">
                <input type="search" class="form-control search" id="q" placeholder="Search by exam name">
                <div class="chips" id="chips">
                    <button type="button" class="on" data-f="">All <b><?= count($rows) ?></b></button>
                    <?php if ($st['feedback']): ?><button type="button" data-f="feedback">Waiting for feedback <b><?= $st['feedback'] ?></b></button><?php endif; ?>
                    <?php if ($st['open']): ?><button type="button" data-f="open">Not finished <b><?= $st['open'] ?></b></button><?php endif; ?>
                    <button type="button" data-f="done">Completed <b><?= $st['done'] ?></b></button>
                    <?php if ($st['certs']): ?><button type="button" data-f="cert">Certificates <b><?= $st['certs'] ?></b></button><?php endif; ?>
                </div>
                <select class="form-select" id="sort" style="width:auto">
                    <option value="new">Newest first</option>
                    <option value="old">Oldest first</option>
                    <option value="best">Highest score</option>
                </select>
            </div>
        <?php endif; ?>

        <div id="list">
            <?php if (!$rows): ?>
                <div class="empty"><i class="bi bi-journal-plus"></i>You have not taken any exams yet.<div class="mt-3"><a href="home.php" class="b primary">Find an exam</a></div></div>
            <?php endif; ?>
            <?php foreach ($rows as $r):
                $ts = strtotime($r['date']);
                $an = 'exam_analysis.php?session_name=' . urlencode($r['session']); ?>
                <div class="card-x <?= $r['state'] ?>" data-state="<?= $r['state'] ?>" data-cert="<?= $r['cert_ok'] ? 1 : 0 ?>" data-name="<?= $e(mb_strtolower($r['exam'])) ?>" data-ts="<?= $ts ?>" data-pct="<?= $r['pct'] ?? -1 ?>">
                    <div class="main">
                        <h3><?= $e($r['exam']) ?></h3>
                        <div class="meta">
                            <span><i class="bi bi-calendar3"></i> <?= $e(date('d M Y, g:i a', $ts)) ?></span>
                            <span><i class="bi bi-hash"></i> <?= $e($r['session']) ?></span>
                            <?php if ($r['dur']): ?><span><i class="bi bi-clock"></i> <?= $r['dur'] ?> min</span><?php endif; ?>
                        </div>
                        <div class="mt-2">
                            <?php if ($r['state'] === 'open'): ?><span class="pill open"><?= $r['status'] === 'pending' ? 'Waiting for the access code' : 'Not finished' ?></span>
                            <?php elseif ($r['state'] === 'feedback'): ?><span class="pill feedback"><i class="bi bi-lock"></i> Result after feedback</span>
                            <?php else: ?><span class="pill done">Completed</span><?php endif; ?>
                            <?php if ($r['cert']): ?><span class="pill cert">Certification</span><?php endif; ?>
                            <?php if ($r['rating']): ?><span class="stars ms-1" title="Your rating"><?= str_repeat('★', $r['rating']) ?></span><?php endif; ?>
                        </div>
                    </div>

                    <div class="score">
                        <?php if ($r['pct'] !== null): ?>
                            <div class="big"><?= $num($r['pct']) ?>% <small><?= $num($r['score']) ?> / <?= $r['total'] ?></small></div>
                            <div class="track" title="<?= $r['mastery'] !== null ? 'Pass mark ' . $num($r['mastery']) . '%' : '' ?>">
                                <i class="<?= $r['passed'] === null ? '' : ($r['passed'] ? 'pass' : 'fail') ?>" style="width:<?= min(100, $r['pct']) ?>%"></i>
                                <?php if ($r['mastery'] !== null): ?><span class="mark" style="left:<?= min(100, $r['mastery']) ?>%"></span><?php endif; ?>
                            </div>
                            <small class="s"><?= $r['mastery'] === null ? 'Score' : ($r['passed'] ? 'Passed · pass mark ' : 'Not passed · pass mark ') . $num($r['mastery']) . '%' ?></small>
                        <?php elseif ($r['state'] === 'feedback'): ?>
                            <div class="muted small"><i class="bi bi-lock"></i> Your score is ready. Give feedback to see it.</div>
                        <?php else: ?>
                            <div class="muted small">No score yet</div>
                        <?php endif; ?>
                    </div>

                    <div class="acts">
                        <?php if ($r['state'] === 'open'): ?>
                            <a class="b primary" href="exam.php?exam_id=<?= urlencode($r['exam_id']) ?>&session_name=<?= urlencode($r['session']) ?>"><i class="bi bi-play-fill"></i> Continue exam</a>
                        <?php elseif ($r['state'] === 'feedback'): ?>
                            <a class="b warn" href="<?= $an ?>#feedback"><i class="bi bi-star"></i> Give feedback and see result</a>
                        <?php else: ?>
                            <a class="b primary" href="<?= $an ?>"><i class="bi bi-bar-chart-line"></i> Analysis</a>
                            <?php if ($r['cert_ok']): ?><a class="b green" href="certificate.php?session_name=<?= urlencode($r['session']) ?>" target="_blank"><i class="bi bi-award"></i> Certificate</a><?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="empty" id="none" hidden><i class="bi bi-search"></i>No exams match.</div>
        </div>
    </main>

    <?php include 'footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            const list = document.getElementById('list'), chips = document.getElementById('chips');
            if (!chips) return;
            const cards = [...list.querySelectorAll('.card-x')];
            let f = '';
            function draw() {
                const q = document.getElementById('q').value.trim().toLowerCase();
                const sort = document.getElementById('sort').value;
                cards.sort((a, b) => sort === 'old' ? a.dataset.ts - b.dataset.ts : sort === 'best' ? b.dataset.pct - a.dataset.pct : b.dataset.ts - a.dataset.ts)
                    .forEach(c => list.insertBefore(c, document.getElementById('none')));
                let n = 0;
                cards.forEach(c => {
                    const ok = (!q || c.dataset.name.includes(q)) && (!f || (f === 'cert' ? c.dataset.cert === '1' : c.dataset.state === f));
                    c.hidden = !ok;
                    n += ok;
                });
                document.getElementById('none').hidden = n > 0;
            }
            chips.addEventListener('click', e => {
                const b = e.target.closest('[data-f]');
                if (!b) return;
                f = b.dataset.f;
                chips.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b));
                draw();
            });
            document.getElementById('q').addEventListener('input', draw);
            document.getElementById('sort').addEventListener('change', draw);
            const jump = document.querySelector('[data-jump]');
            if (jump) jump.addEventListener('click', () => { const b = chips.querySelector(`[data-f="${jump.dataset.jump}"]`); if (b) b.click(); list.scrollIntoView({ behavior: 'smooth' }); });
        })();
    </script>
</body>

</html>
