<?php
/**
 * Public page (no login): checks that a payslip issued by RSSI is genuine.
 * Opened from the QR code on a payslip (?t=<signed token>) or by typing the reference and the code printed beside the QR.
 * Shows only what is needed to match the paper: reference, pay month, partly hidden name, employee ID, issue date.
 * Net pay is never shown; a visitor can only check whether the amount on their copy matches.
 */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/rssi-member/payslip_verify_util.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$token = trim((string)($_REQUEST['t'] ?? ''));
$refIn = trim((string)($_REQUEST['ref'] ?? ''));   // references are lower case; the lookup ignores case
$codeIn = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_REQUEST['code'] ?? '')));
$state = 'form';      // form | ok | bad | limited
$slip = null;
$amountResult = null; // null | 'match' | 'nomatch' | 'limited' | 'invalid'

if ($token !== '' || ($refIn !== '' && $codeIn !== '')) {
    if (!psv_allow('lookup', 60, 3600)) {
        $state = 'limited';
    } else {
        $ref = $token !== '' ? (string)strstr($token, '.', true) : $refIn;
        $slip = $ref !== '' ? psv_load($con, $ref) : null;
        if (!$slip) {
            $state = 'bad';
        } else {
            $net = (float)$slip['net_pay'];
            $valid = $token !== ''
                ? hash_equals(psv_token($slip['payslip_entry_id'], $slip['paymonth'], $slip['payyear'], $net), $token)
                : hash_equals(str_replace('-', '', psv_code($slip['payslip_entry_id'], $slip['paymonth'], $slip['payyear'], $net)), $codeIn);
            // Every failed check gets the same answer, so guessing cannot tell whether a reference exists
            $state = $valid ? 'ok' : 'bad';
            if (!$valid) $slip = null;
        }
    }
}

