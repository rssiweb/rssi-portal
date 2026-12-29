<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("poll_functions.php");
include(__DIR__ . "/../image_functions.php");

if (!isLoggedIn("aid")) {
  $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
  header("Location: index.php");
  exit;
}

validation();

/*
 * Home page. The feed (posts, reactions, comments, pins) loads from home_feed_api.php and posts are created by create_post.php.
 * Needs migrations/home_feed.sql. Everything else on the page is read here.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$hmQ = function (string $sql, array $p = []) use ($con) {
  $r = @pg_query_params($con, $sql, $p);
  if (!$r) { error_log('[home] ' . pg_last_error($con)); return []; }
  return pg_fetch_all($r) ?: [];
};
$hmInitials = function (?string $name): string {
  $p = preg_split('/\s+/', trim((string)$name)) ?: [];
  return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
};
$hmAvatar = function (?string $name, ?string $photo, int $size = 36, string $cls = '') use ($h, $hmInitials) {
  $st = "width:{$size}px;height:{$size}px;font-size:" . round($size * .38) . "px";
  return $photo
    ? '<img class="hm-av ' . $cls . '" style="' . $st . '" src="' . $h($photo) . '" alt="" loading="lazy" data-i="' . $h($hmInitials($name)) . '"'
      . ' onerror="var s=document.createElement(\'span\');s.className=this.className;s.style.cssText=this.style.cssText;s.textContent=this.dataset.i;this.replaceWith(s)">'
    : '<span class="hm-av ' . $cls . '" style="' . $st . '">' . $h($hmInitials($name)) . '</span>';
};
$hmNum = fn($v) => rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.');

$today = date('Y-m-d');
$isAdmin = (($role ?? '') === 'Admin');
$me = (string)$associatenumber;
$meRow = $hmQ("SELECT fullname, photo, depb, doj FROM rssimyaccount_members WHERE associatenumber = $1", [$me])[0] ?? [];
$myDepb = trim((string)($meRow['depb'] ?? ''));

/* ---------------------------------------------------------------- your day */
// holidays and events today, scoped to the person's centre like the calendar (admins see all)
$scope = $isAdmin ? '' : ($myDepb !== '' ? " AND (location IS NULL OR location::text = \$2)" : " AND location IS NULL");
$scopeP = (!$isAdmin && $myDepb !== '') ? [$today, $myDepb] : [$today];
$todayHolidays = array_values(array_unique(array_column($hmQ("SELECT holiday_name FROM holidays WHERE holiday_date = \$1 $scope ORDER BY holiday_name", $scopeP), 'holiday_name')));
$todayEvents = $hmQ("SELECT id, event_name, is_full_day, event_start_time FROM internal_events WHERE event_date = \$1 $scope ORDER BY event_start_time NULLS FIRST, event_name", $scopeP);

// my attendance today (first punch = in, last = out)
$punch = $hmQ("SELECT MIN(punch_in) AS pin, MAX(punch_in) AS pout, COUNT(*) AS n FROM attendance WHERE user_id = $1 AND punch_in >= $2::date AND punch_in < ($2::date + 1)", [$me, $today])[0] ?? [];
$onLeaveMe = $hmQ("SELECT typeofleave, halfday FROM leavedb_leavedb WHERE applicantid = $1 AND status = 'Approved' AND $2::date BETWEEN fromdate AND todate LIMIT 1", [$me, $today])[0] ?? null;

