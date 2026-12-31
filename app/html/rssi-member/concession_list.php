<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Student Concessions
 * A concession is an amount taken off each month's fee from "effective from" to "effective until" (both months included;
 * no end month = ongoing). The fee page counts a month when effective_from <= 1st of the month <= effective_until.
 * Filters: year (concessions in effect during that April–March), student, category, status.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role ?? '') === 'Admin';

$catNames = [
    'non_billable' => 'Non-billable adjustment', 'rounding_off' => 'Rounding off', 'financial_hardship' => 'Financial hardship',
    'sibling' => 'Sibling', 'staff_child' => 'Staff child', 'special_talent' => 'Special talent / merit',
    'early_bird' => 'Early bird offer', 'scholarship' => 'Scholarship', 'referral' => 'Referral / community', 'special_case' => 'Special case',
];
$catLabel = fn($c) => $catNames[$c] ?? ($c ? ucwords(str_replace('_', ' ', $c)) : 'Uncategorized');

// ---------- Academic years ----------
$curAyStart = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$ayLabel = fn($y) => $y . '-' . substr((string)($y + 1), 2);
$range = pg_fetch_assoc(pg_query($con, "SELECT MIN(effective_from)::text a, MAX(COALESCE(effective_until, effective_from))::text b FROM student_concessions")) ?: [];
$ayOf = function ($d) { $t = strtotime($d); return (int)date('n', $t) >= 4 ? (int)date('Y', $t) : (int)date('Y', $t) - 1; };
$ayMin = !empty($range['a']) ? min($ayOf($range['a']), $curAyStart) : $curAyStart;
$ayMax = !empty($range['b']) ? max($ayOf($range['b']), $curAyStart) : $curAyStart;
$ayMax = min($ayMax, $curAyStart + 2);
$years = range($ayMax, $ayMin);

// ---------- Filters ----------
$yr = $_GET['year'] ?? (string)$curAyStart;           // a year start like 2026, or 'all'
if ($yr !== 'all' && (!ctype_digit((string)$yr) || !in_array((int)$yr, $years, true))) $yr = (string)$curAyStart;
$studentIds = array_values(array_filter(array_map('strval', (array)($_GET['student_id'] ?? [])), fn($v) => $v !== ''));
$cats = array_values(array_filter(array_map('strval', (array)($_GET['concession_category'] ?? [])), fn($v) => $v !== ''));
$status = in_array($_GET['status'] ?? '', ['active', 'ended', 'upcoming'], true) ? $_GET['status'] : '';
$tab = ($_GET['tab'] ?? '') === 'non-billable' ? 'non-billable' : 'billable';

$where = [];
$params = [];
$ph = function ($v) use (&$params) { $params[] = $v; return '$' . count($params); };
$pgArr = fn(array $a) => '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $a)) . '}';
if ($yr !== 'all') {
    $ys = sprintf('%04d-04-01', (int)$yr);
    $ye = sprintf('%04d-03-01', (int)$yr + 1);   // last month of the year
    $where[] = "sc.effective_from <= " . $ph($ye) . "::date AND COALESCE(sc.effective_until, '9999-12-31') >= " . $ph($ys) . "::date";
}
if ($studentIds) $where[] = "sc.student_id = ANY(" . $ph($pgArr($studentIds)) . "::text[])";
if ($cats) $where[] = "sc.concession_category = ANY(" . $ph($pgArr($cats)) . "::text[])";
$thisMonth = date('Y-m-01');
if ($status === 'active') $where[] = "sc.effective_from <= " . $ph($thisMonth) . "::date AND COALESCE(sc.effective_until, '9999-12-31') >= " . $ph($thisMonth) . "::date";
if ($status === 'ended') $where[] = "sc.effective_until < " . $ph($thisMonth) . "::date";
if ($status === 'upcoming') $where[] = "sc.effective_from > " . $ph($thisMonth) . "::date";

