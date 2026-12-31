<?php
/*
 * Monthly student attendance – one query for the page (rssi-member/monthly_attd_report.php) and its CSV export,
 * so both always show the same numbers.
 *   mat_filters($src)        month (YYYY-MM), status (Active / Inactive / '' = all), categories[], classes[], location (id)
 *   mat_data($con, $f)       ['dates' => [...], 'students' => [id => [...]], 'error' => '']
 *   mat_insights($data, $prev)    follow-up details per student (streaks, last came, irregular, dropping, last month)
 *   mat_export($data, $f, $opt, $locName)  CSV or PDF of the chosen rows and columns, then stops
 *
 * Per day: P = punched in, A = a class day (student_class_days for the student's category and centre) with no punch,
 * nothing = no class, a holiday for the centre, an exception (v_exception_students), before admission, or today
 * before the class start time.
 */

function mat_filters(array $src): array
{
    $month = (string)($src['get_month'] ?? $src['month'] ?? '');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
    $status = (string)($src['get_aid'] ?? $src['id'] ?? 'Active');
    if (!in_array($status, ['Active', 'Inactive', ''], true)) $status = 'Active';
    $list = fn($v) => array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), (array)($v ?? [])), fn($x) => $x !== '')));
    $loc = (string)($src['get_location'] ?? '');
    return ['month' => $month, 'status' => $status, 'categories' => $list($src['categories'] ?? []), 'classes' => $list($src['classes'] ?? []),
            'location' => ctype_digit($loc) ? $loc : ''];
}

