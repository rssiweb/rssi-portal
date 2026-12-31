<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

require_once __DIR__ . "/../../util/fee_ledger.php";

// Filters (same as fee_collection.php) – calculation is shared, so the export always matches the page
$asList = function ($v) {
    if (is_array($v)) return array_values(array_filter(array_map('strval', $v), fn($x) => $x !== ''));
    return ($v === null || $v === '') ? [] : [(string)$v];
};
$status = ($_GET['status'] ?? 'Active') === 'Inactive' ? 'Inactive' : 'Active';
$monthYear = $_GET['month_year'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthYear)) $monthYear = date('Y-m');
$category = $asList($_GET['category'] ?? []);
$class = $asList($_GET['class'] ?? []);
$studentIds = $asList($_GET['student_ids'] ?? []);
$location = (string)($_GET['location'] ?? '');
list($year, $monthNumber) = explode('-', $monthYear);
$month = date('F', strtotime("$year-$monthNumber-01"));
$habitWin = in_array($_GET['habit'] ?? '', ['6', '12'], true) ? (int)$_GET['habit']   // same switch as the fee page
    : ((($_COOKIE['fc_habit_' . preg_replace('/[^A-Za-z0-9]/', '', (string)($associatenumber ?? ''))] ?? '') === '12') ? 12 : 6);   // else the user's saved choice

$hasFilters = !empty($class) || !empty($studentIds) || !empty($category) || $location !== '';
$processedStudents = [];
if ($hasFilters) {
    $students = fl_fetch_students($con, [
        'status' => $status, 'year' => $year, 'month' => $monthNumber, 'category' => $category,
        'class' => $class, 'student_ids' => $studentIds, 'location' => $location,
    ]);
    $processedStudents = fl_compute($con, $students, $year, $monthNumber, null, $habitWin);
}
$summary = fl_summary($processedStudents, "$year-$monthNumber");

