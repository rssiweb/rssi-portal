<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only: refuse requests from anyone who is not logged in.
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Your session has ended. Please log in again.', 'message' => 'Your session has ended. Please log in again.']);
    exit;
}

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
    for ($i = 0; $i < 12; $i++) {
        $ym = fl_add_months(sprintf('%04d-04', $ayStartY), $i);
        if ($ym > $selYmH) { $ledger[$ym] = 'upcoming'; continue; }
        [$yy, $mm] = explode('-', $ym);
        $row = fl_compute($con, [$stRow], $yy, $mm)[0] ?? null;
        $ledger[$ym] = $row;
        if ($ym === $selYmH && $row) {
            foreach ($row['score']['months'] as $mo) $statusByYm[$mo['ym']] = $mo;
        }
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
            <span class="ph-legend"><span><i class="paid"></i>No due</span><span><i class="none"></i>Due</span><span><i class="pre"></i>Not admitted</span></span>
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
                $cls = ($before || $noPlan) ? 'pre' : ($due <= 0.5 ? 'paid' : 'none');
            ?>
                <div class="ph-m <?= $cls ?> <?= $k === $date->format('Y-m') ? 'cur' : '' ?>">
                    <small><?= date('M y', strtotime($k . '-01')) ?></small>
                    <?php if ($before || $noPlan): ?>
                        <span class="na"><?= $before ? 'Not admitted' : 'No plan' ?></span>
                    <?php else: ?>
                        <?php
                        // When the admission fee is charged (each April and the admission month), show it apart from the monthly fee
                        $adm = (float)($row['admission_fee'] ?? 0);
                        $mon = (float)($row['monthly_fee'] ?? 0);
                        $oth = $fee - $adm - $mon;
                        if ($adm > 0.5): ?>
                            <span class="l"><span>Admission fee</span><span>₹<?= number_format($adm, 0) ?></span></span>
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
    })();
</script>