$sql = "SELECT sc.id, sc.student_id, sc.concession_amount, sc.reason, sc.concession_category, sc.supporting_document,
               sc.effective_from::text ef, sc.effective_until::text eu, sc.created_at, sc.updated_at,
               s.studentname, s.class, u.fullname AS created_by_name
        FROM student_concessions sc
        JOIN rssimyprofile_student s ON s.student_id = sc.student_id
        LEFT JOIN rssimyaccount_members u ON u.associatenumber = sc.created_by"
    . ($where ? " WHERE " . implode(" AND ", $where) : "") . " ORDER BY sc.created_at DESC, sc.id DESC";
$res = pg_query_params($con, $sql, $params);
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

// ---------- Months and value inside the chosen year ----------
// Months counted the same way as the fee page; open-ended ones run to the end of the year (or this month for "All years").
$monthsIn = function ($ef, $eu) use ($yr, $thisMonth) {
    $from = date('Y-m-01', strtotime($ef));
    if (strtotime($ef) > strtotime($from)) $from = date('Y-m-01', strtotime($from . ' +1 month'));   // starts mid-month: from the next 1st
    $to = $eu ? date('Y-m-01', strtotime($eu)) : null;
    if ($yr !== 'all') {
        $ys = sprintf('%04d-04-01', (int)$yr);
        $ye = sprintf('%04d-03-01', (int)$yr + 1);
        if ($from < $ys) $from = $ys;
        if ($to === null || $to > $ye) $to = $ye;
    } else {
        if ($to === null) $to = max($thisMonth, $from);
    }
    if ($to < $from) return 0;
    [$a, $b] = [explode('-', $from), explode('-', $to)];
    return ((int)$b[0] - (int)$a[0]) * 12 + (int)$b[1] - (int)$a[1] + 1;
};

$bill = [];
$nb = [];
$st = ['n' => 0, 'value' => 0.0, 'students' => [], 'active' => 0, 'activeAmt' => 0.0, 'nb' => 0, 'nbValue' => 0.0, 'cats' => [], 'classes' => []];
foreach ($rows as $r) {
    $amt = (float)$r['concession_amount'];
    $r['months'] = $monthsIn($r['ef'], $r['eu']);
    $r['value'] = $amt * $r['months'];
    $r['state'] = $r['ef'] > date('Y-m-d', strtotime($thisMonth . ' +1 month -1 day')) ? 'upcoming'
        : (($r['eu'] && $r['eu'] < $thisMonth) ? 'ended' : 'active');
    if ($r['concession_category'] === 'non_billable') {
        $nb[] = $r;
        $st['nb']++;
        $st['nbValue'] += $r['value'];
        continue;
    }
    $bill[] = $r;
    $st['n']++;
    $st['value'] += $r['value'];
    $st['students'][$r['student_id']] = true;
    if ($r['state'] === 'active') { $st['active']++; $st['activeAmt'] += $amt; }
    $c = $catLabel($r['concession_category']);
    $st['cats'][$c]['n'] = ($st['cats'][$c]['n'] ?? 0) + 1;
    $st['cats'][$c]['v'] = ($st['cats'][$c]['v'] ?? 0) + $r['value'];
    $cl = $r['class'] !== null && $r['class'] !== '' ? (string)$r['class'] : '–';
    $st['classes'][$cl]['n'] = ($st['classes'][$cl]['n'] ?? 0) + 1;
    $st['classes'][$cl]['v'] = ($st['classes'][$cl]['v'] ?? 0) + $r['value'];
}
uasort($st['cats'], fn($a, $b) => $b['v'] <=> $a['v']);
uksort($st['classes'], fn($a, $b) => strnatcasecmp($a, $b));

// Category options (all known, plus any in the data)
$catOpts = $catNames;
foreach (pg_fetch_all(pg_query($con, "SELECT DISTINCT concession_category c FROM student_concessions WHERE concession_category IS NOT NULL")) ?: [] as $c) {
    if (!isset($catOpts[$c['c']])) $catOpts[$c['c']] = $catLabel($c['c']);
}

// Selected students for the search box
$selStudents = [];
if ($studentIds) {
    $q = pg_query_params($con, "SELECT student_id, studentname FROM rssimyprofile_student WHERE student_id = ANY($1::text[])", [$pgArr($studentIds)]);
    $selStudents = $q ? (pg_fetch_all($q) ?: []) : [];
}