/** PostgreSQL text[] literal for a parameter. */
function mat_pg_array(array $v): string
{
    return '{' . implode(',', array_map(fn($s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"', $v)) . '}';
}

function mat_data($con, array $f): array
{
    $start = $f['month'] . '-01';
    $end = date('Y-m-t', strtotime($start));
    $dates = [];
    for ($d = $start; $d <= $end; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $dates[] = $d;
    $out = ['dates' => $dates, 'students' => [], 'error' => ''];
    if ($f['location'] === '') return $out;

    $sql = "
WITH students AS (
    SELECT s.student_id, s.studentname, s.category, s.class, s.contact, s.filterstatus, s.doa::date AS doa, s.preferredbranch::text AS branch
    FROM rssimyprofile_student s
    WHERE (s.effectivefrom IS NULL OR DATE_TRUNC('month', s.effectivefrom::date) = DATE_TRUNC('month', $1::date))
      AND DATE_TRUNC('month', s.doa::date) <= DATE_TRUNC('month', $1::date)
      AND s.preferredbranch::text = $3
      AND ($4 = '' OR s.filterstatus = $4)
      AND (cardinality($5::text[]) = 0 OR s.category = ANY($5::text[]))
      AND (cardinality($6::text[]) = 0 OR s.class = ANY($6::text[]))
),
days AS (SELECT generate_series($1::date, $2::date, interval '1 day')::date AS d),
class_days AS (
    SELECT cw.category, cw.location::text AS branch, g::date AS d, MAX(cw.class_start_time) AS starts
    FROM student_class_days cw
    CROSS JOIN LATERAL generate_series(GREATEST(cw.effective_from, $1::date), LEAST(COALESCE(cw.effective_to, $2::date), $2::date), interval '1 day') g
    WHERE cw.location::text = $3
      AND LOWER(TRIM(TO_CHAR(g, 'Dy'))) = ANY (regexp_split_to_array(LOWER(REPLACE(cw.class_days, ' ', '')), ','))
    GROUP BY cw.category, cw.location, g::date
),
punches AS (
    SELECT DISTINCT TRIM(user_id::text) AS uid, punch_in::date AS d
    FROM attendance
    WHERE punch_in >= $1::date AND punch_in < $2::date + 1
),
hols AS (SELECT DISTINCT holiday_date AS d FROM holidays WHERE location::text = $3 AND holiday_date BETWEEN $1::date AND $2::date),
excs AS (SELECT DISTINCT student_id::text AS sid, exception_date AS d FROM v_exception_students WHERE exception_date BETWEEN $1::date AND $2::date)
SELECT s.student_id, s.studentname, s.category, s.class, s.contact, s.filterstatus, dy.d AS day,
       CASE
           WHEN p.uid IS NOT NULL THEN 'P'
           WHEN h.d IS NOT NULL OR e.d IS NOT NULL THEN NULL
           WHEN c.d IS NOT NULL AND s.doa <= dy.d
                AND (dy.d < CURRENT_DATE OR (dy.d = CURRENT_DATE AND CURRENT_TIME >= c.starts)) THEN 'A'
       END AS mark
FROM students s
CROSS JOIN days dy
LEFT JOIN punches p ON p.uid = TRIM(s.student_id::text) AND p.d = dy.d
LEFT JOIN hols h ON h.d = dy.d
LEFT JOIN excs e ON e.sid = s.student_id::text AND e.d = dy.d
LEFT JOIN class_days c ON c.category = s.category AND c.d = dy.d
ORDER BY CASE WHEN s.class = 'Pre-school' THEN 0 ELSE 1 END, s.category, s.class, s.student_id, dy.d";

    $r = @pg_query_params($con, $sql, [$start, $end, $f['location'], $f['status'], mat_pg_array($f['categories']), mat_pg_array($f['classes'])]);
    if (!$r) {
        error_log('[monthly_attd] ' . pg_last_error($con));
        $out['error'] = 'The report could not be loaded. Please try again.';
        return $out;
    }
    while ($row = pg_fetch_assoc($r)) {
        $id = (string)$row['student_id'];
        if (!isset($out['students'][$id])) {
            $out['students'][$id] = ['id' => $id, 'name' => (string)$row['studentname'], 'category' => (string)$row['category'], 'class' => (string)$row['class'],
                                     'contact' => (string)$row['contact'], 'status' => (string)$row['filterstatus'], 'days' => [], 'present' => 0, 'total' => 0, 'pct' => null];
        }
        $s = &$out['students'][$id];
        $s['days'][$row['day']] = $row['mark'];
        if ($row['mark'] !== null) { $s['total']++; if ($row['mark'] === 'P') $s['present']++; }
        unset($s);
    }
    foreach ($out['students'] as &$s) $s['pct'] = $s['total'] ? round($s['present'] * 100 / $s['total'], 2) : null;
    unset($s);
    return $out;
}

/** Previous month (YYYY-MM). */
function mat_prev_month(string $month): string
{
    return date('Y-m', strtotime($month . '-01 -1 month'));
}

/**
 * Follow-up details, added to each student:
 *   longest (most class days absent in a row), now (absent class days in a row up to the latest class day),
 *   since (first day of that current run), last_p (last day present), switches (P/A changes),
 *   h1 / h2 (% in the first / second half of the month), prev (last month's %), flags[] and reasons[].
 * Flags: low (< 75%), full (100%), never (no present day), now (absent the latest 2+ class days in a row),
 *        irregular (keeps switching between present and absent), dropping (down 15+ points on last month, or
 *        20+ points from the first half of the month to the second).
 */
function mat_insights(array &$data, array $prev = [], string $prevLabel = 'last month'): void
{
    $mid = (int)ceil(count($data['dates']) / 2);
    foreach ($data['students'] as $id => &$s) {
        $seq = [];
        foreach (array_values($data['dates']) as $i => $d) {
            $m = $s['days'][$d] ?? null;
            if ($m !== null) $seq[] = [$d, $m, $i < $mid ? 1 : 2];
        }
        $run = 0; $longest = 0; $switch = 0; $prevM = null; $lastP = null; $since = null;
        $half = [1 => [0, 0], 2 => [0, 0]];
        foreach ($seq as [$d, $m, $hf]) {
            if ($m === 'A') { if ($run === 0) $since = $d; $run++; $longest = max($longest, $run); }
            else { $run = 0; $since = null; $lastP = $d; }
            if ($prevM !== null && $prevM !== $m) $switch++;
            $prevM = $m;
            $half[$hf][1]++; if ($m === 'P') $half[$hf][0]++;
        }
        $s['longest'] = $longest;
        $s['now'] = $run;
        $s['since'] = $run ? $since : null;
        $s['last_p'] = $lastP;
        $s['switches'] = $switch;
        $s['h1'] = $half[1][1] >= 3 ? round($half[1][0] * 100 / $half[1][1], 1) : null;
        $s['h2'] = $half[2][1] >= 3 ? round($half[2][0] * 100 / $half[2][1], 1) : null;
        $s['prev'] = array_key_exists($id, $prev) ? $prev[$id] : null;
        $s['delta'] = ($s['prev'] !== null && $s['pct'] !== null) ? round($s['pct'] - $s['prev'], 1) : null;

        $f = []; $why = [];
        $pct = $s['pct'];
        if ($s['total'] > 0 && $s['present'] === 0) { $f[] = 'never'; $why[] = 'Did not come at all this month (' . $s['total'] . ' class days)'; }
        if ($run >= 2 && $s['present'] > 0) { $f[] = 'now'; $why[] = 'Absent the last ' . $run . ' class days, since ' . date('j M', strtotime($since)); }
        if ($longest >= 3 && !in_array('never', $f, true) && !($run === $longest && in_array('now', $f, true))) $why[] = 'Longest absence: ' . $longest . ' class days in a row';
        if ($s['total'] >= 6 && $s['present'] > 0 && $pct !== null && $pct < 90 && $switch >= 4 && $switch / max(1, count($seq) - 1) >= 0.35) { $f[] = 'irregular'; $why[] = 'Irregular – switches between present and absent (' . $switch . ' times)'; }
        $drop = false;
        if ($s['delta'] !== null && $s['delta'] <= -15) { $drop = true; $why[] = 'Down ' . abs($s['delta']) . ' points on ' . $prevLabel . ' (' . rtrim(rtrim(number_format($s['prev'], 1), '0'), '.') . '%)'; }
        if ($s['h1'] !== null && $s['h2'] !== null && $s['h1'] - $s['h2'] >= 20) { $drop = true; $why[] = 'Fell from ' . round($s['h1']) . '% to ' . round($s['h2']) . '% in the second half of the month'; }
        if ($drop) $f[] = 'dropping';
        if ($pct !== null && $pct < 75) { $f[] = 'low'; if (!in_array('never', $f, true)) $why[] = 'Attendance ' . rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%'; }
        if ($pct !== null && $pct >= 100) $f[] = 'full';
        $s['flags'] = $f;
        $s['reasons'] = $why;
    }
    unset($s);
}

function mat_pct_text($p): string
{
    return $p === null ? '' : rtrim(rtrim(number_format((float)$p, 1), '0'), '.') . '%';
}

/**
 * Export the given rows. $opt: format csv|pdf, layout report|followup, cols[] of details|days|totals|followup,
 * title (shown on the PDF). Rows are exported in the order given.
 */
function mat_export(array $rows, array $data, array $f, array $opt, string $locName = ''): void
{
    $monthLabel = date('F Y', strtotime($f['month'] . '-01'));
    $base = date('M-Y', strtotime($f['month'] . '-01')) . ($opt['layout'] === 'followup' ? '_followup_list' : '_attendance_report')
          . ($locName !== '' ? '_' . preg_replace('/[^A-Za-z0-9]+/', '-', $locName) : '') . '_' . date('YmdHis');
    $cols = $opt['cols'];
    $head = []; $lines = [];
    if ($opt['layout'] === 'followup') {
        $head = ['Sl. No.', 'Student ID', 'Student Name', 'Category', 'Class', 'Contact', '%', 'Last came', 'Why follow up', 'Notes'];
        $n = 0;
        foreach ($rows as $s) $lines[] = [++$n, $s['id'], $s['name'], $s['category'], $s['class'], $s['contact'], mat_pct_text($s['pct']),
            $s['last_p'] ? date('j M', strtotime($s['last_p'])) : 'Not this month', implode('; ', $s['reasons']) ?: '–', ''];
    } else {
        $head = ['Sl. No.', 'Student ID', 'Student Name'];
        if (in_array('details', $cols, true)) array_push($head, 'Category', 'Class', 'Contact', 'Status');
        if (in_array('days', $cols, true)) foreach ($data['dates'] as $d) $head[] = date('j', strtotime($d));
        if (in_array('totals', $cols, true)) array_push($head, 'Present', 'Total Class', 'Percentage');
        if (in_array('followup', $cols, true)) array_push($head, 'Absent in a row (longest)', 'Absent now (class days)', 'Last came', 'Last month %', 'Why follow up');
        $n = 0;
        foreach ($rows as $s) {
            $r = [++$n, $s['id'], $s['name']];
            if (in_array('details', $cols, true)) array_push($r, $s['category'], $s['class'], $s['contact'], $s['status']);
            if (in_array('days', $cols, true)) foreach ($data['dates'] as $d) $r[] = $s['days'][$d] ?? '';
            if (in_array('totals', $cols, true)) array_push($r, $s['present'], $s['total'], mat_pct_text($s['pct']));
            if (in_array('followup', $cols, true)) array_push($r, $s['longest'], $s['now'], $s['last_p'] ? date('j M', strtotime($s['last_p'])) : '', mat_pct_text($s['prev']), implode('; ', $s['reasons']));
            $lines[] = $r;
        }
    }
    while (ob_get_level()) ob_end_clean();
    if ($opt['format'] === 'pdf') { mat_pdf($rows, $data, $f, $opt, $monthLabel, $locName, $base); exit; }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $base . '.csv"');
    header('Cache-Control: no-store');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");                                     // so Excel reads names correctly
    fputcsv($o, $head);
    foreach ($lines as $l) fputcsv($o, $l);
    fclose($o);
    exit;
}

function mat_t($s): string
{
    $s = str_replace(['–', '‘', '’', '“', '”', '…', '·', '×'], ['-', "'", "'", '"', '"', '...', '-', 'x'], (string)$s);
    return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
}

/** Lines FPDF's MultiCell needs for $txt in width $w (same word wrap). */
function mat_nb(FPDF $pdf, float $w, string $txt): int
{
    $max = $w - 2; $n = 0;
    foreach (explode("\n", $txt) as $para) {
        $line = ''; $n++;
        foreach (preg_split('/ +/', $para) as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($pdf->GetStringWidth($try) <= $max) { $line = $try; continue; }
            if ($line !== '') { $n++; $line = ''; }
            while ($pdf->GetStringWidth($word) > $max && strlen($word) > 1) {   // a very long word is split
                $k = strlen($word);
                while ($k > 1 && $pdf->GetStringWidth(substr($word, 0, $k)) > $max) $k--;
                $word = substr($word, $k); $n++;
            }
            $line = $word;
        }
    }
    return max(1, $n);
}

/** Printable PDF (A4 landscape) with the logo. Its own column layout so everything fits on the page. */
function mat_pdf(array $rows, array $data, array $f, array $opt, string $monthLabel, string $locName, string $base): void
{
    require_once __DIR__ . '/../html/fpdf186/fpdf.php';
    $pdf = new FPDF('L', 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(false);
    $W = 277;
    $cols = $opt['cols']; $follow = $opt['layout'] === 'followup';
    $days = !$follow && in_array('days', $cols, true);
    $d2 = fn($d) => $d ? date('j M', strtotime($d)) : '-';
    // [label, width (0 = shares the rest), align, value fn, kind]
    $C = [['#', 6, 'C', fn($s, $n) => $n]];
    $C[] = ['Student', 0, 'L', fn($s) => $s['name'] . "\n" . $s['id'], 'student'];
    if ($follow) {
        array_push($C, ['Category', 13, 'L', fn($s) => $s['category']], ['Class', 11, 'L', fn($s) => $s['class']], ['Contact', 21, 'L', fn($s) => $s['contact']],
            ['%', 11, 'R', fn($s) => mat_pct_text($s['pct'])], ['Last came', 15, 'L', fn($s) => $s['last_p'] ? $d2($s['last_p']) : 'Not this month'],
            ['Why follow up', 0, 'L', fn($s) => implode("\n", $s['reasons']) ?: '-', 'wrap'], ['Notes', 48, 'L', fn($s) => '']);
    } else {
        if (in_array('details', $cols, true)) {
            array_push($C, ['Cat.', 11, 'L', fn($s) => $s['category']], ['Class', 10, 'L', fn($s) => $s['class']]);
            if (!$days) array_push($C, ['Contact', 21, 'L', fn($s) => $s['contact']], ['Status', 14, 'L', fn($s) => $s['status']]);
        }
        if ($days) foreach ($data['dates'] as $d) $C[] = [date('j', strtotime($d)), 4.2, 'C', fn($s) => $s['days'][$d] ?? '', 'day'];
        if (in_array('totals', $cols, true)) array_push($C, ['P', 8, 'R', fn($s) => $s['present']], ['Cls', 8, 'R', fn($s) => $s['total']], ['%', 11, 'R', fn($s) => mat_pct_text($s['pct'])]);
        if (in_array('followup', $cols, true)) {
            array_push($C, ['In a row', 11, 'R', fn($s) => $s['longest'] ?: '-'], ['Now', 8, 'R', fn($s) => $s['now'] ?: '-'], ['Last came', 13, 'L', fn($s) => $d2($s['last_p'])],
                ['Prev', 10, 'R', fn($s) => mat_pct_text($s['prev']) ?: '-']);
            if (!$days) $C[] = ['Why follow up', 0, 'L', fn($s) => implode("\n", $s['reasons']) ?: '-', 'wrap'];
        }
    }
    $fixedW = array_sum(array_column($C, 1));
    $flex = array_keys(array_filter($C, fn($c) => $c[1] == 0));
    $share = fn($c) => ($c[4] ?? '') === 'wrap' ? 2.2 : 1;
    $tot = array_sum(array_map(fn($i) => $share($C[$i]), $flex)) ?: 1;
    $left = max(30, $W - $fixedW);
    foreach ($flex as $i) $C[$i][1] = $left * $share($C[$i]) / $tot;
    $reasonLine = $days && in_array('followup', $cols, true);     // with the day grid, reasons go on a line under the row
    $fs = $days ? 6.6 : 7.8; $lh = $days ? 3.6 : 4.2;

    $header = function () use ($pdf, $C, $monthLabel, $locName, $f, $opt, $follow, $fs) {
        $logo = __DIR__ . '/../html/img/logo_bg.png';
        if (is_file($logo)) $pdf->Image($logo, 10, 8, 0, 11);
        $pdf->SetXY(10, 8.5); $pdf->SetFont('Helvetica', 'B', 13); $pdf->SetTextColor(20, 40, 90);
        $pdf->Cell(0, 6, mat_t($follow ? 'Attendance follow-up list' : 'Monthly attendance'), 0, 1, 'R');
        $pdf->SetFont('Helvetica', '', 8.5); $pdf->SetTextColor(90, 100, 120);
        $sub = array_filter([$monthLabel, $locName, $f['status'], $f['categories'] ? implode(', ', $f['categories']) : '', $f['classes'] ? 'Class ' . implode(', ', $f['classes']) : '', $opt['title']]);
        $pdf->Cell(0, 5, mat_t(implode('  |  ', $sub)), 0, 1, 'R');
        $pdf->SetY(24);
        $pdf->SetFont('Helvetica', 'B', $fs); $pdf->SetFillColor(238, 242, 248); $pdf->SetTextColor(50, 60, 80); $pdf->SetDrawColor(220, 226, 235); $pdf->SetLineWidth(.15);
        foreach ($C as $c) $pdf->Cell($c[1], 6, mat_t($c[0]), 1, 0, ($c[4] ?? '') === 'day' ? 'C' : $c[2], true);
        $pdf->Ln();
    };
    $footer = function () use ($pdf) {
        $pdf->SetXY(10, 200); $pdf->SetFont('Helvetica', '', 6.8); $pdf->SetTextColor(130, 140, 155);
        $pdf->Cell(138, 4, mat_t('Rina Shiksha Sahayak Foundation  |  Generated ' . date('j M Y, g:i a') . '  |  P = present, A = absent on a class day'), 0, 0, 'L');
        $pdf->Cell(139, 4, 'Page ' . $pdf->PageNo(), 0, 0, 'R');
    };
    $pdf->AddPage(); $header();
    $n = 0;
    foreach ($rows as $s) {
        $n++;
        $pdf->SetFont('Helvetica', '', $fs);
        $vals = []; $hgt = $lh * 2;                                                    // name + ID
        foreach ($C as $i => $c) {
            $vals[$i] = mat_t((string)$c[3]($s, $n));
            if (in_array($c[4] ?? '', ['student', 'wrap'], true)) $hgt = max($hgt, $lh * mat_nb($pdf, $c[1], $vals[$i]));
        }
        $hgt += 1;
        $why = $reasonLine && $s['reasons'] ? mat_t('Why: ' . implode('; ', $s['reasons'])) : '';
        $whyH = $why !== '' ? $lh * mat_nb($pdf, $W, $why) + 1 : 0;
        if ($pdf->GetY() + $hgt + $whyH > 196) { $footer(); $pdf->AddPage(); $header(); $pdf->SetFont('Helvetica', '', $fs); }
        $x = 10; $y = $pdf->GetY();
        if ($n % 2 === 0) { $pdf->SetFillColor(250, 251, 253); $pdf->Rect(10, $y, $W, $hgt + $whyH, 'F'); }
        foreach ($C as $i => $c) {
            $kind = $c[4] ?? '';
            $pdf->Rect($x, $y, $c[1], $hgt);
            $pdf->SetXY($x, $y + .5);
            if ($kind === 'day') {
                $v = $vals[$i];
                if ($v === 'P') $pdf->SetTextColor(30, 123, 60); elseif ($v === 'A') { $pdf->SetTextColor(179, 38, 30); $pdf->SetFont('Helvetica', 'B', $fs); }
                $pdf->Cell($c[1], $hgt - 1, $v, 0, 0, 'C');
                $pdf->SetFont('Helvetica', '', $fs);
            } elseif ($kind === 'student') {
                [$nm, $id] = explode("\n", $vals[$i]) + [1 => ''];
                $pdf->SetFont('Helvetica', 'B', $fs); $pdf->SetTextColor(30, 35, 45);
                $pdf->MultiCell($c[1], $lh, $nm, 0, 'L');
                $pdf->SetX($x); $pdf->SetFont('Helvetica', '', $fs - .6); $pdf->SetTextColor(110, 120, 135);
                $pdf->Cell($c[1], $lh, $id, 0, 0, 'L');
                $pdf->SetFont('Helvetica', '', $fs);
            } elseif ($kind === 'wrap') {
                $pdf->SetTextColor(30, 35, 45); $pdf->MultiCell($c[1], $lh, $vals[$i], 0, 'L');
            } else {
                $pdf->SetTextColor(30, 35, 45); $pdf->Cell($c[1], $lh, $vals[$i], 0, 0, $c[2]);
            }
            $pdf->SetTextColor(30, 35, 45);
            $x += $c[1];
        }
        $pdf->SetXY(10, $y + $hgt);
        if ($whyH) {
            $pdf->SetFont('Helvetica', 'I', $fs - .4); $pdf->SetTextColor(122, 86, 0);
            $pdf->Rect(10, $y + $hgt, $W, $whyH); $pdf->SetXY(10, $y + $hgt + .5);
            $pdf->MultiCell($W, $lh, $why, 0, 'L');
            $pdf->SetXY(10, $y + $hgt + $whyH);
        }
    }
    if (!$rows) { $pdf->Ln(4); $pdf->SetFont('Helvetica', '', 9); $pdf->Cell(0, 6, 'No students.', 0, 1); }
    $footer();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $base . '.pdf"');
    header('Cache-Control: no-store');
    echo $pdf->Output('S');
}
