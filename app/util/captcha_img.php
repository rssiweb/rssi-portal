<?php
/*
 * Small image captcha without GD (the production image has no GD): draws the characters from a 5x7 pixel font,
 * scaled, rotated and slightly waved, adds soft noise, and returns PNG bytes.
 *   cap_text(5)        random code, no look-alike characters (0/O, 1/I/L, 5/S...)
 *   cap_png($text)     PNG bytes; show as data:image/png;base64,...
 */

const CAP_CHARS = 'ABCDEFGHJKMNPRTUVWXYZ2346789';

/** 5x7 font: 7 rows of 5 bits per character. */
function cap_font(): array
{
    static $f = null;
    if ($f) return $f;
    $f = [
        'A' => ['01110', '10001', '10001', '11111', '10001', '10001', '10001'],
        'B' => ['11110', '10001', '10001', '11110', '10001', '10001', '11110'],
        'C' => ['01110', '10001', '10000', '10000', '10000', '10001', '01110'],
        'D' => ['11100', '10010', '10001', '10001', '10001', '10010', '11100'],
        'E' => ['11111', '10000', '10000', '11110', '10000', '10000', '11111'],
        'F' => ['11111', '10000', '10000', '11110', '10000', '10000', '10000'],
        'G' => ['01110', '10001', '10000', '10111', '10001', '10001', '01111'],
        'H' => ['10001', '10001', '10001', '11111', '10001', '10001', '10001'],
        'J' => ['00111', '00010', '00010', '00010', '00010', '10010', '01100'],
        'K' => ['10001', '10010', '10100', '11000', '10100', '10010', '10001'],
        'M' => ['10001', '11011', '10101', '10101', '10001', '10001', '10001'],
        'N' => ['10001', '10001', '11001', '10101', '10011', '10001', '10001'],
        'P' => ['11110', '10001', '10001', '11110', '10000', '10000', '10000'],
        'R' => ['11110', '10001', '10001', '11110', '10100', '10010', '10001'],
        'T' => ['11111', '00100', '00100', '00100', '00100', '00100', '00100'],
        'U' => ['10001', '10001', '10001', '10001', '10001', '10001', '01110'],
        'V' => ['10001', '10001', '10001', '10001', '10001', '01010', '00100'],
        'W' => ['10001', '10001', '10001', '10101', '10101', '10101', '01010'],
        'X' => ['10001', '10001', '01010', '00100', '01010', '10001', '10001'],
        'Y' => ['10001', '10001', '01010', '00100', '00100', '00100', '00100'],
        'Z' => ['11111', '00001', '00010', '00100', '01000', '10000', '11111'],
        '2' => ['01110', '10001', '00001', '00010', '00100', '01000', '11111'],
        '3' => ['11111', '00010', '00100', '00010', '00001', '10001', '01110'],
        '4' => ['00010', '00110', '01010', '10010', '11111', '00010', '00010'],
        '6' => ['00110', '01000', '10000', '11110', '10001', '10001', '01110'],
        '7' => ['11111', '00001', '00010', '00100', '01000', '01000', '01000'],
        '8' => ['01110', '10001', '10001', '01110', '10001', '10001', '01110'],
        '9' => ['01110', '10001', '10001', '01111', '00001', '00010', '01100'],
    ];
    return $f;
}

/** Is font space (u, v) inside a lit pixel? Pixels are grown a little so diagonal strokes join. */
function cap_on(array $g, float $u, float $v): bool
{
    foreach ([[0, 0], [0.24, 0.24], [-0.24, 0.24], [0.24, -0.24], [-0.24, -0.24]] as [$a, $b]) {
        $fu = (int)floor($u + $a); $fv = (int)floor($v + $b);
        if ($fu >= 0 && $fu <= 4 && $fv >= 0 && $fv <= 6 && $g[$fv][$fu] === '1') {
            if ($a == 0) return true;
            // only join towards a lit diagonal neighbour, so plain edges stay straight
            $nu = (int)floor($u); $nv = (int)floor($v);
            if ($nu >= 0 && $nu <= 4 && $nv >= 0 && $nv <= 6 && $nu != $fu && $nv != $fv) return true;
        }
    }
    return false;
}

function cap_text(int $n = 5): string
{
    $s = '';
    for ($i = 0; $i < $n; $i++) $s .= CAP_CHARS[random_int(0, strlen(CAP_CHARS) - 1)];
    return $s;
}

