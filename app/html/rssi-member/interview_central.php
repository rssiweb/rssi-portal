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

// The applicant profile link follows the Access Panel: shown only to roles that may open applicant_profile.php
require_once __DIR__ . '/config/menu_config.php';
$canProfile = class_exists('MenuConfig') ? MenuConfig::canAccessPage('applicant_profile.php') : (($role ?? '') === 'Admin');

/*
 * Interview Central: every technical and HR interview in one agenda, one row per interview (not per applicant).
 * Filters live in the address so a view can be bookmarked. Opening a row goes to technical_interview.php / hr_interview.php,
 * where the assessment is filled in, or the interview rescheduled / marked incomplete / no-show (util/interview_outcome.php).
 */

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);
$today = date('Y-m-d');
$now = time();

// ---------------------------------------------------------------- Filters
$view = ($_GET['view'] ?? '') === 'attention' ? 'attention' : (!empty($_GET['any']) ? 'any' : 'range');
$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : $today;
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : $from;
if ($from > $to) [$from, $to] = [$to, $from];
// Searching for an applicant looks across all dates, so nobody misses an interview because of the date boxes
if ($q !== '' && $view === 'range') $view = 'any';
// Calendar view (cal=1) draws itself in the browser and asks this page for its interviews (ajax=list&from&to)
$cal = !empty($_GET['cal']);
$ajax = ($_GET['ajax'] ?? '') === 'list';
if ($ajax) {
    $view = 'range';
    $q = '';
    if ((strtotime($to) - strtotime($from)) / 86400 > 62) $to = date('Y-m-d', strtotime("$from +62 days"));
}
$mine = false;   // "Mine" is a tab over the loaded list

$presets = [
    'Today' => [$today, $today],
    'Tomorrow' => [date('Y-m-d', strtotime('+1 day')), date('Y-m-d', strtotime('+1 day'))],
    'Next 7 days' => [$today, date('Y-m-d', strtotime('+6 days'))],
    'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), $today],
    'This month' => [date('Y-m-01'), date('Y-m-t')],
];
$link = function (array $set = [], array $drop = []) {
    $qs = array_merge($_GET, $set);
    foreach ($drop as $d) unset($qs[$d]);
    $qs = array_filter($qs, fn($v) => $v !== '' && $v !== null);
    return 'interview_central.php' . ($qs ? '?' . http_build_query($qs) : '');
};

// ---------------------------------------------------------------- Load
$T = "NULLIF(s.tech_interview_schedule::text, '')::timestamp";
$H = "NULLIF(s.hr_interview_schedule::text, '')::timestamp";
$where = ["COALESCE(s.is_active, true)", "($T IS NOT NULL OR $H IS NOT NULL)"];
$params = [];
if ($view === 'range') {
    $params[] = $from;
    $params[] = $to;
    $where[] = "(($T)::date BETWEEN $1::date AND $2::date OR ($H)::date BETWEEN $1::date AND $2::date)";
} elseif ($view === 'attention') {
    // still waiting: scheduled and the time has passed with no assessment, or incomplete and waiting for a date
    $where[] = "s.application_status IN ('Technical Interview Scheduled', 'Technical Interview Incomplete', 'HR Interview Scheduled', 'HR Interview Incomplete')";
}
if ($q !== '') {
    $params[] = '%' . $q . '%';
    $n = count($params);
    $where[] = "(s.application_number ILIKE \$$n OR s.applicant_name ILIKE \$$n OR s.telephone::text ILIKE \$$n OR s.email ILIKE \$$n)";
}
$hasWho = (function () use ($con) {
    $r = pg_query($con, "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'signup' AND column_name IN ('tech_interviewer', 'hr_interviewer')");
    return $r && (int)pg_fetch_result($r, 0, 0) === 2;
})();
$who = $hasWho ? 's.tech_interviewer, s.hr_interviewer' : 'NULL::text AS tech_interviewer, NULL::text AS hr_interviewer';
$res = pg_query_params($con, "
    SELECT s.application_number, s.applicant_name, s.telephone, s.association, s.post_select, s.application_status,
           s.tech_interview_schedule, s.hr_interview_schedule, s.online_interview_initiated, s.skip_tech_interview, $who,
           ol.name AS branch_name,
           EXISTS (SELECT 1 FROM interview i WHERE i.application_number = s.application_number) AS tech_done,
           (SELECT hi.hr_interview_status FROM hr_interview hi WHERE hi.application_number = s.application_number LIMIT 1) AS hr_status
    FROM signup s
    LEFT JOIN office_locations ol ON ol.id::text = s.branch::text
    WHERE " . implode(' AND ', $where) . "
    ORDER BY GREATEST($T, $H) " . ($view === 'any' ? 'DESC' : 'ASC') . " NULLS LAST
    LIMIT 400", $params);
$apps = $res ? (pg_fetch_all($res) ?: []) : [];
$capped = count($apps) === 400;

// Interviewer names
$names = [];
$ids = [];
foreach ($apps as $a) foreach (['tech_interviewer', 'hr_interviewer'] as $c) if (!empty($a[$c]) && strpos($a[$c], 'role:') !== 0) $ids[$a[$c]] = true;
if ($ids) {
    $r = pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
        ['{' . implode(',', array_map(fn($i) => '"' . str_replace('"', '', $i) . '"', array_keys($ids))) . '}']);
    while ($r && ($m = pg_fetch_assoc($r))) $names[$m['associatenumber']] = $m['fullname'];
}
$whoLabel = function ($v) use ($names) {
    if ($v === null || $v === '') return ['Admin', 'Not assigned, so Admin takes it'];
    if (strpos($v, 'role:') === 0) return ['Any ' . substr($v, 5), 'Anyone with this role'];
    return [$names[$v] ?? $v, $v];
};

// State of one interview: [label, pill class, group]  group: open | attention | done | closed
$afterTech = ['Technical Interview Completed', 'HR Interview Scheduled', 'HR Interview Incomplete', 'Recommended', 'Not Recommended', 'On Hold', 'Offer Extended', 'Offer Not Extended', 'Joined'];
$state = function (array $a, string $round, int $t) use ($afterTech, $now) {
    $st = (string)$a['application_status'];
    $hasHr = !empty($a['hr_interview_schedule']);
    $closedHere = $round === 'tech' ? !$hasHr : $hasHr;
    if ($st === 'No-Show' && $closedHere) return ['No-show', 'bad', 'closed'];
    if ($st === 'Interview Not Completed' && $closedHere) return ['Not completed', 'bad', 'closed'];
    if ($st === 'Cancelled') return ['Cancelled', 'muted', 'closed'];
    $sched = $round === 'tech' ? 'Technical Interview Scheduled' : 'HR Interview Scheduled';
    $inc = $round === 'tech' ? 'Technical Interview Incomplete' : 'HR Interview Incomplete';
    if ($st === $inc) return ['Incomplete · needs a date', 'wait', 'attention'];
    if ($round === 'tech') {
        if ($a['tech_done'] === 't') return ['Assessed', 'ok', 'done'];
        if (in_array($st, $afterTech, true)) return ['Completed', 'ok', 'done'];
    } else {
        if (in_array($a['hr_status'], ['Recommended', 'Not Recommended'], true)) return [$a['hr_status'], $a['hr_status'] === 'Recommended' ? 'ok' : 'bad', 'done'];
        if ($st === 'On Hold' || $a['hr_status'] === 'On Hold') return ['On hold', 'wait', 'attention'];
        if (in_array($st, ['Recommended', 'Not Recommended', 'Offer Extended', 'Offer Not Extended', 'Joined'], true)) return ['Completed', 'ok', 'done'];
    }
    if ($round === 'hr' && in_array($st, ['Technical Interview Scheduled', 'Technical Interview Incomplete'], true)) return ['After the technical interview', 'muted', 'open'];
    if ($st === $sched) {
        if ($t < strtotime(date('Y-m-d'))) return ['Overdue · not assessed', 'bad', 'attention'];
        if ($t < $now) return ['Due · to assess', 'wait', 'attention'];
        return ['Scheduled', 'info', 'open'];
    }
    return [$st ?: '–', 'muted', 'closed'];
};

