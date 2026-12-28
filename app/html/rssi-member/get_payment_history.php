<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only: refuse requests from anyone who is not logged in.
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Your session has ended. Please log in again.', 'message' => 'Your session has ended. Please log in again.']);
    exit;
}

// If anything goes wrong, show a short message instead of a blank "HTTP 500" page, and log the details.
// Admin users also see the error itself, so a problem can be found without opening the server log.
$GLOBALS['el_own_output'] = true;   // util/error_logger.php still records the error; this page shows its own message
$phFail = function (string $msg, string $where) {
    error_log('get_payment_history: ' . $msg . ' at ' . $where);
    if (function_exists('el_add')) el_add('exception', $msg, null, null, $where);
    if (!headers_sent()) http_response_code(200);
    $isAdmin = (($GLOBALS['role'] ?? '') === 'Admin');
    echo '<div class="alert alert-danger mb-0">Payment history could not be loaded. Please try again.'
        . ($isAdmin ? '<div class="small mt-2" style="font-family:monospace;white-space:pre-wrap">' . htmlspecialchars($msg . "\n" . $where, ENT_QUOTES, 'UTF-8') . '</div>' : '') . '</div>';
};
set_exception_handler(function (Throwable $e) use ($phFail) { $phFail(get_class($e) . ': ' . $e->getMessage(), basename($e->getFile()) . ':' . $e->getLine()); });
register_shutdown_function(function () use ($phFail) {
    $er = error_get_last();
    if ($er && in_array($er['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) $phFail($er['message'], basename($er['file']) . ':' . $er['line']);
});

$studentId = trim($_GET['student_id'] ?? '');
$monthYear = $_GET['month_year'] ?? date('Y-m');

if ($studentId === '') {
    die("Student ID is required");
}

// '!' resets unspecified fields, so the day is 1 (no more Sep 31 -> Oct 1)
$date = DateTime::createFromFormat('!Y-m', $monthYear) ?: new DateTime('first day of this month');

$month           = $date->format('F');      // September
$year            = $date->format('Y');      // 2026
$firstDayOfMonth = $date->format('Y-m-01'); // 2026-09-01
$lastDayOfMonth  = $date->format('Y-m-t');  // 2026-09-30

// ---------- Payments ----------
$paymentQuery = "SELECT p.id, p.academic_year, p.month,
                 COALESCE(fc.category_name, 'Previous Dues') AS category_name,
                 p.amount, p.payment_type, p.transaction_id,
                 p.collection_date, p.notes,
                 m.fullname AS collected_by
          FROM fee_payments p
          LEFT JOIN fee_categories fc ON p.category_id = fc.id
          LEFT JOIN rssimyaccount_members m ON p.collected_by = m.associatenumber
          WHERE p.student_id = $1 AND p.month = $2 AND p.academic_year = $3
          ORDER BY p.collection_date DESC, p.id DESC";

$payments = pg_fetch_all(pg_query_params($con, $paymentQuery, [$studentId, $month, $year])) ?: [];

// ---------- Concessions ----------
$concessionQuery = "SELECT sc.*, fc.category_name,
                    m.fullname AS created_by_name
             FROM student_concessions sc
             LEFT JOIN fee_categories fc ON sc.category_id = fc.id
             LEFT JOIN rssimyaccount_members m ON sc.created_by = m.associatenumber
             WHERE sc.student_id = $1
               AND (
                    -- concession period overlaps this month
                    (sc.effective_from <= $3::date
                     AND (sc.effective_until IS NULL OR sc.effective_until >= $2::date))
                    OR
                    -- or it starts inside this month
                    (sc.effective_from >= $2::date AND sc.effective_from <= $3::date)
               )
             ORDER BY sc.effective_from DESC, sc.id DESC";

$concessions = pg_fetch_all(
    pg_query_params($con, $concessionQuery, [$studentId, $firstDayOfMonth, $lastDayOfMonth])
) ?: [];

// ---------- Student info ----------
$student = pg_fetch_assoc(pg_query_params(
    $con,
    "SELECT studentname, class, doa FROM rssimyprofile_student WHERE student_id = $1",
    [$studentId]
));

if (!$student) {
    die("Student not found");
}

// ---------- Last 12 months: fee, paid and balance (same calculation as the fee page) ----------
require_once __DIR__ . "/../../util/fee_ledger.php";
// Away months (student_away_months): list + who may mark them (Admin, fee collectors, Centre Incharge – anyone with Fee collection)
include_once __DIR__ . "/../../util/login_util.php";
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . "/../../util/fee_away_util.php";
$awayOn = fl_has_away($con);
$awayList = $awayOn ? fa_list($con, $studentId) : ['active' => [], 'removed' => []];
$canAway = $awayOn && fa_can_mark();
$stRow = pg_fetch_assoc(pg_query_params(
    $con,
    "SELECT student_id, studentname, category, class, doa, contact FROM rssimyprofile_student WHERE student_id = $1",
    [$studentId]
));
$ledger = [];
$statusByYm = [];
if ($stRow) {
    // Academic year April–March that contains the selected month
    $selM = (int)$date->format('n');
    $ayStartY = $selM >= 4 ? (int)$date->format('Y') : (int)$date->format('Y') - 1;
    $selYmH = $date->format('Y-m');
    // one load for the whole year (fl_card_months gives the same figures as fl_compute for each month)
    $cards = fl_card_months(fl_load($con, [$studentId]), $stRow, sprintf('%04d-04', $ayStartY), $selYmH);
    for ($i = 0; $i < 12; $i++) {
        $ym = fl_add_months(sprintf('%04d-04', $ayStartY), $i);
        $ledger[$ym] = $ym > $selYmH ? 'upcoming' : ($cards[$ym] ?? null);
    }
}

// Each Admission / Monthly fee payment, grouped by the month it was recorded for
$payList = [];
foreach (pg_fetch_all(pg_query_params(
    $con,
    "SELECT p.month, p.academic_year, p.collection_date::date::text AS d, SUM(p.amount) AS amt
     FROM fee_payments p JOIN fee_categories fc ON fc.id = p.category_id
     WHERE p.student_id = $1 AND fc.category_name IN ('Admission Fee', 'Monthly Fee')
     GROUP BY p.month, p.academic_year, p.collection_date::date
     ORDER BY p.collection_date::date",
    [$studentId]
)) ?: [] as $r) {
    $t = strtotime('1 ' . $r['month'] . ' ' . $r['academic_year']);
    if ($t) $payList[date('Y-m', $t)][] = $r;   // grouped by the month the payment was recorded for
}

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$totalPaid = array_sum(array_map(fn($p) => (float)$p['amount'], $payments));
$totalConc = array_sum(array_map(fn($c) => (float)$c['concession_amount'], $concessions));
$concNames = [
    'non_billable' => 'Non-billable adjustment', 'rounding_off' => 'Rounding off', 'financial_hardship' => 'Financial hardship',
    'sibling' => 'Sibling', 'staff_child' => 'Staff child', 'special_talent' => 'Special talent / merit',
    'early_bird' => 'Early bird offer', 'scholarship' => 'Scholarship', 'referral' => 'Referral / community', 'special_case' => 'Special case',
];
$doaYm = !empty($student['doa']) ? date('Y-m', strtotime($student['doa'])) : null;
$uid = 'ph' . substr(md5($studentId . microtime()), 0, 6);
?>
<style>
    .ph { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; font-size: 14px; }
    .ph-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
    .ph-name { font-size: 16px; font-weight: 700; color: #111827; }
    .ph-sub { color: var(--sub); font-size: 13px; }
    .ph-stats { display: flex; gap: 8px; flex-wrap: wrap; }
    .ph-stat { background: var(--soft); border-radius: 10px; padding: 6px 12px; min-width: 110px; }
    .ph-stat small { display: block; font-size: 11px; color: var(--sub); font-weight: 600; }
    .ph-stat b { font-size: 15px; color: #111827; }
    .ph-tabs { display: flex; gap: 6px; margin-bottom: 12px; flex-wrap: wrap; }
    .ph-tab { border: 1px solid var(--line); background: #fff; border-radius: 20px; padding: 4px 14px; font-size: 13px; font-weight: 600; color: #374151; cursor: pointer; }
    .ph-tab:hover { background: var(--soft); }
    .ph-tab.on { background: #e8f0fe; border-color: #c6dafc; color: #1a56c4; }
    .ph-tab .n { color: var(--sub); font-weight: 500; margin-left: 3px; }
    .ph-pane { display: none; }
    .ph-pane.on { display: block; }
    .ph-table { width: 100%; border-collapse: collapse; }
    .ph-table th { color: var(--sub); font-weight: 600; font-size: 11.5px; text-transform: uppercase; letter-spacing: .03em; padding: 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
    .ph-table td { padding: 9px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
    .ph-table tr:last-child td { border-bottom: 0; }
    .ph-table .num { text-align: right; white-space: nowrap; }
    .ph-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 1px 9px; white-space: nowrap; }
    .ph-chip.cash { background: #e6f4ea; color: #137333; }
    .ph-chip.online { background: #e8f0fe; color: #1a56c4; }
    .ph-chip.grey { background: #f1f3f4; color: #5f6368; }
    .ph-empty { text-align: center; color: var(--sub); padding: 28px 10px; }
    .ph-yrsum { display: flex; gap: 16px; flex-wrap: wrap; align-items: center; margin-bottom: 10px; font-size: 13px; color: var(--sub); }
    .ph-yrsum b { color: #111827; margin-left: 3px; }
    .ph-yrsum .big { font-size: 15px; color: #3c4043; font-weight: 600; }
    .ph-yrsum .big b { font-size: 17px; }
    .ph-legend { display: inline-flex; gap: 10px; margin-left: auto; font-size: 11.5px; }
    .ph-legend > span { display: inline-flex; align-items: center; gap: 4px; }
    .ph-legend i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; border: 1px solid var(--line); }
    .ph-legend i.paid { background: #f4fbf6; border-color: #b9dfc4; }
    .ph-legend i.later { background: #fbe9b7; border-color: #f5dfa0; }
    .ph-legend i.none { background: #fef7f6; border-color: #efc2bd; }
    .ph-legend i.pre { background: #f8f9fa; border-style: dashed; }
    .ph-months { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; }
    .ph-m { border: 1px solid var(--line); border-radius: 8px; padding: 6px 8px; background: #fff; line-height: 1.3; cursor: default; }
    .ph-m small { display: block; font-size: 11px; color: #5f6368; font-weight: 700; text-transform: uppercase; letter-spacing: .02em; }
    .ph-m .l { display: flex; justify-content: space-between; font-size: 12px; color: var(--sub); line-height: 1.5; }
    .ph-m .l span:last-child { color: #111827; font-weight: 600; }
    .ph-m .l.c span:last-child { color: #2e7d4f; }
    .ph-m .l.due { border-top: 1px dashed rgba(0, 0, 0, .1); margin-top: 2px; padding-top: 2px; }
    .ph-m.none .l.due span:last-child { color: #c5463c; }
    .ph-m.paid .l.due span:last-child { color: #2e7d4f; }
    .ph-m .na-dash { color: #9aa0a6 !important; font-weight: 500; font-size: 11px; }
    .ph-m .l.cf span:last-child { color: #a1503f; }
    .ph-m .l.pd span:last-child { color: #1e8e3e; font-weight: 700; }
    .ph-m .dates { display: block; font-size: 10.5px; color: var(--sub); text-align: right; margin-top: -2px; }
    .ph-m .p { display: block; font-size: 13px; font-weight: 700; color: #111827; margin-top: 1px; }
    .ph-m .p em { font-style: normal; font-weight: 500; font-size: 11px; color: var(--sub); }
    .ph-m .p.none { color: #b3261e; font-weight: 600; font-size: 12px; }
    .ph-m .p.late { color: #8a5a00; font-weight: 600; font-size: 12px; }
    .ph-stat.due b { color: #b3261e; }
    .ph-stat.due { background: #fef4f3; }
    .ph-stat.ok b { color: #137333; }
    .ph-m .d, .ph-m .f, .ph-m .na { display: block; font-size: 11px; color: var(--sub); }
    .ph-m.paid { background: #f4fbf6; border-color: #d6eedd; }
    .ph-m.later { background: #fef7e0; border-color: #f5dfa0; }
    .ph-m.none { background: #fef7f6; border-color: #f6dcd9; }
    .ph-m.cur { box-shadow: 0 0 0 2px #1a73e8; }
    .ph-m.pre { background: #f8f9fa; border-style: dashed; }
    .ph-m.up { background: #fff; border-style: dashed; opacity: .6; }
    .ph-m.up .na { margin-top: 4px; }
    .ph-m.pre small, .ph-m.pre .na { color: #9aa0a6; }
    .ph-m.pre .na { margin-top: 4px; }
    .ph-m.away { background: #f1f3f4; border-color: #dadce0; }
    .ph-m.away small { color: #80868b; }
    .ph-m .aw { display: inline-block; margin-top: 3px; font-size: 11px; font-weight: 700; color: #5f6368; background: #e3e5e8; border-radius: 20px; padding: 0 8px; }
    .ph-m .note { display: block; font-size: 10.5px; color: #80868b; line-height: 1.3; margin-top: 2px; }
    .ph-legend i.away { background: #f1f3f4; border-color: #dadce0; }
    .ph-away-form { border: 1px solid var(--line); border-radius: 10px; padding: 12px; background: #fafbfc; margin-bottom: 12px; }
    .ph-away-form .row > div { margin-bottom: 8px; }
    .ph-away-form label.t { font-size: 11.5px; font-weight: 600; color: var(--sub); margin-bottom: 2px; display: block; }
    .ph-mp { position: relative; }
    .ph-mp-btn { background-color: #fff; cursor: pointer; }
    .ph-mp-btn:disabled { background-color: #eef1f5; cursor: default; }
    .ph-mp-pop { position: fixed; z-index: 2000; width: 240px; background: #fff; border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 10px 28px rgba(15, 23, 42, .14); padding: 10px; }
    .ph-mp-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; font-weight: 600; font-size: 13px; }
    .ph-mp-head button { border: 0; background: none; width: 28px; height: 28px; border-radius: 8px; color: #374151; }
    .ph-mp-head button:hover:not(:disabled) { background: #f1f3f6; }
    .ph-mp-head button:disabled { opacity: .3; }
    .ph-mp-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px; }
    .ph-mp-grid button { border: 0; background: none; border-radius: 8px; padding: 7px 0; font-size: 12.5px; color: #1f2937; }
    .ph-mp-grid button:hover:not(:disabled) { background: #eef4fe; }
    .ph-mp-grid button.now { box-shadow: inset 0 0 0 1px #c6dafc; }
    .ph-mp-grid button.on { background: #1a73e8; color: #fff; }
    .ph-mp-grid button:disabled { color: #c3c8d0; }
    .ph-awlist { border: 1px solid var(--line); border-radius: 10px; background: #fff; }
    .ph-awlist > summary { list-style: none; cursor: pointer; padding: 10px 14px; display: flex; align-items: center; gap: 6px; font-size: 13px; flex-wrap: wrap; }
    .ph-awlist > summary::-webkit-details-marker { display: none; }
    .ph-awtoggle { margin-left: auto; font-size: 12.5px; font-weight: 600; color: #1a73e8; display: inline-flex; align-items: center; gap: 4px; }
    .ph-awtoggle .c, .ph-awlist[open] .ph-awtoggle .o { display: none; }
    .ph-awlist[open] .ph-awtoggle .c { display: inline; }
    .ph-awlist[open] .ph-awtoggle i { transform: rotate(180deg); }
    .ph-awlist[open] > summary { border-bottom: 1px solid var(--line); }
    .ph-awlist .table-responsive { padding: 0 6px 4px; }
    .ph-aibtn { border: 0; background: none; color: #1a73e8; font-size: 11.5px; font-weight: 600; padding: 0 2px; margin-bottom: 2px; }
    .ph-aibtn:hover { text-decoration: underline; }
    .ph-rchip.ai { border-color: #d6e4fb; background: #f5f9ff; }
    .ph-rlabel { font-size: 11px; color: var(--sub); width: 100%; margin-bottom: -1px; }
    .ph-reasons { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; }
    .ph-rchip { border: 1px solid var(--line); background: #fff; border-radius: 999px; padding: 2px 10px; font-size: 11.5px; color: #374151; }
    .ph-rchip:hover { background: #eef4fe; border-color: #c6dafc; color: #1a56c4; }
    .ph-away-msg { font-size: 12.5px; }
    .ph-away-tbl { width: 100%; border-collapse: collapse; font-size: 12.5px; background: #fff; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; margin-top: 4px; }
    .ph-away-tbl th { font-size: 11px; text-transform: uppercase; letter-spacing: .03em; color: var(--sub); font-weight: 600; padding: 6px 8px; background: #f8f9fa; border-bottom: 1px solid var(--line); }
    .ph-away-tbl td { padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: middle; }
    .ph-away-tbl tr:last-child td { border-bottom: 0; }
    .ph-away-tbl .num { text-align: right; white-space: nowrap; }
    .ph-away-tbl .st { font-size: 11.5px; font-weight: 600; }
    .ph-away-tbl .st.w { color: #5f6368; } .ph-away-tbl .st.k { color: #a1503f; } .ph-away-tbl .st.z { color: #1a56c4; }
    .ph-slow { font-size: 11.5px; color: #8a5a00; }
    .ph-skel { height: 12px; border-radius: 6px; background: linear-gradient(90deg, #eef0f3 25%, #f7f8fa 50%, #eef0f3 75%); background-size: 200% 100%; animation: phsk 1.2s infinite; margin: 8px 0; }
    @keyframes phsk { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
    .ph-away-msg ul { margin: 4px 0 0; padding-left: 18px; }
    @media (max-width: 760px) { .ph-months { grid-template-columns: repeat(3, minmax(0, 1fr)); } .ph-legend { margin-left: 0; } }
</style>
<div class="ph" id="<?= $uid ?>">
    <div class="ph-top">
        <div>
            <div class="ph-name"><?= $e($student['studentname']) ?></div>
            <div class="ph-sub"><?= $e($studentId) ?> · Class <?= $e($student['class']) ?><?= $student['doa'] ? ' · DOA ' . $e(date('d M Y', strtotime($student['doa']))) : '' ?> · <?= $e($month) ?> <?= $e($year) ?></div>
        </div>
        <div class="ph-stats">
            <div class="ph-stat"><small>Paid this month</small><b>₹<?= number_format($totalPaid, 2) ?></b></div>
            <?php $lastRow = is_array($ledger[$date->format('Y-m')] ?? null) ? $ledger[$date->format('Y-m')] : null; $balNow = $lastRow ? (float)$lastRow['due_amount'] : 0; ?>
            <div class="ph-stat <?= $balNow > 0.5 ? 'due' : 'ok' ?>"><small>Total due now</small><b><?= $balNow > 0.5 ? '₹' . number_format($balNow, 2) : ($balNow < -0.5 ? '₹' . number_format(-$balNow, 2) . ' adv' : 'Nil') ?></b></div>
        </div>
    </div>

    <div class="ph-tabs">
        <button type="button" class="ph-tab on" data-pane="yr">Year <?= $ayStartY ?>-<?= substr((string)($ayStartY + 1), 2) ?></button>
        <button type="button" class="ph-tab" data-pane="pay">Payments<span class="n"><?= count($payments) ?></span></button>
        <button type="button" class="ph-tab" data-pane="con">Concessions<span class="n"><?= count($concessions) ?></span></button>
        <?php if ($awayOn): ?><button type="button" class="ph-tab" data-pane="away">Away months<span class="n"><?= count($awayList['active']) ?></span></button><?php endif; ?>

    </div>

    <div class="ph-pane" data-pane="pay">
        <?php if (!$payments): ?>
            <div class="ph-empty">No payments recorded for <?= $e($month) ?> <?= $e($year) ?>.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="ph-table">
                    <thead>
                        <tr><th>Date</th><th>Fee</th><th class="num">Amount</th><th>Method</th><th>Reference</th><th>Collected by</th><th>Notes</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $p): $online = strtolower((string)$p['payment_type']) === 'online'; ?>
                            <tr>
                                <td style="white-space:nowrap"><?= $e(date('d M Y', strtotime($p['collection_date']))) ?></td>
                                <td><?= $e($p['category_name']) ?></td>
                                <td class="num"><b>₹<?= number_format((float)$p['amount'], 2) ?></b></td>
                                <td><span class="ph-chip <?= $online ? 'online' : 'cash' ?>"><?= $online ? 'Online' : 'Cash' ?></span></td>
                                <td><?= $p['transaction_id'] ? $e($p['transaction_id']) : '<span class="ph-sub">–</span>' ?></td>
                                <td><?= $e($p['collected_by']) ?></td>
                                <td><?= $p['notes'] ? $e($p['notes']) : '<span class="ph-sub">–</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="ph-pane" data-pane="con">
        <?php if (!$concessions): ?>
            <div class="ph-empty">No concession applies in <?= $e($month) ?> <?= $e($year) ?>.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="ph-table">
                    <thead>
                        <tr><th>Fee</th><th class="num">Amount</th><th>Type</th><th>Reason</th><th>Period</th><th>Added by</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($concessions as $c): ?>
                            <tr>
                                <td><?= $e($c['category_name'] ?? 'General') ?></td>
                                <td class="num"><b>₹<?= number_format((float)$c['concession_amount'], 2) ?></b></td>
                                <td><span class="ph-chip grey"><?= $e($concNames[$c['concession_category']] ?? $c['concession_category']) ?></span></td>
                                <td><?= $e($c['reason']) ?><?php if (!empty($c['supporting_document'])): ?> <a href="<?= $e($c['supporting_document']) ?>" target="_blank" rel="noopener" class="ph-sub">document</a><?php endif; ?></td>
                                <td style="white-space:nowrap"><?= $e(date('M Y', strtotime($c['effective_from']))) ?> – <?= $c['effective_until'] ? $e(date('M Y', strtotime($c['effective_until']))) : 'ongoing' ?></td>
                                <td><?= $e($c['created_by_name'] ?: $c['created_by']) ?><div class="ph-sub"><?= $e(date('d M Y', strtotime($c['created_at']))) ?></div></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($awayOn):
        $awMin = max(date('Y-m', strtotime($student['doa'])), substr(FL_SCORE_FROM, 0, 7));
        $awMonths = $awMin <= date('Y-m') ? array_reverse(fl_month_range($awMin, date('Y-m'))) : [];
        $awUrl = 'get_payment_history.php?' . http_build_query(['student_id' => $studentId, 'month_year' => $date->format('Y-m')]);
        // reason suggestions: the ones used most often first, then common ones
        $awReasons = [];
        $rr = @pg_query($con, "SELECT MIN(TRIM(reason)) AS reason FROM student_away_months
                               WHERE reason IS NOT NULL AND LENGTH(TRIM(reason)) BETWEEN 3 AND 60
                                 AND reason NOT ILIKE 'Concession check%'          -- written by the concession clean-up, not by people
                               GROUP BY LOWER(TRIM(reason)) ORDER BY COUNT(*) DESC, MAX(created_at) DESC LIMIT 6");
        while ($rr && ($x = pg_fetch_assoc($rr))) $awReasons[] = $x['reason'];
        $awReasons = array_slice($awReasons, 0, 5);
        foreach (['Went to the village', 'Family moved away for a while', 'Long illness', 'Family function or wedding', 'Joined the session late', 'Left without notice, came back later'] as $x) {
            if (count($awReasons) >= 8) break;
            if (!in_array(mb_strtolower($x), array_map('mb_strtolower', $awReasons), true)) $awReasons[] = $x;
        }
    ?>
    <div class="ph-pane" data-pane="away">
        <p class="ph-sub mb-2" style="font-size:12.5px">Mark the months the child was not coming (left without telling and came back later, or joined the session late).
            An away month has <b>no monthly fee</b>, needs no concession and is <b>not counted in the payment habit</b>. Dues from before still carry forward and can be collected.
            The admission fee stays in April unless you move it to the month the child came back.</p>
        <?php if ($canAway && $awMonths): ?>
            <form class="ph-away-form" data-away-form>
                <div class="row g-2">
                    <div class="col-6 col-md-3"><label class="t" id="awFromL">Away from</label>
                        <div class="ph-mp" data-mp="from" data-min="<?= $awMin ?>" data-max="<?= date('Y-m') ?>"><input type="hidden" name="from" value="">
                            <button type="button" class="form-select form-select-sm text-start ph-mp-btn" aria-labelledby="awFromL" aria-haspopup="dialog" aria-expanded="false">Choose month…</button></div></div>
                    <div class="col-6 col-md-3"><label class="t" id="awToL">Away to (last month away)</label>
                        <div class="ph-mp" data-mp="to" data-min="<?= $awMin ?>" data-max="<?= date('Y-m') ?>"><input type="hidden" name="to" value="">
                            <button type="button" class="form-select form-select-sm text-start ph-mp-btn" aria-labelledby="awToL" aria-haspopup="dialog" aria-expanded="false" disabled>Choose month…</button></div></div>
                    <div class="col-12 col-md-6"><div class="d-flex align-items-center"><label class="t" for="awReason">Reason</label>
                        <button type="button" class="ph-aibtn ms-auto" data-ai-suggest title="Suggest reasons for the months chosen (AI)"><i class="bi bi-stars"></i> Suggest</button></div>
                        <input name="reason" id="awReason" class="form-control form-control-sm" maxlength="300" placeholder="e.g. Went to the village, came back in June" list="awReasonList" autocomplete="off" required>
                        <datalist id="awReasonList"><?php foreach ($awReasons as $x): ?><option value="<?= htmlspecialchars($x, ENT_QUOTES) ?>"><?php endforeach; ?></datalist>
                        <div class="ph-reasons"><?php foreach ($awReasons as $x): ?><button type="button" class="ph-rchip" data-reason="<?= htmlspecialchars($x, ENT_QUOTES) ?>"><?= htmlspecialchars($x) ?></button><?php endforeach; ?></div></div>
                </div>
                <div data-detail class="mb-2"></div>
                <div class="ph-away-msg mb-2" data-msg></div>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <button type="submit" class="btn btn-sm btn-dark" data-save disabled><i class="bi bi-house-dash"></i> Mark away</button>
                    <button type="button" class="btn btn-sm btn-link text-secondary d-none" data-cancel>Cancel</button>
                    <span class="ph-sub" style="font-size:11.5px">Past months and the current month only.</span>
                    <span class="ph-slow d-none"><i class="bi bi-wifi-1"></i> Slow connection – still working, please wait…</span>
                </div>
            </form>
        <?php elseif (!$canAway): ?>
            <div class="ph-sub mb-2" style="font-size:12px"><i class="bi bi-lock"></i> Only Admin and people with access to Fee collection can mark months away.</div>
        <?php endif; ?>
        <?php if (!$awayList['active']): ?>
            <div class="ph-empty">No month is marked away.</div>
        <?php else:
            // one line until opened: "3 months marked away · Apr 2026 – Jun 2026"
            $awYms = array_map(fn($a) => $a['ym'], $awayList['active']);
            sort($awYms);
            $awRun = count($awYms) > 1 && fl_month_diff($awYms[0], end($awYms)) === count($awYms) - 1;
            $awShow = fn($ym) => date('M Y', strtotime($ym . '-01'));
            $awText = count($awYms) === 1 ? $awShow($awYms[0]) : ($awRun ? $awShow($awYms[0]) . ' – ' . $awShow(end($awYms))
                : implode(', ', array_map($awShow, array_slice($awYms, 0, 3))) . (count($awYms) > 3 ? ' and ' . (count($awYms) - 3) . ' more' : ''));
        ?>
            <details class="ph-awlist">
                <summary><i class="bi bi-house-dash"></i> <b><?= count($awYms) ?> month<?= count($awYms) === 1 ? '' : 's' ?> marked away</b> <span class="ph-sub">· <?= $e($awText) ?></span>
                    <span class="ph-awtoggle"><span class="o">Show</span><span class="c">Hide</span> <i class="bi bi-chevron-down"></i></span></summary>
            <div class="table-responsive">
                <table class="ph-table">
                    <thead><tr><th>Month</th><th>Reason</th><th>Admission fee</th><th>Kept due</th><th>Marked by</th><?php if ($canAway): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                        <?php foreach ($awayList['active'] as $a): ?>
                            <tr>
                                <td style="white-space:nowrap"><b><?= $e(date('M Y', strtotime($a['ym'] . '-01'))) ?></b></td>
                                <td><?= $e($a['reason']) ?><?= $a['source'] === 'cleanup' ? ' <span class="ph-chip grey">from concession check</span>' : '' ?></td>
                                <td><?= $a['admission_to'] ? 'Moved to ' . $e(date('M Y', strtotime($a['admission_to'] . '-01'))) : '<span class="ph-sub">–</span>' ?></td>
                                <td><?php $kd = $a['keep_due'] === null ? null : (json_decode((string)$a['keep_due'], true) ?: []);
                                    echo $kd ? $e(implode(', ', array_map(fn($k) => preg_replace('/^(fs|ssf):/', '', $k), $kd))) : '<span class="ph-sub">' . ($kd === null ? 'Other fees waived' : 'All waived') . '</span>'; ?></td>
                                <td><?= $e($a['created_name']) ?><div class="ph-sub"><?= $e(date('d M Y', strtotime($a['created_at']))) ?></div></td>
                                <?php if ($canAway): ?><td class="num"><button type="button" class="btn btn-sm btn-light" data-away-remove="<?= (int)$a['id'] ?>" data-label="<?= $e(date('M Y', strtotime($a['ym'] . '-01'))) ?>"<?= $a['has_undo'] === 't' ? ' data-undo="1"' : '' ?>><i class="bi bi-x-lg"></i> Remove</button></td><?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            </details>
        <?php endif; ?>
        <?php if ($awayList['removed']): ?>
            <details class="mt-2"><summary class="ph-sub" style="font-size:12px;cursor:pointer">Removed marks (<?= count($awayList['removed']) ?>)</summary>
                <table class="ph-table mt-1"><tbody>
                    <?php foreach ($awayList['removed'] as $a): ?>
                        <tr><td style="white-space:nowrap"><?= $e(date('M Y', strtotime($a['ym'] . '-01'))) ?></td><td><?= $e($a['reason']) ?></td>
                            <td class="ph-sub">Marked by <?= $e($a['created_name']) ?> on <?= $e(date('d M Y', strtotime($a['created_at']))) ?> · removed by <?= $e($a['removed_name']) ?> on <?= $e(date('d M Y', strtotime($a['removed_at']))) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table>
            </details>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="ph-pane on" data-pane="yr">
        <?php
        $sumFee = 0; $sumPaid = 0;
        foreach ($ledger as $ym => $row) {
            if (is_array($row) && empty($row['no_active_plan'])) $sumFee += (float)($row['month_net'] ?? 0);
            if ($row !== 'upcoming') foreach ($payList[$ym] ?? [] as $x) $sumPaid += (float)$x['amt'];
        }
        ?>
        <div class="ph-yrsum">
            <span><?= $ayStartY ?>-<?= substr((string)($ayStartY + 1), 2) ?> so far · Fee (after concession) <b>₹<?= number_format($sumFee, 0) ?></b></span>
            <span>Paid <b>₹<?= number_format($sumPaid, 0) ?></b></span>
            <span class="ph-legend"><span><i class="paid"></i>No due</span><span><i class="none"></i>Due</span><span><i class="pre"></i>Not admitted</span><?php if ($awayOn): ?><span><i class="away"></i>Away</span><?php endif; ?></span>
        </div>
        <div class="ph-months">
            <?php foreach ($ledger as $k => $row):
                if ($row === 'upcoming'): ?>
                    <div class="ph-m up"><small><?= date('M y', strtotime($k . '-01')) ?></small><span class="na">Upcoming</span></div>
                <?php continue; endif;
                $before = $doaYm && $k < $doaYm;
                $noPlan = !$row || !empty($row['no_active_plan']);
                $due = (float)($row['due_amount'] ?? 0);
                $fee = (float)($row['total_fee'] ?? 0) + (float)($row['student_specific_fees'] ?? 0);  // before concession
                $conc = (float)($row['concession_amount'] ?? 0);
                $carryAdj = 0.0;   // hand-added "carry forward" amounts are old dues, not this month's fee
                foreach ($row['student_specific_details'] ?? [] as $sd) if (stripos((string)$sd['remarks'], 'carry') !== false) $carryAdj += (float)$sd['amount'];
                $fee -= $carryAdj;
                $plist = $payList[$k] ?? [];
                $paidIn = array_sum(array_map(fn($x) => (float)$x['amt'], $plist));
                // green = nothing owed at month end, red = something owed, grey = not admitted / no plan
                $isAway = !$before && !$noPlan && !empty($row['away']);
                $cls = ($before || $noPlan) ? 'pre' : ($due <= 0.5 ? 'paid' : 'none');
                if ($isAway && $due <= 0.5) $cls = 'away';   // away and nothing owed: grey
            ?>
                <div class="ph-m <?= $cls ?> <?= $k === $date->format('Y-m') ? 'cur' : '' ?>"<?= $isAway ? ' title="' . $e('Away' . ($row['away_reason'] !== '' ? ': ' . $row['away_reason'] : '')) . '"' : '' ?>>
                    <small><?= date('M y', strtotime($k . '-01')) ?></small>
                    <?php if ($isAway): ?><span class="aw"><i class="bi bi-house-dash"></i> Away</span>
                        <?php if (!empty($row['admission_moved_to'])): ?><span class="note">Admission fee moved to <?= $e(date('M y', strtotime($row['admission_moved_to'] . '-01'))) ?></span><?php endif; ?>
                        <?php $wv = array_filter($row['away_waived'] ?? [], fn($v) => $v > 0.5); if ($wv): ?><span class="note" title="<?= $e(implode(', ', array_map(fn($k, $v) => $k . ' ₹' . number_format($v, 0), array_keys($wv), $wv))) ?>">Waived ₹<?= number_format(array_sum($wv), 0) ?></span><?php endif; ?>
                        <?php $kp = $row['away_kept'] ?? []; if ($kp): ?><span class="note" style="color:#a1503f">Kept due: <?= $e(implode(', ', array_keys($kp))) ?></span><?php endif; ?>
                        <?php if ((float)($row['concession_capped'] ?? 0) > 0.5): ?><span class="note">Concession ₹<?= number_format((float)$row['concession_capped'], 0) ?> not used (away)</span><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($before || $noPlan): ?>
                        <span class="na"><?= $before ? 'Not admitted' : 'No plan' ?></span>
                    <?php else: ?>
                        <?php
                        // When the admission fee is charged (each April and the admission month), show it apart from the monthly fee
                        $adm = (float)($row['admission_fee'] ?? 0);
                        $mon = (float)($row['monthly_fee'] ?? 0);
                        $oth = $fee - $adm - $mon;
                        if ($adm > 0.5): ?>
                            <span class="l"><span>Admission fee<?= !empty($row['admission_moved_from']) ? ' <em class="na-dash">(from ' . $e(implode(', ', array_map(fn($x) => date('M', strtotime($x . '-01')), $row['admission_moved_from']))) . ')</em>' : '' ?></span><span>₹<?= number_format($adm, 0) ?></span></span>
                            <span class="l"><span>Monthly fee</span><span>₹<?= number_format($mon, 0) ?></span></span>
                            <?php if (abs($oth) > 0.5): ?><span class="l"><span>Other fee</span><span><?= $oth < 0 ? '&ndash;' : '' ?>₹<?= number_format(abs($oth), 0) ?></span></span><?php endif; ?>
                        <?php else: ?>
                            <span class="l"><span>Fee</span><span>₹<?= number_format($fee, 0) ?></span></span>
                        <?php endif; ?>
                        <?php if (abs($carryAdj) > 0.5): ?><span class="l"><span>Old dues</span><span><?= $carryAdj < 0 ? '&ndash;' : '' ?>₹<?= number_format(abs($carryAdj), 0) ?></span></span><?php endif; ?>
                        <?php if ($conc > 0): ?><span class="l c"><span>Concession</span><span>&ndash;₹<?= number_format($conc, 0) ?></span></span><?php endif; ?>
                        <?php $cf = (float)($row['carry_forward'] ?? 0); if (abs($cf) > 0.5): ?>
                            <span class="l cf" title="<?= $cf > 0 ? 'Unpaid from earlier months' : 'Advance from earlier months' ?>"><span>Carry</span><span><?= $cf > 0 ? '+' : '&ndash;' ?>₹<?= number_format(abs($cf), 0) ?></span></span>
                        <?php endif; ?>
                        <span class="l<?= $paidIn > 0 ? ' pd' : '' ?>"><span>Paid</span><span><?= $paidIn > 0 ? '₹' . number_format($paidIn, 0) : '<span class="na-dash">NA</span>' ?></span></span>
                        <?php if ($plist): ?><span class="dates"><?= $e(implode(', ', array_map(fn($x) => date('d M', strtotime($x['d'])), array_slice($plist, 0, 3)))) ?><?= count($plist) > 3 ? '…' : '' ?></span><?php endif; ?>
                        <span class="l due"><span>Due</span><span><?= $due > 0.5 ? '₹' . number_format($due, 0) : ($due < -0.5 ? '₹' . number_format(-$due, 0) . ' adv' : 'Nil') ?></span></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<script>
    (function() {
        var root = document.getElementById('<?= $uid ?>');
        root.querySelectorAll('.ph-tab').forEach(function(t) {
            t.addEventListener('click', function() {
                root.querySelectorAll('.ph-tab').forEach(function(x) { x.classList.toggle('on', x === t); });
                root.querySelectorAll('.ph-pane').forEach(function(p) { p.classList.toggle('on', p.dataset.pane === t.dataset.pane); });
            });
        });
        // ---------- Away months ----------
        var SID = <?= json_encode($studentId) ?>;
        var changed = function() {
            // the fee page refreshes this student's row when the window closes; without it, reload the page then
            document.dispatchEvent(new CustomEvent('fee:student-changed', { detail: { id: SID } }));
            var modal = root.closest('.modal');
            if (!window.FC_ROW_REFRESH && modal && !modal.dataset.awayReload) { modal.dataset.awayReload = '1'; modal.addEventListener('hidden.bs.modal', function() { location.reload(); }, { once: true }); }
        };
        var reload = function(tab) {
            var host = root.parentNode;
            if (!window.jQuery || !host) { location.reload(); return; }
            host.querySelectorAll('.ph-months, [data-pane=away] table').forEach(function(x) { x.style.opacity = '.45'; });
            jQuery(host).load(<?= json_encode($awUrl ?? '') ?>, function() {
                var t = host.querySelector('.ph-tab[data-pane="' + tab + '"]'); if (t) t.click();
            });
        };
        var esc = function(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
        var inr = function(v) { return '₹' + Math.round(+v || 0).toLocaleString('en-IN'); };
        var spin = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>';
        // one request at a time: the button shows a spinner, the form is locked, and a note shows up on a slow connection
        var busyN = 0, slowT = null;
        var post = function(data, btn, text) {
            var fd = new FormData();
            Object.keys(data).forEach(function(k) { [].concat(data[k]).forEach(function(v) { fd.append(k, v); }); });
            fd.append('student_id', SID);
            var old = btn ? btn.innerHTML : '', slow = root.querySelector('.ph-slow');
            if (btn) { btn.disabled = true; btn.innerHTML = spin + esc(text || 'Please wait…'); }
            busyN++;
            root.querySelectorAll('[data-away-form] select, [data-away-form] input, [data-away-form] button, [data-away-remove]').forEach(function(x) { x.disabled = true; });
            clearTimeout(slowT); slowT = setTimeout(function() { if (slow) slow.classList.remove('d-none'); }, 8000);
            var done = function() {
                if (--busyN > 0) return;
                clearTimeout(slowT); if (slow) slow.classList.add('d-none');
                root.querySelectorAll('[data-away-form] select, [data-away-form] input, [data-away-form] button, [data-away-remove]').forEach(function(x) { x.disabled = false; });
                if (btn) btn.innerHTML = old;
                var ff = root.querySelector('[data-away-form]');
                if (ff && ff.to) ff.querySelector('[data-mp=to] .ph-mp-btn').disabled = !ff.from.value;
            };
            return fetch('fee_away_api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(j) { done(); return j; }, function(e) { done(); throw e; });
        };
        var f = root.querySelector('[data-away-form]');
        if (f) {
            var msg = f.querySelector('[data-msg]'), det = f.querySelector('[data-detail]'), cancel = f.querySelector('[data-cancel]'), save = f.querySelector('[data-save]');
            var SAVE_HTML = save.innerHTML, needConfirm = false;
            // one button only: after a warning the same button asks "Yes, mark away"; any change goes back to normal
            var setConfirm = function(on) {
                needConfirm = on;
                save.classList.toggle('btn-dark', !on); save.classList.toggle('btn-warning', on);
                save.innerHTML = on ? '<i class="bi bi-exclamation-triangle"></i> Yes, mark away' : SAVE_HTML;
                cancel.classList.toggle('d-none', !on);
            };
            // short month list: "Apr 2026 – Dec 2026 (9 months)" when the months follow one another
            var monthsText = function(list) { return list.length > 2 ? list[0] + ' – ' + list[list.length - 1] + ' (' + list.length + ' months)' : list.join(', '); };
            var last = null, admPicked = null, seq = 0;
            var addM = function(ym, n) { var y = +ym.slice(0, 4), m = +ym.slice(5) - 1 + n; y += Math.floor(m / 12); m = ((m % 12) + 12) % 12; return y + '-' + String(m + 1).padStart(2, '0'); };
            var label = function(ym) { return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+ym.slice(5) - 1] + ' ' + ym.slice(0, 4); };
            var range = function() { var a = f.from.value, b = f.to.value; return a > b ? [b, a] : [a, b]; };
            var kept = function() { return [].map.call(det.querySelectorAll('[data-part]'), function(c) { return c.checked ? null : c.value; }).filter(Boolean); };
            var paint = function() {   // concession lines follow the waive / keep ticks
                var k = kept();
                det.querySelectorAll('[data-part]').forEach(function(c) {
                    var st = c.closest('tr').querySelector('.st');
                    st.className = 'st ' + (c.checked ? 'w' : 'k'); st.textContent = c.checked ? 'Waived' : 'Kept due – carries forward';
                });
                det.querySelectorAll('[data-con]').forEach(function(tr) {
                    var keys = JSON.parse(tr.dataset.con), keep = keys.indexOf('adm') >= 0 || keys.some(function(x) { return k.indexOf(x) >= 0; });
                    var st = tr.querySelector('.st'); st.className = 'st ' + (keep ? 'k' : 'z'); st.textContent = keep ? 'Stays (its fee is kept)' : 'Set to ₹0';
                });
            };
            var render = function(j) {
                var r = range(), rows = '';
                if (j.monthly > 0) rows += '<tr><td>Monthly fee</td><td class="ph-sub">' + esc(monthsText(j.months)) + '</td><td class="num">' + inr(j.monthly) + '</td><td><span class="st w">Waived (away)</span></td></tr>';
                j.parts.forEach(function(p) {
                    rows += '<tr><td>' + esc(p.label) + '</td><td class="ph-sub">' + esc(p.months) + '</td><td class="num">' + inr(p.total) + '</td>' +
                        '<td><label class="form-check mb-0"><input class="form-check-input" type="checkbox" data-part value="' + esc(p.key) + '" checked> <span class="st w">Waived</span></label></td></tr>';
                });
                j.admission.forEach(function(a) {
                    var opts = '';
                    for (var i = 1; i <= 12; i++) { var ym = addM(r[1], i); opts += '<option value="' + ym + '"' + (ym === admPicked ? ' selected' : '') + '>' + label(ym) + (i === 1 ? ' (month back)' : '') + '</option>'; }
                    rows += '<tr><td>Admission fee</td><td class="ph-sub">' + esc(a.month) + '</td><td class="num">' + inr(a.amount) + '</td><td>' +
                        '<label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="move_admission" value="1"> Move to</label> ' +
                        '<select name="admission_to" class="form-select form-select-sm d-inline-block" style="width:auto">' + opts + '</select>' +
                        '<div class="ph-sub" style="font-size:11px">Not ticked: stays due in ' + esc(a.month) + '.</div></td></tr>';
                });
                if (j.carry > 0) rows += '<tr><td>Old dues (carry forward entries)</td><td class="ph-sub">' + esc(monthsText(j.months)) + '</td><td class="num">' + inr(j.carry) + '</td><td><span class="st k">Stays due</span></td></tr>';
                var html = '<div class="ph-sub mt-2" style="font-size:12px">Will mark <b>' + esc(monthsText(j.months)) + '</b> away' + (j.skipped.length ? ' (' + esc(j.skipped.join(', ')) + ' already away)' : '') + '. Untick a fee to keep it due – it then carries forward to the next month.</div>';
                if (rows) html += '<table class="ph-away-tbl"><thead><tr><th>Fee</th><th>Months</th><th class="num">Amount</th><th>When away</th></tr></thead><tbody>' + rows + '</tbody></table>';
                if (j.concessions.length) {
                    html += '<table class="ph-away-tbl"><thead><tr><th>Concession</th><th>Month</th><th class="num">Amount</th><th>When away</th></tr></thead><tbody>' +
                        j.concessions.map(function(c) { return '<tr data-con=\'' + esc(JSON.stringify(c.keys)) + '\'><td>#' + c.id + ' · ' + esc(c.fee) + '<div class="ph-sub" style="font-size:11px">' + esc(c.reason) + '</div></td><td>' + esc(c.month) + '</td><td class="num">' + inr(c.amount) + '</td><td><span class="st z">Set to ₹0</span></td></tr>'; }).join('') +
                        '</tbody></table><div class="ph-sub" style="font-size:11px">Set to ₹0 in the concession list (with a note); removing the away mark puts them back. Concessions that run over several months are not changed – an away month just does not use them.</div>';
                }
                det.innerHTML = html;
                det.querySelectorAll('[data-part]').forEach(function(c) { c.addEventListener('change', paint); });
                var mv = det.querySelector('[name=admission_to]');
                if (mv) mv.addEventListener('change', function() { admPicked = mv.value; det.querySelector('[name=move_admission]').checked = true; });
                paint();
            };
            var check = function() {
                setConfirm(false); msg.innerHTML = '';
                var r = range(), my = ++seq;
                if (!f.from.value || !f.to.value) { det.innerHTML = ''; save.disabled = true; return; }   // wait for both months
                det.innerHTML = '<div class="ph-skel" style="width:60%"></div><div class="ph-skel"></div><div class="ph-skel" style="width:80%"></div>';
                post({ action: 'check', from: r[0], to: r[1] }, null).then(function(j) {
                    if (my !== seq) return;
                    last = j;
                    if (!j.ok) { det.innerHTML = ''; msg.innerHTML = '<span class="text-danger">' + esc(j.message) + '</span>'; save.disabled = true; return; }
                    render(j); save.disabled = false;
                    resetChips();
                }).catch(function() { if (my === seq) { det.innerHTML = ''; save.disabled = true; msg.innerHTML = '<span class="text-danger">Could not load the details. Check the connection and choose the month again.</span>'; } });
            };
            // nothing is loaded until both months are chosen; "to" only offers months from "from" on
            // ---- month pickers: a small year + 12-month grid in place of long dropdowns
            var mpLabel = function(ym) { return ym ? label(ym) : 'Choose month…'; };
            var mpSet = function(name, ym) {
                f[name].value = ym || '';
                f.querySelector('[data-mp=' + name + '] .ph-mp-btn').textContent = mpLabel(ym);
                f[name].dispatchEvent(new Event('change'));
            };
            var mpClose = function() { f.querySelectorAll('.ph-mp-pop').forEach(function(p) { p.remove(); }); f.querySelectorAll('.ph-mp-btn').forEach(function(b) { b.setAttribute('aria-expanded', 'false'); }); };
            f.querySelectorAll('[data-mp]').forEach(function(box) {
                var name = box.dataset.mp, btn = box.querySelector('.ph-mp-btn');
                btn.addEventListener('click', function(e) {
                    e.stopPropagation();
                    var open = box.querySelector('.ph-mp-pop'); mpClose(); if (open) return;
                    var min = name === 'to' && f.from.value ? f.from.value : box.dataset.min, max = box.dataset.max;
                    var year = +((f[name].value || (name === 'to' && f.from.value) || max).slice(0, 4));
                    var pop = document.createElement('div'); pop.className = 'ph-mp-pop'; pop.setAttribute('role', 'dialog');
                    var draw = function() {
                        var html = '<div class="ph-mp-head"><button type="button" data-y="-1" aria-label="Previous year"' + (year <= +min.slice(0, 4) ? ' disabled' : '') + '><i class="bi bi-chevron-left"></i></button>' + year +
                            '<button type="button" data-y="1" aria-label="Next year"' + (year >= +max.slice(0, 4) ? ' disabled' : '') + '><i class="bi bi-chevron-right"></i></button></div><div class="ph-mp-grid">';
                        for (var m = 1; m <= 12; m++) {
                            var ym = year + '-' + String(m).padStart(2, '0');
                            html += '<button type="button" data-ym="' + ym + '" class="' + (ym === f[name].value ? 'on ' : '') + (ym === max ? 'now' : '') + '"' + (ym < min || ym > max ? ' disabled' : '') + '>' +
                                ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][m - 1] + '</button>';
                        }
                        pop.innerHTML = html + '</div>';
                    };
                    draw();
                    pop.addEventListener('click', function(ev) {
                        ev.stopPropagation();
                        var y = ev.target.closest('[data-y]'), mo = ev.target.closest('[data-ym]');
                        if (y && !y.disabled) { year += +y.dataset.y; draw(); }
                        if (mo && !mo.disabled) { mpClose(); mpSet(name, mo.dataset.ym); btn.focus(); }
                    });
                    // fixed to the screen so the modal's scrolling area can't cut it off; it opens upwards when there is no room below
                    box.appendChild(pop); btn.setAttribute('aria-expanded', 'true');
                    var rc = btn.getBoundingClientRect(), ph = pop.offsetHeight;
                    pop.style.left = Math.max(8, Math.min(rc.left, window.innerWidth - pop.offsetWidth - 8)) + 'px';
                    pop.style.top = (rc.bottom + 4 + ph > window.innerHeight && rc.top - 4 - ph > 0 ? rc.top - 4 - ph : rc.bottom + 4) + 'px';
                    var first = pop.querySelector('.ph-mp-grid .on') || pop.querySelector('.ph-mp-grid button:not(:disabled)'); if (first) first.focus();
                });
            });
            document.addEventListener('click', mpClose);
            document.addEventListener('scroll', mpClose, true);   // a fixed pop-up would float away from its field
            f.addEventListener('keydown', function(e) { if (e.key === 'Escape' && f.querySelector('.ph-mp-pop')) { e.stopPropagation(); mpClose(); } });
            // reason suggestions
            var chipsBox = f.querySelector('.ph-reasons'), chipsBase = chipsBox ? chipsBox.innerHTML : '', aiSeq = 0;
            if (chipsBox) chipsBox.addEventListener('click', function(e) { var c = e.target.closest('[data-reason]'); if (c) { f.reason.value = c.dataset.reason; f.reason.focus(); } });
            // reasons written by Gemini for the months chosen; the usual chips stay if it is slow or fails
            var aiFor = '';
            var resetChips = function() { if (chipsBox && aiFor && aiFor !== f.from.value + '|' + f.to.value) { aiSeq++; aiFor = ''; chipsBox.innerHTML = chipsBase; } };
            var suggest = function() {
                if (!chipsBox) return;
                if (!f.from.value || !f.to.value) { msg.innerHTML = '<span class="ph-sub">Choose both months first – the suggestions are written for them.</span>'; return; }
                aiFor = f.from.value + '|' + f.to.value;
                chipsBox.querySelectorAll('[data-ai-wait]').forEach(function(x) { x.remove(); });
                var my = ++aiSeq, fd = new FormData();
                fd.append('action', 'suggest'); fd.append('student_id', SID);
                fd.append('from', f.from.value); fd.append('to', f.to.value);
                var mv = det.querySelector('[name=move_admission]'), at = det.querySelector('[name=admission_to]');
                if (mv && mv.checked && at) { fd.append('move_admission', '1'); fd.append('admission_to', at.value); }
                chipsBox.insertAdjacentHTML('afterbegin', '<span class="ph-rlabel" data-ai-wait><span class="spinner-border spinner-border-sm" style="width:10px;height:10px;border-width:1.5px"></span> Writing suggestions for these months…</span>');
                fetch('fee_away_api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(j) {
                        if (my !== aiSeq) return;
                        if (!j.ok || !j.reasons || !j.reasons.length) { chipsBox.innerHTML = chipsBase; aiFor = ''; msg.innerHTML = '<span class="ph-sub">' + esc(j.message || 'No suggestions right now.') + ' The usual ones are below.</span>'; return; }
                        chipsBox.innerHTML = '<span class="ph-rlabel"><i class="bi bi-stars"></i> Suggested for these months</span>' +
                            j.reasons.map(function(x) { return '<button type="button" class="ph-rchip ai" data-reason="' + esc(x) + '">' + esc(x) + '</button>'; }).join('');
                    })
                    .catch(function() { if (my === aiSeq) { chipsBox.innerHTML = chipsBase; aiFor = ''; } });
            };
            var aiBtn = f.querySelector('[data-ai-suggest]');
            if (aiBtn) aiBtn.addEventListener('click', suggest);
            var syncTo = function() {
                f.querySelector('[data-mp=to] .ph-mp-btn').disabled = !f.from.value;
                if (f.to.value && (!f.from.value || f.to.value < f.from.value)) { f.to.value = ''; f.querySelector('[data-mp=to] .ph-mp-btn').textContent = mpLabel(''); }
            };
            f.from.addEventListener('change', function() {
                admPicked = null; syncTo();
                if (!f.to.value) { resetChips(); det.innerHTML = ''; setConfirm(false); save.disabled = true; msg.innerHTML = f.from.value ? '<span class="ph-sub">Now choose the last month away.</span>' : ''; return; }
                check();
            });
            f.to.addEventListener('change', function() { admPicked = null; check(); });
            // a change to the fees or the admission choice after a warning asks again
            det.addEventListener('change', function() { if (needConfirm) { setConfirm(false); msg.innerHTML = ''; } });
            cancel.addEventListener('click', function() { setConfirm(false); msg.innerHTML = ''; });
            var send = function(confirmIt, btn) {
                var r = range(), reason = f.reason.value.trim();
                if (reason.length < 3) { msg.innerHTML = '<span class="text-danger">Please write a short reason.</span>'; f.reason.focus(); return; }
                var mvTick = det.querySelector('[name=move_admission]'), mvSel = det.querySelector('[name=admission_to]');
                post({ action: 'mark', from: r[0], to: r[1], reason: reason, keep: kept(), confirm: confirmIt ? '1' : '0',
                       move_admission: mvTick && mvTick.checked ? '1' : '0', admission_to: mvSel ? mvSel.value : '' }, btn, 'Saving…').then(function(j) {
                    if (j.need_confirm) {
                        msg.innerHTML = '<b>Please check before saving:</b><ul>' + j.warnings.map(function(w) { return '<li>' + esc(w) + '</li>'; }).join('') + '</ul>Press <b>Yes, mark away</b> to save, or Cancel.';
                        setConfirm(true); return;
                    }
                    if (!j.ok) { msg.innerHTML = '<span class="text-danger">' + esc(j.message) + '</span>'; return; }
                    msg.innerHTML = '<span class="text-success"><i class="bi bi-check2-circle"></i> ' + esc(j.message) + '</span>';
                    root.querySelectorAll('[data-away-form] select, [data-away-form] input, [data-away-form] button').forEach(function(x) { x.disabled = true; });
                    changed(); reload('away');
                }).catch(function() { msg.innerHTML = '<span class="text-danger">Could not save – the connection dropped. Open the Away months tab again to see if it was saved before trying again.</span>'; });
            };
            f.addEventListener('submit', function(ev) { ev.preventDefault(); if (!save.disabled) send(needConfirm, save); });
            syncTo();
        }
        root.querySelectorAll('[data-away-remove]').forEach(function(b) {
            b.addEventListener('click', function() {
                if (b.dataset.sure !== '1') {
                    b.dataset.sure = '1'; b.classList.replace('btn-light', 'btn-danger');
                    b.innerHTML = b.dataset.undo ? 'Remove and put concessions back?' : 'Remove ' + esc(b.dataset.label) + '?';
                    setTimeout(function() { if (b.isConnected && b.dataset.sure === '1') { b.dataset.sure = ''; b.classList.replace('btn-danger', 'btn-light'); b.innerHTML = '<i class="bi bi-x-lg"></i> Remove'; } }, 4000);
                    return;
                }
                b.dataset.sure = '';
                post({ action: 'remove', id: b.dataset.awayRemove }, b, 'Removing…').then(function(j) {
                    if (!j.ok) { alert(j.message); return; }
                    changed(); reload('away');
                }).catch(function() { alert('Could not remove – the connection dropped. Please try again.'); });
            });
        });
    })();
</script>
