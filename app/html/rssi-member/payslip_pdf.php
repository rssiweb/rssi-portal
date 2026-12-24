<?php
/**
 * Payslip as a real PDF (text, not a picture), built on the server with FPDF like the goal sheet copy.
 *   payslip_pdf.php?ref=<payslip ref>&fit=one     always one A4 page (text gets smaller for a long payslip)
 *   payslip_pdf.php?ref=<payslip ref>&fit=normal  normal size, continues on more pages if needed
 *   add &inline=1 to open it in the browser instead of downloading
 * Uses payslip.php for the login, the access check (own payslip, or Admin) and all the figures.
 */
define('PAYSLIP_DATA_ONLY', true);
require __DIR__ . '/payslip.php';   // sets $slip, $error, $earnings, $deductions, totals, $bank, bonus figures, helpers

if (!$slip) {
    http_response_code($ref === '' ? 400 : 403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Payslip</title><body style="font-family:system-ui;padding:40px;color:#334155">'
        . '<h3>Payslip not available</h3><p>' . htmlspecialchars((string)$error) . '</p><p><a href="pay_details.php">Go to Pay details</a></p></body>';
    exit;
}

require_once __DIR__ . '/../fpdf186/fpdf.php';
// Inter (open licence) for a modern look; falls back to Helvetica if the font files are not there
$PS_FONT = is_file(__DIR__ . '/../fpdf186/font/Inter-Regular.php') && is_file(__DIR__ . '/../fpdf186/font/Inter-Bold.php') ? 'Inter' : 'Helvetica';
// The Inter files built for this page carry the ₹ sign (encoding cp1252r); otherwise "Rs." is written
$PS_RUPEE = $PS_FONT === 'Inter' && strpos((string)@file_get_contents(__DIR__ . '/../fpdf186/font/Inter-Regular.php'), "'cp1252r'") !== false;

$fitOne = ($_GET['fit'] ?? 'one') !== 'normal';
$inline = !empty($_GET['inline']);

/** Text for the core PDF fonts (Windows-1252) */
function pp_t($s): string
{
    $s = html_entity_decode(strip_tags((string)$s), ENT_QUOTES, 'UTF-8');
    global $PS_RUPEE;
    $s = str_replace(['–', '‘', '’', '“', '”', '…', '•', '−', "\r"], ['-', "'", "'", '"', '"', '...', '-', '-', ''], $s);   // — and · exist in the PDF fonts
    $hasRupee = !empty($PS_RUPEE);
    $parts = explode('₹', $s);
    $parts = array_map(fn($p) => mb_convert_encoding($p, 'Windows-1252', 'UTF-8'), $parts);
    return implode($hasRupee ? chr(0xA4) : 'Rs. ', $parts);   // Inter files here carry ₹ in place of ¤
}
$rs = fn($n) => 'Rs. ' . number_format((float)$n, 2);
$amt = fn($n) => number_format((float)$n, 2);

// QR code that opens this payslip for checking (same service the certificates use); skipped if it cannot be fetched
$qrFile = null;
$ctx = stream_context_create(['http' => ['timeout' => 4], 'https' => ['timeout' => 4]]);
$png = @file_get_contents('https://qrcode.tec-it.com/API/QRCode?size=small&data=' . rawurlencode($verifyUrl), false, $ctx);
if ($png && strncmp($png, "\x89PNG", 4) === 0) {
    $qrFile = tempnam(sys_get_temp_dir(), 'psqr') . '.png';
    file_put_contents($qrFile, $png);
}
$logo = __DIR__ . '/../img/logo_bg.png';

/**
 * Draws the payslip in the same design as the payslip page: organisation header with QR, title and employee,
 * three summary tiles, details box, earnings and deductions boxes, net pay in words, bonus, footer.
 * $k scales every font size and row height (1 = normal).
 * $paged = false keeps everything on page 1 ("fit to one page"); true lets rows continue on new pages.
 * Returns the PDF object; its GetY() after drawing tells how tall the content was.
 */
$draw = function (float $k, bool $paged) use ($PS_FONT, $verifyCode, $slip, $ref, $period, $earnings, $deductions, $totalEarn, $totalDeduct, $netPay, $bank, $maskAcct,
                                               $bonusRecent, $bonusBalance, $monthShort, $qrFile, $logo, $amt) {
    $pdf = new class('P', 'mm', 'A4') extends FPDF {
        public $fam = 'Helvetica'; public $sb = false; public $sc = 1.0; public $foot = '';
        function f($style, $size)
        {
            $size *= ($this->fam === 'Inter' ? 0.94 : 1) * $this->sc;
            if ($style === 'S') { $this->sb ? $this->SetFont('InterSB', '', $size) : $this->SetFont($this->fam, 'B', $size); return; }
            $this->SetFont($this->fam, $style, $size);
        }
        /** Rectangle with rounded corners ($style: D, F or DF) */
        function RRect($x, $y, $w, $h, $r, $style = 'D')
        {
            $k = $this->k; $hp = $this->h;
            $op = $style == 'F' ? 'f' : (($style == 'FD' || $style == 'DF') ? 'B' : 'S');
            $MyArc = 4 / 3 * (sqrt(2) - 1);
            $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
            $xc = $x + $w - $r; $yc = $y + $r;
            $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
            $this->_arc($xc + $r * $MyArc, $yc - $r, $xc + $r, $yc - $r * $MyArc, $xc + $r, $yc);
            $xc = $x + $w - $r; $yc = $y + $h - $r;
            $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
            $this->_arc($xc + $r, $yc + $r * $MyArc, $xc + $r * $MyArc, $yc + $r, $xc, $yc + $r);
            $xc = $x + $r; $yc = $y + $h - $r;
            $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
            $this->_arc($xc - $r * $MyArc, $yc + $r, $xc - $r, $yc + $r * $MyArc, $xc - $r, $yc);
            $xc = $x + $r; $yc = $y + $r;
            $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
            $this->_arc($xc - $r, $yc - $r * $MyArc, $xc - $r * $MyArc, $yc - $r, $xc, $yc - $r);
            $this->_out($op);
        }
        function _arc($x1, $y1, $x2, $y2, $x3, $y3)
        {
            $h = $this->h;
            $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x1 * $this->k, ($h - $y1) * $this->k, $x2 * $this->k, ($h - $y2) * $this->k, $x3 * $this->k, ($h - $y3) * $this->k));
        }
        function Footer()
        {
            $this->SetY(-11);
            $this->f('', 6.6); $this->SetTextColor(100, 116, 139);
            $this->Cell(150, 4, $this->foot, 0, 0, 'L');
            $this->Cell(0, 4, 'Page ' . $this->PageNo() . ' of {nb}', 0, 0, 'R');
        }
    };
    if ($PS_FONT === 'Inter') {
        $pdf->AddFont('Inter', '', 'Inter-Regular.php');
        $pdf->AddFont('Inter', 'B', 'Inter-Bold.php');
        if (is_file(__DIR__ . '/../fpdf186/font/Inter-SemiBold.php')) { $pdf->AddFont('InterSB', '', 'Inter-SemiBold.php'); $pdf->sb = true; }
    }
    $pdf->fam = $PS_FONT; $pdf->sc = $k;
    $pdf->foot = pp_t('Rina Shiksha Sahayak Foundation  |  Payslip ref. ' . $ref . '  |  Code ' . $verifyCode);
    $pdf->AliasNbPages();
    $pdf->SetMargins(14, 13, 14);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTitle(pp_t('Payslip ' . $period . ' - ' . $slip['employeeid']));
    $pdf->SetAuthor('Rina Shiksha Sahayak Foundation');
    $pdf->AddPage();
    $L = 15; $W = 180; $BOTTOM = 297 - 16;
    $ink = [31, 41, 55]; $sub = [100, 116, 139]; $brand = [53, 103, 214]; $line = [227, 232, 239]; $soft = [247, 249, 252];
    $tc = fn($c) => $pdf->SetTextColor($c[0], $c[1], $c[2]);
    $fc = fn($c) => $pdf->SetFillColor($c[0], $c[1], $c[2]);
    $dc = fn($c) => $pdf->SetDrawColor($c[0], $c[1], $c[2]);
    $font = fn($style, $size) => $pdf->f($style, $size);
    $pdf->SetLineWidth(0.25);
    $room = function ($need) use ($pdf, $paged, $BOTTOM) { if ($paged && $pdf->GetY() + $need > $BOTTOM) { $pdf->AddPage(); return true; } return false; };
    $rh = 7.2 * $k;

    // ---- header: logo and organisation (left); PAYSLIP, month, ref, issued (right); QR (far right); blue rule
    $top = $pdf->GetY();
    $logoH = 13 * $k;
    if (is_file($logo)) $pdf->Image($logo, $L, $top, 0, $logoH);
    $pdf->SetXY($L, $top + $logoH + 2.5 * $k);
    $font('B', 7.6); $tc($ink);
    $pdf->Cell(100, 3.9 * $k, 'Rina Shiksha Sahayak Foundation', 0, 2);
    $font('', 7.6); $tc($sub);
    $pdf->MultiCell(100, 3.9 * $k, pp_t("1074/801, Jhapetapur, Backside of Municipality,\nWest Midnapore, West Bengal 721301"), 0, 'L');
    $leftBottom = $pdf->GetY();
    $qr = 22 * $k;
    $right = $qrFile ? $L + $W - $qr - 4 : $L + $W;
    if ($qrFile) {
        $pdf->Image($qrFile, $L + $W - $qr, $top, $qr, $qr);
        $pdf->SetXY($L + $W - $qr - 8, $top + $qr + 0.2);
        $font('', 5.8); $tc($sub);
        $pdf->Cell($qr + 8, 2.8 * $k, pp_t('Code ' . $verifyCode), 0, 0, 'C');
    }
    $pdf->SetXY($right - 80, $top + 0.5 * $k);
    $font('B', 7.2); $tc($brand);
    $pdf->Cell(80, 4.2 * $k, 'P A Y S L I P', 0, 2, 'R');
    $font('B', 15.5); $tc($ink);
    $pdf->Cell(80, 7.5 * $k, pp_t($period), 0, 2, 'R');
    $font('', 7.8); $tc($sub);
    $pdf->Cell(80, 4.2 * $k, pp_t('Ref. ' . $ref), 0, 2, 'R');
    if (!empty($slip['payslip_issued_on'])) $pdf->Cell(80, 4.2 * $k, 'Issued ' . date('d M Y', strtotime($slip['payslip_issued_on'])), 0, 2, 'R');
    $y = max($leftBottom, $top + ($qrFile ? $qr + 3 * $k : 0), $pdf->GetY()) + 4 * $k;
    $dc($brand); $pdf->SetLineWidth(0.55); $pdf->Line($L, $y, $L + $W, $y); $pdf->SetLineWidth(0.25);

    // ---- name and employee ID
    $pdf->SetXY($L, $y + 5 * $k);
    $font('B', 12); $tc($ink);
    $name = pp_t($slip['fullname'] ?: '-');
    $pdf->Cell($pdf->GetStringWidth($name) + 3.5, 6.5 * $k, $name, 0, 0);
    $font('', 8.6); $tc($sub);
    $pdf->Cell(0, 6.5 * $k, pp_t('Employee ID ' . $slip['employeeid']), 0, 1);
    $pdf->Ln(3 * $k);

    // ---- details box: 3 columns x 3 rows
    $facts = [
        ['Designation', $slip['position'] ?: '-', 1], ['Grade', $slip['grade'] ?: '-', 1], ['Employment type', $slip['job_type'] ?: '-', 1],
        ['Base branch', $slip['basebranch_name'] ?: '-', 1], ['Deputed branch', $slip['depb_name'] ?: '-', 1], ['Days paid', $slip['dayspaid'] . ' days', 1],
        ['Paid to', $bank ? $bank['bank_name'] . ' · A/c ' . $maskAcct($bank['bank_account_number']) : 'No savings account on file', 2], null, ['Pay period', $period, 1],
    ];
    $by = $pdf->GetY(); $rowH = 10.2 * $k; $bh = 3 * $rowH + 4.5 * $k; $cw = ($W - 8) / 3;
    $fc($soft); $dc($line); $pdf->RRect($L, $by, $W, $bh, 3, 'DF');
    foreach ($facts as $n => $f) {
        if (!$f) continue;
        [$kl, $v, $span] = $f;
        $pdf->SetXY($L + 4.5 + ($n % 3) * $cw, $by + 3 * $k + intdiv($n, 3) * $rowH);
        $font('', 6.6); $tc($sub);
        $pdf->Cell($cw * $span - 3, 3.9 * $k, strtoupper(pp_t($kl)), 0, 2);
        $font('S', 8.4); $tc($ink);
        $pdf->Cell($cw * $span - 3, 5 * $k, pp_t($v), 0, 0);
    }
    $pdf->SetY($by + $bh + 7 * $k);

    // ---- earnings and deductions: two tables, each at its own height
    $gap = 8; $tw = ($W - $gap) / 2; $xE = $L; $xD = $L + $tw + $gap;
    $tables = [[$xE, 'Earnings', $earnings, 'Total earnings', $totalEarn, 'No earnings'], [$xD, 'Deductions', $deductions, 'Total deductions', $totalDeduct, 'No deductions']];
    $head = function ($x, $t) use ($pdf, $font, $tc, $dc, $ink, $sub, $line, $tw, $k) {
        $pdf->SetX($x);
        $font('B', 9); $tc($ink);
        $pdf->Cell($tw, 6 * $k, $t, 0, 2);
        $font('S', 6.6); $tc($sub);
        $pdf->Cell($tw * 0.6, 6.2 * $k, 'COMPONENT', 0, 0);
        $pdf->Cell($tw * 0.4, 6.2 * $k, pp_t('AMOUNT (₹)'), 0, 1, 'R');
        $dc($line); $pdf->Line($x, $pdf->GetY(), $x + $tw, $pdf->GetY());
    };
    $row = function ($x, $label, $val, $kind) use ($pdf, $font, $tc, $dc, $ink, $sub, $line, $tw, $rh) {
        $pdf->SetX($x);
        if ($kind === 'tot') { $dc($line); $pdf->Line($x, $pdf->GetY(), $x + $tw, $pdf->GetY()); $font('B', 8.6); $tc($ink); }
        elseif ($kind === 'none') { $font('', 8.4); $tc($sub); }
        else { $font('', 8.6); $tc($ink); }
        $pdf->Cell($tw * 0.62, $rh, pp_t($label), 0, 0);
        $pdf->Cell($tw * 0.38, $rh, pp_t($val), 0, 1, 'R');
        if ($kind === 'row') { $dc([238, 241, 245]); $pdf->Line($x, $pdf->GetY(), $x + $tw, $pdf->GetY()); }
    };
    $count = max(count($earnings), count($deductions), 1) + 1;
    $need = 12.2 * $k + $count * $rh;
    if (!$paged || $pdf->GetY() + $need <= $BOTTOM) {
        $y0 = $pdf->GetY(); $maxY = $y0;
        foreach ($tables as [$x, $t, $list, $totL, $tot, $none]) {
            $pdf->SetY($y0); $head($x, $t);
            foreach ($list as $r) $row($x, $r['subcategory'], $amt($r['amount']), 'row');
            if (!$list) $row($x, $none, '', 'none');
            $row($x, $totL, $amt($tot), 'tot');
            $maxY = max($maxY, $pdf->GetY());
        }
        $pdf->SetY($maxY);
    } else {
        // long lists: rows continue on the next pages, headings repeated
        $heads = function () use ($pdf, $tables, $head) { $y = $pdf->GetY(); $end = $y; foreach ($tables as [$x, $t]) { $pdf->SetY($y); $head($x, $t); $end = $pdf->GetY(); } $pdf->SetY($end); };
        $L1 = array_map(fn($r) => [$r['subcategory'], $amt($r['amount']), 'row'], $earnings) ?: [['No earnings', '', 'none']];
        $R1 = array_map(fn($r) => [$r['subcategory'], $amt($r['amount']), 'row'], $deductions) ?: [['No deductions', '', 'none']];
        $L1[] = ['Total earnings', $amt($totalEarn), 'tot']; $R1[] = ['Total deductions', $amt($totalDeduct), 'tot'];
        $room(12.2 * $k + $rh * 3);
        $heads();
        for ($i = 0, $n = max(count($L1), count($R1)); $i < $n; $i++) {
            if ($room($rh + 1)) $heads();
            $y = $pdf->GetY();
            if (isset($L1[$i])) { $pdf->SetY($y); $row($xE, ...$L1[$i]); }
            if (isset($R1[$i])) { $pdf->SetY($y); $row($xD, ...$R1[$i]); }
            $pdf->SetY($y + $rh);
        }
    }
    $pdf->Ln(6 * $k);

    // ---- net pay box
    $room(25 * $k);
    $ny = $pdf->GetY(); $nh = 21 * $k;
    $pdf->SetFillColor(238, 243, 253); $pdf->SetDrawColor(207, 220, 248); $pdf->RRect($L, $ny, $W, $nh, 3, 'DF');
    $pdf->SetXY($L + 5.5, $ny + 3.4 * $k);
    $font('B', 7.2); $pdf->SetTextColor(29, 74, 176);
    $pdf->Cell(120, 4 * $k, 'N E T   P A Y', 0, 2);
    $font('B', 17);
    $pdf->Cell(120, 8 * $k, pp_t('₹' . $amt($netPay)), 0, 2);
    $font('', 8); $pdf->SetTextColor(51, 65, 85);
    $pdf->Cell(120, 4.4 * $k, pp_t(ps_rupees_in_words($netPay)), 0, 0);
    $pdf->SetXY($L + 110, $ny + 6.5 * $k);
    $font('', 7.8); $tc($sub);
    $pdf->Cell($W - 115.5, 4.2 * $k, pp_t('₹' . $amt($totalEarn) . ' earnings'), 0, 2, 'R');
    $pdf->Cell($W - 115.5, 4.2 * $k, pp_t('− ₹' . $amt($totalDeduct) . ' deductions'), 0, 2, 'R');
    $pdf->SetY($ny + $nh + 7 * $k);

    // ---- bonus: title (left), balance (right), latest months first
    if ($bonusRecent) {
        $room(32 * $k);
        $by = $pdf->GetY();
        $font('B', 9); $tc($ink);
        $pdf->Cell(120, 5.5 * $k, 'Bonus', 0, 2);
        $font('', 7.4); $tc($sub);
        $pdf->Cell(120, 4 * $k, pp_t("Latest months first. The payout is subject to the organisation's policy."), 0, 0);
        $pdf->SetXY($L + 100, $by - 0.5 * $k);
        $font('', 6.6); $tc($sub);
        $pdf->Cell($W - 100, 3.8 * $k, strtoupper(pp_t('Balance as of ' . $monthShort($slip['paymonth']) . ' ' . $slip['payyear'])), 0, 2, 'R');
        $font('B', 11); $pdf->SetTextColor(30, 107, 58);
        $pdf->Cell($W - 100, 6 * $k, pp_t('₹' . $amt($bonusBalance)), 0, 2, 'R');
        $pdf->SetY($by + 11.5 * $k);
        $cols = [['MONTH', 0.31, 'L'], ['EARNED (₹)', 0.23, 'R'], ['PAID OUT (₹)', 0.23, 'R'], ['BALANCE (₹)', 0.23, 'R']];
        $font('S', 6.6); $tc($sub);
        foreach ($cols as [$t, $w, $a]) $pdf->Cell($W * $w, 6.2 * $k, pp_t($t), 0, 0, $a);
        $pdf->Ln();
        $dc($line); $pdf->Line($L, $pdf->GetY(), $L + $W, $pdf->GetY());
        foreach ($bonusRecent as $bm) {
            $room($rh + 1);
            $vals = [$monthShort($bm['mo']) . ' ' . $bm['y'], (float)$bm['accrued'] ? $amt($bm['accrued']) : '—', (float)$bm['paid'] ? $amt($bm['paid']) : '—', $amt($bm['balance'])];
            foreach ($cols as $n => [$t, $w, $a]) { $font($n === 3 ? 'B' : '', 8.6); $tc($ink); $pdf->Cell($W * $w, $rh, pp_t($vals[$n]), 0, 0, $a); }
            $pdf->Ln();
            $dc([238, 241, 245]); $pdf->Line($L, $pdf->GetY(), $L + $W, $pdf->GetY());
        }
    }

    // ---- footer note: two columns, as on the page
    $room(14 * $k);
    $pdf->Ln(7 * $k);
    $dc($line); $pdf->Line($L, $pdf->GetY(), $L + $W, $pdf->GetY());
    $pdf->Ln(3 * $k);
    $font('', 7.1); $tc($sub);
    $fy = $pdf->GetY();
    $pdf->MultiCell(120, 3.9 * $k, pp_t("This is a computer-generated payslip and does not need a signature.\nScan the QR code, or visit login.rssi.in/verify_payslip.php with code " . $verifyCode . ", to check that it is genuine."), 0, 'L');
    $end = $pdf->GetY();
    $pdf->SetXY($L + 120, $fy);
    $pdf->MultiCell($W - 120, 3.9 * $k, pp_t("Contact: 7980168159 · info@rssi.in\nGenerated on " . date('d M Y, g:i a', strtotime($slip['payslip_issued_on'] ?: 'now'))), 0, 'R');
    $pdf->SetY(max($end, $pdf->GetY()));
    return $pdf;
};

if ($fitOne) {
    // Measure at full size; if it runs past the page, shrink everything in proportion and draw again
    $k = 1.0;
    for ($pass = 0; $pass < 5; $pass++) {
        $end = $draw($k, false)->GetY();
        $limit = 297 - 15;
        if ($end <= $limit) break;
        $k *= max(0.3, ($limit - 12) / ($end - 12)) * 0.99;
    }
    $pdf = $draw($k, false);
} else {
    $pdf = $draw(1.0, true);
}
if ($qrFile) @unlink($qrFile);

$pdf->Output($inline ? 'I' : 'D', $pdfName);
