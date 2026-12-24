<?php
/**
 * Portal home page feed API. The work is done in ../post_feed_core.php, which the public website shares
 * (blog-api/posts.php), so reactions and comments from both places show in one conversation.
 * Needs migrations/home_feed.sql.
 *
 *   GET  ?action=feed&filter=all|events|updates|mine&offset=0   -> {posts, pinned, more}
 *   GET  ?action=comments&event_id=                             -> {comments}
 *   GET  ?action=reactors&event_id=                             -> {people}
 *   POST action=react          event_id, reaction (like|clap|love|celebrate)   toggles your reaction
 *   POST action=comment        event_id, body, parent_id (optional: the comment being replied to; replies stay one level deep)
 *   POST action=delete_comment id                (the writer or an admin)
 *   POST action=like_comment   id, reaction      toggles your reaction on a comment or reply
 *   POST action=pin            event_id, pin=1|0  (admins)
 *
 * Every request must send the header  X-Requested-With: fetch
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../post_feed_core.php";

header('Content-Type: application/json');
header('Cache-Control: no-store');

$out = function (array $d, int $code = 200) {
    http_response_code($code);
    echo json_encode($d);
    exit;
};
if (!isLoggedIn("aid") || empty($associatenumber)) $out(['success' => false, 'message' => 'Please sign in again.'], 401);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') $out(['success' => false], 400);

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
[$answer, $code] = pf_handle(
    ['con' => $con, 'me' => (string)$associatenumber, 'admin' => (($role ?? '') === 'Admin'), 'public' => false, 'can_mine' => true],
    (string)($_POST['action'] ?? $_GET['action'] ?? 'feed'),
    $isPost ? $_POST : $_GET,
    $isPost
);
$out($answer, $code);
