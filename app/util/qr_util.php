<?php
/*
 * QR codes without any library (the production image has no GD): byte mode, error correction level M,
 * versions 1–10 (up to 213 bytes – enough for a verification link).
 *   qr_matrix($text)                    rows of booleans (true = dark), or null when the text is too long
 *   qr_fpdf($pdf, $text, $x, $y, $size) draws it on an FPDF page (with the white quiet zone inside $size)
 *   qr_svg($text, $px)                  SVG markup, for web pages
 * Follows the QR Code standard (ISO/IEC 18004), ported from Project Nayuki's reference encoder.
 */

/** [total codewords, EC codewords per block, number of blocks] for level M, versions 1–10. */
const QR_M = [1 => [26, 10, 1], [44, 16, 1], [70, 26, 1], [100, 18, 2], [134, 24, 2], [172, 16, 4], [196, 18, 4], [242, 22, 4], [292, 22, 5], [346, 26, 5]];
const QR_ALIGN = [1 => [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];

function qr_gmul(int $x, int $y): int
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) { $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF; $z ^= (($y >> $i) & 1) * $x; }
    return $z;
}

function qr_rs_divisor(int $degree): array
{
    $r = array_fill(0, $degree, 0); $r[$degree - 1] = 1; $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        for ($j = 0; $j < $degree; $j++) { $r[$j] = qr_gmul($r[$j], $root); if ($j + 1 < $degree) $r[$j] ^= $r[$j + 1]; }
        $root = qr_gmul($root, 0x02);
    }
    return $r;
}

function qr_rs_remainder(array $data, array $div): array
{
    $r = array_fill(0, count($div), 0);
    foreach ($data as $b) {
        $f = $b ^ array_shift($r); $r[] = 0;
        foreach ($div as $i => $c) $r[$i] ^= qr_gmul($c, $f);
    }
    return $r;
}

