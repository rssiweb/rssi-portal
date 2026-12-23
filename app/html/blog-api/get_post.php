<?php
/** One post for the editor. Only for its author and for admins. */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$id = own_post((int)($_GET['id'] ?? 0), $user)['id'];
$post = row(
    'SELECT bp.id, bp.title, bp.slug, bp.excerpt, bp.content, bp.featured_image, bp.design, bp.category, to_json(bp.tags) AS tags,
            bp.status, bp.published_at, bp.updated_at, bp.author_id, bp.is_rejected, bp.rejection_reason, bu.name AS author_name
     FROM blog_posts bp LEFT JOIN blog_users bu ON bu.id = bp.author_id WHERE bp.id = $1',
    [$id]
);
$post['tags'] = json_decode($post['tags'] ?? '[]', true) ?: [];
$post['is_rejected'] = yes($post['is_rejected']);
$post['content'] = html_out($post['content']);
$post['featured_image'] = image_url($post['featured_image'], 1600);
$post['is_mine'] = $post['author_id'] === $user['id'];
ok(['post' => $post]);