// ---------- Export with choices (from the Export window on fee_collection.php): CSV or PDF, the rows on screen or all,
// a fee report with the chosen columns, or a follow-up list of students who still owe money ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['fx'] ?? '') === '1') {
    require_once __DIR__ . "/../../util/table_pdf.php";
    $fmt = ($_POST['format'] ?? '') === 'pdf' ? 'pdf' : 'csv';
    $follow = ($_POST['layout'] ?? '') === 'followup';
    $groups = array_values(array_intersect((array)($_POST['cols'] ?? []), ['details', 'fees', 'payment', 'habit']));
    if (!$follow && !$groups) $groups = ['details', 'fees', 'payment'];
    $byId = [];
    foreach ($processedStudents as $st) $byId[(string)$st['student_id']] = $st;
    $list = [];
    if (($_POST['rows'] ?? '') === 'screen') {                                // the rows on screen, in the order shown
        foreach ((json_decode((string)($_POST['ids'] ?? '[]'), true) ?: []) as $sid) if (isset($byId[(string)$sid])) $list[] = $byId[(string)$sid];
        $viewLabel = mb_substr(trim((string)($_POST['view_label'] ?? '')), 0, 80);
    } else { $list = array_values($byId); $viewLabel = ''; }

    $bandName = ['excellent' => 'Excellent', 'good' => 'Good', 'irregular' => 'Irregular', 'risk' => 'At risk', 'new' => 'New'];
    $num = fn($v) => number_format((float)$v, 2, '.', '');
    $rsT = fn($v) => '₹' . number_format((float)$v, 0);
    $ymName = fn($ym) => date('M Y', strtotime($ym . '-01'));
    $locName = '';
    if ($location !== '') { $lr = pg_query_params($con, "SELECT name FROM office_locations WHERE id::text = $1", [$location]); $locName = $lr && pg_num_rows($lr) ? (string)pg_fetch_result($lr, 0, 0) : ''; }

    // follow-up details from the payment history (the same months the habit score uses)
    $why = function ($st) use ($rsT, $ymName, $bandName, $month, $year) {
        $months = $st['score']['months'] ?? [];
        $run = 0; $runFrom = null;
        for ($i = count($months) - 1; $i >= 0; $i--) {
            $stt = $months[$i]['status'];
            if ($stt === 'open') continue;                                            // this month is still open
            if (in_array($stt, ['unpaid', 'partial'], true)) { $run++; $runFrom = $months[$i]['ym']; } else break;
        }
        $last = null;
        foreach ($months as $mo) if (!empty($mo['last_paid']) && ($last === null || $mo['last_paid'] > $last)) $last = $mo['last_paid'];
        foreach (($st['pay_items'] ?? []) as $pi) if (!empty($pi['core']) && ($last === null || $pi['date'] > $last)) $last = $pi['date'];
        $r = [];
        $due = (float)$st['due_amount']; $carry = (float)$st['carry_forward'];
        if ($due > 0.5) $r[] = 'Due ' . $rsT($due) . ($carry > 0.5 ? ' (' . $rsT($carry) . ' from earlier months)' : '');
        if ($run >= 1) $r[] = 'Not paid for ' . $run . ' month' . ($run > 1 ? 's' : '') . ' in a row' . ($runFrom ? ', from ' . $ymName($runFrom) : '');
        $r[] = $last ? 'Last payment ' . date('j M Y', strtotime($last)) : 'No payment in the months checked';
        $b = $st['score']['band'] ?? 'new';
        if (in_array($b, ['risk', 'irregular'], true)) $r[] = 'Usually pays late (' . $bandName[$b] . ', score ' . $st['score']['score'] . ')';
        if (($st['score']['trend'] ?? '') === 'down') $r[] = 'Paying later than before';
        return ['run' => $run, 'last' => $last, 'reasons' => $r];
    };

    $head = []; $rows = []; $pdfCols = []; $total = [];
    if ($follow) {
        $list = array_values(array_filter($list, fn($st) => (float)$st['due_amount'] > 0.5 && empty($st['no_active_plan'])));
        $head = ['Sl. No.', 'Student ID', 'Student Name', 'Class', 'Contact', 'Due', 'Months not paid in a row', 'Last payment', 'Payment habit', 'Why follow up', 'Notes'];
        $pdfCols = [['#', 7, 'C'], ['Student ID', 18, 'L'], ['Student', 0, 'L', 'wrap'], ['Class', 16, 'L'], ['Contact', 21, 'L'], ['Due', 16, 'R'], ['Months not paid', 14, 'R'],
                    ['Last payment', 18, 'L'], ['Habit', 15, 'L'], ['Why follow up', 0, 'L', 'wrap'], ['Notes', 40, 'L']];
        $n = 0; $sumDue = 0;
        foreach ($list as $st) {
            $w = $why($st); $sumDue += (float)$st['due_amount'];
            $cls = !empty($st['plan_class']) ? $st['plan_class'] : (string)$st['class'];
            $hb = $bandName[$st['score']['band'] ?? 'new'] . (($st['score']['score'] ?? null) !== null ? ' (' . $st['score']['score'] . ')' : '');
            $last = $w['last'] ? date('j M Y', strtotime($w['last'])) : '–';
            $rows[] = [++$n, $st['student_id'], $st['studentname'], $cls, $st['contact'], $fmt === 'pdf' ? $rsT($st['due_amount']) : $num($st['due_amount']), $w['run'], $last, $hb,
                       implode($fmt === 'pdf' ? "\n" : '; ', $w['reasons']), ''];
        }
        $total = ['', '', count($rows) . ' students', '', '', $fmt === 'pdf' ? $rsT($sumDue) : $num($sumDue)];
    } else {
        $def = [['Sl. No.', '#', 7, 'C', fn($st, $n) => $n], ['Student ID', 'Student ID', 18, 'L', fn($st) => $st['student_id']], ['Student Name', 'Student', 0, 'L', fn($st) => $st['studentname'], 'wrap']];
        if (in_array('details', $groups, true)) array_push($def,
            ['Class', 'Class', 14, 'L', fn($st) => !empty($st['plan_class']) ? $st['plan_class'] : (string)$st['class']],
            ['Plan', 'Plan', 18, 'L', fn($st) => (string)($st['plan_type'] ?? $st['student_type'] ?? '')],
            ['Contact', 'Contact', 20, 'L', fn($st) => $st['contact']],
            ['DOA', 'DOA', 15, 'L', fn($st) => $st['doa']],
            ['Location', 'Location', 0, 'L', fn($st) => (string)($st['location_name'] ?? ''), 'wrap']);
        $money = fn($key) => fn($st) => is_callable($key) ? $key($st) : (float)($st[$key] ?? 0);
        if (in_array('fees', $groups, true)) array_push($def,
            ['Admission Fee', 'Admission', 15, 'R', $money('admission_fee'), 'm'],
            ['Monthly Fee', 'Monthly', 15, 'R', $money('monthly_fee'), 'm'],
            ['Miscellaneous', 'Misc.', 13, 'R', $money(fn($st) => (float)($st['miscellaneous'] ?? 0) + (float)($st['student_specific_fees'] ?? 0)), 'm'],
            ['Concession', 'Concession', 15, 'R', $money('concession_amount'), 'm'],
            ['Carry Forward', 'Brought fwd', 15, 'R', $money('carry_forward'), 'm'],
            ['Net Fee', 'Net fee', 15, 'R', $money(fn($st) => (float)$st['net_fee'] - (float)$st['concession_amount']), 'm']);
        if (in_array('payment', $groups, true)) array_push($def,
            ['Paid', 'Paid', 15, 'R', $money('core_paid_amount'), 'm'],
            ['Due', 'Due', 15, 'R', $money('due_amount'), 'm'],
            ['Other Charges Paid', 'Other paid', 15, 'R', $money(fn($st) => (float)$st['paid_amount'] - (float)$st['core_paid_amount']), 'm']);
        if (in_array('habit', $groups, true)) array_push($def,
            ['Payment Habit Score', 'Habit score', 13, 'R', fn($st) => $st['score']['score'] ?? ''],
            ['Payment Habit Band', 'Habit', 15, 'L', fn($st) => $bandName[$st['score']['band'] ?? 'new']],
            ['Year Score', 'Year score', 13, 'R', fn($st) => ($ys = $st['year_score'] ?? null) && $ys['score'] !== null ? $ys['score'] . ($ys['final'] ? '' : ' (so far)') : ''],
            ['Year Band', 'Year band', 15, 'L', fn($st) => ($ys = $st['year_score'] ?? null) ? $bandName[$ys['band']] : ''],
            ['Months Counted', 'Months', 12, 'R', fn($st) => ($ys = $st['year_score'] ?? null) ? $ys['counted'] . ' of ' . $ys['months'] : ''],
            ['Eligible for Reward', 'Reward', 12, 'L', fn($st) => ($ys = $st['year_score'] ?? null) ? ($ys['eligible'] ? 'Yes' : 'No') : '']);
        $head = array_column($def, 0);
        $pdfCols = array_map(fn($d) => [$d[1], $d[2], $d[3], ($d[5] ?? '') === 'wrap' ? 'wrap' : ''], $def);
        $sums = [];
        $n = 0;
        foreach ($list as $st) {
            $n++; $r = [];
            foreach ($def as $i => $d) {
                $v = $d[4]($st, $n);
                if (($d[5] ?? '') === 'm') { $sums[$i] = ($sums[$i] ?? 0) + $v; $v = $fmt === 'pdf' ? (abs($v) < 0.5 ? '–' : ($v < 0 ? $rsT(-$v) . ' Cr' : $rsT($v))) : $num($v); }
                elseif ($fmt === 'pdf' && $d[0] === 'DOA' && $v !== '') $v = date('j M y', strtotime($v));
                $r[] = $v;
            }
            $rows[] = $r;
        }
        foreach ($def as $i => $d) $total[$i] = isset($sums[$i]) ? ($fmt === 'pdf' ? $rsT($sums[$i]) : $num($sums[$i])) : ($i === 2 ? 'Total (' . count($rows) . ')' : '');
    }

    $base = ($follow ? 'Fee_followup_list_' : 'Monthly_Fee_Report_') . $month . '_' . $year . ($locName !== '' ? '_' . preg_replace('/[^A-Za-z0-9]+/', '-', $locName) : '');
    $sub = implode('  |  ', array_filter([$month . ' ' . $year, $locName, $status, $category ? implode(', ', $category) : '', $class ? 'Class ' . implode(', ', $class) : '', $viewLabel]));
    if ($fmt === 'pdf') {
        tp_pdf(['title' => $follow ? 'Fee follow-up list' : 'Monthly fee report', 'subtitle' => $sub, 'cols' => $pdfCols, 'rows' => $rows, 'total' => $total, 'file' => $base,
                'note' => 'Generated by ' . ($fullname ?? '') . ($habitWin === 12 ? '  |  Payment habit: academic year so far' : '  |  Payment habit: last 6 months')]);
        exit;
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $base . '.csv"');
    header('Cache-Control: no-store');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");                                     // so Excel reads names correctly
    fputcsv($o, $head);
    foreach ($rows as $r) fputcsv($o, $r);
    if ($rows) fputcsv($o, $total);
    fclose($o);
    exit;
}

