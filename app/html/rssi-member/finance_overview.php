<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/finance_overview.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Finance overview (Admin, or roles given it in the Access Panel): money in, money out, dues and bank run rate for a month,
 * a date range or an academic year, with CSV downloads of every transaction and of every bill / receipt link.
 * Rules are explained in util/finance_overview.php. Bank balances and settings: migrations/finance_overview.sql.
 * Dues, bank balances, settings and downloads go through finance_api.php.
 */
require_once __DIR__ . '/config/menu_config.php';
if (!fo_allowed($con, $role ?? null)) {
    http_response_code(403);
    exit('You do not have access to this page.');
}
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$inr = function ($n, int $dec = 0): string {   // Indian grouping: ₹12,34,567
    $neg = $n < 0; $n = abs((float)$n);
    $s = number_format($n, $dec, '.', '');
    [$int, $frac] = array_pad(explode('.', $s), 2, '');
    if (strlen($int) > 3) $int = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($int, 0, -3)) . ',' . substr($int, -3);
    return ($neg ? '−' : '') . '₹' . $int . ($frac !== '' ? '.' . $frac : '');
};

$ready = fo_ready($con);
$settings = fo_settings($con);
$P = fo_period($con, $_GET);
$feeFor = !empty($_GET['fee_for']);   // tick-box: fees by the month they are for (run rate always uses collection dates)
$data = fo_rows($con, $P['from'], $P['to'], $settings, $feeFor);
$rows = $data['rows'];
$S = fo_summarise($rows);
$bank = fo_bank($con);
$rrN = in_array((int)($_GET['rr'] ?? 3), [3, 6, 12], true) ? (int)($_GET['rr'] ?? 3) : 3;
$RR = fo_run_rate($con, $rrN, $bank['total'], $settings);
$cats = fo_cashflow_categories($con);
$months = fo_month_list($P['from'], $P['to']);
$chart = ['labels' => array_map(fn($m) => date(count($months) > 12 ? 'M y' : 'M Y', strtotime($m . '-01')), $months),
          'in' => array_map(fn($m) => round($S['months'][$m]['in'] ?? 0, 2), $months),
          'out' => array_map(fn($m) => round($S['months'][$m]['out'] ?? 0, 2), $months)];
// academic years to pick from: from 2019-2020 to next year
$ayNow = fo_ay_of(date('Y-m-d'));
$ays = [];
for ($y = (int)substr($ayNow, 0, 4) + 1; $y >= 2019; $y--) $ays[] = $y . '-' . ($y + 1);
$q = fn(array $extra = []) => http_build_query(array_filter(['mode' => $P['mode'], 'ym' => $P['mode'] === 'month' ? $P['ym'] : null,
    'from' => $P['mode'] === 'range' ? $P['from'] : null, 'to' => $P['mode'] === 'range' ? $P['to'] : null, 'ay' => $P['mode'] === 'ay' ? $P['ay'] : null, 'fee_for' => $feeFor ? 1 : null]) + $extra);
