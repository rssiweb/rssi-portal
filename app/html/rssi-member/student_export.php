<?php
/**
 * Student export (CSV) from student.php. The user picks the fields in the export window; only the fields their
 * role may export are used (student_export_fields / student_export_field_roles, managed on student_export_settings.php),
 * and fields marked "masked" for the role keep only their last 4 characters.
 * Access: this page is controlled in the Access Panel (Admin and Offline Manager to start).
 * POST: same filters as student.php (get_module, get_id, get_category, get_class, get_stid, search_by_id_only, get_location) + fields[]
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . '/student_export_util.php';

$stop = function (string $msg, int $code = 403) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Student export</title><div style="font-family:Arial,sans-serif;max-width:560px;margin:60px auto;padding:20px 24px;border:1px solid #f1c0c0;background:#fff6f6;border-radius:10px;color:#842029">'
        . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '<div style="margin-top:12px"><a href="student.php">Back to students</a></div></div>';
    exit;
};
if (!isLoggedIn("aid")) $stop('Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $stop('Please start the export from the Students page.', 400);
if (!MenuConfig::canAccessPage('student_export.php') || $filterstatus !== 'Active') $stop("You don't have access to export student data.");

// ---- fields: what was ticked AND what this role may export ----
$allowed = sef_allowed($con, (string)$role);
if (!$allowed) $stop('No export fields are set up for your role. Please contact the Admin.');
$columns = array_flip(sef_student_columns($con));
$picked = array_values(array_filter((array)($_POST['fields'] ?? []), fn($k) => isset($allowed[$k])));
$picked = array_values(array_filter($picked, fn($k) => $allowed[$k]['source'] === 'computed' || isset($columns[$k])));
if (!$picked) $stop('Please select at least one field to export.', 422);

// ---- the same filters as student.php ----
$module   = trim((string)($_POST['get_module'] ?? ''));
$status   = trim((string)($_POST['get_id'] ?? ''));
$category = trim((string)($_POST['get_category'] ?? ''));
$classes  = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['get_class'] ?? ''))), 'strlen'));
$stid     = trim((string)($_POST['get_stid'] ?? ''));
$byId     = ($_POST['search_by_id_only'] ?? '0') === '1';
$location = trim((string)($_POST['get_location'] ?? ''));

$where = [];
$params = [];
$add = function (string $sql, $value) use (&$where, &$params) {
    $params[] = $value;
    $where[] = str_replace('?', '$' . count($params), $sql);
};
if ($byId) {
    if ($stid === '') $stop('Please search for a student first.', 422);
    $add('student_id = ?', $stid);
} else {
    if ($module === '' || $status === '') $stop('Please search for students first.', 422);
    $add('filterstatus = ?', $status);
    $add('module = ?', $module);
    if ($category !== '') $add('category = ?', $category);
    if ($classes) $add('class = ANY(?::text[])', '{' . implode(',', array_map(fn($c) => '"' . str_replace(['\\', '"'], '', $c) . '"', $classes)) . '}');
}
if ($location !== '') $add('preferredbranch::text = ?', $location);

$res = pg_query_params($con, "SELECT * FROM rssimyprofile_student WHERE " . implode(' AND ', $where) . " ORDER BY category ASC, class ASC, studentname ASC", $params);
if (!$res) $stop('The export could not be created. Please try again.', 500);
$rows = pg_fetch_all($res) ?: [];
if (!$rows) $stop('No students match the current search.', 404);

// ---- data for calculated fields (only what is needed) ----
$locationNames = [];
if (in_array('location_name', $picked, true)) {
    $lr = @pg_query($con, "SELECT id, name FROM office_locations");
    if ($lr) while ($l = pg_fetch_assoc($lr)) $locationNames[(string)$l['id']] = $l['name'];
}
$forms = [];
if (array_intersect(['form_1a', 'form_1b'], $picked)) {
    $ids = '{' . implode(',', array_map(fn($r) => '"' . str_replace(['\\', '"'], '', $r['student_id']) . '"', $rows)) . '}';
    $fr = @pg_query_params($con, "SELECT DISTINCT student_id, document_type FROM student_applications
        WHERE status = 'submitted' AND document_type IN ('Form 1A', 'Form 1B') AND student_id::text = ANY($1::text[])", [$ids]);
    if ($fr) while ($f = pg_fetch_assoc($fr)) $forms[$f['student_id']][$f['document_type']] = true;
}

$value = function (array $r, string $key) use ($locationNames, $forms) {
    switch ($key) {
        case 'age':
            return !empty($r['dateofbirth']) && strtotime($r['dateofbirth']) ? (new DateTime($r['dateofbirth']))->diff(new DateTime())->y : '';
        case 'location_name':
            $b = (string)($r['preferredbranch'] ?? '');
            return $b !== '' && isset($locationNames[$b]) ? $locationNames[$b] : $b;
        case 'aadhaar_doc':
            return !empty($r['upload_aadhar_card']) ? 'Yes' : 'No';
        case 'caste_doc':
            return !empty($r['caste_document']) ? 'Yes' : 'No';
        case 'form_1a':
            return isset($forms[$r['student_id']]['Form 1A']) ? 'Yes' : 'No';
        case 'form_1b':
            if (($r['category'] ?? '') === 'LG1' || !empty($r['nameoftheschool'])) return '';
            return isset($forms[$r['student_id']]['Form 1B']) ? 'Yes' : 'No';
    }
    return $r[$key] ?? '';
};
// Spreadsheet apps run cells starting with = + - @ as formulas: neutralise them
$safe = function ($v) {
    $v = (string)$v;
    return ($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) ? "'" . $v : $v;
};

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=student_export_' . date('Y-m-d_His') . '.csv');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // UTF-8 marker so Excel shows Hindi names correctly
fputcsv($out, array_map(fn($k) => $allowed[$k]['label'], $picked));
foreach ($rows as $r) {
    $line = [];
    foreach ($picked as $k) {
        $v = $value($r, $k);
        if ($allowed[$k]['masked']) $v = sef_mask($v);
        $line[] = $safe($v);
    }
    fputcsv($out, $line);
}
fclose($out);
exit;
