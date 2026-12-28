<?php
/**
 * Posts feed shared by the portal home page (rssi-member/home_feed_api.php) and the public website
 * (blog-api/posts.php): posts, photos and video, reactions, comments, replies and reactions on comments.
 * Needs migrations/home_feed.sql.
 *
 * Both sides use the same tables, so one conversation shows in both places:
 *   portal people are stored by their associate number (e.g. "VTHN20008"),
 *   website visitors who sign in with Google (the blog login) are stored as "g:<blog_users.id>".
 *
 * pf_handle($ctx, $action, $in, $isPost) does one request and returns [array $answer, int $httpCode].
 * $ctx = [
 *   'con'      => database connection,
 *   'me'       => the person's key, or '' for a visitor who has not signed in (they can read only),
 *   'admin'    => may delete any comment (and pin, on the portal),
 *   'public'   => true on the website: published posts only, no "my posts", no pins, links in visitors' comments stay plain text
 *   'can_mine' => portal only: the "My posts" filter and seeing one's own unpublished posts
 * ]
 */
include_once(__DIR__ . "/rssi-member/post_media_util.php");

const PF_REACTIONS = ['like', 'clap', 'love', 'celebrate'];
const PF_PAGE = 5;
const PF_PREVIEW_COMMENTS = 2;     // newest comments shown under each post; the rest open with "View all"
const PF_VISITOR_COMMENTS_PER_MINUTE = 5;

/** SQL that finds a person by key: a portal member or a website visitor. Adds <p>name, <p>photo, <p>staff. */
function pf_who(string $col, string $p): array
{
    return [
        "COALESCE({$p}m.fullname, {$p}b.name) AS {$p}name, COALESCE(NULLIF({$p}m.photo, ''), {$p}b.profile_picture) AS {$p}photo, ({$p}m.associatenumber IS NOT NULL) AS {$p}staff",
        "LEFT JOIN rssimyaccount_members {$p}m ON {$p}m.associatenumber = $col
         LEFT JOIN blog_users {$p}b ON $col LIKE 'g:%' AND {$p}b.id::text = substring($col from 3)",
    ];
}

