<?php
/** One post with its comments and related posts. Drafts are shown only to their author and to admins. */
require_once __DIR__ . '/_lib.php';

$user = current_user();
$id = (int)($_GET['id'] ?? 0);
$slug = text($_GET['slug'] ?? '', 300);
if (!$id && $slug === '') {
    fail('Which post? The address is not complete.');
}

$post = row(
    "SELECT bp.id, bp.title, bp.slug, bp.excerpt, bp.content, bp.featured_image, bp.design, bp.category, " . CATEGORY_NAME . " AS category_name,
            to_json(bp.tags) AS tags, bp.status, bp.views, bp.created_at, bp.updated_at, bp.published_at, bp.author_id,
            bu.name AS author_name, bu.profile_picture AS author_photo, (" . IS_LIVE . ") AS is_live
     FROM blog_posts bp
     LEFT JOIN blog_users bu ON bu.id = bp.author_id
     LEFT JOIN blog_categories bc ON bc.slug = bp.category
     WHERE " . ($id ? 'bp.id = $1' : 'bp.slug = $1'),
    [$id ?: $slug]
);
$canEdit = $post && $user && ($user['is_admin'] || $post['author_id'] === $user['id']);
if (!$post || (!yes($post['is_live']) && !$canEdit)) {
    fail('We could not find this post. It may have been moved or taken down.', 404);
}

if (yes($post['is_live']) && !$canEdit) {
    q('UPDATE blog_posts SET views = COALESCE(views, 0) + 1 WHERE id = $1', [$post['id']]);
    $post['views']++;
}

$post['is_live'] = yes($post['is_live']);
$post['can_edit'] = $canEdit;
$post['views'] = (int)$post['views'];
$post['tags'] = json_decode($post['tags'] ?? '[]', true) ?: [];
$post['reading_time'] = minutes($post['content']);
$post['show_excerpt'] = (string)$post['excerpt'] !== ''; // a summary made from the text would only repeat it
$post['excerpt'] = $post['excerpt'] ?: shorten(plain($post['content']), 160);
$post['content'] = html_out($post['content']);
$post['featured_image'] = image_url($post['featured_image'], 1600);
$post['author_photo'] = image_url($post['author_photo'], 200);

$likes = row('SELECT COUNT(*)::int AS n, BOOL_OR(user_id::text = $2) AS mine FROM blog_likes WHERE post_id = $1', [$post['id'], $user['id'] ?? '']);

$comments = [];
$replies = [];
foreach (
    rows(
        "SELECT c.id, c.parent_id, c.user_id, c.content, c.created_at, u.name AS user_name, u.profile_picture AS user_photo
         FROM blog_comments c LEFT JOIN blog_users u ON u.id = c.user_id
         WHERE c.post_id = $1 AND c.status = 'approved' ORDER BY c.created_at, c.id",
        [$post['id']]
    ) as $c
) {
    $c['content'] = htmlspecialchars_decode($c['content'], ENT_QUOTES);
    $c['user_photo'] = image_url($c['user_photo'], 100);
    $c['can_delete'] = $user && ($user['is_admin'] || $c['user_id'] === $user['id']);
    $c['parent_id'] ? $replies[$c['parent_id']][] = $c : $comments[$c['id']] = $c + ['replies' => []];
}
foreach ($replies as $parent => $list) {
    if (isset($comments[$parent])) {
        $comments[$parent]['replies'] = $list;
    }
}

/** Three more posts for the end of the page, without the ones that are already there. */
$more = function (array $without, string $sql, array $params) {
    $posts = rows(
        "SELECT bp.id, bp.title, bp.slug, bp.featured_image, bp.reading_time, bp.published_at, " . CATEGORY_NAME . " AS category_name, bu.name AS author_name
         FROM blog_posts bp LEFT JOIN blog_users bu ON bu.id = bp.author_id LEFT JOIN blog_categories bc ON bc.slug = bp.category
         WHERE " . IS_LIVE . " AND bp.id::text <> ALL($1::text[]) $sql bp.published_at DESC NULLS LAST LIMIT 3",
        [pg_list($without), ...$params]
    );
    foreach ($posts as &$p) {
        $p['featured_image'] = image_url($p['featured_image']);
    }
    return $posts;
};
$byAuthor = $more([$post['id']], 'AND bp.author_id::text = $2 ORDER BY', [(string)$post['author_id']]);
$related = $more([$post['id'], ...array_column($byAuthor, 'id')], 'ORDER BY (bp.author_id::text = $3), (bp.category = $2) DESC NULLS LAST,', [$post['category'], (string)$post['author_id']]);

ok([
    'post' => $post,
    'likes' => ['count' => $likes['n'] + 0, 'mine' => yes($likes['mine'])],
    'comments' => array_reverse(array_values($comments)),
    'author' => author_out($post['author_id']),
    'author_posts' => $byAuthor,
    'related_posts' => $related,
]);
