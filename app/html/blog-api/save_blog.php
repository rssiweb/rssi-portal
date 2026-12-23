<?php
/**
 * Saves a new post or changes an existing one.
 * status: draft (private), pending (sent to an admin) or published (admins only).
 * autosave: true saves quietly, and only while the post is still a draft.
 */
require_once __DIR__ . '/_lib.php';

$user = need_user();
$data = input();
$id = (int)($data['id'] ?? 0);
$old = $id ? own_post($id, $user) : null;

$status = $data['status'] ?? 'draft';
if (!in_array($status, ['draft', 'pending', 'published'], true)) {
    fail('Unknown status.');
}
if ($status === 'published' && !$user['is_admin']) {
    fail('Only an admin can publish. Please send the post for review.', 403);
}
if (!empty($data['autosave']) && ($status !== 'draft' || ($old && $old['status'] !== 'draft'))) {
    fail('Only drafts are saved automatically.', 409);
}

$title = text($data['title'] ?? '', 200);
$content = html_for_db(is_string($data['content'] ?? null) ? $data['content'] : '');
$category = text($data['category'] ?? '', 100);
$excerpt = text($data['excerpt'] ?? '', 300);
$cover = image_for_db($data['featured_image'] ?? '');
$design = in_array($data['design'] ?? '', DESIGNS, true) ? $data['design'] : 'classic';

$tags = [];
foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $t) {
    $t = mb_strtolower(ltrim(text($t, 40), '#'));
    if ($t !== '' && !in_array($t, $tags, true)) {
        $tags[] = $t;
    }
}
$tags = array_slice($tags, 0, 10);

if ($title === '') {
    fail('Please add a title.', 422, ['field' => 'title']);
}
if ($category !== '' && !row('SELECT 1 FROM blog_categories WHERE slug = $1 OR name = $1', [$category])) {
    fail('Please choose a category from the list.', 422, ['field' => 'category']);
}
if ($status !== 'draft') {
    if (word_count($content) < 20) {
        fail('Please write a little more before you send this post.', 422, ['field' => 'content']);
    }
    if ($category === '') {
        fail('Please choose a category.', 422, ['field' => 'category']);
    }
}

$wanted = text($data['slug'] ?? '', 120);
$keep = $old && ($wanted === '' || $wanted === $old['slug']);
$slug = $keep ? $old['slug'] : free_slug($wanted ?: $title, $id);

// Keep the first publishing date when a published post is edited, unless the admin picks another.
$publishAt = null;
if ($status === 'published') {
    $picked = strtotime(text($data['publish_date'] ?? '', 40));
    $publishAt = $picked ? date('Y-m-d H:i:s', $picked) : ($old['published_at'] ?? null) ?? date('Y-m-d H:i:s');
}

$values = [$title, $slug, $excerpt ?: null, $content, $cover, $category, pg_list($tags), minutes($content), $status, $design, $publishAt,
    $status === 'published' ? $user['id'] : null];

$id = together(function () use ($old, $id, $values, $user, $tags, $status) {
    if ($old) {
        q(
            'UPDATE blog_posts SET title = $1, slug = $2, excerpt = $3, content = $4, featured_image = $5, category = $6, tags = $7, reading_time = $8,
                    status = $9, design = $10, published_at = $11, published_by = $12, updated_at = NOW()'
                . ($status === 'draft' ? '' : ', is_rejected = false') . ' WHERE id = $13',
            [...$values, $id]
        );
    } else {
        $id = (int)row(
            'INSERT INTO blog_posts (title, slug, excerpt, content, featured_image, category, tags, reading_time, status, design, published_at, published_by,
                                     author_id, views, created_at, updated_at)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, 0, NOW(), NOW()) RETURNING id',
            [...$values, $user['id']]
        )['id'];
    }
    q('DELETE FROM blog_post_tags WHERE post_id = $1', [$id]);
    foreach ($tags as $t) {
        $tagSlug = str_replace(' ', '-', $t);
        $tag = row('SELECT id FROM blog_tags WHERE slug = $1 OR name = $2 LIMIT 1', [$tagSlug, $t])
            ?? row('INSERT INTO blog_tags (name, slug) VALUES ($1, $2) RETURNING id', [$t, $tagSlug]);
        if (!row('SELECT 1 FROM blog_post_tags WHERE post_id = $1 AND tag_id = $2', [$id, $tag['id']])) {
            q('INSERT INTO blog_post_tags (post_id, tag_id) VALUES ($1, $2)', [$id, $tag['id']]);
        }
    }
    return $id;
});

ok([
    'message' => ['draft' => 'Draft saved.', 'pending' => 'Sent for review. An admin will check it soon.', 'published' => 'Published.'][$status],
    'post_id' => $id,
    'slug' => $slug,
    'status' => $status,
]);
