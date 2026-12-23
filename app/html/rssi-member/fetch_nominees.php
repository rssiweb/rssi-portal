<?php
/**
 * Nominee search for my_certificate.php (Admin): Select2 results grouped as
 *   Associates (id = associate number), Students (id = student id) and
 *   Non-registered candidates found on earlier certificates (id = "NR:<phone>" or "NR:<name>",
 *   with name / email / phone / scode so the form can be filled in).
 * GET q = search text (name, id, phone or email)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

header('Content-Type: application/json');
if (!isLoggedIn("aid") || $role !== 'Admin') {
    http_response_code(403);
    echo json_encode(['results' => []]);
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '') {
    echo json_encode(['results' => []]);
    exit;
}
$like = '%' . $q . '%';
$groups = [];

// Associates (all statuses: letters may be issued to people who have left)
$r = pg_query_params($con, "SELECT associatenumber, fullname, filterstatus FROM rssimyaccount_members
    WHERE fullname ILIKE $1 OR associatenumber::text ILIKE $1 OR email ILIKE $1 OR phone::text ILIKE $1
    ORDER BY (filterstatus = 'Active') DESC, fullname LIMIT 10", [$like]);
$list = [];
if ($r) while ($x = pg_fetch_assoc($r)) {
    $list[] = ['id' => $x['associatenumber'], 'text' => $x['fullname'] . ' - ' . $x['associatenumber'] . ($x['filterstatus'] !== 'Active' ? ' (' . $x['filterstatus'] . ')' : '')];
}
if ($list) $groups[] = ['text' => 'Associates', 'children' => $list];

// Students
$r = pg_query_params($con, "SELECT student_id, studentname, filterstatus FROM rssimyprofile_student
    WHERE studentname ILIKE $1 OR student_id::text ILIKE $1 OR contact::text ILIKE $1
    ORDER BY (filterstatus = 'Active') DESC, studentname LIMIT 10", [$like]);
$list = [];
if ($r) while ($x = pg_fetch_assoc($r)) {
    $list[] = ['id' => $x['student_id'], 'text' => $x['studentname'] . ' - ' . $x['student_id'] . ($x['filterstatus'] !== 'Active' ? ' (' . $x['filterstatus'] . ')' : '')];
}
if ($list) $groups[] = ['text' => 'Students', 'children' => $list];

// Non-registered candidates from earlier certificates (latest details per person)
$r = @pg_query_params($con, "SELECT DISTINCT ON (lower(trim(awarded_to_name)), COALESCE(out_phone::text, ''))
        awarded_to_name, out_email, out_phone::text AS out_phone, out_scode::text AS out_scode, issuedon
    FROM certificate
    WHERE (awarded_to_id = 'NA' OR out_flag::text IN ('1', 't', 'true'))
      AND COALESCE(trim(awarded_to_name), '') <> ''
      AND (awarded_to_name ILIKE $1 OR out_phone::text ILIKE $1 OR out_email ILIKE $1)
    ORDER BY lower(trim(awarded_to_name)), COALESCE(out_phone::text, ''), issuedon DESC
    LIMIT 10", [$like]);
$list = [];
if ($r) while ($x = pg_fetch_assoc($r)) {
    $key = trim((string)$x['out_phone']) !== '' ? trim($x['out_phone']) : trim($x['awarded_to_name']);
    $list[] = [
        'id'    => 'NR:' . $key,
        'text'  => trim($x['awarded_to_name']) . ($x['out_phone'] ? ' - ' . $x['out_phone'] : '') . ' (non-registered)',
        'nr'    => true,
        'name'  => trim($x['awarded_to_name']),
        'email' => (string)$x['out_email'],
        'phone' => (string)$x['out_phone'],
        'scode' => (string)$x['out_scode'],
    ];
}
if ($list) $groups[] = ['text' => 'Non-registered candidates', 'children' => $list];

echo json_encode(['results' => $groups]);