// Concession Check button: Admin, or a role given concession_cleanup.php in the Access Panel
$ccReg = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['concession_cleanup.php']);
$showCC = $isAdmin || ($ccReg && pg_num_rows($ccReg) > 0 && class_exists('MenuConfig') && MenuConfig::canAccessPage('concession_cleanup.php'));

$yearText = $yr === 'all' ? 'All years' : $ayLabel((int)$yr);
$valueLabel = $yr === 'all' ? 'Given so far' : 'Value in ' . $yearText;
$filtered = $studentIds || $cats || $status || $yr !== (string)$curAyStart;
$period = function ($r) {
    $f = date('M Y', strtotime($r['ef']));
    if (!$r['eu']) return $f . ' → ongoing';
    $u = date('M Y', strtotime($r['eu']));
    return $f === $u ? $f . ' only' : $f . ' → ' . $u;
};
$money = fn($v) => '₹' . number_format((float)$v, (abs($v - round($v)) > 0.004) ? 2 : 0);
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
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .cl-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .cl-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .cl-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .cl-filters { display: grid; grid-template-columns: 175px minmax(200px, 1.4fr) minmax(180px, 1.2fr) 150px auto; gap: 10px; align-items: end; padding: 12px 14px; margin-bottom: 14px; }
        .cl-filters .form-label { font-size: .74rem; color: var(--rm-sub); font-weight: 600; margin-bottom: 3px; }
        .cl-filters .btns { display: flex; gap: 6px; }
        @media (max-width: 991px) { .cl-filters { grid-template-columns: 1fr 1fr; } .cl-filters .btns { grid-column: 1 / -1; } }
        .select2-container .select2-selection--multiple, .select2-container .select2-selection--single { min-height: 34px; border: 1px solid #dfe3ea; border-radius: 8px; }
        .select2-container--default.select2-container--focus .select2-selection--multiple { border-color: #9db8f0; }
        .select2-container--default .select2-selection--multiple .select2-selection__choice { background: var(--rm-brand-soft, #eef3fd); border: 0; border-radius: 6px; font-size: .8rem; }
        .select2-container .select2-search--inline .select2-search__field { margin-top: 6px; font-size: .85rem; }

        .cl-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        @media (max-width: 767px) { .cl-grid { grid-template-columns: 1fr; } }
        .cl-box { padding: 14px 16px; }
        .cl-box h6 { font-size: .8rem; font-weight: 700; color: var(--rm-ink, #1f2937); margin: 0 0 10px; display: flex; justify-content: space-between; }
        .cl-box h6 span { font-weight: 500; color: var(--rm-sub); }
        .cl-bar { display: grid; grid-template-columns: minmax(90px, 150px) 1fr auto; gap: 10px; align-items: center; font-size: .84rem; padding: 3px 0; }
        .cl-bar .t { height: 6px; background: #f1f3f7; border-radius: 4px; overflow: hidden; }
        .cl-bar .t i { display: block; height: 100%; background: var(--rm-brand); opacity: .75; border-radius: 4px; }
        .cl-bar .a { color: var(--rm-sub); font-size: .8rem; white-space: nowrap; }
        .cl-bar .a b { color: var(--rm-ink, #1f2937); font-weight: 600; }
        .cl-scroll { max-height: 210px; overflow: auto; }

        .cl-tabs { display: flex; gap: 4px; padding: 10px 14px 0; border-bottom: 1px solid var(--rm-line); }
        .cl-tab { border: 0; background: none; padding: 8px 12px; font-size: .88rem; font-weight: 600; color: var(--rm-sub); border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .cl-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .cl-tab .n { font-weight: 500; margin-left: 4px; background: #f1f3f7; border-radius: 10px; padding: 0 7px; font-size: .75rem; color: var(--rm-sub); }
        .cl-pane { display: none; padding: 6px 14px 14px; }
        .cl-pane.on { display: block; }
        .cl-note { font-size: .8rem; color: var(--rm-sub); padding: 8px 2px 4px; }

        table.cl-t { font-size: .86rem; }
        table.cl-t th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        table.cl-t td { vertical-align: top; }
        table.cl-t th:not(.text-end), table.cl-t td:not(.text-end) { text-align: left !important; }
        table.cl-t th.text-end, table.cl-t td.text-end { text-align: right !important; }
        .cl-name { font-weight: 600; color: var(--rm-ink, #1f2937); }
        .cl-sub { font-size: .76rem; color: var(--rm-sub); }
        .cl-amt { font-weight: 600; white-space: nowrap; }
        .cl-reason { max-width: 280px; white-space: normal; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
        .cl-doc { font-size: .76rem; text-decoration: none; }
        .cl-ic { border: 1px solid var(--rm-line); background: #fff; border-radius: 8px; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; color: #4b5563; }
        .cl-ic:hover { background: var(--rm-soft, #f6f8fb); color: var(--rm-brand); }

        .cl-hist { list-style: none; padding: 0; margin: 0; }
        .cl-hist li { position: relative; padding: 0 0 14px 18px; border-left: 2px solid #e8ecf2; margin-left: 6px; }
        .cl-hist li:last-child { border-left-color: transparent; }
        .cl-hist li::before { content: ''; position: absolute; left: -6px; top: 3px; width: 10px; height: 10px; border-radius: 50%; background: #fff; border: 2px solid var(--rm-brand); }
        .cl-hist .w { font-size: .78rem; color: var(--rm-sub); }
        .cl-hist .c { font-size: .84rem; margin-top: 3px; }
        .cl-hist .c div { padding: 1px 0; }
        .cl-hist .c s { color: #9ca3af; }
        .cl-field { margin-bottom: 12px; }
        .cl-field .form-label { font-size: .8rem; font-weight: 600; margin-bottom: 4px; }
        .cl-ro { background: var(--rm-soft, #f6f8fb); border-radius: 8px; padding: 8px 10px; font-size: .86rem; margin-bottom: 12px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="cl-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="cl-actions">
                <?php if ($showCC): ?>
                    <a href="concession_cleanup.php" class="btn btn-outline-primary btn-sm" title="Find and fix months where concessions are more than the fee"><i class="bi bi-shield-check"></i> Concession Check</a>
                <?php endif; ?>
                <button type="button" class="btn btn-light btn-sm" id="exportBtn"><i class="bi bi-download"></i> Export CSV</button>
            </div>
        </div>

        <section class="section">
            <form method="get" id="filterForm" class="cl-card cl-filters">
                <input type="hidden" name="tab" id="tabInput" value="<?= $h($tab) ?>">
                <div>
                    <label class="form-label">Year</label>
                    <select name="year" class="form-select form-select-sm">
                        <?php foreach ($years as $y): ?>
                            <option value="<?= $y ?>" <?= (string)$y === $yr ? 'selected' : '' ?>><?= $ayLabel($y) ?><?= $y === $curAyStart ? ' (current)' : '' ?></option>
                        <?php endforeach; ?>
                        <option value="all" <?= $yr === 'all' ? 'selected' : '' ?>>All years</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">Student</label>
                    <select name="student_id[]" id="studentSelect" multiple>
                        <?php foreach ($selStudents as $s): ?>
                            <option value="<?= $h($s['student_id']) ?>" selected><?= $h($s['studentname']) ?> - <?= $h($s['student_id']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label">Category</label>
                    <select name="concession_category[]" id="catSelect" multiple>
                        <?php foreach ($catOpts as $k => $v): ?>
                            <option value="<?= $h($k) ?>" <?= in_array($k, $cats, true) ? 'selected' : '' ?>><?= $h($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="">Any</option>
                        <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Running this month</option>
                        <option value="upcoming" <?= $status === 'upcoming' ? 'selected' : '' ?>>Starts later</option>
                        <option value="ended" <?= $status === 'ended' ? 'selected' : '' ?>>Ended</option>
                    </select>
                </div>
                <div class="btns">
                    <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-funnel"></i> Apply</button>
                    <?php if ($filtered): ?><a href="concession_list.php" class="btn btn-light btn-sm">Reset</a><?php endif; ?>
                </div>
            </form>

            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-percent"></i>
                    <div class="k">Concessions</div>
                    <div class="v"><?= number_format($st['n']) ?></div>
                    <div class="n"><?= count($st['students']) ?> student<?= count($st['students']) === 1 ? '' : 's' ?> · <?= $h($yearText) ?></div>
                </div>
                <div class="rm-stat"><i class="bi bi-currency-rupee"></i>
                    <div class="k"><?= $h($valueLabel) ?></div>
                    <div class="v"><?= $money($st['value']) ?></div>
                    <div class="n">monthly amount × months in effect</div>
                </div>
                <div class="rm-stat"><i class="bi bi-calendar-check"></i>
                    <div class="k">Running this month</div>
                    <div class="v"><?= number_format($st['active']) ?></div>
                    <div class="n"><?= $money($st['activeAmt']) ?> off this month's fees</div>
                </div>
                <div class="rm-stat"><i class="bi bi-journal-minus"></i>
                    <div class="k">Non-billable (audit)</div>
                    <div class="v"><?= number_format($st['nb']) ?></div>
                    <div class="n"><?= $money($st['nbValue']) ?> written off</div>
                </div>
            </div>

            <?php if ($st['n']):
                $maxC = max(array_column($st['cats'], 'v')) ?: 1;
                $maxK = max(array_column($st['classes'], 'v')) ?: 1; ?>
                <div class="cl-grid">
                    <div class="cl-card cl-box">
                        <h6>By category <span><?= count($st['cats']) ?></span></h6>
                        <div class="cl-scroll">
                            <?php foreach ($st['cats'] as $c => $d): ?>
                                <div class="cl-bar"><span><?= $h($c) ?></span><span class="t"><i style="width:<?= max(2, round($d['v'] / $maxC * 100)) ?>%"></i></span><span class="a"><b><?= $money($d['v']) ?></b> · <?= $d['n'] ?></span></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="cl-card cl-box">
                        <h6>By class <span><?= count($st['classes']) ?></span></h6>
                        <div class="cl-scroll">
                            <?php foreach ($st['classes'] as $c => $d): ?>
                                <div class="cl-bar"><span><?= $h($c) ?></span><span class="t"><i style="width:<?= max(2, round($d['v'] / $maxK * 100)) ?>%"></i></span><span class="a"><b><?= $money($d['v']) ?></b> · <?= $d['n'] ?></span></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="cl-card">
                <div class="cl-tabs">
                    <button type="button" class="cl-tab <?= $tab === 'billable' ? 'on' : '' ?>" data-tab="billable">Concessions<span class="n"><?= count($bill) ?></span></button>
                    <button type="button" class="cl-tab <?= $tab === 'non-billable' ? 'on' : '' ?>" data-tab="non-billable">Non-billable · audit<span class="n"><?= count($nb) ?></span></button>
                </div>
                <?php foreach (['billable' => $bill, 'non-billable' => $nb] as $key => $list): ?>
                    <div class="cl-pane <?= $tab === $key ? 'on' : '' ?>" data-pane="<?= $key ?>">
                        <?php if ($key === 'non-billable'): ?>
                            <div class="cl-note"><i class="bi bi-info-circle"></i> Dues written off for months that should not be charged (for example a student who stopped coming). Add these month by month; these months are left out of the payment habit score.</div>
                        <?php endif; ?>
                        <?php if (!$list): ?>
                            <div class="rm-empty py-5"><i class="bi bi-inbox"></i><?= $key === 'billable' ? 'No concessions' : 'No non-billable adjustments' ?> for <?= $h($yearText) ?><?= $filtered ? ' with these filters' : '' ?>.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover cl-t" id="t-<?= $key ?>">
                                    <thead>
                                        <tr>
                                            <th>Student</th>
                                            <th>Category</th>
                                            <th class="text-end">Per month</th>
                                            <th>Period</th>
                                            <th class="text-end"><?= $yr === 'all' ? 'Total' : 'In ' . $h($yearText) ?></th>
                                            <th>Reason</th>
                                            <th>Added</th>
                                            <th class="text-end" data-orderable="false"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($list as $r):
                                            $pill = ['active' => 'ok', 'upcoming' => 'info', 'ended' => 'muted'][$r['state']];
                                            $pillT = ['active' => 'Running', 'upcoming' => 'Starts later', 'ended' => 'Ended'][$r['state']]; ?>
                                            <tr>
                                                <td data-order="<?= $h($r['studentname']) ?>">
                                                    <div class="cl-name"><?= $h($r['studentname']) ?></div>
                                                    <div class="cl-sub"><?= $h($r['student_id']) ?><?= $r['class'] !== '' && $r['class'] !== null ? ' · ' . $h($r['class']) : '' ?></div>
                                                </td>
                                                <td><?= $h($catLabel($r['concession_category'])) ?></td>
                                                <td class="text-end cl-amt" data-order="<?= (float)$r['concession_amount'] ?>"><?= $money($r['concession_amount']) ?></td>
                                                <td data-order="<?= $h($r['ef']) ?>">
                                                    <div style="white-space:nowrap"><?= $h($period($r)) ?></div>
                                                    <span class="rm-pill <?= $pill ?>"><?= $pillT ?></span>
                                                </td>
                                                <td class="text-end" data-order="<?= $r['value'] ?>">
                                                    <div class="cl-amt"><?= $money($r['value']) ?></div>
                                                    <div class="cl-sub"><?= $r['months'] ?> month<?= $r['months'] === 1 ? '' : 's' ?></div>
                                                </td>
                                                <td>
                                                    <div class="cl-reason" title="<?= $h($r['reason']) ?>"><?= $h($r['reason']) ?></div>
                                                    <?php if (!empty($r['supporting_document'])): ?><a class="cl-doc" href="<?= $h($r['supporting_document']) ?>" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> Document</a><?php endif; ?>
                                                </td>
                                                <td data-order="<?= $h($r['created_at']) ?>">
                                                    <div style="white-space:nowrap"><?= date('d M Y', strtotime($r['created_at'])) ?></div>
                                                    <div class="cl-sub"><?= $h($r['created_by_name'] ?: '–') ?></div>
                                                </td>
                                                <td class="text-end" style="white-space:nowrap">
                                                    <?php if ($isAdmin): ?><button type="button" class="cl-ic edit-concession" data-id="<?= (int)$r['id'] ?>" title="Edit"><i class="bi bi-pencil"></i></button><?php endif; ?>
                                                    <button type="button" class="cl-ic history-concession" data-id="<?= (int)$r['id'] ?>" data-name="<?= $h($r['studentname']) ?>" title="History"><i class="bi bi-clock-history"></i></button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </main>

    <!-- Edit -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit concession</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="editForm" enctype="multipart/form-data">
                    <div class="modal-body" id="editBody">
                        <div class="text-center py-4"><span class="spinner-border spinner-border-sm text-primary"></span></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="editSave" disabled>Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- History -->
    <div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">History <span class="cl-sub" id="historyWho"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="historyBody"></div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const CATS = <?= json_encode($catNames, JSON_UNESCAPED_UNICODE) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const money = v => '₹' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
            const mon = d => { if (!d) return ''; const x = new Date(String(d).slice(0, 10) + 'T00:00:00'); return isNaN(x) ? d : x.toLocaleDateString('en-GB', { month: 'short', year: 'numeric' }); };

            // Filters
            $('#catSelect').select2({ width: '100%', placeholder: 'All categories', closeOnSelect: false });
            $('#studentSelect').select2({
                width: '100%', placeholder: 'Search by name or ID', minimumInputLength: 2,
                ajax: { url: 'fetch_students.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results }), cache: true }
            });

            // Tables
            const tables = {};
            function initTable(key) {
                const el = document.getElementById('t-' + key);
                if (!el || tables[key]) return;
                tables[key] = new DataTable(el, { order: [], pageLength: 25, language: { search: '', searchPlaceholder: 'Search this list' } });
            }

            // Tabs (no reload; the tab is kept in the address and in the filter form)
            const tabInput = document.getElementById('tabInput');
            function showTab(key) {
                document.querySelectorAll('.cl-tab').forEach(t => t.classList.toggle('on', t.dataset.tab === key));
                document.querySelectorAll('.cl-pane').forEach(p => p.classList.toggle('on', p.dataset.pane === key));
                tabInput.value = key;
                initTable(key);
                const u = new URL(location.href); u.searchParams.set('tab', key); history.replaceState(null, '', u);
            }
            document.querySelectorAll('.cl-tab').forEach(t => t.addEventListener('click', () => showTab(t.dataset.tab)));
            initTable(tabInput.value);

            // Export: same filters and tab as the page
            document.getElementById('exportBtn').addEventListener('click', function() {
                const f = document.createElement('form');
                f.method = 'POST'; f.action = 'export_concessions.php';
                const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; f.appendChild(i); };
                add('tab', tabInput.value);
                add('filters[year]', $('select[name=year]').val());
                add('filters[status]', $('select[name=status]').val());
                ($('#studentSelect').val() || []).forEach(v => add('filters[student_id][]', v));
                ($('#catSelect').val() || []).forEach(v => add('filters[concession_category][]', v));
                document.body.appendChild(f); f.submit(); f.remove();
            });

            // Edit
            const editModal = new bootstrap.Modal(document.getElementById('editModal'));
            $(document).on('click', '.edit-concession', function() {
                const id = $(this).data('id');
                $('#editBody').html('<div class="text-center py-4"><span class="spinner-border spinner-border-sm text-primary"></span></div>');
                $('#editSave').prop('disabled', true);
                editModal.show();
                $.get('get_concession.php', { id: id }, function(r) {
                    if (!r || !r.success) { $('#editBody').html('<div class="alert alert-danger mb-0">' + esc(r && r.message || 'Could not load this concession.') + '</div>'); return; }
                    const d = r.data;
                    const opts = Object.entries(CATS).map(([k, v]) => `<option value="${esc(k)}" ${d.concession_category === k ? 'selected' : ''}>${esc(v)}</option>`).join('')
                        + (CATS[d.concession_category] ? '' : `<option value="${esc(d.concession_category)}" selected>${esc(d.concession_category)}</option>`);
                    $('#editBody').html(`
                        <input type="hidden" name="id" value="${esc(d.id)}">
                        <input type="hidden" name="student_id" value="${esc(d.student_id)}">
                        <input type="hidden" name="effective_from" id="eFrom" value="${esc(d.effective_from)}">
                        <input type="hidden" name="effective_until" id="eUntil" value="${esc(d.effective_until || '')}">
                        <div class="cl-ro"><b>${esc(d.studentname)}</b> · ${esc(d.student_id)}${d.class ? ' · ' + esc(d.class) : ''}</div>
                        <div class="row g-2">
                            <div class="col-7 cl-field"><label class="form-label">Category</label><select class="form-select form-select-sm" name="concession_category" required>${opts}</select></div>
                            <div class="col-5 cl-field"><label class="form-label">Amount per month</label><div class="input-group input-group-sm"><span class="input-group-text">₹</span><input type="number" class="form-control" name="concession_amount" value="${esc(d.concession_amount)}" step="0.01" min="0" required></div></div>
                            <div class="col-6 cl-field"><label class="form-label">From month</label><input type="month" class="form-control form-control-sm" id="eFromM" value="${esc(d.effective_from_month || '')}" required></div>
                            <div class="col-6 cl-field"><label class="form-label">Until month <span class="cl-sub">(empty = ongoing)</span></label><input type="month" class="form-control form-control-sm" id="eUntilM" value="${esc(d.effective_until_month || '')}"></div>
                        </div>
                        <div class="cl-field"><label class="form-label">Reason</label><textarea class="form-control form-control-sm" name="reason" rows="3" required>${esc(d.reason || '')}</textarea></div>
                        <div class="cl-field mb-0"><label class="form-label">Supporting document <span class="cl-sub">${d.supporting_document ? '(a new file replaces the current one)' : '(optional)'}</span></label>
                            <input type="file" class="form-control form-control-sm" name="supporting_document">
                            ${d.supporting_document ? `<a class="cl-doc" href="${esc(d.supporting_document)}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> Current document</a>` : ''}</div>`);
                    $('#editSave').prop('disabled', false);
                }).fail(() => $('#editBody').html('<div class="alert alert-danger mb-0">Could not load this concession. Please try again.</div>'));
            });
            $(document).on('change', '#eFromM, #eUntilM', function() {
                const v = this.value;
                $(this.id === 'eFromM' ? '#eFrom' : '#eUntil').val(v ? v + '-01' : '');
            });
            $('#editForm').on('submit', function(e) {
                e.preventDefault();
                const from = $('#eFromM').val(), until = $('#eUntilM').val();
                if (!from) { alert('Please choose the From month.'); return; }
                if (until && until < from) { alert('The Until month cannot be before the From month.'); return; }
                const btn = $('#editSave').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
                $.ajax({ url: 'update_concession.php', type: 'POST', data: new FormData(this), processData: false, contentType: false, dataType: 'json' })
                    .done(r => { if (r && r.success) { location.reload(); } else { alert(r && r.message || 'Could not save.'); btn.prop('disabled', false).text('Save changes'); } })
                    .fail(x => { alert('Could not save: ' + ((x.responseJSON && x.responseJSON.message) || x.statusText || 'unknown error')); btn.prop('disabled', false).text('Save changes'); });
            });

            // History
            const histModal = new bootstrap.Modal(document.getElementById('historyModal'));
            const FIELDS = { concession_category: 'Category', concession_amount: 'Amount', effective_from: 'From', effective_until: 'Until', reason: 'Reason', supporting_document: 'Document' };
            const show = (f, v) => {
                if (v === null || v === undefined || v === '') return f === 'effective_until' ? 'ongoing' : 'empty';
                if (f === 'concession_amount') return money(v);
                if (f === 'concession_category') return CATS[v] || v;
                if (f === 'effective_from' || f === 'effective_until') return mon(v);
                return v;
            };
            function changes(o, n) {
                try {
                    o = typeof o === 'string' ? JSON.parse(o) : (o || {});
                    n = typeof n === 'string' ? JSON.parse(n) : (n || {});
                } catch (e) { return ''; }
                const out = [];
                Object.keys(FIELDS).forEach(f => {
                    const a = o[f] ?? '', b = n[f] ?? '';
                    if (String(a) === String(b)) return;
                    if (f === 'concession_amount' && Number(a) === Number(b)) return;
                    if (f === 'supporting_document') { out.push(`<div>Document ${!a ? 'added' : (!b ? 'removed' : 'replaced')}</div>`); return; }
                    if (f === 'reason') { out.push(`<div>Reason: ${esc(b) || '<i>empty</i>'}</div>`); return; }
                    out.push(`<div>${FIELDS[f]}: <s>${esc(show(f, a))}</s> → <b>${esc(show(f, b))}</b></div>`);
                });
                return out.join('');
            }
            $(document).on('click', '.history-concession', function() {
                $('#historyWho').text('· ' + ($(this).data('name') || ''));
                $('#historyBody').html('<div class="text-center py-4"><span class="spinner-border spinner-border-sm text-primary"></span></div>');
                histModal.show();
                $.get('get_concession_history.php', { id: $(this).data('id') }, function(r) {
                    if (!r || !r.success) { $('#historyBody').html('<div class="alert alert-danger mb-0">Could not load the history.</div>'); return; }
                    if (!r.data.length) { $('#historyBody').html('<div class="rm-empty py-4"><i class="bi bi-clock-history"></i>No changes recorded for this concession.</div>'); return; }
                    $('#historyBody').html('<ul class="cl-hist">' + r.data.map(x => {
                        const c = changes(x.old_values, x.new_values);
                        const act = String(x.action || '').replace(/^\w/, ch => ch.toUpperCase());
                        return `<li><div><b>${esc(act)}</b> <span class="w">· ${esc(x.formatted_date)} · ${esc(x.changed_by_name)}</span></div>${c ? `<div class="c">${c}</div>` : ''}</li>`;
                    }).join('') + '</ul>');
                }).fail(() => $('#historyBody').html('<div class="alert alert-danger mb-0">Could not load the history.</div>'));
            });
        })();
    </script>
</body>

</html>
