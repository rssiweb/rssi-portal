<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/student_attrition_data.php";

if (!isLoggedIn("aid")) {
    exit('Access denied');
}

// Same filters and numbers as student_attrition.php
$data = sa_data($con, sa_filters($_GET));
$day = fn($v) => $v ? date("d/m/Y", strtotime($v)) : 'N/A';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=student_attrition_export_' . date('Y-m-d') . '.csv');
echo "\xEF\xBB\xBF"; // lets Excel read UTF-8

$out = fopen('php://output', 'w');
fputcsv($out, ['Student ID', 'Name', 'Class', 'Category', 'DOA', 'Status', 'Fees Due Up To', 'Due Amount', 'Last Attendance', 'Marked Inactive', 'Class Attended', 'Remarks']);
foreach ($data['students'] as $s) {
    fputcsv($out, [
        $s['student_id'],
        $s['studentname'],
        $s['class'],
        $s['category'],
        $day($s['doa']),
        $s['filterstatus'],
        $s['fees_due_upto'],
        '₹' . number_format($s['due_amount'], 2),
        $day($s['last_attended_date']),
        $day($s['effectivefrom']),
        $s['class_attended'] ?: 'N/A',
        $s['remarks'] ?? '',
    ]);
}
fclose($out);
exit();
