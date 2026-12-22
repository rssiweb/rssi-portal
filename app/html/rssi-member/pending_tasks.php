<?php
/**
 * Pending tasks engine: reads pending_tasks_sources.php and works out, for the logged-in user,
 * which tasks are waiting and which of them are new since the user last opened the bell.
 * Used by pending_tasks_api.php (the bell) and the portal assistant.
 */
require_once __DIR__ . '/pending_tasks_sources.php';
require_once __DIR__ . '/config/menu_config.php';

const PT_LIST_LIMIT = 30;   // items shown per group (the count is always the full number)

function pt_me()
{
    global $con, $associatenumber, $role, $filterstatus, $position;
    static $me = null;
    if ($me !== null) return $me;
    $id = (string)$associatenumber;
    $r = pg_query_params($con, "SELECT 1 FROM rssimyaccount_members WHERE supervisor = $1 AND filterstatus = 'Active' LIMIT 1", [$id]);
    return $me = [
        'id' => $id,
        'role' => (string)$role,
        'is_admin' => $role === 'Admin' && $filterstatus === 'Active',
        'is_supervisor' => $r && pg_num_rows($r) > 0,
        'active' => $filterstatus === 'Active',
        'position' => (string)($position ?? ''),
    ];
}

/**
 * May this user see the tasks of this source?
 * - 'assigned' => true sources list only tasks addressed to the user (their team, their tickets, their cards...):
 *   normal page access is enough.
 * - Every other source is a shared queue (anyone with the right access may act on it). Those need the user's
 *   role to be given the page explicitly in the Access Panel. A page that is not restricted there (open to
 *   everyone) shows its queue to Admin only, so it doesn't land in every associate's bell.
 */
function pt_page_allowed(array $src, array $me)
{
    if (!empty($src['assigned'])) return MenuConfig::canAccessPage($src['page']);
    $d = MenuConfig::debugPageAccess($src['page']);
    if (!empty($d['has_role_access']) && !empty($d['exists_in_db']) && empty($d['is_public'])) return true;
    return !empty($d['is_public']) && $me['is_admin'];
}

function pt_last_opened()
{
    global $con;
    $r = @pg_query_params($con, "SELECT last_opened_at FROM pending_tasks_seen WHERE associatenumber = $1", [pt_me()['id']]);
    return ($r && pg_num_rows($r) > 0) ? pg_fetch_result($r, 0, 0) : null;
}

function pt_mark_opened()
{
    global $con;
    return @pg_query_params($con, "INSERT INTO pending_tasks_seen (associatenumber, last_opened_at) VALUES ($1, NOW())
        ON CONFLICT (associatenumber) DO UPDATE SET last_opened_at = NOW()", [pt_me()['id']]);
}

/**
 * @param bool $withItems  false = counts only (fast, for the badge)
 * @return array ['total' => n, 'new' => n, 'groups' => [key => [label, icon, count, new, items[]]]]
 */
function pt_collect($withItems = true)
{
    global $con;
    $me = pt_me();
    $out = ['total' => 0, 'new' => 0, 'groups' => []];
    if (!$me['active'] || $me['id'] === '') return $out;   // inactive accounts don't approve anything
    $lastOpened = pt_last_opened();
    $params = [$me['id'], $me['is_admin'] ? 1 : 0, $lastOpened];

    foreach (pt_sources() as $key => $src) {
        try {
            if (!pt_page_allowed($src, $me)) continue;
            if (isset($src['allow']) && !($src['allow'])($me)) continue;
            // Sources worked out in PHP (no single SQL query): 'rows' => fn($me) => [[id, title, subtitle, created_at, when?], ...]
            if (isset($src['rows'])) {
                $list = ($src['rows'])($me);
                if (!$list) continue;
                $lo = $lastOpened ? strtotime($lastOpened) : null;
                $isNew = fn($r) => $lo === null || (!empty($r['created_at']) && strtotime($r['created_at']) > $lo);
                $group = ['label' => $src['label'], 'icon' => $src['icon'], 'count' => count($list),
                    'new' => count(array_filter($list, $isNew)), 'pin' => !empty($src['pin']),
                    'latest' => max(array_map(fn($r) => empty($r['created_at']) ? 0 : strtotime($r['created_at']), $list)), 'items' => []];
                if ($withItems) foreach (array_slice($list, 0, PT_LIST_LIMIT) as $row) {
                    $open = ($src['open'])($row);
                    $group['items'][] = [
                        'key' => $key . ':' . $row['id'], 'title' => (string)$row['title'], 'subtitle' => (string)($row['subtitle'] ?? ''),
                        'when' => $row['when'] ?? (!empty($row['created_at']) ? date('j M, g:i A', strtotime($row['created_at'])) : ''),
                        'is_new' => $isNew($row), 'url' => $open['url'], 'post' => $open['post'] ?? null,
                    ];
                }
                $out['groups'][$key] = $group;
                $out['total'] += $group['count'];
                $out['new'] += $group['new'];
                continue;
            }
            // The outer query references $1/$2/$3 with types, so every source may use any of them (or none)
            $sql = is_callable($src['sql']) ? ($src['sql'])($me) : $src['sql'];
            $base = "SELECT q.*, $1::text AS _me, $2::int AS _adm FROM (" . $sql . ") q";
            $c = @pg_query_params($con, "SELECT COUNT(*) AS n, COUNT(*) FILTER (WHERE $3::timestamp IS NULL OR q.created_at > $3::timestamp) AS fresh, MAX(q.created_at) AS latest FROM ($base) q", $params);
            if (!$c) { error_log("pending task '$key' failed: " . pg_last_error($con)); continue; }
            $cnt = pg_fetch_assoc($c);
            if ((int)$cnt['n'] === 0) continue;
            $group = ['label' => $src['label'], 'icon' => $src['icon'], 'count' => (int)$cnt['n'], 'new' => (int)$cnt['fresh'], 'latest' => $cnt['latest'] ? strtotime($cnt['latest']) : 0, 'items' => []];
            if ($withItems) {
                $rows = @pg_query_params($con, "SELECT q.*, ($3::timestamp IS NULL OR q.created_at > $3::timestamp) AS is_new FROM ($base) q ORDER BY q.created_at DESC NULLS LAST LIMIT " . PT_LIST_LIMIT, $params);
                if ($rows) while ($row = pg_fetch_assoc($rows)) {
                    $open = ($src['open'])($row);
                    $group['items'][] = [
                        'key' => $key . ':' . $row['id'],
                        'title' => (string)$row['title'],
                        'subtitle' => (string)($row['subtitle'] ?? ''),
                        'when' => $row['created_at'] ? date('j M, g:i A', strtotime($row['created_at'])) : '',
                        'is_new' => $row['is_new'] === 't',
                        'url' => $open['url'],
                        'post' => $open['post'] ?? null,
                    ];
                }
            }
            $out['groups'][$key] = $group;
            $out['total'] += $group['count'];
            $out['new'] += $group['new'];
        } catch (Throwable $e) {
            error_log("pending task '$key' error: " . $e->getMessage());
        }
    }
    // Newest first: the group with the most recent task on top (items inside each group are newest first too)
    // Pinned groups (e.g. your own attendance) stay on top
    uasort($out['groups'], fn($a, $b) => [!empty($b['pin']), $b['latest']] <=> [!empty($a['pin']), $a['latest']]);
    return $out;
}
