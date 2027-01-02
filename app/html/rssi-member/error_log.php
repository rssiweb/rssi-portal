<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Error log (Admin, or roles given it in the Access Panel): errors from every portal, recorded by util/error_logger.php (table: migrations/app_error_log.sql).
 * Pick a day or a range; open an entry to see who hit it, where and how often. Mark it fixed or "not an issue"
 * (kept, hidden from Open), or delete it. An error marked fixed that happens again comes back as Open ("seen again").
 */
// Who may open it: Admin, or a role given this page in the Access Panel (an unregistered page stays Admin-only)
require_once __DIR__ . '/config/menu_config.php';
$registered = (function () use ($con) {
    $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['error_log.php']);
    return $r && pg_num_rows($r) > 0;
})();
if (($role ?? '') !== 'Admin' && !($registered && class_exists('MenuConfig') && MenuConfig::canAccessPage('error_log.php'))) {
    http_response_code(403);
    exit('You do not have access to the error log.');
}
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$hasTable = ($t = pg_query($con, "SELECT to_regclass('app_error_log') IS NOT NULL")) && pg_fetch_result($t, 0, 0) === 't';
$PORTALS = ['member' => 'Member', 'student' => 'Student', 'tap' => 'TAP', 'iexplore' => 'iExplore', 'public' => 'Public', 'cli' => 'Scheduled job'];
$KINDS = ['fatal' => ['Crash', 'bad'], 'exception' => ['Exception', 'bad'], 'database' => ['Database', 'wait'], 'warning' => ['Warning', 'muted']];
$STATUS = ['open' => ['Open', 'bad'], 'fixed' => ['Fixed', 'ok'], 'ignored' => ['Not an issue', 'muted']];

