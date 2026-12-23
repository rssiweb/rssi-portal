<?php
/**
 * Shared code for every blog-api file: CORS, login check, database helpers, safe HTML and image links.
 *
 * Rule: never read a user id or an admin flag from the request. Use current_user(), need_user() or need_admin().
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *'); // logins use the Authorization header, not cookies
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 600');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../image_functions.php';
session_write_close();

const DESIGNS = ['classic', 'cover', 'story'];
const LOGIN_DAYS = 30;
// Reads the bio without an error if migrations/blog_author_bio.sql has not been run yet.
const BIO = "to_jsonb(u)->>'bio' AS bio";

set_exception_handler(function (Throwable $e) {
    error_log('blog-api: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Something went wrong on our side. Please try again.']);
});

/* ---------- Answers and input ---------- */

function ok(array $data = []): void
{
    echo json_encode(['success' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $code = 400, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

/** JSON body of a POST request. */
function input(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('This address only accepts POST requests.', 405);
    }
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function text($value, int $max): string
{
    return is_scalar($value) ? mb_substr(trim((string)$value), 0, $max) : '';
}

/* ---------- Database ---------- */

function q(string $sql, array $params = [])
{
    global $con;
    $result = @pg_query_params($con, $sql, $params);
    if (!$result) {
        throw new RuntimeException('Query failed: ' . pg_last_error($con));
    }
    return $result;
}

function rows(string $sql, array $params = []): array
{
    return pg_fetch_all(q($sql, $params)) ?: [];
}

function row(string $sql, array $params = []): ?array
{
    return pg_fetch_assoc(q($sql, $params)) ?: null;
}

/** Runs $work in one transaction: all of it is saved, or none. */
function together(callable $work)
{
    q('BEGIN');
    try {
        $result = $work();
        q('COMMIT');
        return $result;
    } catch (Throwable $e) {
        q('ROLLBACK');
        throw $e;
    }
}

function yes($value): bool
{
    return $value === 't' || $value === true;
}

function pg_list(array $items): string
{
    return '{' . implode(',', array_map(fn($x) => '"' . addcslashes($x, '"\\') . '"', $items)) . '}';
}

/* ---------- Login ---------- */

function login_token(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!$header && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $header = $value;
            }
        }
    }
    return preg_match('/^Bearer ([a-f0-9]{64})$/', $header, $m) ? $m[1] : '';
}

function start_login(string $userId): string
{
    q('DELETE FROM blog_sessions WHERE expires_at < NOW()');
    $token = bin2hex(random_bytes(32));
    q(
        "INSERT INTO blog_sessions (token_hash, user_id, expires_at) VALUES ($1, $2, NOW() + INTERVAL '" . LOGIN_DAYS . " days')",
        [hash('sha256', $token), $userId]
    );
    return $token;
}

/** The person who is logged in, read fresh from the database, or null. */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if ($token = login_token()) {
            $user = row(
                'SELECT u.id, u.name, u.email, u.profile_picture, u.is_admin, ' . BIO . '
                 FROM blog_sessions s JOIN blog_users u ON u.id::text = s.user_id
                 WHERE s.token_hash = $1 AND s.expires_at > NOW()',
                [hash('sha256', $token)]
            );
            if ($user) {
                $user['is_admin'] = yes($user['is_admin']);
            }
        }
    }
    return $user;
}

function need_user(): array
{
    $user = current_user();
    if (!$user) {
        fail('Please sign in to continue.', 401);
    }
    return $user;
}

function need_admin(): array
{
    $user = need_user();
    if (!$user['is_admin']) {
        fail('Only an admin can do this.', 403);
    }
    return $user;
}

function user_out(array $u): array
{
    return [
        'id' => $u['id'],
        'name' => $u['name'],
        'email' => $u['email'],
        'picture' => image_url($u['profile_picture'], 200),
        'is_admin' => yes($u['is_admin']),
        'bio' => $u['bio'] ?? '',
    ];
}

/* ---------- Images: Google Drive links are saved, proxy links are shown ---------- */

function image_url(?string $url, int $size = 800): ?string
{
    if (!$url || $url === 'null') {
        return null;
    }
    if (preg_match('~^https://(drive|lh3)\.~', $url)) {
        $url = str_replace('&w=800&h=600', "&w=$size&h=$size", processImageUrl($url));
    }
    return preg_match('~^https?://~i', $url) ? $url : null;
}

/** Turns a proxy link back into the Drive link. Returns null for anything that is not a web address. */
function image_for_db($url): ?string
{
    $url = is_string($url) ? trim($url) : '';
    if (preg_match('~/proxy_image\.php\?(?:.*&(?:amp;)?)?id=([\w-]{10,100})~', $url, $m)) {
        return "https://drive.google.com/file/d/{$m[1]}/view";
    }
    return preg_match('~^https?://[^\s"<>]+$~i', $url) ? $url : null;
}

/* ---------- Safe HTML ---------- */

