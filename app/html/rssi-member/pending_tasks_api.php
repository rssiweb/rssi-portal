<?php
/**
 * Header bell API.
 *   GET  ?action=summary  -> {total, new}               (badge; polled)
 *   GET  ?action=list     -> {total, new, groups}       (opening the bell)
 *   POST action=seen      -> marks everything up to now as seen (badge goes away)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isLoggedIn("aid") || empty($associatenumber)) {
    http_response_code(401);
    echo json_encode(['success' => false]);
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') {
    http_response_code(400);
    echo json_encode(['success' => false]);
    exit;
}

require_once __DIR__ . '/pending_tasks.php';
$action = $_POST['action'] ?? $_GET['action'] ?? 'summary';

if ($action === 'seen' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    echo json_encode(['success' => (bool)pt_mark_opened()]);
    exit;
}
if ($action === 'list') {
    $d = pt_collect(true);
    echo json_encode(['success' => true, 'total' => $d['total'], 'new' => $d['new'], 'groups' => array_values($d['groups'])]);
    exit;
}
$d = pt_collect(false);
echo json_encode(['success' => true, 'total' => $d['total'], 'new' => $d['new']]);
