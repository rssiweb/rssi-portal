<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    if (isset($_GET['ajax'])) { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'signed_out' => true]); exit; }
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * In / Out tracker – who punched in and out (attendance), for one day or for one person over up to 31 days.
 * Today's view is live: every scan made on scan.php is published on MQTT (topic attendance-record-events);
 * this page then asks the server for that person's row (?ajax=live&id=…, same filters), so only people matching
 * the filters appear, with the same data as a full load. The row moves to the top and flashes green.
 * "Sync" reloads the rows and counts without reloading the page (?ajax=sync).
 * Filters (unchanged names): get_aid, get_from_date, get_to_date, get_location, search_by_user=1 (person + date range).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isD = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v);
$today = date('Y-m-d');

// ---------------- filters
$searchByUser = ($_GET['search_by_user'] ?? '') === '1';
$id = $searchByUser ? strtoupper(trim(mb_substr((string)($_GET['get_aid'] ?? ''), 0, 30))) : '';
$fromDate = $isD($_GET['get_from_date'] ?? '') ? $_GET['get_from_date'] : $today;
$toDate = $isD($_GET['get_to_date'] ?? '') ? $_GET['get_to_date'] : $fromDate;
if ($fromDate > $today) $fromDate = $today;
if ($toDate > $today) $toDate = $today;
if ($fromDate > $toDate) [$fromDate, $toDate] = [$toDate, $fromDate];
if (!$searchByUser) $toDate = $fromDate;                                                    // one day unless a person is searched
if ((strtotime($toDate) - strtotime($fromDate)) / 86400 > 31) $toDate = date('Y-m-d', strtotime("$fromDate +31 days"));
$location = preg_match('/^\d+$/', (string)($_GET['get_location'] ?? '')) ? (string)$_GET['get_location'] : '';
$isToday = $fromDate === $today && $toDate === $today;
$oneDay = $fromDate === $toDate;
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];

