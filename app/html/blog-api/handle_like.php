<?php
/** Adds or removes the person's like and returns the new count. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$data = input();
$id = (int)($data['post_id'] ?? 0);
if (!row('SELECT 1 FROM blog_posts bp WHERE bp.id = $1 AND ' . IS_LIVE, [$id])) {
    fail('This post is not published.', 404);
}
$like = !empty($data['like']);
q('DELETE FROM blog_likes WHERE post_id = $1 AND user_id = $2', [$id, $user['id']]);
if ($like) {
    q('INSERT INTO blog_likes (post_id, user_id) VALUES ($1, $2)', [$id, $user['id']]);
}
ok(['mine' => $like, 'count' => (int)row('SELECT COUNT(*) AS n FROM blog_likes WHERE post_id = $1', [$id])['n']]);