// ---------------------------------------------------------------- Actions (one entry or the ticked ones)
if ($hasTable && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $act = $_POST['act'] ?? '';
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
    if ($act === 'detail') {
        $id = (int)($_POST['id'] ?? 0);
        $e = pg_fetch_assoc(pg_query_params($con, "SELECT l.*, COALESCE(m.fullname, l.status_by) AS status_by_name FROM app_error_log l
                                                    LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.status_by WHERE l.id = $1", [$id]));
        if (!$e) { echo json_encode(['ok' => false, 'message' => 'This entry no longer exists.']); exit; }
        $hits = pg_fetch_all(pg_query_params($con, "SELECT TO_CHAR(at, 'DD Mon HH24:MI:SS') AS at, user_id, user_name, url, method FROM app_error_hits WHERE error_id = $1 ORDER BY at DESC LIMIT 50", [$id])) ?: [];
        $days = pg_fetch_all(pg_query_params($con, "SELECT id, TO_CHAR(day, 'DD Mon YYYY') AS day, seen_count, status FROM app_error_log WHERE fingerprint = $1 AND id <> $2 ORDER BY day DESC LIMIT 15", [$e['fingerprint'], $id])) ?: [];
        $users = pg_fetch_result(pg_query_params($con, "SELECT COUNT(DISTINCT COALESCE(user_id, ip)) FROM app_error_hits WHERE error_id = $1", [$id]), 0, 0);
        echo json_encode(['ok' => true, 'e' => $e, 'hits' => $hits, 'days' => $days, 'users' => (int)$users]);
        exit;
    }
    if (!$ids) { echo json_encode(['ok' => false, 'message' => 'Choose at least one entry.']); exit; }
    $arr = '{' . implode(',', $ids) . '}';
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500);
    if ($act === 'fixed' || $act === 'ignored' || $act === 'open') {
        $r = pg_query_params($con, "UPDATE app_error_log SET status = $1, status_by = $2, status_at = NOW(), status_note = NULLIF($3, ''),
                                           reopened = CASE WHEN $1 = 'open' THEN reopened ELSE FALSE END WHERE id = ANY($4::bigint[])",
            [$act, (string)$associatenumber, $note, $arr]);
        $n = $r ? pg_affected_rows($r) : 0;
        echo json_encode(['ok' => (bool)$r, 'message' => $n . ' entr' . ($n === 1 ? 'y' : 'ies') . ' ' . ['fixed' => 'marked fixed', 'ignored' => 'marked not an issue', 'open' => 'opened again'][$act] . '.']);
        exit;
    }
    if ($act === 'delete') {
        $r = pg_query_params($con, "DELETE FROM app_error_log WHERE id = ANY($1::bigint[])", [$arr]);
        $n = $r ? pg_affected_rows($r) : 0;
        echo json_encode(['ok' => (bool)$r, 'message' => $n . ' entr' . ($n === 1 ? 'y' : 'ies') . ' deleted.']);
        exit;
    }
    echo json_encode(['ok' => false, 'message' => 'Unknown action.']);
    exit;
}

// ---------------------------------------------------------------- Filters
$today = date('Y-m-d');
$okDate = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime($v) ? $v : null;
$from = $okDate($_GET['from'] ?? '') ?? $today;
$to = $okDate($_GET['to'] ?? '') ?? $from;
// ?id=<entry> (the link in an alert email): show that entry's day, all statuses, and open it
$openId = 0;
if ($hasTable && ctype_digit((string)($_GET['id'] ?? ''))) {
    $dr = pg_query_params($con, "SELECT day FROM app_error_log WHERE id = $1", [(int)$_GET['id']]);
    if ($dr && pg_num_rows($dr)) { $openId = (int)$_GET['id']; $from = $to = (string)pg_fetch_result($dr, 0, 0); $_GET['status'] = 'all'; }
}
if ($to < $from) [$from, $to] = [$to, $from];
$portal = array_key_exists($_GET['portal'] ?? '', $PORTALS) ? $_GET['portal'] : '';
$kind = array_key_exists($_GET['kind'] ?? '', $KINDS) ? $_GET['kind'] : '';
$status = in_array($_GET['status'] ?? '', ['open', 'fixed', 'ignored', 'all'], true) ? $_GET['status'] : 'open';
$q = trim((string)($_GET['q'] ?? ''));
$qs = function (array $x = []) use ($from, $to, $portal, $kind, $status, $q) {
    $a = array_filter(array_merge(['from' => $from, 'to' => $to, 'portal' => $portal, 'kind' => $kind, 'status' => $status, 'q' => $q], $x), fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($a);
};

$rows = []; $counts = ['open' => 0, 'fixed' => 0, 'ignored' => 0, 'all' => 0]; $stats = ['errors' => 0, 'hits' => 0, 'pages' => 0, 'users' => 0];
if ($hasTable) {
    $w = ['l.day BETWEEN $1 AND $2']; $p = [$from, $to];
    if ($portal !== '') { $p[] = $portal; $w[] = 'l.portal = $' . count($p); }
    if ($kind !== '') { $p[] = $kind; $w[] = 'l.kind = $' . count($p); }
    if ($q !== '') { $p[] = '%' . $q . '%'; $w[] = '(l.message ILIKE $' . count($p) . ' OR l.page ILIKE $' . count($p) . ' OR l.user_id ILIKE $' . count($p) . ' OR l.user_name ILIKE $' . count($p) . ')'; }
    $where = implode(' AND ', $w);
    $c = pg_query_params($con, "SELECT l.status, COUNT(*) FROM app_error_log l WHERE $where GROUP BY l.status", $p);
    while ($c && ($x = pg_fetch_row($c))) { $counts[$x[0]] = (int)$x[1]; $counts['all'] += (int)$x[1]; }
    $s = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) AS errors, COALESCE(SUM(seen_count), 0) AS hits, COUNT(DISTINCT page) AS pages,
                                                      (SELECT COUNT(DISTINCT COALESCE(h.user_id, h.ip)) FROM app_error_hits h JOIN app_error_log l ON l.id = h.error_id WHERE $where AND l.status = 'open') AS users
                                               FROM app_error_log l WHERE $where AND l.status = 'open'", $p));
    if ($s) $stats = $s;
    $p2 = $p;
    $ws = $where;
    if ($status !== 'all') { $p2[] = $status; $ws .= ' AND l.status = $' . count($p2); }
    $r = pg_query_params($con, "SELECT l.id, l.day, TO_CHAR(l.last_seen, 'DD Mon HH24:MI') AS last_seen, TO_CHAR(l.first_seen, 'HH24:MI') AS first_time,
                                       l.portal, l.page, l.kind, l.message, l.file, l.line, l.seen_count, l.status, l.reopened,
                                       l.user_id, l.user_name, (SELECT COUNT(DISTINCT COALESCE(h.user_id, h.ip)) FROM app_error_hits h WHERE h.error_id = l.id) AS users
                                FROM app_error_log l WHERE $ws
                                ORDER BY (l.kind IN ('fatal', 'exception')) DESC, l.last_seen DESC LIMIT 500", $p2);
    $rows = $r ? (pg_fetch_all($r) ?: []) : [];
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .el-msg { font-family: ui-monospace, Consolas, monospace; font-size: .8rem; color: #3c4043; word-break: break-word; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .el-row { cursor: pointer; }
        .el-row.on td { background: #f2f6fe !important; }
        .el-page { font-weight: 600; font-size: .84rem; word-break: break-all; }
        .el-pre { background: #f8f9fb; border: 1px solid var(--rm-line); border-radius: 8px; padding: 10px; font: .78rem/1.45 ui-monospace, Consolas, monospace; white-space: pre-wrap; word-break: break-word; max-height: 260px; overflow: auto; margin: 0; }
        .el-filters { display: grid; grid-template-columns: 150px 150px 150px 150px minmax(0, 1fr) auto; gap: 10px; align-items: end; padding: 12px 16px; }
        @media (max-width: 991px) { .el-filters { grid-template-columns: 1fr 1fr; } }
        .el-quick a { font-size: .76rem; margin-right: 8px; }
        .el-skel { height: 12px; border-radius: 6px; margin: 9px 0; background: linear-gradient(90deg, #eef0f3 25%, #f7f8fa 50%, #eef0f3 75%); background-size: 200% 100%; animation: elsk 1.2s infinite; }
        @keyframes elsk { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Error log</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item active">Error log</li></ol></nav>
        </div>

        <section class="section">
            <?php $canSettings = ($role ?? '') === 'Admin' || ((function () use ($con) { $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['error_log_settings.php']); return $r && pg_num_rows($r) > 0; })() && MenuConfig::canAccessPage('error_log_settings.php'));
            if ($canSettings): ?><div class="d-flex justify-content-end mb-2"><a href="error_log_settings.php" class="btn btn-sm btn-light"><i class="bi bi-bell"></i> Email alerts</a></div><?php endif; ?>
            <?php if (!$hasTable): ?>
                <div class="alert alert-warning">Please run <code>migrations/app_error_log.sql</code> first. Errors are recorded from then on.</div>
            <?php else: ?>
                <div class="rm-stats mb-3">
                    <div class="rm-stat<?= (int)$stats['errors'] ? ' hl' : '' ?>"><i class="bi bi-bug"></i><div class="k">Open errors</div><div class="v"><?= (int)$stats['errors'] ?></div><div class="n">in the chosen dates</div></div>
                    <div class="rm-stat"><i class="bi bi-arrow-repeat"></i><div class="k">Times they happened</div><div class="v"><?= number_format((int)$stats['hits']) ?></div><div class="n">repeats counted once a row</div></div>
                    <div class="rm-stat"><i class="bi bi-file-earmark-code"></i><div class="k">Pages affected</div><div class="v"><?= (int)$stats['pages'] ?></div><div class="n">with open errors</div></div>
                    <div class="rm-stat"><i class="bi bi-people"></i><div class="k">People affected</div><div class="v"><?= (int)$stats['users'] ?></div><div class="n">signed-in users and visitors</div></div>
                </div>

                <div class="ui-card mb-3">
                    <form method="get" class="el-filters">
                        <input type="hidden" name="status" value="<?= $h($status) ?>">
                        <div><label class="form-label">From</label><input type="date" name="from" class="form-control form-control-sm" value="<?= $h($from) ?>" max="<?= $today ?>"></div>
                        <div><label class="form-label">To</label><input type="date" name="to" class="form-control form-control-sm" value="<?= $h($to) ?>" max="<?= $today ?>"></div>
                        <div><label class="form-label">Portal</label><select name="portal" class="form-select form-select-sm"><option value="">All portals</option><?php foreach ($PORTALS as $k => $v): ?><option value="<?= $k ?>" <?= $portal === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label">Type</label><select name="kind" class="form-select form-select-sm"><option value="">All types</option><?php foreach ($KINDS as $k => $v): ?><option value="<?= $k ?>" <?= $kind === $k ? 'selected' : '' ?>><?= $v[0] ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label">Search</label><input type="search" name="q" class="form-control form-control-sm" value="<?= $h($q) ?>" placeholder="Message, page or user"></div>
                        <div><button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Show</button></div>
                    </form>
                    <div class="px-3 pb-2 el-quick ui-sub">Quick:
                        <a href="<?= $h($qs(['from' => $today, 'to' => $today])) ?>">Today</a>
                        <a href="<?= $h($qs(['from' => date('Y-m-d', strtotime('-1 day')), 'to' => date('Y-m-d', strtotime('-1 day'))])) ?>">Yesterday</a>
                        <a href="<?= $h($qs(['from' => date('Y-m-d', strtotime('-6 days')), 'to' => $today])) ?>">Last 7 days</a>
                        <a href="<?= $h($qs(['from' => date('Y-m-d', strtotime('-29 days')), 'to' => $today])) ?>">Last 30 days</a>
                        · Kept for 90 days.
                    </div>
                </div>

                <div class="ui-card">
                    <div class="ui-tabs">
                        <?php foreach (['open' => 'Open', 'fixed' => 'Fixed', 'ignored' => 'Not an issue', 'all' => 'All'] as $k => $t): ?>
                            <a href="<?= $h($qs(['status' => $k])) ?>" class="<?= $status === $k ? 'on' : '' ?>"><?= $t ?><span class="cnt"><?= $counts[$k] ?></span></a>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$rows): ?>
                        <div class="rm-empty py-5"><i class="bi bi-check2-circle"></i><?= $status === 'open' ? 'No open errors' : 'Nothing here' ?> for <?= $h($from === $to ? date('d M Y', strtotime($from)) : date('d M', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))) ?>.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="ui-t">
                                <thead><tr><th style="width:34px"><input type="checkbox" class="form-check-input" id="elAll" aria-label="Select all"></th><th>Last seen</th><th>Page</th><th>Error</th><th>Who</th><th class="num">Times</th><th>Status</th></tr></thead>
                                <tbody>
                                    <?php foreach ($rows as $r): [$kl, $kt] = $KINDS[$r['kind']] ?? [$r['kind'], 'muted']; [$sl, $st] = $STATUS[$r['status']] ?? [$r['status'], 'muted']; ?>
                                        <tr class="el-row" data-id="<?= (int)$r['id'] ?>">
                                            <td onclick="event.stopPropagation()"><input type="checkbox" class="form-check-input el-pick" value="<?= (int)$r['id'] ?>" aria-label="Select"></td>
                                            <td style="white-space:nowrap"><?= $h($r['last_seen']) ?><div class="ui-sub">first <?= $h($r['first_time']) ?></div></td>
                                            <td><div class="el-page"><?= $h($r['page']) ?></div><span class="rm-pill info" style="font-size:.68rem"><?= $h($PORTALS[$r['portal']] ?? $r['portal']) ?></span></td>
                                            <td style="max-width:460px"><span class="rm-pill <?= $kt ?>" style="font-size:.68rem"><?= $h($kl) ?></span><?= $r['reopened'] === 't' ? ' <span class="rm-pill wait" style="font-size:.68rem" title="It was marked fixed and happened again">Seen again</span>' : '' ?>
                                                <div class="el-msg mt-1"><?= $h($r['message']) ?></div>
                                                <?php if ($r['file']): ?><div class="ui-sub"><?= $h($r['file']) ?>:<?= (int)$r['line'] ?></div><?php endif; ?></td>
                                            <td><?= $r['user_id'] ? $h($r['user_name'] ?: $r['user_id']) . '<div class="ui-sub">' . $h($r['user_id']) . '</div>' : '<span class="ui-sub">Not signed in</span>' ?><?= (int)$r['users'] > 1 ? '<div class="ui-sub">+' . ((int)$r['users'] - 1) . ' more</div>' : '' ?></td>
                                            <td class="num"><b><?= (int)$r['seen_count'] ?></b></td>
                                            <td><span class="rm-pill <?= $st ?>"><?= $h($sl) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (count($rows) >= 500): ?><div class="ui-sub p-3">Showing the first 500. Narrow the dates or filters to see the rest.</div><?php endif; ?>
                        <div class="ui-sel" id="elSel">
                            <b><span id="elN">0</span> selected</b>
                            <button type="button" class="btn btn-sm btn-light" data-bulk="fixed"><i class="bi bi-check2"></i> Mark fixed</button>
                            <button type="button" class="btn btn-sm btn-light" data-bulk="ignored"><i class="bi bi-eye-slash"></i> Not an issue</button>
                            <?php if ($status !== 'open'): ?><button type="button" class="btn btn-sm btn-light" data-bulk="open"><i class="bi bi-arrow-counterclockwise"></i> Open again</button><?php endif; ?>
                            <button type="button" class="btn btn-sm btn-danger" data-bulk="delete"><i class="bi bi-trash"></i> Delete</button>
                            <button type="button" class="btn btn-sm btn-link text-white ms-auto" id="elClear">Clear</button>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Entry details -->
    <div class="offcanvas offcanvas-end ui-side" tabindex="-1" id="elSide">
        <div class="offcanvas-header border-bottom"><h5 class="offcanvas-title">Error details</h5><button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button></div>
        <div class="offcanvas-body" id="elBody"></div>
        <div class="border-top p-3 d-flex gap-2 flex-wrap" id="elActs"></div>
    </div>

    <!-- Confirm (fixed / not an issue / delete) -->
    <div class="modal fade" id="elModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="elForm">
                <div class="modal-header"><h5 class="modal-title" id="elMTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <p id="elMText" class="mb-2"></p>
                    <div id="elNoteBox"><label class="form-label small fw-semibold">Note <span class="text-muted fw-normal">(optional)</span></label>
                        <input class="form-control form-control-sm" name="note" maxlength="500" placeholder="e.g. Fixed the query in technical_interview.php"></div>
                    <div class="small text-danger mt-2" id="elMErr"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button><button class="btn btn-sm" id="elMGo"></button></div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const KINDS = <?= json_encode(array_map(fn($k) => $k[0], $KINDS)) ?>, STATUS = <?= json_encode(array_map(fn($s) => $s[0], $STATUS)) ?>, PORTALS = <?= json_encode($PORTALS) ?>;
            const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const spin = '<span class="spinner-border spinner-border-sm me-1"></span>';
            const post = data => { const fd = new FormData(); Object.entries(data).forEach(([k, v]) => [].concat(v).forEach(x => fd.append(k, x))); return fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()); };
            const side = document.getElementById('elSide') && bootstrap.Offcanvas.getOrCreateInstance('#elSide');
            const modal = bootstrap.Modal.getOrCreateInstance('#elModal');
            const picks = [...document.querySelectorAll('.el-pick')], sel = document.getElementById('elSel');
            const sync = () => { const n = picks.filter(c => c.checked).length; if (sel) { sel.classList.toggle('show', n > 0); document.getElementById('elN').textContent = n; } const a = document.getElementById('elAll'); if (a) a.checked = n && n === picks.length; };
            picks.forEach(c => c.addEventListener('change', sync));
            document.getElementById('elAll')?.addEventListener('change', e => { picks.forEach(c => c.checked = e.target.checked); sync(); });
            document.getElementById('elClear')?.addEventListener('click', () => { picks.forEach(c => c.checked = false); sync(); });

            // ---- confirm and run an action
            let pending = null;
            const ask = (act, ids, label) => {
                pending = { act, ids };
                const n = ids.length, what = label || (n + ' entr' + (n === 1 ? 'y' : 'ies'));
                const cfg = {
                    fixed: ['Mark as fixed', `Mark ${what} as fixed? If the same error happens again it comes back as Open.`, 'btn-success', 'Mark fixed'],
                    ignored: ['Not an issue', `Mark ${what} as not an issue? It is kept but hidden from Open.`, 'btn-secondary', 'Not an issue'],
                    open: ['Open again', `Open ${what} again?`, 'btn-primary', 'Open again'],
                    delete: ['Delete', `Delete ${what} for good? This can't be undone. If it happens again it is recorded as new.`, 'btn-danger', 'Delete'],
                }[act];
                document.getElementById('elMTitle').textContent = cfg[0];
                document.getElementById('elMText').textContent = cfg[1];
                document.getElementById('elNoteBox').style.display = (act === 'fixed' || act === 'ignored') ? '' : 'none';
                document.getElementById('elMErr').textContent = '';
                const go = document.getElementById('elMGo'); go.className = 'btn btn-sm ' + cfg[2]; go.textContent = cfg[3]; go.disabled = false;
                document.querySelector('#elForm [name=note]').value = '';
                modal.show();
            };
            document.getElementById('elForm').addEventListener('submit', e => {
                e.preventDefault();
                if (!pending) return;
                const go = document.getElementById('elMGo'), old = go.textContent;
                go.disabled = true; go.innerHTML = spin + 'Saving…';
                post({ act: pending.act, ids: pending.ids, note: document.querySelector('#elForm [name=note]').value })
                    .then(j => { if (!j.ok) throw new Error(j.message || 'Could not save.'); location.reload(); })
                    .catch(err => { document.getElementById('elMErr').textContent = err.message || 'Could not save – check the connection.'; go.disabled = false; go.textContent = old; });
            });
            document.querySelectorAll('[data-bulk]').forEach(b => b.addEventListener('click', () => ask(b.dataset.bulk, picks.filter(c => c.checked).map(c => c.value))));

            // ---- details
            document.querySelectorAll('.el-row').forEach(tr => tr.addEventListener('click', () => {
                document.querySelectorAll('.el-row.on').forEach(x => x.classList.remove('on')); tr.classList.add('on');
                const body = document.getElementById('elBody'), acts = document.getElementById('elActs');
                body.innerHTML = '<div class="el-skel" style="width:50%"></div><div class="el-skel"></div><div class="el-skel" style="width:80%"></div><div class="el-skel" style="height:90px"></div>';
                acts.innerHTML = '';
                side.show();
                post({ act: 'detail', id: tr.dataset.id }).then(j => {
                    if (!j.ok) { body.innerHTML = '<div class="text-danger">' + esc(j.message) + '</div>'; return; }
                    const e = j.e, st = e.status;
                    body.innerHTML = `
                        <div class="mb-2"><span class="rm-pill ${st === 'open' ? 'bad' : (st === 'fixed' ? 'ok' : 'muted')}">${esc(STATUS[st] || st)}</span> <span class="rm-pill info">${esc(PORTALS[e.portal] || e.portal)}</span> <span class="rm-pill muted">${esc(KINDS[e.kind] || e.kind)}</span>${e.reopened === 't' ? ' <span class="rm-pill wait">Seen again after fixed</span>' : ''}</div>
                        <pre class="el-pre mb-3">${esc(e.message)}</pre>
                        <dl class="ui-dl">
                            <dt>Page</dt><dd>${esc(e.page)}</dd>
                            <dt>Where</dt><dd>${e.file ? esc(e.file) + ':' + esc(e.line) : '–'}</dd>
                            <dt>Last URL</dt><dd>${esc(e.method)} ${esc(e.url)}</dd>
                            ${e.post_fields ? `<dt>Form fields</dt><dd class="ui-sub">${esc(e.post_fields)}</dd>` : ''}
                            <dt>Times</dt><dd><b>${esc(e.seen_count)}</b> on ${esc(e.day)} · ${j.users} ${j.users === 1 ? 'person' : 'people'}</dd>
                            <dt>First / last</dt><dd>${esc(String(e.first_seen).slice(11, 19))} – ${esc(String(e.last_seen).slice(11, 19))}</dd>
                            ${e.status_at ? `<dt>${esc(STATUS[st] || st)}</dt><dd>by ${esc(e.status_by_name || e.status_by)} on ${esc(String(e.status_at).slice(0, 16))}${e.status_note ? '<div class="ui-sub">' + esc(e.status_note) + '</div>' : ''}</dd>` : ''}
                        </dl>
                        <div class="ui-sec">Who hit it</div>
                        ${j.hits.length ? '<table class="ui-t"><tbody>' + j.hits.map(x => `<tr><td style="white-space:nowrap">${esc(x.at)}</td><td>${x.user_id ? esc(x.user_name || x.user_id) + '<div class="ui-sub">' + esc(x.user_id) + '</div>' : '<span class="ui-sub">Not signed in</span>'}</td><td class="ui-sub" style="word-break:break-all">${esc(x.method)} ${esc(x.url)}</td></tr>`).join('') + '</tbody></table>' : '<div class="ui-sub">No details kept.</div>'}
                        ${j.days.length ? '<div class="ui-sec">Same error on other days</div>' + j.days.map(d => `<div class="ui-sub">${esc(d.day)} · ${esc(d.seen_count)} times · ${esc(STATUS[d.status] || d.status)}</div>`).join('') : ''}
                        ${e.trace ? '<div class="ui-sec">Trace</div><pre class="el-pre">' + esc(e.trace) + '</pre>' : ''}`;
                    const label = 'this error';
                    const btn = (act, cls, icon, text) => `<button type="button" class="btn btn-sm ${cls}" data-act="${act}"><i class="bi ${icon}"></i> ${text}</button>`;
                    acts.innerHTML = (st !== 'fixed' ? btn('fixed', 'btn-success', 'bi-check2', 'Mark fixed') : '') + (st !== 'ignored' ? btn('ignored', 'btn-light', 'bi-eye-slash', 'Not an issue') : '') +
                        (st !== 'open' ? btn('open', 'btn-light', 'bi-arrow-counterclockwise', 'Open again') : '') + btn('delete', 'btn-outline-danger ms-auto', 'bi-trash', 'Delete');
                    acts.querySelectorAll('[data-act]').forEach(b => b.addEventListener('click', () => ask(b.dataset.act, [e.id], label)));
                }).catch(() => { body.innerHTML = '<div class="text-danger">Could not load the details – check the connection.</div>'; });
            }));
            // opened from an alert email (?id=…)
            const want = <?= (int)$openId ?>;
            if (want) { const tr = document.querySelector('.el-row[data-id="' + want + '"]'); if (tr) { tr.scrollIntoView({ block: 'center' }); tr.click(); } }
        })();
    </script>
</body>

</html>
