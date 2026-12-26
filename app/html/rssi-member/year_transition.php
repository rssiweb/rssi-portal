<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/year_transition.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Year Transition: move a centre's students to their next class for the new session in one go.
 * Fee plan stays the same when it has a fee in the new class; otherwise the saved plan choice for that
 * centre + class + plan is used, or the only plan with a fee is suggested, or the student waits for a choice.
 * Saving works like the plan update in Admission Admin (see util/year_transition.php), so the fee portal follows.
 * Admins and Offline Managers can make changes; others with page access can only look.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$fmt = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';
$money = fn($v) => $v === null ? '–' : '₹' . rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
$canEdit = ($role === 'Admin' || $role === 'Offline Manager');
$ready = yt_ready($con);
if ($ready) yt_apply_due($con);

$t = yt_target($con);
$fromAy = $t['from'];
$toAy = $t['to'];
$start = $t['start'];
$sessionSet = (bool) (($r = @pg_query_params($con, "SELECT 1 FROM academic_sessions WHERE academic_year = $1", [$toAy])) && pg_num_rows($r));
$label = fn($ay) => substr($ay, 0, 4) . '–' . substr($ay, -2);

$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$locName = array_column($locations, 'name', 'id');
$classes = $ready ? yt_classes($con) : [];
$cname = fn($v) => $classes[$v] ?? ($v === '' ? '–' : $v);

function yt_back(string $msg, bool $ok = true, string $qs = ''): void
{
    $_SESSION['yt_flash'] = [$ok, $msg];
    header('Location: year_transition.php' . ($qs !== '' ? '?' . $qs : ''));
    exit;
}

/* ------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $qs = (string) ($_POST['qs'] ?? '');
    if (!preg_match('/^[\w=&%.\-]*$/', $qs)) $qs = '';
    if (!$canEdit) yt_back('Only Admins and Offline Managers can make changes here.', false, $qs);
    if (!$ready) yt_back('Run migrations/year_transition.sql first.', false, $qs);
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_order') {
        $n = 0;
        foreach ((array) ($_POST['to'] ?? []) as $from => $to) {
            $from = (string) $from;
            $to = (string) $to;
            if (!isset($classes[$from])) continue;
            if ($to === '__unset') { pg_query_params($con, "DELETE FROM class_progression WHERE from_class = $1", [$from]); continue; }
            if ($to !== '' && !isset($classes[$to])) continue;
            if ($to === $from) continue;
            pg_query_params($con, "INSERT INTO class_progression (from_class, to_class, updated_by, updated_at) VALUES ($1, $2, $3, now())
                ON CONFLICT (from_class) DO UPDATE SET to_class = EXCLUDED.to_class, updated_by = EXCLUDED.updated_by, updated_at = now()", [$from, $to, $associatenumber]);
            $n++;
        }
        yt_back('Class order saved (' . $n . ' class' . ($n === 1 ? '' : 'es') . ').', true, $qs);
    }

    if ($action === 'save_map') {
        $loc = (string) ($_POST['location'] ?? '');
        if (!isset($locName[$loc])) yt_back('Choose a centre.', false, $qs);
        $n = 0;
        foreach ((array) ($_POST['map'] ?? []) as $key => $choice) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 3) continue;
            [$fc, $fp, $tc] = $parts;
            $choice = (string) $choice;
            if ($choice === '') {
                pg_query_params($con, "DELETE FROM plan_transition_map WHERE location_id = $1 AND from_class = $2 AND from_plan = $3 AND to_class = $4", [(int) $loc, $fc, $fp, $tc]);
                continue;
            }
            $toPlan = $choice === '__out' ? null : $choice;
            if ($toPlan !== null && !in_array($toPlan, yt_plans_with_fee($con, $tc, $loc, $start), true)) continue;   // only plans with a fee
            pg_query_params($con, "INSERT INTO plan_transition_map (location_id, from_class, from_plan, to_class, to_plan, updated_by, updated_at)
                VALUES ($1, $2, $3, $4, $5, $6, now()) ON CONFLICT (location_id, from_class, from_plan, to_class)
                DO UPDATE SET to_plan = EXCLUDED.to_plan, updated_by = EXCLUDED.updated_by, updated_at = now()", [(int) $loc, $fc, $fp, $tc, $toPlan, $associatenumber]);
            $n++;
        }
        yt_back('Plan choices saved for ' . $locName[$loc] . '. They will be used again next year.', true, $qs);
    }

    if ($action === 'apply') {
        $loc = (string) ($_POST['location'] ?? '');
        if (!isset($locName[$loc])) yt_back('Choose a centre.', false, $qs);
        if ((string) ($_POST['start'] ?? '') !== $start) yt_back('The session start date changed while you were working. Please check the list again.', false, $qs);
        $ids = array_values(array_filter(array_map('strval', (array) ($_POST['ids'] ?? [])), 'strlen'));
        if (!$ids) yt_back('Tick the students to move.', false, $qs);
        $res = yt_apply($con, $ids, $loc, $start, $toAy, $fromAy, $associatenumber);
        if (!$res['ok']) yt_back($res['error'], false, $qs);
        $n = count($res['done']);
        $msg = $n . ' student' . ($n === 1 ? '' : 's') . ' at ' . $locName[$loc] . ' moved to their new class from ' . $fmt($start) . '.';
        if ($start > date('Y-m-d')) $msg .= ' Fees switch on that date; their profiles update on that date too.';
        if ($res['skipped']) $msg .= ' ' . count($res['skipped']) . ' skipped because they were no longer ready (check them in the list).';
        yt_back($msg, $n > 0, $qs);
    }
    yt_back('Unknown action.', false, $qs);
}

$flash = $_SESSION['yt_flash'] ?? null;
unset($_SESSION['yt_flash']);

/* ------------------------------------------------------------ data for the page */
$loc = (string) ($_GET['location'] ?? '');
if (!isset($locName[$loc])) $loc = '';
$fClass = (string) ($_GET['class'] ?? '');
$qs = http_build_query(array_filter(['location' => $loc, 'class' => $fClass], 'strlen'));
$prog = $ready ? yt_progression($con) : [];
$missingOrder = array_values(array_filter(array_keys($classes), fn($c) => !array_key_exists($c, $prog)));
$progress = $ready ? yt_progress($con, $start) : [];
$pub = $ready ? yt_publish_date($con, $fromAy) : null;

