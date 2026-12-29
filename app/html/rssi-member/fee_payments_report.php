<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Fee payments report: fee payments recorded FOR a range of months (the month and year a payment was made for –
 * fee_payments.month / academic_year – not the day it was collected), with filters for student and fee category.
 * Same rule as before: a payment counts when its (year, month) is inside From – To; years in between count whole.
 * Totals, month-wise and category-wise figures all come from the same rows, so they always add up.
 * ?export=csv downloads the list.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$inr = function ($n, int $dec = 2): string {   // ₹12,34,567.00
    $neg = $n < 0; $n = abs((float)$n);
    [$int, $frac] = array_pad(explode('.', number_format($n, $dec, '.', '')), 2, '');
    if (strlen($int) > 3) $int = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($int, 0, -3)) . ',' . substr($int, -3);
    return ($neg ? '−' : '') . '₹' . $int . ($frac !== '' ? '.' . $frac : '');
};
$MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

$isYm = fn($v) => is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v);
$from_month = $isYm($_GET['from_month'] ?? '') ? $_GET['from_month'] : '';
$to_month = $isYm($_GET['to_month'] ?? '') ? $_GET['to_month'] : '';
if ($from_month && $to_month && $from_month > $to_month) [$from_month, $to_month] = [$to_month, $from_month];
$student_id = trim((string)($_GET['student_id'] ?? ''));
$category_ids = array_values(array_filter(array_map('intval', (array)($_GET['category_ids'] ?? []))));
$months_selected = $from_month !== '' && $to_month !== '';

$categories = pg_fetch_all(pg_query($con, "SELECT id, category_name FROM fee_categories ORDER BY category_name")) ?: [];
$catName = array_column($categories, 'category_name', 'id');

$rows = [];
$failed = false;
if ($months_selected) {
    [$fy, $fm] = array_map('intval', explode('-', $from_month));
    [$ty, $tm] = array_map('intval', explode('-', $to_month));
    $mon = "CASE fp.month WHEN 'January' THEN 1 WHEN 'February' THEN 2 WHEN 'March' THEN 3 WHEN 'April' THEN 4 WHEN 'May' THEN 5 WHEN 'June' THEN 6
                          WHEN 'July' THEN 7 WHEN 'August' THEN 8 WHEN 'September' THEN 9 WHEN 'October' THEN 10 WHEN 'November' THEN 11 WHEN 'December' THEN 12 END";
    $yr = "CASE WHEN TRIM(fp.academic_year::text) ~ '^[0-9]{4}$' THEN TRIM(fp.academic_year::text)::int END";
    // same range rule as the old report: inside one year by month; across years, the first and last year by month and the years between whole
    if ($fy === $ty) { $p = [$fy, $fm, $tm]; $where = "($yr = \$1::int AND $mon BETWEEN \$2::int AND \$3::int)"; }
    else { $p = [$fy, $fm, $ty, $tm]; $where = "(($yr = \$1::int AND $mon >= \$2::int) OR ($yr > \$1::int AND $yr < \$3::int) OR ($yr = \$3::int AND $mon <= \$4::int))"; }
    if ($student_id !== '') { $p[] = $student_id; $where .= ' AND fp.student_id = $' . count($p); }
    if ($category_ids) { $p[] = '{' . implode(',', $category_ids) . '}'; $where .= ' AND fc.id = ANY($' . count($p) . '::int[])'; }
    $r = @pg_query_params($con, "SELECT fp.id, fp.student_id, s.studentname, s.class, fp.academic_year, fp.month, $mon AS mo, fp.amount, fp.payment_type,
                                        fp.transaction_id, fp.collected_by, m.fullname AS collector_name, fp.collection_date, fp.notes, fc.category_name
        FROM fee_payments fp
        LEFT JOIN rssimyprofile_student s ON fp.student_id = s.student_id
        LEFT JOIN rssimyaccount_members m ON fp.collected_by = m.associatenumber
        LEFT JOIN fee_categories fc ON fp.category_id = fc.id
        WHERE $where
        ORDER BY fp.id DESC", $p);
    if ($r) $rows = pg_fetch_all($r) ?: [];
    else { $failed = true; error_log('[fee_payments_report] ' . pg_last_error($con)); }
}

// figures – all from the same rows
$total_amount = 0.0; $students = []; $byMonth = []; $byCat = []; $byType = [];
foreach ($rows as $x) {
    $a = (float)$x['amount'];
    $total_amount += $a;
    $students[$x['student_id']] = true;
    $mk = $x['academic_year'] . '|' . $x['month'];
    $byMonth[$mk] = $byMonth[$mk] ?? ['year' => $x['academic_year'], 'month' => $x['month'], 'mo' => (int)$x['mo'], 'amount' => 0.0, 'n' => 0];
    $byMonth[$mk]['amount'] += $a; $byMonth[$mk]['n']++;
    $ck = $x['category_name'] ?? '';
    $byCat[$ck] = $byCat[$ck] ?? ['name' => $ck !== '' ? $ck : 'No category', 'amount' => 0.0, 'n' => 0];
    $byCat[$ck]['amount'] += $a; $byCat[$ck]['n']++;
    $tk = ucfirst(strtolower(trim((string)$x['payment_type']))) ?: 'Not given';
    $byType[$tk] = $byType[$tk] ?? ['amount' => 0.0, 'n' => 0];
    $byType[$tk]['amount'] += $a; $byType[$tk]['n']++;
}
$total_records = count($rows);
uasort($byMonth, fn($a, $b) => [(int)$a['year'], $a['mo']] <=> [(int)$b['year'], $b['mo']]);   // oldest first
uasort($byCat, fn($a, $b) => $b['amount'] <=> $a['amount']);
uasort($byType, fn($a, $b) => $b['amount'] <=> $a['amount']);

// CSV download of the same list
if (($_GET['export'] ?? '') === 'csv' && $months_selected && !$failed) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fee_payments_' . $from_month . '_to_' . $to_month . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    $cell = fn($v) => (is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) ? "'" . $v : $v;
    fputcsv($o, ['ID', 'Student ID', 'Student name', 'Class', 'Year', 'Month', 'Category', 'Amount', 'Payment type', 'Transaction ID', 'Collected by', 'Collection date', 'Notes']);
    foreach ($rows as $x) fputcsv($o, array_map($cell, [$x['id'], $x['student_id'], $x['studentname'], $x['class'], $x['academic_year'], $x['month'], $x['category_name'],
        number_format((float)$x['amount'], 2, '.', ''), $x['payment_type'], $x['transaction_id'], $x['collector_name'] ?: $x['collected_by'],
        $x['collection_date'] ? date('d-m-Y', strtotime($x['collection_date'])) : '', $x['notes']]));
    fputcsv($o, ['', '', '', '', '', '', 'Total', number_format($total_amount, 2, '.', '')]);
    fclose($o);
    exit;
}

