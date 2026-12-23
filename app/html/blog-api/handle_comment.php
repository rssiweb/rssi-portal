<?php
/** Adds a comment or a reply, or deletes one: {"delete": id}. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$data = input();

if ($delete = (int)($data['delete'] ?? 0)) {
    $c = row('SELECT user_id FROM blog_comments WHERE id = $1', [$delete]);
    if (!$c || ($c['user_id'] !== $user['id'] && !$user['is_admin'])) {
        fail('You cannot delete this comment.', 403);
    }
    remove_comment($delete);
    ok(['message' => 'Comment deleted.']);
}

$postId = (int)($data['post_id'] ?? 0);
$content = text($data['content'] ?? '', 2000);
if ($content === '') {
    fail('Please write a comment first.');
}
if (!row('SELECT 1 FROM blog_posts bp WHERE bp.id = $1 AND ' . IS_LIVE, [$postId])) {
    fail('This post is not published.', 404);
}
if ((int)row("SELECT COUNT(*) AS n FROM blog_comments WHERE user_id = $1 AND created_at > NOW() - INTERVAL '1 minute'", [$user['id']])['n'] >= 5) {
    fail('That is a lot of comments at once. Please wait a minute.', 429);
}

// A reply to a reply joins the same conversation.
$parent = null;
if ($wanted = (int)($data['parent_id'] ?? 0)) {
    $c = row('SELECT id, parent_id FROM blog_comments WHERE id = $1 AND post_id = $2', [$wanted, $postId]);
    if (!$c) {
        fail('The comment you are answering was deleted.', 404);
    }
    $parent = $c['parent_id'] ?: $c['id'];
}
$new = row(
    "INSERT INTO blog_comments (post_id, parent_id, user_id, content, status) VALUES ($1, $2, $3, $4, 'approved') RETURNING id, parent_id, created_at",
    [$postId, $parent, $user['id'], htmlspecialchars($content, ENT_QUOTES, 'UTF-8')]
);
ok(['comment' => $new + [
    'user_id' => $user['id'], 'user_name' => $user['name'], 'user_photo' => image_url($user['profile_picture'], 100),
    'content' => $content, 'can_delete' => true, 'replies' => [],
]]);
