<?php
/** Everything in the admin panel. GET ?view=posts|comments|people|categories, or POST {"action": ...}. */
require_once __DIR__ . '/_lib.php';

$admin = need_admin();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $search = '%' . addcslashes(text($_GET['search'] ?? '', 100), '%_\\') . '%';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $size = 20;
    $skip = ($page - 1) * $size;

    switch ($_GET['view'] ?? 'posts') {
        case 'posts':
            $status = $_GET['status'] ?? '';
            $status = in_array($status, ['draft', 'pending', 'published'], true) ? $status : '';
            $where = "($1 = '' OR bp.status = $1) AND CONCAT_WS(' ', bp.title, bu.name, bu.email) ILIKE $2";
            $posts = rows(
                "SELECT bp.id, bp.title, bp.slug, bp.featured_image, " . CATEGORY_NAME . " AS category_name, bp.status, bp.views, bp.created_at, bp.updated_at,
                        bp.published_at, bp.is_featured, bp.is_success_story, bp.is_rejected, bp.rejection_reason, bu.name AS author_name, bu.email AS author_email,
                        (bp.published_at > NOW()) AS is_scheduled
                 FROM blog_posts bp LEFT JOIN blog_users bu ON bu.id = bp.author_id LEFT JOIN blog_categories bc ON bc.slug = bp.category
                 WHERE $where ORDER BY (bp.status = 'pending') DESC, COALESCE(bp.updated_at, bp.created_at) DESC LIMIT $size OFFSET $skip",
                [$status, $search]
            );
            foreach ($posts as &$p) {
                $p['featured_image'] = image_url($p['featured_image'], 300);
                $p['views'] = (int)$p['views'];
                foreach (['is_featured', 'is_success_story', 'is_rejected', 'is_scheduled'] as $b) {
                    $p[$b] = yes($p[$b]);
                }
            }
            unset($p);
            ok([
                'posts' => $posts,
                'total' => (int)row("SELECT COUNT(*) AS n FROM blog_posts bp LEFT JOIN blog_users bu ON bu.id = bp.author_id WHERE $where", [$status, $search])['n'],
                'size' => $size,
                'counts' => array_map('intval', row(
                    "SELECT COUNT(*) FILTER (WHERE status = 'pending') AS pending, COUNT(*) FILTER (WHERE status = 'published') AS published,
                            COUNT(*) FILTER (WHERE status = 'draft') AS draft, COALESCE(SUM(views), 0) AS views FROM blog_posts"
                )),
            ]);

        case 'comments':
            $comments = rows(
                "SELECT c.id, c.content, c.status, c.created_at, c.parent_id, u.name AS user_name, u.email AS user_email, u.profile_picture AS user_photo, bp.title, bp.slug
                 FROM blog_comments c LEFT JOIN blog_users u ON u.id = c.user_id LEFT JOIN blog_posts bp ON bp.id = c.post_id
                 WHERE CONCAT_WS(' ', c.content, u.name, bp.title) ILIKE $1 ORDER BY c.created_at DESC LIMIT $size OFFSET $skip",
                [$search]
            );
            foreach ($comments as &$c) {
                $c['content'] = htmlspecialchars_decode($c['content'], ENT_QUOTES);
                $c['user_photo'] = image_url($c['user_photo'], 100);
            }
            unset($c);
            ok(['comments' => $comments, 'size' => $size, 'total' => (int)row(
                "SELECT COUNT(*) AS n FROM blog_comments c LEFT JOIN blog_users u ON u.id = c.user_id LEFT JOIN blog_posts bp ON bp.id = c.post_id
                 WHERE CONCAT_WS(' ', c.content, u.name, bp.title) ILIKE $1",
                [$search]
            )['n']]);

        case 'people':
            $people = rows(
                "SELECT u.id, u.name, u.email, u.profile_picture, u.is_admin, u.created_at, u.last_login,
                        (SELECT COUNT(*) FROM blog_posts bp WHERE bp.author_id = u.id AND bp.status = 'published') AS posts
                 FROM blog_users u WHERE CONCAT_WS(' ', u.name, u.email) ILIKE $1
                 ORDER BY u.is_admin DESC NULLS LAST, u.last_login DESC NULLS LAST LIMIT $size OFFSET $skip",
                [$search]
            );
            foreach ($people as &$u) {
                $u = user_out($u) + ['last_login' => $u['last_login'], 'posts' => (int)$u['posts'], 'is_me' => $u['id'] === $admin['id']];
            }
            unset($u);
            ok(['people' => $people, 'size' => $size, 'total' => (int)row("SELECT COUNT(*) AS n FROM blog_users u WHERE CONCAT_WS(' ', u.name, u.email) ILIKE $1", [$search])['n']]);

        case 'categories':
            ok(['categories' => rows(
                'SELECT c.id, c.name, c.slug, c.description, (SELECT COUNT(*)::int FROM blog_posts bp WHERE bp.category IN (c.slug, c.name)) AS posts
                 FROM blog_categories c ORDER BY c.name'
            )]);
    }
    fail('Unknown view.', 404);
}

