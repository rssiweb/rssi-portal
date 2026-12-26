<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Examination home: the exam calendar, the person's own exam work for this academic year
 * (marks still to enter for exams they set, holistic cards still to prepare), the exam tools
 * they are allowed to open, and the guides for invigilators and examiners.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
// Same access rules as the menu and the page itself (Access Panel). Loaded here because the header,
// which normally loads it, comes later in the page. If it cannot be loaded, links are hidden.
require_once __DIR__ . '/config/menu_config.php';
$can = fn(string $page) => class_exists('MenuConfig') && MenuConfig::canAccessPage($page);

/* ---------- Academic year and exam calendar (April to March) ---------- */
$today = new DateTimeImmutable('today');
$m = (int) $today->format('n');
$ayStart = $m >= 4 ? (int) $today->format('Y') : (int) $today->format('Y') - 1;
$ayLabel = $ayStart . '-' . ($ayStart + 1);

// Each exam with the month it is held in
$calendar = [
    ['type' => 'First Term', 'name' => 'First Term Exam', 'month' => 7, 'year' => $ayStart, 'marks' => 50],
    ['type' => 'Half Yearly', 'name' => 'Half Yearly Exam', 'month' => 11, 'year' => $ayStart, 'marks' => 50],
    ['type' => 'Annual', 'name' => 'Annual Exam', 'month' => 3, 'year' => $ayStart + 1, 'marks' => 100],
];
$nowKey = (int) $today->format('Y') * 12 + $m;
$next = null;
foreach ($calendar as &$c) {
    $key = $c['year'] * 12 + $c['month'];
    $c['state'] = $key < $nowKey ? 'done' : ($key === $nowKey ? 'now' : 'later');
    $c['label'] = date('F Y', mktime(0, 0, 0, $c['month'], 1, $c['year']));
    if ($c['state'] !== 'done' && $next === null) {
        $next = &$c;
        $c['state'] = $c['state'] === 'now' ? 'now' : 'next';
    }
}
unset($c);
$nextIn = '';
if ($next) {
    $months = $next['year'] * 12 + $next['month'] - $nowKey;
    $nextIn = $months === 0 ? 'This month' : ($months === 1 ? 'Next month' : "In $months months");
}

/* ---------- Your exam work this year ---------- */
$myExams = [];
$r = @pg_query_params($con, "
    SELECT e.exam_id, e.exam_type, e.subject, e.exam_mode, e.exam_date_written, e.exam_date_viva,
           (e.teacher_id_written = $1) AS i_write, (e.teacher_id_viva = $1) AS i_viva,
           COUNT(d.student_id) AS students,
           COUNT(d.student_id) FILTER (WHERE e.teacher_id_written = $1 AND COALESCE(e.full_marks_written, 0) > 0 AND d.written_marks IS NULL)
         + COUNT(d.student_id) FILTER (WHERE e.teacher_id_viva = $1 AND COALESCE(e.full_marks_viva, 0) > 0 AND d.viva_marks IS NULL) AS pending,
           string_agg(DISTINCT d.class, ', ') AS classes
    FROM exams e
    LEFT JOIN exam_marks_data d ON d.exam_id = e.exam_id
    WHERE (e.teacher_id_written = $1 OR e.teacher_id_viva = $1) AND e.academic_year LIKE $2
    GROUP BY e.exam_id, e.exam_type, e.subject, e.exam_mode, e.exam_date_written, e.exam_date_viva, e.teacher_id_written, e.teacher_id_viva
    ORDER BY pending DESC, COALESCE(e.exam_date_written, e.exam_date_viva) NULLS LAST, e.subject", [$associatenumber, $ayStart . '%']);
foreach (($r ? pg_fetch_all($r) : []) ?: [] as $x) {
    $dates = array_filter([$x['exam_date_written'], $x['exam_date_viva']]);
    $x['date'] = $dates ? min($dates) : null;
    $myExams[] = $x;
}
$pendingMarks = array_sum(array_map(fn($x) => (int) $x['pending'], $myExams));
$examsWithPending = count(array_filter($myExams, fn($x) => (int) $x['pending'] > 0));
$upcoming = array_values(array_filter($myExams, fn($x) => $x['date'] && $x['date'] >= $today->format('Y-m-d')));
usort($upcoming, fn($a, $b) => strcmp($a['date'], $b['date']));

$cards = ['open' => 0, 'done' => 0];
$r = @pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE status <> 'Submitted') AS open, COUNT(*) FILTER (WHERE status = 'Submitted') AS done
                             FROM holistic_cards WHERE teacher_id = $1 AND academic_year LIKE $2", [$associatenumber, $ayStart . '%']);
