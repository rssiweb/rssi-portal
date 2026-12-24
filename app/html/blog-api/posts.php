<?php
/**
 * Posts for the public website (announcements, academic calendar, home page). Anyone can read published posts;
 * signing in with Google (the blog login, Authorization: Bearer <token>) lets people react and comment.
 * Shares ../post_feed_core.php with the portal, so one conversation shows on the website and in the portal.
 * Visitors are stored as "g:<blog_users.id>".
 *
 *   GET  ?action=feed&filter=all|events|updates&offset=0&limit=5    -> {posts, pinned, more}
 *   GET  ?action=post&id=<post>                                     -> {post}
 *   GET  ?action=event_posts&event=<internal event id>              -> {posts}   (academic calendar)
 *   GET  ?action=comments&event_id=   |  ?action=reactors&event_id=
 *   POST {action: react|comment|delete_comment|like_comment, ...}   (JSON body, signed in)
 */
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/../post_feed_core.php';
global $con;

$user = current_user();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$in = $isPost ? input() : $_GET;

[$answer, $code] = pf_handle(
    ['con' => $con, 'me' => $user ? 'g:' . $user['id'] : '', 'admin' => $user ? !empty($user['is_admin']) : false, 'public' => true],
    (string)($in['action'] ?? 'feed'),
    $in,
    $isPost
);
http_response_code($code);
echo json_encode($answer + ($user ? ['me' => ['name' => $user['name'], 'photo' => image_url($user['profile_picture'], 100)]] : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