$data = input();
$id = (int)($data['id'] ?? 0);
$post = fn() => row('SELECT id, title, status, rejection_reason FROM blog_posts WHERE id = $1', [$id]) ?? fail('This post no longer exists.', 404);

switch ($data['action'] ?? '') {
    case 'publish':
        $post();
        $when = strtotime(text($data['publish_date'] ?? '', 40));
        q(
            "UPDATE blog_posts SET status = 'published', published_at = $2, published_by = $3, is_rejected = false, updated_at = NOW() WHERE id = $1",
            [$id, date('Y-m-d H:i:s', $when ?: time()), $admin['id']]
        );
        ok(['message' => $when && $when > time() ? 'Scheduled for ' . date('j F Y, g:i a', $when) . '.' : 'Published.']);

    case 'unpublish':
        $post();
        q("UPDATE blog_posts SET status = 'draft', published_at = NULL, published_by = NULL, updated_at = NOW() WHERE id = $1", [$id]);
        ok(['message' => 'Taken off the blog. The author can still edit it.']);

    case 'reject':
        $reason = text($data['reason'] ?? '', 1000);
        if ($reason === '') {
            fail('Please tell the author what to change.');
        }
        $note = '=== Rejected on ' . date('Y-m-d H:i:s') . " by {$admin['name']} ===\nReason: $reason\n\n";
        q(
            "UPDATE blog_posts SET status = 'draft', is_rejected = true, rejection_reason = $2, published_at = NULL, published_by = NULL, updated_at = NOW() WHERE id = $1",
            [$id, trim(($post()['rejection_reason'] ?? '') . "\n\n" . $note)]
        );
        ok(['message' => 'Sent back to the author with your note.']);

    case 'flag':
        $flag = $data['flag'] ?? '';
        if (!in_array($flag, ['is_featured', 'is_success_story'], true)) {
            fail('Unknown option.');
        }
        $post();
        $on = !empty($data['value']);
        q("UPDATE blog_posts SET $flag = $2 WHERE id = $1", [$id, $on ? 't' : 'f']);
        $place = $flag === 'is_featured' ? 'Featured posts' : 'Stories of Change';
        ok(['message' => $on ? "Added to $place." : "Removed from $place."]);

    case 'comment':
        $status = empty($data['show']) ? 'pending' : 'approved';
        q('UPDATE blog_comments SET status = $2 WHERE id = $1', [$id, $status]);
        ok(['message' => $status === 'approved' ? 'The comment is visible.' : 'The comment is hidden.']);

    case 'make_admin':
        if ((string)$id === (string)$admin['id']) {
            fail('You cannot change your own admin access. Ask another admin.');
        }
        q('UPDATE blog_users SET is_admin = $2 WHERE id = $1', [$id, empty($data['value']) ? 'f' : 't']);
        ok(['message' => empty($data['value']) ? 'Admin access removed.' : 'This person is now an admin.']);

    case 'save_category':
        $name = text($data['name'] ?? '', 60);
        if ($name === '') {
            fail('Please write a name.');
        }
        if (row('SELECT 1 FROM blog_categories WHERE LOWER(name) = LOWER($1) AND id <> $2', [$name, $id])) {
            fail('There is already a category with this name.');
        }
        if ($id) {
            q('UPDATE blog_categories SET name = $2 WHERE id = $1', [$id, $name]); // the address stays, so posts keep their category
        } else {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'category-' . time();
            if (row('SELECT 1 FROM blog_categories WHERE slug = $1', [$slug])) {
                $slug .= '-' . time();
            }
            q('INSERT INTO blog_categories (name, slug) VALUES ($1, $2)', [$name, $slug]);
        }
        ok(['message' => 'Category saved.']);

    case 'delete_category':
        if (row('SELECT 1 FROM blog_posts bp JOIN blog_categories c ON bp.category IN (c.slug, c.name) WHERE c.id = $1', [$id])) {
            fail('Some posts use this category. Move them first.', 409);
        }
        q('DELETE FROM blog_categories WHERE id = $1', [$id]);
        ok(['message' => 'Category deleted.']);
}
fail('Unknown action.', 404);
