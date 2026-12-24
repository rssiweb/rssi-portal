<?php
/**
 * Home page feed API (posts, reactions, comments, pins). Needs migrations/home_feed.sql.
 *
 *   GET  ?action=feed&filter=all|events|updates|mine&offset=0   -> {posts, pinned, more}
 *   GET  ?action=comments&event_id=                             -> {comments}
 *   GET  ?action=reactors&event_id=                             -> {people}
 *   POST action=react         event_id, reaction (like|clap|love|celebrate)   toggles your reaction
 *   POST action=comment       event_id, body, parent_id (optional: the comment being replied to; replies stay one level deep)
 *   POST action=delete_comment id                (the writer or an admin)
 *   POST action=like_comment   id, reaction (like|clap|love|celebrate)   toggles your reaction on a comment or reply
 *   POST action=pin           event_id, pin=1|0  (admins)
 *
 * Every request must send the header  X-Requested-With: fetch
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include_once(__DIR__ . "/post_media_util.php");

header('Content-Type: application/json');
header('Cache-Control: no-store');

$out = function (array $d, int $code = 200) {
    http_response_code($code);
    echo json_encode($d);
    exit;
};
if (!isLoggedIn("aid") || empty($associatenumber)) $out(['success' => false, 'message' => 'Please sign in again.'], 401);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') $out(['success' => false], 400);

$me = (string)$associatenumber;
$isAdmin = (($role ?? '') === 'Admin');
$action = $_POST['action'] ?? $_GET['action'] ?? 'feed';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
const HF_REACTIONS = ['like', 'clap', 'love', 'celebrate'];
const HF_PAGE = 5;
const HF_PREVIEW_COMMENTS = 2;   // newest comments shown under each post; the rest open with "View all" 

$q = function (string $sql, array $p = []) use ($con) {
    $r = @pg_query_params($con, $sql, $p);   // errors go to the log, not into the JSON
    if (!$r) { error_log('[home_feed_api] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
};
// a post the user may see: published, or their own
$visible = function (int $id) use ($q, $me): ?array {
    $r = $q("SELECT event_id, created_by, review_status FROM events WHERE event_id = $1", [$id]);
    if (!$r) return null;
    return ($r[0]['review_status'] === 'Approved' || $r[0]['created_by'] === $me) ? $r[0] : null;
};
$initials = function (string $name): string {
    $p = preg_split('/\s+/', trim($name)) ?: [];
    $s = mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : '');
    return mb_strtoupper($s);
};
$person = function (?string $name, ?string $photo, ?string $id) use ($initials) {
    $name = trim((string)$name) !== '' ? $name : (string)$id;
    return ['name' => $name, 'photo' => $photo ?: null, 'initials' => $initials($name)];
};
// plain text with links made clickable (comments)
$linkify = function (string $t): string {
    $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $t = preg_replace('~(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener">$1</a>', $t);
    return nl2br($t);
};
// links in post HTML (already cleaned by HTMLPurifier when it was saved)
$purifier = class_exists('HTMLPurifier') ? new HTMLPurifier(HTMLPurifier_Config::createDefault()) : null;
$linkHtml = function (string $html) use ($purifier): string {
    // cleaned again on the way out, so posts saved before cleaning existed are safe too
    $html = $purifier ? $purifier->purify($html) : nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    if (stripos($html, '<a ') !== false) return $html;   // the editor added links already
    return preg_replace('~(?<!["\'=])(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener">$1</a>', $html);
};

$commentOut = function (array $c) use ($person, $linkify, $isAdmin, $me) {
    return [
        'id' => (int)$c['id'],
        'author' => $person($c['fullname'] ?? null, $c['photo'] ?? null, $c['user_id']),
        'html' => $linkify((string)$c['body']),
        'created_at' => $c['created_at'],
        'can_delete' => $isAdmin || $c['user_id'] === $me,
        'parent_id' => !empty($c['parent_id']) ? (int)$c['parent_id'] : null,
        'replies' => (int)($c['reply_count'] ?? 0),
        // already decoded when it comes inside the post's comment preview, JSON text when read on its own
        'reactions' => array_map('intval', array_intersect_key((is_array($c['reactions'] ?? null) ? $c['reactions'] : json_decode((string)($c['reactions'] ?? ''), true)) ?: [], array_flip(HF_REACTIONS))),
        'my_reaction' => $c['my_reaction'] ?? null,
    ];
};

/* --------------------------------------------------------------------------------- feed */
if ($action === 'feed') {
    $filter = in_array($_GET['filter'] ?? '', ['all', 'events', 'updates', 'mine'], true) ? $_GET['filter'] : 'all';
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $where = ["e.review_status = 'Approved'"];
    $p = [$me];
    if ($filter === 'mine') $where = ["e.created_by = $1"];
    if ($filter === 'events') $where[] = "NULLIF(e.event_name_id::text, '') IS NOT NULL";
    if ($filter === 'updates') $where[] = "NULLIF(e.event_name_id::text, '') IS NULL";
    // pinned posts come first in "All" and are not repeated below
    if ($filter === 'all') $where[] = "e.pinned_at IS NULL";

    $select = "SELECT e.event_id, e.created_by, e.created_at, e.event_description, e.event_image_url, e.media, e.review_status, e.pinned_at,
            e.event_name_id, e.event_date,
            ie.event_name AS linked_event, ie.event_date AS linked_event_date,
            m.fullname, m.photo, m.position,
            (SELECT COUNT(*) FROM post_comments c WHERE c.event_id = e.event_id AND c.deleted_at IS NULL) AS comment_count,
            (SELECT json_agg(x ORDER BY x.created_at) FROM (SELECT c.id, c.user_id, c.body, c.created_at, cm.fullname, cm.photo,
                    (SELECT COUNT(*) FROM post_comments r WHERE r.parent_id = c.id AND r.deleted_at IS NULL) AS reply_count,
                    (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM post_comment_likes k WHERE k.comment_id = c.id GROUP BY reaction) z) AS reactions,
                    (SELECT reaction FROM post_comment_likes k WHERE k.comment_id = c.id AND k.user_id = $1 LIMIT 1) AS my_reaction
                  FROM post_comments c LEFT JOIN rssimyaccount_members cm ON cm.associatenumber = c.user_id
                  WHERE c.event_id = e.event_id AND c.deleted_at IS NULL AND c.parent_id IS NULL ORDER BY c.created_at DESC LIMIT " . HF_PREVIEW_COMMENTS . ") x) AS recent_comments,
            (SELECT reaction FROM likes l WHERE l.event_id = e.event_id AND l.user_id = $1 LIMIT 1) AS my_reaction,
            (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM likes l WHERE l.event_id = e.event_id GROUP BY reaction) x) AS reactions,
            (SELECT json_agg(n) FROM (SELECT COALESCE(m2.fullname, l.user_id) n FROM likes l LEFT JOIN rssimyaccount_members m2 ON m2.associatenumber = l.user_id
                  WHERE l.event_id = e.event_id ORDER BY (l.user_id = $1) DESC, l.created_at DESC NULLS LAST LIMIT 2) y) AS reactor_names
        FROM events e
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.created_by
        LEFT JOIN internal_events ie ON ie.id::text = e.event_name_id::text";

    $rows = $q("$select WHERE " . implode(' AND ', $where) . " ORDER BY e.created_at DESC OFFSET $2 LIMIT $3", array_merge($p, [$offset, HF_PAGE + 1]));
    $more = count($rows) > HF_PAGE;
    $rows = array_slice($rows, 0, HF_PAGE);
    $pinned = ($filter === 'all' && $offset === 0)
        ? $q("$select WHERE e.review_status = 'Approved' AND e.pinned_at IS NOT NULL ORDER BY e.pinned_at DESC LIMIT 3", [$me]) : [];

    $shape = function (array $r) use ($me, $isAdmin, $person, $linkHtml, $commentOut) {
        $names = $r['reactor_names'] ? (json_decode($r['reactor_names'], true) ?: []) : [];
        $counts = $r['reactions'] ? json_decode($r['reactions'], true) : [];
        return [
            'id' => (int)$r['event_id'],
            'author' => $person($r['fullname'], $r['photo'], $r['created_by']) + ['position' => $r['position']],
            'mine' => $r['created_by'] === $me,
            'created_at' => $r['created_at'],
            'html' => $linkHtml((string)$r['event_description']),
        ] + pm_for_feed($r['media'], $r['event_image_url']) + [
            'event' => $r['linked_event'] ? ['name' => $r['linked_event'], 'date' => $r['linked_event_date']] : null,
            'status' => $r['review_status'] === 'Approved' ? 'published' : ($r['review_status'] === 'Rejected' ? 'rejected' : 'review'),
            'pinned' => !empty($r['pinned_at']),
            'can_pin' => $isAdmin && $r['review_status'] === 'Approved',
            'comments' => (int)$r['comment_count'],
            'recent_comments' => array_map($commentOut, $r['recent_comments'] ? (json_decode($r['recent_comments'], true) ?: []) : []),
            'reactions' => array_map('intval', array_intersect_key($counts ?: [], array_flip(HF_REACTIONS))),
            'my_reaction' => $r['my_reaction'] ?: null,
            'reactor_names' => $names,
        ];
    };
    $out(['success' => true, 'posts' => array_map($shape, $rows), 'pinned' => array_map($shape, $pinned), 'more' => $more]);
}

