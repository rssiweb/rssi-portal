<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/monthly_attd_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Monthly attendance (students) – one row per student, one column per day of the month.
 * Filters: month, centre (required), status, categories, classes. On the page: follow-up views (below 75%, absent now,
 * never came, irregular, dropping, full), "absent N days in a row", search and sorting on every column.
 * Export (POST, same filters): rows on screen in the order shown, or all; full report (choose the columns) or a
 * follow-up list for calling parents; CSV or PDF. The numbers come from util/monthly_attd_util.php (also used by
 * export_function.php's old "monthly_attd" export).
 */

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$f = mat_filters($_GET);

$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$locName = (string)(array_column($locations, 'name', 'id')[$f['location']] ?? '');
$catRes = @pg_query($con, "SELECT category_value AS v, category_name AS n FROM school_categories ORDER BY id");
$allCats = $catRes ? (pg_fetch_all($catRes) ?: []) : [];
$clsRes = @pg_query($con, "SELECT value AS v, class_name AS n FROM school_classes ORDER BY id");
$allClasses = $clsRes ? (pg_fetch_all($clsRes) ?: []) : [];

$data = mat_data($con, $f);
// last month, same filters, for "dropping" and the comparison column
$prevMonth = mat_prev_month($f['month']);
$prevLabel = date('F', strtotime($prevMonth . '-01'));
$prev = [];
if ($f['location'] !== '' && $data['error'] === '') {
    $pd = mat_data($con, array_merge($f, ['month' => $prevMonth]));
    foreach ($pd['students'] as $id => $ps) $prev[$id] = $ps['pct'];
}
mat_insights($data, $prev, $prevLabel);

$wantExport = ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['export'] ?? '') === '1') || ($_GET['export'] ?? '') === 'csv';
if ($wantExport) {
    if ($f['location'] === '') { http_response_code(400); exit('Please choose a centre first.'); }
    if ($data['error'] !== '') { http_response_code(500); exit($data['error']); }
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $opt = [
        'format' => ($post && ($_POST['format'] ?? '') === 'pdf') ? 'pdf' : 'csv',
        'layout' => ($post && ($_POST['layout'] ?? '') === 'followup') ? 'followup' : 'report',
        'cols'   => $post ? array_values(array_intersect((array)($_POST['cols'] ?? []), ['details', 'days', 'totals', 'followup'])) : ['details', 'days', 'totals'],
        'title'  => $post ? mb_substr(trim((string)($_POST['view_label'] ?? '')), 0, 80) : '',
    ];
    $rows = [];
    if ($post && ($_POST['rows'] ?? '') === 'screen') {                       // the rows on screen, in the order shown
        foreach ((json_decode((string)($_POST['ids'] ?? '[]'), true) ?: []) as $id)
            if (isset($data['students'][(string)$id])) $rows[(string)$id] = $data['students'][(string)$id];
    } else {
        $rows = $data['students'];
        $opt['title'] = '';
    }
    mat_export(array_values($rows), $data, $f, $opt, $locName);
}

$students = $data['students'];
$dates = $data['dates'];
$today = date('Y-m-d');
$withPct = array_filter($students, fn($s) => $s['pct'] !== null);
$avg = $withPct ? round(array_sum(array_column($withPct, 'pct')) / count($withPct), 1) : null;
$low = count(array_filter($withPct, fn($s) => $s['pct'] < 75));
$full = count(array_filter($withPct, fn($s) => $s['pct'] >= 100));
$cnt = fn($flag) => count(array_filter($students, fn($s) => in_array($flag, $s['flags'], true)));
$views = ['' => ['All', count($students)], 'low' => ['Below 75%', $low], 'now' => ['Absent now', $cnt('now')], 'never' => ['Never came', $cnt('never')],
          'irregular' => ['Irregular', $cnt('irregular')], 'dropping' => ['Dropping', $cnt('dropping')], 'full' => ['Full', $full]];