// leave balance (same rule as leave.php)
$lyear = (date('m') <= 3) ? (date('Y') - 1) . '-' . date('Y') : date('Y') . '-' . (date('Y') + 1);
$lb = $hmQ("SELECT
    (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Casual Leave' AND allo_academicyear = $2)
  + (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Casual Leave' AND adj_academicyear = $2)
  - (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Casual Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS cl,
    (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Sick Leave' AND allo_academicyear = $2)
  + (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Sick Leave' AND adj_academicyear = $2)
  - (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Sick Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS sl", [$me, $lyear])[0] ?? ['cl' => 0, 'sl' => 0];

// who is on approved leave today (names only); admins see everyone, others their own centre
$olScope = $isAdmin || $myDepb === '' ? '' : ' AND m.depb = $2';
$onLeave = $hmQ("SELECT DISTINCT ON (l.applicantid) l.applicantid, m.fullname, m.photo, l.halfday
    FROM leavedb_leavedb l JOIN rssimyaccount_members m ON m.associatenumber = l.applicantid
    WHERE l.status = 'Approved' AND \$1::date BETWEEN l.fromdate AND l.todate $olScope
    ORDER BY l.applicantid", $olScope ? [$today, $myDepb] : [$today]);

// Admin (all centres) and Offline Manager (their centre): who is in, who is expected by now but not in, who is on leave.
// Worked out in util/team_today.php so the card's ⟳ button (team_today_api.php) can refresh it without reloading the page.
require_once __DIR__ . "/../../util/team_today.php";
$canSeeTeam = tt_can_see($role ?? null);
$tt = $canSeeTeam ? tt_data($con, $isAdmin, $myDepb, true) : null;
$teamLink = class_exists('MenuConfig') && MenuConfig::canAccessPage('in_out_tracker.php') ? 'in_out_tracker.php' : '';

/* ---------------------------------------------------------------- gems leaderboard */
$fyStart = (date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
$boards = [];
foreach (['month' => [date('Y-m-01'), 'This month'], 'year' => [$fyStart, 'This year'], 'all' => ['2000-01-01', 'All time']] as $k => [$from, $label]) {
  $rows = $hmQ("SELECT t.*, RANK() OVER (ORDER BY t.gems DESC) AS rk FROM (
      SELECT c.awarded_to_id AS id, SUM(c.gems) AS gems, COUNT(*) AS awards, m.fullname, m.photo
      FROM certificate c JOIN rssimyaccount_members m ON m.associatenumber = c.awarded_to_id
      WHERE c.gems > 0 AND c.issuedon >= \$1::date AND m.filterstatus = 'Active'
      GROUP BY c.awarded_to_id, m.fullname, m.photo) t
    ORDER BY rk, fullname", [$from]);
  $mine = null;
  foreach ($rows as $r) if ($r['id'] === $me) { $mine = $r; break; }
  $boards[$k] = ['label' => $label, 'top' => array_slice($rows, 0, 5), 'mine' => $mine, 'count' => count($rows)];
}

/* ---------------------------------------------------------------- work anniversaries (next 7 days) */
$anniv = [];
foreach ($hmQ("SELECT associatenumber, fullname, photo, doj FROM rssimyaccount_members WHERE filterstatus = 'Active' AND doj IS NOT NULL AND doj < $1::date", [$today]) as $r) {
  $doj = strtotime($r['doj']);
  for ($i = 0; $i < 7; $i++) {
    $d = strtotime("$today +$i day");
    $md = date('m-d', $doj) === '02-29' && !date('L', $d) ? '02-28' : date('m-d', $doj);
    if (date('m-d', $d) !== $md) continue;
    $years = (int)date('Y', $d) - (int)date('Y', $doj);
    if ($years >= 1) $anniv[] = $r + ['in' => $i, 'years' => $years, 'on' => date('Y-m-d', $d)];
    break;
  }
}
usort($anniv, fn($a, $b) => [$a['in'], $a['fullname']] <=> [$b['in'], $b['fullname']]);

/* ---------------------------------------------------------------- recognitions (latest certificates) */
$recognitions = $hmQ("SELECT c.awarded_to_id, c.badge_name, c.issuedon, c.gems,
        COALESCE(m.fullname, c.awarded_to_name, c.awarded_to_id) AS fullname, m.photo
    FROM certificate c LEFT JOIN rssimyaccount_members m ON c.awarded_to_id = m.associatenumber
    WHERE c.badge_name NOT IN ('Experience Letter', 'Offer Letter', 'Joining Letter', 'Employment Verification Letter', 'Compensation Letter')
    ORDER BY c.issuedon DESC LIMIT 3");

$firstName = explode(' ', trim((string)$fullname))[0];
$hour = (int)date('H');
$greeting = $hour >= 5 && $hour < 12 ? 'Good morning' : ($hour < 17 && $hour >= 12 ? 'Good afternoon' : 'Good evening');
$isSunday = date('w') === '0';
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

  <!-- Favicons -->
  <link href="../img/favicon.ico" rel="icon">
  <!-- Vendor CSS Files -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

  <!-- Template Main CSS File -->
  <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
  <!-- Quill CSS -->
  <link href="https://cdn.quilljs.com/1.3.7/quill.snow.css" rel="stylesheet">
  <!-- Select2 CSS -->
  <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />

  <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
  <!-- Glow Cookies v3.0.1 -->
  <script>
    glowCookies.start('en', {
      analytics: 'G-S25QWTFJ2S',
      policyLink: 'https://www.rssi.in/disclaimer'
    });
  </script>
  <style>
    /* ---------- page */
    .hm { --ink: #1f2937; --sub: #6b7280; --mute: #9aa3b2; --line: #eceff4; --soft: #f6f8fb; --blue: #1a73e8; --blue-soft: #e8f0fe; --card: #fff; color: var(--ink); }
    .hm-card { background: var(--card); border: 0; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px; margin-bottom: 18px; }
    .hm-card > h5, .hm-h { font-size: 16px; font-weight: 600; color: var(--ink); margin: 0 0 12px; display: flex; align-items: center; gap: 8px; font-family: inherit; padding: 0; }
    .hm-h .r { margin-left: auto; font-size: 13px; font-weight: 500; }
    .hm-av { border-radius: 50%; object-fit: cover; flex: none; display: inline-flex; align-items: center; justify-content: center; background: #dbe4f3; color: #3d4b66; font-weight: 600; letter-spacing: .02em; }
    .hm a { text-decoration: none; }

    /* ---------- your day */
    .yd-top { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 6px 16px; margin-bottom: 14px; }
    .yd-top h2 { font-size: 22px; font-weight: 600; margin: 0; color: var(--ink); }
    .yd-top .dt { color: var(--sub); font-size: 14px; }
    .yd-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
    .yd-tile { background: var(--soft); border-radius: 14px; padding: 12px 14px; display: flex; flex-direction: column; gap: 4px; min-width: 0; color: inherit; border: 0; text-align: left; transition: background .15s, transform .15s; }
    a.yd-tile:hover, button.yd-tile:hover { background: #eef2f8; transform: translateY(-1px); color: inherit; }
    .yd-tile .k { font-size: 11.5px; text-transform: uppercase; letter-spacing: .05em; color: var(--sub); font-weight: 600; display: flex; align-items: center; gap: 6px; }
    .yd-tile .k i { font-size: 14px; }
    .yd-tile .v { font-size: 17px; font-weight: 600; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; }
    .yd-tile .v .yd-warn { color: #b54708; }
    .yd-tile .s { font-size: 12.5px; color: var(--sub); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .yd-team { position: relative; }
    .yd-team[data-href] { cursor: pointer; }
    .yd-team[data-href]:hover { background: #eef2f8; }
    .yd-team .s { white-space: normal; overflow: visible; }
    .yd-team .k { padding-right: 30px; }
    .yd-team .yd-sync { position: absolute; top: 8px; right: 8px; width: 28px; height: 28px; border: 0; border-radius: 50%; background: transparent; color: var(--sub); display: grid; place-items: center; }
    .yd-team .yd-sync:hover { background: rgba(0,0,0,.06); color: inherit; }
    .yd-team .yd-sync.spin i { display: inline-block; animation: ydSpin .8s linear infinite; }
    @keyframes ydSpin { to { transform: rotate(360deg); } }
    .yd-team .yd-num { border: 0; background: none; padding: 0; font: inherit; color: inherit; text-decoration: underline dotted; text-underline-offset: 3px; }
    .yd-team .yd-num.yd-warn { color: #b54708; }
    .yd-team .yd-num[aria-expanded="true"] { text-decoration-style: solid; }
    .yd-tt-list { list-style: none; margin: 4px 0 0; padding: 6px 8px; background: #fff; border-radius: 10px; font-size: 12.5px; max-height: 180px; overflow: auto; cursor: default; }
    .yd-tt-list li { display: flex; justify-content: space-between; gap: 10px; padding: 3px 0; }
    .yd-tt-list li + li { border-top: 1px solid #f0f2f5; }
    .yd-tt-list .t { color: var(--sub); white-space: nowrap; }
    .yd-team .yd-upd { font-size: 11px; color: var(--sub); opacity: .85; }
    .yd-tile.t-hol { background: #fdeeec; } .yd-tile.t-hol .k { color: #b3261e; }
    .yd-tile.t-ev { background: #e9f5ee; } .yd-tile.t-ev .k { color: #18794e; }
    .yd-tile.t-warn { background: #fff5dd; } .yd-tile.t-warn .k { color: #8a5a00; }
    .yd-tile.t-ok .k { color: #18794e; }
    .yd-stack { display: flex; align-items: center; margin-top: 2px; }
    .yd-stack .hm-av { border: 2px solid var(--soft); margin-left: -8px; }
    .yd-stack .hm-av:first-child { margin-left: 0; }
    .yd-stack .more { margin-left: 6px; font-size: 12.5px; color: var(--sub); }

    /* ---------- composer */
    .cp-closed { display: flex; align-items: center; gap: 12px; }
    .cp-open-btn { flex: 1; text-align: left; border: 0; background: var(--soft); border-radius: 24px; padding: 11px 18px; color: var(--sub); font-size: 15px; transition: background .15s; }
    .cp-open-btn:hover { background: #eef2f8; }
    .cp-quick { display: flex; gap: 4px; margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--line); }
    .cp-quick button { border: 0; background: none; border-radius: 10px; padding: 6px 12px; font-size: 14px; color: #4b5563; font-weight: 500; display: inline-flex; align-items: center; gap: 7px; }
    .cp-quick button:hover { background: var(--soft); }
    .cp-quick .i1 { color: #1e8e3e; } .cp-quick .i2 { color: var(--blue); } .cp-quick .i3 { color: #c26401; }
    .cp-form { display: none; }
    .cp.open .cp-closed, .cp.open .cp-quick { display: none; }
    .cp.open .cp-form { display: block; }
    .cp-head { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; }
    .cp-head .who { font-weight: 600; line-height: 1.2; }
    .cp-head .who small { display: block; font-weight: 400; color: var(--sub); font-size: 12.5px; }
    .cp-seg { margin-left: auto; display: inline-flex; background: var(--soft); border-radius: 10px; padding: 3px; }
    .cp-seg button { border: 0; background: none; border-radius: 8px; padding: 5px 12px; font-size: 13px; color: #4b5563; font-weight: 500; }
    .cp-seg button.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
    .cp-event { margin-bottom: 10px; display: none; }
    .cp-form.ev .cp-event { display: block; }
    .cp-editor-wrap { border: 1px solid #e3e7ee; border-radius: 12px; overflow: hidden; transition: border-color .15s, box-shadow .15s; }
    .cp-editor-wrap:focus-within { border-color: #b9cdf6; box-shadow: 0 0 0 3px #e8f0fe; }
    .cp-editor-wrap .ql-toolbar.ql-snow { border: 0; border-bottom: 1px solid var(--line); background: #fafbfd; padding: 6px 8px; }
    .cp-editor-wrap .ql-container.ql-snow { border: 0; font-size: 15px; font-family: inherit; }
    .cp-editor-wrap .ql-editor { min-height: 120px; max-height: 360px; overflow-y: auto; line-height: 1.55; }
    .cp-editor-wrap .ql-editor.ql-blank::before { color: #a3acba; font-style: normal; }
    .cp-meta { display: flex; justify-content: space-between; font-size: 12px; color: var(--mute); padding: 4px 4px 0; }
    .cp-meta .over { color: #d93025; font-weight: 600; }
    .cp-drop { margin-top: 10px; border: 1.5px dashed #d5dce7; border-radius: 12px; padding: 12px; text-align: center; color: var(--sub); font-size: 13.5px; cursor: pointer; transition: background .15s, border-color .15s; }
    .cp-drop:hover, .cp-drop.drag { background: #f3f7ff; border-color: #9ab8f0; color: #2f55a8; }
    .cp-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 10px; }
    .cp-tools button { border: 0; background: var(--soft); border-radius: 10px; padding: 6px 12px; font-size: 13.5px; color: #374151; font-weight: 500; display: inline-flex; align-items: center; gap: 7px; }
    .cp-tools button:hover { background: #eef2f8; }
    .cp-tools .i3 { color: #c26401; } .cp-tools .i4 { color: #d93025; }
    .cp-tools .cnt { font-size: 12px; color: var(--mute); margin-left: auto; }
    .cp-tiles { display: none; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 8px; margin-top: 10px; }
    .cp-tiles.on { display: grid; }
    .cp-tile { position: relative; aspect-ratio: 1; border-radius: 10px; overflow: hidden; background: var(--soft); cursor: grab; }
    .cp-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .cp-tile .x { position: absolute; top: 4px; right: 4px; border: 0; border-radius: 50%; width: 24px; height: 24px; background: rgba(15, 23, 42, .65); color: #fff; font-size: 11px; display: flex; align-items: center; justify-content: center; }
    .cp-tile .bar { position: absolute; left: 6px; right: 6px; bottom: 6px; height: 4px; border-radius: 3px; background: rgba(255, 255, 255, .6); overflow: hidden; }
    .cp-tile .bar i { display: block; height: 100%; background: var(--blue); width: 0; transition: width .2s; }
    .cp-tile.up img { opacity: .55; }
    .cp-tile.bad { outline: 2px solid #d93025; }
    .cp-tile.bad img { opacity: .55; }
    .cp-tile .retry { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); border: 0; border-radius: 20px; background: #fff; color: #d93025; font-size: 12.5px; font-weight: 600; padding: 4px 11px; box-shadow: 0 2px 8px rgba(0, 0, 0, .25); white-space: nowrap; display: inline-flex; align-items: center; gap: 4px; }
    .cp-tile .retry:hover { background: #fff5f4; }
    .cp-tile .one { position: absolute; left: 6px; top: 6px; background: rgba(15, 23, 42, .65); color: #fff; font-size: 10.5px; border-radius: 5px; padding: 0 6px; }
    .cp-tile.dragging { opacity: .4; }
    .cp-add { aspect-ratio: 1; border: 1.5px dashed #d5dce7; border-radius: 10px; background: none; color: var(--sub); font-size: 13px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; }
    .cp-add:hover { background: #f3f7ff; border-color: #9ab8f0; color: #2f55a8; }
    .cp-add i { font-size: 20px; }
    .cp-vid { display: none; margin-top: 10px; background: var(--soft); border-radius: 12px; padding: 12px; }
    .cp-vid.on { display: block; }
    .cp-vid .row1 { display: flex; gap: 8px; }
    .cp-vid input { flex: 1; min-width: 0; border: 1px solid #e3e7ee; border-radius: 10px; padding: 8px 12px; font-size: 14px; outline: none; background: #fff; }
    .cp-vid input:focus { border-color: #b9cdf6; box-shadow: 0 0 0 3px #e8f0fe; }
    .cp-vid .or { font-size: 12.5px; color: var(--sub); margin-top: 8px; }
    .cp-vid .or button { border: 0; background: none; padding: 0; color: var(--blue); font-weight: 500; font-size: 12.5px; }
    .cp-vid .shown { position: relative; }
    .cp-vid .x { position: absolute; top: 8px; right: 8px; z-index: 2; border: 0; border-radius: 50%; width: 30px; height: 30px; background: rgba(15, 23, 42, .7); color: #fff; }
    .cp-vid .prog { font-size: 13px; color: var(--sub); }
    .cp-vid .prog .bar { height: 6px; border-radius: 4px; background: #e3e7ee; overflow: hidden; margin-top: 6px; }
    .cp-vid .prog .bar i { display: block; height: 100%; width: 0; background: var(--blue); transition: width .2s; }
    .vid-box { position: relative; width: 100%; aspect-ratio: 16 / 9; border-radius: 12px; overflow: hidden; background: #000; }
    .vid-box iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
    .cp-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 12px; }
    .cp-foot .note { font-size: 12.5px; color: var(--sub); margin-right: auto; display: flex; align-items: center; gap: 6px; }
    .hm-btn { border: 0; border-radius: 10px; padding: 8px 16px; font-weight: 500; font-size: 14px; display: inline-flex; align-items: center; gap: 6px; }
    .hm-btn.pri { background: var(--blue); color: #fff; }
    .hm-btn.pri:hover { background: #1765cc; }
    .hm-btn.pri:disabled { background: #a8c4f2; }
    .hm-btn.ghost { background: var(--soft); color: #4b5563; }
    .hm-btn.ghost:hover { background: #eef2f8; }
    .cp-err { margin-top: 10px; display: none; }
    .select2-container--bootstrap-5 .select2-selection { border-radius: 10px; border-color: #e3e7ee; min-height: 40px; }

    /* ---------- feed */
    .fd-filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
    .fd-filters button { border: 0; background: #fff; border-radius: 20px; padding: 6px 14px; font-size: 13.5px; color: #4b5563; font-weight: 500; box-shadow: 0 1px 2px rgba(15, 23, 42, .06); }
    .fd-filters button.on { background: var(--blue-soft); color: #1967d2; }
    .fd-filters button .n { background: #fde7c4; color: #8a5a00; border-radius: 9px; font-size: 11px; padding: 0 6px; margin-left: 4px; }
    .pc { padding: 16px 18px 6px; }
    .pc.pinned { box-shadow: 0 0 0 2px #d6e4fd, 0 6px 18px rgba(15, 23, 42, .05); }
    .pc-head { display: flex; align-items: center; gap: 11px; }
    .pc-head .nm { font-weight: 600; line-height: 1.25; }
    .pc-head .meta { font-size: 12.5px; color: var(--sub); }
    .pc-head .tags { margin-left: auto; display: flex; align-items: center; gap: 6px; }
    .pc-tag { font-size: 11.5px; font-weight: 600; border-radius: 20px; padding: 2px 9px; white-space: nowrap; }
    .pc-tag.pin { background: var(--blue-soft); color: #1967d2; }
    .pc-tag.review { background: #fff4d6; color: #8a5a00; }
    .pc-tag.rejected { background: #fde7e5; color: #a50e0e; }
    .pc-tag.published { background: #e6f4ea; color: #0d652d; }
    .pc-menu > button { border: 0; background: none; width: 32px; height: 32px; border-radius: 50%; color: var(--sub); }
    .pc-menu > button:hover { background: var(--soft); }
    .pc-ev { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; background: #eef7f1; color: #18794e; font-size: 12.5px; font-weight: 500; border-radius: 8px; padding: 3px 10px; }
    .pc-body { margin-top: 10px; font-size: 15px; line-height: 1.6; color: #2b3442; overflow-wrap: anywhere; position: relative; }
    .pc-body p { margin: 0 0 .5em; }
    .pc-body.clamp { max-height: 220px; overflow: hidden; }
    .pc-body.clamp::after { content: ''; position: absolute; left: 0; right: 0; bottom: 0; height: 60px; background: linear-gradient(transparent, #fff); }
    .pc-more { border: 0; background: none; padding: 0; color: var(--blue); font-weight: 500; font-size: 14px; }
    .pc-vid { margin-top: 12px; }
    /* photo grid like Facebook: 1 wide, 2 side by side, 3 = one big + two, 4+ = 2x2 with "+N" */
    .pg { margin-top: 12px; display: grid; gap: 4px; border-radius: 12px; overflow: hidden; }
    .pg button { border: 0; padding: 0; position: relative; overflow: hidden; cursor: zoom-in; min-height: 0;
                 background: linear-gradient(90deg, #eef1f6 25%, #e3e8f0 37%, #eef1f6 63%); background-size: 400% 100%; animation: sk 1.4s ease infinite; }
    .pg button.ok { animation: none; background: var(--soft); }
    .pg img { width: 100%; height: 100%; object-fit: cover; display: block; opacity: 0; transition: opacity .35s ease, transform .25s; }
    .pg img.ok { opacity: 1; }
    .pg.n1 button:not(.ok) { min-height: 280px; }
    /* a small spinning ring in the middle of a photo that is still loading */
    .pg button:not(.ok)::after { content: ''; position: absolute; left: 50%; top: 50%; width: 30px; height: 30px; margin: -15px 0 0 -15px; border-radius: 50%;
      border: 3px solid rgba(26, 115, 232, .18); border-top-color: #1a73e8; animation: pvspin .8s linear infinite; }
    .pg button:hover img { transform: scale(1.02); }
    .pg.n1 { display: block; }
    .pg.n1 img { height: auto; max-height: 560px; object-fit: contain; }
    /* Photo collage: shape follows the first photo, like Facebook. Portrait or square first photo (default): big on the left, the rest stacked on the right.
       First photo landscape (.land, set by script once it loads): big on top, the rest in a row below. The whole collage keeps a fixed shape, so it scales on any screen. */
    .pg.n2, .pg.n3, .pg.n4 { width: 100%; max-height: 680px; }
    .pg.n2 img, .pg.n3 img, .pg.n4 img { position: absolute; inset: 0; object-position: center 30%; }
    .pg.n2 { aspect-ratio: 4 / 3; grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-rows: minmax(0, 1fr); }
    .pg.n3 { aspect-ratio: 1 / 1; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); grid-template-rows: repeat(2, minmax(0, 1fr)); }
    .pg.n3 button:first-child { grid-row: 1 / 3; }
    .pg.n4 { aspect-ratio: 1 / 1; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); grid-template-rows: repeat(3, minmax(0, 1fr)); }
    .pg.n4 button:first-child { grid-row: 1 / 4; }
    .pg.n2.land { aspect-ratio: 4 / 5; grid-template-columns: minmax(0, 1fr); grid-template-rows: repeat(2, minmax(0, 1fr)); }
    .pg.n3.land { grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-rows: minmax(0, 2fr) minmax(0, 1fr); }
    .pg.n3.land button:first-child { grid-row: auto; grid-column: 1 / 3; }
    .pg.n4.land { grid-template-columns: repeat(3, minmax(0, 1fr)); grid-template-rows: minmax(0, 2fr) minmax(0, 1fr); }
    .pg.n4.land button:first-child { grid-row: auto; grid-column: 1 / 4; }
    .pg .more { position: absolute; inset: 0; background: rgba(15, 23, 42, .5); color: #fff; font-size: 28px; font-weight: 600; display: flex; align-items: center; justify-content: center; }
    /* on wide screens the feed stays at a comfortable reading width, centred in its column */
    @media (min-width: 1200px) { .hm-feedcol > * { max-width: 680px; margin-left: auto; margin-right: auto; } }
    /* photo viewer */
    .pv .modal-content { background: transparent; border: 0; }
    /* two layers: the photo from the post shows at once, clear; a sharper copy swaps in over it when it arrives */
    .pv-stage { position: relative; display: grid; place-items: center; min-height: 60vh; user-select: none; touch-action: pan-y; }
    .pv-stage > img { grid-area: 1 / 1; width: 100%; height: 84vh; object-fit: contain; transition: opacity .3s ease; }
    .pv-stage .pv-lo { opacity: 0; }               /* the photo from the post: clear, shown as soon as it is ready */
    .pv-stage .pv-lo.ready { opacity: 1; }
    #photoModal.show { background: rgba(10, 14, 22, .92); }
    .pv-stage .pv-hi { opacity: 0; }
    .pv-stage .pv-hi.on { opacity: 1; }
    .pv-spin { grid-area: 1 / 1; z-index: 2; width: 52px; height: 52px; border-radius: 50%; border: 4px solid rgba(255, 255, 255, .3); border-top-color: #fff; background: rgba(15, 23, 42, .55); box-shadow: 0 2px 12px rgba(0, 0, 0, .35); animation: pvspin .8s linear infinite; opacity: 0; transition: opacity .2s; pointer-events: none; }
    .pv-spin.on { opacity: 1; }
    .pv-spin.mini { width: 28px; height: 28px; border-width: 3px; align-self: start; justify-self: end; margin: 14px; }   /* sharper copy on its way */
    @keyframes pvspin { to { transform: rotate(360deg); } }
    .pv-nav { position: absolute; top: 50%; transform: translateY(-50%); border: 0; width: 44px; height: 44px; border-radius: 50%; background: rgba(255, 255, 255, .9); color: #1f2937; font-size: 18px; box-shadow: 0 2px 10px rgba(0, 0, 0, .25); }
    .pv-nav.prev { left: 6px; } .pv-nav.next { right: 6px; }
    .pv-top { display: flex; align-items: center; color: #fff; margin-bottom: 8px; }
    .pv-top .c { font-size: 14px; opacity: .9; }
    .pc-sum { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--sub); padding: 10px 2px 8px; min-height: 20px; }
    .pc-sum .emo { display: inline-flex; }
    .pc-sum .emo span { width: 20px; height: 20px; border-radius: 50%; background: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 12px; box-shadow: 0 0 0 2px #fff; margin-left: -4px; }
    .pc-sum .emo span:first-child { margin-left: 0; }
    .pc-sum button { border: 0; background: none; padding: 0; color: inherit; font-size: inherit; }
    .pc-sum button:hover { text-decoration: underline; }
    .pc-sum .cc { margin-left: auto; }
    .pc-acts { display: flex; border-top: 1px solid var(--line); padding: 4px 0; gap: 4px; }
    .pc-acts > * { flex: 1; }
    .pc-act { width: 100%; border: 0; background: none; border-radius: 10px; padding: 8px 6px; font-size: 14px; font-weight: 500; color: #4b5563; display: inline-flex; align-items: center; justify-content: center; gap: 7px; transition: background .12s; }
    .pc-act:hover { background: var(--soft); }
    .pc-act:disabled { opacity: .5; }
    .pc-act .e { font-size: 16px; line-height: 1; }
    .pc-act.r-like { color: #1967d2; } .pc-act.r-clap { color: #b06000; } .pc-act.r-love { color: #c5221f; } .pc-act.r-celebrate { color: #7b1fa2; }
    .rx { position: relative; }
    .rx-pick { position: absolute; bottom: calc(100% + 4px); left: 50%; transform: translateX(-50%) translateY(6px); background: #fff; border-radius: 28px; padding: 5px 8px; display: flex; gap: 2px; box-shadow: 0 6px 24px rgba(15, 23, 42, .18); opacity: 0; pointer-events: none; transition: opacity .15s, transform .15s; z-index: 5; }
    .rx.show .rx-pick { opacity: 1; transform: translateX(-50%) translateY(0); pointer-events: auto; }
    .rx-pick button { border: 0; background: none; font-size: 24px; width: 42px; height: 42px; border-radius: 50%; transition: transform .12s; line-height: 1; }
    .rx-pick button:hover { transform: scale(1.25) translateY(-3px); }
    .pc-note { font-size: 12.5px; color: var(--sub); text-align: center; padding: 8px 0 10px; border-top: 1px solid var(--line); }
    /* comments */
    .cm { border-top: 1px solid var(--line); padding: 10px 0 8px; display: none; }
    .cm.open { display: block; }
    .cm-item { display: flex; gap: 9px; margin-bottom: 10px; }
    .cm-bub { background: var(--soft); border-radius: 14px; padding: 7px 12px; min-width: 0; }
    .cm-bub .n { font-weight: 600; font-size: 13px; }
    .cm-bub .t { font-size: 14px; color: #2b3442; overflow-wrap: anywhere; }
    .cm-sub { font-size: 12px; color: var(--mute); margin: 2px 0 0 12px; display: flex; gap: 10px; }
    .cm-sub button { border: 0; background: none; padding: 0; color: var(--sub); font-size: 12px; font-weight: 500; }
    .cm-sub button:hover { color: #d93025; }
    .cm-form { display: flex; gap: 9px; align-items: flex-end; }
    .cm-input { flex: 1; display: flex; align-items: flex-end; background: var(--soft); border-radius: 20px; padding: 4px 4px 4px 14px; transition: box-shadow .15s, background .15s; }
    .cm-input:focus-within { background: #fff; box-shadow: 0 0 0 2px #d6e4fd; }
    .cm-input textarea { flex: 1; border: 0; background: transparent; resize: none; outline: none; font-size: 14px; padding: 6px 0; max-height: 120px; line-height: 1.4; }
    .cm-input button { border: 0; background: none; width: 34px; height: 34px; border-radius: 50%; color: var(--blue); flex: none; }
    .cm-input button:disabled { color: #b6c2d4; }
    .cm-load { font-size: 13px; color: var(--sub); padding: 4px 0 10px; }
    .cm-all { border: 0; background: none; padding: 0 0 10px; color: #4b5563; font-weight: 600; font-size: 13.5px; }
    .cm-replies { margin-left: 41px; }
    .cm-item.reply { margin-bottom: 8px; }
    .cm-item.reply .cm-bub { padding: 6px 11px; }
    .cm-vr, .cm-rform { margin: -4px 0 10px 41px; }
    .cm-vr { border: 0; background: none; padding: 0; color: #4b5563; font-weight: 600; font-size: 13px; display: inline-flex; gap: 6px; align-items: center; }
    .cm-vr:hover { text-decoration: underline; }
    .cm-sub .rp:hover, .cm-sub .lk:hover { color: var(--blue); }
    .cm-sub .lk.on { color: var(--blue); }
    .vis { display: inline-block; font-size: 10.5px; font-weight: 600; border-radius: 10px; padding: 0 7px; margin-left: 6px; vertical-align: 1px; background: #fef3e0; color: #8a5a00; }
    .cm-sub .lk.r-clap { color: #b06000; } .cm-sub .lk.r-love { color: #c5221f; } .cm-sub .lk.r-celebrate { color: #7b1fa2; }
    .crx { display: inline-flex; }
    .crx .rx-pick { left: 0; transform: translateY(6px); padding: 3px 5px; }
    .crx.show .rx-pick { transform: translateY(0); }
    .crx .rx-pick button { font-size: 19px; width: 34px; height: 34px; }
    .cm-bub { position: relative; }
    .cm-bub:has(.cm-likes) { margin-bottom: 7px; }
    .cm-likes { position: absolute; right: -8px; bottom: -9px; background: #fff; border-radius: 12px; padding: 0 6px; font-size: 11.5px; line-height: 18px; color: #4b5563; box-shadow: 0 1px 3px rgba(15, 23, 42, .18); white-space: nowrap; }
    .cm-all:hover { text-decoration: underline; }
    .fd-more { text-align: center; padding: 4px 0 20px; }
    .fd-empty { text-align: center; color: var(--sub); padding: 36px 16px; }
    .fd-empty i { font-size: 30px; color: #c3cfe2; display: block; margin-bottom: 6px; }
    .sk { background: linear-gradient(90deg, #f1f3f7 25%, #e8ebf1 37%, #f1f3f7 63%); background-size: 400% 100%; animation: sk 1.4s ease infinite; border-radius: 8px; }
    @keyframes sk { 0% { background-position: 100% 50%; } 100% { background-position: 0 50%; } }

    /* ---------- leaderboard */
    .lb-tabs { display: inline-flex; background: var(--soft); border-radius: 10px; padding: 3px; margin-bottom: 12px; }
    .lb-tabs button { border: 0; background: none; border-radius: 8px; padding: 4px 11px; font-size: 12.5px; color: #4b5563; font-weight: 500; }
    .lb-tabs button.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
    .lb-pane { display: none; } .lb-pane.on { display: block; }
    .lb-row { display: flex; align-items: center; gap: 10px; padding: 7px 4px; border-radius: 10px; }
    .lb-row.me { background: #f1f6ff; }
    .lb-rk { width: 26px; height: 26px; line-height: 26px; border-radius: 50%; text-align: center; font-weight: 700; color: var(--sub); font-size: 13px; flex: none; }
    .lb-rk.m1 { background: #fdf0c4; color: #8a6100; }   /* gold */
    .lb-rk.m2 { background: #e9edf2; color: #4b5563; }   /* silver */
    .lb-rk.m3 { background: #f6e3d3; color: #8a4b16; }   /* bronze */
    .hm-h .hi { width: 30px; height: 30px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; font-size: 15px; flex: none; }
    .hm-h .hi.gem { background: #e8f0fe; color: #1a73e8; }
    .hm-h .hi.ann { background: #fdecea; color: #c5221f; }
    .hm-h .hi.rec { background: #fef3e0; color: #b06000; }
    .hm-h .hi.pol { background: #e6f4ea; color: #1e8e3e; }
    .hm-h .hi.lnk { background: #f1f3f4; color: #5f6368; }
    .hm-h .t { display: inline-flex; align-items: center; gap: 9px; }
    .lb-row .nm { min-width: 0; flex: 1; font-size: 14px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .lb-row .nm small { display: block; color: var(--sub); font-weight: 400; font-size: 12px; }
    .lb-g { font-weight: 700; color: #7a4b00; background: #fff4d6; border-radius: 20px; padding: 2px 10px; font-size: 13px; white-space: nowrap; }
    .lb-mine { margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--line); font-size: 13px; color: var(--sub); }
    .lb-mine b { color: var(--ink); }
    /* ---------- anniversaries / recognitions */
    .an-row, .rc-row { display: flex; align-items: center; gap: 10px; padding: 6px 0; }
    .an-row .nm, .rc-row .nm { flex: 1; min-width: 0; font-size: 14px; font-weight: 500; line-height: 1.3; }
    .an-row .nm small, .rc-row .nm small { display: block; color: var(--sub); font-weight: 400; font-size: 12.5px; }
    .an-when { font-size: 12px; font-weight: 600; color: var(--sub); white-space: nowrap; }
    .an-when.today { color: #c26401; }
    .hm-none { font-size: 13.5px; color: var(--sub); }
    .ql-links a { display: flex; align-items: center; gap: 10px; padding: 7px 8px; border-radius: 10px; color: #374151; font-size: 14px; }
    .ql-links a:hover { background: var(--soft); }
    .ql-links a i { color: var(--blue); }
    /* poll keeps its own markup */
    .hm .poll-question { font-weight: 600; }
    .hm-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%) translateY(20px); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); opacity: 0; transition: opacity .2s, transform .2s; z-index: 2000; pointer-events: none; max-width: 92vw; }
    .hm-toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    @media (max-width: 575px) {
      .hm-card { padding: 14px; border-radius: 14px; }
      .pc { padding: 14px 14px 4px; }
      .yd-grid { grid-template-columns: 1fr 1fr; gap: 8px; }
      .yd-tile .v { font-size: 15px; }
      .cp-seg { margin-left: 0; }
      .cp-head { flex-wrap: wrap; }
    }
    @media (max-width: 359px) { .pc-act span.l { display: none; } }

    /* Home calendar (same look as the interview slots and leave calendars) */
    .hc { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; --c-hol: #d93025; --c-ev: #1e8e3e; }
    .hc-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 12px; }
    .hc-top .card-title { padding: 0; }
    .hc-add { border-radius: 20px; padding: 6px 14px; font-weight: 600; font-size: 13px; box-shadow: 0 1px 3px rgba(60, 64, 67, .3); background: #fff; border: 0; display: inline-flex; align-items: center; gap: 6px; color: #3c4043; text-decoration: none; white-space: nowrap; }
    .hc-add:hover { box-shadow: 0 2px 6px rgba(60, 64, 67, .35); background: #f8fafd; color: #3c4043; }
    .hc-add i { color: var(--c-blue); font-size: 17px; line-height: 1; }
    .hc-bar { display: flex; align-items: center; gap: 6px; margin-bottom: 8px; }
    .hc-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 3px 12px; font-weight: 500; font-size: 13px; color: #3c4043; }
    .hc-bar .today:hover { background: #f8f9fa; }
    .hc-bar .nav { display: flex; }
    .hc-bar .nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
    .hc-bar .nav button:hover { background: #f1f3f4; }
    .hc-title { font-size: 16px; font-weight: 500; color: #3c4043; white-space: nowrap; margin-left: 2px; }
    .hc-main { position: relative; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; }
    .hc-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: hcld 1s linear infinite; display: none; z-index: 2; }
    .hc-main.busy .hc-loading { display: block; }
    @keyframes hcld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
    .hc-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
    .hc-grid .dh { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
    .hc-grid .dh.sun { color: var(--c-hol); }
    .hc-day { border: 0; background: none; padding: 5px 0 4px; display: flex; flex-direction: column; align-items: center; gap: 2px; min-height: 46px; border-radius: 0; transition: background .12s; }
    .hc-day:hover { background: #f8fafd; }
    .hc-day .n { width: 28px; height: 28px; line-height: 28px; border-radius: 50%; font-size: 13px; color: #3c4043; }
    .hc-day.sun .n { color: var(--c-hol); }
    .hc-day.out .n { color: #b0b5bd; }
    .hc-day.hol:not(.out) .n { background: #fce8e6; color: #a50e0e; }
    .hc-day.today .n { background: var(--c-blue); color: #fff; font-weight: 600; }
    .hc-day.sel .n { box-shadow: inset 0 0 0 2px var(--c-blue); }
    .hc-day .dots { display: flex; gap: 3px; height: 6px; }
    .hc-day .dots i { width: 5px; height: 5px; border-radius: 50%; }
    .hc-day .dots .h { background: var(--c-hol); }
    .hc-day .dots .e { background: var(--c-ev); }
    .hc-day.out .dots i { opacity: .45; }
    .hc-legend { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--c-sub); margin: 10px 2px 0; }
    .hc-legend span { display: inline-flex; align-items: center; gap: 5px; }
    .hc-legend i { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
    /* coming up */
    .hc-up { margin-top: 14px; border-top: 1px solid var(--c-line); padding-top: 10px; }
    .hc-up h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 6px; }
    .hc-item { display: flex; align-items: center; gap: 10px; padding: 6px 6px; border-radius: 8px; cursor: pointer; border: 0; background: none; width: 100%; text-align: left; }
    .hc-item:hover { background: #f8fafd; }
    .hc-item .dt { width: 38px; flex: none; text-align: center; line-height: 1.05; }
    .hc-item .dt b { display: block; font-size: 17px; font-weight: 500; color: #3c4043; }
    .hc-item .dt small { font-size: 10.5px; color: var(--c-sub); text-transform: uppercase; }
    .hc-item .bar { width: 3px; align-self: stretch; border-radius: 2px; flex: none; }
    .hc-item .bar.h { background: var(--c-hol); }
    .hc-item .bar.e { background: var(--c-ev); }
    .hc-item .tx { min-width: 0; font-size: 13px; color: #3c4043; }
    .hc-item .tx div { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .hc-item .tx small { color: var(--c-sub); }
    .hc-none { font-size: 13px; color: var(--c-sub); padding: 4px 6px; }
    .hc-more { border: 0; background: none; color: var(--c-blue); font-size: 13px; font-weight: 500; padding: 4px 6px; }
    /* date details */
    .dd-sec { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; margin: 4px 0 8px; }
    .dd-item { border: 1px solid #eef0f3; border-left: 3px solid var(--k); border-radius: 10px; padding: 10px 14px; margin-bottom: 10px; }
    .dd-item.h { --k: #d93025; } .dd-item.e { --k: #1e8e3e; }
    .dd-item .top { display: flex; align-items: flex-start; gap: 10px; }
    .dd-item .nm { font-weight: 600; }
    .dd-pill { margin-left: auto; display: inline-block; font-size: 11.5px; font-weight: 600; padding: 2px 9px; border-radius: 20px; white-space: nowrap; }
    .dd-item.h .dd-pill { background: #fce8e6; color: #a50e0e; } .dd-item.e .dd-pill { background: #e6f4ea; color: #0d652d; }
    .dd-item .desc { margin-top: 6px; font-size: 13.5px; color: #3c4043; white-space: pre-line; }
    .dd-item .kv { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 6px 16px; margin-top: 8px; font-size: 13px; }
    .dd-item .kv span { display: block; font-size: 11px; color: #6b7280; text-transform: uppercase; letter-spacing: .03em; }
  </style>
</head>

<body>

  <?php include 'includes/header.php'; ?>
  <?php include 'inactive_session_expire_check.php'; ?>

  <main id="main" class="main">
    <section class="section dashboard hm">
      <?php include __DIR__ . '/attendance_alert_widget.php'; // own attendance days that need attention (attendance_alerts.php)
      ?>

      <!-- Your day -->
      <div class="hm-card yd">
        <div class="yd-top">
          <h2><?php echo $h("$greeting, $firstName!"); ?></h2>
          <div class="dt"><?php echo date('l, j F Y'); ?></div>
        </div>
        <div class="yd-grid">
          <?php if ($todayHolidays): ?>
            <div class="yd-tile t-hol">
              <div class="k"><i class="bi bi-flag"></i> Holiday today</div>
              <div class="v"><?php echo $h(implode(', ', $todayHolidays)); ?></div>
              <div class="s">Enjoy the day off</div>
            </div>
          <?php elseif ($todayEvents): $ev0 = $todayEvents[0]; ?>
            <button type="button" class="yd-tile t-ev" data-cal-day="<?php echo $today; ?>">
              <div class="k"><i class="bi bi-calendar-event"></i> Today</div>
              <div class="v"><?php echo $h($ev0['event_name']); ?></div>
              <div class="s"><?php echo $ev0['is_full_day'] === 't' || empty($ev0['event_start_time']) ? 'Full day' : 'From ' . date('g:i a', strtotime($ev0['event_start_time'])); ?><?php echo count($todayEvents) > 1 ? ' · +' . (count($todayEvents) - 1) . ' more' : ''; ?></div>
            </button>
          <?php else: ?>
            <div class="yd-tile">
              <div class="k"><i class="bi bi-calendar3"></i> Today</div>
              <div class="v"><?php echo $isSunday ? 'Sunday' : 'Regular day'; ?></div>
              <div class="s">No events planned</div>
            </div>
          <?php endif; ?>

          <?php
          $pin = $punch['pin'] ?? null;
          $pout = ($punch['n'] ?? 0) > 1 ? $punch['pout'] : null;
          if ($onLeaveMe): ?>
            <a class="yd-tile" href="leave.php">
              <div class="k"><i class="bi bi-cup-hot"></i> Attendance</div>
              <div class="v">On leave</div>
              <div class="s"><?php echo $h($onLeaveMe['typeofleave'] ?: 'Leave'); ?><?php echo $onLeaveMe['halfday'] == 1 ? ' · half day' : ''; ?></div>
            </a>
          <?php elseif ($pin): ?>
            <div class="yd-tile t-ok">
              <div class="k"><i class="bi bi-check2-circle"></i> Attendance</div>
              <div class="v">In at <?php echo date('g:i a', strtotime($pin)); ?></div>
              <div class="s"><?php echo $pout ? 'Last punch ' . date('g:i a', strtotime($pout)) : 'No exit punch yet'; ?></div>
            </div>
          <?php elseif ($todayHolidays || $isSunday): ?>
            <div class="yd-tile">
              <div class="k"><i class="bi bi-clock"></i> Attendance</div>
              <div class="v">No work today</div>
              <div class="s"><?php echo $todayHolidays ? 'Holiday' : 'Sunday'; ?></div>
            </div>
          <?php else: ?>
            <div class="yd-tile t-warn">
              <div class="k"><i class="bi bi-clock"></i> Attendance</div>
              <div class="v">Not punched in</div>
              <div class="s">No punch recorded today</div>
            </div>
          <?php endif; ?>

          <button type="button" class="yd-tile" id="ydTasks">
            <div class="k"><i class="bi bi-list-check"></i> Pending tasks</div>
            <div class="v" id="ydTasksN">–</div>
            <div class="s" id="ydTasksS">Checking…</div>
          </button>

          <a class="yd-tile" href="leave.php">
            <div class="k"><i class="bi bi-calendar2-check"></i> Leave balance</div>
            <div class="v">CL <?php echo $hmNum($lb['cl']); ?> · SL <?php echo $hmNum($lb['sl']); ?></div>
            <div class="s">Leave year <?php echo $h($lyear); ?></div>
          </a>

          <?php if ($canSeeTeam): ?>
            <div class="yd-tile yd-team" id="ydTeam"<?php echo $teamLink ? ' data-href="' . $h($teamLink) . '" role="link" tabindex="0" title="Tap to open the In/Out tracker"' : ''; ?>>
              <?php echo tt_card_inner($tt); ?>
            </div>
          <?php else: ?>
            <div class="yd-tile" title="<?php echo $h(implode(', ', array_column($onLeave, 'fullname'))); ?>">
              <div class="k"><i class="bi bi-people"></i> On leave today</div>
              <?php if ($onLeave): ?>
                <div class="yd-stack">
                  <?php foreach (array_slice($onLeave, 0, 4) as $p) echo $hmAvatar($p['fullname'], $p['photo'], 28); ?>
                  <span class="more"><?php echo count($onLeave) . ' ' . (count($onLeave) === 1 ? 'person' : 'people'); ?></span>
                </div>
                <div class="s"><?php echo $h(implode(', ', array_map(fn($p) => explode(' ', trim($p['fullname']))[0], array_slice($onLeave, 0, 3)))); ?><?php echo count($onLeave) > 3 ? '…' : ''; ?></div>
              <?php else: ?>
                <div class="v">No one on leave</div>
                <div class="s"><?php echo $isAdmin || $myDepb === '' ? 'Across all centres' : 'In your centre'; ?></div>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="row">
        <!-- Feed -->
        <div class="col-lg-8 hm-feedcol">
          <!-- Composer -->
          <div class="hm-card cp" id="cp">
            <div class="cp-closed">
              <?php echo $hmAvatar($fullname, $meRow['photo'] ?? null, 42); ?>
              <button type="button" class="cp-open-btn" data-open="update">Share an update, <?php echo $h($firstName); ?>…</button>
            </div>
            <div class="cp-quick">
              <button type="button" data-open="update"><i class="bi bi-pencil-square i2"></i> Update</button>
              <button type="button" data-open="event"><i class="bi bi-calendar-event i1"></i> Event post</button>
              <button type="button" data-open="photo"><i class="bi bi-images i3"></i> Photos</button>
              <button type="button" data-open="video"><i class="bi bi-play-btn" style="color:#d93025"></i> Video</button>
            </div>

            <form class="cp-form" id="cpForm" novalidate>
              <div class="cp-head">
                <?php echo $hmAvatar($fullname, $meRow['photo'] ?? null, 40); ?>
                <div class="who"><?php echo $h($fullname); ?><small>Posting to the home page</small></div>
                <div class="cp-seg" role="group" aria-label="Post type">
                  <button type="button" data-kind="update" class="on">General update</button>
                  <button type="button" data-kind="event">About an event</button>
                </div>
              </div>
              <div class="cp-event">
                <select id="cpEvent" style="width:100%"><option value=""></option></select>
                <div class="form-text">Search by event name or ID. The post takes the event's date and centre.</div>
              </div>
              <div class="cp-editor-wrap">
                <div id="cpEditor"></div>
              </div>
              <div class="cp-meta"><span>Tip: paste a link and it becomes clickable</span><span id="cpCount">0 / 5000</span></div>
              <div class="cp-tools">
                <button type="button" id="cpAddPhotos"><i class="bi bi-images i3"></i> Photos</button>
                <button type="button" id="cpAddVideo"><i class="bi bi-play-btn i4"></i> Video</button>
                <span class="cnt" id="cpMediaCount"></span>
              </div>
              <div class="cp-drop" id="cpDrop"><i class="bi bi-images"></i> Drop photos here, or click to choose <span class="d-block small">Up to 10 photos · JPG, PNG or WebP · large photos are made smaller automatically</span></div>
              <div class="cp-tiles" id="cpTiles"></div>
              <input type="file" id="cpFile" accept="image/*" multiple hidden>
              <input type="file" id="cpVidFile" accept="video/mp4,video/webm,video/quicktime" hidden>
              <div class="cp-vid" id="cpVid">
                <div class="pick">
                  <div class="row1"><input type="url" id="cpVidLink" placeholder="Paste a YouTube or Google Drive video link"><button type="button" class="hm-btn pri" id="cpVidUse">Add</button></div>
                  <div class="or">or <button type="button" id="cpVidUpload">upload a short video</button> (MP4, WebM or MOV, up to 25 MB). Longer videos: put them on YouTube or Google Drive and paste the link.</div>
                </div>
                <div class="prog" hidden>Uploading video… <span class="pc">0%</span><div class="bar"><i></i></div></div>
                <div class="shown" hidden><button type="button" class="x" id="cpVidRemove" aria-label="Remove video"><i class="bi bi-x-lg"></i></button><div class="vid-box"></div><div class="small text-muted mt-1 note"></div></div>
              </div>
              <div class="alert alert-danger cp-err" id="cpErr"></div>
              <div class="cp-foot">
                <div class="note"><i class="bi bi-shield-check"></i> An admin reviews posts before they appear.</div>
                <button type="button" class="hm-btn ghost" id="cpCancel">Cancel</button>
                <button type="submit" class="hm-btn pri" id="cpSubmit" disabled><span class="spinner-border spinner-border-sm d-none"></span> Post</button>
              </div>
            </form>
          </div>

          <div class="fd-filters" id="fdFilters" role="tablist">
            <button type="button" class="on" data-f="all">All</button>
            <button type="button" data-f="events">Events</button>
            <button type="button" data-f="updates">Updates</button>
            <button type="button" data-f="mine">My posts</button>
          </div>
          <div id="feed"></div>
          <div class="fd-more"><button type="button" class="hm-btn ghost d-none" id="fdMore">Show more posts</button></div>
        </div>

        <!-- Side column -->
        <div class="col-lg-4">
          <div class="hm-card hc">
                      <div>
                        <div class="hc-top">
                          <h5 class="card-title mb-0">Calendar</h5>
                          <a href="create_event.php" class="hc-add" id="createEventBtn"><i class="bi bi-plus-lg"></i> Create event</a>
                        </div>
                        <div class="hc-bar">
                          <button type="button" class="today" id="hcToday">Today</button>
                          <div class="nav">
                            <button type="button" id="hcPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                            <button type="button" id="hcNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
                          </div>
                          <div class="hc-title" id="hcTitle"></div>
                        </div>
                        <div class="hc-main" id="hcMain">
                          <div class="hc-loading"></div>
                          <div class="hc-grid" id="hcGrid"></div>
                        </div>
                        <div class="hc-legend">
                          <span><i style="background:#1a73e8"></i> Today</span>
                          <span><i style="background:#d93025"></i> Holiday</span>
                          <span><i style="background:#1e8e3e"></i> Event</span>
                        </div>
                        <div class="hc-up">
                          <h6 id="hcUpTitle">Coming up</h6>
                          <div id="hcUp"></div>
                        </div>
                      </div>
                    </div>

          <!-- Gems leaderboard -->
          <div class="hm-card">
            <div class="hm-h"><span class="t"><span class="hi gem"><i class="bi bi-gem"></i></span>Gems leaderboard</span><a class="r" href="gems-mart.php">Gems mart</a></div>
            <div class="lb-tabs" role="tablist">
              <?php $first = true; foreach ($boards as $k => $b): ?>
                <button type="button" data-lb="<?php echo $k; ?>" class="<?php echo $first ? 'on' : ''; ?>"><?php echo $h($b['label']); ?></button>
              <?php $first = false; endforeach; ?>
            </div>
            <?php $first = true; foreach ($boards as $k => $b): ?>
              <div class="lb-pane <?php echo $first ? 'on' : ''; ?>" data-lbp="<?php echo $k; ?>">
                <?php if (!$b['top']): ?>
                  <div class="hm-none">No gems awarded <?php echo $k === 'month' ? 'this month' : ($k === 'year' ? 'this year' : ''); ?> yet.</div>
                <?php else: foreach ($b['top'] as $r): $rk = (int)$r['rk']; ?>
                  <div class="lb-row <?php echo $r['id'] === $me ? 'me' : ''; ?>">
                    <span class="lb-rk m<?php echo $rk; ?>"><?php echo $rk; ?></span>
                    <?php echo $hmAvatar($r['fullname'], $r['photo'], 32); ?>
                    <span class="nm"><?php echo $h($r['fullname']); ?><small><?php echo (int)$r['awards']; ?> award<?php echo $r['awards'] == 1 ? '' : 's'; ?></small></span>
                    <span class="lb-g"><?php echo $hmNum($r['gems']); ?></span>
                  </div>
                <?php endforeach; ?>
                  <div class="lb-mine">
                    <?php if ($b['mine'] && (int)$b['mine']['rk'] > 5): ?>
                      You're <b>#<?php echo (int)$b['mine']['rk']; ?></b> of <?php echo $b['count']; ?> with <b><?php echo $hmNum($b['mine']['gems']); ?></b> gems.
                    <?php elseif ($b['mine']): ?>
                      You're in the top 5 – well done!
                    <?php else: ?>
                      No gems for you <?php echo $k === 'all' ? 'yet' : 'in this period'; ?>. Recognitions earn gems.
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php $first = false; endforeach; ?>
          </div>

          <!-- Work anniversaries -->
          <div class="hm-card">
            <div class="hm-h"><span class="t"><span class="hi ann"><i class="bi bi-calendar-heart"></i></span>Work anniversaries</span><span class="r text-muted">Next 7 days</span></div>
            <?php if (!$anniv): ?>
              <div class="hm-none">No work anniversaries this week.</div>
            <?php else: foreach (array_slice($anniv, 0, 6) as $a): ?>
              <div class="an-row">
                <?php echo $hmAvatar($a['fullname'], $a['photo'], 36); ?>
                <span class="nm"><?php echo $h($a['fullname']); ?><small><?php echo $a['years']; ?> year<?php echo $a['years'] == 1 ? '' : 's'; ?> at RSSI</small></span>
                <span class="an-when <?php echo $a['in'] === 0 ? 'today' : ''; ?>"><?php echo $a['in'] === 0 ? 'Today' : ($a['in'] === 1 ? 'Tomorrow' : date('D, j M', strtotime($a['on']))); ?></span>
              </div>
            <?php endforeach; if (count($anniv) > 6): ?><div class="hm-none mt-1">+<?php echo count($anniv) - 6; ?> more this week</div><?php endif; endif; ?>
          </div>

          <!-- Opinion poll -->
          <div class="hm-card">
            <div class="hm-h"><span class="t"><span class="hi pol"><i class="bi bi-bar-chart"></i></span>Opinion poll</span><a class="r" href="polls.php" title="View poll archives">Archives →</a></div>
                        <?php
                        // Get the latest active poll
                        $latest_poll = get_latest_active_poll($con);
                        $user = get_user_id();
                        $user_id = $user ? $user['id'] : null;
                        $is_student = $user ? $user['is_student'] : false;

                        if ($latest_poll):
                          $poll_id = $latest_poll['poll_id'];
                          $has_voted = $user ? has_voted($con, $poll_id, $user_id, $is_student) : false;
                          $expired = is_poll_expired($con, $poll_id);
                          $results = get_poll_results($con, $poll_id);
                          $total_votes = array_sum(array_column($results, 'vote_count'));
                        ?>

                          <p class="poll-question"><?= htmlspecialchars($latest_poll['question']) ?></p>

                          <?php if (!$has_voted && !$expired && $user): ?>
                            <!-- Voting Form -->
                            <form action="polls.php" method="POST">
                              <input type="hidden" name="action" value="vote">
                              <input type="hidden" name="poll_id" value="<?= $poll_id ?>">
                              <div class="poll-options">
                                <?php foreach ($results as $option): ?>
                                  <div class="form-check mb-3">
                                    <input class="form-check-input no-required-mark"
                                      type="<?= $latest_poll['is_multiple_choice'] == 't' ? 'checkbox' : 'radio' ?>"
                                      name="<?= $latest_poll['is_multiple_choice'] == 't' ? 'option_id[]' : 'option_id' ?>"
                                      id="option_<?= $option['option_id'] ?>"
                                      value="<?= $option['option_id'] ?>"
                                      <?= $latest_poll['is_multiple_choice'] != 't' ? 'required' : '' ?>>
                                    <label class="form-check-label" for="option_<?= $option['option_id'] ?>">
                                      <?= htmlspecialchars($option['option_text']) ?>
                                    </label>
                                  </div>
                                <?php endforeach; ?>
                              </div>
                              <button type="submit" class="btn btn-primary mt-3">Vote</button>
                            </form>
                          <?php else: ?>
                            <!-- Results Display -->
                            <?php if ($has_voted): ?>
                              <div class="alert alert-success mb-3">
                                <i class="bi bi-check-circle"></i> You voted in this poll
                              </div>
                            <?php elseif ($expired): ?>
                              <div class="alert alert-warning mb-3">
                                <i class="bi bi-exclamation-circle"></i> This poll has closed
                              </div>
                            <?php elseif (!$user): ?>
                              <div class="alert alert-info mb-3">
                                <i class="bi bi-info-circle"></i> Please login to vote
                              </div>
                            <?php endif; ?>

                            <div class="poll-results">
                              <div class="results-header">Results (<?= $total_votes ?> votes)</div>
                              <?php foreach ($results as $option): ?>
                                <div class="poll-option mb-2">
                                  <div class="option-text">
                                    <?= htmlspecialchars($option['option_text']) ?>
                                    (<?= $option['vote_count'] ?> votes, <?= $total_votes > 0 ? round(($option['vote_count'] / $total_votes) * 100, 1) : 0 ?>%)
                                  </div>
                                  <div class="progress" style="height: 6px;">
                                    <div class="progress-bar" style="width: <?= $total_votes > 0 ? ($option['vote_count'] / $total_votes) * 100 : 0 ?>%"></div>
                                  </div>
                                </div>
                              <?php endforeach; ?>
                            </div>

                            <a href="polls.php?poll_id=<?= $poll_id ?>" class="btn btn-outline-secondary mt-3">View Poll Details</a>
                          <?php endif; ?>

                        <?php else: ?>
                          <div class="alert alert-info">No active polls available at this time.</div>
                        <?php endif; ?>
          </div>

          <!-- Recognitions -->
          <div class="hm-card">
            <div class="hm-h"><span class="t"><span class="hi rec"><i class="bi bi-award"></i></span>Recognitions</span><a class="r" href="my_certificate.php">My certificates</a></div>
            <?php if (!$recognitions): ?>
              <div class="hm-none">No recognitions to show yet.</div>
            <?php else: foreach ($recognitions as $r): ?>
              <div class="rc-row">
                <?php echo $hmAvatar($r['fullname'], $r['photo'], 36); ?>
                <span class="nm"><?php echo $h($r['fullname']); ?><small><?php echo $h($r['badge_name']); ?> · <?php echo date('j M Y', strtotime($r['issuedon'])); ?></small></span>
                <?php if ((float)$r['gems'] > 0): ?><span class="lb-g">+<?php echo $hmNum($r['gems']); ?></span><?php endif; ?>
              </div>
            <?php endforeach; endif; ?>
          </div>

          <!-- Quick links -->
          <div class="hm-card ql-links">
            <div class="hm-h"><span class="t"><span class="hi lnk"><i class="bi bi-link-45deg"></i></span>Quick links</span></div>
            <a href="https://drive.google.com/drive/u/0/folders/14FVzPdcCP-w1Oy22Xwrexn7_XWSFqTaI" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Class Schedule (Google Drive)</a>
            <a href="https://ncert.nic.in/textbook.php" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> NCERT Textbooks PDF (I–XII)</a>
          </div>
        </div>
      </div>
    </section>

    <!-- Bootstrap Modal for Date Information -->
                    <div class="modal fade" id="dateInfoModal" tabindex="-1" aria-labelledby="dateInfoModalLabel" aria-hidden="true">
                      <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                        <div class="modal-content">
                          <div class="modal-header">
                            <h5 class="modal-title" id="dateInfoModalLabel">Date Information</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                          </div>
                          <div class="modal-body">
                            <!-- Content will be dynamically loaded here -->
                          </div>
                          <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                          </div>
                        </div>
                      </div>
                    </div>

    <!-- Who reacted -->
    <div class="modal fade" id="reactorsModal" tabindex="-1" aria-labelledby="reactorsTitle" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-sm">
        <div class="modal-content" style="border-radius:16px">
          <div class="modal-header"><h5 class="modal-title" id="reactorsTitle">Reactions</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
          <div class="modal-body" id="reactorsBody"></div>
        </div>
      </div>
    </div>
    <!-- Photo viewer -->
    <div class="modal fade pv" id="photoModal" tabindex="-1" aria-label="Photos" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
          <div class="pv-top"><span class="c" id="pvCount"></span><button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button></div>
          <div class="pv-stage" id="pvStage">
            <img class="pv-lo" id="pvLo" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="">
            <img class="pv-hi" id="photoModalImg" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="Photo">
            <span class="pv-spin" id="pvSpin" aria-hidden="true"></span>
            <button type="button" class="pv-nav prev" id="pvPrev" aria-label="Previous photo"><i class="bi bi-chevron-left"></i></button>
            <button type="button" class="pv-nav next" id="pvNext" aria-label="Next photo"><i class="bi bi-chevron-right"></i></button>
          </div>
        </div>
      </div>
    </div>
    <div class="hm-toast" id="hmToast" role="status" aria-live="polite"></div>
  </main><!-- End #main -->

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

  <!-- Vendor JS Files -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
  <script src="../assets_new/js/main.js"></script>
  <script src="https://cdn.quilljs.com/1.3.7/quill.min.js"></script>

  <script>
    // Home calendar: month grid with holiday and event dots, a "coming up" list, and day details
    document.addEventListener('DOMContentLoaded', function() {
      const $ = (id) => document.getElementById(id);
      if (!$('hcGrid')) return;
      const MONTH = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
      const MON = MONTH.map(m => m.slice(0, 3));
      const WD = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']; // week starts on Monday, as before
      const WDL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
      const pad = (n) => String(n).padStart(2, '0');
      const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
      const parse = (s) => { const [y, m, d] = String(s).split('-').map(Number); return new Date(y, m - 1, d); };
      const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
      const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
      const TODAY = iso(new Date());
      const modal = new bootstrap.Modal($('dateInfoModal'));
      const st = { month: new Date(new Date().getFullYear(), new Date().getMonth(), 1), sel: null, hol: new Set(), ev: new Set(), items: [], showAll: false, req: 0 };

      function range() {
        const first = st.month, last = new Date(first.getFullYear(), first.getMonth() + 1, 0);
        const a = addDays(first, -((first.getDay() + 6) % 7));
        const b = addDays(last, 6 - ((last.getDay() + 6) % 7));
        return [a, b];
      }

      async function load() {
        const [a, b] = range(), my = ++st.req;
        $('hcTitle').textContent = `${MONTH[st.month.getMonth()]} ${st.month.getFullYear()}`;
        draw(); // draw the empty month straight away
        $('hcMain').classList.add('busy');
        try {
          const r = await fetch(`calendar_dates_api.php?start=${iso(a)}&end=${iso(b)}`);
          if (!r.ok) throw new Error(r.status);
          const d = await r.json();
          if (my !== st.req) return;
          st.hol = new Set(d.holiday_dates || []);
          st.ev = new Set(d.event_dates || []);
          st.items = [...(d.holidays || []).map(x => ({ ...x, k: 'h' })), ...(d.events || []).map(x => ({ ...x, k: 'e' }))]
            .sort((x, y) => x.date.localeCompare(y.date) || x.k.localeCompare(y.k));
          draw();
        } catch (e) {
          if (my === st.req) $('hcUp').innerHTML = '<div class="hc-none">Could not load the calendar. Please try again.</div>';
        } finally {
          if (my === st.req) $('hcMain').classList.remove('busy');
        }
      }

      function draw() {
        const [a, b] = range(), m = st.month.getMonth();
        let html = WD.map((w, i) => `<div class="dh ${i === 6 ? 'sun' : ''}">${w}</div>`).join('');
        for (let d = new Date(a); d <= b; d = addDays(d, 1)) {
          const k = iso(d), h = st.hol.has(k), e = st.ev.has(k);
          const cls = ['hc-day', d.getMonth() !== m ? 'out' : '', d.getDay() === 0 ? 'sun' : '', h ? 'hol' : '', k === TODAY ? 'today' : '', k === st.sel ? 'sel' : ''].join(' ');
          const label = `${d.getDate()} ${MONTH[d.getMonth()]}${h ? ', holiday' : ''}${e ? ', event' : ''}`;
          html += `<button type="button" class="${cls}" data-day="${k}" aria-label="${label}"><span class="n">${d.getDate()}</span><span class="dots">${h ? '<i class="h"></i>' : ''}${e ? '<i class="e"></i>' : ''}</span></button>`;
        }
        $('hcGrid').innerHTML = html;
        drawUp();
      }

      // "Coming up": the rest of this month, or the whole of another month
      function drawUp() {
        const y = st.month.getFullYear(), m = st.month.getMonth();
        const ym = `${y}-${pad(m + 1)}`, isNow = TODAY.slice(0, 7) === ym;
        let list = st.items.filter(x => x.date.slice(0, 7) === ym && (!isNow || x.date >= TODAY));
        $('hcUpTitle').textContent = isNow ? 'Coming up this month' : `In ${MONTH[m]}`;
        if (!list.length) { $('hcUp').innerHTML = `<div class="hc-none">${isNow ? 'Nothing else this month.' : 'No holidays or events.'}</div>`; return; }
        const total = list.length;
        if (!st.showAll) list = list.slice(0, 5);
        $('hcUp').innerHTML = list.map(x => {
          const d = parse(x.date);
          return `<button type="button" class="hc-item" data-day="${x.date}">
              <span class="dt"><b>${d.getDate()}</b><small>${WDL[d.getDay()].slice(0, 3)}</small></span>
              <span class="bar ${x.k}"></span>
              <span class="tx"><div>${esc(x.name)}</div><small>${x.k === 'h' ? 'Holiday' : esc(x.type || 'Event')}${x.date === TODAY ? ' · Today' : ''}</small></span>
            </button>`;
        }).join('') + (total > 5 ? `<button type="button" class="hc-more" id="hcMore">${st.showAll ? 'Show less' : `Show all ${total}`}</button>` : '');
      }

      $('hcPrev').onclick = () => { st.month = new Date(st.month.getFullYear(), st.month.getMonth() - 1, 1); st.showAll = false; load(); };
      $('hcNext').onclick = () => { st.month = new Date(st.month.getFullYear(), st.month.getMonth() + 1, 1); st.showAll = false; load(); };
      $('hcToday').onclick = () => { st.month = new Date(new Date().getFullYear(), new Date().getMonth(), 1); st.showAll = false; load(); };
      document.querySelector('.hc').addEventListener('click', (e) => {
        if (e.target.closest('#hcMore')) { st.showAll = !st.showAll; drawUp(); return; }
        const b = e.target.closest('[data-day]');
        if (b) showDate(b.dataset.day);
      });

      // ---- day details
      async function showDate(k) {
        st.sel = k;
        document.querySelectorAll('.hc-day.sel').forEach(x => x.classList.remove('sel'));
        const cell = document.querySelector(`.hc-day[data-day="${k}"]`); if (cell) cell.classList.add('sel');
        const d = parse(k), title = `${WDL[d.getDay()]}, ${d.getDate()} ${MONTH[d.getMonth()]} ${d.getFullYear()}`;
        $('dateInfoModalLabel').textContent = title;
        const body = document.querySelector('#dateInfoModal .modal-body');
        body.innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary" role="status"></div><div class="small text-muted mt-2">Loading…</div></div>';
        modal.show();
        try {
          const r = await fetch(`date_details_api.php?date=${k}`);
          if (!r.ok) throw new Error(r.status);
          body.innerHTML = details(await r.json());
        } catch (e) {
          body.innerHTML = '<div class="alert alert-danger mb-0">Could not load this date. Please try again.</div>';
        }
      }

      function details(dd) {
        const hol = dd.holidays || [], evs = dd.events || [];
        if (!hol.length && !evs.length) return '<p class="text-muted mb-0"><i class="bi bi-calendar-x me-2"></i>No holidays or events on this day.</p>';
        let html = '';
        if (hol.length) {
          html += '<div class="dd-sec">Holidays</div>' + hol.map(h => `
            <div class="dd-item h"><div class="top"><div class="nm">${esc(h.name)}</div><span class="dd-pill">Holiday</span></div>
              <div class="kv"><div><span>Applies to</span>${esc(h.location_name || 'All centres')}</div></div></div>`).join('');
        }
        if (evs.length) {
          html += `<div class="dd-sec ${hol.length ? 'mt-3' : ''}">Events</div>` + evs.map(e => {
            const classes = e.applicable_classes ? String(e.applicable_classes).replace(/[{}"]/g, '').split(',').filter(Boolean).join(', ') : '';
            const time = e.is_full_day ? 'Full day' : [e.start_time, e.end_time].filter(Boolean).join(' – ') || '–';
            return `<div class="dd-item e"><div class="top"><div class="nm">${esc(e.name)}</div><span class="dd-pill">${esc(e.type || 'Event')}</span></div>
              ${e.description ? `<div class="desc">${esc(e.description)}</div>` : ''}
              <div class="kv">
                <div><span>Time</span>${esc(time)}</div>
                ${!e.is_full_day && e.reporting_time ? `<div><span>Reporting</span>${esc(e.reporting_time)}</div>` : ''}
                <div><span>Location</span>${esc(e.location || 'Not specified')}</div>
                ${classes ? `<div><span>Classes</span>${esc(classes)}</div>` : ''}
                <div><span>Created by</span>${esc(e.created_by_name || e.created_by || '–')}</div>
                ${e.updated_by_name ? `<div><span>Last updated by</span>${esc(e.updated_by_name)}</div>` : ''}
              </div></div>`;
          }).join('');
        }
        return html;
      }

      load();
    });
  </script>
  <script>
    // Home: "your day" tasks, post composer, feed with reactions, comments and pins, leaderboard tabs
    (function() {
      const ME_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
      const API = 'home_feed_api.php';
      const $ = (s, el = document) => el.querySelector(s);
      const $$ = (s, el = document) => [...el.querySelectorAll(s)];
      const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
      const EMO = { like: '👍', clap: '👏', love: '❤️', celebrate: '🎉' };
      const LBL = { like: 'Like', clap: 'Clap', love: 'Love', celebrate: 'Celebrate' };
      const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

      // a profile photo that fails to load falls back to initials
      document.addEventListener('error', (e) => {
        const img = e.target;
        if (!(img instanceof HTMLImageElement) || !img.classList.contains('hm-av')) return;
        const s = document.createElement('span');
        s.className = img.className; s.style.cssText = img.style.cssText; s.textContent = img.dataset.i || '?';
        img.replaceWith(s);
      }, true);

      function toast(msg) {
        const t = $('#hmToast'); t.textContent = msg; t.classList.add('show');
        clearTimeout(toast.t); toast.t = setTimeout(() => t.classList.remove('show'), 3200);
      }
      async function api(params, body) {
        const opt = { headers: { 'X-Requested-With': 'fetch' } };
        let url = API;
        if (body) { opt.method = 'POST'; opt.body = body instanceof FormData ? body : new URLSearchParams(body); }
        else url += '?' + new URLSearchParams(params);
        const r = await fetch(url, opt);
        let d = {}; try { d = await r.json(); } catch (e) {}
        if (!r.ok || !d.success) throw new Error(d.message || 'Something went wrong. Please try again.');
        return d;
      }
      const avatar = (p, size = 36) => p.photo
        ? `<img class="hm-av" style="width:${size}px;height:${size}px;font-size:${Math.round(size * .38)}px" src="${esc(p.photo)}" alt="" loading="lazy" data-i="${esc(p.initials)}">`
        : `<span class="hm-av" style="width:${size}px;height:${size}px;font-size:${Math.round(size * .38)}px">${esc(p.initials)}</span>`;
      function ago(ts) {
        const d = new Date(String(ts).replace(' ', 'T')), s = (Date.now() - d) / 1000;
        if (s < 60) return 'Just now';
        if (s < 3600) return Math.floor(s / 60) + ' min ago';
        if (s < 86400) return Math.floor(s / 3600) + ' h ago';
        if (s < 7 * 86400) { const n = Math.floor(s / 86400); return n === 1 ? 'Yesterday' : n + ' days ago'; }
        return `${d.getDate()} ${MON[d.getMonth()]}${d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : ''}`;
      }
      const full = (ts) => { const d = new Date(String(ts).replace(' ', 'T')); return d.toLocaleString('en-IN', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }); };

      /* ------------------------------------------------ your day: pending tasks */
      fetch('pending_tasks_api.php?action=summary', { headers: { 'X-Requested-With': 'fetch' } })
        .then(r => r.json()).then(d => {
          const n = d && d.success ? d.total : null;
          $('#ydTasksN').textContent = n === null ? '–' : n;
          $('#ydTasksS').textContent = n === null ? 'Open the bell to see them' : (n ? 'Tap to see them' : 'All caught up');
          if (n) $('#ydTasks').classList.add('t-warn');
        }).catch(() => { $('#ydTasksS').textContent = 'Open the bell to see them'; });
      $('#ydTasks').addEventListener('click', () => {
        const bell = document.getElementById('ptwBell');
        if (bell) { window.scrollTo({ top: 0, behavior: 'smooth' }); setTimeout(() => bell.click(), 250); }
      });
      $$('[data-cal-day]').forEach(b => b.addEventListener('click', () => {
        const cell = document.querySelector(`.hc-day[data-day="${b.dataset.calDay}"]`); if (cell) cell.click();
      }));

      /* ------------------------------------------------ leaderboard tabs */
      $$('[data-lb]').forEach(b => b.addEventListener('click', () => {
        $$('[data-lb]').forEach(x => x.classList.toggle('on', x === b));
        $$('[data-lbp]').forEach(p => p.classList.toggle('on', p.dataset.lbp === b.dataset.lb));
      }));

      /* ------------------------------------------------ composer */
      const cp = $('#cp'), form = $('#cpForm'), MAX = 5000;
      let quill = null, kind = 'update';
      function ensureEditor() {
        if (quill || !window.Quill) return;
        quill = new Quill('#cpEditor', {
          theme: 'snow',
          placeholder: 'What would you like to share? Celebrate a win, share class news, thank a colleague…',
          modules: { toolbar: [['bold', 'italic', 'underline'], [{ list: 'ordered' }, { list: 'bullet' }], ['link', 'blockquote'], ['clean']] }
        });
        quill.on('text-change', refresh);
      }
      const textLen = () => quill ? quill.getText().trim().length : 0;
      function refresh() {
        const n = textLen(), c = $('#cpCount');
        c.textContent = `${n} / ${MAX}`; c.classList.toggle('over', n > MAX);
        const hasMedia = typeof photos !== 'undefined' && (photos.some(p => p.status === 'done') || (video && video.src));
        $('#cpSubmit').disabled = (n === 0 && !hasMedia) || n > MAX || (kind === 'event' && !$('#cpEvent').value) || (typeof busy === 'function' && busy());
        $('#cpSubmit').title = typeof busy === 'function' && busy() ? 'Waiting for uploads to finish' : '';
      }
      function setKind(k) {
        kind = k;
        $$('.cp-seg button').forEach(b => b.classList.toggle('on', b.dataset.kind === k));
        form.classList.toggle('ev', k === 'event');
        refresh();
      }
      function open(what) {
        cp.classList.add('open'); ensureEditor();
        setKind(what === 'event' ? 'event' : 'update');
        if (what === 'photo') $('#cpFile').click();
        if (what === 'video') { $('#cpVid').classList.add('on'); setTimeout(() => $('#cpVidLink').focus(), 80); }
        setTimeout(() => quill && quill.focus(), 50);
      }
      function close() {
        cp.classList.remove('open'); if (quill) quill.setText('');
        clearMedia(); $('#cpErr').style.display = 'none';
        if (window.jQuery && jQuery.fn.select2) jQuery('#cpEvent').val(null).trigger('change');
        setKind('update');
      }
      $$('[data-open]', cp).forEach(b => b.addEventListener('click', () => open(b.dataset.open)));
      $$('.cp-seg button').forEach(b => b.addEventListener('click', () => setKind(b.dataset.kind)));
      $('#cpCancel').addEventListener('click', () => {
        if ((textLen() || photos.length || video) && !confirm('Discard this post?')) return;
        close();
      });

      // event search (same source as before)
      if (window.jQuery && jQuery.fn.select2) {
        jQuery('#cpEvent').select2({
          theme: 'bootstrap-5', placeholder: 'Which event is this about?', allowClear: true, width: '100%', minimumInputLength: 2,
          ajax: { url: 'date_details_api.php', dataType: 'json', delay: 300, data: (p) => ({ search: p.term || '' }), processResults: (d) => ({ results: d.results || [] }) },
          templateResult: (e) => e.loading ? e.text : jQuery(`<div><strong>${esc(e.event_name || e.text)}</strong><div class="small text-muted">${esc(e.formatted_date || '')}${e.location_name ? ' · ' + esc(e.location_name) : ''}</div></div>`),
          templateSelection: (e) => e.event_name ? `${e.event_name} (${e.formatted_date})` : (e.text || '')
        }).on('change', refresh);
      }

      // ---- photos: several per post, each shrunk in the browser and sent to Drive as soon as it is chosen
      const MAX_PHOTOS = 10;
      let photos = [], video = null, seq = 0;   // photos: {id, preview, status: up|done|bad, url, pct}; video: {src} or {uploading, pct}
      async function shrink(file) {
        if (file.size <= 280 * 1024 && /jpe?g|png|webp/.test(file.type)) return file;
        const img = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = URL.createObjectURL(file); });
        let w = img.naturalWidth, h = img.naturalHeight, side = 1600, blob = null;
        for (let pass = 0; pass < 6; pass++) {
          const sc = Math.min(1, side / Math.max(w, h)), c = document.createElement('canvas');
          c.width = Math.round(w * sc); c.height = Math.round(h * sc);
          c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
          for (const q of [0.85, 0.75, 0.65, 0.55]) {
            blob = await new Promise(r => c.toBlob(r, 'image/jpeg', q));
            if (blob && blob.size <= 280 * 1024) return new File([blob], 'photo.jpg', { type: 'image/jpeg' });
          }
          side = Math.round(side * 0.75);
        }
        return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : file;
      }
      // one file to post_media_upload.php, with progress
      function upload(file, onPct) {
        return new Promise((res, rej) => {
          const x = new XMLHttpRequest(), fd = new FormData();
          fd.append('file', file, file.name || 'file');
          x.open('POST', 'post_media_upload.php'); x.setRequestHeader('X-Requested-With', 'fetch');
          x.upload.onprogress = (e) => { if (e.lengthComputable) onPct(Math.round(e.loaded / e.total * 100)); };
          x.onload = () => {
            let d = {}; try { d = JSON.parse(x.responseText); } catch (e) {}
            if (d.success) return res(d);
            rej(new Error(d.message || (x.status === 413 ? 'This file is too large for the server.' : `Upload failed (error ${x.status || 'unknown'}).`)));
          };
          x.onerror = () => rej(new Error('Upload failed. Please check your connection.'));
          x.send(fd);
        });
      }
      function addPhotos(files) {
        files = [...files].filter(f => /^image\//.test(f.type));
        if (!files.length) return;
        const room = MAX_PHOTOS - photos.length;
        if (room <= 0) { toast(`You can add up to ${MAX_PHOTOS} photos.`); return; }
        if (files.length > room) toast(`Only the first ${room} photo${room === 1 ? '' : 's'} were added (${MAX_PHOTOS} at most).`);
        files.slice(0, room).forEach((file) => {
          const ph = { id: ++seq, preview: URL.createObjectURL(file), status: 'up', pct: 0, original: file };
          photos.push(ph); queuePhoto(ph);
        });
        drawTiles();
      }
      // Photos go up one at a time: the Drive upload on the server is not safe to run several at once,
      // and one at a time is also kinder to slow mobile connections. A failed photo is tried once more by itself.
      let queue = Promise.resolve();
      function queuePhoto(ph) {
        ph.status = 'up'; ph.pct = 0; ph.err = '';
        queue = queue.then(() => sendPhoto(ph));
      }
      async function sendPhoto(ph) {
        if (!photos.includes(ph)) return;   // removed while waiting
        const bar = (p) => { ph.pct = p; const b = document.querySelector(`.cp-tile[data-id="${ph.id}"] .bar i`); if (b) b.style.width = p + '%'; };
        for (let attempt = 1; attempt <= 2; attempt++) {
          try {
            if (!ph.file) ph.file = await shrink(ph.original);
            const d = await upload(ph.file, bar);
            ph.url = d.url; ph.status = 'done';
            break;
          } catch (e) {
            ph.err = e.message || 'Upload failed.';
            if (attempt === 2 || /too large|use a JPG|sign in/i.test(ph.err)) { ph.status = 'bad'; break; }
            bar(0); await new Promise(r => setTimeout(r, 1500));   // wait a moment, then try once more
          }
        }
        drawTiles(); photoErrors();
      }
      function photoErrors() {
        const bad = photos.filter(p => p.status === 'bad');
        if (!bad.length) { if (!video || !video.uploading) $('#cpErr').style.display = 'none'; return; }
        const why = [...new Set(bad.map(p => p.err).filter(Boolean))].join(' ');
        $('#cpErr').innerHTML = `${bad.length === 1 ? '1 photo' : bad.length + ' photos'} could not be uploaded. ${esc(why)}
          <div class="mt-2 d-flex gap-2 flex-wrap"><button type="button" class="hm-btn ghost" id="cpRetryAll"><i class="bi bi-arrow-clockwise"></i> Retry ${bad.length === 1 ? '' : 'all'}</button>
          <button type="button" class="hm-btn ghost" id="cpDropBad"><i class="bi bi-trash"></i> Remove ${bad.length === 1 ? 'it' : 'them'}</button></div>`;
        $('#cpErr').style.display = 'block';
      }
      function drawTiles() {
        const box = $('#cpTiles');
        box.classList.toggle('on', photos.length > 0);
        $('#cpDrop').style.display = photos.length ? 'none' : '';
        box.innerHTML = photos.map((ph, i) => `<div class="cp-tile ${ph.status === 'up' ? 'up' : ''} ${ph.status === 'bad' ? 'bad' : ''}" data-id="${ph.id}" draggable="true">
            <img src="${ph.preview}" alt="Photo ${i + 1}">${i === 0 && photos.length > 1 ? '<span class="one">First</span>' : ''}
            ${ph.status === 'up' ? `<span class="bar"><i style="width:${ph.pct}%"></i></span>` : ''}
            ${ph.status === 'bad' ? `<button type="button" class="retry" data-retry="${ph.id}" title="${esc(ph.err || '')}"><i class="bi bi-arrow-clockwise"></i> Retry</button>` : ''}
            <button type="button" class="x" data-rm="${ph.id}" aria-label="Remove photo"><i class="bi bi-x-lg"></i></button></div>`).join('')
          + (photos.length && photos.length < MAX_PHOTOS ? '<button type="button" class="cp-add" id="cpMore"><i class="bi bi-plus-lg"></i>Add</button>' : '');
        const n = photos.length;
        $('#cpMediaCount').textContent = n ? `${n} / ${MAX_PHOTOS} photos${n > 1 ? ' · drag to reorder' : ''}` : '';
        refresh();
      }
      const busy = () => photos.some(p => p.status === 'up') || (video && video.uploading);
      $('#cpTiles').addEventListener('click', (e) => {
        const rm = e.target.closest('[data-rm]');
        if (rm) { photos = photos.filter(p => p.id !== +rm.dataset.rm); drawTiles(); photoErrors(); return; }
        const rt = e.target.closest('[data-retry]');
        if (rt) { const ph = photos.find(p => p.id === +rt.dataset.retry); if (ph) { queuePhoto(ph); drawTiles(); photoErrors(); } return; }
        if (e.target.closest('#cpMore')) $('#cpFile').click();
      });
      // drag to reorder
      let dragId = null;
      $('#cpTiles').addEventListener('dragstart', (e) => { const t = e.target.closest('.cp-tile'); if (!t) return; dragId = +t.dataset.id; t.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
      $('#cpTiles').addEventListener('dragend', () => { dragId = null; $$('.cp-tile.dragging').forEach(t => t.classList.remove('dragging')); });
      $('#cpTiles').addEventListener('dragover', (e) => { if (dragId !== null) e.preventDefault(); });
      $('#cpTiles').addEventListener('drop', (e) => {
        const t = e.target.closest('.cp-tile');
        if (dragId === null) return;
        e.preventDefault();
        const from = photos.findIndex(p => p.id === dragId), to = t ? photos.findIndex(p => p.id === +t.dataset.id) : photos.length - 1;
        if (from < 0 || to < 0 || from === to) return;
        const [m] = photos.splice(from, 1); photos.splice(to, 0, m); drawTiles();
      });
      function clearMedia() { photos = []; $('#cpFile').value = ''; drawTiles(); setVideo(null); $('#cpVid').classList.remove('on'); }
      $('#cpDrop').addEventListener('click', () => $('#cpFile').click());
      $('#cpAddPhotos').addEventListener('click', () => $('#cpFile').click());
      $('#cpFile').addEventListener('change', (e) => { addPhotos(e.target.files); e.target.value = ''; });
      ['dragenter', 'dragover'].forEach(t => $('#cpDrop').addEventListener(t, (e) => { e.preventDefault(); $('#cpDrop').classList.add('drag'); }));
      ['dragleave', 'drop'].forEach(t => $('#cpDrop').addEventListener(t, (e) => { e.preventDefault(); $('#cpDrop').classList.remove('drag'); }));
      $('#cpDrop').addEventListener('drop', (e) => addPhotos(e.dataTransfer.files));
      document.addEventListener('paste', (e) => {
        if (!cp.classList.contains('open')) return;
        const fs = [...(e.clipboardData?.files || [])].filter(x => /^image\//.test(x.type));
        if (fs.length) { e.preventDefault(); addPhotos(fs); }
      });

      // ---- video: a YouTube / Google Drive link, or a short upload to Drive (one per post)
      function videoSrc(url) {
        let m = String(url).match(/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([\w-]{11})/);
        if (m) return `https://www.youtube-nocookie.com/embed/${m[1]}`;
        m = String(url).match(/drive\.google\.com\/(?:file\/d\/|open\?id=|uc\?(?:.*&)?id=)([\w-]{20,})/);
        return m ? `https://drive.google.com/file/d/${m[1]}/preview` : '';
      }
      function setVideo(v, note) {
        video = v;
        const box = $('#cpVid');
        $('.pick', box).hidden = !!v;
        $('.prog', box).hidden = !(v && v.uploading);
        $('.shown', box).hidden = !(v && v.src);
        if (v) $('#cpErr').style.display = 'none';
        if (v && v.src) { $('.vid-box', box).innerHTML = `<iframe src="${esc(v.src)}" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen title="Video"></iframe>`; $('.note', box).textContent = note || ''; }
        else $('.vid-box', box).innerHTML = '';
        if (!v) $('#cpVidLink').value = '';
        refresh();
      }
      $('#cpAddVideo').addEventListener('click', () => { $('#cpVid').classList.add('on'); if (!video) $('#cpVidLink').focus(); });
      function useLink() {
        const src = videoSrc($('#cpVidLink').value);
        if (!src) { showErr('That is not a YouTube or Google Drive video link.'); return; }
        $('#cpErr').style.display = 'none';
        setVideo({ src }, src.includes('drive.google') ? 'Make sure the Drive video is shared with "Anyone with the link", or others will not be able to play it.' : '');
      }
      $('#cpVidUse').addEventListener('click', useLink);
      $('#cpVidLink').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); useLink(); } });
      $('#cpVidLink').addEventListener('paste', () => setTimeout(() => { if (videoSrc($('#cpVidLink').value)) useLink(); }, 0));
      $('#cpVidUpload').addEventListener('click', () => $('#cpVidFile').click());
      $('#cpVidRemove').addEventListener('click', () => setVideo(null));
      $('#cpVidFile').addEventListener('change', async (e) => {
        const f = e.target.files[0]; e.target.value = '';
        if (!f) return;
        if (f.size > 25 * 1024 * 1024) { showErr('This video is larger than 25 MB. Please put it on YouTube or Google Drive and paste the link.'); return; }
        sendVideo(f);
      });
      let lastVideoFile = null;
      async function sendVideo(f) {
        lastVideoFile = f;
        const v = { uploading: true, pct: 0 }; setVideo(v);
        const pct = (p) => { $('#cpVid .prog .pc').textContent = p + '%'; $('#cpVid .prog .bar i').style.width = p + '%'; };
        for (let attempt = 1; attempt <= 2; attempt++) {
          try {
            const d = await queue.then(() => upload(f, pct));   // after any photos still going up
            if (video !== v) return;   // removed while uploading
            setVideo({ src: d.view }, 'Uploaded to Google Drive. It can take a few minutes before it plays.');
            return;
          } catch (err) {
            if (video !== v) return;
            if (attempt === 2 || /too large|use a JPG|sign in/i.test(err.message)) {
              setVideo(null);
              $('#cpErr').innerHTML = `The video could not be uploaded. ${esc(err.message)}
                <div class="mt-2"><button type="button" class="hm-btn ghost" id="cpRetryVideo"><i class="bi bi-arrow-clockwise"></i> Retry video</button></div>`;
              $('#cpErr').style.display = 'block';
              return;
            }
            pct(0); await new Promise(r => setTimeout(r, 1500));
          }
        }
      }
      document.getElementById('cpErr').addEventListener('click', (e) => { if (e.target.closest('#cpRetryVideo') && lastVideoFile) { $('#cpErr').style.display = 'none'; sendVideo(lastVideoFile); } });
      // buttons inside the error box: retry every failed photo, or drop them
      document.getElementById('cpErr').addEventListener('click', (e) => {
        if (e.target.closest('#cpRetryAll')) { photos.filter(p => p.status === 'bad').forEach(queuePhoto); drawTiles(); photoErrors(); }
        if (e.target.closest('#cpDropBad')) { photos = photos.filter(p => p.status !== 'bad'); drawTiles(); photoErrors(); }
      });
      function showErr(m) { const el = $('#cpErr'); el.textContent = m; el.style.display = 'block'; }

      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if ($('#cpSubmit').disabled) return;
        const failed = photos.filter(p => p.status === 'bad').length;
        if (failed && !confirm(`${failed === 1 ? '1 photo' : failed + ' photos'} could not be uploaded and will be left out. Post anyway?`)) return;
        $('#cpErr').style.display = 'none';
        const fd = new FormData();
        fd.append('post_kind', kind);
        if (kind === 'event') fd.append('event_name', $('#cpEvent').value);
        fd.append('event_description', textLen() ? quill.root.innerHTML : '');
        const media = photos.filter(p => p.status === 'done').map(p => ({ type: 'image', url: p.url }));
        if (video && video.src) media.push({ type: 'video', src: video.src });
        fd.append('media', JSON.stringify(media));
        const btn = $('#cpSubmit'); btn.disabled = true; $('.spinner-border', btn).classList.remove('d-none');
        try {
          const r = await fetch('create_post.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } });
          let d = {}; try { d = await r.json(); } catch (x) { d = { success: false, message: 'The post could not be sent. Please try again.' }; }
          if (!d.success) throw new Error(d.message);
          close(); toast('✓ ' + d.message);
          setFilter('mine');
        } catch (err) { showErr(err.message); btn.disabled = false; }
        finally { $('.spinner-border', btn).classList.add('d-none'); refresh(); }
      });

      /* ------------------------------------------------ feed */
      const feed = $('#feed'), posts = new Map();
      const st = { filter: 'all', offset: 0, loading: false, more: false };
      function skeleton() {
        return [1, 2].map(() => `<div class="hm-card pc"><div class="pc-head"><span class="sk" style="width:42px;height:42px;border-radius:50%"></span><div style="flex:1"><div class="sk" style="width:40%;height:12px"></div><div class="sk mt-2" style="width:25%;height:10px"></div></div></div>
          <div class="sk mt-3" style="height:12px"></div><div class="sk mt-2" style="height:12px;width:80%"></div><div class="sk mt-2 mb-3" style="height:12px;width:60%"></div></div>`).join('');
      }
      function summary(p) {
        const tot = Object.values(p.reactions || {}).reduce((a, b) => a + b, 0);
        const kinds = Object.keys(EMO).filter(k => (p.reactions || {})[k]).sort((a, b) => p.reactions[b] - p.reactions[a]).slice(0, 3);
        let who = '';
        if (tot) {
          const names = (p.reactor_names || []).map((n, i) => i === 0 && p.my_reaction ? 'You' : n);
          const rest = tot - names.length;
          who = names.join(', ') + (rest > 0 ? ` and ${rest} other${rest === 1 ? '' : 's'}` : '');
        }
        return `${tot ? `<span class="emo">${kinds.map(k => `<span>${EMO[k]}</span>`).join('')}</span><button type="button" data-act="reactors">${esc(who)}</button>` : ''}
          ${p.comments ? `<button type="button" class="cc" data-act="comments">${p.comments} comment${p.comments === 1 ? '' : 's'}</button>` : ''}`;
      }
      function reactBtn(p) {
        const r = p.my_reaction;
        return `<button type="button" class="pc-act ${r ? 'r-' + r : ''}" data-act="react" aria-label="React"><span class="e">${r ? EMO[r] : '<i class="bi bi-hand-thumbs-up"></i>'}</span><span class="l">${r ? LBL[r] : 'Like'}</span></button>`;
      }
      function gallery(list) {
        if (!list.length) return '';
        const n = list.length, shown = list.slice(0, n > 4 ? 4 : n);
        return `<div class="pg n${Math.min(n, 4)}">${shown.map((ph, i) => `<button type="button" data-act="photo" data-i="${i}" aria-label="Open photo ${i + 1} of ${n}">
          <img src="${esc(ph.src)}" alt="" loading="lazy">${i === 3 && n > 4 ? `<span class="more">+${n - 4}</span>` : ''}</button>`).join('')}</div>`;
      }
      function card(p) {
        const tags = [];
        if (p.pinned) tags.push('<span class="pc-tag pin"><i class="bi bi-pin-angle-fill"></i> Pinned</span>');
        if (p.mine && st.filter === 'mine') tags.push({ review: '<span class="pc-tag review">Under review</span>', rejected: '<span class="pc-tag rejected">Not approved</span>', published: '<span class="pc-tag published">Published</span>' }[p.status]);
        const menu = p.can_pin ? `<div class="dropdown pc-menu"><button type="button" data-bs-toggle="dropdown" aria-label="Post options"><i class="bi bi-three-dots"></i></button>
            <ul class="dropdown-menu dropdown-menu-end"><li><button class="dropdown-item" type="button" data-act="pin">${p.pinned ? '<i class="bi bi-pin-angle me-2"></i>Unpin from top' : '<i class="bi bi-pin-angle-fill me-2"></i>Pin to top'}</button></li></ul></div>` : '';
        // Event label on posts ("Christmas Craft · 23 Dec 2026") is switched off for now.
        // To show it again, uncomment the next line and delete the "const ev = '';" line below it.
        // const ev = p.event ? `<div class="pc-ev"><i class="bi bi-calendar-event"></i> ${esc(p.event.name)}${p.event.date ? ' · ' + (() => { const d = new Date(p.event.date + 'T00:00'); return `${d.getDate()} ${MON[d.getMonth()]} ${d.getFullYear()}`; })() : ''}</div>` : '';
        const ev = '';
        const live = p.status === 'published';
        return `<article class="hm-card pc ${p.pinned ? 'pinned' : ''}" data-id="${p.id}">
          <div class="pc-head">${avatar(p.author, 42)}
            <div><div class="nm">${esc(p.author.name)}</div><div class="meta">${p.author.position ? esc(p.author.position) + ' · ' : ''}<span title="${esc(full(p.created_at))}">${esc(ago(p.created_at))}</span></div></div>
            <div class="tags">${tags.join('')}${menu}</div>
          </div>
          ${ev}
          <div class="pc-body">${p.html}</div>
          ${p.video ? `<div class="pc-vid"><div class="vid-box"><iframe src="${esc(p.video)}" loading="lazy" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen title="Video"></iframe></div></div>` : ''}
          ${gallery(p.photos || [])}
          ${live ? `<div class="pc-sum">${summary(p)}</div>
          <div class="pc-acts">
            <div class="rx">${reactBtn(p)}<div class="rx-pick" role="menu">${Object.keys(EMO).map(k => `<button type="button" data-react="${k}" title="${LBL[k]}" aria-label="${LBL[k]}">${EMO[k]}</button>`).join('')}</div></div>
            <div><button type="button" class="pc-act" data-act="comments"><i class="bi bi-chat"></i><span class="l">Comment</span></button></div>
          </div>
          <div class="cm"></div>` : `<div class="pc-note">${p.status === 'rejected' ? 'This post was not approved, so only you can see it.' : 'Waiting for an admin to approve it. Reactions and comments open once it is published.'}</div>`}
        </article>`;
      }
      // photos in posts: a shimmer until each one has loaded, then it fades in
      const markLoaded = (img) => {
        img.classList.add('ok'); img.parentElement && img.parentElement.classList.add('ok');
        // the first photo's shape picks the collage layout: landscape = big on top, otherwise big on the left
        const g = img.closest('.pg');
        if (g && img.naturalWidth && img.parentElement === g.firstElementChild) g.classList.toggle('land', img.naturalWidth > img.naturalHeight * 1.15);
      };
      document.addEventListener('load', (e) => { if (e.target.tagName === 'IMG' && e.target.closest('.pg')) markLoaded(e.target); }, true);
      document.addEventListener('error', (e) => { if (e.target.tagName === 'IMG' && e.target.closest('.pg')) markLoaded(e.target); }, true);
      function clampLong(el) {
        $$('.pg img', el).forEach(img => { if (img.complete && img.naturalWidth) markLoaded(img); });
        const b = $('.pc-body', el);
        if (b.scrollHeight > 260) { b.classList.add('clamp'); b.insertAdjacentHTML('afterend', '<button type="button" class="pc-more" data-act="more">Show more</button>'); }
        $$('a', b).forEach(a => { a.target = '_blank'; a.rel = 'noopener'; });
      }
      function emptyMsg() {
        return { all: ['bi-chat-square-text', 'No posts yet. Be the first to share an update!'], events: ['bi-calendar-event', 'No event posts yet.'],
          updates: ['bi-megaphone', 'No general updates yet.'], mine: ['bi-pencil-square', "You haven't posted yet. Share something above!"] }[st.filter];
      }
      async function load(reset) {
        if (st.loading) return; st.loading = true;
        if (reset) { st.offset = 0; posts.clear(); feed.innerHTML = skeleton(); }
        $('#fdMore').disabled = true;
        try {
          const d = await api({ action: 'feed', filter: st.filter, offset: st.offset });
          if (reset) feed.innerHTML = '';
          [...d.pinned, ...d.posts].forEach(p => {
            posts.set(p.id, p);
            feed.insertAdjacentHTML('beforeend', card(p));
            clampLong(feed.lastElementChild);
            if (p.status === 'published') initComments(feed.lastElementChild, p);
          });
          st.offset += d.posts.length; st.more = d.more;
          if (!feed.children.length) { const [i, m] = emptyMsg(); feed.innerHTML = `<div class="hm-card fd-empty"><i class="bi ${i}"></i>${m}</div>`; }
        } catch (e) {
          if (reset) feed.innerHTML = `<div class="hm-card fd-empty"><i class="bi bi-wifi-off"></i>${esc(e.message)}</div>`; else toast(e.message);
        } finally {
          st.loading = false; $('#fdMore').disabled = false; $('#fdMore').classList.toggle('d-none', !st.more);
        }
      }
      function setFilter(f) {
        st.filter = f; $$('#fdFilters button').forEach(b => b.classList.toggle('on', b.dataset.f === f)); load(true);
      }
      $$('#fdFilters button').forEach(b => b.addEventListener('click', () => setFilter(b.dataset.f)));
      $('#fdMore').addEventListener('click', () => load(false));
      if ('IntersectionObserver' in window) new IntersectionObserver((en) => { if (en[0].isIntersecting && st.more && !st.loading) load(false); }, { rootMargin: '300px' }).observe($('#fdMore'));

      /* reactions */
      async function react(el, p, kindR) {
        const prev = { my: p.my_reaction, r: { ...p.reactions }, n: p.reactor_names };
        // optimistic update
        if (p.my_reaction) p.reactions[p.my_reaction] = Math.max(0, (p.reactions[p.my_reaction] || 1) - 1);
        p.my_reaction = p.my_reaction === kindR ? null : kindR;
        if (p.my_reaction) p.reactions[p.my_reaction] = (p.reactions[p.my_reaction] || 0) + 1;
        paintReact(el, p);
        try {
          const d = await api(null, { action: 'react', event_id: p.id, reaction: kindR });
          p.my_reaction = d.my_reaction; p.reactions = d.reactions || {}; p.reactor_names = d.reactor_names || [];
        } catch (e) { p.my_reaction = prev.my; p.reactions = prev.r; p.reactor_names = prev.n; toast(e.message); }
        paintReact(el, p);
      }
      function paintReact(el, p) {
        $('.pc-sum', el).innerHTML = summary(p);
        $('.rx [data-act="react"]', el).outerHTML = reactBtn(p);
      }

      /* comments */
      // Comments: the newest few show under every post; "View all" loads the rest. The comment box is always there.
      // Replies are one level deep, like Facebook: each comment is a thread with its replies under it.
      const ME_AV = <?php echo json_encode(['photo' => $meRow['photo'] ?? null, 'initials' => $hmInitials($fullname)]); ?>;
      function growBox(ta, send) {
        ta.addEventListener('input', () => { ta.style.height = 'auto'; ta.style.height = Math.min(120, ta.scrollHeight) + 'px'; send.disabled = !ta.value.trim(); });
        ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); if (ta.value.trim()) ta.closest('form').requestSubmit(); } });
      }
      const boxHtml = (ph, size = 32) => `${avatar(ME_AV, size)}<div class="cm-input"><textarea rows="1" class="no-refiner" placeholder="${esc(ph)}" maxlength="1000" aria-label="${esc(ph)}"></textarea><button type="submit" disabled aria-label="Send"><i class="bi bi-send-fill"></i></button></div>`;
      function thread(c, replies, collapsed) {
        return `<div class="cm-thread" data-tid="${c.id}">${comment(c)}
          <div class="cm-replies">${(replies || []).map(r => comment(r, true)).join('')}</div>
          ${collapsed && c.replies ? `<button type="button" class="cm-vr" data-act="replies"><i class="bi bi-arrow-return-right"></i> View ${c.replies} repl${c.replies === 1 ? 'y' : 'ies'}</button>` : ''}
        </div>`;
      }
      function drawThreads(box, list, collapsed) {
        const kids = {};
        list.filter(c => c.parent_id).forEach(c => (kids[c.parent_id] = kids[c.parent_id] || []).push(c));
        $('.cm-list', box).innerHTML = list.filter(c => !c.parent_id).map(c => thread(c, kids[c.id], collapsed)).join('');
      }
      async function send(el, p, form, body, parentId) {
        const ta = $('textarea', form), btn = $('.cm-input button', form);
        btn.disabled = true; ta.disabled = true;
        try {
          const d = await api(null, parentId ? { action: 'comment', event_id: p.id, body, parent_id: parentId } : { action: 'comment', event_id: p.id, body });
          if (d.comment.parent_id) {
            const th = $(`.cm-thread[data-tid="${d.comment.parent_id}"]`, el);
            if (th) { $('.cm-replies', th).insertAdjacentHTML('beforeend', comment(d.comment, true)); }
            form.remove();
          } else {
            $('.cm-list', $('.cm', el)).insertAdjacentHTML('beforeend', thread(d.comment, [], false));
            ta.value = ''; ta.style.height = 'auto';
          }
          p.comments = d.count; $('.pc-sum', el).innerHTML = summary(p);
        } catch (err) { toast(err.message); }
        finally { if (ta.isConnected) { ta.disabled = false; ta.focus(); btn.disabled = !ta.value.trim(); } }
      }
      function initComments(el, p) {
        const box = $('.cm', el); if (!box) return;
        const recent = p.recent_comments || [];
        const shownCount = recent.length;
        box.classList.add('open');
        box.innerHTML = `${p.comments > shownCount ? `<button type="button" class="cm-all" data-act="allcomments">View all ${p.comments} comments</button>` : ''}
          <div class="cm-list"></div><form class="cm-form">${boxHtml('Write a comment…')}</form>`;
        drawThreads(box, recent, true);
        const form = $('.cm-form', box), ta = $('textarea', form);
        growBox(ta, $('.cm-input button', form));
        form.addEventListener('submit', (e) => { e.preventDefault(); const b = ta.value.trim(); if (b) send(el, p, form, b, null); });
      }
      async function allComments(el, p, openTid) {
        const box = $('.cm', el), btn = $('.cm-all', box);
        if (btn) { btn.disabled = true; btn.textContent = 'Loading comments…'; }
        try {
          const d = await api({ action: 'comments', event_id: p.id });
          drawThreads(box, d.comments, false);
          btn?.remove();
          if (openTid) $(`.cm-thread[data-tid="${openTid}"]`, el)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        } catch (e) { if (btn) { btn.disabled = false; btn.textContent = `View all ${p.comments} comments`; } toast(e.message); }
      }
      function openComments(el, p, focus) {
        if (!focus && $('.cm-all', el)) return allComments(el, p);
        const ta = $('.cm-form textarea', el); if (ta) { ta.focus(); ta.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
      }
      function replyTo(el, p, item) {
        const th = item.closest('.cm-thread'); if (!th) return;
        let form = $('.cm-rform', th);
        const name = $('.cm-bub .n', item).firstChild.textContent;   // without the "Website" tag
        if (!form) {
          th.insertAdjacentHTML('beforeend', `<form class="cm-form cm-rform">${boxHtml('Reply to ' + name + '…', 26)}</form>`);
          form = $('.cm-rform', th);
          const ta = $('textarea', form);
          growBox(ta, $('.cm-input button', form));
          ta.addEventListener('keydown', (e) => { if (e.key === 'Escape') form.remove(); });
          form.addEventListener('submit', (e) => { e.preventDefault(); const b = ta.value.trim(); if (b) send(el, p, form, b, th.dataset.tid); });
        } else $('textarea', form).placeholder = 'Reply to ' + name + '…';
        $('textarea', form).focus();
      }
      function comment(c, isReply) {
        return `<div class="cm-item ${isReply ? 'reply' : ''}" data-cid="${c.id}">${avatar(c.author, isReply ? 26 : 32)}<div style="min-width:0"><div class="cm-bub"><div class="n">${esc(c.author.name)}${c.author.visitor ? '<span class="vis" title="Commented on the website, signed in with Google">Website</span>' : ''}</div><div class="t">${c.html}</div>${cLikes(c.reactions)}</div>
          <div class="cm-sub"><span title="${esc(full(c.created_at))}">${esc(ago(c.created_at))}</span><span class="rx crx">${cBtn(c.my_reaction)}<span class="rx-pick" role="menu">${Object.keys(EMO).map(k => `<button type="button" data-creact="${k}" title="${LBL[k]}" aria-label="${LBL[k]}">${EMO[k]}</button>`).join('')}</span></span><button type="button" class="rp" data-act="reply">Reply</button>${c.can_delete ? '<button type="button" data-act="delcomment">Delete</button>' : ''}</div></div></div>`;
      }
      const cBtn = (r) => `<button type="button" class="lk ${r ? 'on r-' + r : ''}" data-act="likecomment" aria-pressed="${r ? 'true' : 'false'}">${r ? LBL[r] : 'Like'}</button>`;
      // badge on the bubble: the reactions it has (most used first) and the total
      function cLikes(rx) {
        rx = rx || {};
        const tot = Object.values(rx).reduce((a, b) => a + b, 0);
        if (!tot) return '';
        const kinds = Object.keys(EMO).filter(k => rx[k]).sort((a, b) => rx[b] - rx[a]).slice(0, 3);
        const tip = Object.keys(EMO).filter(k => rx[k]).map(k => `${EMO[k]} ${rx[k]}`).join('  ');
        return `<span class="cm-likes" title="${esc(tip)}" data-rx='${esc(JSON.stringify(rx))}'>${kinds.map(k => EMO[k]).join('')}${tot > 1 ? ' ' + tot : ''}</span>`;
      }
      async function likeComment(item, kindR) {
        const bub = $('.cm-bub', item), wrap = $('.crx', item);
        const was = ($('.lk', item).className.match(/r-(\w+)/) || [])[1] || null;
        let rx = {}; try { rx = JSON.parse($('.cm-likes', bub)?.dataset.rx || '{}'); } catch (e) {}
        const before = { ...rx };
        const paint = (mine, counts) => {
          $('.lk', item).outerHTML = cBtn(mine);
          $('.cm-likes', bub)?.remove(); bub.insertAdjacentHTML('beforeend', cLikes(counts));
        };
        // show it straight away
        if (was) rx[was] = Math.max(0, (rx[was] || 1) - 1);
        const now = was === kindR ? null : kindR;
        if (now) rx[now] = (rx[now] || 0) + 1;
        paint(now, rx); wrap.classList.remove('show');
        try { const d = await api(null, { action: 'like_comment', id: item.dataset.cid, reaction: kindR }); paint(d.my_reaction, d.reactions); }
        catch (e) { paint(was, before); toast(e.message); }
      }

      /* reactors list */
      async function showReactors(p) {
        const body = $('#reactorsBody'); body.innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></div>';
        bootstrap.Modal.getOrCreateInstance($('#reactorsModal')).show();
        try {
          const d = await api({ action: 'reactors', event_id: p.id });
          body.innerHTML = d.people.map(x => `<div class="d-flex align-items-center gap-2 py-1">${avatar(x, 34)}<span class="flex-grow-1">${esc(x.name)}${x.visitor ? ' <span class="vis">Website</span>' : ''}</span><span style="font-size:18px">${EMO[x.reaction] || '👍'}</span></div>`).join('') || '<div class="text-muted">No reactions yet.</div>';
        } catch (e) { body.innerHTML = `<div class="text-danger">${esc(e.message)}</div>`; }
      }

      /* photo viewer: arrows, keyboard and swipe */
      const pv = { list: [], i: 0 };
      // full-size photos that are already in the browser, so going back to one is instant
      const pvCache = new Set();
      const preload = (u) => !u || pvCache.has(u) ? Promise.resolve(true) : new Promise(res => { const im = new Image(); im.onload = () => { pvCache.add(u); res(im.naturalWidth > 1); }; im.onerror = () => res(false); im.src = u; });
      let pvTok = 0;
      // The photo from the post shows at once, clear. A sharper copy loads in the background and swaps in
      // quietly (small spinner in the corner). The big spinner shows only while there is nothing to show yet.
      function pvShow() {
        const ph = pv.list[pv.i]; if (!ph) return;
        const tok = ++pvTok, big = ph.large || ph.src, lo = $('#pvLo'), hi = $('#photoModalImg'), sp = $('#pvSpin');
        const spin = (k) => { sp.className = 'pv-spin' + (k === 'big' ? ' on' : k === 'mini' ? ' on mini' : ''); };
        $('#pvCount').textContent = pv.list.length > 1 ? `${pv.i + 1} / ${pv.list.length}` : '';
        $('#pvPrev').hidden = $('#pvNext').hidden = pv.list.length < 2;
        hi.classList.remove('on');
        lo.classList.remove('ready');
        let loReady = false, waiting = false;
        const shown = () => { if (tok !== pvTok) return; loReady = true; lo.classList.add('ready'); if (waiting) spin('mini'); };
        lo.onload = lo.onerror = shown;
        lo.src = ph.src;
        if (lo.complete && lo.naturalWidth) shown();
        if (pvCache.has(big)) { hi.src = big; hi.classList.add('on'); spin(''); }
        else {
          waiting = true; spin(loReady ? 'mini' : 'big');
          preload(big).then((ok) => {
            if (tok !== pvTok) return;
            waiting = false; spin('');
            if (ok) { hi.src = big; requestAnimationFrame(() => hi.classList.add('on')); }   // else: the clear photo from the post stays
          });
        }
        // get the next and previous photos ready
        [1, -1].forEach(d => { const n = pv.list[(pv.i + d + pv.list.length) % pv.list.length]; if (n) { preload(n.large || n.src); preload(n.src); } });
      }
      function viewer(list, i) { pv.list = list; pv.i = i; pvShow(); bootstrap.Modal.getOrCreateInstance($('#photoModal')).show(); }
      const pvStep = (d) => { if (pv.list.length < 2) return; pv.i = (pv.i + d + pv.list.length) % pv.list.length; pvShow(); };
      $('#pvPrev').addEventListener('click', () => pvStep(-1));
      $('#pvNext').addEventListener('click', () => pvStep(1));
      document.addEventListener('keydown', (e) => { if (!$('#photoModal').classList.contains('show')) return; if (e.key === 'ArrowLeft') pvStep(-1); if (e.key === 'ArrowRight') pvStep(1); });
      let pvX = null;
      $('#pvStage').addEventListener('touchstart', (e) => { pvX = e.touches[0].clientX; }, { passive: true });
      $('#pvStage').addEventListener('touchend', (e) => { if (pvX === null) return; const dx = e.changedTouches[0].clientX - pvX; if (Math.abs(dx) > 40) pvStep(dx < 0 ? 1 : -1); pvX = null; });

      // one click handler for every post action
      feed.addEventListener('click', async (e) => {
        const el = e.target.closest('.pc'); if (!el) return;
        const p = posts.get(+el.dataset.id); if (!p) return;
        const cpick = e.target.closest('[data-creact]');
        if (cpick) return likeComment(cpick.closest('.cm-item'), cpick.dataset.creact);
        const pick = e.target.closest('[data-react]');
        if (pick) { $('.pc-acts .rx', el).classList.remove('show'); return react(el, p, pick.dataset.react); }
        const a = e.target.closest('[data-act]'); if (!a) return;
        const act = a.dataset.act;
        if (act === 'react') return react(el, p, p.my_reaction || 'like');
        if (act === 'comments') return openComments(el, p, a.classList.contains('pc-act'));
        if (act === 'allcomments') return allComments(el, p);
        if (act === 'replies') return allComments(el, p, a.closest('.cm-thread')?.dataset.tid);
        if (act === 'reply') return replyTo(el, p, a.closest('.cm-item'));
        if (act === 'likecomment') { const it = a.closest('.cm-item'); return likeComment(it, (a.className.match(/r-(\w+)/) || [])[1] || 'like'); }
        if (act === 'reactors') return showReactors(p);
        if (act === 'more') { $('.pc-body', el).classList.remove('clamp'); a.remove(); return; }
        if (act === 'photo') return viewer(p.photos || [], +a.dataset.i || 0);
        if (act === 'delcomment') {
          if (!confirm('Delete this comment?')) return;
          const item = a.closest('.cm-item');
          if (!item.classList.contains('reply') && $('.cm-replies .cm-item', item.closest('.cm-thread')) && !confirm('Its replies will be deleted too. Continue?')) return;
          try {
            const d = await api(null, { action: 'delete_comment', id: item.dataset.cid });
            (item.classList.contains('reply') ? item : item.closest('.cm-thread') || item).remove();
            p.comments = d.count; $('.pc-sum', el).innerHTML = summary(p);
          }
          catch (err) { toast(err.message); }
          return;
        }
        if (act === 'pin') {
          try { await api(null, { action: 'pin', event_id: p.id, pin: p.pinned ? '0' : '1' }); toast(p.pinned ? 'Post unpinned' : 'Post pinned to the top'); load(true); }
          catch (err) { toast(err.message); }
        }
      });
      // reaction picker: hover on desktop, long-press on touch
      let hoverT = null, pressT = null, pressed = false;
      feed.addEventListener('mouseover', (e) => { const rx = e.target.closest('.rx'); if (!rx) return; clearTimeout(hoverT); hoverT = setTimeout(() => rx.classList.add('show'), 350); });
      feed.addEventListener('mouseout', (e) => { const rx = e.target.closest('.rx'); if (!rx || rx.contains(e.relatedTarget)) return; clearTimeout(hoverT); setTimeout(() => { if (!rx.matches(':hover')) rx.classList.remove('show'); }, 250); });
      feed.addEventListener('touchstart', (e) => { const b = e.target.closest('.rx [data-act="react"], .rx [data-act="likecomment"]'); if (!b) return; pressed = false; pressT = setTimeout(() => { pressed = true; b.closest('.rx').classList.add('show'); }, 450); }, { passive: true });
      feed.addEventListener('touchend', (e) => { clearTimeout(pressT); if (pressed) { e.preventDefault(); pressed = false; } });
      document.addEventListener('click', (e) => { if (!e.target.closest('.rx')) $$('.rx.show').forEach(x => x.classList.remove('show')); });

      load(true);
    })();
  </script>
  <script>
    // Team today card: ⟳ fetches the latest numbers and redraws only the card (also every 5 minutes while the page is open).
    (function () {
      var card = document.getElementById('ydTeam');
      if (!card) return;
      var busy = false, open = null;
      function showList(key) {
        card.querySelectorAll('[data-tt-list]').forEach(function (b) { b.setAttribute('aria-expanded', b.dataset.ttList === key ? 'true' : 'false'); });
        card.querySelectorAll('[data-tt-for]').forEach(function (l) { l.hidden = l.dataset.ttFor !== key; });
        open = key;
      }
      function refresh() {
        if (busy) return;
        busy = true;
        var btn = card.querySelector('[data-tt-sync]');
        if (btn) { btn.classList.add('spin'); btn.disabled = true; }
        fetch('team_today_api.php', { credentials: 'same-origin', cache: 'no-store' })
          .then(function (r) { return r.json().catch(function () { return { ok: false }; }).then(function (j) { j.status = r.status; return j; }); })
          .then(function (j) {
            if (j.html) { var keep = open; card.innerHTML = j.html; showList(card.querySelector('[data-tt-for="' + keep + '"]') ? keep : null); }
            else {
              var u = card.querySelector('.yd-upd');
              if (u) u.textContent = j.status === 401 ? 'Signed out - log in again to refresh' : "Couldn't refresh - try again";
            }
          })
          .catch(function () { var u = card.querySelector('.yd-upd'); if (u) u.textContent = "Couldn't refresh - check your connection"; })
          .finally(function () {
            busy = false;
            var b = card.querySelector('[data-tt-sync]');
            if (b) { b.classList.remove('spin'); b.disabled = false; }
          });
      }
      card.addEventListener('click', function (e) {
        if (e.target.closest('[data-tt-sync]')) { e.preventDefault(); refresh(); return; }
        var n = e.target.closest('[data-tt-list]');
        if (n) { e.preventDefault(); showList(open === n.dataset.ttList ? null : n.dataset.ttList); return; }
        if (e.target.closest('.yd-tt-list')) return;
        if (card.dataset.href) location.href = card.dataset.href;
      });
      card.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target === card && card.dataset.href) location.href = card.dataset.href;
      });
      setInterval(function () { if (!document.hidden) refresh(); }, 5 * 60 * 1000);
    })();
  </script>
</body>

</html>