/* ----------------------------------------------------------------------------- comments */
if ($action === 'comments') {
    $id = (int)($_GET['event_id'] ?? 0);
    if (!$visible($id)) $out(['success' => false, 'message' => 'Post not found.'], 404);
    // comments and their replies in one flat list (replies carry parent_id); a reply whose comment was deleted is left out
    $rows = $q("SELECT c.id, c.user_id, c.body, c.created_at, c.parent_id, m.fullname, m.photo,
            (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM post_comment_likes k WHERE k.comment_id = c.id GROUP BY reaction) z) AS reactions,
            (SELECT reaction FROM post_comment_likes k WHERE k.comment_id = c.id AND k.user_id = $2 LIMIT 1) AS my_reaction
        FROM post_comments c LEFT JOIN rssimyaccount_members m ON m.associatenumber = c.user_id
        LEFT JOIN post_comments p ON p.id = c.parent_id
        WHERE c.event_id = $1 AND c.deleted_at IS NULL AND (c.parent_id IS NULL OR p.deleted_at IS NULL)
        ORDER BY c.created_at ASC LIMIT 500", [$id, $me]);
    $out(['success' => true, 'comments' => array_map($commentOut, $rows)]);
}

if ($action === 'reactors') {
    $id = (int)($_GET['event_id'] ?? 0);
    if (!$visible($id)) $out(['success' => false, 'message' => 'Post not found.'], 404);
    $rows = $q("SELECT l.reaction, l.user_id, m.fullname, m.photo FROM likes l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.user_id
        WHERE l.event_id = $1 ORDER BY l.created_at DESC NULLS LAST LIMIT 300", [$id]);
    $out(['success' => true, 'people' => array_map(fn($r) => $person($r['fullname'], $r['photo'], $r['user_id']) + ['reaction' => $r['reaction']], $rows)]);
}

if (!$isPost) $out(['success' => false, 'message' => 'Unknown request.'], 400);

/* ------------------------------------------------------------------------------ changes */
if ($action === 'react') {
    $id = (int)($_POST['event_id'] ?? 0);
    $re = (string)($_POST['reaction'] ?? 'like');
    if (!in_array($re, HF_REACTIONS, true)) $out(['success' => false, 'message' => 'Unknown reaction.'], 400);
    $post = $visible($id);
    if (!$post || $post['review_status'] !== 'Approved') $out(['success' => false, 'message' => 'You can react once the post is published.'], 400);
    pg_query($con, 'BEGIN');
    $cur = $q("SELECT reaction FROM likes WHERE event_id = $1 AND user_id = $2 LIMIT 1", [$id, $me]);
    pg_query_params($con, "DELETE FROM likes WHERE event_id = $1 AND user_id = $2", [$id, $me]);
    $now = null;
    if (!$cur || $cur[0]['reaction'] !== $re) {   // same reaction again = take it back
        pg_query_params($con, "INSERT INTO likes (event_id, user_id, reaction, created_at) VALUES ($1, $2, $3, NOW())", [$id, $me, $re]);
        $now = $re;
    }
    pg_query($con, 'COMMIT');
    $counts = [];
    foreach ($q("SELECT reaction, COUNT(*) n FROM likes WHERE event_id = $1 GROUP BY reaction", [$id]) as $r) $counts[$r['reaction']] = (int)$r['n'];
    $names = array_column($q("SELECT COALESCE(m.fullname, l.user_id) n FROM likes l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.user_id
        WHERE l.event_id = $1 ORDER BY (l.user_id = $2) DESC, l.created_at DESC NULLS LAST LIMIT 2", [$id, $me]), 'n');
    $out(['success' => true, 'my_reaction' => $now, 'reactions' => array_intersect_key($counts, array_flip(HF_REACTIONS)), 'reactor_names' => $names]);
}

if ($action === 'comment') {
    $id = (int)($_POST['event_id'] ?? 0);
    $body = trim(str_replace("\r\n", "\n", (string)($_POST['body'] ?? '')));
    $post = $visible($id);
    if (!$post || $post['review_status'] !== 'Approved') $out(['success' => false, 'message' => 'You can comment once the post is published.'], 400);
    if ($body === '') $out(['success' => false, 'message' => 'Please write a comment.'], 400);
    if (mb_strlen($body) > 1000) $out(['success' => false, 'message' => 'Please keep comments under 1000 characters.'], 400);
    $parent = null;
    if (!empty($_POST['parent_id'])) {
        $pc = $q("SELECT id, parent_id FROM post_comments WHERE id = $1 AND event_id = $2 AND deleted_at IS NULL", [(int)$_POST['parent_id'], $id]);
        if (!$pc) $out(['success' => false, 'message' => 'That comment could not be found. It may have been deleted.'], 400);
        $parent = (int)($pc[0]['parent_id'] ?: $pc[0]['id']);   // a reply to a reply joins the same thread
    }
    $r = $q("INSERT INTO post_comments (event_id, user_id, body, parent_id) VALUES ($1, $2, $3, $4) RETURNING id, created_at", [$id, $me, $body, $parent]);
    if (!$r) $out(['success' => false, 'message' => 'Could not save the comment. Please try again.'], 500);
    $u = $q("SELECT fullname, photo FROM rssimyaccount_members WHERE associatenumber = $1", [$me])[0] ?? [];
    $count = (int)($q("SELECT COUNT(*) n FROM post_comments WHERE event_id = $1 AND deleted_at IS NULL", [$id])[0]['n'] ?? 0);
    $out(['success' => true, 'count' => $count, 'comment' => [
        'id' => (int)$r[0]['id'], 'author' => $person($u['fullname'] ?? null, $u['photo'] ?? null, $me),
        'html' => $linkify($body), 'created_at' => $r[0]['created_at'], 'can_delete' => true, 'parent_id' => $parent, 'replies' => 0, 'reactions' => [], 'my_reaction' => null,
    ]]);
}

if ($action === 'delete_comment') {
    $cid = (int)($_POST['id'] ?? 0);
    $c = $q("SELECT event_id, user_id FROM post_comments WHERE id = $1 AND deleted_at IS NULL", [$cid]);
    if (!$c) $out(['success' => false, 'message' => 'Comment not found.'], 404);
    if (!$isAdmin && $c[0]['user_id'] !== $me) $out(['success' => false, 'message' => 'You can only delete your own comments.'], 403);
    // deleting a comment also removes its replies
    pg_query_params($con, "UPDATE post_comments SET deleted_at = NOW(), deleted_by = $2 WHERE (id = $1 OR parent_id = $1) AND deleted_at IS NULL", [$cid, $me]);
    $count = (int)($q("SELECT COUNT(*) n FROM post_comments WHERE event_id = $1 AND deleted_at IS NULL", [$c[0]['event_id']])[0]['n'] ?? 0);
    $out(['success' => true, 'count' => $count]);
}

if ($action === 'like_comment') {
    $cid = (int)($_POST['id'] ?? 0);
    $re = (string)($_POST['reaction'] ?? 'like');
    if (!in_array($re, HF_REACTIONS, true)) $out(['success' => false, 'message' => 'Unknown reaction.'], 400);
    $c = $q("SELECT c.event_id FROM post_comments c JOIN events e ON e.event_id = c.event_id
        WHERE c.id = $1 AND c.deleted_at IS NULL AND e.review_status = 'Approved'", [$cid]);
    if (!$c) $out(['success' => false, 'message' => 'That comment could not be found. It may have been deleted.'], 404);
    pg_query($con, 'BEGIN');
    $cur = $q("SELECT reaction FROM post_comment_likes WHERE comment_id = $1 AND user_id = $2", [$cid, $me]);
    pg_query_params($con, "DELETE FROM post_comment_likes WHERE comment_id = $1 AND user_id = $2", [$cid, $me]);
    $now = null;
    if (!$cur || $cur[0]['reaction'] !== $re) {   // the same reaction again = take it back
        pg_query_params($con, "INSERT INTO post_comment_likes (comment_id, user_id, reaction) VALUES ($1, $2, $3)", [$cid, $me, $re]);
        $now = $re;
    }
    pg_query($con, 'COMMIT');
    $counts = [];
    foreach ($q("SELECT reaction, COUNT(*) n FROM post_comment_likes WHERE comment_id = $1 GROUP BY reaction", [$cid]) as $r) $counts[$r['reaction']] = (int)$r['n'];
    $out(['success' => true, 'my_reaction' => $now, 'reactions' => array_intersect_key($counts, array_flip(HF_REACTIONS))]);
}

if ($action === 'pin') {
    if (!$isAdmin) $out(['success' => false, 'message' => 'Only admins can pin posts.'], 403);
    $id = (int)($_POST['event_id'] ?? 0);
    $pin = ($_POST['pin'] ?? '') === '1';
    $r = pg_query_params($con, $pin
        ? "UPDATE events SET pinned_at = NOW(), pinned_by = $2 WHERE event_id = $1 AND review_status = 'Approved'"
        : "UPDATE events SET pinned_at = NULL, pinned_by = NULL WHERE event_id = $1 AND $2 <> ''", [$id, $me]);
    if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Could not change the pin.'], 400);
    $out(['success' => true, 'pinned' => $pin]);
}

$out(['success' => false, 'message' => 'Unknown request.'], 400);