$rows = ($ready && $loc !== '') ? yt_preview($con, $loc, $start, $fromAy, $fClass !== '' ? $fClass : null) : [];
$count = ['ready' => 0, 'done' => 0, 'attention' => 0, 'fail' => 0];
$combos = [];
foreach ($rows as $r) {
    if ($r['status'] === 'ready') $count['ready']++;
    elseif ($r['status'] === 'done') $count['done']++;
    else $count['attention']++;
    if ($r['status'] === 'ready' && $r['result'] === 'Fail') $count['fail']++;
    // plan choices to show: wherever the plan cannot simply stay the same
    if ($r['to_class'] !== '' && $r['status'] !== 'done' && $r['plan_how'] !== 'same') {
        $k = $r['from_class'] . '|' . $r['from_plan'] . '|' . $r['to_class'];
        $combos[$k] ??= ['from_class' => $r['from_class'], 'from_plan' => $r['from_plan'], 'to_class' => $r['to_class'], 'options' => $r['options'],
            'choice' => $r['status'] === 'left_out' ? '__out' : ($r['plan_how'] === 'mapped' ? $r['to_plan'] : ''), 'how' => $r['plan_how'] ?: $r['status'], 'n' => 0, 'suggest' => $r['plan_how'] === 'only' ? $r['to_plan'] : ''];
        $combos[$k]['n']++;
    }
}
$needPlan = count(array_filter($combos, fn($c) => $c['how'] === 'needs_plan'));
$hasLog = $ready && ($x = @pg_query($con, "SELECT 1 FROM year_transition_log LIMIT 1")) && pg_num_rows($x);
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .yt-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); margin-bottom: 14px; }
        .yt-card > .hd { padding: 12px 16px; border-bottom: 1px solid var(--rm-line); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .yt-card > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .yt-card > .bd { padding: 14px 16px; }
        .yt-step { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-size: .8rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .yt-sub { font-size: .78rem; color: var(--rm-sub); }
        .yt-session { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        @media (max-width: 900px) { .yt-session { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .yt-guide ol { padding-left: 1.2rem; margin: 0; font-size: .88rem; line-height: 1.6; }
        .yt-guide ol li { margin-bottom: 6px; }
        .yt-guide summary { cursor: pointer; font-weight: 650; list-style: none; display: flex; align-items: center; gap: 8px; }
        .yt-guide summary::-webkit-details-marker { display: none; }
        .yt-guide[open] summary .bi-chevron-down { transform: rotate(180deg); }
        .yt-order { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 8px 16px; }
        .yt-order .it { display: flex; align-items: center; gap: 8px; }
        .yt-order .it b { min-width: 74px; font-weight: 600; font-size: .88rem; }
        .yt-order .it.miss b { color: #b54708; }
        .yt-bar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .yt-bar .form-select, .yt-bar .form-control { width: auto; }
        .yt-tabs { display: inline-flex; background: #f3f5f8; border-radius: 9px; padding: 3px; }
        .yt-tabs button { border: 0; background: none; padding: 4px 11px; border-radius: 7px; font-size: .82rem; font-weight: 600; color: #5f6368; }
        .yt-tabs button.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .yt-table { margin: 0; font-size: .87rem; }
        .yt-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; white-space: nowrap; position: sticky; top: 0; z-index: 1; }
        .yt-table td { vertical-align: middle; }
        .yt-table > :not(caption) > * > * { padding: .55rem .55rem; }
        .yt-table tr > :first-child { padding-left: 16px; width: 1%; }
        .yt-table tr.muted td { color: #8a94a3; }
        .yt-arrow { color: #98a2b3; margin: 0 4px; }
        .yt-chg { color: #1d4ab0; font-weight: 600; }
        .yt-tag { font-size: .7rem; padding: 1px 6px; border-radius: 6px; background: #f3f5f8; color: #5f6368; margin-left: 4px; white-space: nowrap; }
        .yt-tag.b { background: var(--rm-brand-soft); color: #1d4ab0; }
        .yt-scroll { max-height: 62vh; overflow: auto; }
        .yt-map td, .yt-map th { vertical-align: middle; font-size: .87rem; }
        .yt-foot { position: sticky; bottom: 0; z-index: 5; background: #fff; border-top: 1px solid var(--rm-line); padding: 10px 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; border-radius: 0 0 var(--rm-radius) var(--rm-radius); }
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
            <?php if (!$ready): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> Run <code>migrations/year_transition.sql</code> (and <code>academic_sessions.sql</code>) first.</div><?php endif; ?>
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><i class="bi <?= $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($ready) echo yt_alert_html($con, false); ?>

            <!-- session summary -->
            <div class="yt-session mb-3">
                <div class="rm-stat"><i class="bi bi-box-arrow-right"></i><div class="k">Moving from</div><div class="v"><?= $label($fromAy) ?></div><div class="n">Annual result <?= $pub ? ($pub < date('Y-m-d') ? 'published ' : 'on ') . $fmt($pub) : 'not scheduled yet' ?></div></div>
                <div class="rm-stat hl"><i class="bi bi-box-arrow-in-right"></i><div class="k">Moving to</div><div class="v"><?= $label($toAy) ?></div>
                    <div class="n">Changes start <?= $fmt($start) ?> · <a href="academic_sessions.php"><?= $sessionSet ? 'set on Academic Sessions' : 'default, set it on Academic Sessions' ?></a></div></div>
                <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Moved (all centres)</div><div class="v"><?= array_sum(array_column($progress, 'moved')) ?> <span class="yt-sub">of <?= array_sum(array_column($progress, 'total')) ?></span></div>
                    <div class="n"><?php $parts = []; foreach ($progress as $p) $parts[] = $h($p['name']) . ' ' . $p['moved'] . '/' . $p['total']; echo implode(' · ', $parts) ?: '–'; ?></div></div>
                <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Still to move</div><div class="v"><?= array_sum(array_column($progress, 'pending')) ?></div><div class="n">Final-class students not counted</div></div>
            </div>

            <!-- user guide -->
            <details class="yt-card yt-guide" <?= $hasLog ? '' : 'open' ?>>
                <summary class="hd"><i class="bi bi-journal-text"></i><h2>How to do the year transition</h2><span class="yt-sub">Do this every year after the Annual exam, <b>before the Annual result is published</b></span><i class="bi bi-chevron-down ms-auto"></i></summary>
                <div class="bd">
                    <div class="row g-4">
                        <div class="col-lg-7">
                            <ol>
                                <li><b>Check the new session's dates</b> on <a href="academic_sessions.php">Academic Sessions</a>. Every move starts on the session start date (<?= $fmt($start) ?>).</li>
                                <li><b>Enter next session's fees</b> in the fee structure for every class, plan and centre. A student can only be moved to a class and plan that has a fee.</li>
                                <li><b>Set the class order</b> (step 1 below) once: which class each class moves to. Mark the last class as “Final class”.</li>
                                <li><b>Choose a centre</b> (step 2). Students who passed are ticked; students who failed are unticked so they stay in their class unless you tick them.</li>
                                <li><b>Fix plan choices</b> (step 3) when a student's plan has no fee in the new class. Pick the plan once for that class and plan; it is remembered next year. Or choose “Leave out for now”.</li>
                                <li><b>Review and click “Move”.</b> Check the new class, plan and monthly fee for each student, then confirm.</li>
                                <li><b>Print the Holistic Progress Cards.</b> “Promoted to class” now shows the new class. Then publish the Annual result.</li>
                                <li><b>Repeat for each centre.</b></li>
                            </ol>
                        </div>
                        <div class="col-lg-5">
                            <div class="yt-sub mb-2"><b>What happens to fees and records</b></div>
                            <ul class="yt-sub ps-3 mb-3" style="line-height:1.6">
                                <li>Each move is saved like a plan update in Admission Admin: the old plan ends the day before and the new class starts on <?= $fmt($start) ?>.</li>
                                <li>Months before that keep the old fee. From that month the fee portal charges the new class and plan's fee. Concessions and student-specific fees carry on.</li>
                                <li>If you move students before the start date, their profile shows the new class from that date.</li>
                                <li>To correct one student, use the plan update in <b>Admission Admin</b>: a plan with the same start date replaces this one.</li>
                                <li>Students who already have a change from the start date (moved here or individually) are shown as done and not changed again.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </details>

            <?php if ($ready): ?>
                <!-- step 1: class order -->
                <details class="yt-card" <?= $missingOrder ? 'open' : '' ?>>
                    <summary class="hd" style="cursor:pointer;list-style:none"><span class="yt-step">1</span><h2>Class order</h2>
                        <span class="yt-sub"><?= count($classes) - count($missingOrder) ?> of <?= count($classes) ?> classes set<?= $missingOrder ? ' · ' . count($missingOrder) . ' missing' : '' ?></span><i class="bi bi-chevron-down ms-auto"></i></summary>
                    <form method="post" class="bd">
                        <input type="hidden" name="action" value="save_order"><input type="hidden" name="qs" value="<?= $h($qs) ?>">
                        <p class="yt-sub mb-2">Set once; it is kept for next year. Students in a class marked “Final class” are not moved.</p>
                        <div class="yt-order">
                            <?php foreach ($classes as $v => $n): $cur = $prog[$v] ?? null; ?>
                                <div class="it <?= $cur === null ? 'miss' : '' ?>">
                                    <b><?= $h($n) ?></b><i class="bi bi-arrow-right yt-arrow"></i>
                                    <select name="to[<?= $h($v) ?>]" class="form-select form-select-sm" <?= $canEdit ? '' : 'disabled' ?>>
                                        <option value="__unset" <?= $cur === null ? 'selected' : '' ?>>Not set</option>
                                        <option value="" <?= $cur === '' ? 'selected' : '' ?>>Final class</option>
                                        <?php foreach ($classes as $v2 => $n2) if ($v2 !== $v): ?><option value="<?= $h($v2) ?>" <?= $cur === (string) $v2 ? 'selected' : '' ?>><?= $h($n2) ?></option><?php endif; ?>
                                    </select>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($canEdit): ?><button class="btn btn-outline-primary btn-sm mt-3"><i class="bi bi-check2"></i> Save class order</button><?php endif; ?>
                    </form>
                </details>

                <!-- step 2: centre -->
                <div class="yt-card">
                    <div class="hd"><span class="yt-step">2</span><h2>Choose a centre</h2>
                        <form method="get" class="yt-bar ms-auto">
                            <select name="location" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Centre">
                                <option value="">Choose a centre</option>
                                <?php foreach ($locations as $l): $p = $progress[(string) $l['id']] ?? null; ?><option value="<?= $h($l['id']) ?>" <?= $loc === (string) $l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?><?= $p ? ' · ' . $p['pending'] . ' to move' : '' ?></option><?php endforeach; ?>
                            </select>
                            <?php if ($loc !== ''): ?>
                                <select name="class" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Current class">
                                    <option value="">All classes</option>
                                    <?php foreach ($classes as $v => $n): ?><option value="<?= $h($v) ?>" <?= $fClass === (string) $v ? 'selected' : '' ?>><?= $h($n) ?></option><?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                        </form>
                    </div>
                    <?php if ($loc === ''): ?>
                        <div class="rm-empty py-4"><i class="bi bi-geo-alt"></i><div>Choose a centre to see its students.</div></div>
                    <?php elseif (!$rows): ?>
                        <div class="rm-empty py-4"><i class="bi bi-people"></i><div>No active students here<?= $fClass !== '' ? ' in this class' : '' ?>.</div></div>
                    <?php else: ?>
                        <div class="bd yt-bar">
                            <span class="rm-pill ok"><?= $count['ready'] ?> ready</span>
                            <span class="rm-pill <?= $count['attention'] ? 'wait' : 'muted' ?>"><?= $count['attention'] ?> need attention</span>
                            <span class="rm-pill info"><?= $count['done'] ?> already moved</span>
                            <?php if ($count['fail']): ?><span class="rm-pill bad"><?= $count['fail'] ?> failed (unticked)</span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($loc !== '' && $combos): ?>
                    <!-- step 3: plan choices -->
                    <div class="yt-card">
                        <div class="hd"><span class="yt-step">3</span><h2>Plan choices</h2>
                            <span class="yt-sub">Where the current plan has no fee in the new class at <?= $h($locName[$loc]) ?></span>
                            <?php if ($needPlan): ?><span class="rm-pill wait ms-auto"><?= $needPlan ?> to choose</span><?php endif; ?></div>
                        <form method="post">
                            <input type="hidden" name="action" value="save_map"><input type="hidden" name="location" value="<?= $h($loc) ?>"><input type="hidden" name="qs" value="<?= $h($qs) ?>">
                            <div class="table-responsive">
                                <table class="table yt-map mb-0">
                                    <thead><tr><th class="ps-3">Now</th><th>Moves to</th><th>Students</th><th style="min-width:230px">Plan in the new class</th><th>Monthly fee</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($combos as $k => $c): ?>
                                            <tr>
                                                <td class="ps-3"><b><?= $h($cname($c['from_class'])) ?></b> · <?= $h($c['from_plan'] ?: 'no plan') ?></td>
                                                <td><?= $h($cname($c['to_class'])) ?></td>
                                                <td><?= $c['n'] ?></td>
                                                <td>
                                                    <?php if (!$c['options']): ?>
                                                        <span class="text-danger small"><i class="bi bi-exclamation-circle"></i> No plan has a fee in <?= $h($cname($c['to_class'])) ?> here from <?= $fmt($start) ?>. Add it to the fee structure first.</span>
                                                    <?php else: ?>
                                                        <select name="map[<?= $h($k) ?>]" class="form-select form-select-sm js-map" data-class="<?= $h($c['to_class']) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                                                            <option value="" <?= $c['choice'] === '' ? 'selected' : '' ?>><?= $c['suggest'] !== '' ? 'Suggested: ' . $h($c['suggest']) . ' (only plan)' : 'Choose a plan' ?></option>
                                                            <?php foreach ($c['options'] as $o): ?><option value="<?= $h($o) ?>" <?= $c['choice'] === $o ? 'selected' : '' ?>><?= $h($o) ?></option><?php endforeach; ?>
                                                            <option value="__out" <?= $c['choice'] === '__out' ? 'selected' : '' ?>>Leave out for now</option>
                                                        </select>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="yt-sub text-nowrap"><?php foreach ($c['options'] as $o) echo $h($o) . ' ' . $money(yt_monthly($con, $c['to_class'], $o, $loc, $start)) . '<br>'; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($canEdit): ?><div class="bd pt-2"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-check2"></i> Save plan choices</button> <span class="yt-sub ms-2">Saved choices are used again next year for this centre.</span></div><?php endif; ?>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if ($loc !== '' && $rows): ?>
                    <!-- step 4: students -->
                    <form method="post" class="yt-card" id="ytForm">
                        <input type="hidden" name="action" value="apply"><input type="hidden" name="location" value="<?= $h($loc) ?>">
                        <input type="hidden" name="start" value="<?= $h($start) ?>"><input type="hidden" name="qs" value="<?= $h($qs) ?>">
                        <div class="hd"><span class="yt-step"><?= $combos ? 4 : 3 ?></span><h2>Review and move</h2>
                            <div class="yt-bar ms-auto">
                                <input type="search" class="form-control form-control-sm" id="ytSearch" placeholder="Search name or ID" style="min-width:170px">
                                <span class="yt-tabs" id="ytTabs">
                                    <button type="button" class="on" data-v="all">All <?= count($rows) ?></button>
                                    <button type="button" data-v="ready">Ready <?= $count['ready'] ?></button>
                                    <button type="button" data-v="attention">Attention <?= $count['attention'] ?></button>
                                    <button type="button" data-v="done">Done <?= $count['done'] ?></button>
                                </span>
                            </div>
                        </div>
                        <div class="yt-scroll">
                            <table class="table yt-table">
                                <thead><tr>
                                    <th><input class="form-check-input" type="checkbox" id="ytAll" title="Tick all ready students" <?= $canEdit ? '' : 'disabled' ?>></th>
                                    <th>Student</th><th>Now</th><th>Annual</th><th>From <?= $fmt($start) ?></th><th>Monthly fee</th><th>Status</th>
                                </tr></thead>
                                <tbody>
                                    <?php foreach ($rows as $r):
                                        $grp = $r['status'] === 'ready' ? 'ready' : ($r['status'] === 'done' ? 'done' : 'attention');
                                        $tick = $r['status'] === 'ready' && $r['result'] !== 'Fail';
                                        $planChanged = $r['to_plan'] !== '' && $r['to_plan'] !== $r['from_plan']; ?>
                                        <tr class="<?= $grp !== 'ready' ? 'muted' : '' ?>" data-g="<?= $grp ?>" data-q="<?= $h(mb_strtolower($r['name'] . ' ' . $r['id'])) ?>"
                                            data-to="<?= $h($cname($r['to_class'])) ?>" data-planchg="<?= $planChanged ? 1 : 0 ?>" data-fail="<?= $r['result'] === 'Fail' ? 1 : 0 ?>">
                                            <td><?php if ($r['status'] === 'ready'): ?><input class="form-check-input yt-cb" type="checkbox" name="ids[]" value="<?= $h($r['id']) ?>" <?= $tick ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?> aria-label="Move <?= $h($r['name']) ?>"><?php endif; ?></td>
                                            <td><b><?= $h($r['name']) ?></b><div class="yt-sub"><?= $h($r['id']) ?><?= $r['group'] ? ' · ' . $h($r['group']) : '' ?></div></td>
                                            <td class="text-nowrap"><?= $h($cname($r['from_class'])) ?><div class="yt-sub"><?= $h($r['from_plan'] ?: 'no plan') ?></div></td>
                                            <td><?= $r['result'] === 'Pass' ? '<span class="rm-pill ok">Pass</span>' : ($r['result'] === 'Fail' ? '<span class="rm-pill bad">Fail</span>' : '<span class="yt-sub">No marks</span>') ?></td>
                                            <td class="text-nowrap">
                                                <?php if ($r['to_class'] !== ''): ?>
                                                    <span class="yt-chg"><?= $h($cname($r['to_class'])) ?></span>
                                                    <div class="yt-sub"><?= $r['to_plan'] !== '' ? $h($r['to_plan']) : '–' ?>
                                                        <?php if ($r['plan_how'] === 'mapped'): ?><span class="yt-tag b">plan choice</span><?php elseif ($r['plan_how'] === 'only'): ?><span class="yt-tag b">only plan</span><?php elseif ($planChanged && $r['status'] === 'done'): ?><span class="yt-tag">changed</span><?php endif; ?></div>
                                                <?php else: ?><span class="yt-sub">–</span><?php endif; ?>
                                            </td>
                                            <td class="text-nowrap"><?= $money($r['fee_old']) ?><?php if ($r['fee_new'] !== null || $r['status'] === 'ready'): ?><i class="bi bi-arrow-right yt-arrow"></i><b><?= $money($r['fee_new']) ?></b><?php endif; ?></td>
                                            <td><?php
                                                echo match ($r['status']) {
                                                    'ready' => '<span class="rm-pill ok">Ready</span>',
                                                    'done' => '<span class="rm-pill info">Done</span>',
                                                    'left_out' => '<span class="rm-pill muted">Left out</span>',
                                                    'final' => '<span class="rm-pill muted">Final class</span>',
                                                    default => '<span class="rm-pill wait">Needs action</span>',
                                                };
                                                if ($r['note'] !== '') echo '<div class="yt-sub">' . $h($r['note']) . '</div>'; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="yt-foot">
                            <span><b id="ytN">0</b> selected</span>
                            <span class="yt-sub" id="ytSum"></span>
                            <?php if ($canEdit): ?>
                                <button type="button" class="btn btn-primary ms-auto" id="ytGo" disabled><i class="bi bi-arrow-up-right-circle"></i> Move selected from <?= $fmt($start) ?></button>
                            <?php else: ?><span class="yt-sub ms-auto">Only Admins and Offline Managers can move students.</span><?php endif; ?>
                        </div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($canEdit && $loc !== '' && $rows): ?>
        <div class="modal fade" id="ytConfirm" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title">Move <span id="cN"></span> students at <?= $h($locName[$loc]) ?>?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <p class="mb-2">Their new class starts on <b><?= $fmt($start) ?></b> (session <?= $label($toAy) ?>). Their current plan ends on <?= $fmt(date('Y-m-d', strtotime($start . ' -1 day'))) ?>.</p>
                        <ul class="mb-2" id="cList"></ul>
                        <div class="small text-muted" id="cNotes"></div>
                        <div class="small text-muted mt-2">Fees for months before <?= $fmt($start) ?> do not change. To correct one student later, use the plan update in Admission Admin.</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="cGo">Yes, move them</button></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (() => {
            const form = document.getElementById('ytForm');
            if (!form) return;
            const rows = [...form.querySelectorAll('tbody tr')], cbs = [...form.querySelectorAll('.yt-cb')];
            const all = document.getElementById('ytAll'), go = document.getElementById('ytGo');
            let view = 'all';
            const visible = tr => tr.style.display !== 'none';
            const update = () => {
                const on = cbs.filter(c => c.checked);
                document.getElementById('ytN').textContent = on.length;
                const fails = on.filter(c => c.closest('tr').dataset.fail === '1').length;
                const plans = on.filter(c => c.closest('tr').dataset.planchg === '1').length;
                document.getElementById('ytSum').textContent = [plans ? plans + ' with a plan change' : '', fails ? fails + ' who failed' : ''].filter(Boolean).join(' · ');
                if (go) go.disabled = !on.length;
                const vis = cbs.filter(c => visible(c.closest('tr')));
                all.checked = vis.length > 0 && vis.every(c => c.checked);
                all.indeterminate = !all.checked && vis.some(c => c.checked);
            };
            const filter = () => {
                const q = document.getElementById('ytSearch').value.trim().toLowerCase();
                rows.forEach(tr => { tr.style.display = (view === 'all' || tr.dataset.g === view) && (!q || tr.dataset.q.includes(q)) ? '' : 'none'; });
                update();
            };
            document.getElementById('ytTabs').addEventListener('click', e => {
                const b = e.target.closest('button'); if (!b) return;
                view = b.dataset.v; document.querySelectorAll('#ytTabs button').forEach(x => x.classList.toggle('on', x === b)); filter();
            });
            document.getElementById('ytSearch').addEventListener('input', filter);
            all.addEventListener('change', () => { cbs.forEach(c => { if (visible(c.closest('tr'))) c.checked = all.checked; }); update(); });
            cbs.forEach(c => c.addEventListener('change', update));
            go?.addEventListener('click', () => {
                const on = cbs.filter(c => c.checked), by = {};
                on.forEach(c => { const t = c.closest('tr').dataset.to; by[t] = (by[t] || 0) + 1; });
                document.getElementById('cN').textContent = on.length;
                document.getElementById('cList').innerHTML = Object.entries(by).map(([k, n]) => '<li>' + n + ' to <b>' + k.replace(/[<>&"]/g, '') + '</b></li>').join('');
                document.getElementById('cNotes').textContent = document.getElementById('ytSum').textContent;
                bootstrap.Modal.getOrCreateInstance('#ytConfirm').show();
            });
            document.getElementById('cGo')?.addEventListener('click', e => { e.target.disabled = true; e.target.textContent = 'Moving…'; form.submit(); });
            update();
        })();
    </script>
</body>

</html>
