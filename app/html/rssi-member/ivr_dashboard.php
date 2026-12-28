<?php
/*
 * Online Interview (Virtual Response Center) – review the interview videos applicants record.
 *   One row per application: its latest recording. Waiting = status pending or not yet set.
 *   Review: watch the video, then approve / reject / keep waiting, with a remark.
 *   A decision locks the recording. Only the latest recording of an application can be reviewed; when the
 *   applicant records again, the new one waits for review. Admin can reopen a decision made by mistake (with a reason).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$driveId = function ($url) {
    if (preg_match('~/file/d/([A-Za-z0-9_-]+)~', (string)$url, $m)) return $m[1];
    if (preg_match('~[?&]id=([A-Za-z0-9_-]+)~', (string)$url, $m)) return $m[1];
    return null;
};
$STATUSES = ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected'];
$tone = ['pending' => 'wait', 'approved' => 'ok', 'rejected' => 'bad'];
$isAdmin = ($role ?? '') === 'Admin';
// Is this recording the applicant's latest one? Returns [application_number, status] or null.
$latestOf = function ($id) use ($con) {
    $r = pg_query_params($con, "SELECT v.application_number, COALESCE(NULLIF(v.status, ''), 'pending') AS st FROM vrc v
        WHERE v.id = $1 AND v.id = (SELECT x.id FROM vrc x WHERE x.application_number = v.application_number ORDER BY x.timestamp DESC, x.id DESC LIMIT 1)", [$id]);
    return $r && pg_num_rows($r) ? pg_fetch_row($r) : null;
};
$back = function () {
    $q = array_intersect_key($_GET, array_flip(['tab', 'q', 'from', 'to', 'page']));
    header('Location: ivr_dashboard.php' . ($q ? '?' . http_build_query($q) : ''));
    exit;
};

// ---------- Admin: reopen a decision made by mistake ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reopen') {
    $id = (int)($_POST['id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));
    $cur = $latestOf($id);
    if (!$isAdmin) $_SESSION['ivr_msg'] = ['bad', 'Only Admin can reopen a decision.'];
    elseif ($reason === '') $_SESSION['ivr_msg'] = ['bad', 'Please give the reason for reopening.'];
    elseif (!$cur || $cur[1] === 'pending') $_SESSION['ivr_msg'] = ['bad', 'Only the latest recording with a decision can be reopened.'];
    else {
        $old = pg_fetch_assoc(pg_query_params($con, "SELECT v.status, v.remarks, v.reviewed_on, COALESCE(m.fullname, v.reviewed_by) AS who FROM vrc v LEFT JOIN rssimyaccount_members m ON m.associatenumber = v.reviewed_by WHERE v.id = $1", [$id]));
        $me = pg_fetch_result(pg_query_params($con, "SELECT COALESCE(fullname, $1) FROM rssimyaccount_members WHERE associatenumber = $1", [$associatenumber]), 0, 0) ?: $associatenumber;
        $note = 'Reopened by ' . $me . ' on ' . date('d M Y') . ': ' . $reason . ' | Earlier: ' . ($STATUSES[$old['status']] ?? $old['status']) . ' by ' . $old['who']
            . ($old['reviewed_on'] ? ' on ' . date('d M Y', strtotime($old['reviewed_on'])) : '') . ($old['remarks'] ? ' – "' . $old['remarks'] . '"' : '');
        pg_query_params($con, "UPDATE vrc SET status = 'pending', reviewed_by = NULL, reviewed_on = NULL, remarks = $1 WHERE id = $2", [$note, $id]);
        $_SESSION['ivr_msg'] = ['ok', "Reopened: {$cur[0]} is waiting for review again."];
    }
    $back();
}

// ---------- Save a review ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    $id = (int)($_POST['id'] ?? 0);
    $status = $_POST['status'] ?? '';
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    if (!$id || !isset($STATUSES[$status])) {
        $_SESSION['ivr_msg'] = ['bad', 'Please choose the recording and a status.'];
    } elseif ($status === 'rejected' && $remarks === '') {
        $_SESSION['ivr_msg'] = ['bad', 'Please add a remark saying why it is rejected.'];
    } elseif (!($cur = $latestOf($id))) {
        $_SESSION['ivr_msg'] = ['bad', 'Only the latest recording of an applicant can be reviewed.'];
    } elseif ($cur[1] !== 'pending') {
        $_SESSION['ivr_msg'] = ['bad', "{$cur[0]} is already " . strtolower($STATUSES[$cur[1]] ?? $cur[1]) . '. The decision is locked until the applicant records again.'];
    } else {
        // only a recording that is still waiting can be decided – the WHERE keeps two reviewers from deciding twice
        $r = pg_query_params($con, "UPDATE vrc SET status = $1, reviewed_by = $2, reviewed_on = NOW(), remarks = NULLIF($3, '')
            WHERE id = $4 AND COALESCE(NULLIF(status, ''), 'pending') = 'pending' RETURNING application_number", [$status, $associatenumber, $remarks, $id]);
        $app = $r && pg_num_rows($r) ? pg_fetch_result($r, 0, 0) : null;
        $_SESSION['ivr_msg'] = $app ? ['ok', "Saved: $app is now " . strtolower($STATUSES[$status]) . '.'] : ['bad', 'Someone else decided this recording just now. Nothing was changed.'];
    }
    $back();
}

// ---------- Recordings of one application (JSON, for the review panel) ----------
if (($_GET['ajax'] ?? '') === 'history') {
    header('Content-Type: application/json');
    $rows = pg_fetch_all(pg_query_params($con, "SELECT v.id, v.timestamp, v.status, v.remarks, v.reviewed_on, m.fullname AS reviewer, v.drive_file_link
        FROM vrc v LEFT JOIN rssimyaccount_members m ON m.associatenumber = v.reviewed_by WHERE v.application_number = $1 ORDER BY v.timestamp DESC, v.id DESC", [(string)($_GET['app'] ?? '')])) ?: [];
    echo json_encode(array_map(fn($r) => [
        'id' => (int)$r['id'], 'when' => $r['timestamp'] ? date('d M Y, h:i A', strtotime($r['timestamp'])) : '', 'status' => $r['status'] ?: 'pending',
        'remarks' => $r['remarks'], 'reviewer' => $r['reviewer'], 'reviewed' => $r['reviewed_on'] ? date('d M Y', strtotime($r['reviewed_on'])) : '', 'video' => $driveId($r['drive_file_link']),
    ], $rows));
    exit;
}

// ---------- Filters ----------
$tab = in_array($_GET['tab'] ?? '', ['waiting', 'approved', 'rejected', 'all'], true) ? $_GET['tab'] : 'waiting';
$q = trim((string)($_GET['q'] ?? ''));
$isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d);
// Waiting shows every waiting recording; the other tabs default to the last 3 months.
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : ($tab === 'waiting' ? '' : date('Y-m-d', strtotime('-3 months')));
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$PER = 40;

// latest recording per application
$latest = "SELECT DISTINCT ON (v.application_number) v.*, COALESCE(NULLIF(v.status, ''), 'pending') AS st
           FROM vrc v WHERE COALESCE(v.application_number, '') <> '' ORDER BY v.application_number, v.timestamp DESC";
$p = [];
$w = [];
if ($q !== '') { $p[] = '%' . $q . '%'; $n = count($p); $w[] = "(l.application_number ILIKE \$$n OR CAST(l.id AS TEXT) ILIKE \$$n OR s.applicant_name ILIKE \$$n OR s.email ILIKE \$$n)"; }
if ($from) { $p[] = $from; $w[] = 'l.timestamp::date >= $' . count($p); }
if ($to) { $p[] = $to; $w[] = 'l.timestamp::date <= $' . count($p); }
$base = "FROM ($latest) l LEFT JOIN signup s ON s.application_number = l.application_number LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.reviewed_by"
    . ($w ? ' WHERE ' . implode(' AND ', $w) : '');

$c = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE l.st = 'pending') AS waiting, COUNT(*) FILTER (WHERE l.st = 'approved') AS approved,
        COUNT(*) FILTER (WHERE l.st = 'rejected') AS rejected, COUNT(*) AS total $base", $p)) ?: [];
$tw = ['waiting' => "l.st = 'pending'", 'approved' => "l.st = 'approved'", 'rejected' => "l.st = 'rejected'", 'all' => 'TRUE'][$tab];
$where = $w ? " AND $tw" : " WHERE $tw";
$total = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) $base$where", $p), 0, 0);
$rows = pg_fetch_all(pg_query_params($con, "SELECT l.id, l.application_number, l.timestamp, l.st, l.remarks, l.reviewed_on, l.drive_file_link,
        s.applicant_name, s.email, s.telephone, s.applicant_photo, s.post_select, s.application_status, m.fullname AS reviewer,
        (SELECT COUNT(*) FROM vrc x WHERE x.application_number = l.application_number) AS takes
        $base$where
        ORDER BY " . ($tab === 'waiting' ? 'l.timestamp ASC' : 'l.timestamp DESC') . " LIMIT $PER OFFSET " . (($page - 1) * $PER), $p)) ?: [];
// waiting recordings older than 3 days
$late = (int)pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM ($latest) l WHERE l.st = 'pending' AND l.timestamp < NOW() - INTERVAL '3 days'"), 0, 0);

$msg = $_SESSION['ivr_msg'] ?? null;
unset($_SESSION['ivr_msg']);
$url = fn(array $o) => 'ivr_dashboard.php?' . http_build_query(array_filter(array_merge(['tab' => $tab, 'q' => $q, 'from' => $_GET['from'] ?? '', 'to' => $to], $o), fn($v) => $v !== '' && $v !== null));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .iv-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .iv-tabs { display: flex; gap: 4px; padding: 10px 14px 0; border-bottom: 1px solid var(--rm-line); flex-wrap: wrap; }
        .iv-tab { padding: 8px 12px; font-weight: 600; font-size: .88rem; color: var(--rm-sub); border-bottom: 2px solid transparent; margin-bottom: -1px; text-decoration: none; }
        .iv-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .iv-tab .n { font-weight: 500; background: #f1f3f7; border-radius: 10px; padding: 0 7px; font-size: .74rem; margin-left: 4px; color: var(--rm-sub); }
        .iv-tab.on .n { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .iv-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-bottom: 1px solid var(--rm-line); }
        .iv-bar .form-control { width: auto; }
        table.iv-t { width: 100%; border-collapse: collapse; font-size: .87rem; }
        table.iv-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 12px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.iv-t td { padding: 10px 12px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        table.iv-t tr:hover td { background: #fafcff; }
        .iv-ph { width: 38px; height: 38px; border-radius: 50%; object-fit: cover; background: #eef2f8; display: inline-flex; align-items: center; justify-content: center; color: #8a94a6; flex: none; }
        .iv-sub { font-size: .76rem; color: var(--rm-sub); }
        .iv-mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .8rem; }
        .iv-video { position: relative; width: 100%; aspect-ratio: 16 / 10; background: #0f172a; border-radius: 12px; overflow: hidden; }
        .iv-video iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
        .iv-video .none { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: #94a3b8; }
        .iv-choice { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
        .iv-choice input { display: none; }
        .iv-choice label { border: 1px solid var(--rm-line); border-radius: 10px; padding: 9px; text-align: center; cursor: pointer; font-weight: 600; font-size: .86rem; margin: 0; }
        .iv-choice input:checked + label.a { background: #e6f4ea; border-color: #34a853; color: #146c2e; }
        .iv-choice input:checked + label.r { background: #fde8e8; border-color: #e35d5d; color: #a61b1b; }
        .iv-choice input:checked + label.p { background: #fff4d6; border-color: #e0b341; color: #7a5600; }
        .iv-take { border: 1px solid var(--rm-line); border-radius: 10px; padding: 8px 10px; font-size: .82rem; display: flex; justify-content: space-between; gap: 8px; align-items: center; margin-bottom: 6px; cursor: pointer; }
        .iv-take.on { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .offcanvas.iv-panel { width: min(760px, 100vw); }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats mb-3">
                <a class="rm-stat hl text-decoration-none" href="<?= $h($url(['tab' => 'waiting', 'page' => ''])) ?>"><i class="bi bi-camera-video"></i>
                    <div class="k">Waiting for review</div>
                    <div class="v" style="<?= (int)($c['waiting'] ?? 0) ? 'color:#b45309' : '' ?>"><?= (int)($c['waiting'] ?? 0) ?></div>
                    <div class="n"><?= $late ? $late . ' waiting more than 3 days' : 'oldest shown first' ?></div>
                </a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['tab' => 'approved', 'page' => ''])) ?>"><i class="bi bi-check2-circle"></i>
                    <div class="k">Approved</div><div class="v"><?= (int)($c['approved'] ?? 0) ?></div><div class="n"><?= $from ? 'since ' . date('d M Y', strtotime($from)) : 'all time' ?></div>
                </a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['tab' => 'rejected', 'page' => ''])) ?>"><i class="bi bi-x-circle"></i>
                    <div class="k">Rejected</div><div class="v"><?= (int)($c['rejected'] ?? 0) ?></div><div class="n"><?= $from ? 'since ' . date('d M Y', strtotime($from)) : 'all time' ?></div>
                </a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['tab' => 'all', 'page' => ''])) ?>"><i class="bi bi-collection-play"></i>
                    <div class="k">Applications</div><div class="v"><?= (int)($c['total'] ?? 0) ?></div><div class="n">with a recording</div>
                </a>
            </div>

            <div class="iv-card">
                <div class="iv-tabs">
                    <?php foreach (['waiting' => ['Waiting', 'waiting'], 'approved' => ['Approved', 'approved'], 'rejected' => ['Rejected', 'rejected'], 'all' => ['All', 'total']] as $k => [$label, $ck]): ?>
                        <a class="iv-tab <?= $tab === $k ? 'on' : '' ?>" href="<?= $h($url(['tab' => $k, 'page' => '', 'from' => ''])) ?>"><?= $label ?><span class="n"><?= (int)($c[$ck] ?? 0) ?></span></a>
                    <?php endforeach; ?>
                </div>
                <form method="get" class="iv-bar">
                    <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                    <div class="input-group input-group-sm" style="max-width:340px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="search" class="form-control" name="q" value="<?= $h($q) ?>" placeholder="Name, application number, email or ID"></div>
                    <span class="iv-sub ms-2">Recorded</span>
                    <input type="date" class="form-control form-control-sm" name="from" value="<?= $h($from) ?>" aria-label="From">
                    <span class="iv-sub">to</span>
                    <input type="date" class="form-control form-control-sm" name="to" value="<?= $h($to) ?>" aria-label="To">
                    <button class="btn btn-sm btn-primary">Show</button>
                    <?php if ($q !== '' || !empty($_GET['from']) || $to): ?><a class="btn btn-sm btn-light" href="ivr_dashboard.php?tab=<?= $h($tab) ?>">Clear</a><?php endif; ?>
                    <span class="iv-sub ms-auto"><?= $total ?> application<?= $total === 1 ? '' : 's' ?><?= $tab === 'waiting' ? ' · oldest first' : '' ?></span>
                </form>

                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi <?= $tab === 'waiting' && $q === '' ? 'bi-check2-circle' : 'bi-search' ?>"></i>
                        <?= $tab === 'waiting' && $q === '' && !$from && !$to ? 'No interviews are waiting for review.' : 'No interviews match these filters.' ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="iv-t">
                            <thead><tr><th>Applicant</th><th>Recorded</th><th>Status</th><th>Reviewed</th><th>Remarks</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    $d = ['id' => (int)$r['id'], 'app' => $r['application_number'], 'name' => $r['applicant_name'] ?: '—', 'email' => $r['email'], 'phone' => $r['telephone'],
                                        'post' => $r['post_select'], 'appst' => $r['application_status'], 'status' => $r['st'], 'remarks' => $r['remarks'], 'video' => $driveId($r['drive_file_link']),
                                        'when' => $r['timestamp'] ? date('d M Y, h:i A', strtotime($r['timestamp'])) : '', 'takes' => (int)$r['takes'],
                                        'reviewer' => $r['reviewer'], 'reviewed' => $r['reviewed_on'] ? date('d M Y', strtotime($r['reviewed_on'])) : '']; ?>
                                    <tr data-d="<?= $h(json_encode($d)) ?>">
                                        <td><div class="d-flex align-items-center gap-2">
                                            <?php if ($r['applicant_photo']): ?><img class="iv-ph" src="<?= $h($r['applicant_photo']) ?>" alt="" loading="lazy" onerror="this.outerHTML='<span class=&quot;iv-ph&quot;><i class=&quot;bi bi-person&quot;></i></span>'"><?php else: ?><span class="iv-ph"><i class="bi bi-person"></i></span><?php endif; ?>
                                            <div><div class="fw-semibold"><?= $h($r['applicant_name'] ?: '—') ?></div><div class="iv-sub"><span class="iv-mono"><?= $h($r['application_number']) ?></span><?= $r['post_select'] ? ' · ' . $h($r['post_select']) : '' ?></div></div></div></td>
                                        <td style="white-space:nowrap"><?= $r['timestamp'] ? date('d M Y', strtotime($r['timestamp'])) : '—' ?><div class="iv-sub"><?= $r['timestamp'] ? date('h:i A', strtotime($r['timestamp'])) : '' ?><?= (int)$r['takes'] > 1 ? ' · ' . (int)$r['takes'] . ' recordings' : '' ?></div></td>
                                        <td><span class="rm-pill <?= $tone[$r['st']] ?? 'muted' ?>"><?= $h($STATUSES[$r['st']] ?? ucfirst($r['st'])) ?></span></td>
                                        <td><?php if ($r['reviewed_on']): ?><?= $h($r['reviewer'] ?: '—') ?><div class="iv-sub"><?= date('d M Y', strtotime($r['reviewed_on'])) ?></div><?php else: ?><span class="iv-sub">—</span><?php endif; ?></td>
                                        <td class="iv-sub" style="max-width:260px"><?= $h(mb_strimwidth((string)$r['remarks'], 0, 90, '…')) ?: '—' ?></td>
                                        <td class="text-end"><button type="button" class="btn btn-sm <?= $r['st'] === 'pending' ? 'btn-primary' : 'btn-light' ?> js-review"><i class="bi <?= $r['st'] === 'pending' ? 'bi-play-circle' : 'bi-lock' ?>"></i> <?= $r['st'] === 'pending' ? 'Review' : 'View' ?></button></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total > $PER): $pages = (int)ceil($total / $PER); ?>
                        <div class="d-flex justify-content-between align-items-center p-3">
                            <span class="iv-sub"><?= ($page - 1) * $PER + 1 ?>–<?= min($total, $page * $PER) ?> of <?= $total ?></span>
                            <span class="d-flex gap-1">
                                <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page - 1])) ?>">‹ Previous</a><?php endif; ?>
                                <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page + 1])) ?>">Next ›</a><?php endif; ?>
                            </span>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- Review panel -->
    <div class="offcanvas offcanvas-end iv-panel" tabindex="-1" id="rvPanel" aria-labelledby="rvTitle">
        <div class="offcanvas-header border-bottom">
            <div><h5 class="offcanvas-title mb-0" id="rvTitle"></h5><div class="iv-sub" id="rvSub"></div></div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body">
            <div class="iv-video mb-3" id="rvVideo"></div>
            <div class="row g-3">
                <div class="col-md-7">
                    <div id="rvLocked" hidden></div>
                    <?php if ($isAdmin): ?>
                        <form method="post" id="reopenForm" action="<?= $h($_SERVER['REQUEST_URI']) ?>" hidden class="mt-2">
                            <input type="hidden" name="action" value="reopen"><input type="hidden" name="id" id="roId">
                            <label class="form-label small fw-semibold mb-1" for="roReason">Why reopen? *</label>
                            <textarea class="form-control mb-2" name="reason" id="roReason" rows="2" required maxlength="500" placeholder="e.g. Approved by mistake"></textarea>
                            <div class="d-flex gap-2"><button class="btn btn-sm btn-warning">Reopen for review</button><button type="button" class="btn btn-sm btn-light" id="roCancel">Cancel</button></div>
                        </form>
                    <?php endif; ?>
                    <form method="post" id="rvForm" action="<?= $h($_SERVER['REQUEST_URI']) ?>">
                        <input type="hidden" name="action" value="update_status">
                        <input type="hidden" name="id" id="rvId">
                        <label class="form-label small fw-semibold mb-1">Decision</label>
                        <div class="iv-choice mb-3">
                            <input type="radio" name="status" id="st_a" value="approved"><label for="st_a" class="a"><i class="bi bi-check-lg"></i> Approve</label>
                            <input type="radio" name="status" id="st_r" value="rejected"><label for="st_r" class="r"><i class="bi bi-x-lg"></i> Reject</label>
                            <input type="radio" name="status" id="st_p" value="pending"><label for="st_p" class="p"><i class="bi bi-hourglass"></i> Keep waiting</label>
                        </div>
                        <label class="form-label small fw-semibold mb-1" for="rvRemarks">Remarks <span class="iv-sub" id="rvReq">(optional)</span></label>
                        <textarea class="form-control mb-3" name="remarks" id="rvRemarks" rows="3" maxlength="1000" placeholder="e.g. Clear communication, good subject knowledge"></textarea>
                        <button class="btn btn-primary w-100" id="rvSave"><i class="bi bi-check2"></i> Save review</button>
                    </form>
                </div>
                <div class="col-md-5">
                    <div class="small fw-semibold mb-1">Applicant</div>
                    <div class="iv-sub mb-3" id="rvInfo"></div>
                    <div class="small fw-semibold mb-1">Recordings</div>
                    <div id="rvTakes" class="iv-sub">Loading…</div>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const ST = <?= json_encode($STATUSES) ?>, TONE = <?= json_encode($tone) ?>;
            const panelEl = document.getElementById('rvPanel'), panel = new bootstrap.Offcanvas(panelEl);
            const form = document.getElementById('rvForm');
            const video = id => document.getElementById('rvVideo').innerHTML = id
                ? `<iframe src="https://drive.google.com/file/d/${encodeURIComponent(id)}/preview" allow="autoplay; fullscreen" allowfullscreen></iframe>`
                : '<div class="none"><span><i class="bi bi-camera-video-off"></i> No video link for this recording</span></div>';
            const IS_ADMIN = <?= json_encode($isAdmin) ?>;
            const locked = document.getElementById('rvLocked'), reopen = document.getElementById('reopenForm');
            // latest: is this the applicant's latest recording; t: {status, reviewer, reviewed, remarks}
            const show = (id, t, latest) => {
                const decided = t.status && t.status !== 'pending';
                form.hidden = decided || !latest;
                if (reopen) reopen.hidden = true;
                locked.hidden = !form.hidden;
                if (form.hidden) {
                    locked.innerHTML = `<div class="alert ${t.status === 'approved' ? 'alert-success' : t.status === 'rejected' ? 'alert-danger' : 'alert-light'} mb-0">
                        <div class="fw-semibold"><i class="bi bi-lock"></i> ${decided ? esc(ST[t.status]) + (t.reviewer ? ' by ' + esc(t.reviewer) : '') + (t.reviewed ? ' on ' + esc(t.reviewed) : '') : 'Older recording'}</div>
                        ${t.remarks ? `<div class="small mt-1"><i>“${esc(t.remarks)}”</i></div>` : ''}
                        <div class="small mt-1 text-muted">${latest ? 'This decision is locked. It opens again when the applicant records a new video.' : 'The applicant recorded again after this one, so only the latest recording can be reviewed.'}</div>
                        ${IS_ADMIN && latest && decided ? '<button type="button" class="btn btn-link btn-sm p-0 mt-1" id="roOpen">Reopen (Admin)</button>' : ''}</div>`;
                    const o = document.getElementById('roOpen');
                    if (o) o.onclick = () => { reopen.hidden = false; document.getElementById('roId').value = id; document.getElementById('roReason').value = ''; document.getElementById('roReason').focus(); };
                } else pick(id, t.status, t.remarks);
            };
            document.getElementById('roCancel')?.addEventListener('click', () => reopen.hidden = true);
            const pick = (id, status, remarks) => {
                document.getElementById('rvId').value = id;
                form.querySelectorAll('[name=status]').forEach(r => r.checked = r.value === (status === 'pending' ? '' : status));
                document.getElementById('rvRemarks').value = remarks || '';
                reqSync();
            };
            const reqSync = () => {
                const rej = form.querySelector('[name=status]:checked')?.value === 'rejected';
                document.getElementById('rvReq').textContent = rej ? '(needed for a rejection)' : '(optional)';
                document.getElementById('rvRemarks').required = rej;
            };
            form.addEventListener('change', reqSync);
            form.addEventListener('submit', e => {
                if (!form.querySelector('[name=status]:checked')) { e.preventDefault(); alert('Please choose Approve, Reject or Keep waiting.'); return; }
                const b = document.getElementById('rvSave'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
            panelEl.addEventListener('hidden.bs.offcanvas', () => document.getElementById('rvVideo').innerHTML = '');

            document.querySelectorAll('.js-review').forEach(b => b.addEventListener('click', () => {
                const d = JSON.parse(b.closest('tr').dataset.d);
                document.getElementById('rvTitle').textContent = d.name;
                document.getElementById('rvSub').innerHTML = `<span class="iv-mono">${esc(d.app)}</span> · recorded ${esc(d.when)}`;
                document.getElementById('rvInfo').innerHTML = [d.post && `Applied for: ${esc(d.post)}`, d.email && `<i class="bi bi-envelope"></i> ${esc(d.email)}`, d.phone && `<i class="bi bi-telephone"></i> ${esc(d.phone)}`, d.appst && `Application: ${esc(d.appst)}`].filter(Boolean).join('<br>') || '—';
                video(d.video); show(d.id, d, true);
                const box = document.getElementById('rvTakes'); box.textContent = 'Loading…';
                panel.show();
                fetch('ivr_dashboard.php?ajax=history&app=' + encodeURIComponent(d.app)).then(r => r.json()).then(list => {
                    box.innerHTML = list.map((t, i) => `<div class="iv-take ${t.id === d.id ? 'on' : ''}" data-i="${i}"><span><b>${esc(t.when)}</b>${i === 0 ? ' <span class="rm-pill info">latest</span>' : ''}<br>${t.reviewer ? 'by ' + esc(t.reviewer) + (t.reviewed ? ', ' + esc(t.reviewed) : '') : 'not reviewed'}${t.remarks ? '<br><i>“' + esc(t.remarks) + '”</i>' : ''}</span><span class="rm-pill ${TONE[t.status] || 'muted'}">${esc(ST[t.status] || t.status)}</span></div>`).join('') || '—';
                    box.querySelectorAll('.iv-take').forEach(el => el.onclick = () => {
                        const t = list[+el.dataset.i];
                        box.querySelectorAll('.iv-take').forEach(x => x.classList.toggle('on', x === el));
                        video(t.video); show(t.id, t, +el.dataset.i === 0);
                    });
                }).catch(() => box.textContent = 'Could not load the recordings.');
            }));
        })();
    </script>
</body>

</html>
