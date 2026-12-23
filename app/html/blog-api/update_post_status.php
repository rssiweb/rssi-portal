<?php
/** Lets an author take back a post that is waiting for review. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$post = own_post((int)(input()['post_id'] ?? 0), $user);
if ($post['status'] !== 'pending') {
    fail('Only a post that is waiting for review can be taken back.', 409);
}
q("UPDATE blog_posts SET status = 'draft', updated_at = NOW() WHERE id = $1", [$post['id']]);
ok(['message' => 'The post is a draft again.']);
