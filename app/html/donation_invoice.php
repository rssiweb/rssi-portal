<?php
require_once __DIR__ . '/../bootstrap.php';
include(__DIR__ . "/../util/login_util.php");

/*
 * Public donation receipt (invoice). Opened from the donor's email or the QR on the receipt; no login.
 * Only approved donations show a receipt.
 */
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$searchField = trim((string)($_GET['searchField'] ?? ''));

$d = null;
$state = 'none';   // none | notfound | pending | ok
if ($searchField !== '') {
    $r = pg_query_params($con, "SELECT * FROM donation_paymentdata AS pd LEFT JOIN donation_userdata AS ud ON pd.tel = ud.tel WHERE pd.donationid = $1", [$searchField]);
    $d = ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
    $state = !$d ? 'notfound' : (strtolower(trim((string)($d['status'] ?? ''))) === 'approved' ? 'ok' : 'pending');
}

// Amount in words (Indian numbering: thousand, lakh, crore)
function inv_words_below_1000(int $n): string
{
    static $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    static $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $w = [];
    if ($n >= 100) { $w[] = $ones[intdiv($n, 100)] . ' Hundred'; $n %= 100; }
    if ($n >= 20) $w[] = $tens[intdiv($n, 10)] . ($n % 10 ? ' ' . $ones[$n % 10] : '');
    elseif ($n > 0) $w[] = $ones[$n];
    return implode(' ', $w);
}
function inv_amount_in_words(float $amount): string
{
    $amount = round(abs($amount), 2);
    $r = (int)floor($amount);
    $p = (int)round(($amount - $r) * 100);
    $parts = [];
    foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$div, $name]) {
        if ($r >= $div) { $parts[] = inv_words_below_1000(intdiv($r, $div) % 1000) . ' ' . $name; $r %= $div; }
    }
    if ($r > 0) $parts[] = inv_words_below_1000($r);
    $s = $parts ? implode(' ', $parts) . ' Rupees' : 'Zero Rupees';
    if ($p) $s .= ' and ' . inv_words_below_1000($p) . ' Paise';
    return $s . ' Only';
}