/** Keeps the formatting that the editor offers and removes everything else, such as scripts. */
function clean_html(string $html): string
{
    static $purifier = null;
    if (!$purifier) {
        $c = HTMLPurifier_Config::createDefault();
        $cache = sys_get_temp_dir() . '/blog-htmlpurifier';
        if (is_dir($cache) || @mkdir($cache, 0700, true)) {
            $c->set('Cache.SerializerPath', $cache);
        } else {
            $c->set('Cache.DefinitionImpl', null);
        }
        $c->set('HTML.DefinitionID', 'rssi-blog');
        $c->set('HTML.DefinitionRev', 1);
        $c->set('HTML.Allowed', 'p[class|style],br,hr,h1[style],h2[style],h3[style],h4[style],h5[style],h6[style],strong,b,em,i,u,s,strike,sub,sup,mark[style],'
            . 'blockquote[class|style],ul,ol[start],li,a[href|title|target|class],img[src|alt|width|height|style],table[style],caption,thead,tbody,tfoot,tr,'
            . 'th[colspan|rowspan|style],td[colspan|rowspan|style],pre,code,figure[class],figcaption,div[class|style],span[style],font[color|face|size],'
            . 'iframe[src|width|height|allowfullscreen]');
        $c->set('Attr.AllowedClasses', ['rb-img', 'rb-wide', 'rb-small', 'rb-left', 'rb-right', 'rb-gallery', 'rb-video', 'rb-note',
            'rb-note-info', 'rb-note-tip', 'rb-note-warning', 'rb-pull', 'rb-button']);
        $c->set('CSS.AllowedProperties', ['text-align', 'color', 'background-color', 'font-family', 'font-weight', 'font-style', 'text-decoration', 'width']);
        $c->set('Attr.AllowedFrameTargets', ['_blank']);
        $c->set('HTML.SafeIframe', true);
        $c->set('URI.SafeIframeRegexp', '%^(https:)?//(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/|drive\.google\.com/file/d/[\w-]+/preview)%');
        $c->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true]);
        if ($def = $c->maybeGetRawHTMLDefinition()) {
            $def->addElement('figure', 'Block', 'Flow', 'Common');
            $def->addElement('figcaption', 'Block', 'Flow', 'Common');
            $def->addElement('mark', 'Inline', 'Inline', 'Common');
            $def->addAttribute('iframe', 'allowfullscreen', 'Bool');
        }
        $purifier = new HTMLPurifier($c);
    }
    return preg_replace('~<iframe(?![^>]*\ssrc=)[^>]*></iframe>~i', '', $purifier->purify($html)) ?? ''; // frames from other sites
}

function map_images(string $html, callable $change): string
{
    return preg_replace_callback('~(<img\b[^>]*?\ssrc=")([^"]*)(")~i', function ($m) use ($change) {
        $new = $change(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $new ? $m[1] . htmlspecialchars($new, ENT_QUOTES, 'UTF-8') . $m[3] : $m[0];
    }, $html) ?? $html;
}

function html_for_db(string $html): string
{
    return map_images(clean_html($html), fn($src) => image_for_db($src));
}

function html_out(?string $html): string
{
    return map_images(clean_html((string)$html), fn($src) => image_url($src, 1600));
}

function plain(?string $html): string
{
    $t = preg_replace('~<(/p|/h\d|/li|/figcaption|/td|br)[^>]*>~i', ' ', (string)$html);
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
}

/** Counts words in English, Hindi and other scripts. */
function word_count(?string $html): int
{
    return (int)preg_match_all('/[\p{L}\p{M}\p{N}]+/u', plain($html));
}

function minutes(?string $html): int
{
    return max(1, (int)ceil(word_count($html) / 200));
}

function shorten(string $text, int $max): string
{
    return mb_strlen($text) <= $max ? $text : preg_replace('/\s+\S*$/u', '', mb_substr($text, 0, $max)) . '…';
}

/* ---------- Posts ---------- */

const IS_LIVE = "bp.status = 'published' AND (bp.published_at IS NULL OR bp.published_at <= NOW())";
const CATEGORY_NAME = "COALESCE(bc.name, INITCAP(REPLACE(bp.category, '-', ' ')))";

/** What readers may see about an author. Never add the email address here. */
function author_out($id): ?array
{
    $a = row(
        'SELECT u.id, u.name, u.profile_picture, ' . BIO . ', (SELECT COUNT(*) FROM blog_posts bp WHERE bp.author_id = u.id AND ' . IS_LIVE . ') AS posts
         FROM blog_users u WHERE u.id::text = $1',
        [(string)$id]
    );
    return $a ? ['id' => $a['id'], 'name' => $a['name'], 'photo' => image_url($a['profile_picture'], 200), 'bio' => $a['bio'] ?? '', 'posts' => (int)$a['posts']] : null;
}

/** An address that no other post uses. */
function free_slug(string $wanted, int $postId = 0): string
{
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($wanted)), '-');
    $base = trim(substr($base, 0, 90), '-') ?: 'post-' . date('Ymd');
    $slug = $base;
    for ($n = 2; row('SELECT 1 FROM blog_posts WHERE slug = $1 AND id <> $2', [$slug, $postId]); $n++) {
        $slug = "$base-$n";
    }
    return $slug;
}

/** The post, if this person wrote it or is an admin. */
function own_post(int $id, array $user): array
{
    $post = row('SELECT id, author_id, slug, status, published_at FROM blog_posts WHERE id = $1', [$id]);
    if (!$post || ($post['author_id'] !== $user['id'] && !$user['is_admin'])) {
        fail('This post was not found, or you cannot change it.', 404);
    }
    return $post;
}

function remove_post(int $id): void
{
    together(function () use ($id) {
        q('DELETE FROM blog_post_tags WHERE post_id = $1', [$id]);
        q('DELETE FROM blog_likes WHERE post_id = $1', [$id]);
        q('DELETE FROM blog_comments WHERE post_id = $1 AND parent_id IS NOT NULL', [$id]);
        q('DELETE FROM blog_comments WHERE post_id = $1', [$id]);
        q('DELETE FROM blog_posts WHERE id = $1', [$id]);
    });
}

function remove_comment(int $id): void
{
    together(function () use ($id) {
        q('DELETE FROM blog_comments WHERE parent_id = $1', [$id]);
        q('DELETE FROM blog_comments WHERE id = $1', [$id]);
    });
}
