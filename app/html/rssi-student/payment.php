<?php
require_once __DIR__ . '/includes/sp_core.php';
sp_start('payment');
$s = $SP['student'];
$can = sp_allowed_pages();
$f = sp_fees($con, $s);
$due = ($f && empty($f['no_active_plan'])) ? (float)$f['due_amount'] : null;

/* Registered-user payment links, the same as on https://www.rssi.in/payment */
const SP_PAY_LINKS = [
    ['Paytm', 'https://paytm.me/Mwn0-MRE', 'UPI, cards, wallets and net banking through Paytm'],
    ['ICICI Bank (Eazypay)', 'https://eazypay.icicibank.com/eazypayLink?P1=O4KjQWpga/LCysq20YV2yg==', 'UPI, cards and net banking through ICICI Bank'],
];

sp_header('Pay fees', 'payment');
?>
<style>
    .py-opt { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; display: flex; gap: 14px; align-items: center; flex-wrap: wrap; background: #fff; }
    .py-opt + .py-opt { margin-top: 12px; }
    .py-opt .ic { width: 44px; height: 44px; border-radius: 12px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex: none; }
    .py-steps { counter-reset: s; list-style: none; padding: 0; margin: 0; }
    .py-steps li { counter-increment: s; display: flex; gap: 10px; padding: 7px 0; }
    .py-steps li::before { content: counter(s); width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .8rem; display: flex; align-items: center; justify-content: center; flex: none; }
    .py-copy { border: 1px dashed var(--rm-line); border-radius: 8px; padding: 2px 8px; font-family: ui-monospace, monospace; background: var(--rm-soft); }
</style>
<div class="sp-title mb-3">
    <h1>Pay fees</h1>
    <p>Pay online in a few steps. Your payment is matched to you by your Student ID.</p>
</div>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-body pt-4">
                <?php if ($due === null): ?>
                    <div class="sp-note warn mb-3"><i class="bi bi-exclamation-circle ic"></i><div><h3>We could not work out your amount</h3><p>Your fee plan is not set up yet. Please ask your centre in-charge how much to pay.</p></div></div>
                <?php elseif ($due > 0.5): ?>
                    <div class="sp-note warn mb-3"><i class="bi bi-wallet2 ic"></i>
                        <div>
                            <h3>Amount due: <?php echo sp_money($due); ?></h3>
                            <p>For fees up to <?php echo date('F Y'); ?>.<?php if (isset($can['fees'])): ?> <a href="myfees.php">See the details</a><?php endif; ?></p>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="sp-note ok mb-3"><i class="bi bi-check-circle-fill ic"></i><div><h3>Nothing due right now</h3><p>You can still pay in advance if your centre has asked you to.</p></div></div>
                <?php endif; ?>

                <h5 class="card-title pb-1">Choose how to pay</h5>
                <?php foreach (SP_PAY_LINKS as [$name, $url, $note]): ?>
                    <div class="py-opt">
                        <span class="ic"><i class="bi bi-credit-card-2-front"></i></span>
                        <div class="flex-grow-1"><b><?php echo sp_e($name); ?></b><div class="small text-muted"><?php echo sp_e($note); ?></div></div>
                        <a class="btn btn-primary" href="<?php echo sp_e($url); ?>" target="_blank" rel="noopener">Pay now <i class="bi bi-box-arrow-up-right"></i></a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Steps</h5>
                <ol class="py-steps">
                    <li><div>Tap <b>Pay now</b> on one of the options.</div></li>
                    <li><div>Enter the amount<?php echo $due > 0.5 ? ': <b>' . sp_money($due) . '</b>' : ''; ?>.</div></li>
                    <li><div>Where it asks for a note, name or reference, write your Student ID <span class="py-copy" id="sid"><?php echo sp_e($s['student_id']); ?></span> <button type="button" class="btn btn-link btn-sm p-0" id="copySid">Copy</button></div></li>
                    <li><div>Finish the payment and keep the receipt or transaction ID.</div></li>
                    <li><div>Show the receipt to your centre in-charge. Once recorded, it appears under <?php echo isset($can['fees']) ? '<a href="myfees.php">My fees</a>' : 'My fees'; ?>.</div></li>
                </ol>
            </div>
        </div>
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Good to know</h5>
                <ul class="small mb-0 ps-3">
                    <li>Fees are due by the <?php echo FL_ONTIME_DAY; ?>th of each month.</li>
                    <li>Unpaid amounts carry into the next month.</li>
                    <li>Results may be held back while fees are due.</li>
                    <li>Never share your password or OTP with anyone, including RSSI staff.</li>
                </ul>
                <div class="mt-3"><?php echo sp_help(); ?></div>
            </div>
        </div>
    </div>
</div>
<?php
sp_footer('<script>document.getElementById("copySid").addEventListener("click", function () { const t = document.getElementById("sid").textContent.trim(); (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(() => { this.textContent = "Copied"; }).catch(() => { this.textContent = "Select and copy"; }); });</script>');
