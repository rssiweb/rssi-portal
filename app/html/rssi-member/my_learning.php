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
 * My learning: everyone sees their own courses, certificates and what to do next.
 * Admins (everyone) and Offline Managers (themselves and their reportees) also get a Team view.
 * Courses: wbt. Attempts: wbt_status (f_score 0..1). A pass is score >= passingmarks; a certificate is valid
 * for `validity` years from the latest pass. Required courses: wbt.is_mandatory, for the same people
 * defaulters_query.php checks (active employees and interns, not grade D, not paid membership).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
$isOM = (($role ?? '') === 'Offline Manager');
$canTeam = $isAdmin || $isOM;
$view = ($canTeam && ($_REQUEST['view'] ?? '') === 'team') || ($canTeam && !empty($_POST['associatenumber'] ?? $_POST['course'] ?? null)) ? 'team' : 'me';
const ML_SOON_DAYS = 30;
$q = function (string $sql, array $p = []) use ($con) {
    $r = @pg_query_params($con, $sql, $p);
    if (!$r) { error_log('[my_learning] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
};
$fmt = fn($d) => $d ? date('j M Y', strtotime($d)) : '';
$daysTo = fn($d) => (int)floor((strtotime(date('Y-m-d', strtotime($d))) - strtotime(date('Y-m-d'))) / 86400);
$courseLink = fn($id) => 'iexplore.php?courseid1=' . rawurlencode((string)$id);

/** The state of one person's course from their attempts (newest first). */
function ml_state(array $course, array $attempts): array
{
    $pass = (float)$course['passingmarks'];
    $last = $attempts[0] ?? null;
    $lastPass = null;
    foreach ($attempts as $a) if ((float)$a['score'] >= $pass) { $lastPass = $a; break; }
    $validTo = $lastPass ? date('Y-m-d H:i:s', strtotime($lastPass['timestamp'] . ' +' . (int)$course['validity'] . ' years')) : null;
    $left = $validTo ? (int)floor((strtotime(date('Y-m-d', strtotime($validTo))) - strtotime(date('Y-m-d'))) / 86400) : null;
    if (!$last) $state = 'todo';
    elseif (!$lastPass) $state = 'failed';
    elseif ($left < 0) $state = 'expired';
    elseif ($left <= ML_SOON_DAYS) $state = 'soon';
    else $state = 'valid';
    return ['state' => $state, 'last' => $last, 'lastPass' => $lastPass, 'validTo' => $validTo, 'left' => $left, 'tries' => count($attempts)];
}
const ML_STATES = [
    'valid'   => ['ok', 'bi-patch-check-fill', 'Certified'],
    'soon'    => ['warn', 'bi-hourglass-split', 'Expiring soon'],
    'expired' => ['bad', 'bi-patch-exclamation-fill', 'Expired'],
    'failed'  => ['bad', 'bi-x-circle-fill', 'Not passed yet'],
    'todo'    => ['none', 'bi-circle', 'Not started'],
];
$chip = fn(string $s) => '<span class="ml-chip ' . ML_STATES[$s][0] . '"><i class="bi ' . ML_STATES[$s][1] . '"></i> ' . ML_STATES[$s][2] . '</span>';

/* ------------------------------------------------------------------ my own learning */
if ($view === 'me') {
    $me = $q("SELECT filterstatus, engagement, position, grade, is_paid_membership FROM rssimyaccount_members WHERE associatenumber = $1", [(string)$associatenumber])[0] ?? [];
    $mustDo = ($me['filterstatus'] ?? '') === 'Active'
        && (in_array($me['engagement'] ?? '', ['Employee', 'Intern'], true) || ($me['position'] ?? '') === 'Intern')
        && ($me['grade'] ?? '') !== 'D'
        && in_array($me['is_paid_membership'] ?? 'f', ['f', false, 'false', null, ''], true);

    $attempts = [];
    foreach ($q("SELECT courseid, timestamp, ROUND(f_score * 100, 2) AS score FROM wbt_status WHERE associatenumber = $1 ORDER BY timestamp DESC", [(string)$associatenumber]) as $a)
        $attempts[$a['courseid']][] = $a;
    $courses = $q("SELECT * FROM wbt WHERE courseid = ANY($1::text[]) OR is_mandatory = TRUE ORDER BY coursename",
        ['{' . implode(',', array_map(fn($k) => '"' . str_replace('"', '', $k) . '"', array_keys($attempts))) . '}']);
    $mine = [];
    foreach ($courses as $c) {
        $req = in_array($c['is_mandatory'], ['t', true, 'true', 1, '1'], true);
        if (!$req && empty($attempts[$c['courseid']])) continue;
        if ($req && !$mustDo && empty($attempts[$c['courseid']])) continue;   // not required for this person
        $mine[] = ['c' => $c, 'req' => $req && $mustDo, 'a' => $attempts[$c['courseid']] ?? []] + ml_state($c, $attempts[$c['courseid']] ?? []);
    }
    // to do: required and not certified, or any certificate expiring soon or expired
    $todo = array_values(array_filter($mine, fn($m) => ($m['req'] && in_array($m['state'], ['todo', 'failed', 'expired'], true)) || $m['state'] === 'soon' || ($m['state'] === 'expired')));
    $rank = ['expired' => 0, 'todo' => 1, 'failed' => 2, 'soon' => 3, 'valid' => 4];
    usort($todo, fn($a, $b) => [$rank[$a['state']], $a['left'] ?? 0] <=> [$rank[$b['state']], $b['left'] ?? 0]);
    usort($mine, fn($a, $b) => [$rank[$a['state']], $a['c']['coursename']] <=> [$rank[$b['state']], $b['c']['coursename']]);
    $req = array_filter($mine, fn($m) => $m['req']);
    $reqDone = count(array_filter($req, fn($m) => in_array($m['state'], ['valid', 'soon'], true)));
    $nValid = count(array_filter($mine, fn($m) => in_array($m['state'], ['valid', 'soon'], true)));
    $nSoon = count(array_filter($mine, fn($m) => $m['state'] === 'soon'));
    $nFix = count(array_filter($mine, fn($m) => in_array($m['state'], ['expired', 'failed'], true) || ($m['req'] && $m['state'] === 'todo')));
}

/* ------------------------------------------------------------------ team view */
if ($view === 'team') {
    $f = [
        'who'    => trim((string)($_REQUEST['who'] ?? $_POST['associatenumber'] ?? '')),
        'course' => trim((string)($_REQUEST['course'] ?? '')),
        'astat'  => $isAdmin ? trim((string)($_REQUEST['astat'] ?? '')) : '',
        'cstat'  => in_array($_REQUEST['cstat'] ?? '', ['valid', 'soon', 'expired', 'failed'], true) ? $_REQUEST['cstat'] : '',
    ];
    $whoName = $f['who'] !== '' ? ($q("SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$f['who']])[0]['fullname'] ?? $f['who']) : '';
    $courseName = $f['course'] !== '' ? ($q("SELECT coursename FROM wbt WHERE courseid = $1", [$f['course']])[0]['coursename'] ?? $f['course']) : '';
    $statuses = $isAdmin ? array_column($q("SELECT DISTINCT filterstatus FROM rssimyaccount_members WHERE filterstatus IS NOT NULL ORDER BY 1"), 'filterstatus') : [];
    $hasFilter = $f['who'] !== '' || $f['course'] !== '' || $f['astat'] !== '' || $f['cstat'] !== '';
    $rows = [];
    if ($isOM || $hasFilter) {
        $w = ["1=1"]; $p = [];
        if ($isOM) { $p[] = (string)$associatenumber; $w[] = "(m.associatenumber = \$" . count($p) . " OR m.supervisor = \$" . count($p) . ")"; }
        if ($f['who'] !== '') { $p[] = $f['who']; $w[] = "m.associatenumber = \$" . count($p); }
        if ($f['course'] !== '') { $p[] = $f['course']; $w[] = "w.courseid = \$" . count($p); if ($isOM && $f['who'] === '') $w[] = "m.filterstatus = 'Active'"; }
        if ($f['astat'] !== '') { $p[] = $f['astat']; $w[] = "m.filterstatus = \$" . count($p); }
        $rows = $q("SELECT m.associatenumber, m.fullname, m.filterstatus, w.courseid, w.coursename, w.passingmarks, w.validity, w.is_mandatory,
                           ws.timestamp, ROUND(ws.f_score * 100, 2) AS score
                    FROM wbt_status ws
                    JOIN wbt w ON w.courseid = ws.courseid
                    JOIN rssimyaccount_members m ON m.associatenumber = ws.associatenumber
                    WHERE " . implode(' AND ', $w) . "
                    ORDER BY m.fullname, w.coursename, ws.timestamp DESC LIMIT 20000", $p);
    }
    // one line per person and course
    $lines = [];
    foreach ($rows as $r) {
        $k = $r['associatenumber'] . '|' . $r['courseid'];
        if (!isset($lines[$k])) $lines[$k] = ['r' => $r, 'a' => []];
        $lines[$k]['a'][] = $r;
    }
    foreach ($lines as $k => &$l) $l += ml_state($l['r'], $l['a']);
    unset($l);
    $counts = ['valid' => 0, 'soon' => 0, 'expired' => 0, 'failed' => 0];
    foreach ($lines as $l) $counts[$l['state']]++;
    if ($f['cstat'] !== '') $lines = array_filter($lines, fn($l) => $l['state'] === $f['cstat']);
    $people = count(array_unique(array_map(fn($l) => $l['r']['associatenumber'], $lines)));
    $teamUrl = function (array $set) use ($f) {
        $x = array_filter(array_merge($f, $set), fn($v) => $v !== '' && $v !== null);
        return 'my_learning.php?' . http_build_query(['view' => 'team'] + $x);
    };
}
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
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <?php if ($view === 'team'): ?>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <?php endif; ?>
    <style>
        .ml { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; }
        .ml-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .ml-card h2 { font-size: 17px; font-weight: 600; color: var(--ink); margin: 0 0 3px; }
        .ml-card .lead-sub { color: var(--sub); font-size: 13.5px; margin: 0 0 12px; }
        .ml-tabs { display: inline-flex; background: #eef1f5; border-radius: 12px; padding: 4px; margin-bottom: 16px; }
        .ml-tabs a { border-radius: 9px; padding: 7px 16px; font-size: 14px; font-weight: 600; color: #4b5563; text-decoration: none; }
        .ml-tabs a.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        /* summary */
        .ml-sum { display: grid; grid-template-columns: auto repeat(3, minmax(0, 1fr)); gap: 14px; align-items: center; }
        .ml-ring { width: 92px; height: 92px; position: relative; }
        .ml-ring svg { transform: rotate(-90deg); }
        .ml-ring .v { position: absolute; inset: 0; display: grid; place-items: center; text-align: center; line-height: 1.1; }
        .ml-ring .v b { font-size: 20px; color: var(--ink); display: block; }
        .ml-ring .v span { font-size: 11px; color: var(--sub); }
        .ml-stat { background: var(--soft); border-radius: 14px; padding: 12px 14px; }
        .ml-stat b { font-size: 22px; color: var(--ink); display: block; line-height: 1.1; }
        .ml-stat span { font-size: 13px; color: var(--sub); }
        .ml-stat.warn b { color: #b06000; } .ml-stat.bad b { color: #b3261e; } .ml-stat.ok b { color: #137333; }
        /* to do */
        .ml-todo { display: flex; gap: 12px; align-items: center; padding: 12px 0; border-top: 1px solid var(--line); }
        .ml-todo:first-of-type { border-top: 0; }
        .ml-todo .ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; font-size: 19px; flex: none; }
        .ml-todo .ico.bad { background: #fdecea; color: #b3261e; } .ml-todo .ico.warn { background: #fff4d6; color: #b06000; } .ml-todo .ico.none { background: #e8f0fe; color: #1a73e8; }
        .ml-todo .what { flex: 1; min-width: 0; }
        .ml-todo .what b { display: block; color: var(--ink); font-weight: 600; font-size: 14.5px; }
        .ml-todo .what span { color: var(--sub); font-size: 13px; }
        .ml-go { border: 0; border-radius: 10px; padding: 7px 14px; font-size: 13.5px; font-weight: 600; background: #1a73e8; color: #fff; white-space: nowrap; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .ml-go:hover { background: #1765cc; color: #fff; }
        .ml-go.soft { background: #e8f0fe; color: #1967d2; }
        .ml-go.soft:hover { background: #d7e5fd; color: #174ea6; }
        .ml-clear { display: flex; gap: 12px; align-items: center; color: #0d5323; background: #e6f4ea; border-radius: 12px; padding: 12px 14px; font-size: 14px; }
        .ml-clear i { font-size: 22px; }
        /* course cards */
        .ml-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px; }
        .ml-course { display: flex; flex-direction: column; gap: 10px; margin: 0; }
        .ml-course .top { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; }
        .ml-course .name { font-weight: 600; color: var(--ink); font-size: 15px; line-height: 1.3; }
        .ml-course .id { font-size: 12px; color: var(--sub); margin-top: 2px; }
        .ml-req { font-size: 11px; font-weight: 700; color: #b45309; background: #fef3e0; border-radius: 10px; padding: 1px 8px; margin-left: 4px; vertical-align: 1px; }
        .ml-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .ml-chip.ok { background: #e6f4ea; color: #137333; } .ml-chip.warn { background: #fff4d6; color: #8a5a00; }
        .ml-chip.bad { background: #fdecea; color: #b3261e; } .ml-chip.none { background: #f1f3f4; color: #5f6368; }
        .ml-score { font-size: 13px; color: #4b5563; }
        .ml-bar { height: 8px; border-radius: 5px; background: #eceff3; position: relative; margin-top: 5px; }
        .ml-bar i { position: absolute; left: 0; top: 0; bottom: 0; border-radius: 5px; background: #1a73e8; }
        .ml-bar i.fail { background: #e8710a; }
        .ml-bar s { position: absolute; top: -3px; bottom: -3px; width: 2px; background: #374151; border-radius: 1px; }
        .ml-valid { font-size: 13px; color: #4b5563; display: flex; justify-content: space-between; gap: 8px; }
        .ml-valid b { color: var(--ink); font-weight: 600; }
        .ml-valid.bad b { color: #b3261e; } .ml-valid.warn b { color: #b06000; }
        .ml-course .foot { margin-top: auto; display: flex; gap: 8px; align-items: center; border-top: 1px solid var(--line); padding-top: 10px; }
        .ml-course details { font-size: 13px; color: var(--sub); margin-left: auto; }
        .ml-course details summary { cursor: pointer; text-align: right; }
        .ml-course details ul { list-style: none; padding: 6px 0 0; margin: 0; }
        .ml-course details li { display: flex; justify-content: space-between; gap: 12px; padding: 2px 0; }
        .ml-course details li .p { color: #137333; font-weight: 600; } .ml-course details li .f { color: #b3261e; font-weight: 600; }
        .ml-empty { text-align: center; color: var(--sub); padding: 36px 10px; }
        .ml-empty i { font-size: 36px; color: #c3cfe2; display: block; margin-bottom: 6px; }
        /* team */
        .ml-filters { display: grid; grid-template-columns: 1.3fr 1.3fr 1fr auto; gap: 10px; align-items: end; }
        .ml-filters.om { grid-template-columns: 1.3fr 1.3fr auto; }
        .ml-filters label { font-size: 12.5px; color: var(--sub); font-weight: 600; margin-bottom: 4px; }
        .ml-presets { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; }
        .ml-preset { border: 1px solid #dde3ea; border-radius: 20px; padding: 5px 13px; font-size: 13px; color: #374151; text-decoration: none; background: #fff; display: inline-flex; gap: 6px; align-items: center; }
        .ml-preset:hover { border-color: #b9c3d0; color: #111; }
        .ml-preset.on { background: #1f2937; border-color: #1f2937; color: #fff; }
        .ml-preset .n { font-size: 12px; background: var(--soft); border-radius: 10px; padding: 0 7px; color: var(--sub); }
        .ml-preset.on .n { background: rgba(255, 255, 255, .18); color: #fff; }
        .ml-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .ml-table th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--line); text-align: left; white-space: nowrap; cursor: pointer; user-select: none; }
        .ml-table th[data-k]:hover { color: var(--ink); }
        .ml-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .ml-table tr:last-child td { border-bottom: 0; }
        .ml-table .sub { font-size: 12.5px; color: var(--sub); }
        .ml-table a { font-weight: 600; text-decoration: none; }
        .ml-find { position: relative; max-width: 300px; margin-left: auto; }
        .ml-find i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .ml-find input { width: 100%; border: 1px solid #dde3ea; border-radius: 10px; padding: 6px 10px 6px 32px; font-size: 14px; background: var(--soft); }
        .ml-more { text-align: center; margin-top: 10px; }
        @media (max-width: 768px) {
            .ml-sum { grid-template-columns: 1fr 1fr; }
            .ml-ring { grid-row: span 1; margin: auto; }
            .ml-filters, .ml-filters.om { grid-template-columns: 1fr; }
            .ml-table thead { display: none; }
            .ml-table tr { display: grid; grid-template-columns: 1fr auto; border-bottom: 1px solid var(--line); padding: 8px 0; }
            .ml-table td { border: 0; padding: 2px 4px; }
            .ml-table td.st { grid-column: 2; grid-row: 1; }
            .ml-find { max-width: none; margin: 10px 0 0; }
            .ml-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section ml">
            <?php if ($canTeam): ?>
                <div class="ml-tabs" role="tablist">
                    <a href="my_learning.php" class="<?php echo $view === 'me' ? 'on' : ''; ?>"><i class="bi bi-person me-1"></i> My learning</a>
                    <a href="my_learning.php?view=team" class="<?php echo $view === 'team' ? 'on' : ''; ?>"><i class="bi bi-people me-1"></i> <?php echo $isAdmin ? 'Everyone' : 'My team'; ?></a>
                </div>
            <?php endif; ?>

            <?php if ($view === 'me'): ?>
                <div class="ml-card">
                    <div class="ml-sum">
                        <?php $tot = count($req); $pct = $tot ? $reqDone / $tot : 1; $C = 2 * M_PI * 38; ?>
                        <div class="ml-ring" title="Required courses with a valid certificate">
                            <svg width="92" height="92" viewBox="0 0 92 92"><circle cx="46" cy="46" r="38" fill="none" stroke="#eceff3" stroke-width="9" />
                                <circle cx="46" cy="46" r="38" fill="none" stroke="<?php echo $pct >= 1 ? '#34a853' : '#1a73e8'; ?>" stroke-width="9" stroke-linecap="round" stroke-dasharray="<?php echo round($C * $pct, 1) . ' ' . round($C, 1); ?>" /></svg>
                            <div class="v"><div><b><?php echo $tot ? $reqDone . '/' . $tot : '—'; ?></b><span>required</span></div></div>
                        </div>
                        <div class="ml-stat ok"><b><?php echo $nValid; ?></b><span>valid certificate<?php echo $nValid === 1 ? '' : 's'; ?></span></div>
                        <div class="ml-stat <?php echo $nSoon ? 'warn' : ''; ?>"><b><?php echo $nSoon; ?></b><span>expiring in <?php echo ML_SOON_DAYS; ?> days</span></div>
                        <div class="ml-stat <?php echo $nFix ? 'bad' : ''; ?>"><b><?php echo $nFix; ?></b><span>to take or retake</span></div>
                    </div>
                </div>

                <div class="ml-card">
                    <h2>What to do next</h2>
                    <?php if (!$todo): ?>
                        <div class="ml-clear mt-2"><i class="bi bi-check-circle-fill"></i><div><b>You are all caught up.</b> <?php echo $tot ? 'Every required course has a valid certificate.' : 'Nothing is due right now.'; ?> <a href="iexplore.php">Browse more courses</a></div></div>
                    <?php else: ?>
                        <p class="lead-sub">Most urgent first.</p>
                        <?php foreach ($todo as $t):
                            $s = $t['state'];
                            $ico = ['expired' => ['bad', 'bi-patch-exclamation'], 'failed' => ['bad', 'bi-arrow-repeat'], 'todo' => ['none', 'bi-play-circle'], 'soon' => ['warn', 'bi-hourglass-split']][$s];
                            $why = [
                                'expired' => 'Certificate expired on ' . $fmt($t['validTo']) . '. Take it again to renew.',
                                'failed'  => 'Last score ' . (float)$t['last']['score'] . '%, you need ' . (float)$t['c']['passingmarks'] . '%. Try again.',
                                'todo'    => 'Required course. Not started yet.',
                                'soon'    => 'Certificate expires ' . ($t['left'] === 0 ? 'today' : 'in ' . $t['left'] . ' day' . ($t['left'] === 1 ? '' : 's')) . ', on ' . $fmt($t['validTo']) . '.',
                            ][$s];
                        ?>
                            <div class="ml-todo">
                                <div class="ico <?php echo $ico[0]; ?>"><i class="bi <?php echo $ico[1]; ?>"></i></div>
                                <div class="what"><b><?php echo $h($t['c']['coursename']); ?><?php if ($t['req']): ?><span class="ml-req">Required</span><?php endif; ?></b><span><?php echo $h($why); ?></span></div>
                                <a class="ml-go <?php echo $s === 'soon' ? 'soft' : ''; ?>" href="<?php echo $h($courseLink($t['c']['courseid'])); ?>"><?php echo $s === 'todo' ? 'Start' : ($s === 'soon' ? 'Renew' : 'Retake'); ?> <i class="bi bi-arrow-right"></i></a>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <div class="d-flex align-items-center mb-2">
                    <h2 style="font-size:17px;font-weight:600;margin:0">My courses</h2>
                    <a href="iexplore.php" class="ms-auto" style="font-size:14px;font-weight:500">Browse all courses <i class="bi bi-arrow-right"></i></a>
                </div>
                <?php if (!$mine): ?>
                    <div class="ml-card ml-empty"><i class="bi bi-mortarboard"></i>You have not taken any courses yet. <a href="iexplore.php">Find a course on iExplore</a></div>
                <?php else: ?>
                    <div class="ml-grid">
                        <?php foreach ($mine as $m):
                            $c = $m['c']; $s = $m['state']; $last = $m['last']; $pass = (float)$c['passingmarks']; ?>
                            <article class="ml-card ml-course">
                                <div class="top">
                                    <div><div class="name"><?php echo $h($c['coursename']); ?><?php if ($m['req']): ?><span class="ml-req">Required</span><?php endif; ?></div>
                                        <div class="id"><?php echo $h($c['courseid']); ?><?php echo (int)$c['validity'] ? ' · valid ' . (int)$c['validity'] . ' year' . ((int)$c['validity'] === 1 ? '' : 's') : ''; ?></div></div>
                                    <?php echo $chip($s); ?>
                                </div>
                                <?php if ($last): $sc = (float)$last['score']; ?>
                                    <div class="ml-score">Last score <b><?php echo rtrim(rtrim(number_format($sc, 2), '0'), '.'); ?>%</b> · pass mark <?php echo rtrim(rtrim(number_format($pass, 2), '0'), '.'); ?>% · <?php echo $fmt($last['timestamp']); ?>
                                        <div class="ml-bar" title="Pass mark <?php echo $pass; ?>%"><i class="<?php echo $sc >= $pass ? '' : 'fail'; ?>" style="width:<?php echo max(2, min(100, $sc)); ?>%"></i><s style="left:calc(<?php echo min(100, $pass); ?>% - 1px)"></s></div></div>
                                <?php else: ?>
                                    <div class="ml-score">Required course. You have not taken it yet.</div>
                                <?php endif; ?>
                                <?php if ($m['validTo']): ?>
                                    <div class="ml-valid <?php echo $s === 'expired' ? 'bad' : ($s === 'soon' ? 'warn' : ''); ?>"><span><?php echo $s === 'expired' ? 'Expired on' : 'Valid until'; ?> <b><?php echo $fmt($m['validTo']); ?></b></span>
                                        <span><?php echo $s === 'expired' ? '' : ($m['left'] > 60 ? round($m['left'] / 30) . ' months left' : $m['left'] . ' days left'); ?></span></div>
                                    <?php if ($s === 'failed' || ($m['lastPass'] && $last && $m['lastPass']['timestamp'] !== $last['timestamp'])): ?>
                                        <div class="ml-score" style="margin-top:-6px">Passed on <?php echo $fmt($m['lastPass']['timestamp']); ?>; the certificate counts from then.</div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <div class="foot">
                                    <?php if (in_array($s, ['todo', 'failed', 'expired', 'soon'], true)): ?>
                                        <a class="ml-go <?php echo $s === 'soon' ? 'soft' : ''; ?>" href="<?php echo $h($courseLink($c['courseid'])); ?>"><?php echo $s === 'todo' ? 'Start' : ($s === 'soon' ? 'Renew' : 'Retake'); ?></a>
                                    <?php else: ?>
                                        <a class="ml-go soft" href="<?php echo $h($courseLink($c['courseid'])); ?>">Open course</a>
                                    <?php endif; ?>
                                    <?php if ($m['tries'] > 0): ?>
                                        <details><summary><?php echo $m['tries']; ?> attempt<?php echo $m['tries'] === 1 ? '' : 's'; ?></summary>
                                            <ul><?php foreach (array_slice($m['a'], 0, 8) as $a): $ok = (float)$a['score'] >= $pass; ?>
                                                    <li><span><?php echo date('j M Y, g:i a', strtotime($a['timestamp'])); ?></span><span class="<?php echo $ok ? 'p' : 'f'; ?>"><?php echo (float)$a['score']; ?>% <?php echo $ok ? 'pass' : 'fail'; ?></span></li>
                                                <?php endforeach; ?></ul>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            <?php else: /* team */ ?>
                <div class="ml-card">
                    <form method="get" action="my_learning.php" class="ml-filters <?php echo $isOM ? 'om' : ''; ?>" id="mlFilters">
                        <input type="hidden" name="view" value="team">
                        <?php if ($f['cstat']): ?><input type="hidden" name="cstat" value="<?php echo $h($f['cstat']); ?>"><?php endif; ?>
                        <div><label for="mlWho">Person</label>
                            <select id="mlWho" name="who" style="width:100%"><?php if ($f['who'] !== ''): ?><option value="<?php echo $h($f['who']); ?>" selected><?php echo $h($whoName . ' - ' . $f['who']); ?></option><?php endif; ?></select></div>
                        <div><label for="mlCourse">Course</label>
                            <select id="mlCourse" name="course" style="width:100%"><?php if ($f['course'] !== ''): ?><option value="<?php echo $h($f['course']); ?>" selected><?php echo $h($f['course'] . ' - ' . $courseName); ?></option><?php endif; ?></select></div>
                        <?php if ($isAdmin): ?>
                            <div><label for="mlAstat">Associate status</label>
                                <select class="form-select" id="mlAstat" name="astat"><option value="">Any</option><?php foreach ($statuses as $st): ?><option <?php echo $f['astat'] === $st ? 'selected' : ''; ?>><?php echo $h($st); ?></option><?php endforeach; ?></select></div>
                        <?php endif; ?>
                        <div class="d-flex gap-2"><button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Show</button>
                            <?php if ($hasFilter): ?><a class="btn btn-light" href="my_learning.php?view=team">Clear</a><?php endif; ?></div>
                    </form>
                    <?php if ($isOM): ?><div class="text-muted mt-2" style="font-size:13px">You see yourself and the people who report to you. When you pick a course, only active associates are listed.</div><?php endif; ?>
                    <?php if ($isAdmin && !$hasFilter): ?>
                        <div class="ml-presets"><span class="text-muted" style="font-size:13px;align-self:center">Quick views:</span>
                            <a class="ml-preset" href="<?php echo $h($teamUrl(['astat' => 'Active', 'cstat' => 'soon'])); ?>"><i class="bi bi-hourglass-split"></i> Expiring soon, active people</a>
                            <a class="ml-preset" href="<?php echo $h($teamUrl(['astat' => 'Active', 'cstat' => 'expired'])); ?>"><i class="bi bi-patch-exclamation"></i> Expired, active people</a>
                            <a class="ml-preset" href="<?php echo $h($teamUrl(['astat' => 'Active', 'cstat' => 'failed'])); ?>"><i class="bi bi-x-circle"></i> Not passed, active people</a>
                            <a class="ml-preset" href="iexplore_defaulters.php"><i class="bi bi-list-check"></i> Missing required courses</a></div>
                    <?php endif; ?>
                </div>

                <?php if ($isAdmin && !$hasFilter): ?>
                    <div class="ml-card ml-empty"><i class="bi bi-funnel"></i>Pick a person, a course or a quick view to see results.</div>
                <?php else: ?>
                    <div class="ml-card">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <div class="ml-presets m-0">
                                <a class="ml-preset <?php echo $f['cstat'] === '' ? 'on' : ''; ?>" href="<?php echo $h($teamUrl(['cstat' => ''])); ?>">All <span class="n"><?php echo array_sum($counts); ?></span></a>
                                <?php foreach (['valid' => 'Certified', 'soon' => 'Expiring soon', 'expired' => 'Expired', 'failed' => 'Not passed'] as $k => $lab): ?>
                                    <a class="ml-preset <?php echo $f['cstat'] === $k ? 'on' : ''; ?>" href="<?php echo $h($teamUrl(['cstat' => $k])); ?>"><?php echo $lab; ?> <span class="n"><?php echo $counts[$k]; ?></span></a>
                                <?php endforeach; ?>
                            </div>
                            <div class="ml-find"><i class="bi bi-search"></i><input type="search" id="mlFind" placeholder="Filter these results" aria-label="Filter results"></div>
                        </div>
                        <div class="text-muted my-2" style="font-size:13px"><?php echo count($lines); ?> result<?php echo count($lines) === 1 ? '' : 's'; ?> · <?php echo $people; ?> <?php echo $people === 1 ? 'person' : 'people'; ?></div>
                        <?php if (!$lines): ?>
                            <div class="ml-empty"><i class="bi bi-search"></i>No results for these filters.</div>
                        <?php else: ?>
                            <table class="ml-table" id="mlTable">
                                <thead><tr><th data-k="0">Person</th><th data-k="1">Course</th><th data-k="2">Last score</th><th data-k="3">Certificate</th><th data-k="4">Status</th></tr></thead>
                                <tbody>
                                    <?php $i = 0; foreach ($lines as $l): $r = $l['r']; $last = $l['last']; $i++; ?>
                                        <tr data-s="<?php echo $h(strtolower($r['fullname'] . ' ' . $r['associatenumber'] . ' ' . $r['coursename'] . ' ' . $r['courseid'])); ?>"
                                            data-v="<?php echo $h(json_encode([$r['fullname'], $r['coursename'], (float)$last['score'], $l['validTo'] ? strtotime($l['validTo']) : 0, array_search($l['state'], array_keys(ML_STATES))])); ?>" <?php echo $i > 200 ? 'hidden data-later' : ''; ?>>
                                            <td><a href="<?php echo $h($teamUrl(['who' => $r['associatenumber'], 'course' => '', 'cstat' => ''])); ?>"><?php echo $h($r['fullname']); ?></a>
                                                <div class="sub"><?php echo $h($r['associatenumber']); ?><?php echo $r['filterstatus'] !== 'Active' ? ' · ' . $h($r['filterstatus']) : ''; ?></div></td>
                                            <td><?php echo $h($r['coursename']); ?><?php if (in_array($r['is_mandatory'], ['t', true], true)): ?><span class="ml-req">Required</span><?php endif; ?><div class="sub"><?php echo $h($r['courseid']); ?></div></td>
                                            <td><?php echo (float)$last['score']; ?>%<div class="sub"><?php echo $fmt($last['timestamp']); ?><?php echo $l['tries'] > 1 ? ' · ' . $l['tries'] . ' attempts' : ''; ?></div></td>
                                            <td><?php if ($l['validTo']): ?><?php echo $l['state'] === 'expired' ? 'Expired ' : 'Until '; ?><?php echo $fmt($l['validTo']); ?>
                                                    <div class="sub"><?php echo $l['state'] === 'expired' ? 'passed ' . $fmt($l['lastPass']['timestamp']) : ($l['left'] . ' days left'); ?></div><?php else: ?><span class="sub">No certificate</span><?php endif; ?></td>
                                            <td class="st"><?php echo $chip($l['state']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if (count($lines) > 200): ?><div class="ml-more"><button type="button" class="btn btn-light btn-sm" id="mlMore">Show all <?php echo count($lines); ?></button></div><?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($view === 'team'): ?>
        <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
        <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
        <script>
            (function() {
                if (window.jQuery && jQuery.fn.select2) {
                    const s2 = (sel, url, ph, extra) => jQuery(sel).select2({
                        theme: 'bootstrap-5', placeholder: ph, allowClear: true, width: '100%', minimumInputLength: 1,
                        ajax: { url, dataType: 'json', delay: 250, data: (p) => Object.assign({ q: p.term }, extra || {}), processResults: (d) => ({ results: d.results || d }) }
                    });
                    s2('#mlWho', 'fetch_associates.php', 'Name or number', { restrictToSupervisor: <?php echo $isOM ? 'true' : 'false'; ?> });
                    s2('#mlCourse', 'fetch_courses.php', 'Course name');
                }
                const tb = document.querySelector('#mlTable tbody'); if (!tb) return;
                const rows = [...tb.rows];
                document.getElementById('mlMore')?.addEventListener('click', (e) => { rows.forEach(r => { r.hidden = false; delete r.dataset.later; }); e.target.remove(); });
                document.getElementById('mlFind').addEventListener('input', (e) => {
                    const w = e.target.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    rows.forEach(r => { r.hidden = (w.length ? !w.every(x => r.dataset.s.includes(x)) : 'later' in r.dataset); });
                });
                let dir = 1, last = -1;
                document.querySelectorAll('#mlTable th[data-k]').forEach(th => th.addEventListener('click', () => {
                    const k = +th.dataset.k; dir = last === k ? -dir : 1; last = k;
                    rows.sort((a, b) => { const x = JSON.parse(a.dataset.v)[k], y = JSON.parse(b.dataset.v)[k]; return (typeof x === 'number' ? x - y : String(x).localeCompare(String(y))) * dir; }).forEach(r => tb.appendChild(r));
                    document.querySelectorAll('#mlTable th').forEach(t => t.textContent = t.textContent.replace(/ [▲▼]$/, ''));
                    th.textContent += dir > 0 ? ' ▲' : ' ▼';
                }));
            })();
        </script>
    <?php endif; ?>
</body>

</html>
