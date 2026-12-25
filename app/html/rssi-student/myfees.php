<?php
require_once __DIR__ . '/includes/sp_core.php';
require_once __DIR__ . '/includes/sp_data.php';
sp_start('fees');
$s = $SP['student'];
$sid = (string)$s['student_id'];
$can = sp_allowed_pages();

/* Same numbers as the staff Fee Collection page (app/util/fee_ledger.php) */
$f = sp_fees($con, $s, true);
$noPlan = !$f || !empty($f['no_active_plan']);
$payments = spd_payments($con, $sid);

$selYm = date('Y-m');
$ayStart = (int)date('n') >= 4 ? date('Y') . '-04' : (date('Y') - 1) . '-04';
$months = [];
foreach ($f['year_months'] ?? [] as $ym => $m) if ($ym >= $ayStart) $months[$ym] = $m;
krsort($months);
$statusLook = [
    'ontime' => ['ok', 'Paid on time'], 'late' => ['ok', 'Paid late'], 'cleared' => ['warn', 'Paid in a later month'],
    'partial' => ['warn', 'Part paid'], 'unpaid' => ['bad', 'Not paid'], 'open' => ['info', 'This month'],
];
$paidYear = 0;
foreach ($payments as $p) {
    $t = strtotime($p['collection_date'] ?? '');
    if ($t && date('Y-m', $t) >= $ayStart && date('Y-m', $t) <= fl_add_months($ayStart, 11)) $paidYear += (float)$p['amount'];
}

sp_header('My fees', 'fees');
?>
<div class="sp-title mb-3">
    <h1>My fees</h1>
    <p>Your fees for this academic year (April <?php echo substr($ayStart, 0, 4); ?> – March <?php echo (int)substr($ayStart, 0, 4) + 1; ?>), and the payments we have received.</p>
</div>

<?php if ($noPlan): ?>
    <div class="sp-note warn mb-3"><i class="bi bi-exclamation-circle ic"></i>
        <div><h3>Your fee plan is not set up yet</h3><p>We cannot work out your fees until your class and plan are set. Please ask your centre in-charge.</p></div>
    </div>