function qr_matrix(string $text): ?array
{
    $bytes = array_values(unpack('C*', $text) ?: []);
    $len = count($bytes);
    $ver = 0;
    foreach (QR_M as $v => [$total, $ecc, $blocks]) {
        $cap = ($total - $ecc * $blocks) * 8;
        if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= $cap) { $ver = $v; break; }
    }
    if (!$ver) return null;
    [$total, $eccLen, $numBlocks] = QR_M[$ver];
    $dataCw = $total - $eccLen * $numBlocks;

    // data bits: byte mode, length, bytes, terminator, padding
    $bits = [];
    $put = function (int $val, int $n) use (&$bits) { for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1; };
    $put(4, 4); $put($len, $ver < 10 ? 8 : 16);
    foreach ($bytes as $b) $put($b, 8);
    $cap = $dataCw * 8;
    $put(0, min(4, $cap - count($bits)));
    $put(0, (8 - count($bits) % 8) % 8);
    for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) $put($pad, 8);
    $data = [];
    for ($i = 0; $i < count($bits); $i += 8) { $b = 0; for ($j = 0; $j < 8; $j++) $b = ($b << 1) | $bits[$i + $j]; $data[] = $b; }

    // split into blocks, add error correction, interleave
    $numShort = $numBlocks - $total % $numBlocks;
    $shortLen = intdiv($total, $numBlocks);
    $div = qr_rs_divisor($eccLen);
    $blocks = []; $k = 0;
    for ($i = 0; $i < $numBlocks; $i++) {
        $dl = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
        $dat = array_slice($data, $k, $dl); $k += $dl;
        $ecc = qr_rs_remainder($dat, $div);
        if ($i < $numShort) $dat[] = 0;
        $blocks[] = array_merge($dat, $ecc);
    }
    $cw = [];
    for ($i = 0; $i < count($blocks[0]); $i++)
        foreach ($blocks as $j => $blk) if ($i !== $shortLen - $eccLen || $j >= $numShort) $cw[] = $blk[$i];

    // function patterns
    $size = $ver * 4 + 17;
    $m = array_fill(0, $size, array_fill(0, $size, false));
    $fn = array_fill(0, $size, array_fill(0, $size, false));
    $set = function (int $x, int $y, bool $dark) use (&$m, &$fn) { $m[$y][$x] = $dark; $fn[$y][$x] = true; };
    for ($i = 0; $i < $size; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy])
        for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
            $d = max(abs($dx), abs($dy)); $xx = $cx + $dx; $yy = $cy + $dy;
            if ($xx >= 0 && $xx < $size && $yy >= 0 && $yy < $size) $set($xx, $yy, $d !== 2 && $d !== 4);
        }
    $al = QR_ALIGN[$ver]; $na = count($al);
    for ($i = 0; $i < $na; $i++) for ($j = 0; $j < $na; $j++) {
        if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) continue;
        for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $set($al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
    }
    $format = function (int $mask) use ($set, $size) {
        $data = (0 << 3) | $mask;                                       // level M = 0
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $g = fn($i) => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) $set(8, $i, $g($i));
        $set(8, 7, $g(6)); $set(8, 8, $g(7)); $set(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) $set(14 - $i, 8, $g($i));
        for ($i = 0; $i < 8; $i++) $set($size - 1 - $i, 8, $g($i));
        for ($i = 8; $i < 15; $i++) $set(8, $size - 15 + $i, $g($i));
        $set(8, $size - 8, true);
    };
    $format(0);
    if ($ver >= 7) {
        $rem = $ver;
        for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        $vb = ($ver << 12) | $rem;
        for ($i = 0; $i < 18; $i++) { $c = (($vb >> $i) & 1) === 1; $a = $size - 11 + $i % 3; $b = intdiv($i, 3); $set($a, $b, $c); $set($b, $a, $c); }
    }

    // data, in the zigzag order
    $i = 0; $nbits = count($cw) * 8;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) $right = 5;
        for ($vert = 0; $vert < $size; $vert++) for ($j = 0; $j < 2; $j++) {
            $x = $right - $j; $up = (($right + 1) & 2) === 0; $y = $up ? $size - 1 - $vert : $vert;
            if (!$fn[$y][$x] && $i < $nbits) { $m[$y][$x] = (($cw[$i >> 3] >> (7 - ($i & 7))) & 1) === 1; $i++; }
        }
    }

    // the mask with the lowest penalty
    $apply = function (array $g, int $mask) use ($fn, $size) {
        for ($y = 0; $y < $size; $y++) for ($x = 0; $x < $size; $x++) {
            if ($fn[$y][$x]) continue;
            switch ($mask) {
                case 0: $inv = ($x + $y) % 2 === 0; break;
                case 1: $inv = $y % 2 === 0; break;
                case 2: $inv = $x % 3 === 0; break;
                case 3: $inv = ($x + $y) % 3 === 0; break;
                case 4: $inv = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                case 5: $inv = ($x * $y % 2 + $x * $y % 3) === 0; break;
                case 6: $inv = (($x * $y % 2 + $x * $y % 3) % 2) === 0; break;
                default: $inv = ((($x + $y) % 2 + $x * $y % 3) % 2) === 0;
            }
            if ($inv) $g[$y][$x] = !$g[$y][$x];
        }
        return $g;
    };
    $penalty = function (array $g) use ($size) {
        $p = 0; $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($pass = 0; $pass < 2; $pass++) {                       // runs of 5+ in rows and columns
                $run = 0; $last = null;
                for ($x = 0; $x < $size; $x++) {
                    $c = $pass ? $g[$x][$y] : $g[$y][$x];
                    if ($c === $last) { $run++; if ($run === 5) $p += 3; elseif ($run > 5) $p++; } else { $run = 1; $last = $c; }
                }
            }
            for ($x = 0; $x < $size; $x++) {
                if ($g[$y][$x]) $dark++;
                if ($x < $size - 1 && $y < $size - 1 && $g[$y][$x] === $g[$y][$x + 1] && $g[$y][$x] === $g[$y + 1][$x] && $g[$y][$x] === $g[$y + 1][$x + 1]) $p += 3;
            }
        }
        $p += intdiv(abs($dark * 20 - $size * $size * 10), $size * $size) * 10;
        return $p;
    };
    $best = null; $bestP = PHP_INT_MAX; $bestMask = 0;
    $base = $m;
    for ($mask = 0; $mask < 8; $mask++) {
        $m = $base; $format($mask);
        $g = $apply($m, $mask);
        $pp = $penalty($g);
        if ($pp < $bestP) { $bestP = $pp; $best = $g; $bestMask = $mask; }
    }
    return $best;
}

/** Draw on an FPDF page; $size in mm includes a 4-module white border. */
function qr_fpdf($pdf, string $text, float $x, float $y, float $size): bool
{
    $q = qr_matrix($text);
    if (!$q) return false;
    $n = count($q); $u = $size / ($n + 8);
    $pdf->SetFillColor(255, 255, 255); $pdf->Rect($x, $y, $size, $size, 'F');
    $pdf->SetFillColor(0, 0, 0);
    foreach ($q as $r => $row) {
        $c = 0;
        while ($c < $n) {                                               // one rectangle per run of dark modules
            if (!$row[$c]) { $c++; continue; }
            $s = $c; while ($c < $n && $row[$c]) $c++;
            $pdf->Rect($x + ($s + 4) * $u, $y + ($r + 4) * $u, ($c - $s) * $u + 0.01, $u + 0.01, 'F');
        }
    }
    return true;
}

function qr_svg(string $text, int $px = 160): string
{
    $q = qr_matrix($text);
    if (!$q) return '';
    $n = count($q); $d = '';
    foreach ($q as $r => $row) foreach ($row as $c => $on) if ($on) $d .= 'M' . ($c + 4) . ',' . ($r + 4) . 'h1v1h-1z';
    $t = $n + 8;
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px . '" viewBox="0 0 ' . $t . ' ' . $t . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="' . $d . '" fill="#000"/></svg>';
}