$qs = $_GET; unset($qs['export']);
$postUrl = 'monthly_attd_report.php?' . http_build_query($qs);
$dshort = fn($d) => $d ? date('j M', strtotime($d)) : '';
$monthLabel = date('F Y', strtotime($f['month'] . '-01'));
$band = fn($p) => $p === null ? 'muted' : ($p >= 90 ? 'ok' : ($p >= 75 ? 'info' : ($p >= 50 ? 'wait' : 'bad')));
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .ma-bar { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px 14px; align-items: end; padding: 14px 16px; }
        @media (max-width: 991px) { .ma-bar { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 575px) { .ma-bar { grid-template-columns: 1fr; } }
        .ma-bar .seg { display: inline-flex; background: #f1f4f8; border-radius: 9px; padding: 3px; width: 100%; }
        .ma-bar .seg label { flex: 1; text-align: center; margin: 0; padding: 6px 8px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #4b5563; cursor: pointer; }
        .ma-bar .seg input { display: none; }
        .ma-bar .seg label:has(input:checked) { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .rm .select2-container--bootstrap-5 .select2-selection { border-radius: 9px; border-color: var(--rm-line); min-height: 38px; font-size: .9rem; }
        .rm .select2-container--bootstrap-5.select2-container--focus .select2-selection { border-color: #9ab8f0; box-shadow: 0 0 0 3px rgba(53, 103, 214, .10); }
        .rm .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { background: var(--rm-brand-soft); border: 1px solid #cfdcf8; color: #1d4ab0; border-radius: 20px; font-size: .8rem; padding: 1px 8px; }
        .ma-bar .select2-container--bootstrap-5 .select2-selection--multiple { display: flex; flex-wrap: wrap; align-items: center; padding: 3px 34px 3px 8px; }
        .ma-bar .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered { display: inline-flex !important; flex-wrap: wrap; gap: 3px; margin: 0; padding: 0; }
        .ma-bar .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { margin: 0; }
        .ma-bar .select2-container--bootstrap-5 .select2-selection--multiple .select2-search { flex: 1; min-width: 80px; }
        .rm .select2-container--bootstrap-5 .select2-dropdown { border-color: var(--rm-line); border-radius: 10px; box-shadow: 0 8px 24px rgba(15, 23, 42, .12); }
        .rm .select2-container--bootstrap-5 .select2-results__option--highlighted { background: var(--rm-brand-soft) !important; color: #1d4ab0 !important; }
        .ma-head { display: flex; align-items: center; gap: 10px; padding: 12px 16px; flex-wrap: wrap; border-bottom: 1px solid var(--rm-line); }
        .ma-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .ma-head .find { width: 200px; }
        .ma-head .end { margin-left: auto; display: flex; gap: 8px; align-items: center; }
        .ma-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .ma-chips button { border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 3px 11px; font-size: .8rem; font-weight: 500; color: #374151; }
        .ma-chips button b { font-weight: 700; margin-left: 2px; color: #6b7280; }
        .ma-chips button.on { background: var(--rm-brand-soft); border-color: #cfdcf8; color: #1d4ab0; font-weight: 600; } .ma-chips button.on b { color: #1d4ab0; }
        .ma-wrap { overflow: auto; max-height: 70vh; }
        table.ma-t { border-collapse: separate; border-spacing: 0; font-size: .82rem; min-width: 100%; }
        table.ma-t th, table.ma-t td { border-bottom: 1px solid #eef1f5; padding: 7px 8px; white-space: nowrap; background: #fff; }
        table.ma-t thead th { position: sticky; top: 0; z-index: 2; background: #fafbfc; font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: var(--rm-sub); font-weight: 600; border-bottom: 1px solid var(--rm-line); }
        table.ma-t .stk { position: sticky; left: 0; z-index: 1; min-width: 210px; box-shadow: 1px 0 0 var(--rm-line); }
        table.ma-t thead .stk { z-index: 3; }
        table.ma-t tbody tr:hover td { background: #fafcff; }
        table.ma-t .num { text-align: right; font-variant-numeric: tabular-nums; }
        table.ma-t .d { text-align: center; padding: 6px 2px; min-width: 30px; }
        table.ma-t thead .d small { display: block; font-size: .62rem; text-transform: none; letter-spacing: 0; color: #9aa3af; font-weight: 500; }
        table.ma-t .d.sun { background: #f7f8fa; }
        table.ma-t thead .d.now { color: var(--rm-brand); }
        .mk { display: inline-flex; width: 22px; height: 22px; border-radius: 6px; align-items: center; justify-content: center; font-size: .72rem; font-weight: 700; }
        .mk.p { background: #e6f4ea; color: #1e7b3c; }
        .mk.a { background: #fdecea; color: #b3261e; }
        .mk.n { color: #c7cdd6; font-weight: 400; }
        .ma-who b { display: block; font-weight: 600; color: #1f2937; }
        .ma-who span { font-size: .74rem; color: var(--rm-sub); }
        .ma-pct { display: flex; align-items: center; gap: 6px; justify-content: flex-end; }
        .ma-pct i { display: block; width: 46px; height: 5px; border-radius: 3px; background: #eef1f5; overflow: hidden; }
        .ma-pct i em { display: block; height: 100%; border-radius: 3px; background: #7fa6ea; }
        .ma-pct.ok i em { background: #49a86a; } .ma-pct.wait i em { background: #e0a43a; } .ma-pct.bad i em { background: #d9604f; }
        .ma-views { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 16px; border-bottom: 1px solid var(--rm-line); }
        .ma-run { display: inline-flex; align-items: center; gap: 6px; font-size: .82rem; color: #4b5563; margin: 0; }
        .ma-run input { width: 62px; }
        table.ma-t th.srt { cursor: pointer; user-select: none; }
        table.ma-t th.srt:hover { color: #1f2937; }
        table.ma-t th.srt::after { content: '\2195'; margin-left: 3px; opacity: .3; font-size: .7rem; }
        table.ma-t th.srt.asc::after { content: '\2191'; opacity: .9; color: var(--rm-brand); }
        table.ma-t th.srt.desc::after { content: '\2193'; opacity: .9; color: var(--rm-brand); }
        .ma-tags { display: flex; gap: 4px; flex-wrap: wrap; margin-top: 3px; cursor: help; }
        .ma-tags em { font-style: normal; font-size: .68rem; font-weight: 600; border-radius: 6px; padding: 0 6px; background: #f1f4f8; color: #4b5563; }
        .ma-tags .t-now, .ma-tags .t-never { background: #fdeeec; color: #a2321f; }
        .ma-tags .t-dropping { background: #fff4d6; color: #7a5600; }
        .ma-tags .t-irregular { background: #f1ecff; color: #5b3fc0; }
        .ma-now { font-size: .68rem; font-weight: 700; background: #fdeeec; color: #a2321f; border-radius: 6px; padding: 0 5px; }
        .ma-delta { font-size: .7rem; font-weight: 700; } .ma-delta.dn { color: #b3261e; } .ma-delta.up { color: #1e7b3c; }
        .meta { font-size: .76rem; color: var(--rm-sub); }
        .ma-legend { display: flex; gap: 14px; flex-wrap: wrap; align-items: center; font-size: .78rem; color: var(--rm-sub); padding: 10px 16px; border-top: 1px solid var(--rm-line); }
        .ma-legend span { display: inline-flex; gap: 6px; align-items: center; }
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
            <form method="get" class="ui-card mb-3" id="maForm">
                <div class="ma-bar">
                    <div><label class="form-label" for="get_month">Month</label>
                        <input type="month" class="form-control" id="get_month" name="get_month" value="<?= $h($f['month']) ?>" max="<?= date('Y-m') ?>"></div>
                    <div><label class="form-label" for="get_location">Centre</label>
                        <select class="form-select" id="get_location" name="get_location" required>
                            <option value="">Choose a centre</option>
                            <?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $f['location'] === (string)$l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?>
                        </select></div>
                    <div><label class="form-label d-block">Student status</label>
                        <div class="seg">
                            <?php foreach (['Active' => 'Active', 'Inactive' => 'Inactive', '' => 'All'] as $v => $t): ?>
                                <label><input type="radio" name="get_aid" value="<?= $h($v) ?>" <?= $f['status'] === $v ? 'checked' : '' ?>><?= $t ?></label>
                            <?php endforeach; ?>
                        </div></div>
                    <div><label class="form-label" for="categories">Categories</label>
                        <select class="form-select ma-multi" id="categories" name="categories[]" multiple data-placeholder="All categories">
                            <?php foreach ($allCats as $c): ?><option value="<?= $h($c['v']) ?>" <?= in_array($c['v'], $f['categories'], true) ? 'selected' : '' ?>><?= $h($c['n'] . ($c['n'] !== $c['v'] ? ' (' . $c['v'] . ')' : '')) ?></option><?php endforeach; ?>
                        </select></div>
                    <div><label class="form-label" for="classes">Classes</label>
                        <select class="form-select ma-multi" id="classes" name="classes[]" multiple data-placeholder="All classes">
                            <?php foreach ($allClasses as $c): ?><option value="<?= $h($c['v']) ?>" <?= in_array($c['v'], $f['classes'], true) ? 'selected' : '' ?>><?= $h($c['n'] . ($c['n'] !== $c['v'] ? ' (' . $c['v'] . ')' : '')) ?></option><?php endforeach; ?>
                        </select></div>
                    <div class="d-flex gap-2"><button class="btn btn-primary" type="submit" id="maGo"><i class="bi bi-search"></i> Show</button>
                        <a class="btn btn-light" href="monthly_attd_report.php" title="Clear filters">Clear</a></div>
                </div>
            </form>

            <?php if ($f['location'] === ''): ?>
                <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-geo-alt d-block mb-2" style="font-size:2rem"></i>Choose a centre and press <b>Show</b> to see the month’s attendance.</div></div>
            <?php elseif ($data['error'] !== ''): ?>
                <div class="alert alert-danger"><?= $h($data['error']) ?></div>
            <?php else: ?>
                <div class="rm-stats">
                    <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Students</div><div class="v"><?= count($students) ?></div><div class="n"><?= $h($locName) ?></div></div>
                    <div class="rm-stat hl"><i class="bi bi-graph-up"></i><div class="k">Average attendance</div><div class="v"><?= $avg === null ? '–' : $avg . '%' ?></div><div class="n"><?= count($withPct) ?> with classes this month</div></div>
                    <div class="rm-stat"><i class="bi bi-exclamation-circle"></i><div class="k">Below 75%</div><div class="v"><?= $low ?></div><div class="n">need follow-up</div></div>
                    <div class="rm-stat"><i class="bi bi-telephone"></i><div class="k">Absent now</div><div class="v"><?= $cnt('now') ?></div><div class="n">missed the latest 2+ class days</div></div>
                </div>

                <div class="ui-card mb-3">
                    <div class="ma-head">
                        <h2><?= $h($monthLabel) ?></h2>
                        <span class="ui-sub"><?= $h($locName) ?><?= $f['status'] !== '' ? ' · ' . $h($f['status']) : '' ?><?= $f['categories'] ? ' · ' . $h(implode(', ', $f['categories'])) : '' ?><?= $f['classes'] ? ' · Class ' . $h(implode(', ', $f['classes'])) : '' ?></span>
                        <div class="end">
                            <input type="search" class="form-control form-control-sm find" id="maFind" placeholder="Find a name or ID">
                            <button type="button" class="btn btn-sm btn-outline-success" id="maExportOpen" <?= $students ? '' : 'disabled' ?>><i class="bi bi-download"></i> Export</button>
                        </div>
                    </div>
                    <div class="ma-views">
                        <div class="ma-chips" id="maChips">
                            <?php foreach ($views as $k => [$t, $c]): ?><button type="button" class="<?= $k === '' ? 'on' : '' ?>" data-f="<?= $k ?>"><?= $t ?> <b><?= $c ?></b></button><?php endforeach; ?>
                        </div>
                        <label class="ma-run">Absent <input type="number" min="2" max="31" class="form-control form-control-sm" id="maRun" placeholder="–"> or more class days in a row</label>
                        <span class="ui-sub ms-auto" id="maShown"></span>
                    </div>
                    <?php if ($students): ?>
                        <div class="ma-wrap">
                            <table class="ma-t" id="maTable">
                                <thead><tr>
                                    <th class="stk srt" data-k="name" data-t="s">Student</th>
                                    <th class="srt" data-k="cat" data-t="s">Category</th>
                                    <th class="srt" data-k="cls" data-t="s">Class</th>
                                    <th class="num srt" data-k="p" data-t="n">Present</th>
                                    <th class="num srt" data-k="tot" data-t="n">Classes</th>
                                    <th class="num srt" data-k="pct" data-t="n">%</th>
                                    <th class="num srt" data-k="prev" data-t="n" title="<?= $h($prevLabel) ?>, same filters"><?= $h(substr($prevLabel, 0, 3)) ?></th>
                                    <th class="num srt" data-k="run" data-t="n" title="Most class days absent in a row">In a row</th>
                                    <th class="srt" data-k="last" data-t="s">Last came</th>
                                    <?php foreach ($dates as $d): $w = date('D', strtotime($d)); ?>
                                        <th class="d<?= $w === 'Sun' ? ' sun' : '' ?><?= $d === $today ? ' now' : '' ?>"><?= date('j', strtotime($d)) ?><small><?= substr($w, 0, 2) ?></small></th>
                                    <?php endforeach; ?>
                                </tr></thead>
                                <tbody id="maBody">
                                    <?php foreach ($students as $s): $b = $band($s['pct']); ?>
                                        <tr data-id="<?= $h($s['id']) ?>" data-q="<?= $h(mb_strtolower($s['id'] . ' ' . $s['name'])) ?>" data-flags=" <?= $h(implode(' ', $s['flags'])) ?> "
                                            data-name="<?= $h($s['name']) ?>" data-cat="<?= $h($s['category']) ?>" data-cls="<?= $h($s['class']) ?>" data-p="<?= $s['present'] ?>" data-tot="<?= $s['total'] ?>"
                                            data-pct="<?= $s['pct'] ?? -1 ?>" data-prev="<?= $s['prev'] ?? -1 ?>" data-run="<?= $s['longest'] ?>" data-last="<?= $h($s['last_p'] ?? '') ?>">
                                            <td class="stk"><div class="ma-who"><b><?= $h($s['name']) ?></b><span><?= $h($s['id']) ?><?= $s['status'] !== 'Active' ? ' · ' . $h($s['status']) : '' ?></span>
                                                <?php $tags = ['never' => 'Never came', 'now' => 'Absent ' . $s['now'] . ' days', 'irregular' => 'Irregular', 'dropping' => 'Dropping'];
                                                $on = array_intersect_key($tags, array_flip($s['flags'])); if ($on): ?><div class="ma-tags" title="<?= $h(implode("\n", $s['reasons'])) ?>"><?php foreach ($on as $k => $t): ?><em class="t-<?= $k ?>"><?= $h($t) ?></em><?php endforeach; ?></div><?php endif; ?></div></td>
                                            <td><?= $h($s['category']) ?></td>
                                            <td><?= $h($s['class']) ?></td>
                                            <td class="num"><?= $s['present'] ?></td>
                                            <td class="num"><?= $s['total'] ?></td>
                                            <td class="num"><div class="ma-pct <?= $b ?>"><?= $s['pct'] === null ? '–' : mat_pct_text($s['pct']) ?><i><em style="width:<?= (int)min(100, $s['pct'] ?? 0) ?>%"></em></i></div></td>
                                            <td class="num"><?php if ($s['prev'] === null): ?><span class="meta">–</span><?php else: ?><?= mat_pct_text($s['prev']) ?><?php if ($s['delta'] !== null && abs($s['delta']) >= 5): ?> <span class="ma-delta <?= $s['delta'] < 0 ? 'dn' : 'up' ?>"><?= $s['delta'] < 0 ? '↓' : '↑' ?><?= abs(round($s['delta'])) ?></span><?php endif; ?><?php endif; ?></td>
                                            <td class="num"><?= $s['longest'] ?: '<span class="meta">–</span>' ?><?= $s['now'] >= 2 ? ' <span class="ma-now" title="Absent now since ' . $h($dshort($s['since'])) . '">now ' . $s['now'] . '</span>' : '' ?></td>
                                            <td><?= $s['last_p'] ? $h($dshort($s['last_p'])) : '<span class="meta">–</span>' ?></td>
                                            <?php foreach ($dates as $d): $m = $s['days'][$d] ?? null; ?>
                                                <td class="d<?= date('w', strtotime($d)) === '0' ? ' sun' : '' ?>"><?= $m === 'P' ? '<span class="mk p">P</span>' : ($m === 'A' ? '<span class="mk a">A</span>' : '<span class="mk n">·</span>') ?></td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="rm-empty py-4" id="maNone" hidden>No students match.</div>
                        <div class="ma-legend">
                            <span><span class="mk p">P</span> Present</span>
                            <span><span class="mk a">A</span> Absent on a class day</span>
                            <span><span class="mk n">·</span> No class, holiday or exception</span>
                            <span class="ms-auto">Click a column heading to sort · hover the tags to see why</span>
                        </div>
                    <?php else: ?>
                        <div class="rm-empty py-5"><i class="bi bi-calendar-x d-block mb-2" style="font-size:2rem"></i>No students for these filters.</div>
                    <?php endif; ?>
                </div>

                <!-- Export: what to download -->
                <div class="modal fade" id="maExport" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post" action="<?= $h($postUrl) ?>" id="maExportForm">
                        <div class="modal-header"><h5 class="modal-title">Export</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                        <div class="modal-body">
                            <input type="hidden" name="export" value="1"><input type="hidden" name="ids" id="exIds"><input type="hidden" name="view_label" id="exLabel">
                            <div class="ui-sec mt-0">Students</div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="rows" id="exScreen" value="screen" checked><label class="form-check-label" for="exScreen">As on screen – <b id="exScreenN"></b> <span class="ui-sub" id="exScreenWhat"></span></label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="rows" id="exAll" value="all"><label class="form-check-label" for="exAll">All <?= count($students) ?> students</label></div>
                            <div class="ui-sec">What</div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="layout" id="exReport" value="report" checked><label class="form-check-label" for="exReport">Attendance report</label></div>
                            <div class="ms-4 mb-2" id="exCols">
                                <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="cDet" value="details" checked><label class="form-check-label" for="cDet">Category, class, contact</label></div>
                                <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="cDays" value="days" checked><label class="form-check-label" for="cDays">Day-by-day</label></div>
                                <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="cTot" value="totals" checked><label class="form-check-label" for="cTot">Present, classes, %</label></div>
                                <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="cFol" value="followup"><label class="form-check-label" for="cFol">Follow-up details</label></div>
                            </div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="layout" id="exFollow" value="followup"><label class="form-check-label" for="exFollow">Follow-up list <span class="ui-sub">– name, contact, last came, why, and a blank Notes column for calls</span></label></div>
                            <div class="ui-sec">Format</div>
                            <div class="d-flex gap-3">
                                <div class="form-check"><input class="form-check-input" type="radio" name="format" id="fCsv" value="csv" checked><label class="form-check-label" for="fCsv">CSV <span class="ui-sub">(Excel)</span></label></div>
                                <div class="form-check"><input class="form-check-input" type="radio" name="format" id="fPdf" value="pdf"><label class="form-check-label" for="fPdf">PDF <span class="ui-sub">(to print)</span></label></div>
                            </div>
                        </div>
                        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success" id="exGo"><i class="bi bi-download"></i> Download</button></div>
                    </form></div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.0/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            $('.ma-multi').each(function () {
                $(this).select2({ theme: 'bootstrap-5', width: '100%', placeholder: this.dataset.placeholder, closeOnSelect: false, allowClear: true });
            });
            document.getElementById('maForm').addEventListener('submit', () => {
                const b = document.getElementById('maGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Loading…';
            });

            const body = document.getElementById('maBody');
            if (!body) return;
            const rows = [...body.rows], none = document.getElementById('maNone'), shownEl = document.getElementById('maShown');
            let chip = '', q = '', run = 0;
            const visible = () => rows.filter(r => !r.hidden);
            const apply = () => {
                rows.forEach(r => {
                    r.hidden = !((!chip || r.dataset.flags.includes(' ' + chip + ' ')) && (!q || r.dataset.q.includes(q)) && (!run || +r.dataset.run >= run));
                });
                const n = visible().length;
                none.hidden = n > 0;
                shownEl.textContent = n === rows.length ? '' : 'Showing ' + n + ' of ' + rows.length;
            };
            document.querySelectorAll('#maChips button').forEach(b => b.addEventListener('click', () => {
                document.querySelectorAll('#maChips button').forEach(x => x.classList.toggle('on', x === b));
                chip = b.dataset.f; apply();
            }));
            document.getElementById('maFind').addEventListener('input', e => { q = e.target.value.trim().toLowerCase(); apply(); });
            document.getElementById('maRun').addEventListener('input', e => { const v = parseInt(e.target.value, 10); run = v >= 2 ? v : 0; apply(); });

            // sorting: click a heading; again to reverse
            document.querySelectorAll('#maTable th.srt').forEach(th => th.addEventListener('click', () => {
                const k = th.dataset.k, num = th.dataset.t === 'n';
                const dir = th.classList.contains('desc') ? 1 : th.classList.contains('asc') ? -1 : (num ? -1 : 1);
                document.querySelectorAll('#maTable th.srt').forEach(x => x.classList.remove('asc', 'desc'));
                th.classList.add(dir === 1 ? 'asc' : 'desc');
                const val = r => num ? parseFloat(r.dataset[k]) : (r.dataset[k] || '');
                rows.sort((a, b) => {
                    const x = val(a), y = val(b);
                    if (!num && (x === '') !== (y === '')) return x === '' ? 1 : -1;      // empty last
                    return (num ? x - y : x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' })) * dir;
                });
                rows.forEach(r => body.appendChild(r));
            }));

            // export: the rows on screen, in the order shown
            const modal = new bootstrap.Modal(document.getElementById('maExport'));
            document.getElementById('maExportOpen').addEventListener('click', () => {
                const v = visible(), chipBtn = document.querySelector('#maChips button.on');
                const what = [chip ? chipBtn.firstChild.textContent.trim() : '', run ? 'absent ' + run + '+ in a row' : '', q ? 'search "' + q + '"' : ''].filter(Boolean).join(', ');
                document.getElementById('exScreenN').textContent = v.length + ' student' + (v.length === 1 ? '' : 's');
                document.getElementById('exScreenWhat').textContent = what ? '(' + what + ')' : '';
                document.getElementById('exLabel').value = what;
                if (chip && chip !== 'full') document.getElementById('exFollow').checked = true;
                syncLayout();
                modal.show();
            });
            const syncLayout = () => document.querySelectorAll('#exCols input').forEach(i => i.disabled = !document.getElementById('exReport').checked);
            document.querySelectorAll('[name=layout]').forEach(i => i.addEventListener('change', syncLayout));
            document.getElementById('maExportForm').addEventListener('submit', e => {
                if (document.getElementById('exReport').checked && !document.querySelector('#exCols input:checked')) { e.preventDefault(); alert('Please choose at least one set of columns.'); return; }
                document.getElementById('exIds').value = JSON.stringify(visible().map(r => r.dataset.id));
                setTimeout(() => modal.hide(), 300);
            });
            apply();
        })();
    </script>
</body>

</html>