// Set headers for Excel download
header('Content-Type: application/vnd.ms-excel');
header('Content-Disposition: attachment; filename="Monthly_Fee_Report_' . $month . '_' . $year . '.xls"');

// Start HTML output for Excel
echo '<html>';
echo '<head><meta charset="UTF-8"></head>';
echo '<body>';

// Report title and filters
echo '<h2>Monthly Fee Collection Report</h2>';
echo '<strong>Month:</strong> ' . $month . ' ' . $year . '<br>';
echo '<strong>Status:</strong> ' . $status . '<br>';
if (!empty($category)) {
    echo '<strong>Category:</strong> ' . htmlspecialchars(implode(', ', $category)) . '<br>';
}
if (!empty($class)) {
    echo '<strong>Class:</strong> ' . htmlspecialchars(implode(', ', $class)) . '<br>';
}
if (!empty($studentIds)) {
    echo '<strong>Student IDs:</strong> ' . htmlspecialchars(implode(', ', $studentIds)) . '<br>';
}
if (!empty($location)) {
    $locationNameResult = pg_query_params($con, "SELECT name FROM office_locations WHERE id::text = $1", [$location]);
    $locationNameRow = $locationNameResult ? pg_fetch_assoc($locationNameResult) : null;
    $locationName = $locationNameRow['name'] ?? $location;
    echo '<strong>Location:</strong> ' . htmlspecialchars($locationName) . '<br>';
}
echo '<strong>Payment habit:</strong> ' . ($habitWin === 12 ? 'academic year so far (April to ' . $month . ' ' . $year . ')' : 'last 6 months') . '<br>';
echo '<strong>Generated On:</strong> ' . date('d-M-Y H:i:s') . '<br>';
echo '<strong>Generated By:</strong> ' . $fullname . ' (' . $associatenumber . ')<br>';