/** First and last punch per person per day, with who recorded manual entries. */
function io_rows($con, string $from, string $to, string $id, string $loc, string $onlyUser = ''): array
{
    $p = [$from, $to]; $w = '';
    if ($id !== '') { $p[] = $id; $w .= ' AND UPPER(fl.user_id) = $' . count($p); }
    if ($onlyUser !== '') { $p[] = $onlyUser; $w .= ' AND fl.user_id = $' . count($p); }
    if ($loc !== '') { $p[] = $loc; $w .= ' AND (s.preferredbranch::text = $' . count($p) . ' OR m.basebranch::text = $' . count($p) . ')'; }
    $r = pg_query_params($con, "
        WITH ranked AS (
            SELECT a.user_id, a.status, a.punch_in, a.is_manual, a.recorded_by, a.remarks, a.punch_in::date AS d,
                   ROW_NUMBER() OVER (PARTITION BY a.user_id, a.punch_in::date ORDER BY a.punch_in ASC) AS rn_asc,
                   ROW_NUMBER() OVER (PARTITION BY a.user_id, a.punch_in::date ORDER BY a.punch_in DESC) AS rn_desc,
                   COUNT(*) OVER (PARTITION BY a.user_id, a.punch_in::date) AS cnt
            FROM attendance a
            WHERE a.punch_in >= $1::date AND a.punch_in < ($2::date + 1)
        ), fl AS (
            SELECT user_id, d, MAX(cnt) AS cnt,
                   MAX(punch_in) FILTER (WHERE rn_asc = 1) AS t_in, BOOL_OR(is_manual) FILTER (WHERE rn_asc = 1) AS in_manual,
                   MAX(recorded_by) FILTER (WHERE rn_asc = 1) AS in_by, MAX(remarks) FILTER (WHERE rn_asc = 1) AS in_remarks,
                   MAX(status) FILTER (WHERE rn_asc = 1) AS status,
                   MAX(punch_in) FILTER (WHERE rn_desc = 1) AS t_out, BOOL_OR(is_manual) FILTER (WHERE rn_desc = 1) AS out_manual,
                   MAX(recorded_by) FILTER (WHERE rn_desc = 1) AS out_by, MAX(remarks) FILTER (WHERE rn_desc = 1) AS out_remarks
            FROM ranked WHERE rn_asc = 1 OR rn_desc = 1 GROUP BY user_id, d
        )
        SELECT fl.*, COALESCE(m.fullname, s.studentname) AS name, s.category, s.class, m.engagement,
               CASE WHEN s.student_id IS NOT NULL THEN 'student' WHEN m.associatenumber IS NOT NULL THEN 'associate' ELSE '' END AS kind,
               COALESCE(rb_in.fullname, fl.in_by) AS in_by_name, COALESCE(rb_out.fullname, fl.out_by) AS out_by_name
        FROM fl
        LEFT JOIN rssimyaccount_members m ON fl.user_id = m.associatenumber
        LEFT JOIN rssimyprofile_student s ON fl.user_id = s.student_id
        LEFT JOIN rssimyaccount_members rb_in ON rb_in.associatenumber = fl.in_by
        LEFT JOIN rssimyaccount_members rb_out ON rb_out.associatenumber = fl.out_by
        WHERE true $w
        ORDER BY GREATEST(fl.t_in, fl.t_out) DESC", $p);
    if (!$r) { error_log('[in_out_tracker] ' . pg_last_error($con)); return []; }
    $rows = pg_fetch_all($r) ?: [];
    foreach ($rows as &$x) if ((int)$x['cnt'] < 2) { $x['t_out'] = null; $x['out_manual'] = null; }   // one punch = not out yet
    return $rows;
}

/** Counts for the cards: people, students / associates, still in, by category and class. */
function io_stats(array $rows): array
{
    $s = ['all' => 0, 'student' => 0, 'associate' => 0, 'in' => 0, 'last' => null, 'cats' => []];
    foreach ($rows as $r) {
        $s['all']++;
        if ($r['kind'] === 'student') $s['student']++; elseif ($r['kind'] === 'associate') $s['associate']++;
        if (!$r['t_out']) $s['in']++;
        $t = $r['t_out'] ?: $r['t_in'];
        if ($t > $s['last']) $s['last'] = $t;
        $cat = $r['kind'] === 'associate' ? 'Associates' : ($r['category'] ?: 'Other');
        $s['cats'][$cat]['n'] = ($s['cats'][$cat]['n'] ?? 0) + 1;
        if ($r['kind'] === 'student' && $r['class'] !== null && $r['class'] !== '') $s['cats'][$cat]['classes'][$r['class']] = ($s['cats'][$cat]['classes'][$r['class']] ?? 0) + 1;
    }
    uksort($s['cats'], fn($a, $b) => [$a === 'Associates', $a] <=> [$b === 'Associates', $b]);
    return $s;
}

$fmtT = fn($t) => $t ? date('g:i a', strtotime($t)) : '';
$dur = function ($a, $b) {
    if (!$a || !$b) return '';
    $m = (int)round((strtotime($b) - strtotime($a)) / 60);
    return $m < 60 ? $m . ' min' : intdiv($m, 60) . 'h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . 'm';
};
$manual = fn(array $r, string $k) => '<button type="button" class="io-man" data-user="' . $GLOBALS['h']($r['user_id']) . '" data-type="' . $k . '" data-time="' . $GLOBALS['h']($r['t_' . $k]) . '"'
    . ' data-by="' . $GLOBALS['h']($r[$k . '_by_name'] ?? '') . '" data-remarks="' . $GLOBALS['h']($r[$k . '_remarks'] ?? '') . '" title="Recorded by hand – details">Manual</button>';

function io_row_html(array $r, bool $oneDay): string
{
    global $h, $fmtT, $dur, $manual;
    $who = $r['kind'] === 'associate' ? ($r['engagement'] ?: 'Associate') : trim(($r['category'] ?? '') . ($r['class'] ? ' · ' . (preg_match('/^class/i', $r['class']) ? $r['class'] : 'Class ' . $r['class']) : ''));
    ob_start(); ?>
    <tr data-uid="<?= $h($r['user_id']) ?>" data-key="<?= $h($r['user_id'] . '|' . $r['d']) ?>" data-find="<?= $h(mb_strtolower($r['user_id'] . ' ' . $r['name'] . ' ' . $who)) ?>" data-t="<?= $h($r['t_out'] ?: $r['t_in']) ?>" data-in="<?= $r['t_out'] ? 0 : 1 ?>" data-man="<?= ($r['in_manual'] === 't' || $r['out_manual'] === 't') ? 1 : 0 ?>">
        <td><div class="io-who"><span class="io-av <?= $r['kind'] === 'associate' ? 'as' : '' ?>"><?= $h(mb_strtoupper(mb_substr((string)($r['name'] ?: $r['user_id']), 0, 1))) ?></span>
            <div><b><?= $h($r['name'] ?: 'Unknown') ?></b><div class="meta"><?= $h($r['user_id']) ?><?= $who !== '' ? ' · ' . $h($who) : '' ?></div></div></div></td>
        <?php if (!$oneDay): ?><td data-order="<?= $h($r['d']) ?>"><?= $h(date('D, j M', strtotime($r['d']))) ?></td><?php endif; ?>
        <td><?= $r['t_in'] ? '<span class="io-t">' . $h($fmtT($r['t_in'])) . '</span>' . ($r['in_manual'] === 't' ? ' ' . $manual($r, 'in') : '') : '<span class="meta">—</span>' ?></td>
        <td><?= $r['t_out'] ? '<span class="io-t">' . $h($fmtT($r['t_out'])) . '</span>' . ($r['out_manual'] === 't' ? ' ' . $manual($r, 'out') : '') : ($r['d'] === date('Y-m-d') ? '<span class="rm-pill ok">In</span>' : '<span class="meta">No punch out</span>') ?></td>
        <td class="meta"><?= $h($dur($r['t_in'], $r['t_out'])) ?></td>
        <td><?= $r['status'] ? '<span class="meta">' . $h($r['status']) . '</span>' : '' ?></td>
    </tr>
    <?php return ob_get_clean();
}

function io_stats_html(array $s, bool $isToday): string
{
    global $h, $fmtT;
    ob_start(); ?>
    <div class="rm-stats io4">
        <div class="rm-stat hl"><i class="bi bi-people"></i><div class="k">Present</div><div class="v" data-n="all"><?= $s['all'] ?></div><div class="n"><?= $s['student'] ?> students · <?= $s['associate'] ?> associates</div></div>
        <div class="rm-stat io-click" data-go="in" role="button" tabindex="0" title="Show only these people"><i class="bi bi-door-open"></i><div class="k"><?= $isToday ? 'Still in' : 'No punch out' ?></div><div class="v"><?= $s['in'] ?></div><div class="n"><?= $s['all'] - $s['in'] ?> punched out</div></div>
        <div class="rm-stat"><i class="bi bi-clock-history"></i><div class="k">Last scan</div><div class="v" style="font-size:1.2rem"><?= $s['last'] ? $h($fmtT($s['last'])) : '—' ?></div><div class="n"><?= $s['last'] ? $h(date('j M', strtotime($s['last']))) : 'no scans yet' ?></div></div>
        <div class="rm-stat io-cats"><div class="k">By category</div>
            <?php if (!$s['cats']): ?><div class="n mt-1">Nobody yet</div><?php endif; ?>
            <?php foreach ($s['cats'] as $c => $x): ?>
                <div class="io-cat"><b><?= $h($c) ?></b> <span class="n1"><?= $x['n'] ?></span>
                    <?php if (!empty($x['classes'])): ksort($x['classes'], SORT_NATURAL); ?><span class="cls"><?php foreach ($x['classes'] as $cl => $n): ?><span><?= $h($cl) ?> <b><?= $n ?></b></span><?php endforeach; ?></span><?php endif; ?></div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php return ob_get_clean();
}

// ---------------- live row / sync (JSON)
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $rows = io_rows($con, $fromDate, $toDate, $id, $location);
    $out = ['ok' => true, 'stats' => $oneDay && $id === '' ? io_stats_html(io_stats($rows), $isToday) : ''];
    if ($_GET['ajax'] === 'live') {
        $uid = trim((string)($_GET['id'] ?? ''));
        $mine = array_values(array_filter($rows, fn($r) => $r['user_id'] === $uid && $r['d'] === $today));
        $out['row'] = $mine ? io_row_html($mine[0], $oneDay) : null;            // null: not in this view (other centre / person)
        $out['name'] = $mine ? ($mine[0]['name'] ?: $uid) : '';
        $out['out'] = $mine ? (bool)$mine[0]['t_out'] : false;
        $out['time'] = $mine ? $fmtT($mine[0]['t_out'] ?: $mine[0]['t_in']) : '';
    } else {
        $out['rows'] = implode('', array_map(fn($r) => io_row_html($r, $oneDay), $rows));
        $out['count'] = count($rows);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

$rows = io_rows($con, $fromDate, $toDate, $id, $location);
$stats = io_stats($rows);
$qs = $_SERVER['QUERY_STRING'] ?? '';
$label = $oneDay ? ($isToday ? 'Today, ' . date('j F Y') : date('l, j F Y', strtotime($fromDate))) : date('j M', strtotime($fromDate)) . ' – ' . date('j M Y', strtotime($toDate));
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .io-bar { padding: 12px 16px; display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .io-bar > div { min-width: 0; }
        .io-bar .seg { display: inline-flex; background: #f1f4f8; border-radius: 9px; padding: 3px; }
        .io-bar .seg label { margin: 0; padding: 5px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #4b5563; cursor: pointer; }
        .io-bar .seg input { display: none; }
        .io-bar .seg label:has(input:checked) { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .io-bar .end { margin-left: auto; }
        .io-live { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; background: #f1f3f6; color: #6b7280; }
        .io-live i { width: 8px; height: 8px; border-radius: 50%; background: #9aa3af; display: inline-block; }
        .io-live.on { background: #e9f5ee; color: #18794e; } .io-live.on i { background: #22a35a; animation: iopulse 1.6s infinite; }
        .io-live.bad { background: #fdeeec; color: #b3261e; } .io-live.bad i { background: #d9473a; }
        @keyframes iopulse { 0% { box-shadow: 0 0 0 0 rgba(34, 163, 90, .5); } 70% { box-shadow: 0 0 0 7px rgba(34, 163, 90, 0); } 100% { box-shadow: 0 0 0 0 rgba(34, 163, 90, 0); } }
        .rm-stats.io4 { grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, 1.6fr); }
        @media (max-width: 991px) { .rm-stats.io4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .io-cats .io-cat { font-size: .82rem; padding: 2px 0; display: flex; gap: 6px; flex-wrap: wrap; align-items: baseline; }
        .io-cats .n1 { font-weight: 700; color: #1d4ab0; }
        .io-cats .cls { display: inline-flex; gap: 4px; flex-wrap: wrap; }
        .io-cats .cls span { background: #f1f4f8; border-radius: 6px; padding: 0 6px; font-size: .74rem; color: #4b5563; } .io-cats .cls b { color: #1f2937; }
        .io-head { display: flex; align-items: center; gap: 10px; padding: 12px 16px 6px; flex-wrap: wrap; }
        .io-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .io-head .find { margin-left: auto; max-width: 240px; }
        .io-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .io-chips button { border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 3px 11px; font-size: .8rem; font-weight: 500; color: #374151; }
        .io-chips button b { font-weight: 700; margin-left: 2px; color: #6b7280; }
        .io-chips button.on { background: var(--rm-brand-soft); border-color: #cfdcf8; color: #1d4ab0; font-weight: 600; } .io-chips button.on b { color: #1d4ab0; }
        .io-click { cursor: pointer; } .io-click:hover { border-color: #b9cbf3; }
        .io-who { display: flex; gap: 10px; align-items: center; }
        .io-av { width: 30px; height: 30px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: .82rem; flex: none; }
        .io-av.as { background: #f1ecff; color: #6a4bd1; }
        .ui-t td .meta, .meta { font-size: .76rem; color: var(--rm-sub); }
        .io-t { font-weight: 600; font-variant-numeric: tabular-nums; }
        .io-man { border: 0; background: #fff4d6; color: #7a5600; border-radius: 6px; font-size: .68rem; font-weight: 700; padding: 1px 6px; }
        /* a new scan: the row moves to the top and flashes green */
        #ioBody tr.io-new td { animation: ionew 4s ease-out; }
        #ioBody tr.io-new td:first-child { box-shadow: inset 3px 0 0 #22a35a; }
        @keyframes ionew { 0%, 25% { background: #c9f0d6; } 100% { background: transparent; } }
        .io-just { margin-left: 6px; font-size: .68rem; font-weight: 700; color: #18794e; background: #e9f5ee; border-radius: 6px; padding: 1px 6px; }
        .io-toast { position: fixed; top: 76px; right: 18px; z-index: 1080; display: flex; flex-direction: column; gap: 8px; }
        .io-toast div { background: #fff; border: 1px solid #bfe5cc; border-left: 4px solid #22a35a; border-radius: 10px; padding: 8px 14px; font-size: .86rem; box-shadow: 0 6px 18px rgba(15, 23, 42, .12); animation: ioin .25s ease-out; }
        @keyframes ioin { from { transform: translateY(-6px); opacity: 0; } }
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
            <form method="get" class="ui-card mb-3" id="ioForm">
                <div class="io-bar">
                    <div><label class="form-label d-block">View</label>
                        <div class="seg"><label><input type="radio" name="search_by_user" value="0" <?= $searchByUser ? '' : 'checked' ?>>One day</label><label><input type="radio" name="search_by_user" value="1" <?= $searchByUser ? 'checked' : '' ?>>One person</label></div></div>
                    <div class="pers" <?= $searchByUser ? '' : 'hidden' ?>><label class="form-label" for="aid">User ID</label><input type="text" class="form-control" id="aid" name="get_aid" value="<?= $h($id) ?>" placeholder="e.g. KB24002" style="width:150px"></div>
                    <div><label class="form-label" for="fd"><span class="pers" <?= $searchByUser ? '' : 'hidden' ?>>From</span><span class="day" <?= $searchByUser ? 'hidden' : '' ?>>Date</span></label><input type="date" class="form-control" id="fd" name="get_from_date" value="<?= $h($fromDate) ?>" max="<?= $h($today) ?>"></div>
                    <div class="pers" <?= $searchByUser ? '' : 'hidden' ?>><label class="form-label" for="td">To <span class="ui-sub">(31 days max)</span></label><input type="date" class="form-control" id="td" name="get_to_date" value="<?= $h($toDate) ?>" max="<?= $h($today) ?>"></div>
                    <div><label class="form-label" for="loc">Centre</label>
                        <select class="form-select" id="loc" name="get_location" style="width:200px"><option value="">All centres</option><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $location === (string)$l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                    <div><button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Show</button>
                        <?php if (!$isToday || $searchByUser || $location !== ''): ?><a class="btn btn-light" href="in_out_tracker.php" title="Back to today">Today</a><?php endif; ?></div>
                    <div class="end text-end">
                        <?php if ($isToday): ?><span class="io-live" id="ioLive"><i></i><span>Connecting…</span></span><?php endif; ?>
                    </div>
                </div>
            </form>

            <div id="ioStats"><?= $oneDay && $id === '' ? io_stats_html($stats, $isToday) : '' ?></div>

            <div class="ui-card mb-3">
                <div class="io-head">
                    <h2><?= $h($label) ?></h2>
                    <span class="ui-sub"><span id="ioCount"><?= count($rows) ?></span> <?= $oneDay ? 'people' : 'days' ?><?= $id !== '' ? ' · ' . $h($id) : '' ?><?= $location !== '' ? ' · ' . $h(array_column($locations, 'name', 'id')[$location] ?? '') : '' ?></span>
                    <div class="io-chips" id="ioChips">
                        <button type="button" class="on" data-f="">All <b data-c="all"></b></button>
                        <button type="button" data-f="in"><?= $isToday ? 'Still in' : 'No punch out' ?> <b data-c="in"></b></button>
                        <button type="button" data-f="out">Punched out <b data-c="out"></b></button>
                        <button type="button" data-f="man">Manual <b data-c="man"></b></button>
                    </div>
                    <input type="search" class="form-control form-control-sm find" id="ioFind" placeholder="Find a name or ID">
                    <?php if ($isToday): ?><button type="button" class="btn btn-sm btn-light" id="ioSync" title="Load the latest from the server"><i class="bi bi-arrow-repeat"></i> Sync</button><span class="meta" id="ioSyncNote"></span><?php endif; ?>
                </div>
                <div class="table-responsive">
                    <table class="ui-t" id="ioTable">
                        <thead><tr><th>Person</th><?php if (!$oneDay): ?><th>Date</th><?php endif; ?><th>In</th><th>Out</th><th>Time spent</th><th>Status</th></tr></thead>
                        <tbody id="ioBody"><?= implode('', array_map(fn($r) => io_row_html($r, $oneDay), $rows)) ?></tbody>
                    </table>
                </div>
                <div class="rm-empty py-5" id="ioNone" <?= $rows ? 'hidden' : '' ?>><i class="bi bi-qr-code-scan d-block mb-2" style="font-size:2rem"></i><?= $isToday ? 'No scans yet today. New scans appear here as they happen.' : 'No records for this view.' ?></div>
            </div>
            <?php if ($isToday): ?><p class="ui-sub small"><i class="bi bi-info-circle me-1"></i>This page updates by itself: each new scan moves to the top and flashes green. Use Sync if the live link was off for a while.</p><?php endif; ?>
        </section>
    </main>

    <div class="io-toast" id="ioToast" aria-live="polite"></div>

    <div class="modal fade" id="manModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Recorded by hand</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body small">
                <p class="mb-1"><b>User:</b> <span id="mUser"></span></p>
                <p class="mb-1"><b>Entry:</b> <span id="mType"></span></p>
                <p class="mb-1"><b>Time:</b> <span id="mTime"></span></p>
                <p class="mb-1"><b>Recorded by:</b> <span id="mBy"></span></p>
                <p class="mb-0"><b>Remarks:</b> <span id="mRem"></span></p>
            </div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            const body = $('ioBody');
            const QS = <?= json_encode($qs) ?>;
            // view switch: one day / one person
            document.querySelectorAll('[name=search_by_user]').forEach(r => r.addEventListener('change', () => {
                const p = document.querySelector('[name=search_by_user]:checked').value === '1';
                document.querySelectorAll('.pers').forEach(x => x.hidden = !p); document.querySelectorAll('.day').forEach(x => x.hidden = p);
                if (!p) $('aid').value = '';
            }));
            $('ioForm').addEventListener('submit', e => {
                if (document.querySelector('[name=search_by_user]:checked').value === '1' && !$('aid').value.trim()) { e.preventDefault(); $('aid').focus(); $('aid').classList.add('is-invalid'); }
            });
            // find in the list
            // quick filters (All / Still in / Punched out / Manual) + search; counts follow the rows, also after live scans
            let fq = '';
            const find = () => {
                const q = $('ioFind').value.trim().toLowerCase(), c = { all: 0, in: 0, out: 0, man: 0 };
                body.querySelectorAll('tr').forEach(tr => {
                    const d = tr.dataset; c.all++; d.in === '1' ? c.in++ : c.out++; if (d.man === '1') c.man++;
                    const okF = !fq || (fq === 'in' ? d.in === '1' : fq === 'out' ? d.in !== '1' : d.man === '1');
                    tr.hidden = !okF || (!!q && !d.find.includes(q));
                });
                document.querySelectorAll('#ioChips [data-c]').forEach(b => b.textContent = c[b.dataset.c]);
                const shown = body.querySelectorAll('tr:not([hidden])').length;
                $('ioNone').hidden = shown > 0;
                if (!shown && c.all) $('ioNone').lastChild.textContent = ' Nobody matches this filter.';
            };
            const setF = f => { fq = f; document.querySelectorAll('#ioChips button').forEach(b => b.classList.toggle('on', b.dataset.f === f)); find(); };
            $('ioChips').addEventListener('click', e => { const b = e.target.closest('[data-f]'); if (b) setF(b.dataset.f); });
            document.addEventListener('click', e => { const c = e.target.closest('.io-click'); if (c) { setF(c.dataset.go); $('ioChips').scrollIntoView({ behavior: 'smooth', block: 'center' }); } });
            document.addEventListener('keydown', e => { const c = e.target.closest && e.target.closest('.io-click'); if (c && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); c.click(); } });
            $('ioFind').addEventListener('input', find);
            // manual entry details
            document.addEventListener('click', e => {
                const b = e.target.closest('.io-man'); if (!b) return;
                $('mUser').textContent = b.dataset.user; $('mType').textContent = b.dataset.type === 'in' ? 'Punch in' : 'Punch out';
                $('mTime').textContent = new Date(b.dataset.time.replace(' ', 'T')).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' });
                $('mBy').textContent = b.dataset.by || '—'; $('mRem').textContent = b.dataset.remarks || '—';
                bootstrap.Modal.getOrCreateInstance($('manModal')).show();
            });
            const empty = () => { $('ioCount').textContent = body.querySelectorAll('tr').length; find(); };
            find();
            <?php if ($isToday): ?>
            const api = (extra) => fetch('in_out_tracker.php?' + QS + (QS ? '&' : '') + extra, { credentials: 'same-origin', cache: 'no-store' })
                .then(r => r.json()).catch(() => ({ ok: false }));
            const toast = (html) => { const d = document.createElement('div'); d.innerHTML = html; $('ioToast').prepend(d); setTimeout(() => d.remove(), 5000); };
            // Sync: rows and counts again from the server, without reloading
            $('ioSync').addEventListener('click', () => {
                const b = $('ioSync'); if (b.disabled) return; b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Syncing';
                api('ajax=sync').then(d => {
                    if (d.signed_out) { $('ioSyncNote').textContent = 'Signed out – please log in again'; return; }
                    if (!d.ok) { $('ioSyncNote').textContent = "Couldn't sync – try again"; return; }
                    body.innerHTML = d.rows; if (d.stats) $('ioStats').innerHTML = d.stats; find(); empty();
                    $('ioSyncNote').textContent = 'Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
                }).finally(() => { b.disabled = false; b.innerHTML = '<i class="bi bi-arrow-repeat"></i> Sync'; });
            });
            // Live: a scan anywhere -> ask the server for that person's row in this view; show it at the top, flashing green
            const live = $('ioLive');
            const setLive = (cls, txt) => { live.className = 'io-live ' + cls; live.lastElementChild.textContent = txt; };
            const onScan = (uid) => api('ajax=live&id=' + encodeURIComponent(uid)).then(d => {
                if (!d.ok || !d.row) return;                                    // not part of this view (other centre)
                const tmp = document.createElement('tbody'); tmp.innerHTML = d.row.trim();
                const tr = tmp.firstElementChild;
                body.querySelector(`tr[data-key="${CSS.escape(tr.dataset.key)}"]`)?.remove();
                const just = document.createElement('span'); just.className = 'io-just'; just.textContent = 'just now';
                tr.querySelector('b')?.after(just); setTimeout(() => just.remove(), 60000);
                body.prepend(tr); tr.classList.add('io-new'); setTimeout(() => tr.classList.remove('io-new'), 4200);
                if (d.stats) $('ioStats').innerHTML = d.stats;
                find(); empty();
                const nm = document.createElement('b'); nm.textContent = d.name;
                toast(`<i class="bi bi-check-circle-fill text-success me-1"></i>${nm.outerHTML} punched ${d.out ? 'out' : 'in'} · ${d.time}`);
            });
            const s = document.createElement('script'); s.src = 'https://unpkg.com/mqtt@5.0.1/dist/mqtt.min.js';
            s.onload = () => {
                const c = mqtt.connect('wss://mqtt.rssi.in'), TOPIC = 'attendance-record-events';
                c.on('connect', () => { setLive('on', 'Live'); c.subscribe(TOPIC); });
                c.on('reconnect', () => setLive('', 'Reconnecting…'));
                c.on('offline', () => setLive('bad', 'Offline – use Sync'));
                c.on('error', () => setLive('bad', 'Live updates off – use Sync'));
                c.on('message', (t, m) => { if (t !== TOPIC) return; try { const r = JSON.parse(m); if (r && r.userId) onScan(String(r.userId)); } catch (e) {} });
            };
            s.onerror = () => setLive('bad', 'Live updates off – use Sync');
            document.head.appendChild(s);
            <?php endif; ?>
        })();
    </script>
</body>

</html>