if ($r && ($row = pg_fetch_assoc($r))) $cards = ['open' => (int) $row['open'], 'done' => (int) $row['done']];
$hasWork = $myExams || $cards['open'] || $cards['done'];

/* ---------- Quick links: things not on exam-management.php, each checked against the access rules ---------- */
$links = [
    ['question.php', 'bi-file-earmark-text', 'Question papers', false],
    ['print-result.php', 'bi-file-earmark-person', 'Generate report card', true],
    ['print-result-v2.php', 'bi-journal-richtext', 'Holistic Progress Card (HPC)', true],
    ['print-holistic.php', 'bi-printer', 'Print holistic report', true],
    ['https://www.rssi.in/result-portal', 'bi-box-arrow-up-right', 'Result portal', true],
];
$links = array_values(array_filter($links, fn($t) => str_starts_with($t[0], 'http') || $can($t[0])));
$canManage = $can('exam-management.php');

// Read before exam day: one guide per role for each exam mode
$guides = [
    ['Offline exam', 'bi-pencil-square', 'Paper exam at the centre', [
        ['Invigilator guidelines', 'For staff on duty in the exam room', 'bi-person-badge', 'https://drive.google.com/file/d/1q-7GP-0qV50Dw6BJyg9YVt4adrIYWxm3/view'],
        ['Examiner user guide', 'For teachers who set and check the papers', 'bi-journal-check', 'https://drive.google.com/file/d/11NrSzM4EJvoVA16eQ73qtzpANZEl80iA/view'],
    ]],
    ['Online exam', 'bi-laptop', 'Exam taken on a device', [
        ['Invigilator guidelines', 'For staff watching over the online exam', 'bi-person-badge', 'https://drive.google.com/file/d/1Dr3SOmKUPe7gjaQg_V1Y7VAwufrOWJdj/view'],
        ['Examiner user guide', 'For teachers who set and check the papers', 'bi-journal-check', 'https://drive.google.com/file/d/13cH8Rd4aPYHPe0ltzQzQDNFAH1GRTruY/view'],
    ]],
];
$fmtDate = fn($d) => $d ? date('d M', strtotime($d)) : '';
?>
<!DOCTYPE html>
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
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .ex-h { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 600; margin: 0 0 10px; }
        .ex-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius, 14px); padding: 18px 20px; margin-bottom: 18px; }

        /* calendar */
        .ex-cal { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; position: relative; }
        .ex-term { border: 1px solid var(--rm-line); border-radius: 12px; padding: 14px 16px; position: relative; background: #fff; }
        .ex-term .t { font-weight: 600; }
        .ex-term .m { color: var(--rm-sub); font-size: .86rem; margin-top: 2px; }
        .ex-term .mk { display: flex; align-items: baseline; gap: 4px; margin-top: 10px; }
        .ex-term .mk b { font-size: 1.4rem; font-weight: 600; }
        .ex-term .mk span { color: var(--rm-sub); font-size: .8rem; }
        .ex-term .st { display: inline-block; font-size: .7rem; font-weight: 600; border-radius: 999px; padding: 1px 9px; margin-bottom: 6px; }
        .ex-term.done { background: #fafbfc; }
        .ex-term.done .t, .ex-term.done .mk b { color: #8a94a6; }
        .ex-term.done .st { background: #eef1f5; color: #6b7280; }
        .ex-term.next, .ex-term.now { border-color: #c9d8f6; background: #f7f9ff; box-shadow: 0 0 0 1px #c9d8f6 inset; }
        .ex-term.next .st { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ex-term.now .st { background: #fff3e6; color: #b8620c; }
        .ex-term.later .st { background: #f3f5f8; color: var(--rm-sub); }
        .ex-note { font-size: .86rem; color: var(--rm-sub); margin: 12px 0 0; }
        .ex-hero { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin-bottom: 14px; }
        .ex-hero .ic { width: 44px; height: 44px; border-radius: 12px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-size: 1.25rem; }
        .ex-hero .k { font-size: .8rem; color: var(--rm-sub); }
        .ex-hero .v { font-size: 1.15rem; font-weight: 600; }
        .ex-hero .ay { margin-left: auto; font-size: .82rem; color: var(--rm-sub); border: 1px solid var(--rm-line); border-radius: 999px; padding: 3px 12px; }

        /* my work */
        .ex-work { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 14px; }
        .ex-w { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; display: block; color: inherit; text-decoration: none; }
        a.ex-w:hover { border-color: #c9d8f6; background: #f9fbff; }
        .ex-w .k { font-size: .8rem; color: var(--rm-sub); }
        .ex-w .v { font-size: 1.35rem; font-weight: 600; }
        .ex-w .n { font-size: .8rem; color: var(--rm-sub); }
        .ex-w.warn .v { color: #b8620c; }
        .ex-w.ok .v { color: #2f7a52; }
        .ex-list { border: 1px solid var(--rm-line); border-radius: 12px; overflow: hidden; }
        .ex-row { display: flex; align-items: center; gap: 12px; padding: 10px 14px; flex-wrap: wrap; }
        .ex-row + .ex-row { border-top: 1px solid var(--rm-line); }
        .ex-row .d { width: 52px; text-align: center; flex: none; }
        .ex-row .d b { display: block; font-size: 1.05rem; line-height: 1.1; }
        .ex-row .d span { font-size: .7rem; text-transform: uppercase; color: var(--rm-sub); }
        .ex-row .what { flex: 1 1 200px; min-width: 0; }
        .ex-row .what .s { font-size: .8rem; color: var(--rm-sub); }
        .ex-prog { width: 120px; }
        .ex-prog .bar { height: 5px; border-radius: 99px; background: #eef1f5; overflow: hidden; }
        .ex-prog .bar i { display: block; height: 100%; background: #8fcaa8; }
        .ex-prog .s { font-size: .74rem; color: var(--rm-sub); margin-top: 3px; }

        /* guides: the main part of the page */
        .ex-guide-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius, 14px); padding: 20px; margin-bottom: 18px; }
        .ex-guide-top { display: flex; align-items: center; gap: 14px; margin-bottom: 16px; }
        .ex-guide-top .ic { width: 46px; height: 46px; border-radius: 12px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-size: 1.3rem; }
        .ex-guide-top h2 { font-size: 1.15rem; font-weight: 600; margin: 0; }
        .ex-guide-top p { margin: 2px 0 0; color: var(--rm-sub); font-size: .88rem; }
        .ex-modes { display: grid; grid-template-columns: 1fr; gap: 12px; }
        .ex-docs { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .ex-mode { border: 1px solid var(--rm-line); border-radius: 12px; padding: 14px; background: #fbfcfe; }
        .ex-mode-h { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
        .ex-mode-h i { color: var(--rm-brand); }
        .ex-mode-h b { font-size: .95rem; }
        .ex-mode-h span { color: var(--rm-sub); font-size: .8rem; margin-left: auto; }
        .ex-doc { display: flex; align-items: center; gap: 12px; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 12px; text-decoration: none; color: inherit; transition: border-color .15s, box-shadow .15s; }
        
        .ex-doc:hover { border-color: #c9d8f6; box-shadow: 0 2px 10px rgba(40, 70, 140, .06); color: inherit; }
        .ex-doc .di { width: 38px; height: 38px; border-radius: 10px; background: #f3f6fb; color: var(--rm-brand); display: flex; align-items: center; justify-content: center; flex: none; font-size: 1.1rem; }
        .ex-doc b { display: block; font-weight: 600; font-size: .92rem; }
        .ex-doc small { color: var(--rm-sub); font-size: .8rem; }
        .ex-doc .go { margin-left: auto; color: #b3bac6; font-size: .85rem; }
        .ex-doc:hover .go { color: var(--rm-brand); }
        /* quick links (sidebar) */
        .ex-side { position: sticky; top: 80px; }
        .ex-sl { display: flex; align-items: center; gap: 12px; padding: 10px 4px; text-decoration: none; color: var(--rm-ink); border-radius: 10px; }
        .ex-sl + .ex-sl { border-top: 1px solid var(--rm-line); border-radius: 0; }
        .ex-sl:hover { color: var(--rm-brand); }
        .ex-sl > i:first-child { width: 34px; height: 34px; border-radius: 10px; background: #f3f6fb; color: var(--rm-brand); display: flex; align-items: center; justify-content: center; flex: none; }
        .ex-sl b { display: block; font-weight: 600; font-size: .9rem; }
        .ex-sl small { display: block; color: var(--rm-sub); font-size: .78rem; line-height: 1.3; }
        .ex-sl .ar { margin-left: auto; color: #b3bac6; font-size: .8rem; }
        .ex-sl.main { background: var(--rm-brand-soft); padding: 12px; margin-bottom: 4px; }
        .ex-sl.main > i:first-child { background: #fff; }
        .ex-sl.main + .ex-sl { border-top: 0; }
        .ex-links { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ex-link { display: inline-flex; align-items: center; gap: 7px; border: 1px solid var(--rm-line); border-radius: 999px; padding: 6px 14px; font-size: .86rem; text-decoration: none; color: var(--rm-ink); background: #fff; }
        .ex-link:hover { border-color: #c9d8f6; background: #f9fbff; color: var(--rm-ink); }
        .ex-link i { color: var(--rm-brand); }
        .ex-link.main { background: var(--rm-brand-soft); border-color: #cfdcf8; color: var(--rm-brand); font-weight: 600; }

        @media (max-width: 767px) {
            .ex-cal, .ex-work, .ex-modes, .ex-docs { grid-template-columns: 1fr; }
            .ex-side { position: static; }
            .ex-hero .ay { margin-left: 0; }
        }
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
            <div class="row g-3">
                <div class="col-lg-8">
                <!-- Exam calendar -->
                <div class="ex-card">
                    <div class="ex-hero">
                        <div class="ex-h m-0">Exam calendar<?= $next ? ' · next in ' . $h(strtolower($nextIn) === 'this month' ? 'this month' : strtolower(str_replace('In ', '', $nextIn))) : '' ?></div>
                        <span class="ay">Academic year <?= $h($ayStart . '–' . substr((string) ($ayStart + 1), 2)) ?></span>
                    </div>
                    <div class="ex-cal">
                        <?php foreach ($calendar as $c): ?>
                            <div class="ex-term <?= $c['state'] ?>">
                                <span class="st"><?= ['done' => 'Done', 'now' => 'This month', 'next' => 'Next', 'later' => 'Later'][$c['state']] ?></span>
                                <div class="t"><?= $h($c['name']) ?></div>
                                <div class="m"><i class="bi bi-calendar3"></i> <?= $h($c['label']) ?></div>
                                <div class="mk"><b><?= (int) $c['marks'] ?></b><span>max. marks</span></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="ex-note"><i class="bi bi-info-circle"></i> Written tests are descriptive, following the Board/School exam pattern. The subject teacher sets the question paper.</p>
                </div>

                <!-- Guides: read before exam day -->
                <div class="ex-guide-card">
                    <div class="ex-guide-top">
                        <div class="ic"><i class="bi bi-book"></i></div>
                        <div>
                            <h2>Exam guides</h2>
                            <p>Read the guide for your role before exam day<?= $next ? ' — next up: ' . $h($next['name']) . ', ' . $h($next['label']) : '' ?>.</p>
                        </div>
                    </div>
                    <div class="ex-modes">
                        <?php foreach ($guides as [$mode, $icon, $modeSub, $docs]): ?>
                            <div class="ex-mode">
                                <div class="ex-mode-h"><i class="bi <?= $icon ?>"></i><b><?= $h($mode) ?></b><span><?= $h($modeSub) ?></span></div>
                                <div class="ex-docs">
                                <?php foreach ($docs as [$title, $who, $dIcon, $url]): ?>
                                    <a class="ex-doc" href="<?= $h($url) ?>" target="_blank" rel="noopener">
                                        <span class="di"><i class="bi <?= $dIcon ?>"></i></span>
                                        <span><b><?= $h($title) ?></b><small><?= $h($who) ?></small></span>
                                        <span class="go" title="Opens in a new tab"><i class="bi bi-box-arrow-up-right"></i></span>
                                    </a>
                                <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Your exam work -->
                <?php if ($hasWork): ?>
                    <div class="ex-card">
                        <div class="ex-h">Your exam work this year</div>
                        <div class="ex-work">
                            <div class="ex-w"><div class="k">Papers you set or check</div><div class="v"><?= count($myExams) ?></div><div class="n"><?= count($upcoming) ? count($upcoming) . ' still to be held' : 'None coming up' ?></div></div>
                            <?php $mu = $can('exam_marks_upload.php'); ?>
                            <div class="ex-w <?= $pendingMarks ? 'warn' : 'ok' ?>"><div class="k">Marks to enter</div><div class="v"><?= $pendingMarks ?: '✓' ?></div><div class="n"><?= $pendingMarks ? 'in ' . $examsWithPending . ' paper' . ($examsWithPending === 1 ? '' : 's') : 'All marks entered' ?></div></div>
                            <?php $hc = $can('holistic_cards.php'); ?><<?= $hc ? 'a' : 'div' ?> class="ex-w <?= $cards['open'] ? 'warn' : 'ok' ?>"<?= $hc ? ' href="holistic_cards.php' . ($cards['open'] ? '?status=open' : '') . '"' : '' ?>><div class="k">Holistic cards to prepare</div><div class="v"><?= $cards['open'] ?: '✓' ?></div><div class="n"><?= $cards['done'] ?> submitted<?= $cards['open'] && $hc ? ' · open the list' : '' ?></div></<?= $hc ? 'a' : 'div' ?>>
                        </div>

                        <?php if ($myExams): ?>
                            <div class="ex-list">
                                <?php foreach (array_slice($myExams, 0, 6) as $x):
                                    $total = (int) $x['students'] * ((($x['i_write'] === 't') ? 1 : 0) + (($x['i_viva'] === 't') ? 1 : 0));
                                    $done = max(0, $total - (int) $x['pending']);
                                    $pct = $total ? round($done * 100 / $total) : 0;
                                    $roles = implode(' + ', array_filter([$x['i_write'] === 't' ? 'Written' : null, $x['i_viva'] === 't' ? 'Viva' : null])); ?>
                                    <div class="ex-row">
                                        <div class="d"><?php if ($x['date']): ?><b><?= date('d', strtotime($x['date'])) ?></b><span><?= date('M', strtotime($x['date'])) ?></span><?php else: ?><span>No date</span><?php endif; ?></div>
                                        <div class="what">
                                            <b><?= $h($x['subject']) ?></b> <span class="text-muted">· <?= $h($x['exam_type']) ?></span>
                                            <div class="s">You: <?= $h($roles) ?><?= $x['classes'] ? ' · ' . $h($x['classes']) : '' ?> · <?= (int) $x['students'] ?> student<?= (int) $x['students'] === 1 ? '' : 's' ?></div>
                                        </div>
                                        <div class="ex-prog" title="Marks entered">
                                            <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
                                            <div class="s"><?= $total ? ((int) $x['pending'] ? (int) $x['pending'] . ((int) $x['pending'] === 1 ? ' mark' : ' marks') . ' to enter' : 'All marks entered') : 'No students yet' ?></div>
                                        </div>
                                        <?php if ($mu && (int) $x['pending'] > 0): ?>
                                            <a href="exam_marks_upload.php?exam_id=<?= rawurlencode($x['exam_id']) ?>" class="btn btn-sm btn-outline-primary">Enter marks</a>
                                        <?php elseif ($mu && $total): ?>
                                            <a href="exam_marks_upload.php?exam_id=<?= rawurlencode($x['exam_id']) ?>" class="btn btn-sm btn-light">View</a>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if (count($myExams) > 6): ?><div class="small text-muted mt-2">Showing 6 of <?= count($myExams) ?> papers, those with marks to enter first.</div><?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                </div>
                <div class="col-lg-4">
                <!-- Quick links (sidebar) -->
                <?php if ($links || $canManage): ?>
                    <div class="ex-card ex-side">
                        <div class="ex-h">Quick links</div>
                        <?php if ($canManage): ?>
                            <a class="ex-sl main" href="exam-management.php"><i class="bi bi-kanban"></i><span><b>Exam management</b><small>Create exams, allotment, marks, holistic cards, reports, re-exams</small></span><i class="bi bi-chevron-right ar"></i></a>
                        <?php endif; ?>
                        <?php foreach ($links as [$url, $icon, $title, $newTab]): ?>
                            <a class="ex-sl" href="<?= $h($url) ?>" <?= $newTab ? 'target="_blank" rel="noopener"' : '' ?>><i class="bi <?= $icon ?>"></i><span><b><?= $h($title) ?></b></span><i class="bi <?= $newTab ? 'bi-box-arrow-up-right' : 'bi-chevron-right' ?> ar"></i></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
