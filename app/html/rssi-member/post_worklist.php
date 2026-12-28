<?php
/*
 * Post worklist – posts (events table) waiting for review before they show on the portal / website.
 * Approve or reject from the card; a post can only be decided once (reviewer = you, saved by the server).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/ui_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$hasDel = @pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'events' AND column_name = 'deleted_at'"), 0, 0) > 0;

// ---------- Remove an approved post (soft delete) / restore it ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['form-type'] ?? '', ['post_remove', 'post_restore'], true)) {
    header('Content-Type: application/json');
    $id = (int)($_POST['event_id'] ?? 0);
    if (!$hasDel) { echo json_encode(['success' => false, 'message' => 'Please run migrations/events_soft_delete.sql first.']); exit; }
    if ($_POST['form-type'] === 'post_remove') {
        $why = trim((string)($_POST['reason'] ?? ''));
        if ($why === '') { echo json_encode(['success' => false, 'message' => 'Please give a reason.']); exit; }
        $r = pg_query_params($con, "UPDATE events SET review_status = 'Deleted', deleted_at = NOW(), deleted_by = $1, delete_reason = $2 WHERE event_id = $3 AND review_status = 'Approved'", [$associatenumber, $why, $id]);
        $ok = $r && pg_affected_rows($r) === 1;
        echo json_encode(['success' => $ok, 'message' => $ok ? 'Post removed. It no longer shows anywhere; you can restore it from the Removed tab.' : 'Only an approved post can be removed. Refresh the page.']);
    } else {
        $r = pg_query_params($con, "UPDATE events SET review_status = 'Approved', deleted_at = NULL, deleted_by = NULL, delete_reason = NULL WHERE event_id = $1 AND review_status = 'Deleted'", [$id]);
        $ok = $r && pg_affected_rows($r) === 1;
        echo json_encode(['success' => $ok, 'message' => $ok ? 'Post restored and shown again.' : 'This post is not in the Removed list. Refresh the page.']);
    }
    exit;
}

// ---------- Review ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'post_review') {
    header('Content-Type: application/json');
    $id = (int)($_POST['event_id'] ?? 0);
    $st = in_array($_POST['review_status'] ?? '', ['Approved', 'Rejected'], true) ? $_POST['review_status'] : '';
    if (!$id || !$st) { echo json_encode(['success' => false, 'message' => 'Choose approve or reject.']); exit; }
    $r = pg_query_params($con, "UPDATE events SET review_status = $1, reviewed_by = $2, reviewed_at = NOW() WHERE event_id = $3 AND review_status IS NULL", [$st, $associatenumber, $id]);
    echo json_encode($r && pg_affected_rows($r) === 1
        ? ['success' => true, 'message' => 'Post ' . strtolower($st) . '.']
        : ['success' => false, 'message' => 'This post was already reviewed. Refresh the page to see the latest.']);
    exit;
}

// ---------- Data ----------
$tab = in_array($_GET['tab'] ?? '', ['waiting', 'Approved', 'Rejected', 'Deleted'], true) ? $_GET['tab'] : 'waiting';
$isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d);
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');

$base = "SELECT e.*, ie.event_name AS internal_event_name, c.fullname AS created_by_name, rv.fullname AS reviewed_by_name, ol.name AS event_location_name
    FROM events e
    LEFT JOIN internal_events ie ON ie.id = e.event_name_id::integer
    LEFT JOIN rssimyaccount_members c ON c.associatenumber = e.created_by
    LEFT JOIN rssimyaccount_members rv ON rv.associatenumber = e.reviewed_by
    LEFT JOIN office_locations ol ON ol.id = e.event_location" . ($hasDel ? " LEFT JOIN rssimyaccount_members dl ON dl.associatenumber = e.deleted_by" : '');
if ($hasDel) $base = str_replace('SELECT e.*,', 'SELECT e.*, dl.fullname AS deleted_by_name,', $base);
$posts = $tab === 'waiting'
    ? (pg_fetch_all(pg_query($con, "$base WHERE e.review_status IS NULL ORDER BY e.created_at")) ?: [])
    : ($tab === 'Deleted'
        ? (pg_fetch_all(pg_query($con, "$base WHERE e.review_status = 'Deleted' ORDER BY " . ($hasDel ? 'e.deleted_at DESC NULLS LAST' : 'e.created_at DESC') . " LIMIT 200")) ?: [])
        : (pg_fetch_all(pg_query_params($con, "$base WHERE e.review_status = $1 AND e.created_at >= $2::date AND e.created_at < $3::date + 1 ORDER BY e.created_at DESC", [$tab, $from, $to])) ?: []));
$cnt = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE review_status IS NULL) AS waiting,
    COUNT(*) FILTER (WHERE review_status = 'Approved' AND created_at >= $1::date AND created_at < $2::date + 1) AS approved,
    COUNT(*) FILTER (WHERE review_status = 'Rejected' AND created_at >= $1::date AND created_at < $2::date + 1) AS rejected,
    COUNT(*) FILTER (WHERE review_status = 'Deleted') AS removed,
    COUNT(*) FILTER (WHERE reviewed_at >= NOW() - INTERVAL '7 days') AS week FROM events", [$from, $to])) ?: [];

$media = function ($row) {
    $m = !empty($row['media']) ? (json_decode($row['media'], true) ?: []) : [];
    if (!$m && !empty($row['event_image_url'])) $m = [['type' => 'image', 'url' => $row['event_image_url']]];
    return array_values(array_filter($m, fn($x) => !empty($x['type'] === 'video' ? ($x['src'] ?? '') : ($x['url'] ?? ''))));
};
$clean = fn($html) => strip_tags((string)$html, '<p><br><b><strong><i><em><u><ul><ol><li><a><span><div><h1><h2><h3><h4><h5><h6><blockquote>');
$ago = function ($d) { $n = (int)floor((time() - strtotime($d)) / 86400); return $n <= 0 ? 'today' : ($n === 1 ? '1 day ago' : "$n days ago"); };
?>
<!doctype html>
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
    <?= ui_css() ?>
    <style>
        .pw-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 14px; padding: 14px; align-items: start; }
        .pw-foot .btn { white-space: nowrap; }
        .pw-card { border: 1px solid var(--rm-line); border-radius: 14px; overflow: hidden; display: flex; flex-direction: column; background: #fff; }
        .pw-media { display: grid; grid-template-columns: repeat(3, 1fr); gap: 2px; background: #eef1f5; }
        .pw-media.n1 { grid-template-columns: 1fr; } .pw-media.n2 { grid-template-columns: 1fr 1fr; }
        .pw-media a, .pw-media video { display: block; aspect-ratio: 4 / 3; overflow: hidden; position: relative; }
        .pw-media.n1 a, .pw-media.n1 video { aspect-ratio: 16 / 9; }
        .pw-media img, .pw-media video { width: 100%; height: 100%; object-fit: cover; }
        .pw-media .more { position: absolute; inset: 0; background: rgba(15, 25, 45, .55); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.2rem; }
        .pw-body { padding: 12px 14px; flex: 1; }
        .pw-desc { font-size: .88rem; color: #334155; max-height: 4.8em; overflow: hidden; position: relative; }
        .pw-desc.open { max-height: none; }
        .pw-desc p { margin-bottom: .4rem; }
        .pw-foot { padding: 10px 14px; border-top: 1px solid #eef1f5; display: flex; gap: 8px; align-items: center; }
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
            <?= ui_nav('worklist', 'post_worklist.php') ?>
            <div class="rm-stats mb-3">
                <a class="rm-stat text-decoration-none <?= $tab === 'waiting' ? 'hl' : '' ?>" href="?tab=waiting"><div class="k">Waiting for review</div><div class="v"><?= (int)($cnt['waiting'] ?? 0) ?></div><div class="n">not shown until approved</div></a>
                <a class="rm-stat text-decoration-none <?= $tab === 'Approved' ? 'hl' : '' ?>" href="?tab=Approved"><div class="k">Approved</div><div class="v"><?= (int)($cnt['approved'] ?? 0) ?></div><div class="n">in the chosen dates</div></a>
                <a class="rm-stat text-decoration-none <?= $tab === 'Rejected' ? 'hl' : '' ?>" href="?tab=Rejected"><div class="k">Rejected</div><div class="v"><?= (int)($cnt['rejected'] ?? 0) ?></div><div class="n">in the chosen dates</div></a>
                <div class="rm-stat"><div class="k">Reviewed this week</div><div class="v"><?= (int)($cnt['week'] ?? 0) ?></div><div class="n">by anyone</div></div>
            </div>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="?tab=waiting" class="<?= $tab === 'waiting' ? 'on' : '' ?>">Waiting<span class="cnt"><?= (int)($cnt['waiting'] ?? 0) ?></span></a>
                    <a href="?tab=Approved&from=<?= $from ?>&to=<?= $to ?>" class="<?= $tab === 'Approved' ? 'on' : '' ?>">Approved</a>
                    <a href="?tab=Rejected&from=<?= $from ?>&to=<?= $to ?>" class="<?= $tab === 'Rejected' ? 'on' : '' ?>">Rejected</a>
                    <a href="?tab=Deleted" class="<?= $tab === 'Deleted' ? 'on' : '' ?>">Removed<span class="cnt"><?= (int)($cnt['removed'] ?? 0) ?></span></a>
                </div>
                <form class="ui-bar" method="get">
                    <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                    <div class="input-group input-group-sm" style="max-width:280px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Event, text, posted by"></div>
                    <?php if ($tab !== 'waiting' && $tab !== 'Deleted'): ?>
                        <div><label class="form-label">Posted from</label><input type="date" name="from" class="form-control form-control-sm" value="<?= $h($from) ?>" max="<?= date('Y-m-d') ?>"></div>
                        <div><label class="form-label">to</label><input type="date" name="to" class="form-control form-control-sm" value="<?= $h($to) ?>"></div>
                        <button class="btn btn-sm btn-primary">Show</button>
                    <?php endif; ?>
                    <span class="ui-sub ms-auto" id="shown"></span>
                </form>

                <?php if (!$posts): ?>
                    <div class="rm-empty py-5"><i class="bi bi-check2-circle"></i><?= $tab === 'waiting' ? 'No posts waiting. All caught up.' : ($tab === 'Deleted' ? 'No removed posts.' : 'No posts in these dates.') ?></div>
                <?php else: ?>
                    <div class="pw-grid" id="grid">
                        <?php foreach ($posts as $p): $m = $media($p); $n = count($m); $title = $p['internal_event_name'] ?: (($p['event_name_id'] === null || $p['event_name_id'] === '') ? 'General update' : 'Event'); ?>
                            <div class="pw-card" data-id="<?= (int)$p['event_id'] ?>" data-q="<?= $h(strtolower($title . ' ' . strip_tags((string)$p['event_description']) . ' ' . $p['created_by_name'] . ' ' . $p['event_location_name'])) ?>">
                                <?php if ($m): ?>
                                    <div class="pw-media n<?= min($n, 3) ?>">
                                        <?php foreach (array_slice($m, 0, 3) as $i => $x): $url = $x['type'] === 'video' ? $x['src'] : $x['url']; ?>
                                            <?php if ($x['type'] === 'video'): ?>
                                                <video src="<?= $h($url) ?>" controls preload="metadata"<?= !empty($x['poster']) ? ' poster="' . $h($x['poster']) . '"' : '' ?>></video>
                                            <?php else: ?>
                                                <a href="<?= $h($url) ?>" target="_blank" rel="noopener"><img src="<?= $h($url) ?>" alt="" loading="lazy" onerror="this.style.display='none'"><?php if ($i === 2 && $n > 3): ?><span class="more">+<?= $n - 3 ?></span><?php endif; ?></a>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <div class="pw-body">
                                    <div class="d-flex justify-content-between gap-2 align-items-start">
                                        <div><b><?= $h($title) ?></b><div class="ui-sub"><i class="bi bi-calendar3"></i> <?= $p['event_date'] ? $h(date('d M Y', strtotime($p['event_date']))) : '–' ?><?= $p['event_location_name'] ? ' · <i class="bi bi-geo-alt"></i> ' . $h($p['event_location_name']) : '' ?></div></div>
                                        <?php if ($p['review_status']): ?><span class="rm-pill <?= $p['review_status'] === 'Approved' ? 'ok' : ($p['review_status'] === 'Deleted' ? 'muted' : 'bad') ?>"><?= $h($p['review_status'] === 'Deleted' ? 'Removed' : $p['review_status']) ?></span><?php endif; ?>
                                    </div>
                                    <?php if (trim(strip_tags((string)$p['event_description'])) !== ''): ?>
                                        <div class="pw-desc mt-2"><?= $clean($p['event_description']) ?></div>
                                        <?php if (mb_strlen(strip_tags((string)$p['event_description'])) > 160): ?><button type="button" class="btn btn-link btn-sm p-0 js-more">Read more</button><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <div class="pw-foot">
                                    <div class="ui-sub me-auto">By <?= $h($p['created_by_name'] ?: $p['created_by']) ?> · <?= $h($ago($p['created_at'])) ?>
                                        <?php if ($p['review_status']): ?><br><?= $h($p['review_status'] === 'Deleted' ? 'Approved' : $p['review_status']) ?> by <?= $h($p['reviewed_by_name'] ?: $p['reviewed_by']) ?><?= $p['reviewed_at'] ? ', ' . $h(date('d M Y', strtotime($p['reviewed_at']))) : '' ?><?php endif; ?>
                                        <?php if ($p['review_status'] === 'Deleted' && $hasDel): ?><br><span class="text-danger">Removed by <?= $h(($p['deleted_by_name'] ?? '') ?: ($p['deleted_by'] ?? '')) ?><?= !empty($p['deleted_at']) ? ', ' . $h(date('d M Y', strtotime($p['deleted_at']))) : '' ?></span><?= !empty($p['delete_reason']) ? '<br>“' . $h($p['delete_reason']) . '”' : '' ?><?php endif; ?></div>
                                    <?php if (!$p['review_status']): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger js-rv" data-s="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                                        <button type="button" class="btn btn-sm btn-success js-rv" data-s="Approved"><i class="bi bi-check-lg"></i> Approve</button>
                                    <?php elseif ($p['review_status'] === 'Approved'): ?>
                                        <button type="button" class="btn btn-sm btn-light text-danger js-rm" title="Remove this post from the portal and website"><i class="bi bi-trash"></i> Remove</button>
                                    <?php elseif ($p['review_status'] === 'Deleted'): ?>
                                        <button type="button" class="btn btn-sm btn-light js-restore"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="rm-empty py-4" id="noHit" hidden>Nothing matches your search.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- One dialog for remove / restore / reject -->
    <div class="modal fade" id="actModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="actForm" autocomplete="off">
                <div class="modal-header border-0 pb-0">
                    <div class="d-flex gap-3 align-items-start">
                        <span class="act-ic" id="actIc"><i class="bi bi-trash"></i></span>
                        <div><h5 class="modal-title mb-1" id="actTitle">Remove this post?</h5><div class="ui-sub" id="actText"></div></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="act-post" id="actPost"></div>
                    <div id="actReasonBox">
                        <label class="form-label small fw-semibold" for="actReason">Reason <span class="text-danger">*</span></label>
                        <div class="d-flex flex-wrap gap-1 mb-2" id="actQuick"></div>
                        <textarea class="form-control" id="actReason" rows="2" maxlength="300" placeholder="Write a short reason"></textarea>
                        <div class="invalid-feedback">Please give a reason.</div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-danger" id="actGo">Remove post</button>
                </div>
            </form>
        </div>
    </div>
    <style>
        .act-ic { width: 42px; height: 42px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.2rem; flex: none; background: #fdecec; color: #b42318; }
        .act-ic.ok { background: #e7f6ec; color: #146c2e; }
        .act-post { border: 1px solid var(--rm-line); border-radius: 12px; padding: 10px 12px; margin-bottom: 12px; background: #fafbfd; font-size: .86rem; }
        .act-post b { display: block; }
        #actQuick button { border: 1px solid var(--rm-line); background: #fff; border-radius: 999px; padding: 3px 10px; font-size: .8rem; color: #3c4b6b; }
        #actQuick button:hover { border-color: #b9c8ee; background: var(--rm-brand-soft); }
    </style>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const cards = [...document.querySelectorAll('.pw-card')], q = document.getElementById('q'), shown = document.getElementById('shown');
            const apply = () => {
                const t = q.value.trim().toLowerCase(); let n = 0;
                cards.forEach(c => { c.hidden = !!t && !c.dataset.q.includes(t); n += !c.hidden; });
                shown.textContent = cards.length ? (t ? `${n} of ${cards.length}` : `${cards.length} post${cards.length === 1 ? '' : 's'}`) : '';
                const nh = document.getElementById('noHit'); if (nh) nh.hidden = !cards.length || n > 0;
            };
            q.addEventListener('input', apply); apply();
            document.querySelectorAll('.js-more').forEach(b => b.onclick = () => { const d = b.previousElementSibling; d.classList.toggle('open'); b.textContent = d.classList.contains('open') ? 'Show less' : 'Read more'; });
            const send = async (data) => { const r = await fetch('post_worklist.php', { method: 'POST', body: new URLSearchParams(data) }); return r.json(); };
            const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const modal = new bootstrap.Modal('#actModal'), $ = id => document.getElementById(id);
            const KINDS = {
                remove: { title: 'Remove this post?', text: 'It stops showing on the portal and the website. You can restore it later from the Removed tab.', btn: 'Remove post', cls: 'btn-danger', ic: 'bi-trash', reason: true,
                          quick: ['Shared by mistake', 'Old or outdated', 'Wrong photo or details', 'Duplicate post', 'Privacy concern'] },
                restore: { title: 'Restore this post?', text: 'It shows again on the portal and the website.', btn: 'Restore post', cls: 'btn-success', ic: 'bi-arrow-counterclockwise', ok: true },
                reject: { title: 'Reject this post?', text: 'It will not be shown. A rejected post cannot be approved later.', btn: 'Reject post', cls: 'btn-danger', ic: 'bi-x-lg' }
            };
            let act = null;
            function openAct(kind, card, onGo) {
                const k = KINDS[kind]; act = { k, card, onGo };
                $('actTitle').textContent = k.title; $('actText').textContent = k.text;
                $('actIc').className = 'act-ic' + (k.ok ? ' ok' : ''); $('actIc').innerHTML = `<i class="bi ${k.ic}"></i>`;
                const title = card.querySelector('.pw-body b'), meta = card.querySelector('.pw-body .ui-sub');
                $('actPost').innerHTML = `<b>${esc(title ? title.textContent : 'Post')}</b><span class="ui-sub">${esc(meta ? meta.textContent.trim() : '')}</span>`;
                $('actReasonBox').hidden = !k.reason;
                $('actReason').value = ''; $('actReason').classList.remove('is-invalid');
                $('actQuick').innerHTML = (k.quick || []).map(q => `<button type="button">${esc(q)}</button>`).join('');
                $('actQuick').querySelectorAll('button').forEach(b => b.onclick = () => { $('actReason').value = b.textContent; $('actReason').classList.remove('is-invalid'); $('actReason').focus(); });
                const go = $('actGo'); go.className = 'btn ' + k.cls; go.textContent = k.btn; go.disabled = false;
                modal.show(); if (k.reason) setTimeout(() => $('actReason').focus(), 300);
            }
            $('actForm').addEventListener('submit', async e => {
                e.preventDefault(); if (!act) return;
                const why = $('actReason').value.trim();
                if (act.k.reason && !why) { $('actReason').classList.add('is-invalid'); $('actReason').focus(); return; }
                const go = $('actGo'), old = go.textContent; go.disabled = true; go.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                const msg = await act.onGo(why).catch(() => 'Network error. Please try again.');
                if (msg) { go.disabled = false; go.textContent = old; alert(msg); return; }
                modal.hide();
            });
            document.querySelectorAll('.js-rm').forEach(b => b.onclick = () => {
                const card = b.closest('.pw-card');
                openAct('remove', card, async why => {
                    const d = await send({ 'form-type': 'post_remove', event_id: card.dataset.id, reason: why });
                    if (!d.success) return d.message;
                    card.querySelector('.pw-foot').innerHTML = `<span class="rm-pill muted">Removed</span><span class="ui-sub">just now, by you · ${esc(why)}</span>`;
                    card.style.opacity = .55;
                });
            });
            document.querySelectorAll('.js-restore').forEach(b => b.onclick = () => {
                const card = b.closest('.pw-card');
                openAct('restore', card, async () => {
                    const d = await send({ 'form-type': 'post_restore', event_id: card.dataset.id });
                    if (!d.success) return d.message;
                    card.querySelector('.pw-foot').innerHTML = `<span class="rm-pill ok">Restored</span><span class="ui-sub">shown again</span>`;
                    card.style.opacity = .55;
                });
            });
            document.querySelectorAll('.js-rv').forEach(b => b.onclick = async () => {
                const card = b.closest('.pw-card'), s = b.dataset.s;
                if (s === 'Rejected' && !b.dataset.ok) { openAct('reject', card, async () => { b.dataset.ok = '1'; b.click(); }); return; }
                delete b.dataset.ok;
                card.querySelectorAll('.js-rv').forEach(x => x.disabled = true);
                const old = b.innerHTML; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                try {
                    const r = await fetch('post_worklist.php', { method: 'POST', body: new URLSearchParams({ 'form-type': 'post_review', event_id: card.dataset.id, review_status: s }) });
                    const d = await r.json();
                    if (!d.success) throw new Error(d.message);
                    card.querySelector('.pw-foot').innerHTML = `<span class="rm-pill ${s === 'Approved' ? 'ok' : 'bad'}">${s}</span><span class="ui-sub">just now, by you</span>`;
                    card.style.opacity = .6;
                } catch (e) {
                    alert(e.message || 'Could not save. Please try again.');
                    b.innerHTML = old; card.querySelectorAll('.js-rv').forEach(x => x.disabled = false);
                }
            });
        })();
    </script>
</body>

</html>