<?php else: $due = (float)$f['due_amount']; ?>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="sp-stat">
                <div class="k">Due now</div>
                <div class="v <?php echo $due > 0.5 ? 'text-danger' : 'text-success'; ?>"><?php echo $due > 0.5 ? sp_money($due) : ($due < -0.5 ? sp_money(-$due) . ' ahead' : 'Nothing due'); ?></div>
                <div class="n"><?php echo $due > 0.5 ? 'Please pay by the ' . FL_ONTIME_DAY . 'th of the month.' : 'Thank you for paying on time.'; ?></div>
                <?php if ($due > 0.5 && isset($can['payment'])): ?><a class="btn btn-sm btn-primary mt-2" href="payment.php"><i class="bi bi-credit-card"></i> Pay now</a><?php endif; ?>
            </div>
        </div>
        <div class="col-md-4">
            <div class="sp-stat">
                <div class="k">Fee for <?php echo date('F'); ?></div>
                <div class="v"><?php echo sp_money($f['month_net']); ?></div>
                <div class="n"><?php echo sp_e($f['plan_class'] . ' · ' . $f['plan_type'] . ($f['location_name'] ? ' · ' . $f['location_name'] : '')); ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="sp-stat">
                <div class="k">Paid this academic year</div>
                <div class="v"><?php echo sp_money($paidYear); ?></div>
                <div class="n"><?php echo count($payments) ? 'Last payment ' . sp_e(sp_date($payments[0]['collection_date'])) : 'No payments yet'; ?></div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-5">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title">How <?php echo date('F'); ?>'s amount is made up</h5>
                    <table class="table table-sm mb-0">
                        <tbody>
                            <?php if ($f['admission_fee'] > 0): ?><tr><td>Admission fee</td><td class="text-end"><?php echo sp_money($f['admission_fee']); ?></td></tr><?php endif; ?>
                            <tr><td>Monthly fee</td><td class="text-end"><?php echo sp_money($f['monthly_fee']); ?></td></tr>
                            <?php if ($f['miscellaneous'] > 0): ?><tr><td>Other fees</td><td class="text-end"><?php echo sp_money($f['miscellaneous']); ?></td></tr><?php endif; ?>
                            <?php foreach ($f['student_specific_details'] as $x): ?>
                                <tr><td><?php echo sp_e($x['category']); ?><?php echo $x['remarks'] ? '<br><small class="text-muted">' . sp_e($x['remarks']) . '</small>' : ''; ?></td><td class="text-end"><?php echo sp_money($x['amount']); ?></td></tr>
                            <?php endforeach; ?>
                            <?php if ($f['concession_amount'] > 0): ?><tr><td>Concession</td><td class="text-end text-success">− <?php echo sp_money($f['concession_amount']); ?></td></tr><?php endif; ?>
                            <tr class="fw-semibold"><td>This month</td><td class="text-end"><?php echo sp_money($f['month_net']); ?></td></tr>
                            <?php if (abs($f['carry_forward']) > 0.5): ?><tr><td><?php echo $f['carry_forward'] > 0 ? 'Unpaid from earlier months' : 'Paid ahead in earlier months'; ?></td><td class="text-end"><?php echo $f['carry_forward'] > 0 ? '+ ' . sp_money($f['carry_forward']) : '− ' . sp_money(-$f['carry_forward']); ?></td></tr><?php endif; ?>
                            <?php if ($f['core_paid_amount'] > 0): ?><tr><td>Paid for <?php echo date('F'); ?></td><td class="text-end text-success">− <?php echo sp_money($f['core_paid_amount']); ?></td></tr><?php endif; ?>
                            <tr class="fw-bold border-top"><td>Due now</td><td class="text-end <?php echo $due > 0.5 ? 'text-danger' : ''; ?>"><?php echo sp_money(max(0, $due)); ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title">Month by month</h5>
                    <?php if (!$months): ?>
                        <div class="sp-empty">No months to show yet.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table sp-table mb-0">
                                <thead><tr><th>Month</th><th class="text-end">Fee</th><th class="text-end">Paid</th><th>Status</th></tr></thead>
                                <tbody>
                                    <?php foreach ($months as $ym => $m): [$tone, $label] = $statusLook[$m['status']] ?? ['', $m['status']]; ?>
                                        <tr>
                                            <td><?php echo date('F Y', strtotime($ym . '-01')); ?></td>
                                            <td class="text-end"><?php echo sp_money($m['fee']); ?></td>
                                            <td class="text-end"><?php echo sp_money($m['paid']); ?></td>
                                            <td><span class="sp-pill <?php echo $tone; ?>"><?php echo sp_e($label); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-muted mt-2 mb-0">"Paid on time" means paid in full by the <?php echo FL_ONTIME_DAY; ?>th of that month. Payments clear the oldest unpaid month first.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <h5 class="card-title">Payments received <span>· <?php echo count($payments); ?></span></h5>
        <?php if (!$payments): ?>
            <div class="sp-empty">No payments recorded yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table sp-table mb-0">
                    <thead><tr><th>Date</th><th>For</th><th>Type</th><th class="text-end">Amount</th><th>Paid by</th><th>Reference</th></tr></thead>
                    <tbody>
                        <?php foreach ($payments as $i => $p):
                            $old = ($t = strtotime($p['collection_date'] ?? '')) && date('Y-m', $t) < $ayStart; ?>
                            <tr class="<?php echo $old ? 'py-old d-none' : ''; ?>">
                                <td><?php echo sp_e(sp_date($p['collection_date'])); ?></td>
                                <td><?php echo sp_e($p['month'] . ' ' . $p['academic_year']); ?></td>
                                <td><?php echo sp_e($p['category_name']); ?></td>
                                <td class="text-end fw-semibold"><?php echo sp_money($p['amount']); ?></td>
                                <td><?php echo sp_e(ucfirst((string)$p['payment_type'])); ?></td>
                                <td class="text-muted small"><?php echo sp_e($p['transaction_id'] ?: '—'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php $olderCount = count(array_filter($payments, fn($p) => ($t = strtotime($p['collection_date'] ?? '')) && date('Y-m', $t) < $ayStart)); if ($olderCount): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary mt-2" onclick="document.querySelectorAll('.py-old').forEach(r => r.classList.remove('d-none')); this.remove();">Show <?php echo $olderCount; ?> older payment<?php echo $olderCount === 1 ? '' : 's'; ?></button>
        <?php endif; ?>
        <p class="small text-muted mt-3 mb-0">Paid but not shown here? It can take a few days for an online payment to be recorded. If it is missing after that, show your payment receipt to your centre in-charge.</p>
    </div>
</div>
<?php
sp_footer();