// Who sees what: Admin sees every interview. Everyone else sees only interviews given to them by name or to their role;
// interviews not given to anyone go to Admin and are not shown to others. (Page access itself is unchanged.)
$isAdmin = ($role ?? '') === 'Admin';
$canSee = fn($assigned) => $isAdmin || ($assigned !== '' && ($assigned === (string)$associatenumber || $assigned === 'role:' . ($role ?? '')));
$seeSql = function ($col) use ($isAdmin, $hasWho, $con, $associatenumber, $role) {
    if ($isAdmin) return 'true';
    if (!$hasWho) return 'false';
    $me = pg_escape_literal($con, (string)$associatenumber);
    $myRole = pg_escape_literal($con, 'role:' . ($role ?? ''));
    return "(s.$col = $me OR s.$col = $myRole)";
};

// One row per interview
$rows = [];
foreach ($apps as $a) {
    foreach (['tech' => 'tech_interview_schedule', 'hr' => 'hr_interview_schedule'] as $round => $col) {
        $t = !empty($a[$col]) ? strtotime($a[$col]) : false;
        if (!$t) continue;
        if ($round === 'tech' && ($a['skip_tech_interview'] ?? '') === 't') continue;
        $d = date('Y-m-d', $t);
        if ($view === 'range' && ($d < $from || $d > $to)) continue;
        [$label, $pill, $group] = $state($a, $round, $t);
        if ($view === 'attention' && $group !== 'attention') continue;
        $assigned = (string)($a[$round === 'tech' ? 'tech_interviewer' : 'hr_interviewer'] ?? '');
        if (!$canSee($assigned)) continue;
        $isMine = ($assigned !== '' && ($assigned === (string)$associatenumber || $assigned === 'role:' . ($role ?? '')))
            || ($assigned === '' && ($role ?? '') === 'Admin');
        if ($mine && !$isMine) continue;
        $online = $round === 'hr' || ($a['online_interview_initiated'] ?? '') === 't';
        $rows[] = $a + ['round' => $round, 't' => $t, 'day' => $d, 'label' => $label, 'pill' => $pill, 'group' => $group,
                        'who' => $whoLabel($assigned), 'mine' => $isMine, 'online' => $online];
    }
}
usort($rows, fn($x, $y) => $view === 'any' ? $y['t'] <=> $x['t'] : $x['t'] <=> $y['t']);

// Summary for this view, and what is waiting anywhere
// Calendar data
if ($ajax) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $out = [];
    foreach ($rows as $r) {
        $kind = $r['round'] === 'hr' ? 'HR interview' : ((($r['association'] ?? '') === 'Employee' && ($r['post_select'] ?? '') === 'Faculty') ? 'Test and demo class' : 'Technical interview');
        $out[] = [
            'id' => $r['round'] . ':' . $r['application_number'],
            'start' => date('Y-m-d H:i', $r['t']),
            'end' => date('Y-m-d H:i', $r['t'] + ($r['round'] === 'hr' ? 30 : 60) * 60),
            'round' => $r['round'], 'kind' => $kind,
            'name' => (string)$r['applicant_name'], 'app' => (string)$r['application_number'], 'phone' => (string)$r['telephone'],
            'role' => trim(($r['association'] ?? '') . (($r['post_select'] ?? '') !== '' ? ' · ' . $r['post_select'] : ''), ' ·'),
            'where' => $r['online'] ? 'Online' : ($r['branch_name'] ?: 'At the centre'),
            'who' => $r['who'][0], 'mine' => $r['mine'],
            'label' => $r['label'], 'pill' => $r['pill'], 'group' => $r['group'],
            'page' => ($r['round'] === 'tech' ? 'technical_interview.php' : 'hr_interview.php') . '?applicationNumber_verify=' . rawurlencode($r['application_number']),
            'profile' => $canProfile ? 'applicant_profile.php?application_number=' . rawurlencode($r['application_number']) : '',
        ];
    }
    echo json_encode(['events' => $out, 'capped' => $capped]);
    exit;
}