// Summary section
echo '<h3>Summary</h3>';
echo '<table border="1">';
echo '<tr>';
echo '<th>Total Students</th>';
echo '<th>Total Fee</th>';
echo '<th>Total Concession</th>';
echo '<th>Total Net Fee</th>';
echo '<th>Total Paid</th>';
echo '<th>Total Due</th>';
echo '<th>Total Carry Forward</th>';
echo '</tr>';
echo '<tr>';
echo '<td>' . $summary['total_students'] . '</td>';
echo '<td>₹' . number_format($summary['total_fee'], 2) . '</td>';
echo '<td>₹' . number_format($summary['total_concession'], 2) . '</td>';
echo '<td>₹' . number_format(($summary['total_net_fee'] - $summary['total_concession']), 2) . '</td>';
echo '<td>₹' . number_format($summary['total_paid'], 2) . '</td>';
echo '<td>₹' . number_format($summary['total_due'], 2) . '</td>';
echo '<td>₹' . number_format($summary['total_carry_forward'], 2) . '</td>';
echo '</tr>';
echo '</table>';

// Detailed data section
echo '<h3>Student Fee Details</h3>';
echo '<table border="1">';
echo '<tr>';
echo '<th>Student ID</th>';
echo '<th>Name</th>';
echo '<th>Class</th>';
echo '<th>Contact</th>';
echo '<th>DOA</th>';
echo '<th>Type</th>';
echo '<th>Admission Fee</th>';
echo '<th>Monthly Fee</th>';
echo '<th>Miscellaneous</th>';
echo '<th>Concession</th>';
echo '<th>Carry Forward</th>';
echo '<th>Net Fee</th>';
echo '<th>Paid</th>';
echo '<th>Due</th>';
echo '<th>Other Charges Paid</th>';
echo '<th>Location</th>';
$habitCol = $habitWin === 12 ? 'academic year so far' : 'last 6 months';
echo '<th>Payment Habit Score (' . $habitCol . ')</th>';
echo '<th>Payment Habit Band (' . $habitCol . ')</th>';
echo '<th>Year Score</th>';
echo '<th>Year Band</th>';
echo '<th>Months Counted</th>';
echo '<th>Full Year</th>';
echo '<th>Eligible for Reward (year score ' . FL_REWARD_SCORE . '+)</th>';
echo '</tr>';

