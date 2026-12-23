<?php
/** Authors can delete their own drafts. Admins can delete any post. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$post = own_post((int)(input()['post_id'] ?? 0), $user);
if ($post['status'] !== 'draft' && !$user['is_admin']) {
    fail('Only drafts can be deleted. Please ask an admin.', 403);
}
remove_post((int)$post['id']);
ok(['message' => 'Post deleted.']);