$cnt = ['all' => count($rows), 'today' => 0, 'attention' => 0, 'open' => 0, 'tech' => 0, 'hr' => 0, 'done' => 0, 'mine' => 0];
foreach ($rows as $r) {
    if ($r['day'] === $today) $cnt['today']++;
    if ($r['group'] === 'attention') $cnt['attention']++;
    if ($r['group'] === 'done') $cnt['done']++;
    if ($r['group'] === 'open') $cnt['open']++;
    $cnt[$r['round']]++;
    if ($r['mine']) $cnt['mine']++;
}
$seeT = $seeSql('tech_interviewer');
$seeH = $seeSql('hr_interviewer');
$res = pg_query($con, "
    SELECT COUNT(*) FILTER (WHERE (s.application_status = 'Technical Interview Scheduled' AND $T < NOW()::timestamp AND $seeT AND NOT EXISTS (SELECT 1 FROM interview i WHERE i.application_number = s.application_number))
                              OR (s.application_status = 'HR Interview Scheduled' AND $H < NOW()::timestamp AND $seeH)) AS to_assess,
           COUNT(*) FILTER (WHERE (s.application_status = 'Technical Interview Incomplete' AND $seeT) OR (s.application_status = 'HR Interview Incomplete' AND $seeH)) AS need_date,
           COUNT(*) FILTER (WHERE (s.application_status = 'Technical Interview Scheduled' AND ($T)::date = CURRENT_DATE AND $seeT)
                              OR (s.application_status = 'HR Interview Scheduled' AND ($H)::date = CURRENT_DATE AND $seeH)) AS today_open
    FROM signup s WHERE COALESCE(s.is_active, true)");
$g = $res ? pg_fetch_assoc($res) : ['to_assess' => 0, 'need_date' => 0, 'today_open' => 0];

$dayTitle = function ($d) use ($today) {
    if ($d === $today) return 'Today';
    if ($d === date('Y-m-d', strtotime('+1 day'))) return 'Tomorrow';
    if ($d === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('l', strtotime($d));
};
$rangeLabel = $from === $to ? date('d M Y', strtotime($from)) : date('d M', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));
?>
<!doctype html>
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
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .ic-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ic-filters { display: flex; flex-wrap: wrap; gap: 10px 12px; align-items: flex-end; padding: 14px 16px; }
        .ic-filters .form-control { width: auto; }
        .ic-filters .grow { flex: 1 1 220px; }
        .ic-filters .grow .form-control { width: 100%; }
        .ic-filters .hint { font-size: .74rem; color: var(--rm-brand); margin-top: 3px; min-height: 1em; }
        .ic-presets { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 0 16px 14px; }
        .ic-presets a.p { font-size: .8rem; font-weight: 600; color: #475569; background: #f3f5f8; border-radius: 16px; padding: 3px 11px; text-decoration: none; }
        .ic-presets a.p:hover, .ic-presets a.p.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ic-viewseg { margin-left: auto; display: inline-flex; background: #f3f5f8; border-radius: 9px; padding: 3px; }
        .ic-viewseg a { padding: 3px 11px; border-radius: 7px; font-size: .8rem; font-weight: 600; color: #5f6368; text-decoration: none; }
        .ic-viewseg a.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .ic-tabs { display: flex; flex-wrap: wrap; gap: 2px; padding: 0 12px; border-bottom: 1px solid var(--rm-line); }
        .ic-tabs button { border: 0; background: none; padding: 10px 10px 9px; font-size: .86rem; font-weight: 600; color: var(--rm-sub); border-bottom: 2px solid transparent; }
        .ic-tabs button:hover { color: var(--rm-ink); }
        .ic-tabs button.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .ic-tabs .n { font-weight: 500; color: #94a3b8; margin-left: 3px; }
        .ic-tabs .find { margin-left: auto; display: flex; align-items: center; padding: 6px 0; }
        .ic-tabs .find input { width: 210px; font-size: .86rem; }
        .ic-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        .ic-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .ic-table td { padding: 10px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; white-space: nowrap; }
        .ic-table tr > :first-child { padding-left: 16px; }
        .ic-table tr > :last-child { padding-right: 16px; }
        .ic-table tbody tr.it:hover td { background: #f8faff; }
        .ic-table tr.day td { background: var(--rm-soft); font-size: .8rem; font-weight: 700; color: #334155; padding: 7px 16px; }
        .ic-table tr.day .c { font-weight: 500; color: var(--rm-sub); }
        .ic-table tr.day.today td { background: var(--rm-brand-soft); color: #1d4ab0; }
        .ic-time { font-weight: 700; color: var(--rm-ink); white-space: nowrap; }
        .ic-name { font-weight: 600; color: var(--rm-ink); text-decoration: none; }
        a.ic-name:hover { color: var(--rm-brand); }   /* only a real link changes colour */
        .ic-sub { font-size: .77rem; color: var(--rm-sub); }
        .ic-round { display: inline-flex; align-items: center; gap: 4px; font-size: .82rem; font-weight: 600; color: #475569; }
        .ic-round i { color: #94a3b8; }
        .ic-me { font-size: .7rem; font-weight: 700; color: var(--rm-brand); background: var(--rm-brand-soft); border-radius: 6px; padding: 0 5px; margin-left: 4px; }
        .ic-note { padding: 10px 16px; font-size: .82rem; color: var(--rm-sub); border-top: 1px solid var(--rm-line); }
        .rm .rm-stat { text-decoration: none; color: inherit; }
        .rm a.rm-stat:hover { border-color: #c3cfe2; }
        /* ---------- Calendar (same look as interview_slots.php) */
        :root { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; --c-hour: 52px; }
        .cal { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; padding: 16px; align-items: start; }
        @media (max-width: 991px) { .cal { grid-template-columns: minmax(0, 1fr); } }
        .cal-side { display: flex; flex-direction: column; gap: 14px; }
        .mini-top { display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 14px; padding: 0 4px 6px; }
        .mini-top button, .cal-nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
        .mini-top button:hover, .cal-nav button:hover { background: #f1f3f4; }
        .mini { display: grid; grid-template-columns: repeat(7, 1fr); text-align: center; row-gap: 2px; }
        .mini .dh { font-size: 11px; color: var(--c-sub); padding: 2px 0; }
        .mini button { border: 0; background: none; height: 30px; width: 30px; margin: 0 auto; border-radius: 50%; font-size: 12px; color: #3c4043; position: relative; padding: 0; }
        .mini button.out { color: #b0b5bd; }
        .mini button:hover { background: #f1f3f4; }
        .mini button.inrange { background: #e8f0fe; border-radius: 0; width: 100%; }
        .mini button.today { color: #fff; background: var(--c-blue); border-radius: 50%; width: 30px; }
        .mini button.sel { box-shadow: inset 0 0 0 2px var(--c-blue); }
        .mini button .d { position: absolute; bottom: 2px; left: 50%; transform: translateX(-50%); width: 5px; height: 5px; border-radius: 50%; background: #1a73e8; }
        .mini button.today .d { background: #fff; }
        .side-box { border-top: 1px solid var(--c-line); padding-top: 12px; font-size: 13px; }
        .side-box h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 8px; }
        .side-box .form-check { margin-bottom: 4px; }
        .stat { display: flex; justify-content: space-between; padding: 3px 0; }
        .stat b { font-weight: 600; }
        .lg { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; }
        .lg i { width: 12px; height: 12px; border-radius: 3px; display: inline-block; border-left: 3px solid; }
        .cal-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 10px; }
        .cal-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 5px 14px; font-weight: 500; color: #3c4043; }
        .cal-bar .today:hover { background: #f8f9fa; }
        .cal-nav { display: flex; }
        .cal-title { font-size: 20px; font-weight: 500; color: #3c4043; margin: 0 6px 0 2px; white-space: nowrap; }
        .seg { margin-left: auto; display: inline-flex; border: 1px solid #dadce0; border-radius: 6px; overflow: hidden; }
        .seg button { border: 0; background: #fff; padding: 5px 14px; font-size: 14px; color: #3c4043; }
        .seg button + button { border-left: 1px solid #dadce0; }
        .seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
        .cal-main { background: #fff; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; position: relative; min-height: 420px; }
        .cal-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: ld 1s linear infinite; display: none; }
        .cal-main.busy .cal-loading { display: block; }
        @keyframes ld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        .tg-head { display: grid; border-bottom: 1px solid var(--c-line); }
        .tg-head .gut { border-right: 1px solid var(--c-line); }
        .tg-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; }
        .tg-dh:first-of-type { border-left: 0; }
        .tg-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
        .tg-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
        .tg-dh:hover .n { background: #f1f3f4; }
        .tg-dh.today .w { color: var(--c-blue); }
        .tg-dh.today .n { background: var(--c-blue); color: #fff; }
        .tg-body { display: grid; overflow-y: auto; max-height: calc(100vh - 250px); min-height: 380px; position: relative; }
        .tg-hours { border-right: 1px solid var(--c-line); }
        .tg-hours div { height: var(--c-hour); font-size: 10.5px; color: var(--c-sub); text-align: right; padding-right: 6px; transform: translateY(-7px); }
        .tg-col { position: relative; border-left: 1px solid var(--c-line); background-image: linear-gradient(var(--c-line) 1px, transparent 1px); background-size: 100% var(--c-hour); }
        .tg-col:first-of-type { border-left: 0; }
        .tg-col.past { background-color: #fafbfc; }
        .ev { position: absolute; left: 2px; right: 2px; border-radius: 6px; padding: 3px 6px; font-size: 11.5px; line-height: 1.25; overflow: hidden; cursor: pointer; border-left: 3px solid; box-shadow: 0 0 0 1px #fff; transition: transform .08s, box-shadow .08s; }
        .ev:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); z-index: 3; }
        .ev .t { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ev .b { opacity: .85; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .k-info { background: #e8f0fe; border-color: #1a73e8 !important; color: #174ea6; }
        .k-ok { background: #e6f4ea; border-color: #1e8e3e !important; color: #0d652d; }
        .k-wait { background: #fef7e0; border-color: #f9ab00 !important; color: #7a5600; }
        .k-bad { background: #fce8e6; border-color: #d93025 !important; color: #a50e0e; }
        .k-muted { background: #f1f3f4; border-color: #9aa0a6 !important; color: #5f6368; }
        .now-line { position: absolute; left: 0; right: 0; height: 2px; background: #d93025; z-index: 4; pointer-events: none; }
        .now-line::before { content: ''; position: absolute; left: -5px; top: -4px; width: 10px; height: 10px; border-radius: 50%; background: #d93025; }
        .mg-head, .mg { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .mg-head div { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
        .mg-cell { min-height: 110px; border-right: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); padding: 4px; cursor: pointer; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .mg-cell:nth-child(7n) { border-right: 0; }
        .mg-cell:hover { background: #f8fafd; }
        .mg-cell.out { background: #fafbfc; }
        .mg-cell.out .dn { color: #b0b5bd; }
        .mg-cell .dn { font-size: 12px; font-weight: 500; text-align: center; width: 24px; height: 24px; line-height: 24px; border-radius: 50%; margin: 0 auto 2px; }
        .mg-cell.today .dn { background: var(--c-blue); color: #fff; }
        .mg-ev { font-size: 11px; border-radius: 4px; padding: 1px 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #3c4043; }
        .mg-ev .dot, .sc-ev .dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 4px; vertical-align: 0; }
        .dot.k-info { background: #1a73e8; } .dot.k-ok { background: #1e8e3e; } .dot.k-wait { background: #f9ab00; } .dot.k-bad { background: #d93025; } .dot.k-muted { background: #9aa0a6; }
        .mg-ev:hover { background: #f1f3f4; }
        .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
        .mg-more:hover { background: #f1f3f4; }
        .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
        .sc-day:last-child { border-bottom: 0; }
        .sc-date { cursor: pointer; }
        .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
        .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
        .sc-date.today .n { color: var(--c-blue); }
        .sc-list { display: flex; flex-direction: column; gap: 2px; }
        .sc-ev { display: flex; align-items: center; gap: 10px; padding: 5px 8px; border-radius: 6px; cursor: pointer; font-size: 13.5px; }
        .sc-ev:hover { background: #f1f3f4; }
        .sc-ev .tm { width: 80px; flex: 0 0 auto; color: #3c4043; }
        .sc-ev .nm { font-weight: 500; color: #3c4043; }
        .sc-ev .br { color: var(--c-sub); flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .empty { text-align: center; color: var(--c-sub); padding: 60px 20px; }
        .empty i { font-size: 36px; display: block; margin-bottom: 6px; color: #c4c8ce; }
        .ev-dl { display: grid; grid-template-columns: 110px 1fr; gap: 6px 12px; font-size: .9rem; margin: 0; }
        .ev-dl dt { color: var(--rm-sub); font-weight: 500; }
        .ev-dl dd { margin: 0; }
        @media (max-width: 900px) {
            .rm .rm-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .ic-table .hide-sm { display: none; }
            .ic-tabs .find { margin-left: 0; width: 100%; }
            .ic-tabs .find input { width: 100%; }
            .ic-viewseg { margin-left: 0; }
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
            <!-- What is waiting, anywhere (only interviews this person can see) -->
            <div class="rm-stats">
                <a class="rm-stat hl" href="<?php echo $h($link(['from' => $today, 'to' => $today], ['view', 'any', 'q', 'cal'])); ?>">
                    <i class="bi bi-calendar-day"></i><div class="k">Still to happen today</div><div class="v"><?php echo (int)$g['today_open']; ?></div><div class="n">Scheduled for today, not yet assessed</div>
                </a>
                <a class="rm-stat" href="<?php echo $h($link(['view' => 'attention'], ['any', 'from', 'to', 'q', 'cal'])); ?>">
                    <i class="bi bi-clipboard-x"></i><div class="k">Waiting for assessment</div><div class="v"><?php echo (int)$g['to_assess']; ?></div><div class="n">Time has passed, nothing submitted</div>
                </a>
                <a class="rm-stat" href="<?php echo $h($link(['view' => 'attention'], ['any', 'from', 'to', 'q', 'cal'])); ?>">
                    <i class="bi bi-hourglass-split"></i><div class="k">Needs a new date</div><div class="v"><?php echo (int)$g['need_date']; ?></div><div class="n">Marked incomplete</div>
                </a>
                <?php if (!$cal): ?>
                    <div class="rm-stat">
                        <i class="bi bi-list-check"></i><div class="k">In this view</div><div class="v"><?php echo (int)$cnt['all']; ?></div>
                        <div class="n"><?php echo (int)$cnt['tech']; ?> technical · <?php echo (int)$cnt['hr']; ?> HR · <?php echo (int)$cnt['done']; ?> done</div>
                    </div>
                <?php else: ?>
                    <div class="rm-stat">
                        <i class="bi bi-calendar3"></i><div class="k">In this view</div><div class="v" id="calCount">–</div><div class="n" id="calCountN">Interviews in the calendar</div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="ic-card">
                <?php if (!$cal): ?>
                    <!-- Filters (in the address, so a view can be bookmarked) -->
                    <form class="ic-filters" method="get" action="interview_central.php" id="icForm">
                        <?php if ($view === 'attention'): ?><input type="hidden" name="view" value="attention"><?php endif; ?>
                        <div class="grow">
                            <label class="form-label" for="icQ">Applicant</label>
                            <input class="form-control" id="icQ" name="q" value="<?php echo $h($q); ?>" placeholder="Name, application number, phone or email">
                            <div class="hint" id="icQHint"><?php echo $q !== '' ? 'Searching all dates' : ''; ?></div>
                        </div>
                        <div>
                            <label class="form-label" for="icFrom">From</label>
                            <input type="date" class="form-control" id="icFrom" name="from" value="<?php echo $h($from); ?>" <?php echo $view !== 'range' ? 'disabled' : ''; ?>>
                            <div class="hint"></div>
                        </div>
                        <div>
                            <label class="form-label" for="icTo">To</label>
                            <input type="date" class="form-control" id="icTo" name="to" value="<?php echo $h($to); ?>" <?php echo $view !== 'range' ? 'disabled' : ''; ?>>
                            <div class="hint"></div>
                        </div>
                        <div class="mb-3">
                            <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Show</button>
                            <?php if ($q !== '' || $view !== 'range' || $from !== $today || $to !== $today): ?>
                                <a class="btn btn-light" href="interview_central.php">Reset</a>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php endif; ?>
                <div class="ic-presets" <?php echo $cal ? 'style="padding-top:14px"' : ''; ?>>
                    <?php if (!$cal): foreach ($presets as $label => [$pf, $pt]): ?>
                        <a class="p <?php echo $view === 'range' && $from === $pf && $to === $pt ? 'on' : ''; ?>" href="<?php echo $h($link(['from' => $pf, 'to' => $pt], ['view', 'any', 'q'])); ?>"><?php echo $h($label); ?></a>
                    <?php endforeach; ?>
                        <a class="p <?php echo $view === 'attention' ? 'on' : ''; ?>" href="<?php echo $h($link(['view' => 'attention'], ['any', 'from', 'to', 'q'])); ?>"><i class="bi bi-exclamation-circle"></i> Needs attention (any date)</a>
                        <span class="ic-sub ms-2"><?php echo $view === 'attention' ? 'Waiting for an assessment or a new date' : ($view === 'any' ? ($q !== '' ? 'All dates for "' . $h($q) . '"' : 'All dates, newest first') : 'Showing ' . $h($rangeLabel)); ?></span>
                    <?php else: ?>
                        <span class="ic-sub">Click an interview to see its details, or a day to open it.</span>
                    <?php endif; ?>
                    <div class="ic-viewseg" role="group" aria-label="View">
                        <a href="<?php echo $h($cal ? 'interview_central.php' : '#'); ?>" class="<?php echo $cal ? '' : 'on'; ?>"><i class="bi bi-list-ul"></i> List</a>
                        <a href="interview_central.php?cal=1" class="<?php echo $cal ? 'on' : ''; ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                    </div>
                </div>

                <?php if ($cal): ?>
                    <!-- ---------------- Calendar (Day / Week / Month / Schedule), drawn in the browser -->
                    <div class="cal" style="border-top:1px solid var(--rm-line)">
                        <aside class="cal-side">
                            <div>
                                <div class="mini-top">
                                    <button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                                    <span id="miniTitle"></span>
                                    <button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
                                </div>
                                <div class="mini" id="mini"></div>
                            </div>
                            <div class="side-box">
                                <h6>Show</h6>
                                <div class="form-check"><input class="form-check-input" type="checkbox" id="fTech" checked><label class="form-check-label" for="fTech">Technical interviews</label></div>
                                <div class="form-check"><input class="form-check-input" type="checkbox" id="fHr" checked><label class="form-check-label" for="fHr">HR interviews</label></div>
                                <div class="form-check"><input class="form-check-input" type="checkbox" id="fDone" checked><label class="form-check-label" for="fDone">Finished ones</label></div>
                                <?php if ($isAdmin): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="fMine"><label class="form-check-label" for="fMine" title="Given to you by name, to the Admin role, or not given to anyone">Only mine</label></div><?php endif; ?>
                                <input type="search" class="form-control form-control-sm mt-2" id="fFind" placeholder="Find an applicant" aria-label="Find an applicant">
                            </div>
                            <div class="side-box">
                                <h6>In this view</h6>
                                <div class="stat"><span>Scheduled</span><b id="sOpen">0</b></div>
                                <div class="stat"><span>Needs attention</span><b id="sAtt">0</b></div>
                                <div class="stat"><span>Done</span><b id="sDone">0</b></div>
                            </div>
                            <div class="side-box">
                                <h6>Legend</h6>
                                <div class="lg"><i class="k-info"></i> Scheduled</div>
                                <div class="lg"><i class="k-wait"></i> Due, incomplete or on hold</div>
                                <div class="lg"><i class="k-bad"></i> Overdue, no-show, not completed</div>
                                <div class="lg"><i class="k-ok"></i> Assessed or done</div>
                                <div class="lg"><i class="k-muted"></i> Other</div>
                            </div>
                        </aside>
                        <div>
                            <div class="cal-bar">
                                <button type="button" class="today" id="todayBtn">Today</button>
                                <div class="cal-nav">
                                    <button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button>
                                    <button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button>
                                </div>
                                <div class="cal-title" id="title"></div>
                                <div class="seg" role="group">
                                    <button type="button" data-view="day">Day</button>
                                    <button type="button" data-view="week">Week</button>
                                    <button type="button" data-view="month">Month</button>
                                    <button type="button" data-view="schedule">Schedule</button>
                                </div>
                            </div>
                            <div class="cal-main" id="calMain"><div class="cal-loading"></div><div id="view"></div></div>
                        </div>
                    </div>

                    <!-- Interview details -->
                    <div class="modal fade" id="evModal" tabindex="-1" aria-labelledby="evTitle" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header"><div><h5 class="modal-title" id="evTitle"></h5><div class="ic-sub" id="evSub"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                                <div class="modal-body" id="evBody"></div>
                                <div class="modal-footer"><?php if ($canProfile): ?><a class="btn btn-light" id="evProfile" href="#">Applicant profile</a><?php endif; ?><a class="btn btn-primary" id="evOpen" href="#">Open interview</a></div>
                            </div>
                        </div>
                    </div>
                <?php else: ?>

                <!-- Quick tabs over what is loaded -->
                <div class="ic-tabs" id="icTabs" role="tablist">
                    <button type="button" class="on" data-f="all">All<span class="n"><?php echo $cnt['all']; ?></span></button>
                    <?php if ($view !== 'range' || $from !== $to): ?><button type="button" data-f="today">Today<span class="n"><?php echo $cnt['today']; ?></span></button><?php endif; ?>
                    <button type="button" data-f="attention">Needs attention<span class="n"><?php echo $cnt['attention']; ?></span></button>
                    <button type="button" data-f="tech">Technical<span class="n"><?php echo $cnt['tech']; ?></span></button>
                    <button type="button" data-f="hr">HR<span class="n"><?php echo $cnt['hr']; ?></span></button>
                    <button type="button" data-f="done">Done<span class="n"><?php echo $cnt['done']; ?></span></button>
                    <?php if ($isAdmin): ?><button type="button" data-f="mine" title="Given to you by name, to the Admin role, or not given to anyone">Mine<span class="n"><?php echo $cnt['mine']; ?></span></button><?php endif; ?>
                    <div class="find"><input type="search" class="form-control form-control-sm" id="icFind" placeholder="Filter this list" aria-label="Filter this list"></div>
                </div>

                <?php
                $kindOf = fn($r) => $r['round'] === 'hr' ? 'HR interview' : ((($r['association'] ?? '') === 'Employee' && ($r['post_select'] ?? '') === 'Faculty') ? 'Test and demo class' : 'Technical interview');
                $pageOf = fn($r) => ($r['round'] === 'tech' ? 'technical_interview.php' : 'hr_interview.php') . '?applicationNumber_verify=' . urlencode($r['application_number']);
                ?>
                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-calendar2-check"></i>
                        <div><?php echo $view === 'attention' ? 'Nothing is waiting. Every interview whose time has passed has been assessed.' : 'No interviews ' . ($view === 'range' ? 'on ' . $h($rangeLabel) : 'found') . ($q !== '' ? ' for "' . $h($q) . '"' : '') . '.'; ?></div>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="ic-table" id="icTable">
                            <thead>
                                <tr><th style="width:92px">Time</th><th>Applicant</th><th>Interview</th><th class="hide-sm">Where</th><th class="hide-sm">Taken by</th><th>Status</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php $lastDay = null;
                                foreach ($rows as $r):
                                    if ($r['day'] !== $lastDay): $lastDay = $r['day']; ?>
                                        <tr class="day <?php echo $r['day'] === $today ? 'today' : ''; ?>" data-day="<?php echo $h($r['day']); ?>"><td colspan="7"><?php echo $h($dayTitle($r['day'])); ?> · <?php echo $h(date('d M Y', $r['t'])); ?> <span class="c"></span></td></tr>
                                    <?php endif;
                                    $tags = trim($r['round'] . ' ' . $r['group'] . ($r['day'] === $today ? ' today' : '') . ($r['mine'] ? ' mine' : ''));
                                    $find = strtolower($r['applicant_name'] . ' ' . $r['application_number'] . ' ' . $r['telephone'] . ' ' . $r['who'][0] . ' ' . $r['label'] . ' ' . $r['association'] . ' ' . $r['post_select']); ?>
                                    <tr class="it" data-day="<?php echo $h($r['day']); ?>" data-tags="<?php echo $h($tags); ?>" data-find="<?php echo $h($find); ?>">
                                        <td><div class="ic-time"><?php echo $h(date('g:i a', $r['t'])); ?></div></td>
                                        <td>
                                            <?php if ($canProfile): ?><a class="ic-name" href="applicant_profile.php?application_number=<?php echo urlencode($r['application_number']); ?>" title="Open applicant profile"><?php echo $h($r['applicant_name']); ?></a><?php else: ?><span class="ic-name"><?php echo $h($r['applicant_name']); ?></span><?php endif; ?>
                                            <div class="ic-sub"><?php echo $h($r['application_number']); ?><?php echo $r['telephone'] ? ' · ' . $h($r['telephone']) : ''; ?></div>
                                        </td>
                                        <td>
                                            <span class="ic-round"><i class="bi <?php echo $r['round'] === 'hr' ? 'bi-people' : 'bi-clipboard-check'; ?>"></i><?php echo $h($kindOf($r)); ?></span>
                                            <div class="ic-sub"><?php echo $h(trim(($r['association'] ?? '') . (($r['post_select'] ?? '') !== '' ? ' · ' . $r['post_select'] : ''), ' ·') ?: '–'); ?></div>
                                        </td>
                                        <td class="hide-sm ic-sub"><?php echo $r['online'] ? '<i class="bi bi-camera-video"></i> Online' : '<i class="bi bi-geo-alt"></i> ' . $h($r['branch_name'] ?: 'At the centre'); ?></td>
                                        <td class="hide-sm"><span title="<?php echo $h($r['who'][1]); ?>"><?php echo $h($r['who'][0]); ?></span><?php if ($r['mine']): ?><span class="ic-me">You</span><?php endif; ?></td>
                                        <td><span class="rm-pill <?php echo $h($r['pill']); ?>"><?php echo $h($r['label']); ?></span></td>
                                        <td class="text-end">
                                            <?php if ($r['group'] === 'attention' || $r['group'] === 'open'): ?>
                                                <a class="btn btn-sm btn-outline-primary" href="<?php echo $h($pageOf($r)); ?>"><?php echo $r['group'] === 'attention' && !in_array($r['label'], ['Incomplete · needs a date', 'On hold'], true) ? 'Assess' : 'Open'; ?></a>
                                            <?php else: ?>
                                                <a class="btn btn-sm btn-light" href="<?php echo $h($pageOf($r)); ?>">View</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty py-4" id="icNone" hidden><i class="bi bi-search"></i>Nothing in this list matches.</div>
                    <?php if ($capped): ?><div class="ic-note">Showing the first 400 interviews. Narrow the dates or search for an applicant to see the rest.</div><?php endif; ?>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (!$isAdmin): ?><div class="ic-note"><i class="bi bi-eye"></i> You see the interviews given to you or to your role.</div><?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            'use strict';
            const $ = (id) => document.getElementById(id);
            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            // ================= List view
            if ($('icForm')) {
                // Typing an applicant searches every date, so the date boxes switch off while it has text
                const qIn = $('icQ'), from = $('icFrom'), to = $('icTo'), hint = $('icQHint');
                const attention = !!document.querySelector('#icForm input[name=view]');
                const syncQ = () => {
                    const on = qIn.value.trim() !== '';
                    if (!attention) { from.disabled = to.disabled = on; }
                    hint.textContent = on ? 'Searching all dates' : '';
                };
                qIn.addEventListener('input', syncQ);
                syncQ();
                from.addEventListener('change', () => { if (to.value && to.value < from.value) to.value = from.value; });
            }
            const table = $('icTable');
            if (table) {
                const rows = [...table.querySelectorAll('tr.it')], days = [...table.querySelectorAll('tr.day')];
                const find = $('icFind'), none = $('icNone');
                let tab = 'all';
                const apply = () => {
                    const t = find.value.trim().toLowerCase();
                    const per = {};
                    rows.forEach(r => {
                        const ok = (tab === 'all' || r.dataset.tags.split(' ').includes(tab)) && (!t || r.dataset.find.includes(t));
                        r.hidden = !ok;
                        if (ok) per[r.dataset.day] = (per[r.dataset.day] || 0) + 1;
                    });
                    days.forEach(d => { const n = per[d.dataset.day] || 0; d.hidden = !n; d.querySelector('.c').textContent = n ? '· ' + n + (n === 1 ? ' interview' : ' interviews') : ''; });
                    none.hidden = Object.keys(per).length > 0;
                };
                $('icTabs').addEventListener('click', e => {
                    const b = e.target.closest('button[data-f]');
                    if (!b) return;
                    document.querySelectorAll('#icTabs button').forEach(x => x.classList.toggle('on', x === b));
                    tab = b.dataset.f;
                    apply();
                });
                find.addEventListener('input', apply);
                apply();
            }

            // ================= Calendar view (same behaviour as interview_slots.php)
            if (!$('calMain')) return;
            const pad = (n) => String(n).padStart(2, '0');
            const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const MONTH = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            const parse = (s) => { const [a, b] = s.split(' '); const [y, m, d] = a.split('-').map(Number); const [hh, mm] = (b || '0:0').split(':').map(Number); return new Date(y, m - 1, d, hh, mm); };
            const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
            const startOfWeek = (d) => addDays(d, -((d.getDay() + 6) % 7));
            const hm = (d) => `${(d.getHours() % 12) || 12}:${pad(d.getMinutes())}`;
            const hmA = (d) => `${hm(d)} ${d.getHours() < 12 ? 'AM' : 'PM'}`;
            const TODAY = iso(new Date());

            const q = new URLSearchParams(location.hash.slice(1));
            const st = {
                view: ['day', 'week', 'month', 'schedule'].includes(q.get('view')) ? q.get('view') : (window.innerWidth < 768 ? 'day' : 'month'),
                date: q.get('date') ? parse(q.get('date')) : new Date(),
                mini: null, events: [], req: 0,
            };
            st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);

            function range() {
                if (st.view === 'day') return [st.date, st.date];
                if (st.view === 'week') { const a = startOfWeek(st.date); return [a, addDays(a, 6)]; }
                if (st.view === 'month') { const a = startOfWeek(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); return [a, addDays(a, 41)]; }
                return [st.date, addDays(st.date, 29)];      // schedule: the next 30 days from the chosen date
            }
            function title() {
                const [a, b] = range();
                if (st.view === 'day') return `${WD[a.getDay()]}, ${a.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`;
                if (st.view === 'month') return `${MONTH[st.date.getMonth()]} ${st.date.getFullYear()}`;
                return a.getMonth() === b.getMonth() ? `${a.getDate()} – ${b.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`
                    : `${a.getDate()} ${MON[a.getMonth()]}${a.getFullYear() !== b.getFullYear() ? ' ' + a.getFullYear() : ''} – ${b.getDate()} ${MON[b.getMonth()]} ${b.getFullYear()}`;
            }
            async function load() {
                const [a, b] = range();
                const id = ++st.req;
                $('calMain').classList.add('busy');
                try {
                    const j = await (await fetch(location.pathname + '?' + new URLSearchParams({ ajax: 'list', from: iso(a), to: iso(b) }), { cache: 'no-store', credentials: 'same-origin' })).json();
                    if (id !== st.req) return;
                    st.events = j.events || [];
                } catch (e) { if (id === st.req) st.events = []; }
                if (id === st.req) { $('calMain').classList.remove('busy'); render(); drawMini(); }
            }
            function sync() {
                const h = new URLSearchParams({ view: st.view, date: iso(st.date) });
                history.replaceState(null, '', location.pathname + location.search + '#' + h);
                document.querySelectorAll('.seg button').forEach((b) => b.classList.toggle('on', b.dataset.view === st.view));
                $('title').textContent = title();
                drawMini();
                load();
            }

            // filters in the side panel
            const shown = (list = st.events) => {
                const t = $('fFind').value.trim().toLowerCase(), mine = $('fMine') && $('fMine').checked;
                return list.filter((e) => (e.round === 'tech' ? $('fTech').checked : $('fHr').checked)
                    && ($('fDone').checked || !['done', 'closed'].includes(e.group))
                    && (!mine || e.mine)
                    && (!t || (e.name + ' ' + e.app + ' ' + e.phone + ' ' + e.who).toLowerCase().includes(t)));
            };
            ['fTech', 'fHr', 'fDone', 'fMine'].forEach((id) => $(id) && $(id).addEventListener('change', () => { render(); drawMini(); }));
            $('fFind').addEventListener('input', () => { render(); drawMini(); });

            // The small calendar loads its own month, so its dots show which days have interviews whatever the main view is
            const miniCache = {};
            async function loadMini(m) {
                const key = iso(m).slice(0, 7);
                if (miniCache[key]) return;
                miniCache[key] = 'loading';
                const a = startOfWeek(m), b = addDays(a, 41);
                try {
                    const j = await (await fetch(location.pathname + '?' + new URLSearchParams({ ajax: 'list', from: iso(a), to: iso(b) }), { cache: 'no-store', credentials: 'same-origin' })).json();
                    miniCache[key] = j.events || [];
                } catch (e) { miniCache[key] = []; }
                if (iso(st.mini).slice(0, 7) === key) drawMini();
            }
            function drawMini() {
                const m = st.mini, [a, b] = range();
                $('miniTitle').textContent = `${MONTH[m.getMonth()]} ${m.getFullYear()}`;
                const start = startOfWeek(m);
                const cached = miniCache[iso(m).slice(0, 7)];
                if (!Array.isArray(cached)) loadMini(m);
                const days = new Set(shown(Array.isArray(cached) ? cached : st.events).map((e) => e.start.slice(0, 10)));
                let html = ['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((d) => `<div class="dh">${d}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = addDays(start, i), k = iso(d);
                    const cls = [d.getMonth() !== m.getMonth() ? 'out' : '', k === TODAY ? 'today' : '', k >= iso(a) && k <= iso(b) && st.view !== 'month' ? 'inrange' : '', k === iso(st.date) ? 'sel' : ''];
                    html += `<button type="button" data-day="${k}" class="${cls.join(' ')}">${d.getDate()}${days.has(k) ? '<span class="d"></span>' : ''}</button>`;
                }
                $('mini').innerHTML = html;
            }
            $('miniPrev').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() - 1, 1); drawMini(); };
            $('miniNext').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() + 1, 1); drawMini(); };
            $('mini').addEventListener('click', (e) => { const b = e.target.closest('[data-day]'); if (!b) return; st.date = parse(b.dataset.day); sync(); });

            document.querySelectorAll('.seg button').forEach((b) => b.onclick = () => { st.view = b.dataset.view; sync(); });
            const step = (dir) => {
                if (st.view === 'day') st.date = addDays(st.date, dir);
                else if (st.view === 'week') st.date = addDays(st.date, 7 * dir);
                else if (st.view === 'month') st.date = new Date(st.date.getFullYear(), st.date.getMonth() + dir, 1);
                else st.date = addDays(st.date, 30 * dir);
                st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
                sync();
            };
            $('prevBtn').onclick = () => step(-1);
            $('nextBtn').onclick = () => step(1);
            $('todayBtn').onclick = () => { st.date = new Date(); st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync(); };
            document.addEventListener('keydown', (e) => {
                if (e.target.closest('input, select, textarea, .modal')) return;
                if (e.key === 'ArrowLeft') step(-1); else if (e.key === 'ArrowRight') step(1);
                else if (e.key === 't') $('todayBtn').click();
                else if ({ d: 'day', w: 'week', m: 'month', s: 'schedule' }[e.key]) { st.view = { d: 'day', w: 'week', m: 'month', s: 'schedule' }[e.key]; sync(); }
            });

            const byDay = (list) => { const m = {}; list.forEach((e) => (m[e.start.slice(0, 10)] = m[e.start.slice(0, 10)] || []).push(e)); Object.values(m).forEach((l) => l.sort((x, y) => x.start.localeCompare(y.start))); return m; };
            const short = (e) => (e.round === 'hr' ? 'HR · ' : '') + e.name;
            function counts(list) {
                $('sOpen').textContent = list.filter((e) => e.group === 'open').length;
                $('sAtt').textContent = list.filter((e) => e.group === 'attention').length;
                $('sDone').textContent = list.filter((e) => e.group === 'done').length;
                $('calCount').textContent = list.length;
                $('calCountN').textContent = list.length === 1 ? 'Interview in the calendar' : 'Interviews in the calendar';
            }
            function render() {
                const list = shown();
                counts(list);
                if (st.view === 'month') return renderMonth(list);
                if (st.view === 'schedule') return renderSchedule(list);
                renderGrid(list);
            }
            function renderGrid(list) {
                const [a] = range(), n = st.view === 'day' ? 1 : 7;
                const days = Array.from({ length: n }, (_, i) => addDays(a, i));
                const map = byDay(list);
                let h1 = 9, h2 = 18;
                list.forEach((e) => { const x = parse(e.start), y = parse(e.end); h1 = Math.min(h1, x.getHours()); h2 = Math.max(h2, y.getHours() + (y.getMinutes() ? 1 : 0)); });
                const H = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--c-hour')) || 52;
                const cols = `56px repeat(${n}, minmax(0, 1fr))`;
                const head = `<div class="tg-head" style="grid-template-columns:${cols}"><div class="gut"></div>` + days.map((d) => {
                    const k = iso(d);
                    return `<div class="tg-dh ${k === TODAY ? 'today' : ''}" data-open-day="${k}"><div class="w">${WD[d.getDay()]}</div><div class="n">${d.getDate()}</div></div>`;
                }).join('') + '</div>';
                let body = `<div class="tg-body" id="tgBody" style="grid-template-columns:${cols}"><div class="tg-hours">`;
                for (let h = h1; h < h2; h++) body += `<div>${h === h1 ? '' : ((h % 12) || 12) + ' ' + (h < 12 ? 'AM' : 'PM')}</div>`;
                body += '</div>';
                days.forEach((d) => {
                    const k = iso(d), evs = map[k] || [];
                    body += `<div class="tg-col ${k < TODAY ? 'past' : ''}" style="height:${(h2 - h1) * H}px">`;
                    const lanes = [], placed = [];
                    evs.forEach((e) => {
                        const x = parse(e.start), y = parse(e.end);
                        let lane = lanes.findIndex((end) => end <= x);
                        if (lane < 0) { lane = lanes.length; lanes.push(y); } else lanes[lane] = y;
                        placed.push({ e, x, y, lane });
                    });
                    placed.forEach((p) => {
                        const group = placed.filter((o) => o.x < p.y && o.y > p.x);
                        const w = Math.max(...group.map((o) => o.lane)) + 1;
                        const top = ((p.x.getHours() - h1) * 60 + p.x.getMinutes()) / 60 * H;
                        const ht = Math.max(22, (p.y - p.x) / 36e5 * H - 2);
                        body += `<div class="ev k-${p.e.pill}" data-ev="${esc(p.e.id)}" style="top:${top}px;height:${ht}px;left:calc(${p.lane / w * 100}% + 2px);width:calc(${100 / w}% - 4px);right:auto" title="${esc(hmA(p.x) + ' · ' + p.e.name + ' · ' + p.e.kind + ' · ' + p.e.label)}">
                            <div class="t">${hm(p.x)} ${esc(short(p.e))}</div>${ht > 32 ? `<div class="b">${esc(p.e.label)} · ${esc(p.e.where)}</div>` : ''}</div>`;
                    });
                    if (k === TODAY) { const now = new Date(); const t = ((now.getHours() - h1) * 60 + now.getMinutes()) / 60 * H; if (t > 0 && t < (h2 - h1) * H) body += `<div class="now-line" style="top:${t}px"></div>`; }
                    body += '</div>';
                });
                body += '</div>';
                $('view').innerHTML = head + body + (list.length ? '' : `<div class="text-center small text-muted py-2">No interviews ${st.view === 'day' ? 'on this day' : 'this week'}.</div>`);
                const tb = $('tgBody'), first = list.slice().sort((x, y) => x.start.slice(11).localeCompare(y.start.slice(11)))[0];
                if (tb && first) { const x = parse(first.start); tb.scrollTop = Math.max(0, ((x.getHours() - h1) * 60 + x.getMinutes()) / 60 * H - 20); }
                bindDays();
            }
            function renderMonth(list) {
                const [a] = range(), map = byDay(list), m = st.date.getMonth();
                let html = '<div class="mg-head">' + ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => `<div>${d}</div>`).join('') + '</div><div class="mg">';
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d), evs = map[k] || [];
                    html += `<div class="mg-cell ${d.getMonth() !== m ? 'out' : ''} ${k === TODAY ? 'today' : ''}" data-open-day="${k}"><div class="dn">${d.getDate()}</div>
                        ${evs.slice(0, 3).map((e) => `<div class="mg-ev" data-ev="${esc(e.id)}" title="${esc(e.label)}"><span class="dot k-${e.pill}"></span>${hm(parse(e.start))}${parse(e.start).getHours() < 12 ? 'a' : 'p'} ${esc(short(e))}</div>`).join('')}
                        ${evs.length > 3 ? `<div class="mg-more">+${evs.length - 3} more</div>` : ''}</div>`;
                }
                $('view').innerHTML = html + '</div>';
                bindDays();
            }
            function renderSchedule(list) {
                const map = byDay(list), keys = Object.keys(map).sort();
                if (!keys.length) { $('view').innerHTML = '<div class="empty"><i class="bi bi-calendar4"></i>No interviews in these 30 days.</div>'; return; }
                $('view').innerHTML = keys.map((k) => {
                    const d = parse(k);
                    return `<div class="sc-day"><div class="sc-date ${k === TODAY ? 'today' : ''}" data-open-day="${k}"><div class="n">${d.getDate()}</div><div class="w">${MON[d.getMonth()]}, ${WD[d.getDay()]}</div></div>
                        <div class="sc-list">${map[k].map((e) => `<div class="sc-ev" data-ev="${esc(e.id)}"><span class="dot k-${e.pill}"></span>
                            <span class="tm">${hmA(parse(e.start))}</span><span class="nm">${esc(e.name)}</span><span class="br">${esc(e.kind)} · ${esc(e.where)} · ${esc(e.label)}${e.mine ? '' : ' · ' + esc(e.who)}</span></div>`).join('')}</div></div>`;
                }).join('');
                bindDays();
            }
            function bindDays() {
                document.querySelectorAll('[data-open-day]').forEach((el) => el.addEventListener('click', (e) => {
                    if (e.target.closest('[data-ev]')) return;
                    st.date = parse(el.dataset.openDay); st.view = 'day'; sync();
                }));
            }

            // details
            const modal = new bootstrap.Modal($('evModal'));
            $('view').addEventListener('click', (e) => {
                const el = e.target.closest('[data-ev]');
                if (!el) return;
                e.stopPropagation();
                const ev = st.events.find((x) => x.id === el.dataset.ev);
                if (!ev) return;
                const x = parse(ev.start);
                $('evTitle').textContent = ev.name;
                $('evSub').textContent = ev.app + (ev.phone ? ' · ' + ev.phone : '');
                $('evBody').innerHTML = `<dl class="ev-dl">
                    <dt>Interview</dt><dd>${esc(ev.kind)}</dd>
                    <dt>When</dt><dd>${WD[x.getDay()]}, ${x.getDate()} ${MON[x.getMonth()]} ${x.getFullYear()} · ${hmA(x)}</dd>
                    <dt>Where</dt><dd>${esc(ev.where)}</dd>
                    <dt>Applied for</dt><dd>${esc(ev.role || '–')}</dd>
                    <dt>Taken by</dt><dd>${esc(ev.who)}${ev.mine ? ' <span class="ic-me">You</span>' : ''}</dd>
                    <dt>Status</dt><dd><span class="rm-pill ${esc(ev.pill)}">${esc(ev.label)}</span></dd></dl>`;
                $('evOpen').href = ev.page;
                $('evOpen').textContent = ev.group === 'attention' && !['Incomplete · needs a date', 'On hold'].includes(ev.label) ? 'Assess' : 'Open interview';
                if ($('evProfile')) $('evProfile').href = ev.profile;
                modal.show();
            });

            sync();
        })();
    </script>
</body>

</html>