foreach ($processedStudents as $student) {
    echo '<tr>';
    echo '<td>' . htmlspecialchars($student['student_id']) . '</td>';
    echo '<td>' . htmlspecialchars($student['studentname']) . '</td>';
    echo '<td>' . htmlspecialchars((string)$student['class']) . '</td>';
    echo '<td>' . htmlspecialchars((string)$student['contact']) . '</td>';
    echo '<td>' . $student['doa'] . '</td>';
    echo '<td>' . $student['student_type'] . '</td>';
    echo '<td>' . ($student['admission_fee'] > 0 ? '₹' . number_format($student['admission_fee'], 2) : '-') . '</td>';
    echo '<td>₹' . number_format($student['monthly_fee'], 2) . '</td>';

    // Calculate total miscellaneous (standard + student-specific)
    $standardMisc = $student['miscellaneous'] ?? 0;
    $studentSpecific = $student['student_specific_fees'] ?? 0;
    $totalMisc = $standardMisc + $studentSpecific;
    echo '<td>' . ($totalMisc > 0 ? '₹' . number_format($totalMisc, 2) : '-') . '</td>';

    echo '<td>' . ($student['concession_amount'] > 0 ? '₹' . number_format($student['concession_amount'], 2) : '-') . '</td>';
    echo '<td>₹' . number_format($student['carry_forward'], 2) . '</td>';
    echo '<td>₹' . number_format(($student['net_fee'] - $student['concession_amount']), 2) . '</td>';
    echo '<td>₹' . number_format($student['core_paid_amount'], 2) . '</td>';

    // Format due amount with credit indicator
    $dueAmount = $student['due_amount'];
    $formattedDue = '₹' . number_format(abs($dueAmount), 2);
    if ($dueAmount < 0) {
        $formattedDue .= ' (Cr)';
    }
    echo '<td>' . $formattedDue . '</td>';

    echo '<td>₹' . number_format(($student['paid_amount'] - $student['core_paid_amount']), 2) . '</td>';
    echo '<td>' . htmlspecialchars((string)($student['location_name'] ?? '')) . '</td>';
    echo '<td>' . ($student['score']['score'] ?? '') . '</td>';
    echo '<td>' . ['excellent' => 'Excellent', 'good' => 'Good', 'irregular' => 'Irregular', 'risk' => 'At risk', 'new' => 'New'][$student['score']['band']] . '</td>';
    // Year score for the academic year (April to the selected month; final once March is over)
    $ys = $student['year_score'] ?? null;
    echo '<td>' . ($ys && $ys['score'] !== null ? $ys['score'] . ($ys['final'] ? '' : ' (so far)') : '') . '</td>';
    echo '<td>' . ($ys ? ['excellent' => 'Excellent', 'good' => 'Good', 'irregular' => 'Irregular', 'risk' => 'At risk', 'new' => 'New'][$ys['band']] : '') . '</td>';
    echo '<td>' . ($ys ? $ys['counted'] . ' of ' . $ys['months'] : '') . '</td>';
    echo '<td>' . ($ys ? ($ys['full_year'] ? 'Yes' : 'No') : '') . '</td>';
    echo '<td>' . ($ys ? ($ys['eligible'] ? 'Yes' : 'No') : '') . '</td>';
    echo '</tr>';
}

echo '</table>';
echo '</body></html>';
exit;
