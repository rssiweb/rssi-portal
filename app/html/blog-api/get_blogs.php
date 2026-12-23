<?php
/** Public list of published posts. The website home page uses this too: limit, offset, is_featured, is_success_story. */
require_once __DIR__ . '/_lib.php';

$limit = max(1, min(50, (int)($_GET['limit'] ?? 9)));
$offset = max(0, (int)($_GET['offset'] ?? 0));

$where = IS_LIVE;
$params = [];
$add = function (string $sql, $value) use (&$where, &$params) {
    $params[] = $value;
    $where .= ' AND ' . str_replace('?', '$' . count($params), $sql);
};
if ($category = text($_GET['category'] ?? '', 100)) {
    $add('bp.category = ?', $category);
}
if ($tag = text($_GET['tag'] ?? '', 100)) {
    $add('EXISTS (SELECT 1 FROM unnest(bp.tags) t WHERE LOWER(t) = LOWER(?))', $tag);
}
if ($author = text($_GET['author'] ?? '', 60)) {
    $add('bp.author_id::text = ?', $author);
}
if ($search = text($_GET['search'] ?? '', 100)) {
    $add("CONCAT_WS(' ', bp.title, bp.excerpt, array_to_string(bp.tags, ' '), regexp_replace(bp.content, '<[^>]+>', ' ', 'g')) ILIKE ?", '%' . addcslashes($search, '%_\\') . '%');
}
foreach (['is_featured', 'is_success_story'] as $flag) {
    if (filter_var($_GET[$flag] ?? '', FILTER_VALIDATE_BOOLEAN)) {
        $where .= " AND bp.$flag IS TRUE";
    }
}

$total = (int)row("SELECT COUNT(*) AS n FROM blog_posts bp WHERE $where", $params)['n'];

$posts = rows(
    "SELECT bp.id, bp.title, bp.slug, bp.excerpt, LEFT(bp.content, 4000) AS content, bp.featured_image, bp.category,
            " . CATEGORY_NAME . " AS category_name, to_json(bp.tags) AS tags, bp.is_featured, bp.author_id,
            bu.name AS author_name, bu.profile_picture AS author_photo, bp.views, bp.reading_time, bp.created_at, bp.published_at,
            (SELECT COUNT(*) FROM blog_likes l WHERE l.post_id = bp.id) AS like_count,
            (SELECT COUNT(*) FROM blog_comments c WHERE c.post_id = bp.id AND c.status = 'approved') AS comment_count
     FROM blog_posts bp
     LEFT JOIN blog_users bu ON bu.id = bp.author_id
     LEFT JOIN blog_categories bc ON bc.slug = bp.category
     WHERE $where
     ORDER BY COALESCE(bp.published_at, bp.created_at) DESC, bp.id DESC
     LIMIT $limit OFFSET $offset",
    $params
);
foreach ($posts as &$p) {
    foreach (['id', 'views', 'like_count', 'comment_count'] as $n) {
        $p[$n] = (int)$p[$n];
    }
    $p['reading_time'] = max(1, (int)$p['reading_time']);
    $p['tags'] = json_decode($p['tags'] ?? '[]', true) ?: [];
    $p['is_featured'] = yes($p['is_featured']);
    $p['excerpt'] = $p['excerpt'] ?: shorten(plain($p['content']), 160);
    $p['featured_image'] = image_url($p['featured_image']);
    $p['author_photo'] = image_url($p['author_photo'], 100);
    $p['created_at_formatted'] = date('F j, Y', strtotime($p['published_at'] ?: $p['created_at']));
    unset($p['content']);
}
unset($p);

$answer = ['posts' => $posts, 'total' => $total, 'has_more' => $offset + $limit < $total];
if ($offset === 0) {
    if ($author !== '') {
        $about = author_out($author);
        $answer['author'] = $about && $about['posts'] ? $about : null;
    }
    $answer['categories'] = rows(
        "SELECT bp.category AS slug, " . CATEGORY_NAME . " AS name, COUNT(*)::int AS post_count
         FROM blog_posts bp LEFT JOIN blog_categories bc ON bc.slug = bp.category
         WHERE " . IS_LIVE . " AND COALESCE(bp.category, '') <> '' GROUP BY 1, 2 ORDER BY 3 DESC, 2"
    );
    $answer['tags'] = rows(
        "SELECT LOWER(t) AS name, COUNT(*)::int AS post_count FROM blog_posts bp, unnest(bp.tags) t
         WHERE " . IS_LIVE . " GROUP BY 1 ORDER BY 2 DESC, 1 LIMIT 15"
    );
}
ok($answer);
