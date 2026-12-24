<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
require_once __DIR__ . "/payslip_verify_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$isAdmin = ($role == 'Admin');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$ref = trim((string)($_GET['ref'] ?? ''));

/* ------------------------------------------------------------------ helpers */
$money = fn($n) => number_format((float)$n, 2);
$monthName = fn($m) => date('F', mktime(0, 0, 0, (int)$m, 1));
$monthShort = fn($m) => date('M', mktime(0, 0, 0, (int)$m, 1));

// Rupees in words, Indian numbering (lakh, crore)
function ps_words_below_1000(int $n): string
{
    static $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    static $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $w = [];
    if ($n >= 100) {
        $w[] = $ones[intdiv($n, 100)] . ' Hundred';
        $n %= 100;
    }
    if ($n >= 20) {
        $w[] = $tens[intdiv($n, 10)] . ($n % 10 ? ' ' . $ones[$n % 10] : '');
    } elseif ($n > 0) {
        $w[] = $ones[$n];
    }
    return implode(' ', $w);
}
function ps_rupees_in_words(float $amount): string
{
    $neg = $amount < 0;
    $amount = abs(round($amount, 2));
    $r = (int)floor($amount);
    $p = (int)round(($amount - $r) * 100);
    if ($r === 0 && $p === 0) return 'Zero Rupees Only';
    $parts = [];
    foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$div, $name]) {
        if ($r >= $div) {
            $parts[] = ($div === 10000000 && intdiv($r, $div) >= 1000 ? ps_rupees_in_words((float)intdiv($r, $div)) : ps_words_below_1000(intdiv($r, $div))) . ' ' . $name;
            $r %= $div;
        }
    }
    if ($r > 0) $parts[] = ps_words_below_1000($r);
    $s = ($parts ? implode(' ', $parts) . ' Rupees' : '') . ($p ? ($parts ? ' and ' : '') . ps_words_below_1000($p) . ' Paise' : '');
    return ($neg ? 'Minus ' : '') . $s . ' Only';
}

/* ------------------------------------------------------------------ bonus ledger */
// Months with bonus activity for one person, as "yyyymm" ints; Monthly Bonus = earned, Bonus Payout = paid out
const PS_BONUS_MONTHS = "SELECT e.payyear::int AS y, e.paymonth::int AS mo,
        COALESCE(SUM(c.amount) FILTER (WHERE c.subcategory = 'Monthly Bonus'), 0) AS accrued,
        COALESCE(SUM(c.amount) FILTER (WHERE c.subcategory = 'Bonus Payout'), 0) AS paid
   FROM payslip_component c
   JOIN payslip_entry e ON e.payslip_entry_id = c.payslip_entry_id
  WHERE e.employeeid = $1 AND c.subcategory IN ('Monthly Bonus', 'Bonus Payout')";

function ps_fy_label(int $fy): string
{
    return 'FY ' . $fy . '–' . substr((string)($fy + 1), -2);
}