$qs = fn(array $extra = []) => http_build_query(array_filter(['from_month' => $from_month, 'to_month' => $to_month, 'student_id' => $student_id, 'category_ids' => $category_ids]) + $extra);
// quick ranges
$now = new DateTime('first day of this month');
$ayStart = (int)$now->format('n') >= 4 ? $now->format('Y') . '-04' : ((int)$now->format('Y') - 1) . '-04';
$quick = [
    'This month' => [$now->format('Y-m'), $now->format('Y-m')],
    'Last month' => [(clone $now)->modify('-1 month')->format('Y-m'), (clone $now)->modify('-1 month')->format('Y-m')],
    'Last 3 months' => [(clone $now)->modify('-2 month')->format('Y-m'), $now->format('Y-m')],
    'This academic year' => [$ayStart, date('Y-m', strtotime($ayStart . '-01 +11 month'))],
];
$studentLabel = '';
if ($student_id !== '') {
    $sr = pg_query_params($con, "SELECT studentname FROM rssimyprofile_student WHERE student_id = $1", [$student_id]);
    $studentLabel = $student_id . (($sr && ($n = pg_fetch_result($sr, 0, 0))) ? ' – ' . $n : '');
}
$rangeLabel = $months_selected ? date('F Y', strtotime($from_month . '-01')) . ($from_month !== $to_month ? ' – ' . date('F Y', strtotime($to_month . '-01')) : '') : '';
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <?= ui_css() ?>
    <style>
        .fr-bar { padding: 14px 16px; display: grid; grid-template-columns: minmax(330px, 1.5fr) minmax(0, 1fr) minmax(0, 1.2fr) auto; gap: 12px; align-items: end; }
        .fr-bar > div { min-width: 0; }
        .fr-range input { flex: 1 1 0; min-width: 0; }
        @media (max-width: 1199px) { .fr-bar { grid-template-columns: 1fr 1fr; } }
        @media (max-width: 575px) { .fr-bar { grid-template-columns: 1fr; } }
        .fr-range { display: flex; gap: 6px; align-items: center; }
        .fr-range span { color: var(--rm-sub); font-size: .84rem; }
        .fr-quick { padding: 0 16px 12px; display: flex; gap: 6px; flex-wrap: wrap; }
        .fr-quick a { font-size: .8rem; padding: 4px 10px; border-radius: 999px; background: #eef1f5; color: #374151; text-decoration: none; }
        .fr-quick a:hover, .fr-quick a.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .fr-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px 6px; flex-wrap: wrap; }
        .fr-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .fr-head .ui-sub { margin-left: auto; }
        .fr-grid { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .fr-grid { grid-template-columns: 1fr; } }
        .fr-chart { position: relative; height: 260px; padding: 0 12px 8px; }
        .fr-scroll { max-height: 320px; overflow: auto; }
        .fr-bar-cell { display: block; height: 5px; border-radius: 3px; background: #8fd3ae; margin-top: 4px; }
        .rm-stats.fr4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        @media (max-width: 767px) { .rm-stats.fr4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        #paymentsTable td .meta { font-size: .76rem; color: var(--rm-sub); }
        #paymentsTable td.note { max-width: 240px; white-space: normal; font-size: .82rem; color: #475569; }
        .dt-container .dt-search input, .dt-container .dt-length select { border-radius: 9px; }
        .fr-list .dt-layout-row { padding: 6px 12px; }
        .select2-container--bootstrap-5 .select2-selection { border-radius: 8px; min-height: 38px; }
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
            <!-- Filters -->
            <form method="get" class="ui-card mb-3" id="frForm">
                <div class="fr-bar">
                    <div>
                        <label class="form-label">Fees for months <span class="text-danger">*</span></label>
                        <div class="fr-range">
                            <input type="month" class="form-control" id="from_month" name="from_month" value="<?= $h($from_month) ?>" required aria-label="From month">
                            <span>to</span>
                            <input type="month" class="form-control" id="to_month" name="to_month" value="<?= $h($to_month) ?>" required aria-label="To month">
                        </div>
                    </div>
                    <div>
                        <label class="form-label" for="student_id">Student</label>
                        <select class="form-select" id="student_id" name="student_id">
                            <?php if ($student_id !== ''): ?><option value="<?= $h($student_id) ?>" selected><?= $h($studentLabel) ?></option><?php endif; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="category_ids">Fee categories</label>
                        <select class="form-select" id="category_ids" name="category_ids[]" multiple>
                            <?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $category_ids, true) ? 'selected' : '' ?>><?= $h($c['category_name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-funnel"></i> Show</button>
                        <a href="fee_payments_report.php" class="btn btn-light" title="Clear filters"><i class="bi bi-arrow-counterclockwise"></i></a>
                    </div>
                </div>
                <div class="fr-quick">
                    <span class="ui-sub me-1 align-self-center">Quick:</span>
                    <?php foreach ($quick as $label => [$a, $b]): ?>
                        <a href="?<?= $h(http_build_query(array_filter(['from_month' => $a, 'to_month' => $b, 'student_id' => $student_id, 'category_ids' => $category_ids]))) ?>" class="<?= $a === $from_month && $b === $to_month ? 'on' : '' ?>"><?= $h($label) ?></a>
                    <?php endforeach; ?>
                </div>
            </form>

            <?php if (!$months_selected): ?>
                <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-calendar-range d-block mb-2" style="font-size:2rem"></i>Choose the months the fees were paid <b>for</b> (From and To), or pick a quick range above.</div></div>
            <?php elseif ($failed): ?>
                <div class="alert alert-danger">Couldn't load the payments right now. Please try again.</div>
            <?php elseif (!$rows): ?>
                <div class="ui-card"><div class="rm-empty py-5">No fee payments for <?= $h($rangeLabel) ?><?= $student_id !== '' || $category_ids ? ' with these filters' : '' ?>.</div></div>
            <?php else: ?>
                <div class="d-flex align-items-baseline gap-2 mb-2 flex-wrap">
                    <b style="font-size:1.02rem"><?= $h($rangeLabel) ?></b>
                    <span class="ui-sub">fees paid for these months<?= $studentLabel ? ' · ' . $h($studentLabel) : '' ?><?= $category_ids ? ' · ' . $h(implode(', ', array_map(fn($i) => $catName[$i] ?? $i, $category_ids))) : '' ?></span>
                    <a class="btn btn-sm btn-outline-secondary ms-auto" href="?<?= $h($qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i> Download CSV</a>
                </div>

                <div class="rm-stats fr4">
                    <div class="rm-stat hl"><i class="bi bi-currency-rupee"></i><div class="k">Total amount</div><div class="v"><?= $inr($total_amount) ?></div><div class="n">Sum of all payments below</div></div>
                    <div class="rm-stat"><i class="bi bi-receipt"></i><div class="k">Payments</div><div class="v"><?= $total_records ?></div><div class="n">Average <?= $inr($total_amount / $total_records) ?></div></div>
                    <div class="rm-stat"><i class="bi bi-people"></i><div class="k">Students</div><div class="v"><?= count($students) ?></div><div class="n">Paid at least once</div></div>
                    <div class="rm-stat"><i class="bi bi-wallet2"></i><div class="k">How paid</div><div class="v" style="font-size:1rem; line-height:1.5"><?php foreach (array_slice($byType, 0, 3, true) as $t => $v): ?><div><?= $h($t) ?> <span class="ui-sub"><?= $inr($v['amount'], 0) ?></span></div><?php endforeach; ?></div></div>
                </div>

                <div class="fr-grid mb-3">
                    <div class="ui-card">
                        <div class="fr-head"><h2>Month-wise collection</h2><span class="ui-sub">By the month the fee was for</span></div>
                        <div class="fr-chart"><canvas id="monthChart" aria-label="Collection by month"></canvas></div>
                        <div class="fr-scroll">
                            <table class="ui-t">
                                <thead><tr><th>Year</th><th>Month</th><th class="num">Payments</th><th class="num">Amount</th></tr></thead>
                                <tbody>
                                    <?php foreach (array_reverse($byMonth) as $m): ?>
                                        <tr><td><?= $h($m['year']) ?></td><td><?= $h($m['month']) ?></td><td class="num"><?= $m['n'] ?></td><td class="num"><?= $inr($m['amount']) ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><th colspan="2">Total</th><th class="num"><?= $total_records ?></th><th class="num"><?= $inr($total_amount) ?></th></tr></tfoot>
                            </table>
                        </div>
                    </div>
                    <div class="ui-card">
                        <div class="fr-head"><h2>Category-wise collection</h2></div>
                        <div class="fr-chart" style="height:220px"><canvas id="categoryChart" aria-label="Collection by category"></canvas></div>
                        <div class="fr-scroll">
                            <table class="ui-t">
                                <thead><tr><th>Category</th><th class="num">Payments</th><th class="num">Amount</th></tr></thead>
                                <tbody>
                                    <?php foreach ($byCat as $c): $pc = $total_amount > 0 ? 100 * $c['amount'] / $total_amount : 0; ?>
                                        <tr><td><?= $h($c['name']) ?> <span class="ui-sub">· <?= number_format($pc, $pc < 1 && $pc > 0 ? 1 : 0) ?>%</span><span class="fr-bar-cell" style="width:<?= round($pc) ?>%"></span></td>
                                            <td class="num"><?= $c['n'] ?></td><td class="num"><?= $inr($c['amount']) ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><th>Total</th><th class="num"><?= $total_records ?></th><th class="num"><?= $inr($total_amount) ?></th></tr></tfoot>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="ui-card mb-4 fr-list">
                    <div class="fr-head"><h2>Payments</h2><span class="ui-sub"><?= $total_records ?> payments · <?= $inr($total_amount) ?></span>
                        <button type="button" class="btn btn-sm btn-primary" id="frShow"><i class="bi bi-list-ul"></i> Show payments</button></div>
                    <div class="ui-sub px-3 pb-3" id="frHint">The list of single payments is hidden. Click <b>Show payments</b> to see it, or download the CSV.</div>
                    <div class="table-responsive" id="frList" hidden>
                        <table class="ui-t" id="paymentsTable">
                            <thead><tr><th>ID</th><th>Student</th><th>For</th><th>Category</th><th class="num">Amount</th><th>Paid by</th><th>Collected</th><th>Notes</th></tr></thead>
                            <tbody></tbody>
                        </table>
                        <template id="frRows">
                                <?php foreach ($rows as $x): $cd = $x['collection_date'] ? strtotime($x['collection_date']) : null; ?>
                                    <tr>
                                        <td data-order="<?= (int)$x['id'] ?>"><?= $h($x['id']) ?></td>
                                        <td><?= $h($x['studentname'] ?: '–') ?><div class="meta"><?= $h($x['student_id']) ?><?= $x['class'] ? ' · Class ' . $h($x['class']) : '' ?></div></td>
                                        <td data-order="<?= (int)$x['academic_year'] * 100 + (int)$x['mo'] ?>"><?= $h($x['month'] . ' ' . $x['academic_year']) ?></td>
                                        <td><?= $h($x['category_name'] ?? '–') ?></td>
                                        <td class="num" data-order="<?= (float)$x['amount'] ?>"><?= $inr($x['amount']) ?></td>
                                        <td><?= $h(ucfirst((string)$x['payment_type'])) ?><?= $x['transaction_id'] ? '<div class="meta">' . $h($x['transaction_id']) . '</div>' : '' ?></td>
                                        <td data-order="<?= $cd ?: 0 ?>"><?= $cd ? date('d M Y', $cd) : '–' ?><div class="meta"><?= $h($x['collector_name'] ?: $x['collected_by']) ?></div></td>
                                        <td class="note"><?= $h($x['notes'] ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                        </template>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const inr = v => '₹' + Math.round(v).toLocaleString('en-IN');
            // months: To can't be before From
            const f = document.getElementById('from_month'), t = document.getElementById('to_month');
            const fix = () => { if (f.value && t.value && f.value > t.value) t.value = f.value; };
            f.addEventListener('change', () => { if (!t.value) t.value = f.value; fix(); });
            t.addEventListener('change', fix);

            if (window.jQuery && jQuery.fn.select2) {
                jQuery('#student_id').select2({
                    theme: 'bootstrap-5', width: '100%', placeholder: 'Any student', allowClear: true, minimumInputLength: 2,
                    ajax: { url: 'fetch_students.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results || [] }), cache: true }
                });
                jQuery('#category_ids').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'All categories', allowClear: true, closeOnSelect: false });
            }
            // single payments only when asked for
            const showBtn = document.getElementById('frShow');
            if (showBtn) showBtn.addEventListener('click', () => {
                const list = document.getElementById('frList'), tpl = document.getElementById('frRows');
                if (tpl) {
                    document.querySelector('#paymentsTable tbody').appendChild(tpl.content);
                    tpl.remove();
                    if (window.jQuery && jQuery.fn.DataTable) jQuery('#paymentsTable').DataTable({ pageLength: 25, order: [[0, 'desc']], language: { search: '', searchPlaceholder: 'Search payments' } });
                }
                const open = list.hidden;
                list.hidden = !open;
                document.getElementById('frHint').hidden = open;
                showBtn.innerHTML = open ? '<i class="bi bi-eye-slash"></i> Hide payments' : '<i class="bi bi-list-ul"></i> Show payments';
            });

            <?php if ($rows): ?>
            if (window.Chart) {
                const M = <?= json_encode(array_values(array_map(fn($m) => [substr($m['month'], 0, 3) . ' ' . $m['year'], round($m['amount'], 2), $m['n']], $byMonth)), JSON_HEX_TAG) ?>;
                new Chart(document.getElementById('monthChart'), {
                    type: 'bar',
                    data: { labels: M.map(m => m[0]), datasets: [{ label: 'Collected', data: M.map(m => m[1]), backgroundColor: '#5c8fe6', borderRadius: 4, maxBarThickness: 34 }] },
                    options: {
                        maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => inr(c.parsed.y) + ' · ' + M[c.dataIndex][2] + ' payments' } } },
                        scales: { y: { beginAtZero: true, ticks: { callback: v => v >= 1e5 ? '₹' + (v / 1e5).toFixed(1) + 'L' : v >= 1e3 ? '₹' + Math.round(v / 1e3) + 'k' : '₹' + v } }, x: { grid: { display: false } } }
                    }
                });
                const C = <?= json_encode(array_values(array_map(fn($c) => [$c['name'], round($c['amount'], 2)], $byCat)), JSON_HEX_TAG) ?>;
                const PAL = ['#3567d6', '#18a06b', '#f0a330', '#e5534b', '#7c5cd6', '#2bb0c8', '#d6578f', '#8a9a1b', '#64748b', '#b86e2f'];
                new Chart(document.getElementById('categoryChart'), {
                    type: 'doughnut',
                    data: { labels: C.map(c => c[0]), datasets: [{ data: C.map(c => c[1]), backgroundColor: C.map((c, i) => PAL[i % PAL.length]), borderWidth: 1 }] },
                    options: {
                        maintainAspectRatio: false, cutout: '58%',
                        plugins: { legend: { position: 'right', labels: { boxWidth: 12, font: { size: 11 } } },
                                   tooltip: { callbacks: { label: c => { const tot = c.dataset.data.reduce((a, b) => a + b, 0); return c.label + ': ' + inr(c.parsed) + ' (' + Math.round(100 * c.parsed / tot) + '%)'; } } } }
                    }
                });
            }
            <?php endif; ?>
        })();
    </script>
</body>

</html>
