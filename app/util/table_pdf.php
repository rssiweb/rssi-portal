<?php
/*
 * A simple printable table as PDF (A4 landscape, logo, title, page numbers) – used by exports.
 *   tp_pdf([
 *     'title' => 'Monthly fee report', 'subtitle' => 'December 2026 | Lucknow',
 *     'cols'  => [['Name', 0, 'L', 'wrap'], ['Due', 18, 'R'], ...],   // width 0 = shares what is left; 'wrap' = may use several lines
 *     'rows'  => [[...values...], ...],
 *     'file'  => 'Fee_report_Dec-2026',
 *     'note'  => 'text in the footer',
 *   ]);
 * Text is printed with the core fonts (Windows-1252): ₹ becomes "Rs.".
 */

function tp_t($s): string
{
    $s = str_replace(['₹', '–', '‘', '’', '“', '”', '…', '·', '×', '→'], ['Rs.', '-', "'", "'", '"', '"', '...', '-', 'x', '->'], (string)$s);
    return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
}

/** Lines FPDF's MultiCell needs for $txt in width $w. */
function tp_lines($pdf, float $w, string $txt): int
{
    $max = $w - 2; $n = 0;
    foreach (explode("\n", $txt) as $para) {
        $line = ''; $n++;
        foreach (preg_split('/ +/', $para) as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($pdf->GetStringWidth($try) <= $max) { $line = $try; continue; }
            if ($line !== '') { $n++; $line = ''; }
            while ($pdf->GetStringWidth($word) > $max && strlen($word) > 1) {
                $k = strlen($word);
                while ($k > 1 && $pdf->GetStringWidth(substr($word, 0, $k)) > $max) $k--;
                $word = substr($word, $k); $n++;
            }
            $line = $word;
        }
    }
    return max(1, $n);
}

function tp_pdf(array $o): void
{
    require_once __DIR__ . '/../html/fpdf186/fpdf.php';
    $pdf = new FPDF('L', 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(false);
    $W = 277;
    $cols = $o['cols'];
    $fs = count($cols) > 14 ? 6.4 : (count($cols) > 9 ? 7.2 : 8);
    $lh = $fs * 0.55;
    $fixed = array_sum(array_column($cols, 1));
    $flex = array_keys(array_filter($cols, fn($c) => $c[1] == 0));
    $share = fn($c) => ($c[3] ?? '') === 'wrap' ? 2 : 1;
    $tot = array_sum(array_map(fn($i) => $share($cols[$i]), $flex)) ?: 1;
    $left = max(20 * max(1, count($flex)), $W - $fixed);
    foreach ($flex as $i) $cols[$i][1] = $left * $share($cols[$i]) / $tot;
    $sum = array_sum(array_column($cols, 1));
    if ($sum > $W) foreach ($cols as $i => $c) $cols[$i][1] = $c[1] * $W / $sum;

    $head = function () use ($pdf, $cols, $o, $fs) {
        $logo = __DIR__ . '/../html/img/logo_bg.png';
        if (is_file($logo)) $pdf->Image($logo, 10, 8, 0, 11);
        $pdf->SetXY(10, 8.5); $pdf->SetFont('Helvetica', 'B', 13); $pdf->SetTextColor(20, 40, 90);
        $pdf->Cell(0, 6, tp_t($o['title'] ?? ''), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 8.5); $pdf->SetTextColor(90, 100, 120);
        $pdf->Cell(0, 5, tp_t($o['subtitle'] ?? ''), 0, 1, 'R');
        $pdf->SetY(24);
        $pdf->SetFont('Helvetica', 'B', $fs); $pdf->SetFillColor(238, 242, 248); $pdf->SetTextColor(50, 60, 80); $pdf->SetDrawColor(220, 226, 235); $pdf->SetLineWidth(.15);
        $x = 10; $y = $pdf->GetY(); $hh = 4;
        foreach ($cols as $c) $hh = max($hh, ($fs * .55) * tp_lines($pdf, $c[1], tp_t($c[0])));
        $hh += 1.5;
        foreach ($cols as $c) {
            $pdf->Rect($x, $y, $c[1], $hh, 'DF'); $pdf->SetXY($x, $y + .7);
            $pdf->MultiCell($c[1], $fs * .55, tp_t($c[0]), 0, $c[2] === 'R' ? 'R' : ($c[2] === 'C' ? 'C' : 'L'));
            $x += $c[1];
        }
        $pdf->SetXY(10, $y + $hh);
    };
    $foot = function () use ($pdf, $o) {
        $pdf->SetXY(10, 200); $pdf->SetFont('Helvetica', '', 6.8); $pdf->SetTextColor(130, 140, 155);
        $pdf->Cell(200, 4, tp_t('Rina Shiksha Sahayak Foundation  |  Generated ' . date('j M Y, g:i a') . (($o['note'] ?? '') !== '' ? '  |  ' . $o['note'] : '')), 0, 0, 'L');
        $pdf->Cell(77, 4, 'Page ' . $pdf->PageNo(), 0, 0, 'R');
    };
    $pdf->AddPage(); $head();
    $n = 0;
    foreach ($o['rows'] as $r) {
        $n++;
        $pdf->SetFont('Helvetica', '', $fs); $pdf->SetTextColor(30, 35, 45);
        $vals = []; $h = $lh;
        foreach ($cols as $i => $c) {
            $vals[$i] = tp_t((string)($r[$i] ?? ''));
            $h = max($h, $lh * tp_lines($pdf, $c[1], $vals[$i]));
        }
        $h += 1.2;
        if ($pdf->GetY() + $h > 197) { $foot(); $pdf->AddPage(); $head(); $pdf->SetFont('Helvetica', '', $fs); $pdf->SetTextColor(30, 35, 45); }
        $x = 10; $y = $pdf->GetY();
        if ($n % 2 === 0) { $pdf->SetFillColor(250, 251, 253); $pdf->Rect(10, $y, array_sum(array_column($cols, 1)), $h, 'F'); }
        foreach ($cols as $i => $c) {
            $pdf->Rect($x, $y, $c[1], $h); $pdf->SetXY($x, $y + .6);
            $pdf->MultiCell($c[1], $lh, $vals[$i], 0, $c[2] === 'R' ? 'R' : ($c[2] === 'C' ? 'C' : 'L'));
            $x += $c[1];
        }
        $pdf->SetXY(10, $y + $h);
    }
    if (!$o['rows']) { $pdf->Ln(4); $pdf->SetFont('Helvetica', '', 9); $pdf->Cell(0, 6, 'Nothing to show.', 0, 1); }
    if (!empty($o['total'])) {                                   // a totals row
        $pdf->SetFont('Helvetica', 'B', $fs); $pdf->SetFillColor(238, 242, 248);
        $x = 10; $y = $pdf->GetY(); $h = $lh + 1.5;
        if ($y + $h > 197) { $foot(); $pdf->AddPage(); $head(); $pdf->SetFont('Helvetica', 'B', $fs); $y = $pdf->GetY(); }
        foreach ($cols as $i => $c) { $pdf->Rect($x, $y, $c[1], $h, 'DF'); $pdf->SetXY($x, $y + .7); $pdf->Cell($c[1], $lh, tp_t((string)($o['total'][$i] ?? '')), 0, 0, $c[2]); $x += $c[1]; }
    }
    $foot();
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . ($o['file'] ?? 'export') . '.pdf"');
    header('Cache-Control: no-store');
    echo $pdf->Output('S');
}