function cap_png(string $text, int $w = 180, int $h = 56): string
{
    $font = cap_font();
    // background: soft vertical gradient
    $px = [];
    for ($y = 0; $y < $h; $y++) {
        $t = $y / $h;
        $row = [(int)(246 - 8 * $t), (int)(248 - 6 * $t), (int)(252 - 4 * $t)];
        $px[$y] = array_fill(0, $w, $row);
    }
    $put = function (int $x, int $y, array $c, float $a = 1.0) use (&$px, $w, $h) {
        if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) return;
        $o = $px[$y][$x];
        $px[$y][$x] = [(int)($o[0] + ($c[0] - $o[0]) * $a), (int)($o[1] + ($c[1] - $o[1]) * $a), (int)($o[2] + ($c[2] - $o[2]) * $a)];
    };
    // light noise dots
    for ($i = 0; $i < $w * $h / 9; $i++) $put(random_int(0, $w - 1), random_int(0, $h - 1), [150, 165, 190], 0.35);

    $inks = [[30, 58, 112], [44, 62, 80], [20, 90, 140], [70, 50, 110], [35, 85, 70]];
    $n = max(1, strlen($text));
    $cell = ($w - 16) / $n;
    $wave = random_int(0, 628) / 100;
    for ($i = 0; $i < $n; $i++) {
        $g = $font[$text[$i]] ?? null;
        if (!$g) continue;
        $sx = random_int(40, 48) / 10; $sy = random_int(44, 52) / 10;       // scale of one font pixel
        $ang = deg2rad(random_int(-22, 22));
        $cx = 8 + $cell * ($i + 0.5) + random_int(-3, 3); $cy = $h / 2 + random_int(-4, 4);
        $ink = $inks[random_int(0, count($inks) - 1)];
        $cos = cos($ang); $sin = sin($ang);
        $r = (int)ceil(max(5 * $sx, 7 * $sy) * 0.75);
        for ($y = (int)($cy - $r); $y <= $cy + $r; $y++) {
            for ($x = (int)($cx - $r); $x <= $cx + $r; $x++) {
                $hitc = 0;                                                     // 3x3 samples per pixel: smooth edges
                for ($sy2 = 0; $sy2 < 3; $sy2++) for ($sx2 = 0; $sx2 < 3; $sx2++) {
                    $dx = $x + ($sx2 - 1) / 3 - $cx; $dy = $y + ($sy2 - 1) / 3 - $cy + 1.6 * sin($x / 9 + $wave);
                    $u = ($dx * $cos + $dy * $sin) / $sx + 2.5;               // back into font space
                    $v = (-$dx * $sin + $dy * $cos) / $sy + 3.5;
                    if (cap_on($g, $u, $v)) $hitc++;
                }
                if ($hitc) $put($x, $y, $ink, $hitc / 9);
            }
        }
    }
    // two thin curved lines across the text
    for ($k = 0; $k < 2; $k++) {
        $y0 = random_int(14, $h - 14); $amp = random_int(4, 9); $f = random_int(18, 34); $ph = random_int(0, 628) / 100;
        $c = $inks[random_int(0, count($inks) - 1)];
        for ($x = 0; $x < $w; $x++) {
            $y = (int)round($y0 + $amp * sin($x / $f + $ph));
            $put($x, $y, $c, 0.55); $put($x, $y + 1, $c, 0.25);
        }
    }

    $raw = '';
    for ($y = 0; $y < $h; $y++) {
        $raw .= "\0";
        foreach ($px[$y] as $c) $raw .= chr(max(0, min(255, $c[0]))) . chr(max(0, min(255, $c[1]))) . chr(max(0, min(255, $c[2])));
    }
    $chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $chunk('IDAT', cap_zlib($raw)) . $chunk('IEND', '');
}

/** zlib stream: gzcompress when there, else stored (uncompressed) deflate blocks. */
function cap_zlib(string $d): string
{
    if (function_exists('gzcompress')) return gzcompress($d, 6);
    $out = "\x78\x01"; $len = strlen($d); $pos = 0;
    do {
        $part = substr($d, $pos, 65535); $n = strlen($part); $pos += $n;
        $out .= chr($pos >= $len ? 1 : 0) . pack('v', $n) . pack('v', ~$n & 0xFFFF) . $part;
    } while ($pos < $len);
    $a = 1; $b = 0;
    for ($i = 0; $i < $len; $i++) { $a = ($a + ord($d[$i])) % 65521; $b = ($b + $a) % 65521; }
    return $out . pack('N', ($b << 16) | $a);
}