$docCount = array_sum(array_map(fn($r) => count($r['docs']), $rows));
// totals by source and category; single entries are fetched only when asked for (finance_api.php?action=rows)
$byCat = fo_by_category($rows);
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
        .fo-bar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px 12px; padding: 12px 16px; }
        .fo-seg { display: inline-flex; background: #eef1f5; border-radius: 10px; padding: 3px; }
        .fo-seg label { margin: 0; }
        .fo-seg input { display: none; }
        .fo-seg span { display: inline-block; padding: 6px 12px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: var(--rm-sub); cursor: pointer; }
        .fo-seg input:checked + span { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .fo-bar .form-control, .fo-bar .form-select { min-width: 150px; }
        .fo-bar .grow { flex: 1; }
        .fo-period { font-weight: 700; font-size: 1.02rem; color: #1f2937; }
        .rm-stats.fo6 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        @media (min-width: 1200px) { .rm-stats.fo6 { grid-template-columns: repeat(6, minmax(0, 1fr)); } }
        @media (max-width: 575px) { .rm-stats.fo6 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .rm-stat .v.in { color: #18794e; } .rm-stat .v.out { color: #b3261e; }
        .fo-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px 6px; flex-wrap: wrap; }
        .fo-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .fo-head .ui-sub { margin-left: auto; }
        .fo-grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .fo-grid { grid-template-columns: 1fr; } }
        .fo-chart { position: relative; height: 280px; padding: 0 12px 12px; }
        table.ui-t .src { display: inline-flex; align-items: center; gap: 6px; }
        table.ui-t tr.sub td { background: #fafbfc; font-weight: 700; }
        table.ui-t tr.off td { color: #9aa3af; }
        .fo-bar-in, .fo-bar-out { height: 6px; border-radius: 3px; display: block; margin-top: 4px; }
        .fo-bar-in { background: #8fd3ae; } .fo-bar-out { background: #f2a49d; }
        .fo-dues { display: grid; grid-template-columns: 1fr 1fr; gap: 0; }
        @media (max-width: 767px) { .fo-dues { grid-template-columns: 1fr; } }
        .fo-dues > div { padding: 4px 16px 14px; }
        .fo-dues > div + div { border-left: 1px solid var(--rm-line); }
        @media (max-width: 767px) { .fo-dues > div + div { border-left: 0; border-top: 1px solid var(--rm-line); } }
        .fo-dues li { display: flex; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid #eef1f5; font-size: .88rem; }
        .fo-dues li:last-child { border-bottom: 0; }
        .fo-dues li a { color: inherit; }
        .fo-dues li .amt { font-weight: 700; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .fo-run { padding: 4px 16px 16px; }
        .fo-run .big { font-size: 1.5rem; font-weight: 700; line-height: 1.2; }
        .fo-run .big.ok { color: #18794e; } .fo-run .big.warn { color: #b54708; } .fo-run .big.bad { color: #b3261e; }
        .fo-kv { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin: 12px 0; }
        .fo-kv div { background: #f6f8fb; border-radius: 10px; padding: 8px 10px; }
        .fo-kv .k { font-size: .72rem; color: var(--rm-sub); font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
        .fo-kv .v { font-weight: 700; font-variant-numeric: tabular-nums; }
        .fo-bank-form { display: grid; grid-template-columns: 140px minmax(0, 1fr) 150px; gap: 8px; }
        .fo-bank-form .note { grid-column: 1 / -1; }
        @media (max-width: 575px) { .fo-bank-form { grid-template-columns: 1fr 1fr; } }
        .fo-hist { max-height: 220px; overflow: auto; margin-top: 10px; }
        .fo-hist table.ui-t td, .fo-hist table.ui-t th { padding: 6px 8px; }
        .fo-tools { display: flex; gap: 8px; padding: 10px 16px; align-items: center; flex-wrap: wrap; }
        .fo-tools .form-control { max-width: 280px; }
        .fo-table { overflow-x: auto; }
        .fo-table td.docs a { margin-right: 6px; white-space: nowrap; }
        .fo-table td .meta { font-size: .76rem; color: var(--rm-sub); }
        .fo-more { padding: 10px 16px; text-align: center; }
        .fo-items { border: 0; background: none; padding: 0 3px; margin-left: 4px; color: #94a3b8; font-size: .95rem; line-height: 1; border-radius: 6px; vertical-align: middle; }
        .fo-items:hover, .fo-items:focus-visible { color: var(--rm-brand, #1a56c4); background: var(--rm-brand-soft, #e8f0fe); }
        table.fo-cat tr.fo-grp td { background: #fafbfc; font-weight: 700; color: #1f2937; }
        table.fo-cat td.fo-indent { padding-left: 30px; }
        .fo-dir { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; font-size: .8rem; margin-right: 4px; }
        .fo-dir.in { background: #e7f5ee; color: #18794e; } .fo-dir.out { background: #fdeceb; color: #b3261e; }
        .fo-amt.in { color: #18794e; } .fo-amt.out { color: #b3261e; }
        table.fo-cat tr[data-go], table.fo-cat tr[data-entries] { cursor: pointer; }
        table.fo-cat tr.cat td { font-weight: 400; }
        table.fo-cat tr.sel td { background: var(--rm-brand-soft, #e8f0fe) !important; }
        table.fo-cat td.ps-4 { padding-left: 34px !important; }
        .fo-set { padding: 4px 16px 16px; }
        .fo-set .cats { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 6px 0 10px; }
        .fo-set .cats label { font-size: .86rem; display: inline-flex; gap: 6px; align-items: center; }
        details.fo-how summary { cursor: pointer; font-weight: 600; padding: 12px 16px; list-style: none; }
        details.fo-how summary::-webkit-details-marker { display: none; }
        details.fo-how ul { margin: 0 16px 14px 34px; font-size: .86rem; color: #374151; }
        details.fo-how li { margin-bottom: 4px; }
        .fo-dl .dropdown-item small { color: var(--rm-sub); }
        .fo-skel { color: var(--rm-sub); font-size: .86rem; padding: 8px 0; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Finance overview</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item active">Finance overview</li></ol></nav>
        </div>

        <section class="section">
            <?php if (!$ready): ?>
                <div class="alert alert-warning py-2">Please run <code>migrations/finance_overview.sql</code>. Until then you can see and download everything, but bank balances and settings can't be saved.</div>
            <?php endif; ?>
            <?php if ($data['failed']): ?>
                <div class="alert alert-danger py-2">Couldn't read: <?= $h(implode(', ', array_map(fn($k) => $k === 'cashflow' ? 'Cash flow' : (FO_SOURCES[$k]['label'] ?? $k), $data['failed']))) ?>. Those rows are missing from the totals below.</div>
            <?php endif; ?>

            <!-- Period -->
            <form class="ui-card fo-bar mb-3" method="get" id="foPeriod">
                <div>
                    <div class="form-label">Period</div>
                    <div class="fo-seg" role="radiogroup" aria-label="Period type">
                        <label><input type="radio" name="mode" value="month" <?= $P['mode'] === 'month' ? 'checked' : '' ?>><span>Month</span></label>
                        <label><input type="radio" name="mode" value="range" <?= $P['mode'] === 'range' ? 'checked' : '' ?>><span>Date range</span></label>
                        <label><input type="radio" name="mode" value="ay" <?= $P['mode'] === 'ay' ? 'checked' : '' ?>><span>Academic year</span></label>
                    </div>
                </div>
                <div data-for="month"><label class="form-label" for="foYm">Month</label><input type="month" class="form-control" id="foYm" name="ym" value="<?= $h($P['ym']) ?>"></div>
                <div data-for="range"><label class="form-label" for="foFrom">From</label><input type="date" class="form-control" id="foFrom" name="from" value="<?= $h($P['from']) ?>"></div>
                <div data-for="range"><label class="form-label" for="foTo">To</label><input type="date" class="form-control" id="foTo" name="to" value="<?= $h($P['to']) ?>"></div>
                <div data-for="ay"><label class="form-label" for="foAy">Academic year</label>
                    <select class="form-select" id="foAy" name="ay"><?php foreach ($ays as $a): ?><option value="<?= $h($a) ?>" <?= $a === $P['ay'] ? 'selected' : '' ?>><?= $h($a) ?><?= $a === $ayNow ? ' (current)' : '' ?></option><?php endforeach; ?></select></div>
                <?php if ($rrN !== 3): ?><input type="hidden" name="rr" value="<?= $rrN ?>"><?php endif; ?>
                <div class="form-check align-self-center mb-2" title="Unticked: fees count on the day they were collected (matches the bank). Ticked: fees count in the month they were paid for (matches the Fee payments report).">
                    <input class="form-check-input" type="checkbox" id="foFeeFor" name="fee_for" value="1" <?= $feeFor ? 'checked' : '' ?>>
                    <label class="form-check-label" for="foFeeFor">Count fees by the month they are for</label>
                </div>
                <div><button class="btn btn-primary" type="submit"><i class="bi bi-arrow-right-circle"></i> Show</button></div>
                <div class="grow"></div>
                <div class="dropdown fo-dl">
                    <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download"></i> Download</button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><h6 class="dropdown-header"><?= $h($P['label']) ?></h6></li>
                        <li><a class="dropdown-item" href="finance_api.php?<?= $h($q(['action' => 'export', 'what' => 'all'])) ?>"><i class="bi bi-filetype-csv"></i> All transactions <small>(<?= count($rows) ?> rows)</small></a></li>
                        <li><a class="dropdown-item" href="finance_api.php?<?= $h($q(['action' => 'export', 'what' => 'docs'])) ?>"><i class="bi bi-link-45deg"></i> Document links <small>(<?= $docCount ?> links)</small></a></li>
                        <li><hr class="dropdown-divider"></li>
                        <?php foreach (FO_SOURCES as $k => $src): ?>
                            <li><a class="dropdown-item" href="finance_api.php?<?= $h($q(['action' => 'export', 'what' => $k])) ?>"><i class="bi <?= $src['icon'] ?>"></i> <?= $h($src['label']) ?> <small>(<?= $S['by'][$k]['all_n'] ?>)</small></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </form>

            <div class="d-flex align-items-baseline gap-2 mb-2 flex-wrap">
                <span class="fo-period"><?= $h($P['label']) ?></span>
                <?php if ($feeFor): ?><span class="rm-pill info" title="Fees are counted in the month they were paid for, like the Fee payments report. Everything else uses its own date.">Fees by month paid for</span><?php endif; ?>
                <span class="ui-sub"><?= $h(date('j M Y', strtotime($P['from']))) ?> to <?= $h(date('j M Y', strtotime($P['to']))) ?><?= $P['to'] > date('Y-m-d') ? ' · still running' : '' ?></span>
            </div>

            <!-- Headline -->
            <div class="rm-stats fo6">
                <div class="rm-stat"><i class="bi bi-arrow-down-circle"></i><div class="k">Money in</div><div class="v in"><?= $inr($S['in']) ?></div><div class="n"><?= array_sum(array_map(fn($k) => $S['by'][$k]['n'], array_keys(array_filter(FO_SOURCES, fn($s) => $s['kind'] === 'in')))) ?> entries</div></div>
                <div class="rm-stat"><i class="bi bi-arrow-up-circle"></i><div class="k">Money out</div><div class="v out"><?= $inr($S['out']) ?></div><div class="n"><?= array_sum(array_map(fn($k) => $S['by'][$k]['n'], array_keys(array_filter(FO_SOURCES, fn($s) => $s['kind'] === 'out')))) ?> entries</div></div>
                <div class="rm-stat hl"><i class="bi bi-plus-slash-minus"></i><div class="k">Net</div><div class="v"><?= $inr($S['net']) ?></div><div class="n"><?= $S['net'] >= 0 ? 'More came in than went out' : 'More went out than came in' ?></div></div>
                <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Owed to us</div><div class="v" id="foOwedUs">…</div><div class="n">As of today</div></div>
                <div class="rm-stat"><i class="bi bi-hourglass-bottom"></i><div class="k">We owe</div><div class="v" id="foWeOwe">…</div><div class="n">As of today</div></div>
                <div class="rm-stat"><i class="bi bi-bank"></i><div class="k">Bank balance</div><div class="v"><?= $bank['total'] !== null ? $inr($bank['total']) : '–' ?></div>
                    <div class="n"><?php if ($bank['total'] === null): ?>Not entered yet<?php elseif ($RR['months'] !== null): ?>Lasts about <?= $h(number_format($RR['months'], 1)) ?> months<?php elseif ($RR['burn'] <= 0): ?>Growing at the current pace<?php endif; ?></div></div>
            </div>
            <?php if ($S['left_out']): ?>
                <p class="ui-sub mt-n2 mb-3"><i class="bi bi-info-circle"></i> <?= $S['left_out'] ?> entries (<?= $inr($S['left_out_amt']) ?>) are listed but not added to the totals: other-currency donations, or cash flow categories left out in the settings below.</p>
            <?php endif; ?>

            <!-- Chart + by source -->
            <div class="fo-grid mb-3">
                <div class="ui-card">
                    <div class="fo-head"><h2>Month by month</h2><span class="ui-sub">Counted entries only</span></div>
                    <div class="fo-chart"><canvas id="foChart" aria-label="Money in and out by month"></canvas></div>
                </div>
                <div class="ui-card">
                    <div class="fo-head"><h2>By source</h2></div>
                    <table class="ui-t">
                        <thead><tr><th>Source</th><th class="num">Entries</th><th class="num">Amount</th></tr></thead>
                        <tbody>
                            <?php foreach (['in' => 'Money in', 'out' => 'Money out'] as $kind => $title):
                                $tot = $S[$kind]; ?>
                                <tr class="sub"><td><?= $title ?></td><td></td><td class="num"><?= $inr($tot) ?></td></tr>
                                <?php foreach (FO_SOURCES as $k => $src): if ($src['kind'] !== $kind) continue;
                                    $b = $S['by'][$k]; $off = false; ?>
                                    <tr class="<?= $off ? 'off' : '' ?>">
                                        <td><span class="src"><i class="bi <?= $src['icon'] ?>"></i> <?= $h($src['label']) ?></span><?php if (in_array($k, ['fees', 'emart', 'cashflow_in'], true) && $b['all_n']): ?> <button type="button" class="fo-items" data-items="<?= $k ?>" title="See the items behind this amount" aria-label="See the items behind <?= $h($src['label']) ?>"><i class="bi bi-box-seam"></i></button><?php endif; ?>
                                            <span class="fo-bar-<?= $kind ?>" style="width: <?= $tot > 0 ? round(100 * $b['amount'] / $tot) : 0 ?>%"></span></td>
                                        <?php if ($off): ?>
                                            <td class="num"><?= $b['all_n'] ?></td>
                                            <td class="num" title="Not added – already inside Fees and Cash flow in"><s><?= $inr($b['all_amt']) ?></s></td>
                                        <?php else: ?>
                                            <td class="num"><?= $b['n'] ?><?= $b['all_n'] > $b['n'] ? ' <span class="ui-sub">+' . ($b['all_n'] - $b['n']) . ' not counted</span>' : '' ?></td>
                                            <td class="num"><?= $inr($b['amount']) ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if ($data['foreign']): ?>
                        <div class="ui-sub px-3 py-2">Also approved in other currencies (not in the totals):
                            <?php $fx = []; foreach ($data['foreign'] as $f) $fx[$f['currency']] = ($fx[$f['currency']] ?? 0) + $f['amount'];
                            echo $h(implode(' · ', array_map(fn($c, $a) => $c . ' ' . number_format($a, 2), array_keys($fx), $fx))); ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Dues + run rate -->
            <div class="fo-grid mb-3">
                <div class="ui-card">
                    <div class="fo-head"><h2>Dues</h2><span class="ui-sub">As things stand today, whatever the period above</span></div>
                    <div class="fo-dues" id="foDues">
                        <div><div class="ui-sec">Owed to us</div><div class="fo-skel">Working out…</div></div>
                        <div><div class="ui-sec">We owe</div><div class="fo-skel">Working out…</div></div>
                    </div>
                </div>
                <div class="ui-card">
                    <div class="fo-head"><h2>Bank balance and run rate</h2>
                        <form method="get" class="ms-auto d-flex align-items-center gap-2">
                            <?php foreach (['mode', 'ym', 'from', 'to', 'ay'] as $f) if (isset($_GET[$f])) echo '<input type="hidden" name="' . $f . '" value="' . $h($_GET[$f]) . '">'; ?>
                            <label class="ui-sub" for="foRr">Average of the last</label>
                            <select class="form-select form-select-sm" id="foRr" name="rr" onchange="this.form.submit()" style="width:auto">
                                <?php foreach ([3, 6, 12] as $n): ?><option value="<?= $n ?>" <?= $n === $rrN ? 'selected' : '' ?>><?= $n ?> months</option><?php endforeach; ?>
                            </select>
                        </form>
                    </div>
                    <div class="fo-run">
                        <?php if ($bank['total'] === null): ?>
                            <div class="big">Add a bank balance</div>
                            <div class="ui-sub">Type in today's balance below to see how many months it lasts at the current pace.</div>
                        <?php elseif ($RR['months'] !== null): $cls = $RR['months'] >= 6 ? 'ok' : ($RR['months'] >= 3 ? 'warn' : 'bad'); ?>
                            <div class="big <?= $cls ?>">About <?= $h(number_format($RR['months'], 1)) ?> months</div>
                            <div class="ui-sub"><?= $inr($bank['total']) ?> in the bank (as of <?= $h(date('j M Y', strtotime($bank['as_of']))) ?>), going down by about <?= $inr($RR['burn']) ?> a month – lasts until around <?= $h($RR['until']) ?>.</div>
                        <?php else: ?>
                            <div class="big ok">Balance is growing</div>
                            <div class="ui-sub">On average <?= $inr(-$RR['burn']) ?> more comes in than goes out each month. <?php if ($RR['avg_out_only']): ?>With no money coming in at all, <?= $inr($bank['total']) ?> would cover about <?= $h(number_format($RR['avg_out_only'], 1)) ?> months of spending.<?php endif; ?></div>
                        <?php endif; ?>
                        <div class="fo-kv">
                            <div><div class="k">In / month</div><div class="v"><?= $inr($RR['avg_in']) ?></div></div>
                            <div><div class="k">Out / month</div><div class="v"><?= $inr($RR['avg_out']) ?></div></div>
                            <div><div class="k">Net / month</div><div class="v"><?= $inr(-$RR['burn']) ?></div></div>
                        </div>
                        <div class="ui-sub mb-2">Average of <?= $h(date('M Y', strtotime($RR['from']))) ?> – <?= $h(date('M Y', strtotime($RR['to']))) ?> (complete months only). Dues aren't included.</div>
                        <?php if (count($bank['accounts']) > 1): ?>
                            <div class="ui-sub mb-2"><?= $h(implode(' · ', array_map(fn($a) => $a['account_name'] . ' ' . $inr($a['amount']) . ' (' . date('j M', strtotime($a['as_of'])) . ')', $bank['accounts']))) ?></div>
                        <?php endif; ?>
                        <?php if ($ready): ?>
                            <form class="fo-bank-form" id="foBankForm">
                                <input type="date" class="form-control" name="as_of" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required aria-label="Balance date">
                                <input type="text" class="form-control" name="account_name" list="foAccounts" placeholder="Account (e.g. Main account)" value="<?= $h($bank['accounts'][0]['account_name'] ?? 'Main account') ?>" aria-label="Account">
                                <input type="text" class="form-control" name="amount" inputmode="decimal" placeholder="Balance ₹" required aria-label="Balance in rupees">
                                <input type="text" class="form-control note" name="note" placeholder="Note (optional), e.g. from bank statement" aria-label="Note">
                                <button class="btn btn-primary" type="submit" style="grid-column: 1 / -1"><i class="bi bi-plus-lg"></i> Save balance</button>
                            </form>
                            <datalist id="foAccounts"><?php foreach ($bank['accounts'] as $a): ?><option value="<?= $h($a['account_name']) ?>"><?php endforeach; ?></datalist>
                            <?php if ($bank['history']): ?>
                                <div class="fo-hist">
                                    <table class="ui-t">
                                        <thead><tr><th>Date</th><th>Account</th><th class="num">Balance</th><th>Entered by</th><th></th></tr></thead>
                                        <tbody>
                                            <?php foreach ($bank['history'] as $b): ?>
                                                <tr><td><?= $h(date('j M Y', strtotime($b['as_of']))) ?></td><td><?= $h($b['account_name']) ?><?= $b['note'] ? '<div class="ui-sub">' . $h($b['note']) . '</div>' : '' ?></td>
                                                    <td class="num"><?= $inr($b['amount'], 2) ?></td><td class="ui-sub"><?= $h($b['who']) ?></td>
                                                    <td><button type="button" class="btn btn-sm btn-link text-danger p-0" data-del="<?= (int)$b['id'] ?>" title="Remove this entry" aria-label="Remove"><i class="bi bi-x-circle"></i></button></td></tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Transactions: a tab per source with its breakdown; entries only on request -->
            <div class="ui-card mb-3">
                <div class="fo-head"><h2>Transactions</h2><span class="ui-sub"><?= count($rows) ?> entries in this period · <?= $docCount ?> document links</span></div>
                <div class="ui-tabs" id="foTabs" role="tablist">
                    <button type="button" class="on" data-tab="">All<span class="cnt"><?= count($rows) ?></span></button>
                    <?php foreach (FO_SOURCES as $k => $src): if (empty($byCat[$k])) continue; ?>
                        <button type="button" data-tab="<?= $k ?>"><?= $h($src['label']) ?><span class="cnt"><?= $S['by'][$k]['all_n'] ?></span></button>
                    <?php endforeach; ?>
                </div>
                <!-- All: one line per source -->
                <div class="fo-pane" data-pane="">
                    <table class="ui-t fo-cat">
                        <thead><tr><th>Source</th><th class="num">Entries</th><th class="num">Amount</th><th></th></tr></thead>
                        <tbody>
                            <?php $any = false; foreach (['in' => 'Money in', 'out' => 'Money out'] as $kind => $title):
                                $ks = array_filter(array_keys(FO_SOURCES), fn($k) => FO_SOURCES[$k]['kind'] === $kind && !empty($byCat[$k]));
                                if (!$ks) continue; $any = true; ?>
                                <tr class="fo-grp"><td><i class="bi <?= $kind === 'in' ? 'bi-arrow-down-left' : 'bi-arrow-up-right' ?> fo-dir <?= $kind ?>"></i> <?= $title ?></td><td class="num"><?= array_sum(array_map(fn($k) => $S['by'][$k]['all_n'], $ks)) ?></td><td class="num fo-amt <?= $kind ?>"><?= $inr($S[$kind]) ?></td><td></td></tr>
                                <?php foreach ($ks as $k): $src = FO_SOURCES[$k]; $b = $S['by'][$k]; ?>
                                    <tr data-go="<?= $k ?>" tabindex="0" title="Open the <?= $h($src['label']) ?> tab">
                                        <td class="fo-indent"><span class="src"><i class="bi <?= $src['icon'] ?>"></i> <?= $h($src['label']) ?></span></td>
                                        <td class="num"><?= $b['all_n'] ?></td>
                                        <td class="num"><?= $inr($b['amount']) ?></td>
                                        <td class="num"><i class="bi bi-chevron-right ui-sub"></i></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <?php if ($any): ?>
                                <tr class="sub"><td>Net (in − out)</td><td></td><td class="num"><?= $inr($S['net']) ?></td><td></td></tr>
                            <?php else: ?>
                                <tr><td colspan="4"><div class="rm-empty">No money in or out recorded for this period.</div></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <!-- One tab per source: breakdown by category, then entries if asked -->
                <?php foreach (FO_SOURCES as $k => $src): if (empty($byCat[$k])) continue; $b = $S['by'][$k]; ?>
                    <div class="fo-pane" data-pane="<?= $k ?>" hidden>
                        <div class="fo-tools">
                            <span><b><?= $h($src['label']) ?></b> · <?= $b['all_n'] ?> entries · <?= $inr($b['amount']) ?></span>
                            <button type="button" class="btn btn-sm btn-primary ms-auto" data-entries="<?= $k ?>" data-cat=""><i class="bi bi-list-ul"></i> Show entries</button>
                        </div>
                        <table class="ui-t fo-cat">
                            <thead><tr><th>Category</th><th class="num">Entries</th><th class="num">Amount</th><th class="num">Share</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($byCat[$k] as $cname => [$n, $amt, $offN, $offAmt]): ?>
                                    <tr class="<?= $n ? '' : 'off' ?>" data-entries="<?= $k ?>" data-cat="<?= $h($cname) ?>" tabindex="0" title="Show these entries">
                                        <td><?= $h($cname) ?><?= $offN ? ' <span class="ui-sub">· ' . $offN . ' not counted (' . $inr($offAmt) . ')</span>' : '' ?></td>
                                        <td class="num"><?= $n + $offN ?></td>
                                        <td class="num"><?= $inr($amt) ?></td>
                                        <td class="num" style="width:150px"><?php $pc = $b['amount'] > 0 ? round(100 * $amt / $b['amount']) : 0; ?><span class="ui-sub"><?= $pc ?>%</span><span class="fo-bar-<?= $src['kind'] ?>" style="width: <?= $pc ?>%; margin-left:auto"></span></td>
                                        <td class="num"><i class="bi bi-chevron-right ui-sub"></i></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
                <div id="foEntries" hidden>
                    <div class="fo-tools border-top">
                        <button type="button" class="btn btn-sm btn-light" id="foBack" hidden><i class="bi bi-arrow-left"></i> All names</button>
                        <b id="foEntTitle"></b>
                        <input type="search" class="form-control form-control-sm" id="foSearch" placeholder="Search name, reference…" aria-label="Search entries">
                        <span class="ui-sub" id="foShown"></span>
                        <a class="btn btn-sm btn-outline-secondary ms-auto" id="foTabDl" href="#"><i class="bi bi-download"></i> Download</a>
                        <button type="button" class="btn btn-sm btn-light" id="foEntClose"><i class="bi bi-x-lg"></i> Hide entries</button>
                    </div>
                    <div class="fo-table" id="foGroupWrap" hidden>
                        <table class="ui-t fo-cat">
                            <thead><tr><th>Name / details</th><th class="num">Entries</th><th class="num">Amount</th><th class="num">Share</th><th></th></tr></thead>
                            <tbody id="foGroups"></tbody>
                        </table>
                    </div>
                    <div class="fo-table" id="foListWrap">
                        <table class="ui-t">
                            <thead><tr><th>Date</th><th>Source</th><th>Category</th><th>Name / details</th><th>Reference</th><th class="num">Amount</th><th>Documents</th></tr></thead>
                            <tbody id="foRows"></tbody>
                        </table>
                    </div>
                    <div class="fo-more" id="foMore" hidden><button type="button" class="btn btn-sm btn-light">Show more</button></div>
                </div>
            </div>

            <!-- Settings -->
            <div class="ui-card mb-3">
                <div class="fo-head"><h2>What counts in the totals</h2><?php if ($settings['updated_at']): ?><span class="ui-sub">Last changed <?= $h(date('j M Y', strtotime($settings['updated_at']))) ?></span><?php endif; ?></div>
                <form class="fo-set" id="foSettings">
                    <div class="ui-sub">Tick cash flow categories that are <b>already counted</b> in another source (for example a "Fees" or "Salary" category), so they aren't counted twice. They stay in the list and downloads.</div>
                    <?php foreach (['earning' => 'Cash flow in', 'expense' => 'Cash flow out'] as $t => $title): $list = array_filter($cats, fn($c) => $c['type'] === $t); if (!$list) continue; ?>
                        <div class="ui-sec mb-1"><?= $title ?> – leave out</div>
                        <div class="cats"><?php foreach ($list as $c): ?><label><input type="checkbox" name="excluded[]" value="<?= $h($c['name']) ?>" <?= in_array($c['name'], $settings['excluded'], true) ? 'checked' : '' ?> <?= $ready ? '' : 'disabled' ?>> <?= $h($c['name']) ?></label><?php endforeach; ?></div>
                    <?php endforeach; ?>
                    <div class="ui-sub my-2"><i class="bi bi-shop"></i> e-Mart is counted without overlap: items set up as cash-flow items stay in Cash flow in, the rest of each paid order shows under e-Mart (and not under Fees).</div>
                    <button class="btn btn-primary btn-sm" type="submit" <?= $ready ? '' : 'disabled' ?>>Save</button>
                </form>
            </div>

            <div class="ui-card mb-4">
                <details class="fo-how">
                    <summary><i class="bi bi-question-circle"></i> How the numbers are worked out</summary>
                    <ul>
                        <li><b>Donations</b>: approved donations in rupees, on the bank receipt date (or the donation date if that is empty).</li>
                        <li><b>Fees</b>: fee payments, on the day they were collected – except payments made by e-Mart orders, which show under e-Mart.</li>
                        <li><b>Cash flow</b>: money in and out from the Cashflow page, on its date, except categories left out above.</li>
                        <li><b>e-Mart</b>: paid orders, without their cash-flow items – those are already in Cash flow in ("eMart Purchase …"). Free orders bring no money.</li>
                        <li><b>Salary</b>: net pay (earnings − deductions) on each payslip. It counts on the last day of the payslip's month, as the portal doesn't record the payment day.</li>
                        <li><b>Third party</b>: requests marked Paid or Closed (and not failed), on the payment date.</li>
                        <li><b>Reimbursement</b>: approved amount of settled claims, on the transfer date.</li>
                        <li><b>Dues</b> are as of today: fees still owed (same as Fee collection), donations waiting for review, approved claims not paid, claims under review and third-party requests waiting for payment.</li>
                        <li><b>Run rate</b>: average money in and out over the last complete months, and how long the latest bank balance lasts at that pace.</li>
                    </ul>
                </details>
            </div>
        </section>
    </main>

    <div class="modal fade" id="foItemsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="foItemsTitle">Items</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body p-0" id="foItemsBody"></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const SRC = <?= json_encode(FO_SOURCES, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const CHART = <?= json_encode($chart) ?>;
            const Q = <?= json_encode($q(['action' => 'export'])) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const inr = n => (n < 0 ? '−' : '') + '₹' + Math.abs(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
            const inr0 = n => (n < 0 ? '−' : '') + '₹' + Math.abs(Math.round(n)).toLocaleString('en-IN');
            const dt = d => new Date(d + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
            const $ = id => document.getElementById(id);

            // period inputs: show only the ones for the chosen type
            const form = $('foPeriod');
            const syncMode = () => {
                const m = form.querySelector('input[name=mode]:checked').value;
                form.querySelectorAll('[data-for]').forEach(el => {
                    const on = el.dataset.for === m;
                    el.hidden = !on;
                    el.querySelectorAll('input, select').forEach(i => i.disabled = !on);
                });
            };
            form.querySelectorAll('input[name=mode]').forEach(r => r.addEventListener('change', syncMode));
            syncMode();

            // chart
            if (window.Chart && $('foChart')) {
                new Chart($('foChart'), {
                    data: {
                        labels: CHART.labels,
                        datasets: [
                            { type: 'bar', label: 'Money in', data: CHART.in, backgroundColor: '#5cb88a', borderRadius: 4, maxBarThickness: 28 },
                            { type: 'bar', label: 'Money out', data: CHART.out, backgroundColor: '#e8776c', borderRadius: 4, maxBarThickness: 28 },
                            { type: 'line', label: 'Net', data: CHART.in.map((v, i) => +(v - CHART.out[i]).toFixed(2)), borderColor: '#3567d6', backgroundColor: '#3567d6', tension: .25, pointRadius: 3 }
                        ]
                    },
                    options: {
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + inr0(c.parsed.y) } } },
                        scales: { y: { ticks: { callback: v => Math.abs(v) >= 1e5 ? '₹' + (v / 1e5).toFixed(1) + 'L' : Math.abs(v) >= 1e3 ? '₹' + Math.round(v / 1e3) + 'k' : '₹' + v } }, x: { grid: { display: false } } }
                    }
                });
            }

            // entries: fetched only when someone asks for a source or category
            // a category opens grouped by name (vendor, student, person; for cash flow the note), and a name opens its entries
            let ROWS = [], cur = null, shown = 0, mode = 'list', group = null, title = '';
            const PAGE = 50;
            const gkey = r => (r[0].startsWith('cashflow') ? (r[7] || '').replace(/\s*\|\s*Buyer:.*$/i, '').replace(/\s*\(category left out of totals\)$/, '').trim() : '') || r[5] || '(no name)';
            const list = () => {
                const q = $('foSearch').value.trim().toLowerCase();
                return ROWS.filter(r => (group === null || gkey(r) === group) && (!q || [r[4], r[5], r[6], r[7], r[8], String(r[2])].join(' ').toLowerCase().includes(q)));
            };
            const drawGroups = () => {
                const q = $('foSearch').value.trim().toLowerCase(), G = {};
                ROWS.forEach(r => { const k = gkey(r); G[k] = G[k] || [k, 0, 0, 0]; G[k][1]++; if (r[3]) G[k][2] += r[2]; else G[k][3]++; });
                const L = Object.values(G).filter(g => !q || g[0].toLowerCase().includes(q)).sort((a, b) => b[2] - a[2] || b[1] - a[1]);
                const tot = L.reduce((a, g) => a + g[2], 0);
                $('foGroups').innerHTML = L.length ? L.map(g => {
                    const pc = tot > 0 ? Math.round(100 * g[2] / tot) : 0;
                    return `<tr data-group="${esc(g[0])}" tabindex="0" title="Show these entries"><td>${esc(g[0])}${g[3] ? ` <span class="ui-sub">· ${g[3]} not counted</span>` : ''}</td><td class="num">${g[1]}</td><td class="num">${esc(inr(g[2]))}</td>
                        <td class="num" style="width:150px"><span class="ui-sub">${pc}%</span><span class="fo-bar-${SRC[ROWS[0][0]].kind}" style="width:${pc}%;margin-left:auto"></span></td><td class="num"><i class="bi bi-chevron-right ui-sub"></i></td></tr>`;
                }).join('') : '<tr><td colspan="5"><div class="rm-empty">No names match.</div></td></tr>';
                $('foShown').textContent = L.length ? `${L.length} names · total ${inr0(tot)}` : '';
            };
            const view = m => {
                mode = m;
                $('foGroupWrap').hidden = m !== 'groups'; $('foListWrap').hidden = m === 'groups';
                $('foBack').hidden = !(m === 'list' && group !== null);
                $('foEntTitle').textContent = title + (m === 'list' && group !== null ? ' · ' + group : '');
                $('foSearch').placeholder = m === 'groups' ? 'Search names…' : 'Search name, reference…';
                if (m === 'groups') { $('foMore').hidden = true; drawGroups(); } else draw(false);
            };
            $('foGroups').addEventListener('click', e => { const tr = e.target.closest('[data-group]'); if (!tr) return; group = tr.dataset.group; $('foSearch').value = ''; view('list'); });
            $('foGroups').addEventListener('keydown', e => { const tr = e.target.closest('[data-group]'); if (tr && e.key === 'Enter') { group = tr.dataset.group; $('foSearch').value = ''; view('list'); } });
            $('foBack').addEventListener('click', () => { group = null; $('foSearch').value = ''; view('groups'); });
            const rowHtml = r => {
                const s = SRC[r[0]];
                const docs = (r[10] || []).map(d => `<a href="${esc(d[1])}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i>${esc(d[0])}</a>`).join('');
                return `<tr class="${r[3] ? '' : 'off'}"><td>${esc(dt(r[1]))}</td>
                    <td><span class="src"><i class="bi ${s.icon}"></i>${esc(s.label)}</span></td>
                    <td>${esc(r[4])}</td>
                    <td>${esc(r[5] || '')}${r[7] ? `<div class="meta">${esc(r[7])}</div>` : ''}</td>
                    <td><a href="${esc(r[9])}" target="_blank" rel="noopener">${esc(r[6])}</a>${r[8] ? `<div class="meta">${esc(r[8])}</div>` : ''}</td>
                    <td class="num" style="color:${s.kind === 'in' ? '#18794e' : '#b3261e'}">${s.kind === 'in' ? '+' : '−'}${esc(inr(r[2]))}${r[3] ? '' : '<div class="meta">not counted</div>'}</td>
                    <td class="docs">${docs || '<span class="meta">–</span>'}</td></tr>`;
            };
            const draw = (more) => {
                const L = list();
                shown = more ? Math.min(L.length, shown + PAGE) : Math.min(L.length, PAGE);
                $('foRows').innerHTML = L.length ? L.slice(0, shown).map(rowHtml).join('') : '<tr><td colspan="7"><div class="rm-empty">No entries match.</div></td></tr>';
                const tot = L.filter(r => r[3]).reduce((a, r) => a + r[2], 0);
                $('foShown').textContent = L.length ? `Showing ${shown} of ${L.length} · total ${inr0(tot)}` : '';
                $('foMore').hidden = shown >= L.length;
            };
            const openEntries = (src, cat, tr) => {
                const key = src + '|' + cat;
                document.querySelectorAll('.fo-cat tr.sel').forEach(x => x.classList.remove('sel'));
                tr.classList.add('sel');
                $('foEntries').hidden = false;
                title = SRC[src].label + (cat ? ' · ' + cat : '');
                group = null;
                const want = cat ? 'groups' : 'list';
                $('foTabDl').href = 'finance_api.php?' + Q + '&what=' + src;
                $('foSearch').value = '';
                if (cur === key) { view(want); return; }
                $('foGroupWrap').hidden = true; $('foListWrap').hidden = false; $('foBack').hidden = true; $('foEntTitle').textContent = title;
                cur = key;
                $('foRows').innerHTML = '<tr><td colspan="7"><div class="fo-skel">Loading entries…</div></td></tr>';
                $('foShown').textContent = ''; $('foMore').hidden = true;
                fetch('finance_api.php?' + Q.replace('action=export', 'action=rows') + '&src=' + encodeURIComponent(src) + '&cat=' + encodeURIComponent(cat), { credentials: 'same-origin', cache: 'no-store' })
                    .then(r => r.json())
                    .then(d => { if (cur !== key) return; if (!d.ok) throw new Error(d.message); ROWS = d.rows; view(want); })
                    .catch(() => { if (cur === key) { cur = null; $('foRows').innerHTML = '<tr><td colspan="7"><div class="fo-skel">Couldn\'t load the entries. Please try again.</div></td></tr>'; } });
                $('foEntries').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            };
            const closeEntries = () => { $('foEntries').hidden = true; document.querySelectorAll('.fo-cat tr.sel').forEach(x => x.classList.remove('sel')); };
            const showTab = key => {
                $('foTabs').querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('on', x.dataset.tab === key));
                document.querySelectorAll('.fo-pane').forEach(p => p.hidden = p.dataset.pane !== key);
                closeEntries();
            };
            $('foTabs').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) showTab(b.dataset.tab); });
            document.querySelectorAll('[data-go]').forEach(tr => {
                tr.addEventListener('click', () => showTab(tr.dataset.go));
                tr.addEventListener('keydown', e => { if (e.key === 'Enter') showTab(tr.dataset.go); });
            });
            document.querySelectorAll('[data-entries]').forEach(el => {
                const go = () => openEntries(el.dataset.entries, el.dataset.cat, el);
                el.addEventListener('click', go);
                if (el.tagName === 'TR') el.addEventListener('keydown', e => { if (e.key === 'Enter') go(); });
            });
            $('foEntClose').addEventListener('click', closeEntries);
            let t;
            $('foSearch').addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => mode === 'groups' ? drawGroups() : draw(false), 150); });
            $('foMore').querySelector('button').addEventListener('click', () => draw(true));

            // items behind e-Mart / Cash flow in (pop-up, fetched on click)
            const itemsModal = () => window.bootstrap ? bootstrap.Modal.getOrCreateInstance($('foItemsModal')) : null;
            const table = (head, rows, foot, num) => `<table class="ui-t"><thead><tr>${head.map((x, i) => `<th class="${(num ? num.includes(i) : i) ? 'num' : ''}">${x}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody>${foot ? `<tfoot>${foot}</tfoot>` : ''}</table>`;
            document.querySelectorAll('[data-items]').forEach(b => b.addEventListener('click', e => {
                e.stopPropagation();
                const src = b.dataset.items;
                $('foItemsTitle').textContent = SRC[src].label + (src === 'fees' ? ' – other months' : ' – items');
                $('foItemsBody').innerHTML = '<div class="fo-skel p-3">Loading…</div>';
                const m = itemsModal(); if (m) m.show();
                fetch('finance_api.php?' + Q.replace('action=export', 'action=items') + '&src=' + src, { credentials: 'same-origin', cache: 'no-store' })
                    .then(r => r.json())
                    .then(d => {
                        if (!d.ok) throw new Error(d.message);
                        let h = `<div class="ui-sub px-3 pt-3">${esc(d.label)}</div>`;
                        if (src === 'fees') {
                            h += `<div class="px-3 pt-1 pb-2">${d.fee_for
                                ? 'Fees <b>for</b> months in this period that were <b>collected outside</b> it.'
                                : 'Fees <b>collected</b> in this period that were <b>for another month</b> (old dues paid now, or paid in advance).'}</div>`;
                            if (!d.n) { h += '<div class="rm-empty m-3">None – every fee here belongs to this period.</div>'; $('foItemsBody').innerHTML = h; return; }
                            h += '<div class="ui-sec px-3">By month paid for</div>' + table(['Month paid for', 'Payments', 'Amount'],
                                d.by_month.map(m => `<tr><td>${esc(m[0])}</td><td class="num">${m[1]}</td><td class="num">${esc(inr(m[2]))}</td></tr>`),
                                `<tr class="sub"><td>Total</td><td class="num">${d.n}</td><td class="num">${esc(inr(d.total))}</td></tr>`);
                            h += '<div class="ui-sec px-3">Payments</div>' + table(['Student', 'For', 'Category', 'Amount', 'Collected'],
                                d.rows.map(r => `<tr><td>${esc(r[1] || '–')}<div class="ui-sub">${esc(r[0])}</div></td><td>${esc(r[2])}</td><td>${esc(r[3])}</td><td class="num">${esc(inr(r[4]))}</td><td>${r[5] ? esc(dt(r[5])) : '–'}<div class="ui-sub">${esc(r[6] || '')}</div></td></tr>`), null, [3]);
                            $('foItemsBody').innerHTML = h;
                            return;
                        }
                        const qty = i => i[2] === null ? '<span class="ui-sub">–</span>' : esc((+i[2]).toLocaleString('en-IN') + ' ' + i[1]);
                        if (d.items.length) h += (src === 'cashflow_in' ? '<div class="ui-sec px-3">e-Mart items</div>' : '')
                            + table(['Item', 'Quantity sold'], d.items.map(i => `<tr><td>${esc(i[0])}</td><td class="num">${qty(i)}</td></tr>`));
                        if (d.categories.length) h += '<div class="ui-sec px-3">Other entries, by category</div><ul class="px-3 mx-3 mb-2">' + d.categories.map(c => `<li>${esc(c)}</li>`).join('') + '</ul>';
                        if (!d.items.length && !d.categories.length) h += '<div class="rm-empty m-3">Nothing in this period.</div>';
                        if (src === 'emart') h += '<div class="ui-sub px-3 py-2">Items set up as cash-flow items are listed under Cash flow in.</div>';
                        $('foItemsBody').innerHTML = h;
                    })
                    .catch(() => { $('foItemsBody').innerHTML = '<div class="fo-skel p-3">Couldn\'t load the items. Please try again.</div>'; });
            }));

            // dues (worked out separately, so the page opens quickly)
            const duesList = items => items.length ? '<ul class="list-unstyled mb-0">' + items.map(i =>
                `<li><a href="${esc(i.link)}">${esc(i.label)} <span class="ui-sub">· ${i.n} ${esc(i.unit)}</span></a><span class="amt">${esc(inr0(i.amount))}</span></li>`).join('') + '</ul>' : '<div class="fo-skel">Nothing owed.</div>';
            fetch('finance_api.php?action=dues', { credentials: 'same-origin', cache: 'no-store' })
                .then(r => r.json())
                .then(d => {
                    if (!d.ok) throw new Error(d.message || 'failed');
                    $('foOwedUs').textContent = inr0(d.to_us_total);
                    $('foWeOwe').textContent = inr0(d.by_us_total);
                    const box = $('foDues').children;
                    box[0].innerHTML = '<div class="ui-sec">Owed to us · ' + esc(inr0(d.to_us_total)) + '</div>' + duesList(d.to_us);
                    box[1].innerHTML = '<div class="ui-sec">We owe · ' + esc(inr0(d.by_us_total)) + '</div>' + duesList(d.by_us);
                    if (d.failed && d.failed.length) box[0].insertAdjacentHTML('beforeend', '<div class="text-danger small mt-2">Couldn\'t work out: ' + esc(d.failed.join(', ')) + '</div>');
                })
                .catch(() => {
                    $('foOwedUs').textContent = '–'; $('foWeOwe').textContent = '–';
                    $('foDues').innerHTML = '<div class="fo-skel px-3">Couldn\'t work out the dues right now. Please reload the page.</div>';
                });

            // bank balance + settings
            const post = (action, body) => fetch('finance_api.php?action=' + action, { method: 'POST', credentials: 'same-origin', headers: { 'X-Finance': '1' }, body })
                .then(r => r.json().catch(() => ({ ok: false, message: 'Unexpected answer from the server.' })));
            const bf = $('foBankForm');
            if (bf) bf.addEventListener('submit', e => {
                e.preventDefault();
                const btn = bf.querySelector('button'); btn.disabled = true;
                post('bank_add', new FormData(bf)).then(d => { if (d.ok) location.reload(); else { alert(d.message); btn.disabled = false; } });
            });
            document.querySelectorAll('[data-del]').forEach(b => b.addEventListener('click', () => {
                if (!confirm('Remove this bank balance entry?')) return;
                const f = new FormData(); f.append('id', b.dataset.del);
                post('bank_delete', f).then(d => { if (d.ok) location.reload(); else alert(d.message); });
            }));
            const sf = $('foSettings');
            if (sf) sf.addEventListener('submit', e => {
                e.preventDefault();
                const btn = sf.querySelector('button[type=submit]'); btn.disabled = true;
                post('settings', new FormData(sf)).then(d => { if (d.ok) location.reload(); else { alert(d.message); btn.disabled = false; } });
            });
        })();
    </script>
</body>

</html>