function pf_handle(array $ctx, string $action, array $in, bool $isPost): array
{
    $con = $ctx['con'];
    $me = (string)($ctx['me'] ?? '');
    $isAdmin = !empty($ctx['admin']);
    $public = !empty($ctx['public']);
    $canMine = !$public && !empty($ctx['can_mine']);
    $fail = fn(string $m, int $code = 400) => [['success' => false, 'message' => $m], $code];

    $q = function (string $sql, array $p = []) use ($con) {
        $r = @pg_query_params($con, $sql, $p);   // errors go to the log, not into the answer
        if (!$r) { error_log('[post_feed] ' . pg_last_error($con)); return []; }
        return pg_fetch_all($r) ?: [];
    };
    // a post this person may see: published, or (portal) their own
    $visible = function (int $id) use ($q, $me, $canMine): ?array {
        $r = $q("SELECT event_id, created_by, review_status FROM events WHERE event_id = $1", [$id]);
        if (!$r) return null;
        if ($r[0]['review_status'] === 'Deleted') return null;   // removed by a reviewer (soft delete in post_worklist.php)
        return ($r[0]['review_status'] === 'Approved' || ($canMine && $me !== '' && $r[0]['created_by'] === $me)) ? $r[0] : null;
    };
    $initials = function (string $name): string {
        $p = preg_split('/\s+/', trim($name)) ?: [];
        return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
    };
    $person = function (?string $name, ?string $photo, ?string $key, $staff = null) use ($initials) {
        $isVisitor = strncmp((string)$key, 'g:', 2) === 0;
        $name = trim((string)$name) !== '' ? $name : ($isVisitor ? 'Website visitor' : (string)$key);
        if ($photo && preg_match('~^https://drive\.google\.com/~', $photo)) $photo = processImageUrl($photo);
        return ['name' => $name, 'photo' => $photo ?: null, 'initials' => $initials($name),
            'visitor' => $isVisitor, 'staff' => in_array($staff, [true, 't', 1, '1'], true)];
    };
    // comments: plain text; links clickable except in visitors' comments on the website (fewer spam links)
    $commentHtml = function (string $t, string $by) use ($public): string {
        $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $visitor = strncmp($by, 'g:', 2) === 0;
        if (!$visitor || !$public) $t = preg_replace('~(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener nofollow">$1</a>', $t);
        return nl2br($t);
    };
    // post HTML: cleaned when saved, cleaned again here so older posts are safe too
    static $purifier = null;
    if ($purifier === null && class_exists('HTMLPurifier')) {
        $cfg = HTMLPurifier_Config::createDefault();
        // keep HTMLPurifier's cache out of vendor/ (not writable on the server), same as blog-api/_lib.php
        $cacheDir = sys_get_temp_dir() . '/rssi-htmlpurifier';
        if (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true)) $cfg->set('Cache.SerializerPath', $cacheDir);
        else $cfg->set('Cache.DefinitionImpl', null);
        $purifier = new HTMLPurifier($cfg);
    }
    $postHtml = function (string $html) use ($purifier): string {
        $html = $purifier ? $purifier->purify($html) : nl2br(htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8'));
        if (stripos($html, '<a ') !== false) return $html;
        return preg_replace('~(?<!["\'=])(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener">$1</a>', $html);
    };
    $counts = fn($v) => array_map('intval', array_intersect_key((is_array($v) ? $v : json_decode((string)$v, true)) ?: [], array_flip(PF_REACTIONS)));
    $commentOut = function (array $c) use ($person, $commentHtml, $isAdmin, $me, $counts) {
        return [
            'id' => (int)$c['id'],
            'author' => $person($c['c_name'] ?? null, $c['c_photo'] ?? null, $c['user_id'], $c['c_staff'] ?? null),
            'html' => $commentHtml((string)$c['body'], (string)$c['user_id']),
            'created_at' => $c['created_at'],
            'can_delete' => $me !== '' && ($isAdmin || $c['user_id'] === $me),
            'parent_id' => !empty($c['parent_id']) ? (int)$c['parent_id'] : null,
            'replies' => (int)($c['reply_count'] ?? 0),
            'reactions' => $counts($c['reactions'] ?? null),
            'my_reaction' => $c['my_reaction'] ?? null,
        ];
    };
    [$cSel, $cJoin] = pf_who('c.user_id', 'c_');

    /* ------------------------------------------------------------------ reading */
    if ($action === 'feed' || $action === 'post' || $action === 'event_posts') {
        [$aSel, $aJoin] = pf_who('e.created_by', 'a_');
        $select = "SELECT e.event_id, e.created_by, e.created_at, e.event_description, e.event_image_url, e.media, e.review_status, e.pinned_at,
                e.event_name_id, ie.event_name AS linked_event, ie.event_date AS linked_event_date, a_m.position, $aSel,
                (SELECT COUNT(*) FROM post_comments c WHERE c.event_id = e.event_id AND c.deleted_at IS NULL) AS comment_count,
                (SELECT json_agg(x ORDER BY x.created_at) FROM (SELECT c.id, c.user_id, c.body, c.created_at, $cSel,
                        (SELECT COUNT(*) FROM post_comments r WHERE r.parent_id = c.id AND r.deleted_at IS NULL) AS reply_count,
                        (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM post_comment_likes k WHERE k.comment_id = c.id GROUP BY reaction) z) AS reactions,
                        (SELECT reaction FROM post_comment_likes k WHERE k.comment_id = c.id AND k.user_id = $1 LIMIT 1) AS my_reaction
                      FROM post_comments c $cJoin
                      WHERE c.event_id = e.event_id AND c.deleted_at IS NULL AND c.parent_id IS NULL ORDER BY c.created_at DESC LIMIT " . PF_PREVIEW_COMMENTS . ") x) AS recent_comments,
                (SELECT reaction FROM likes l WHERE l.event_id = e.event_id AND l.user_id = $1 LIMIT 1) AS my_reaction,
                (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM likes l WHERE l.event_id = e.event_id GROUP BY reaction) x) AS reactions,
                (SELECT json_agg(n) FROM (SELECT COALESCE(rm.fullname, rb.name, 'Website visitor') n FROM likes l
                        LEFT JOIN rssimyaccount_members rm ON rm.associatenumber = l.user_id
                        LEFT JOIN blog_users rb ON l.user_id LIKE 'g:%' AND rb.id::text = substring(l.user_id from 3)
                      WHERE l.event_id = e.event_id ORDER BY (l.user_id = $1) DESC, l.created_at DESC NULLS LAST LIMIT 2) y) AS reactor_names
            FROM events e $aJoin
            LEFT JOIN internal_events ie ON ie.id::text = e.event_name_id::text";
        $shape = function (array $r) use ($me, $isAdmin, $public, $person, $postHtml, $commentOut, $counts) {
            return [
                'id' => (int)$r['event_id'],
                'author' => $person($r['a_name'], $r['a_photo'], $r['created_by'], $r['a_staff']) + ['position' => $public ? null : $r['position']],
                'mine' => $me !== '' && $r['created_by'] === $me,
                'created_at' => $r['created_at'],
                'html' => $postHtml((string)$r['event_description']),
            ] + pm_for_feed($r['media'], $r['event_image_url']) + [
                'event' => $r['linked_event'] ? ['name' => $r['linked_event'], 'date' => $r['linked_event_date']] : null,
                'status' => $r['review_status'] === 'Approved' ? 'published' : ($r['review_status'] === 'Rejected' ? 'rejected' : 'review'),
                'pinned' => !empty($r['pinned_at']),
                'can_pin' => !$public && $isAdmin && $r['review_status'] === 'Approved',
                'comments' => (int)$r['comment_count'],
                'recent_comments' => array_map($commentOut, $r['recent_comments'] ? (json_decode($r['recent_comments'], true) ?: []) : []),
                'reactions' => $counts($r['reactions']),
                'my_reaction' => $r['my_reaction'] ?: null,
                'reactor_names' => $r['reactor_names'] ? (json_decode($r['reactor_names'], true) ?: []) : [],
            ];
        };

        if ($action === 'post') {   // one published post (website links, calendar pop-up)
            $rows = $q("$select WHERE e.event_id = $2 AND e.review_status = 'Approved'", [$me, (int)($in['id'] ?? 0)]);
            return $rows ? [['success' => true, 'post' => $shape($rows[0])], 200] : $fail('This post is not available.', 404);
        }
        if ($action === 'event_posts') {   // the published posts about one calendar event
            $rows = $q("$select WHERE e.event_name_id::text = $2 AND e.review_status = 'Approved' ORDER BY e.created_at DESC LIMIT 10", [$me, (string)(int)($in['event'] ?? 0)]);
            return [['success' => true, 'posts' => array_map($shape, $rows)], 200];
        }

        $filter = in_array($in['filter'] ?? '', ['all', 'events', 'updates', 'mine'], true) ? $in['filter'] : 'all';
        if ($filter === 'mine' && (!$canMine || $me === '')) $filter = 'all';
        $offset = max(0, (int)($in['offset'] ?? 0));
        $page = max(1, min(12, (int)($in['limit'] ?? PF_PAGE)));
        $where = $filter === 'mine' ? ["e.created_by = $1", "COALESCE(e.review_status, '') <> 'Deleted'"] : ["e.review_status = 'Approved'"];
        if ($filter === 'events') $where[] = "NULLIF(e.event_name_id::text, '') IS NOT NULL";
        if ($filter === 'updates') $where[] = "NULLIF(e.event_name_id::text, '') IS NULL";
        $withPins = $filter === 'all' && empty($in['no_pins']);
        if ($withPins) $where[] = "e.pinned_at IS NULL";   // pinned posts come first and are not repeated

        $rows = $q("$select WHERE " . implode(' AND ', $where) . " ORDER BY e.created_at DESC OFFSET $2 LIMIT $3", [$me, $offset, $page + 1]);
        $more = count($rows) > $page;
        $rows = array_slice($rows, 0, $page);
        $pinned = ($withPins && $offset === 0)
            ? $q("$select WHERE e.review_status = 'Approved' AND e.pinned_at IS NOT NULL ORDER BY e.pinned_at DESC LIMIT 3", [$me]) : [];
        return [['success' => true, 'posts' => array_map($shape, $rows), 'pinned' => array_map($shape, $pinned), 'more' => $more], 200];
    }

    if ($action === 'comments') {
        $id = (int)($in['event_id'] ?? 0);
        if (!$visible($id)) return $fail('Post not found.', 404);
        // comments and replies in one flat list (replies carry parent_id); replies whose comment was deleted are left out
        $rows = $q("SELECT c.id, c.user_id, c.body, c.created_at, c.parent_id, $cSel,
                (SELECT json_object_agg(reaction, n) FROM (SELECT reaction, COUNT(*) n FROM post_comment_likes k WHERE k.comment_id = c.id GROUP BY reaction) z) AS reactions,
                (SELECT reaction FROM post_comment_likes k WHERE k.comment_id = c.id AND k.user_id = $2 LIMIT 1) AS my_reaction
            FROM post_comments c $cJoin
            LEFT JOIN post_comments p ON p.id = c.parent_id
            WHERE c.event_id = $1 AND c.deleted_at IS NULL AND (c.parent_id IS NULL OR p.deleted_at IS NULL)
            ORDER BY c.created_at ASC LIMIT 500", [$id, $me]);
        return [['success' => true, 'comments' => array_map($commentOut, $rows)], 200];
    }

    if ($action === 'reactors') {
        $id = (int)($in['event_id'] ?? 0);
        if (!$visible($id)) return $fail('Post not found.', 404);
        [$lSel, $lJoin] = pf_who('l.user_id', 'l_');
        $rows = $q("SELECT l.reaction, l.user_id, $lSel FROM likes l $lJoin WHERE l.event_id = $1 ORDER BY l.created_at DESC NULLS LAST LIMIT 300", [$id]);
        return [['success' => true, 'people' => array_map(fn($r) => $person($r['l_name'], $r['l_photo'], $r['user_id'], $r['l_staff']) + ['reaction' => $r['reaction']], $rows)], 200];
    }

    /* ------------------------------------------------------------------ changes */
    if (!$isPost) return $fail('Unknown request.');
    if ($me === '') return [['success' => false, 'message' => 'Please sign in to continue.', 'signin' => true], 401];

    if ($action === 'react') {
        $id = (int)($in['event_id'] ?? 0);
        $re = (string)($in['reaction'] ?? 'like');
        if (!in_array($re, PF_REACTIONS, true)) return $fail('Unknown reaction.');
        $post = $visible($id);
        if (!$post || $post['review_status'] !== 'Approved') return $fail('You can react once the post is published.');
        pg_query($con, 'BEGIN');
        $cur = $q("SELECT reaction FROM likes WHERE event_id = $1 AND user_id = $2 LIMIT 1", [$id, $me]);
        pg_query_params($con, "DELETE FROM likes WHERE event_id = $1 AND user_id = $2", [$id, $me]);
        $now = null;
        if (!$cur || $cur[0]['reaction'] !== $re) {   // the same reaction again = take it back
            pg_query_params($con, "INSERT INTO likes (event_id, user_id, reaction, created_at) VALUES ($1, $2, $3, NOW())", [$id, $me, $re]);
            $now = $re;
        }
        pg_query($con, 'COMMIT');
        $c = [];
        foreach ($q("SELECT reaction, COUNT(*) n FROM likes WHERE event_id = $1 GROUP BY reaction", [$id]) as $r) $c[$r['reaction']] = (int)$r['n'];
        $names = array_column($q("SELECT COALESCE(rm.fullname, rb.name, 'Website visitor') n FROM likes l
                LEFT JOIN rssimyaccount_members rm ON rm.associatenumber = l.user_id
                LEFT JOIN blog_users rb ON l.user_id LIKE 'g:%' AND rb.id::text = substring(l.user_id from 3)
            WHERE l.event_id = $1 ORDER BY (l.user_id = $2) DESC, l.created_at DESC NULLS LAST LIMIT 2", [$id, $me]), 'n');
        return [['success' => true, 'my_reaction' => $now, 'reactions' => $counts($c), 'reactor_names' => $names], 200];
    }

    if ($action === 'comment') {
        $id = (int)($in['event_id'] ?? 0);
        $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
        $post = $visible($id);
        if (!$post || $post['review_status'] !== 'Approved') return $fail('You can comment once the post is published.');
        if ($body === '') return $fail('Please write a comment.');
        if (mb_strlen($body) > 1000) return $fail('Please keep comments under 1000 characters.');
        if (strncmp($me, 'g:', 2) === 0 && (int)($q("SELECT COUNT(*) n FROM post_comments WHERE user_id = $1 AND created_at > NOW() - INTERVAL '1 minute'", [$me])[0]['n'] ?? 0) >= PF_VISITOR_COMMENTS_PER_MINUTE) {
            return $fail('That is a lot of comments at once. Please wait a minute.', 429);
        }
        $parent = null;
        if (!empty($in['parent_id'])) {
            $pc = $q("SELECT id, parent_id FROM post_comments WHERE id = $1 AND event_id = $2 AND deleted_at IS NULL", [(int)$in['parent_id'], $id]);
            if (!$pc) return $fail('That comment could not be found. It may have been deleted.');
            $parent = (int)($pc[0]['parent_id'] ?: $pc[0]['id']);   // a reply to a reply joins the same thread
        }
        $r = $q("INSERT INTO post_comments (event_id, user_id, body, parent_id) VALUES ($1, $2, $3, $4) RETURNING id", [$id, $me, $body, $parent]);
        if (!$r) return $fail('Could not save the comment. Please try again.', 500);
        $new = $q("SELECT c.id, c.user_id, c.body, c.created_at, c.parent_id, $cSel FROM post_comments c $cJoin WHERE c.id = $1", [$r[0]['id']]);
        $count = (int)($q("SELECT COUNT(*) n FROM post_comments WHERE event_id = $1 AND deleted_at IS NULL", [$id])[0]['n'] ?? 0);
        return [['success' => true, 'count' => $count, 'comment' => $commentOut($new[0])], 200];
    }

    if ($action === 'delete_comment') {
        $cid = (int)($in['id'] ?? 0);
        $c = $q("SELECT event_id, user_id FROM post_comments WHERE id = $1 AND deleted_at IS NULL", [$cid]);
        if (!$c) return $fail('Comment not found.', 404);
        if (!$isAdmin && $c[0]['user_id'] !== $me) return $fail('You can only delete your own comments.', 403);
        // deleting a comment also removes its replies
        pg_query_params($con, "UPDATE post_comments SET deleted_at = NOW(), deleted_by = $2 WHERE (id = $1 OR parent_id = $1) AND deleted_at IS NULL", [$cid, $me]);
        $count = (int)($q("SELECT COUNT(*) n FROM post_comments WHERE event_id = $1 AND deleted_at IS NULL", [$c[0]['event_id']])[0]['n'] ?? 0);
        return [['success' => true, 'count' => $count], 200];
    }

    if ($action === 'like_comment') {
        $cid = (int)($in['id'] ?? 0);
        $re = (string)($in['reaction'] ?? 'like');
        if (!in_array($re, PF_REACTIONS, true)) return $fail('Unknown reaction.');
        $c = $q("SELECT c.event_id FROM post_comments c JOIN events e ON e.event_id = c.event_id
            WHERE c.id = $1 AND c.deleted_at IS NULL AND e.review_status = 'Approved'", [$cid]);
        if (!$c) return $fail('That comment could not be found. It may have been deleted.', 404);
        pg_query($con, 'BEGIN');
        $cur = $q("SELECT reaction FROM post_comment_likes WHERE comment_id = $1 AND user_id = $2", [$cid, $me]);
        pg_query_params($con, "DELETE FROM post_comment_likes WHERE comment_id = $1 AND user_id = $2", [$cid, $me]);
        $now = null;
        if (!$cur || $cur[0]['reaction'] !== $re) {
            pg_query_params($con, "INSERT INTO post_comment_likes (comment_id, user_id, reaction) VALUES ($1, $2, $3)", [$cid, $me, $re]);
            $now = $re;
        }
        pg_query($con, 'COMMIT');
        $n = [];
        foreach ($q("SELECT reaction, COUNT(*) n FROM post_comment_likes WHERE comment_id = $1 GROUP BY reaction", [$cid]) as $r) $n[$r['reaction']] = (int)$r['n'];
        return [['success' => true, 'my_reaction' => $now, 'reactions' => $counts($n)], 200];
    }

    if ($action === 'pin' && !$public) {
        if (!$isAdmin) return $fail('Only admins can pin posts.', 403);
        $id = (int)($in['event_id'] ?? 0);
        $pin = ($in['pin'] ?? '') === '1';
        $r = pg_query_params($con, $pin
            ? "UPDATE events SET pinned_at = NOW(), pinned_by = $2 WHERE event_id = $1 AND review_status = 'Approved'"
            : "UPDATE events SET pinned_at = NULL, pinned_by = NULL WHERE event_id = $1 AND $2 <> ''", [$id, $me]);
        if (!$r || pg_affected_rows($r) !== 1) return $fail('Could not change the pin.');
        return [['success' => true, 'pinned' => $pin], 200];
    }

    return $fail('Unknown request.');
}
