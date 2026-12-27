<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    die("Unauthorized access");
}

/*
 * CSV of the Student Concessions list, with the same filters as concession_list.php:
 * year (in effect during that April–March, or 'all'), student, category, status, and the open tab.
 */
$tab = ($_POST['tab'] ?? 'billable') === 'non-billable' ? 'non-billable' : 'billable';
$f = is_array($_POST['filters'] ?? null) ? $_POST['filters'] : [];

$curAyStart = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$yr = (string)($f['year'] ?? $curAyStart);
if ($yr !== 'all' && !preg_match('/^\d{4}$/', $yr)) $yr = (string)$curAyStart;
$studentIds = array_values(array_filter(array_map('strval', (array)($f['student_id'] ?? [])), fn($v) => $v !== ''));
$cats = array_values(array_filter(array_map('strval', (array)($f['concession_category'] ?? [])), fn($v) => $v !== ''));
$status = in_array($f['status'] ?? '', ['active', 'ended', 'upcoming'], true) ? $f['status'] : '';
$thisMonth = date('Y-m-01');

$params = [];
$ph = function ($v) use (&$params) { $params[] = $v; return '$' . count($params); };
$pgArr = fn(array $a) => '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $a)) . '}';
$where = [$tab === 'billable' ? "sc.concession_category IS DISTINCT FROM 'non_billable'" : "sc.concession_category = 'non_billable'"];
if ($yr !== 'all') {
    $where[] = "sc.effective_from <= " . $ph(sprintf('%04d-03-01', (int)$yr + 1)) . "::date AND COALESCE(sc.effective_until, '9999-12-31') >= " . $ph(sprintf('%04d-04-01', (int)$yr)) . "::date";
}
if ($studentIds) $where[] = "sc.student_id = ANY(" . $ph($pgArr($studentIds)) . "::text[])";
if ($cats) $where[] = "sc.concession_category = ANY(" . $ph($pgArr($cats)) . "::text[])";
if ($status === 'active') $where[] = "sc.effective_from <= " . $ph($thisMonth) . "::date AND COALESCE(sc.effective_until, '9999-12-31') >= " . $ph($thisMonth) . "::date";
if ($status === 'ended') $where[] = "sc.effective_until < " . $ph($thisMonth) . "::date";
if ($status === 'upcoming') $where[] = "sc.effective_from > " . $ph($thisMonth) . "::date";

$sql = "SELECT sc.*, sc.effective_from::text ef, sc.effective_until::text eu, s.studentname, s.class, u.fullname AS created_by_name
        FROM student_concessions sc
        JOIN rssimyprofile_student s ON s.student_id = sc.student_id
        LEFT JOIN rssimyaccount_members u ON u.associatenumber = sc.created_by
        WHERE " . implode(" AND ", $where) . " ORDER BY sc.created_at DESC, sc.id DESC";
$res = pg_query_params($con, $sql, $params);
$data = $res ? (pg_fetch_all($res) ?: []) : [];

// Months in effect inside the chosen year (same counting as the list page)
$monthsIn = function ($ef, $eu) use ($yr, $thisMonth) {
    $from = date('Y-m-01', strtotime($ef));
    if (strtotime($ef) > strtotime($from)) $from = date('Y-m-01', strtotime($from . ' +1 month'));
    $to = $eu ? date('Y-m-01', strtotime($eu)) : null;
    if ($yr !== 'all') {
        $ys = sprintf('%04d-04-01', (int)$yr);
        $ye = sprintf('%04d-03-01', (int)$yr + 1);
        if ($from < $ys) $from = $ys;
        if ($to === null || $to > $ye) $to = $ye;
    } elseif ($to === null) {
        $to = max($thisMonth, $from);
    }
    if ($to < $from) return 0;
    [$a, $b] = [explode('-', $from), explode('-', $to)];
    return ((int)$b[0] - (int)$a[0]) * 12 + (int)$b[1] - (int)$a[1] + 1;
};
$ayOf = function ($d) { $t = strtotime($d); $y = (int)date('Y', $t); return (int)date('n', $t) >= 4 ? $y . '-' . ($y + 1) : ($y - 1) . '-' . $y; };
$yearText = $yr === 'all' ? 'all' : $yr . '-' . substr((string)((int)$yr + 1), 2);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="concessions_' . $tab . '_' . $yearText . '_' . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // so Excel shows ₹ and Hindi names correctly
fputcsv($out, ['Student ID', 'Student Name', 'Class', 'Category', 'Amount per month', 'Academic Year (start)', 'Effective From', 'Effective Until',
    $yr === 'all' ? 'Months so far' : 'Months in ' . $yearText, $yr === 'all' ? 'Total so far' : 'Value in ' . $yearText, 'Reason', 'Supporting Document', 'Created By', 'Created At']);
foreach ($data as $r) {
    $m = $monthsIn($r['ef'], $r['eu']);
    fputcsv($out, [
        $r['student_id'],
        $r['studentname'],
        $r['class'],
        ucwords(str_replace('_', ' ', (string)$r['concession_category'])),
        number_format((float)$r['concession_amount'], 2, '.', ''),
        $ayOf($r['ef']),
        date('M Y', strtotime($r['ef'])),
        $r['eu'] ? date('M Y', strtotime($r['eu'])) : 'Ongoing',
        $m,
        number_format((float)$r['concession_amount'] * $m, 2, '.', ''),
        $r['reason'],
        $r['supporting_document'],
        $r['created_by_name'],
        date('d M Y H:i', strtotime($r['created_at'])),
    ]);
}
fclose($out);
exit;
