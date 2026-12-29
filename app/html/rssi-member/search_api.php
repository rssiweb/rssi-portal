<?php
require_once __DIR__ . "/../../bootstrap.php";

// Suggestions for the header search bar (util/portal_search.php): best pages, then a few records.
header('Content-Type: application/json');
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . "/../../util/portal_search.php";

$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
if (mb_strlen($q) < 2) { echo json_encode(['ok' => true, 'pages' => [], 'records' => []]); exit; }
$pages = array_map(fn($r) => ['title' => $r['title'], 'title_html' => $r['title_html'], 'section' => $r['section'], 'url' => $r['url'],
                              'from' => $r['direct'] ? null : $r['home_title']], ps_search($q, 6));
$records = [];
foreach (ps_records($con, $q, 3) as $g) {
    foreach ($g['rows'] as [$id, $name, $sub, $st, $url]) $records[] = ['kind' => rtrim($g['label'], 's'), 'icon' => $g['icon'], 'id' => $id, 'name' => $name, 'sub' => $sub, 'url' => $url];
}
// Resource Hub documents come first among the records: they are what people usually mean by a long title
$docs = array_map(fn($d) => ['kind' => 'Document', 'icon' => 'bi-file-earmark-text', 'id' => $d['cat'], 'name' => $d['name'], 'sub' => $d['desc'], 'url' => $d['hub']], ps_documents($con, $q, 3));
echo json_encode(['ok' => true, 'pages' => $pages, 'records' => array_slice(array_merge($docs, $records), 0, 5)]);