// Latest N months up to $upto, newest first, each with its running balance
function ps_bonus_recent($con, string $emp, int $upto, int $n): array
{
    $r = pg_query_params($con, "WITH m AS (" . PS_BONUS_MONTHS . " AND e.payyear::int * 100 + e.paymonth::int <= $2 GROUP BY 1, 2)
        SELECT * FROM (SELECT y, mo, accrued, paid, SUM(accrued - paid) OVER (ORDER BY y, mo) AS balance FROM m) t
         ORDER BY y DESC, mo DESC LIMIT $3", [$emp, $upto, $n]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

// The financial year of the latest bonus month on or before $before (yyyymm); null if there is none
function ps_latest_fy($con, string $emp, int $before): ?int
{
    $r = pg_query_params($con, "SELECT MAX(e.payyear::int * 100 + e.paymonth::int) FROM payslip_component c
        JOIN payslip_entry e ON e.payslip_entry_id = c.payslip_entry_id
       WHERE e.employeeid = $1 AND c.subcategory IN ('Monthly Bonus', 'Bonus Payout') AND e.payyear::int * 100 + e.paymonth::int <= $2", [$emp, $before]);
    $ym = $r ? pg_fetch_result($r, 0, 0) : null;
    if (!$ym) return null;
    $y = intdiv((int)$ym, 100);
    $m = (int)$ym % 100;
    return $m >= 4 ? $y : $y - 1;
}

// One financial year (April to March), newest month first, cut off at $upto, with its opening and closing balance
function ps_bonus_year($con, string $emp, ?int $fy, int $upto): ?array
{
    if ($fy === null) return null;
    $from = $fy * 100 + 4;
    $to = min(($fy + 1) * 100 + 3, $upto);
    $o = pg_query_params($con, "SELECT COALESCE(SUM(accrued - paid), 0) FROM (" . PS_BONUS_MONTHS . " AND e.payyear::int * 100 + e.paymonth::int < $2 GROUP BY 1, 2) t", [$emp, $from]);
    $opening = $o ? (float)pg_fetch_result($o, 0, 0) : 0.0;
    $r = pg_query_params($con, PS_BONUS_MONTHS . " AND e.payyear::int * 100 + e.paymonth::int BETWEEN $2 AND $3 GROUP BY 1, 2 ORDER BY 1, 2", [$emp, $from, $to]);
    $rows = [];
    $bal = $opening;
    $acc = 0.0;
    $paid = 0.0;
    foreach (($r ? pg_fetch_all($r) : []) ?: [] as $m) {
        $bal += (float)$m['accrued'] - (float)$m['paid'];
        $acc += (float)$m['accrued'];
        $paid += (float)$m['paid'];
        $m['balance'] = $bal;
        $rows[] = $m;
    }
    $older = ps_latest_fy($con, $emp, $from - 1);
    return [
        'fy' => $fy,
        'label' => ps_fy_label($fy),
        'rows' => array_reverse($rows),
        'accrued' => $acc,
        'paid' => $paid,
        'opening' => $opening,
        'closing' => $bal,
        'older_fy' => $older,
        'older_label' => $older !== null ? ps_fy_label($older) : null,
    ];
}

function ps_render_year(array $fy, callable $money, callable $monthShort, callable $h, bool $open): string
{
    ob_start(); ?>
    <details class="fy" data-fy="<?php echo (int)$fy['fy']; ?>" <?php echo $open ? 'open' : ''; ?>>
        <summary>
            <span class="t"><?php echo $h($fy['label']); ?></span>
            <span class="st"><small>Earned</small><b class="pos">₹<?php echo $money($fy['accrued']); ?></b></span>
            <span class="st"><small>Paid out</small><b>₹<?php echo $money($fy['paid']); ?></b></span>
            <span class="st"><small>Closing</small><b>₹<?php echo $money($fy['closing']); ?></b></span>
            <span class="chev"><i class="bi bi-chevron-down"></i></span>
        </summary>
        <div class="in">
            <table class="ptable">
                <thead>
                    <tr>
                        <th>Month</th>
                        <th class="a">Earned (₹)</th>
                        <th class="a">Paid out (₹)</th>
                        <th class="a">Balance (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fy['rows'] as $bm): ?>
                        <tr>
                            <td><?php echo $h($monthShort($bm['mo']) . ' ' . $bm['y']); ?></td>
                            <td class="a"><?php echo (float)$bm['accrued'] ? $money($bm['accrued']) : '–'; ?></td>
                            <td class="a"><?php echo (float)$bm['paid'] ? $money($bm['paid']) : '–'; ?></td>
                            <td class="a fw-semibold"><?php echo $money($bm['balance']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="op">
                        <td>Opening balance (brought forward)</td>
                        <td></td>
                        <td></td>
                        <td class="a"><?php echo $money($fy['opening']); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </details>
<?php return ob_get_clean();
}

/* ------------------------------------------------------------------ load the payslip */
$slip = null;
$error = null;
if ($ref === '') {
    $error = $isAdmin ? 'Enter a payslip reference number to open it.' : 'No payslip reference was given.';
} else {
    $r = pg_query_params(
        $con,
        "SELECT e.*, m.associatenumber, m.fullname, m.position, m.grade, m.job_type, m.email,
                lb.name AS basebranch_name, ld.name AS depb_name
           FROM payslip_entry e
           LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.employeeid
           LEFT JOIN office_locations lb ON lb.id::text = m.basebranch::text
           LEFT JOIN office_locations ld ON ld.id::text = m.depb::text
          WHERE e.payslip_entry_id = $1",
        [$ref]
    );
    $slip = ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
    if (!$slip) {
        $error = 'No payslip was found for reference ' . $ref . '.';
    } elseif (!$isAdmin && $slip['employeeid'] !== $associatenumber) {
        $slip = null;
        $error = 'This payslip belongs to someone else. If you think this is a mistake, please contact the RSSI support team.';
    }
}

// Load one more (older) financial year of bonus history for the history window
if ($slip && ($_GET['ajax'] ?? '') === 'bonus_year') {
    header('Content-Type: application/json');
    $upto = (int)$slip['payyear'] * 100 + (int)$slip['paymonth'];
    $fy = (int)($_GET['fy'] ?? 0);
    $year = ($fy >= 1990 && $fy * 100 + 4 <= $upto) ? ps_bonus_year($con, $slip['employeeid'], $fy, $upto) : null;
    if (!$year || !$year['rows']) {
        echo json_encode(['ok' => false, 'error' => 'No bonus history for that year.']);
        exit;
    }
    echo json_encode(['ok' => true, 'html' => ps_render_year($year, $money, $monthShort, $h, true), 'older_fy' => $year['older_fy'], 'older_label' => $year['older_label']]);
    exit;
}
if (!$slip && ($_GET['ajax'] ?? '') === 'bonus_year') {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

$earnings = $deductions = [];
$totalEarn = $totalDeduct = 0.0;
$bank = null;
if ($slip) {
    $c = pg_query_params($con, "SELECT components, subcategory, amount FROM payslip_component WHERE payslip_entry_id = $1", [$ref]);
    foreach (pg_fetch_all($c) ?: [] as $row) {
        if ($row['components'] === 'Earning') {
            $earnings[] = $row;
            $totalEarn += (float)$row['amount'];
        } elseif ($row['components'] === 'Deduction') {
            $deductions[] = $row;
            $totalDeduct += (float)$row['amount'];
        }
    }
    $netPay = $totalEarn - $totalDeduct;

    // Bank account the salary is paid into (latest savings account)
    $b = pg_query_params($con, "SELECT bank_name, bank_account_number, ifsc_code FROM bankdetails WHERE updated_for = $1 AND account_nature = 'savings' ORDER BY updated_on DESC LIMIT 1", [$slip['employeeid']]);
    $bank = ($b && pg_num_rows($b)) ? pg_fetch_assoc($b) : null;

    // Bonus: balance, last 3 months, and the payslip's own financial year (older years load on request)
    $upto = (int)$slip['payyear'] * 100 + (int)$slip['paymonth'];
    $bonusRecent = ps_bonus_recent($con, $slip['employeeid'], $upto, 3);
    $bonusBalance = $bonusRecent ? (float)$bonusRecent[0]['balance'] : 0.0;
    $firstFy = (int)$slip['paymonth'] >= 4 ? (int)$slip['payyear'] : (int)$slip['payyear'] - 1;
    $bonusFirstYear = $bonusRecent ? ps_bonus_year($con, $slip['employeeid'], ps_latest_fy($con, $slip['employeeid'], min($upto, ($firstFy + 1) * 100 + 3)), $upto) : null;

    $period = $monthName($slip['paymonth']) . ' ' . $slip['payyear'];
    // The QR opens the public check page (no login, no salary details); the code is for typing in by hand
    $verifyUrl = psv_url($ref, $slip['paymonth'], $slip['payyear'], $netPay);
    $verifyCode = psv_code($ref, $slip['paymonth'], $slip['payyear'], $netPay);
    $pdfName = preg_replace('/[^A-Za-z0-9_-]+/', '_', 'Payslip_' . $monthShort($slip['paymonth']) . '_' . $slip['payyear'] . '_' . $slip['employeeid']) . '.pdf';
    $maskAcct = function ($a) {
        $a = (string)$a;
        return strlen($a) > 4 ? str_repeat('X', strlen($a) - 4) . substr($a, -4) : $a;
    };
}
// payslip_pdf.php only needs the figures above, not the page
if (defined('PAYSLIP_DATA_ONLY')) return;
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
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <?php if ($slip): ?>
        <!-- Same name as the downloaded PDF, so "Save as PDF" from the print window gets a proper file name -->
        <script>
            document.title = <?php echo json_encode(preg_replace('/\.pdf$/', '', $pdfName)); ?>;
        </script>
    <?php endif; ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        :root {
            --ink: #1f2937;
            --sub: #64748b;
            --line: #e5eaf1;
            --soft: #f7f9fc;
            --brand: #3567d6;
            --brand-ink: #1d4ab0;
            --brand-soft: #eef3fd;
            --ok: #1e7a46;
            --ok-soft: #e9f6ee;
            --bad: #b42318;
        }

        body {
            background: #f1f4f9;
            color: var(--ink);
        }

        .prebanner {
            display: none;
        }

        .wrap {
            max-width: 884px;
            margin: 0 auto;
            padding: 0 12px;
        }

        /* Toolbar: one soft floating bar, no borders, pale tints */
        .ps-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin: 24px 0 16px;
            padding: 8px;
            background: #fff;
            border: 0;
            border-radius: 16px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .03);
        }

        .ps-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 40px;
            padding: 0 14px;
            border: 0;
            border-radius: 11px;
            font-weight: 500;
            font-size: .93rem;
            text-decoration: none;
            transition: background .15s, color .15s;
            white-space: nowrap;
        }

        .ps-btn i {
            font-size: 1.02rem;
        }

        .ps-btn.ghost {
            background: transparent;
            color: #475569;
        }

        .ps-btn.ghost:hover {
            background: #f5f7fb;
            color: #1f2937;
        }

        .ps-btn.soft {
            background: #f5f7fb;
            color: #475569;
        }

        .ps-btn.soft:hover {
            background: #edf1f8;
            color: #1f2937;
        }

        .ps-btn.tint {
            background: #e8effc;
            color: #2f55a8;
        }

        .ps-btn.tint:hover {
            background: #dce7fb;
            color: #24479a;
        }

        .ps-btn:focus-visible {
            outline: 2px solid #9ab8f0;
            outline-offset: 2px;
        }

        .ps-search {
            position: relative;
            display: flex;
            align-items: center;
            flex: 1 1 300px;
            max-width: 460px;
            height: 40px;
            background: #f5f7fb;
            border: 0;
            border-radius: 12px;
            padding: 4px;
            transition: background .15s, box-shadow .15s;
        }

        .ps-search:focus-within {
            background: #fff;
            box-shadow: 0 0 0 2px #dce7fb;
        }

        .ps-search>i {
            position: absolute;
            left: 14px;
            color: #94a3b8;
            pointer-events: none;
            font-size: .95rem;
        }

        .ps-search input {
            flex: 1;
            min-width: 0;
            border: 0;
            background: transparent;
            box-shadow: none;
            outline: none;
            padding: 0 0 0 38px;
            height: 100%;
            font-size: .93rem;
            color: #334155;
        }

        .ps-search input::placeholder {
            color: #a3adbd;
        }

        .ps-go {
            display: inline-flex;
            align-items: center;
            border: 0;
            border-radius: 9px;
            height: 100%;
            padding: 0 14px;
            background: #e8effc;
            color: #3b5fb0;
            font-weight: 500;
            font-size: .86rem;
            transition: background .15s;
        }

        .ps-go:hover {
            background: #dce7fb;
            color: #24479a;
        }

        .ps-go:focus-visible {
            outline: 2px solid #9ab8f0;
            outline-offset: 2px;
        }

        .ps-actions {
            display: flex;
            gap: 6px;
            margin-left: auto;
        }

        @media (max-width: 575px) {
            .ps-search {
                max-width: none;
                order: 3;
                flex-basis: 100%;
            }
        }

        /* The payslip (first redesign) */
        .sheet {
            max-width: 860px;
            margin: 0 auto 40px;
            background: #fff;
            border: 1px solid #e3e8ef;
            border-radius: 14px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, .06);
            padding: 34px 38px;
        }

        @media (max-width: 640px) {
            .sheet {
                padding: 20px 16px;
                border-radius: 0;
            }
        }

        .hd {
            display: flex;
            align-items: flex-start;
            gap: 18px;
            padding-bottom: 18px;
            border-bottom: 2px solid var(--brand);
        }

        .hd .logo img {
            height: 52px;
        }

        .hd .org {
            font-size: .78rem;
            color: var(--sub);
            margin-top: 6px;
            line-height: 1.35;
        }

        .hd .ttl {
            margin-left: auto;
            text-align: right;
        }

        .hd .ttl .k {
            font-size: .74rem;
            letter-spacing: .14em;
            text-transform: uppercase;
            color: var(--brand);
            font-weight: 700;
        }

        .hd .ttl .p {
            font-size: 1.45rem;
            font-weight: 700;
            line-height: 1.2;
        }

        .hd .ttl .r {
            font-size: .8rem;
            color: var(--sub);
        }

        .hd .qrbox {
            flex: none;
            text-align: center;
        }

        .hd .qr,
        .hd .qr img {
            width: 84px;
            height: 84px;
            display: block;
        }

        .hd .vcode {
            font-size: .62rem;
            color: var(--sub);
            margin-top: 2px;
            white-space: nowrap;
        }

        .hd .vcode b {
            color: var(--ink);
            font-family: ui-monospace, Menlo, Consolas, monospace;
        }

        .who {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            gap: 6px 14px;
            margin: 20px 0 12px;
        }

        .who .n {
            font-size: 1.2rem;
            font-weight: 700;
        }

        .who .i {
            color: var(--sub);
            font-size: .9rem;
        }

        .facts {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px 22px;
            background: var(--soft);
            border: 1px solid #e3e8ef;
            border-radius: 12px;
            padding: 14px 16px;
            font-size: .86rem;
        }

        @media (max-width: 640px) {
            .facts {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        .facts .k {
            color: var(--sub);
            font-size: .74rem;
            text-transform: uppercase;
            letter-spacing: .04em;
        }

        .facts .v {
            font-weight: 600;
        }

        .cols {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-top: 22px;
            align-items: start;
        }

        @media (max-width: 640px) {
            .cols {
                grid-template-columns: 1fr;
            }
        }

        .ptable {
            width: 100%;
            border-collapse: collapse;
            font-size: .9rem;
        }

        .ptable caption {
            caption-side: top;
            font-weight: 700;
            color: var(--ink);
            padding: 0 0 6px;
            font-size: .95rem;
        }

        .ptable th {
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: var(--sub);
            font-weight: 600;
            border-bottom: 1px solid #e3e8ef;
            padding: 7px 4px;
            text-align: left;
        }

        .ptable td {
            border-bottom: 1px solid #eef1f5;
            padding: 8px 4px;
        }

        .ptable .a {
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .ptable tfoot td {
            font-weight: 700;
            border-top: 1px solid #e3e8ef;
            border-bottom: 0;
        }

        .ptable .none td {
            color: #94a3b8;
            font-style: italic;
        }

        .net {
            margin-top: 22px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 22px;
            background: var(--brand-soft);
            border: 1px solid #cfdcf8;
            border-radius: 12px;
            padding: 16px 20px;
        }

        .net .k {
            font-size: .76rem;
            text-transform: uppercase;
            letter-spacing: .08em;
            color: #1d4ab0;
            font-weight: 700;
        }

        .net .v {
            font-size: 1.7rem;
            font-weight: 800;
            color: #1d4ab0;
            line-height: 1.15;
        }

        .net .w {
            font-size: .84rem;
            color: #334155;
        }

        .net .calc {
            margin-left: auto;
            font-size: .8rem;
            color: var(--sub);
            text-align: right;
        }

        .bonus {
            margin-top: 26px;
        }

        .bonus-h {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 6px 14px;
            margin-bottom: 8px;
        }

        .bonus-h .t {
            font-weight: 700;
        }

        .bonus-h .s {
            font-size: .78rem;
            color: var(--sub);
        }

        .bal {
            margin-left: auto;
            text-align: right;
        }

        .bal .k {
            font-size: .72rem;
            color: var(--sub);
            text-transform: uppercase;
            letter-spacing: .05em;
        }

        .bal .v {
            font-size: 1.1rem;
            font-weight: 700;
            color: #1e6b3a;
        }

        .linkbtn {
            border: 0;
            background: none;
            color: var(--brand);
            padding: 0;
            font-size: .84rem;
            font-weight: 600;
        }

        .ft {
            margin-top: 28px;
            padding-top: 14px;
            border-top: 1px solid #e3e8ef;
            display: flex;
            flex-wrap: wrap;
            gap: 8px 20px;
            font-size: .74rem;
            color: var(--sub);
        }

        .ft .r {
            margin-left: auto;
            text-align: right;
        }

        .msg-card {
            max-width: 560px;
            margin: 60px auto;
            background: #fff;
            border: 1px solid #e3e8ef;
            border-radius: 14px;
            padding: 30px;
            text-align: center;
        }

        .msg-card i {
            font-size: 2.2rem;
            color: #c3cfe2;
        }

        /* Choice window before Print / Download */
        .fitopt {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            border: 1.5px solid var(--line);
            border-radius: 12px;
            padding: 14px;
            cursor: pointer;
            margin: 0 0 10px;
            transition: border-color .15s, background .15s;
        }

        .fitopt input {
            margin-top: 4px;
        }

        .fitopt .t {
            font-weight: 650;
        }

        .fitopt .s {
            font-size: .84rem;
            color: var(--sub);
        }

        .fitopt i.ic {
            font-size: 1.5rem;
            color: var(--brand);
            margin-left: auto;
        }

        .fitopt:has(input:checked) {
            border-color: var(--brand);
            background: var(--brand-soft);
        }

        .modal-content {
            border-radius: 16px;
            border: 0;
        }

        .modal .btn {
            border-radius: 9px;
            font-weight: 600;
        }

        .modal .btn-primary {
            background: var(--brand);
            border-color: var(--brand);
        }

        /* Bonus history window: light, borderless cards */
        #historyModal .modal-content {
            border: 0;
            border-radius: 20px;
            box-shadow: 0 20px 50px rgba(15, 23, 42, .12);
        }

        #historyModal .modal-header,
        #historyModal .modal-footer {
            border: 0;
            padding: 20px 24px 8px;
        }

        #historyModal .modal-footer {
            padding: 4px 24px 18px;
        }

        #historyModal .modal-body {
            padding: 8px 24px 6px;
        }

        #historyModal .modal-title {
            font-weight: 600;
            font-size: 1.15rem;
        }

        .hist-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 6px;
            background: #eef7f1;
            color: #1e7a46;
            border-radius: 999px;
            padding: 4px 12px;
            font-size: .8rem;
        }

        .hist-chip b {
            font-weight: 600;
        }

        .hist-chip span {
            color: #5b8a6d;
        }

        .hist-close {
            border: 0;
            background: #f5f7fb;
            color: #475569;
            font-weight: 500;
            border-radius: 11px;
            padding: 8px 18px;
            transition: background .15s;
        }

        .hist-close:hover {
            background: #edf1f8;
        }

        .fy {
            background: #f7f9fc;
            border-radius: 14px;
            margin-bottom: 8px;
            overflow: hidden;
            transition: background .15s, box-shadow .15s;
        }

        .fy[open] {
            background: #fff;
            box-shadow: 0 0 0 1px #edf1f6, 0 4px 14px rgba(15, 23, 42, .04);
        }

        .fy>summary {
            list-style: none;
            cursor: pointer;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 26px;
            padding: 12px 14px 12px 18px;
            font-size: .88rem;
        }

        .fy>summary:hover {
            background: #f1f5fb;
        }

        .fy[open]>summary:hover {
            background: transparent;
        }

        .fy>summary::-webkit-details-marker {
            display: none;
        }

        .fy>summary .t {
            font-weight: 600;
            min-width: 96px;
            color: var(--ink);
        }

        .fy>summary .st {
            display: flex;
            flex-direction: column;
            line-height: 1.25;
        }

        .fy>summary .st small {
            font-size: .7rem;
            color: #94a3b8;
        }

        .fy>summary .st b {
            font-weight: 600;
            color: #334155;
        }

        .fy>summary .st b.pos {
            color: #1e7a46;
        }

        .fy>summary .chev {
            margin-left: auto;
            width: 30px;
            height: 30px;
            border-radius: 50%;
            background: #fff;
            color: #7c8aa5;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: transform .2s, background .15s;
        }

        .fy[open]>summary .chev {
            transform: rotate(180deg);
            background: #f5f7fb;
        }

        .fy .in {
            padding: 0 18px 12px;
        }

        .fy .in .ptable th {
            background: transparent;
            border-bottom: 1px solid #eef1f6;
            color: #94a3b8;
        }

        .fy .in .ptable td {
            border-bottom: 1px solid #f3f5f9;
        }

        .fy .op td {
            color: #94a3b8;
            font-style: normal;
            border-bottom: 0 !important;
        }

        .hist-end {
            text-align: center;
            font-size: .8rem;
            color: #a3adbd;
            margin-top: 12px;
        }

        @media (max-width: 575px) {
            #historyModal .modal-header,
            #historyModal .modal-body,
            #historyModal .modal-footer {
                padding-left: 14px;
                padding-right: 14px;
            }

            .fy>summary {
                gap: 8px 16px;
                padding: 12px;
            }

            .fy>summary .t {
                width: 100%;
            }

            .fy .in {
                padding: 0 8px 10px;
            }

            .fy .in .ptable {
                font-size: .8rem;
            }

            .fy .in .ptable th {
                font-size: .62rem;
                letter-spacing: 0;
                white-space: normal;
                padding: 6px 4px;
            }

            .fy .in .ptable td {
                padding: 7px 4px;
            }

            .fy .in .ptable {
                table-layout: fixed;
                width: 100%;
            }

            .fy .in .ptable th:first-child {
                width: 28%;
            }

            .fy .in .ptable td:first-child {
                white-space: nowrap;
            }

            .fy .in .ptable td.a,
            .fy .in .ptable th.a {
                white-space: normal;
                overflow-wrap: anywhere;
            }

            .fy .op td:first-child {
                white-space: normal;
            }
        }

        .pos {
            color: var(--ok);
        }

        /* Light "Load FY …" button in the bonus history */
        .load-older {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border: 0;
            background: #f5f7fb;
            color: #3b5fb0;
            font-weight: 500;
            font-size: .84rem;
            padding: 7px 14px;
            border-radius: 999px;
            transition: background .15s;
        }

        .load-older:hover {
            background: #e8effc;
        }

        .load-older:disabled {
            opacity: .7;
        }

        .load-older:focus-visible {
            outline: 2px solid #9ab8f0;
            outline-offset: 2px;
        }

        /* Printing */
        @page {
            size: A4;
            margin: 12mm;
        }

        @media print {
            body {
                background: #fff;
            }

            .ps-bar,
            .no-print,
            .modal,
            .modal-backdrop {
                display: none !important;
            }

            .wrap {
                max-width: none;
                padding: 0;
            }

            .sheet {
                box-shadow: none;
                border: 0;
                border-radius: 0;
                padding: 0;
            }

            .sheet * {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .ptable tr,
            .net,
            .facts,
            .bonus-h {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            /* slightly tighter spacing on paper so a normal payslip fits one page */
            .hd {
                padding-bottom: 12px;
            }

            .who {
                margin: 14px 0 10px;
            }

            .cols {
                margin-top: 16px;
            }

            .ptable td {
                padding: 6px 4px;
            }

            .net {
                margin-top: 16px;
                padding: 12px 18px;
            }

            .bonus {
                margin-top: 18px;
            }

            .ft {
                margin-top: 16px;
                padding-top: 10px;
            }
        }

        .print-fit.sheet {
            box-shadow: none;
            border: 0;
            border-radius: 0;
            max-width: none;
            margin: 0;
            padding: 4px 6px;
        }
    </style>
</head>

<body>
    <?php include 'inactive_session_expire_check.php'; ?>
    <div class="wrap">
        <!-- Toolbar: back link, admin search, Print and Download PDF -->
        <div class="ps-bar d-print-none">
            <a href="pay_details.php" class="ps-btn ghost"><i class="bi bi-arrow-left"></i><span class="d-none d-sm-inline">Pay details</span></a>
            <?php if ($isAdmin) { ?>
                <form action="" method="GET" class="ps-search" role="search">
                    <i class="bi bi-search"></i>
                    <input type="text" name="ref" placeholder="Payslip reference number" value="<?php echo $h($ref) ?>" aria-label="Payslip reference number">
                    <button type="submit" name="search_by_id" class="ps-go">Open</button>
                </form>
            <?php } ?>
            <?php if ($slip) { ?>
                <div class="ps-actions">
                    <button type="button" data-out="print" class="ps-btn tint"><i class="bi bi-printer"></i>Print</button>
                    <button type="button" data-out="pdf" class="ps-btn tint"><i class="bi bi-download"></i>Download PDF</button>
                </div>
            <?php } ?>
        </div>

        <?php if (!$slip) { ?>
            <div class="msg-card">
                <i class="bi bi-file-earmark-lock"></i>
                <h5 class="mt-2"><?php echo $ref === '' ? 'Open a payslip' : 'Payslip not available'; ?></h5>
                <p class="text-muted mb-3"><?php echo $h($error); ?></p>
                <a href="pay_details.php" class="btn btn-light border">Go to Pay details</a>
            </div>
        <?php } else { ?>
            <article class="sheet" id="sheet">
                <header class="hd">
                    <div>
                        <div class="logo"><img src="../img/logo_bg.png" alt="RSSI"></div>
                        <div class="org"><b>Rina Shiksha Sahayak Foundation</b><br>1074/801, Jhapetapur, Backside of Municipality,<br>West Midnapore, West Bengal 721301</div>
                    </div>
                    <div class="ttl">
                        <div class="k">Payslip</div>
                        <div class="p"><?php echo $h($period); ?></div>
                        <div class="r">Ref. <?php echo $h($ref); ?></div>
                        <?php if (!empty($slip['payslip_issued_on'])): ?><div class="r">Issued <?php echo date('d M Y', strtotime($slip['payslip_issued_on'])); ?></div><?php endif; ?>
                    </div>
                    <div class="qrbox">
                        <div class="qr" id="qr" title="Scan to check this payslip is genuine" data-url="<?php echo $h($verifyUrl); ?>"></div>
                        <div class="vcode">Code <b><?php echo $h($verifyCode); ?></b></div>
                    </div>
                </header>

                <div class="who">
                    <span class="n"><?php echo $h($slip['fullname'] ?: '–'); ?></span>
                    <span class="i">Employee ID <?php echo $h($slip['employeeid']); ?></span>
                </div>
                <div class="facts">
                    <div>
                        <div class="k">Designation</div>
                        <div class="v"><?php echo $h($slip['position'] ?: '–'); ?></div>
                    </div>
                    <div>
                        <div class="k">Grade</div>
                        <div class="v"><?php echo $h($slip['grade'] ?: '–'); ?></div>
                    </div>
                    <div>
                        <div class="k">Employment type</div>
                        <div class="v"><?php echo $h($slip['job_type'] ?: '–'); ?></div>
                    </div>
                    <div>
                        <div class="k">Base branch</div>
                        <div class="v"><?php echo $h($slip['basebranch_name'] ?: '–'); ?></div>
                    </div>
                    <div>
                        <div class="k">Deputed branch</div>
                        <div class="v"><?php echo $h($slip['depb_name'] ?: '–'); ?></div>
                    </div>
                    <div>
                        <div class="k">Days paid</div>
                        <div class="v"><?php echo $h($slip['dayspaid']); ?> days</div>
                    </div>
                    <div style="grid-column: span 2">
                        <div class="k">Paid to</div>
                        <div class="v"><?php echo $bank ? $h($bank['bank_name']) . ' · A/c ' . $h($maskAcct($bank['bank_account_number'])) : '<span class="text-muted fw-normal">No savings account on file</span>'; ?></div>
                    </div>
                    <div>
                        <div class="k">Pay period</div>
                        <div class="v"><?php echo $h($period); ?></div>
                    </div>
                </div>

                <div class="cols">
                    <table class="ptable">
                        <caption>Earnings</caption>
                        <thead>
                            <tr>
                                <th>Component</th>
                                <th class="a">Amount (₹)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($earnings as $e): ?><tr>
                                    <td><?php echo $h($e['subcategory']); ?></td>
                                    <td class="a"><?php echo $money($e['amount']); ?></td>
                                </tr><?php endforeach; ?>
                            <?php if (!$earnings): ?><tr class="none">
                                    <td colspan="2">No earnings</td>
                                </tr><?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>Total earnings</td>
                                <td class="a"><?php echo $money($totalEarn); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                    <table class="ptable">
                        <caption>Deductions</caption>
                        <thead>
                            <tr>
                                <th>Component</th>
                                <th class="a">Amount (₹)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($deductions as $d): ?><tr>
                                    <td><?php echo $h($d['subcategory']); ?></td>
                                    <td class="a"><?php echo $money($d['amount']); ?></td>
                                </tr><?php endforeach; ?>
                            <?php if (!$deductions): ?><tr class="none">
                                    <td colspan="2">No deductions</td>
                                </tr><?php endif; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>Total deductions</td>
                                <td class="a"><?php echo $money($totalDeduct); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="net">
                    <div>
                        <div class="k">Net pay</div>
                        <div class="v">₹<?php echo $money($netPay); ?></div>
                        <div class="w"><?php echo $h(ps_rupees_in_words($netPay)); ?></div>
                    </div>
                    <div class="calc">₹<?php echo $money($totalEarn); ?> earnings<br>− ₹<?php echo $money($totalDeduct); ?> deductions</div>
                </div>

                <?php if ($bonusRecent): ?>
                    <section class="bonus">
                        <div class="bonus-h">
                            <div>
                                <div class="t">Bonus</div>
                                <div class="s">Latest months first. The payout is subject to the organisation's policy.</div>
                            </div>
                            <div class="bal">
                                <div class="k">Balance as of <?php echo $h($monthShort($slip['paymonth']) . ' ' . $slip['payyear']); ?></div>
                                <div class="v">₹<?php echo $money($bonusBalance); ?></div>
                            </div>
                        </div>
                        <table class="ptable">
                            <thead>
                                <tr>
                                    <th>Month</th>
                                    <th class="a">Earned (₹)</th>
                                    <th class="a">Paid out (₹)</th>
                                    <th class="a">Balance (₹)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bonusRecent as $bm): ?>
                                    <tr>
                                        <td><?php echo $h($monthShort($bm['mo']) . ' ' . $bm['y']); ?></td>
                                        <td class="a"><?php echo (float)$bm['accrued'] ? $money($bm['accrued']) : '–'; ?></td>
                                        <td class="a"><?php echo (float)$bm['paid'] ? $money($bm['paid']) : '–'; ?></td>
                                        <td class="a fw-semibold"><?php echo $money($bm['balance']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div class="mt-2 no-print"><button type="button" class="linkbtn" data-bs-toggle="modal" data-bs-target="#historyModal"><i class="bi bi-clock-history"></i> See bonus history by year</button></div>
                    </section>
                <?php endif; ?>

                <footer class="ft">
                    <div>This is a computer-generated payslip and does not need a signature.<br>Scan the QR code, or visit login.rssi.in/verify_payslip.php with code <b><?php echo $h($verifyCode); ?></b>, to check that it is genuine.</div>
                    <div class="r">Contact: 7980168159 · info@rssi.in<br>Generated on <?php echo date('d M Y, g:i a', strtotime($slip['payslip_issued_on'] ?: 'now')); ?></div>
                </footer>
            </article>

            <?php if ($bonusRecent && $bonusFirstYear): ?>
                <!-- Bonus history: the latest financial year first; older years load one at a time -->
                <div class="modal fade" id="historyModal" tabindex="-1" aria-labelledby="historyLabel" aria-hidden="true">
                    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <div>
                                    <h5 class="modal-title mb-0" id="historyLabel">Bonus history</h5>
                                    <div class="hist-chip"><span>Balance up to <?php echo $h($period); ?></span><b>₹<?php echo $money($bonusBalance); ?></b></div>
                                </div>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div id="fyList"><?php echo ps_render_year($bonusFirstYear, $money, $monthShort, $h, true); ?></div>
                                <div class="text-center mt-2" id="olderWrap" <?php echo $bonusFirstYear['older_fy'] === null ? 'hidden' : ''; ?>>
                                    <button type="button" class="load-older" id="loadOlder" data-fy="<?php echo (int)$bonusFirstYear['older_fy']; ?>">
                                        <i class="bi bi-arrow-down-circle"></i> Load <span><?php echo $h((string)$bonusFirstYear['older_label']); ?></span>
                                    </button>
                                </div>
                                <div class="hist-end" id="olderEnd" <?php echo $bonusFirstYear['older_fy'] === null ? '' : 'hidden'; ?>>This is the start of the bonus history.</div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="hist-close" data-bs-dismiss="modal">Close</button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Asked before printing or downloading: one page, or normal size -->
            <div class="modal fade" id="fitModal" tabindex="-1" aria-labelledby="fitLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="fitLabel">Download PDF</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted small mb-3">How should a long payslip be laid out?</p>
                            <label class="fitopt"><input class="form-check-input" type="radio" name="fitmode" value="one" checked>
                                <div>
                                    <div class="t">Fit to 1 page</div>
                                    <div class="s">Always one A4 page. If the payslip is long, the text is made smaller so it fits.</div>
                                </div><i class="bi bi-file-earmark ic"></i>
                            </label>
                            <label class="fitopt"><input class="form-check-input" type="radio" name="fitmode" value="normal">
                                <div>
                                    <div class="t">Normal size</div>
                                    <div class="s">Text stays at full size. A long payslip continues on a second page.</div>
                                </div><i class="bi bi-files ic"></i>
                            </label>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="fitGo"><i class="bi bi-file-earmark-arrow-down"></i> Download</button>
                        </div>
                    </div>
                </div>
            </div>
        <?php } ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <?php if ($slip) { ?>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.min.js"></script>
        <script>
            (function() {
                'use strict';
                // QR code drawn in the page; it opens the public check page
                const box = document.getElementById('qr');
                if (box && window.qrcode) {
                    const q = qrcode(0, 'M');
                    q.addData(box.dataset.url);
                    q.make();
                    box.innerHTML = q.createImgTag(4, 0, 'Scan to verify this payslip');
                }

                // Bonus history: load one older financial year per click
                const older = document.getElementById('loadOlder');
                if (older) older.addEventListener('click', () => {
                    const label = older.innerHTML;
                    older.disabled = true;
                    older.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Loading…';
                    const u = new URL(location.href);
                    u.searchParams.set('ajax', 'bonus_year');
                    u.searchParams.set('fy', older.dataset.fy);
                    fetch(u, {
                            credentials: 'same-origin'
                        }).then((r) => r.json()).then((d) => {
                            if (!d.ok) throw new Error(d.error);
                            const list = document.getElementById('fyList');
                            list.querySelectorAll('details.fy').forEach((x) => {
                                x.open = false;
                            });
                            list.insertAdjacentHTML('beforeend', d.html);
                            list.lastElementChild.scrollIntoView({
                                behavior: 'smooth',
                                block: 'nearest'
                            });
                            if (d.older_fy === null) {
                                document.getElementById('olderWrap').hidden = true;
                                document.getElementById('olderEnd').hidden = false;
                            } else {
                                older.dataset.fy = d.older_fy;
                                older.innerHTML = '<i class="bi bi-arrow-down-circle"></i> Load <span></span>';
                                older.querySelector('span').textContent = d.older_label;
                            }
                        }).catch((e) => {
                            older.innerHTML = label;
                            alert(e.message || 'Could not load that year.');
                        })
                        .finally(() => {
                            older.disabled = false;
                        });
                });

                // Print and Download both ask first: fit to one page, or normal size
                const sheet = document.getElementById('sheet');
                const PRINT_W = 702,
                    PRINT_H = 1032; // A4 minus 12 mm margins, in CSS pixels
                const pdfUrl = <?php echo json_encode('payslip_pdf.php?ref=' . rawurlencode($ref)); ?>;
                const modal = new bootstrap.Modal('#fitModal');
                const go = document.getElementById('fitGo');
                let printFit = true,
                    action = 'pdf';
                try {
                    if (localStorage.getItem('payslip_fit') === 'normal') document.querySelector('input[name=fitmode][value=normal]').checked = true;
                } catch (e) {
                    /* storage off */ }

                document.querySelectorAll('[data-out]').forEach((b) => b.addEventListener('click', () => {
                    action = b.dataset.out;
                    document.getElementById('fitLabel').textContent = action === 'print' ? 'Print payslip' : 'Download PDF';
                    go.innerHTML = action === 'print' ? '<i class="bi bi-printer"></i> Print' : '<i class="bi bi-file-earmark-arrow-down"></i> Download';
                    modal.show();
                }));
                go.addEventListener('click', () => {
                    const mode = document.querySelector('input[name=fitmode]:checked').value;
                    try {
                        localStorage.setItem('payslip_fit', mode);
                    } catch (e) {
                        /* ignore */ }
                    modal.hide();
                    if (action === 'print') {
                        printFit = mode === 'one';
                        setTimeout(() => window.print(), 350);
                    } else {
                        window.location.href = pdfUrl + '&fit=' + encodeURIComponent(mode);
                    }
                });

                // Printing: lay out at page width, then shrink to one page if that was chosen
                window.addEventListener('beforeprint', () => {
                    sheet.classList.add('print-fit');
                    sheet.style.width = PRINT_W + 'px';
                    const z = printFit ? Math.min(1, (PRINT_H - 6) / sheet.offsetHeight) : 1;
                    if (z < 1) {
                        sheet.style.zoom = z.toFixed(4);
                        sheet.style.marginLeft = 'auto';
                        sheet.style.marginRight = 'auto';
                    }
                });
                window.addEventListener('afterprint', () => {
                    sheet.classList.remove('print-fit');
                    sheet.style.width = sheet.style.zoom = sheet.style.marginLeft = sheet.style.marginRight = '';
                    printFit = true;
                });
            })();
        </script>
    <?php } ?>
</body>

</html>