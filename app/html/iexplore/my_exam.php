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
           s.id AS session_name, s.status AS session_status, s.session_start,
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
$st = ['taken' => 0, 'done' => 0, 'sum' => 0, 'best' => null, 'best_exam' => '', 'certs' => 0, 'feedback' => 0, 'open' => 0, 'expired' => 0];
while ($r = pg_fetch_assoc($result)) {
    $submitted = $r['session_status'] === 'submitted';
    $total = (int) $r['answers'] ?: (int) $r['total_questions'];
    $locked = $fbReady && $submitted && !$r['fb_rating'];          // result waits for feedback
    $pct = ($submitted && !$locked && $total) ? round((float) $r['score'] * 100 / $total, 1) : null;
    $mastery = ($r['mastery_score'] !== null && $r['mastery_score'] !== '') ? (float) $r['mastery_score'] : null;
    $isCert = $r['is_certification_course'] === 't';
    $certOk = !$locked && certIsEligible($r['session_status'], $r['is_certification_course'], $r['mastery_score'], $r['score'], $r['total_questions']);
    $state = !$submitted ? 'open' : ($locked ? 'feedback' : 'done');
    // started, but the exam's time ran out without a submit (browser closed): the same clock as exam.php
    $endsAt = ($r['session_start'] && (int) $r['total_duration'] > 0) ? strtotime($r['session_start']) + (int) $r['total_duration'] * 60 : null;
    if ($state === 'open' && $r['session_status'] === 'active' && $endsAt !== null && $endsAt < time()) $state = 'expired';
    $rows[] = [
        'session' => $r['session_name'], 'exam_id' => $r['exam_id'], 'exam' => $r['exam_name'],
        'date' => $r['created_at'], 'status' => $r['session_status'], 'state' => $state,
        'score' => $r['score'], 'total' => $total, 'pct' => $pct, 'mastery' => $mastery,
        'passed' => ($pct !== null && $mastery !== null) ? $pct >= $mastery : null,
        'cert' => $isCert, 'cert_ok' => $certOk, 'rating' => (int) $r['fb_rating'], 'dur' => (int) $r['total_duration'],
    ];
    $st['taken']++;
    if ($state === 'open') $st['open']++;
    if ($state === 'expired') $st['expired']++;
    if ($state === 'feedback') $st['feedback']++;
    if ($pct !== null) {
        $st['done']++;
        $st['sum'] += $pct;
        if ($st['best'] === null || $pct > $st['best']) { $st['best'] = $pct; $st['best_exam'] = $r['exam_name']; }
    }
    if ($certOk) $st['certs']++;
}
// one card per exam: its attempts (newest first), best score and the latest result
$groups = [];
foreach ($rows as $r) {
    $g = &$groups[$r['exam_id']];
    if (!$g) $g = ['exam' => $r['exam'], 'exam_id' => $r['exam_id'], 'cert' => $r['cert'], 'dur' => $r['dur'], 'attempts' => [], 'best' => null, 'best_row' => null,
                   'passed' => false, 'cert_row' => null, 'latest' => null, 'last_ts' => 0];
    $g['attempts'][] = $r;
    $g['last_ts'] = max($g['last_ts'], strtotime($r['date']));
    if ($r['pct'] !== null && ($g['best'] === null || $r['pct'] > $g['best'])) { $g['best'] = $r['pct']; $g['best_row'] = $r; }
    if ($r['passed']) $g['passed'] = true;
    if ($r['cert_ok'] && !$g['cert_row']) $g['cert_row'] = $r;
    if (!$g['latest'] && in_array($r['state'], ['done', 'feedback'], true)) $g['latest'] = $r;   // newest attempt with a result
    unset($g);
}
// what the candidate has to do first: results waiting for feedback, exams that can still be continued
$todo = array_values(array_filter($rows, fn($r) => in_array($r['state'], ['feedback', 'open'], true)));
usort($todo, fn($a, $b) => [$a['state'] !== 'feedback', -strtotime($a['date'])] <=> [$b['state'] !== 'feedback', -strtotime($b['date'])]);
$nPassed = count(array_filter($groups, fn($g) => $g['passed']));
$nCertG = count(array_filter($groups, fn($g) => $g['cert_row']));
$avg = $st['done'] ? round($st['sum'] / $st['done']) : null;
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$num = fn($n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
$examUrl = fn($r) => 'exam.php?exam_id=' . urlencode($r['exam_id']) . '&session_name=' . urlencode($r['session']);
$anUrl = fn($r) => 'exam_analysis.php?session_name=' . urlencode($r['session']);
$certUrl = fn($r) => 'certificate.php?session_name=' . urlencode($r['session']);
$pill = function ($r) use ($num) {
    switch ($r['state']) {
        case 'open': return '<span class="pill open">' . ($r['status'] === 'pending' ? 'Waiting for access code' : 'Not finished') . '</span>';
        case 'expired': return '<span class="pill over">Time over</span>';
        case 'feedback': return '<span class="pill feedback"><i class="bi bi-lock"></i> Result after feedback</span>';
        default: return $r['passed'] === null ? '<span class="pill done">Completed</span>' : ($r['passed'] ? '<span class="pill done">Passed</span>' : '<span class="pill fail">Not passed</span>');
    }
};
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
        .me h2 { font-size: .95rem; font-weight: 700; margin: 22px 0 8px; color: var(--ink); }
        .me .muted { color: var(--sub); }
        .me .sum { display: flex; flex-wrap: wrap; gap: 4px 18px; background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 10px 16px; margin: 16px 0 4px; font-size: .88rem; color: var(--sub); }
        .me .sum b { color: var(--ink); font-size: .98rem; }
        .me .att { background: #fff; border: 1px solid #f3dcb4; border-radius: 12px; overflow: hidden; }
        .me .att-row { display: flex; gap: 12px; align-items: center; padding: 10px 14px; border-top: 1px solid #f6e7cc; flex-wrap: wrap; }
        .me .att-row:first-child { border-top: 0; }
        .me .att-row .nm { flex: 1 1 220px; min-width: 0; font-weight: 600; }
        .me .att-row .nm small { display: block; font-weight: 400; color: var(--sub); font-size: .78rem; }
        .me .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 22px 0 10px; }
        .me .bar h2 { margin: 0 8px 0 0; }
        .me .bar .search { flex: 1 1 220px; max-width: 340px; }
        .me .chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .me .chips button { border: 1px solid var(--line); background: #fff; border-radius: 20px; padding: 4px 12px; font-size: .84rem; }
        .me .chips button.on { background: var(--brand-soft); border-color: #c9d8fb; color: #1d4ab0; font-weight: 600; }
        .me .ex { background: #fff; border: 1px solid var(--line); border-radius: 14px; margin-bottom: 10px; }
        .me .ex-top { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; padding: 14px 18px; }
        .me .ex-top .main { flex: 1 1 280px; min-width: 0; }
        .me .ex h3 { font-size: 1rem; font-weight: 700; margin: 0 0 2px; }
        .me .ex .meta { font-size: .8rem; color: var(--sub); }
        .me .ex .best { flex: 0 0 170px; }
        .me .ex .best .big { font-size: 1.2rem; font-weight: 700; } .me .ex .best .big small { font-size: .78rem; color: var(--sub); font-weight: 600; }
        .me .track { position: relative; height: 6px; border-radius: 3px; background: #edf0f5; margin: 4px 0 0; }
        .me .track i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 3px; background: var(--brand); }
        .me .track i.pass { background: var(--ok); } .me .track i.fail { background: #e08a2e; }
        .me .track .mark { position: absolute; top: -3px; bottom: -3px; width: 2px; background: #6b7280; }
        .me .acts { display: flex; flex-wrap: wrap; gap: 6px; flex: 0 0 auto; }
        .me .pill { display: inline-block; border-radius: 20px; padding: 2px 9px; font-size: .72rem; font-weight: 600; white-space: nowrap; }
        .me .pill.done { background: var(--ok-soft); color: var(--ok); }
        .me .pill.fail { background: #fdf0e3; color: #b45f12; }
        .me .pill.open { background: var(--brand-soft); color: var(--brand); }
        .me .pill.feedback { background: var(--warn-soft); color: var(--warn); }
        .me .pill.cert { background: #f1ecff; color: #6a4bd1; }
        .me .pill.over { background: #f1f3f6; color: #6b7280; }
        .me .b { border: 1px solid var(--line); background: #fff; border-radius: 10px; padding: 6px 12px; font-weight: 600; font-size: .84rem; color: var(--ink); text-decoration: none; display: inline-flex; gap: 6px; align-items: center; white-space: nowrap; }
        .me .b:hover { background: #f5f7fb; color: var(--ink); }
        .me .b.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
        .me .b.warn { background: #f0a92e; border-color: #f0a92e; color: #3b2500; }
        .me .b.green { background: var(--ok); border-color: var(--ok); color: #fff; }
        .me .hist summary { list-style: none; cursor: pointer; padding: 8px 18px; border-top: 1px solid var(--line); font-size: .82rem; color: var(--sub); }
        .me .hist summary::-webkit-details-marker { display: none; }
        .me .hist summary i { display: inline-block; transition: transform .15s; }
        .me .hist[open] summary i { transform: rotate(90deg); }
        .me .hist table { width: 100%; font-size: .82rem; }
        .me .hist th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; padding: 6px 18px; background: #fafbfc; }
        .me .hist td { padding: 7px 18px; border-top: 1px solid #f0f2f6; vertical-align: middle; }
        .me .hist td.num, .me .hist th.num { text-align: right; }
        .me .lnk { color: var(--brand); text-decoration: none; margin-left: 10px; white-space: nowrap; } .me .lnk:first-child { margin-left: 0; }
        .me .lnk:hover { text-decoration: underline; }
        .me .stars { color: #f5a623; font-size: .78rem; letter-spacing: 1px; }
        .me .empty { text-align: center; padding: 50px 10px; color: var(--sub); background: #fff; border: 1px dashed var(--line); border-radius: 14px; }
        .me .empty i { font-size: 2.2rem; display: block; color: #c3cfe2; margin-bottom: 6px; }
        @media (max-width: 575px) { .me .ex .best { flex: 1 1 100%; } .me .acts { width: 100%; } .me .acts .b { flex: 1; justify-content: center; } .me .hist .hide-sm { display: none; } }
    </style>
</head>

<body>
    <?php include 'header.php'; ?>
    <main class="container py-4 me">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2">
            <div>
                <h1>My Exams</h1>
                <div class="muted">Your exams, scores, analysis and certificates.</div>
            </div>
            <a href="home.php" class="b primary"><i class="bi bi-plus-lg"></i> Take an exam</a>
        </div>

        <?php if (!$rows): ?>
            <div class="empty mt-4"><i class="bi bi-journal-plus"></i>You have not taken any exams yet.<div class="mt-3"><a href="home.php" class="b primary">Find an exam</a></div></div>
        <?php else: ?>
            <div class="sum">
                <span><b><?= count($groups) ?></b> exam<?= count($groups) === 1 ? '' : 's' ?></span>
                <span><b><?= count($rows) ?></b> attempt<?= count($rows) === 1 ? '' : 's' ?></span>
                <span>average <b><?= $avg !== null ? $avg . '%' : '–' ?></b></span>
                <span>best <b><?= $st['best'] !== null ? $num($st['best']) . '%' : '–' ?></b><?= $st['best_exam'] ? ' (' . $e($st['best_exam']) . ')' : '' ?></span>
                <span><b><?= $st['certs'] ?></b> certificate<?= $st['certs'] === 1 ? '' : 's' ?></span>
            </div>

            <?php if ($todo): ?>
                <h2><i class="bi bi-bell text-warning"></i> Needs your attention</h2>
                <div class="att">
                    <?php foreach ($todo as $r): ?>
                        <div class="att-row">
                            <div class="nm"><?= $e($r['exam']) ?><small><?= $e(date('d M Y, g:i a', strtotime($r['date']))) ?> · #<?= $e($r['session']) ?><?= $r['dur'] ? ' · ' . $r['dur'] . ' min' : '' ?></small></div>
                            <?= $pill($r) ?>
                            <?php if ($r['state'] === 'feedback'): ?><a class="b warn" href="<?= $anUrl($r) ?>#feedback"><i class="bi bi-star"></i> Give feedback and see result</a>
                            <?php else: ?><a class="b primary" href="<?= $examUrl($r) ?>"><i class="bi bi-play-fill"></i> Continue</a><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="bar">
                <h2>My exams</h2>
                <input type="search" class="form-control form-control-sm search" id="q" placeholder="Search by exam name">
                <div class="chips" id="chips">
                    <button type="button" class="on" data-f="">All <b><?= count($groups) ?></b></button>
                    <?php if ($nPassed): ?><button type="button" data-f="passed">Passed <b><?= $nPassed ?></b></button><?php endif; ?>
                    <?php if ($nCertG): ?><button type="button" data-f="cert">Certificates <b><?= $nCertG ?></b></button><?php endif; ?>
                </div>
                <select class="form-select form-select-sm ms-auto" id="sort" style="width:auto">
                    <option value="new">Recently attempted</option>
                    <option value="old">Oldest first</option>
                    <option value="best">Best score</option>
                    <option value="name">Name</option>
                </select>
            </div>

            <div id="list">
                <?php foreach ($groups as $g):
                    $n = count($g['attempts']); $lt = $g['latest']; $bt = $g['best_row']; ?>
                    <div class="ex" data-name="<?= $e(mb_strtolower($g['exam'])) ?>" data-ts="<?= $g['last_ts'] ?>" data-best="<?= $g['best'] ?? -1 ?>" data-passed="<?= $g['passed'] ? 1 : 0 ?>" data-cert="<?= $g['cert_row'] ? 1 : 0 ?>">
                        <div class="ex-top">
                            <div class="main">
                                <h3><?= $e($g['exam']) ?> <?php if ($g['cert']): ?><span class="pill cert">Certification</span><?php endif; ?></h3>
                                <div class="meta"><?= $n ?> attempt<?= $n === 1 ? '' : 's' ?> · last on <?= $e(date('d M Y', $g['last_ts'])) ?><?= $g['dur'] ? ' · ' . $g['dur'] . ' min' : '' ?></div>
                                <div class="meta mt-1">
                                    <?php if ($lt): ?>Latest result: <?= $e(date('d M Y', strtotime($lt['date']))) ?><?= $lt['pct'] !== null ? ' · ' . $num($lt['pct']) . '%' : '' ?> <?= $pill($lt) ?><?php if ($lt['rating']): ?> <span class="stars" title="Your rating"><?= str_repeat('★', $lt['rating']) ?></span><?php endif; ?>
                                    <?php else: ?>No result yet<?php endif; ?>
                                </div>
                            </div>
                            <div class="best">
                                <?php if ($g['best'] !== null): ?>
                                    <div class="big"><?= $num($g['best']) ?>% <small>best · <?= $num($bt['score']) ?>/<?= $bt['total'] ?></small></div>
                                    <div class="track" title="<?= $bt['mastery'] !== null ? 'Pass mark ' . $num($bt['mastery']) . '%' : '' ?>">
                                        <i class="<?= $bt['passed'] === null ? '' : ($bt['passed'] ? 'pass' : 'fail') ?>" style="width:<?= min(100, $g['best']) ?>%"></i>
                                        <?php if ($bt['mastery'] !== null): ?><span class="mark" style="left:<?= min(100, $bt['mastery']) ?>%"></span><?php endif; ?>
                                    </div>
                                <?php else: ?><div class="muted small">No score yet</div><?php endif; ?>
                            </div>
                            <div class="acts">
                                <?php if ($lt && $lt['state'] === 'done'): ?><a class="b primary" href="<?= $anUrl($lt) ?>"><i class="bi bi-bar-chart-line"></i> Analysis</a><?php endif; ?>
                                <?php if ($g['cert_row']): ?><a class="b green" href="<?= $certUrl($g['cert_row']) ?>" target="_blank"><i class="bi bi-award"></i> Certificate</a><?php endif; ?>
                            </div>
                        </div>
                        <details class="hist">
                            <summary><i class="bi bi-chevron-right"></i> All attempts (<?= $n ?>)</summary>
                            <div class="table-responsive">
                                <table>
                                    <thead><tr><th>Date</th><th class="hide-sm">Attempt</th><th class="num">Score</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($g['attempts'] as $r): ?>
                                            <tr>
                                                <td><?= $e(date('d M Y, g:i a', strtotime($r['date']))) ?></td>
                                                <td class="hide-sm muted">#<?= $e($r['session']) ?></td>
                                                <td class="num"><?= $r['pct'] !== null ? $num($r['pct']) . '% <span class="muted">(' . $num($r['score']) . '/' . $r['total'] . ')</span>' : '<span class="muted">–</span>' ?></td>
                                                <td><?= $pill($r) ?></td>
                                                <td class="text-end">
                                                    <?php if ($r['state'] === 'done'): ?><a class="lnk" href="<?= $anUrl($r) ?>">Analysis</a><?php if ($r['cert_ok']): ?><a class="lnk" href="<?= $certUrl($r) ?>" target="_blank">Certificate</a><?php endif; ?>
                                                    <?php elseif ($r['state'] === 'feedback'): ?><a class="lnk" href="<?= $anUrl($r) ?>#feedback">Give feedback</a>
                                                    <?php elseif ($r['state'] === 'open'): ?><a class="lnk" href="<?= $examUrl($r) ?>">Continue</a>
                                                    <?php else: ?><a class="lnk" href="<?= $examUrl($r) ?>" title="Submits the answers already saved and shows the score">Submit saved answers</a><?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </div>
                <?php endforeach; ?>
                <div class="empty" id="none" hidden><i class="bi bi-search"></i>No exams match.</div>
            </div>
        <?php endif; ?>
    </main>

    <?php include 'footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            const list = document.getElementById('list'), chips = document.getElementById('chips');
            if (!list) return;
            const cards = [...list.querySelectorAll('.ex')];
            let f = '';
            function draw() {
                const q = document.getElementById('q').value.trim().toLowerCase(), sort = document.getElementById('sort').value;
                cards.sort((a, b) => sort === 'old' ? a.dataset.ts - b.dataset.ts : sort === 'best' ? b.dataset.best - a.dataset.best
                        : sort === 'name' ? a.dataset.name.localeCompare(b.dataset.name) : b.dataset.ts - a.dataset.ts)
                    .forEach(c => list.insertBefore(c, document.getElementById('none')));
                let n = 0;
                cards.forEach(c => { const ok = (!q || c.dataset.name.includes(q)) && (!f || c.dataset[f] === '1'); c.hidden = !ok; n += ok; });
                document.getElementById('none').hidden = n > 0;
            }
            chips.addEventListener('click', e => {
                const b = e.target.closest('[data-f]'); if (!b) return;
                f = b.dataset.f; chips.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); draw();
            });
            document.getElementById('q').addEventListener('input', draw);
            document.getElementById('sort').addEventListener('change', draw);
            draw();
        })();
    </script>
</body>

</html>