// Optional: does the net pay on the visitor's copy match? (never reveals the amount)
if ($state === 'ok' && isset($_POST['amount'])) {
    $raw = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string)$_POST['amount']));
    if ($raw === '' || !is_numeric($raw)) $amountResult = 'invalid';
    elseif (!psv_allow('amount|' . $slip['payslip_entry_id'], 5, 3600)) $amountResult = 'limited';
    else $amountResult = ((int)round((float)$raw * 100) === (int)round((float)$slip['net_pay'] * 100)) ? 'match' : 'nomatch';
}
$month = $slip ? date('F', mktime(0, 0, 0, (int)$slip['paymonth'], 1)) . ' ' . $slip['payyear'] : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Verify a payslip · RSSI</title>
    <link href="img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; }
        body { background: #f1f4f9; color: var(--ink); }
        .wrap { max-width: 520px; margin: 0 auto; padding: 28px 14px 40px; }
        .brand { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
        .brand img { height: 40px; }
        .brand .t { font-size: .8rem; color: var(--sub); line-height: 1.3; }
        .box { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 22px; box-shadow: 0 4px 18px rgba(15, 23, 42, .05); }
        .res { display: flex; gap: 14px; align-items: flex-start; border-radius: 12px; padding: 14px 16px; margin-bottom: 18px; }
        .res i { font-size: 1.8rem; line-height: 1; }
        .res .h { font-weight: 700; font-size: 1.08rem; }
        .res .s { font-size: .86rem; }
        .res.ok { background: #e9f7ee; color: #1e6b3a; }
        .res.bad { background: #fdecec; color: #a61b1b; }
        .res.warn { background: #fff6dc; color: #7a5600; }
        .kv { display: grid; grid-template-columns: 130px minmax(0, 1fr); gap: 8px 12px; font-size: .93rem; }
        .kv .k { color: var(--sub); }
        .kv .v { font-weight: 600; }
        .sec { border-top: 1px solid var(--line); margin-top: 18px; padding-top: 16px; }
        .sec .t { font-weight: 650; }
        .sec .s { font-size: .84rem; color: var(--sub); margin-bottom: 10px; }
        .form-control { border-radius: 9px; border-color: #d5dde7; }
        .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
        .note { font-size: .78rem; color: var(--sub); margin-top: 16px; text-align: center; }
        .mini { font-size: .86rem; padding: 8px 12px; border-radius: 9px; margin-top: 10px; }
        .mini.ok { background: #e9f7ee; color: #1e6b3a; }
        .mini.bad { background: #fdecec; color: #a61b1b; }
        .mini.warn { background: #fff6dc; color: #7a5600; }
    </style>
</head>

<body>
    <div class="wrap">
        <div class="brand">
            <img src="img/logo_bg.png" alt="RSSI">
            <div class="t"><b>Rina Shiksha Sahayak Foundation</b><br>Payslip verification</div>
        </div>

        <div class="box">
            <?php if ($state === 'ok'): ?>
                <div class="res ok"><i class="bi bi-patch-check-fill"></i>
                    <div><div class="h">Genuine payslip</div><div class="s">This payslip was issued by RSSI and has not been changed since.</div></div></div>
                <div class="kv">
                    <span class="k">Reference</span><span class="v"><?php echo $h($slip['payslip_entry_id']); ?></span>
                    <span class="k">Pay month</span><span class="v"><?php echo $h($month); ?></span>
                    <span class="k">Employee</span><span class="v"><?php echo $h(psv_mask_name($slip['fullname'])); ?></span>
                    <span class="k">Employee ID</span><span class="v"><?php echo $h($slip['employeeid']); ?></span>
                    <span class="k">Issued on</span><span class="v"><?php echo $slip['payslip_issued_on'] ? $h(date('d M Y', strtotime($slip['payslip_issued_on']))) : '–'; ?></span>
                </div>

                <form method="POST" class="sec" autocomplete="off">
                    <?php if ($token !== ''): ?><input type="hidden" name="t" value="<?php echo $h($token); ?>"><?php else: ?>
                        <input type="hidden" name="ref" value="<?php echo $h($refIn); ?>"><input type="hidden" name="code" value="<?php echo $h($codeIn); ?>"><?php endif; ?>
                    <div class="t">Check the net pay (optional)</div>
                    <div class="s">Type the net pay printed on the copy you have. We only say whether it matches; the amount is never shown here.</div>
                    <div class="input-group">
                        <span class="input-group-text">₹</span>
                        <input type="text" inputmode="decimal" name="amount" class="form-control" placeholder="e.g. 13560.00" required maxlength="20" value="<?php echo $h($_POST['amount'] ?? ''); ?>">
                        <button class="btn btn-primary" type="submit">Check</button>
                    </div>
                    <?php if ($amountResult === 'match'): ?><div class="mini ok"><i class="bi bi-check-circle"></i> <b>Matches.</b> The net pay on your copy is the amount RSSI issued.</div>
                    <?php elseif ($amountResult === 'nomatch'): ?><div class="mini bad"><i class="bi bi-x-circle"></i> <b>Does not match.</b> The amount on your copy is not what RSSI issued. The copy may have been altered.</div>
                    <?php elseif ($amountResult === 'limited'): ?><div class="mini warn"><i class="bi bi-hourglass-split"></i> Too many tries for this payslip. Please try again in an hour, or contact RSSI.</div>
                    <?php elseif ($amountResult === 'invalid'): ?><div class="mini warn">Please type the amount in figures, for example 13560.00.</div><?php endif; ?>
                </form>

            <?php elseif ($state === 'bad'): ?>
                <div class="res bad"><i class="bi bi-x-octagon-fill"></i>
                    <div><div class="h">Could not be verified</div><div class="s">These details do not match a payslip issued by RSSI. The code may be mistyped, the copy may have been altered, or the payslip may have been corrected after this copy was made. Check the reference and code, or contact RSSI.</div></div></div>
            <?php elseif ($state === 'limited'): ?>
                <div class="res warn"><i class="bi bi-hourglass-split"></i>
                    <div><div class="h">Too many checks</div><div class="s">Please try again in an hour.</div></div></div>
            <?php endif; ?>

            <?php if ($state !== 'ok'): ?>
                <form method="GET" class="<?php echo $state === 'form' ? '' : 'sec'; ?>" autocomplete="off">
                    <div class="fw-semibold mb-1"><?php echo $state === 'form' ? 'Check a payslip' : 'Check another payslip'; ?></div>
                    <div class="small text-muted mb-3">Scan the QR code on the payslip, or type the reference and the verification code printed next to it.</div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold" for="ref">Payslip reference</label>
                        <input class="form-control" id="ref" name="ref" autocapitalize="off" autocomplete="off" spellcheck="false" placeholder="e.g. 6a9bd73e6f6e5" required maxlength="40" value="<?php echo $h($refIn); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="code">Verification code</label>
                        <input class="form-control text-uppercase" id="code" name="code" placeholder="e.g. 7KQ2-9XHM" required maxlength="12">
                    </div>
                    <button class="btn btn-primary w-100" type="submit"><i class="bi bi-shield-check"></i> Verify</button>
                </form>
            <?php endif; ?>
        </div>
        <div class="note">Questions about a payslip? Contact RSSI at info@rssi.in or 7980168159.<br>This page shows no salary details.</div>
    </div>
</body>

</html>
