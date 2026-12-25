<?php
/**
 * News from RSSI for signed-in applicants (tap/home.php): the same published posts as the portal and the website.
 * Applicants can read posts and comments and react to posts. Commenting stays with staff and website visitors.
 * Reactions are stored under the application number, as before.
 *
 *   GET  ?action=feed&offset=0&limit=5  |  ?action=comments&event_id=  |  ?action=reactors&event_id=
 *   POST action=react, event_id, reaction (like|clap|love|celebrate, or empty to remove)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_tap.php");
require_once __DIR__ . "/../post_feed_core.php";

header('Content-Type: application/json; charset=utf-8');
if (!isLoggedIn("tid") || empty($application_number)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again.']);
    exit;
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $isPost ? $_POST : $_GET;
$action = (string)($in['action'] ?? 'feed');
$allowed = $isPost ? ['react'] : ['feed', 'comments', 'reactors'];
if (!in_array($action, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Not available.']);
    exit;
}
if ($action === 'feed') $in['filter'] = 'all';

[$answer, $code] = pf_handle(
    ['con' => $con, 'me' => (string)$application_number, 'admin' => false, 'public' => true],
    $action,
    $in,
    $isPost
);
http_response_code($code);
echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