if ($state === 'ok') {
    $cur = strtoupper(trim((string)($d['currency'] ?? ''))) ?: 'INR';
    $sym = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'][$cur] ?? ($cur . ' ');
    $amount = (float)$d['amount'];
    $when = strtotime($d['timestamp']);
    $fyStart = (int)date('n', $when) >= 4 ? (int)date('Y', $when) : (int)date('Y', $when) - 1;
    $fy = $fyStart . '–' . substr((string)($fyStart + 1), -2);
    $idNo = trim((string)($d['id_number'] ?? ''));
    $idType = trim((string)($d['id_type'] ?? '')) ?: 'PAN';
    $eligible = $idNo !== '';   // 80G needs the donor's PAN (or other ID) on record
    $maskedId = $idNo !== '' ? str_repeat('X', max(0, strlen($idNo) - 4)) . substr($idNo, -4) : '';
    $verifyUrl = 'https://login.rssi.in/donation_invoice.php?searchField=' . rawurlencode($d['donationid']);
    $fileName = preg_replace('/[^A-Za-z0-9_-]+/', '_', 'Donation_Receipt_' . $d['donationid']);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());

        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=Edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <!-- Same name as the saved file, so "Save as PDF" gets a proper file name -->
    <title><?php echo $state === 'ok' ? $h($fileName) : 'Donation receipt · RSSI'; ?></title>
    <link rel="shortcut icon" href="img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        :root { --ink: #1f2937; --sub: #64748b; --mute: #94a3b8; --line: #e8edf3; --soft: #f7f9fc; --brand: #3567d6; --brand-ink: #1d4ab0; --tint: #eef3fd; --ok: #1e7a46; --ok-soft: #eaf6ef; --wait: #8a5a00; --wait-soft: #fff6dc; }
        body { background: #f1f4f9; color: var(--ink); }
        .prebanner { display: none; }
        .wrap { max-width: 884px; margin: 0 auto; padding: 0 12px 40px; }

        /* soft toolbar */
        .bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 24px 0 16px; padding: 8px; background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .03); }
        .search { position: relative; display: flex; align-items: center; flex: 1 1 280px; max-width: 440px; height: 40px; background: #f5f7fb; border-radius: 12px; padding: 4px; transition: background .15s, box-shadow .15s; }
        .search:focus-within { background: #fff; box-shadow: 0 0 0 2px #dce7fb; }
        .search > i { position: absolute; left: 14px; color: var(--mute); pointer-events: none; }
        .search input { border: 0; background: transparent; height: 100%; flex: 1; padding-left: 38px; font-size: .93rem; outline: none; color: #334155; min-width: 0; }
        .search input::placeholder { color: #a3adbd; }
        .btn-s { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 14px; border: 0; border-radius: 11px; font-weight: 500; font-size: .93rem; text-decoration: none; white-space: nowrap; transition: background .15s; }
        .btn-s.tint { background: #e8effc; color: #2f55a8; }
        .btn-s.tint:hover { background: #dce7fb; }
        .search .btn-s { height: 100%; border-radius: 9px; padding: 0 14px; font-size: .86rem; }
        .bar .actions { margin-left: auto; display: flex; gap: 6px; }
        @media (max-width: 575px) { .search { max-width: none; flex-basis: 100%; order: 3; } }

        /* the receipt */
        .sheet { background: #fff; border-radius: 18px; box-shadow: 0 4px 18px rgba(15, 23, 42, .06); padding: 34px 38px; position: relative; overflow: hidden; }
        @media (max-width: 640px) { .sheet { padding: 20px 16px; border-radius: 14px; } }
        .hd { display: flex; align-items: flex-start; gap: 18px; padding-bottom: 18px; border-bottom: 2px solid var(--brand); }
        .hd .logo img { height: 52px; }
        .hd .org { font-size: .78rem; color: var(--sub); margin-top: 8px; line-height: 1.45; }
        .hd .org b { color: var(--ink); font-size: .84rem; }
        .hd .ttl { margin-left: auto; text-align: right; }
        .hd .ttl .k { font-size: .72rem; letter-spacing: .14em; text-transform: uppercase; color: var(--brand); font-weight: 700; }
        .hd .ttl .p { font-size: 1.35rem; font-weight: 700; line-height: 1.25; }
        .hd .ttl .r { font-size: .8rem; color: var(--sub); }
        .hd .qr img { width: 84px; height: 84px; display: block; }
        @media (max-width: 640px) { .hd { flex-wrap: wrap; } .hd .ttl { margin-left: 0; text-align: left; } }

        .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 20px; }
        @media (max-width: 640px) { .grid2 { grid-template-columns: 1fr; } }
        .box { background: var(--soft); border-radius: 14px; padding: 14px 16px; }
        .box .k { font-size: .72rem; color: var(--mute); text-transform: uppercase; letter-spacing: .05em; font-weight: 600; margin-bottom: 6px; }
        .box .n { font-weight: 700; font-size: 1.02rem; }
        .box .l { font-size: .86rem; color: #334155; line-height: 1.55; word-break: break-word; }
        .kv { display: grid; grid-template-columns: auto 1fr; gap: 6px 14px; font-size: .86rem; }
        .kv span:nth-child(odd) { color: var(--sub); }
        .kv span:nth-child(even) { font-weight: 600; text-align: right; word-break: break-word; }

        .amount { margin-top: 18px; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 22px; background: var(--tint); border-radius: 14px; padding: 16px 20px; }
        .amount .k { font-size: .74rem; text-transform: uppercase; letter-spacing: .08em; color: var(--brand-ink); font-weight: 700; }
        .amount .v { font-size: 1.8rem; font-weight: 800; color: var(--brand-ink); line-height: 1.15; }
        .amount .w { font-size: .84rem; color: #334155; }
        .amount .c { margin-left: auto; font-size: .8rem; color: var(--sub); text-align: right; }

        .tax { margin-top: 16px; display: flex; gap: 10px; align-items: flex-start; border-radius: 14px; padding: 12px 16px; font-size: .86rem; }
        .tax i { font-size: 1.1rem; margin-top: 1px; }
        .tax.ok { background: var(--ok-soft); color: #1b5e37; }
        .tax.no { background: var(--wait-soft); color: var(--wait); }

        .regs { margin-top: 18px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px 20px; font-size: .78rem; color: var(--sub); }
        .regs b { color: #334155; font-weight: 600; }
        @media (max-width: 640px) { .regs { grid-template-columns: 1fr; } }
        .ft { margin-top: 22px; padding-top: 12px; border-top: 1px solid var(--line); display: flex; flex-wrap: wrap; gap: 6px 20px; font-size: .74rem; color: var(--sub); }
        .ft .r { margin-left: auto; text-align: right; }
        .thanks { margin-top: 18px; font-size: .92rem; color: #334155; }

        .watermark { position: absolute; top: 46%; left: 50%; transform: translate(-50%, -50%) rotate(-30deg); font-size: 44px; font-weight: 800; letter-spacing: .04em;
                     color: rgba(138, 90, 0, .08); white-space: nowrap; pointer-events: none; user-select: none; }

        .msg { max-width: 520px; margin: 50px auto; background: #fff; border-radius: 18px; padding: 30px; text-align: center; box-shadow: 0 4px 18px rgba(15, 23, 42, .06); }
        .msg i { font-size: 2.2rem; }
        .msg h5 { margin-top: 10px; }

        @page { size: A4; margin: 12mm; }
        @media print {
            body { background: #fff; }
            .bar { display: none !important; }
            .wrap { max-width: none; padding: 0; }
            .sheet { box-shadow: none; border-radius: 0; padding: 0; overflow: visible; }
            .sheet * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .watermark { position: fixed; top: 50%; font-size: 52px; color: rgba(138, 90, 0, .12); }
        }
    </style>
</head>

<body>
    <div class="wrap">
        <div class="bar">
            <form action="donation_invoice.php" method="get" class="search" role="search">
                <i class="bi bi-search"></i>
                <input type="text" id="searchField" name="searchField" placeholder="Donation reference ID" value="<?php echo $h($searchField); ?>" aria-label="Donation reference ID">
                <button type="submit" class="btn-s tint">Open</button>
            </form>
            <?php if ($state === 'ok'): ?>
                <div class="actions">
                    <button type="button" class="btn-s tint" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($state !== 'ok'): ?>
            <div class="msg">
                <?php if ($state === 'pending'): ?>
                    <i class="bi bi-hourglass-split" style="color:#c29225"></i>
                    <h5>Receipt not available yet</h5>
                    <p class="text-muted mb-0">This donation is still being reviewed, or was not accepted. A receipt is issued once it is approved. For help, write to info@rssi.in.</p>
                <?php elseif ($state === 'notfound'): ?>
                    <i class="bi bi-search" style="color:#c3cfe2"></i>
                    <h5>No donation found</h5>
                    <p class="text-muted mb-0">We could not find a donation with the reference <b><?php echo $h($searchField); ?></b>. Please check it and try again.</p>
                <?php else: ?>
                    <i class="bi bi-receipt" style="color:#c3cfe2"></i>
                    <h5>Find your donation receipt</h5>
                    <p class="text-muted mb-0">Enter the donation reference ID from your confirmation email.</p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <article class="sheet" id="sheet">
                <?php if (!$eligible): ?><div class="watermark" aria-hidden="true">NOT ELIGIBLE FOR 80G</div><?php endif; ?>
                <header class="hd">
                    <div>
                        <div class="logo"><img src="img/logo_bg.png" alt="RSSI"></div>
                        <div class="org"><b>Rina Shiksha Sahayak Foundation</b><br>1074/801/A Jhapetapur, Backside of Municipality,<br>West Medinipur, West Bengal 721301, India · www.rssi.in</div>
                    </div>
                    <div class="ttl">
                        <div class="k">Donation receipt</div>
                        <div class="p">No. <?php echo $h($d['donationid']); ?></div>
                        <div class="r"><?php echo date('d M Y, g:i a', $when); ?></div>
                        <div class="r">Financial year <?php echo $h($fy); ?></div>
                    </div>
                    <div class="qr" id="qr" title="Scan to check this receipt" data-url="<?php echo $h($verifyUrl); ?>"></div>
                </header>

                <div class="grid2">
                    <div class="box">
                        <div class="k">Received from</div>
                        <div class="n"><?php echo $h($d['fullname'] ?: '—'); ?></div>
                        <div class="l">
                            <?php if (!empty($d['postaladdress'])): ?><?php echo nl2br($h($d['postaladdress'])); ?><br><?php endif; ?>
                            <?php if ($maskedId !== ''): ?><?php echo $h(strtoupper($idType)); ?>: <?php echo $h($maskedId); ?><br><?php endif; ?>
                            <?php echo $h($d['tel']); ?><?php echo !empty($d['email']) ? ' · ' . $h($d['email']) : ''; ?>
                        </div>
                    </div>
                    <div class="box">
                        <div class="k">Payment</div>
                        <div class="kv">
                            <span>Transaction ID</span><span><?php echo $h($d['transactionid'] ?: '—'); ?></span>
                            <span>Mode of payment</span><span>Online</span>
                            <?php if (!empty($d['bank_receipt_date'])): ?><span>Received in bank</span><span><?php echo date('d M Y', strtotime($d['bank_receipt_date'])); ?></span><?php endif; ?>
                            <span>Currency</span><span><?php echo $h($cur); ?></span>
                        </div>
                    </div>
                </div>

                <div class="amount">
                    <div>
                        <div class="k">Amount donated</div>
                        <div class="v"><?php echo $h($sym) . number_format($amount, 2); ?></div>
                        <?php if ($cur === 'INR'): ?><div class="w"><?php echo $h(inv_amount_in_words($amount)); ?></div><?php endif; ?>
                    </div>
                    <div class="c">Donation · <?php echo $h($fy); ?></div>
                </div>

                <?php if ($eligible): ?>
                    <div class="tax ok"><i class="bi bi-patch-check"></i><div>Donations to Rina Shiksha Sahayak Foundation are eligible for tax benefits under <b>Section 80G(5)(vi)</b> of the Income Tax Act, 1961.</div></div>
                <?php else: ?>
                    <div class="tax no"><i class="bi bi-exclamation-circle"></i><div><b>Not eligible for 80G.</b> PAN was not provided, so as per Income Tax rules this donation cannot be used to claim the 50% exemption under Section 80G of the Income Tax Act, 1961.</div></div>
                <?php endif; ?>

                <div class="thanks">Thank you for supporting our work. Your generosity helps children learn and grow.</div>

                <div class="regs">
                    <span>CIN <b>U80101WB2020NPL237900</b></span>
                    <span>PAN <b>AAKCR2540K</b></span>
                    <span>Section 12A Reg. No. <b>AAKCR2540KE20214</b> dated 31-05-2021</span>
                    <span>TAN <b>CALR17955A</b></span>
                    <span>Section 80G Reg. No. <b>AAKCR2540KF20214</b> dated 31-05-2021</span>
                </div>

                <footer class="ft">
                    <div>This is a computer-generated receipt and does not require a signature.<br>Scan the QR code to check it on login.rssi.in.</div>
                    <div class="r">Generated on <?php echo date('d M Y, g:i a'); ?><br>info@rssi.in · www.rssi.in</div>
                </footer>
            </article>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <?php if ($state === 'ok'): ?>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.min.js"></script>
        <script>
            (function () {
                // QR that opens this receipt, for checking it is genuine
                const box = document.getElementById('qr');
                if (box && window.qrcode) {
                    const q = qrcode(0, 'M');
                    q.addData(box.dataset.url);
                    q.make();
                    box.innerHTML = q.createImgTag(4, 0, 'Scan to check this receipt');
                }
                // keep the printed receipt on one A4 page
                const sheet = document.getElementById('sheet');
                window.addEventListener('beforeprint', () => {
                    sheet.style.width = '702px';
                    const z = Math.min(1, (1032 * 0.95) / sheet.offsetHeight);
                    if (z < 1) { sheet.style.width = (702 / z) + 'px'; sheet.style.zoom = z.toFixed(4); }
                });
                window.addEventListener('afterprint', () => { sheet.style.width = ''; sheet.style.zoom = ''; });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
