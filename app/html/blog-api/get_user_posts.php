<?php
/** All posts of the logged-in person, for "My posts". */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$posts = rows(
    "SELECT bp.id, bp.title, bp.slug, bp.featured_image, " . CATEGORY_NAME . " AS category_name, bp.status, bp.views,
            bp.created_at, bp.updated_at, bp.published_at, bp.rejection_reason, bp.is_rejected,
            (SELECT COUNT(*) FROM blog_likes l WHERE l.post_id = bp.id) AS like_count,
            (SELECT COUNT(*) FROM blog_comments c WHERE c.post_id = bp.id AND c.status = 'approved') AS comment_count
     FROM blog_posts bp LEFT JOIN blog_categories bc ON bc.slug = bp.category
     WHERE bp.author_id = $1 ORDER BY bp.updated_at DESC NULLS LAST, bp.id DESC",
    [$user['id']]
);
foreach ($posts as &$p) {
    $p['featured_image'] = image_url($p['featured_image'], 300);
    $p['is_rejected'] = yes($p['is_rejected']);
    foreach (['views', 'like_count', 'comment_count'] as $n) {
        $p[$n] = (int)$p[$n];
    }
}
unset($p);
ok(['posts' => $posts]);
