<?php
/*
 * Check an asset: find it by typing its name or ID (or scan its QR), then confirm it, update it or report an issue.
 * Saving goes to submit_verification.php (unchanged rules: "verified" and file-only updates are approved automatically;
 * quantity changes and issues wait for Admin review).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include(__DIR__ . "/../image_functions.php");
require_once __DIR__ . "/../../util/asset_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$h = 'as_h';
$me = (string)$associatenumber;
$isAdmin = ($role ?? '') === 'Admin';
$json = function ($d) { header('Content-Type: application/json'); echo json_encode($d); exit; };
$lastOkSql = "(SELECT MAX(verification_date) FROM gps_verifications v WHERE v.asset_id = g.itemid AND (v.verification_status IN ('verified', 'file_uploaded') OR v.admin_review_status = 'approved'))";

// ---------- Type-ahead ----------
if (($_GET['ajax'] ?? '') === 'search') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) $json([]);
    $r = pg_query_params($con, "SELECT g.itemid, g.itemname, g.asset_status, g.taggedto, t.fullname AS tname, ol.name AS loc, $lastOkSql AS last_ok
                                FROM gps g LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto LEFT JOIN office_locations ol ON ol.id = g.location
                                WHERE g.itemid ILIKE $1 || '%' OR g.itemname ILIKE '%' || $1 || '%' OR t.fullname ILIKE '%' || $1 || '%'
                                ORDER BY (g.itemid ILIKE $1) DESC, (g.taggedto = $2) DESC, (g.asset_status = 'Active') DESC, g.itemname LIMIT 15", [$q, $me]);
    $json(array_map(function ($a) use ($me) {
        [$dk, $dt] = as_due($a['last_ok']);
        return ['id' => $a['itemid'], 'name' => $a['itemname'], 'status' => $a['asset_status'], 'with' => $a['tname'] ?: $a['taggedto'], 'mine' => $a['taggedto'] === $me, 'loc' => $a['loc'], 'due' => $dt, 'dk' => $dk];
    }, pg_fetch_all($r) ?: []));
}

// ---------- One asset ----------
if (($_GET['ajax'] ?? '') === 'asset') {
    $raw = trim((string)($_GET['id'] ?? ''));
    // a scanned QR may hold a link like .../scan-asset.php?asset_id=A123
    if (preg_match('/[?&]asset_id=([^&#\s]+)/', $raw, $m)) $raw = urldecode($m[1]);
    $a = pg_fetch_assoc(pg_query_params($con, "SELECT g.*, t.fullname AS tname, i.fullname AS iname, ol.name AS loc, $lastOkSql AS last_ok
                                              FROM gps g LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto
                                              LEFT JOIN rssimyaccount_members i ON i.associatenumber = g.collectedby
                                              LEFT JOIN office_locations ol ON ol.id = g.location
                                              WHERE UPPER(g.itemid) = UPPER($1)", [$raw]));
    if (!$a) $json(['ok' => false, 'msg' => 'No asset with the ID “' . $raw . '”.']);
    $vers = pg_fetch_all(pg_query_params($con, "SELECT v.*, m.fullname AS vname FROM gps_verifications v LEFT JOIN rssimyaccount_members m ON m.associatenumber = v.verified_by
                                               WHERE v.asset_id = $1 ORDER BY v.verification_date DESC LIMIT 4", [$a['itemid']])) ?: [];
    $open = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM gps_verifications WHERE asset_id = $1 AND admin_review_status = 'pending'", [$a['itemid']]), 0, 0);
    [$dk, $dt, $dtone] = as_due($a['last_ok']);
    $json(['ok' => true, 'a' => [
        'id' => $a['itemid'], 'name' => $a['itemname'], 'type' => $a['itemtype'], 'cat' => as_cat_label($a['asset_category']), 'qty' => (int)$a['quantity'],
        'status' => $a['asset_status'], 'with' => $a['tname'] ?: $a['taggedto'], 'tag' => $a['taggedto'], 'mine' => $a['taggedto'] === $me, 'by' => $a['iname'] ?: $a['collectedby'],
        'loc' => $a['loc'], 'pdate' => as_date($a['purchase_date']), 'photo' => $a['asset_photo'], 'thumb' => as_thumb($a['asset_photo']), 'bill' => $a['purchase_bill'],
        'due' => $dt, 'dtone' => $dtone, 'open' => $open,
    ], 'vers' => array_map(function ($v) { [$l, $t] = as_ver_label($v['verification_status']); [$rl, $rt] = as_review_label($v['admin_review_status'], $v['reviewed_by'], $v['verification_status']);
        return ['on' => as_date($v['verification_date']), 'by' => $v['vname'] ?: $v['verified_by'], 'label' => $l, 'tone' => $t, 'review' => $rl, 'rtone' => $rt]; }, $vers)]);
}

// My assets and what I checked today
$mine = pg_fetch_all(pg_query_params($con, "SELECT g.itemid, g.itemname, $lastOkSql AS last_ok FROM gps g WHERE g.taggedto = $1 AND g.asset_status = 'Active' ORDER BY g.itemname LIMIT 60", [$me])) ?: [];
$dueMine = array_values(array_filter($mine, fn($a) => as_due($a['last_ok'])[0] !== 'ok'));
$today = pg_fetch_all(pg_query_params($con, "SELECT v.asset_id, v.verification_status, g.itemname FROM gps_verifications v JOIN gps g ON g.itemid = v.asset_id
                                            WHERE v.verified_by = $1 AND v.verification_date::date = CURRENT_DATE ORDER BY v.verification_date DESC", [$me])) ?: [];
$start = trim((string)($_GET['asset_id'] ?? ''));
$scan = isset($_GET['scan']);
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
        .sa { max-width: 860px; margin: 0 auto; }
        .sa-card { background: #fff; border: 1px solid var(--rm-line); border-radius: 16px; }
        .sa-find { padding: 18px; }
        .sa-find h5 { font-weight: 700; margin: 0 0 4px; }
        .sa-sub { font-size: .82rem; color: var(--rm-sub); }
        .sa-box { position: relative; margin-top: 12px; }
        .sa-box .form-control { height: 50px; border-radius: 12px; padding-left: 44px; font-size: 1rem; }
        .sa-box > i { position: absolute; left: 15px; top: 14px; font-size: 1.15rem; color: #9ca3af; }
        .sa-box .cam { position: absolute; right: 6px; top: 6px; height: 38px; border-radius: 9px; }
        .sa-list { position: absolute; left: 0; right: 0; top: 54px; z-index: 30; background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; box-shadow: 0 12px 28px rgba(15, 23, 42, .12); max-height: 360px; overflow: auto; display: none; }
        .sa-list button { display: flex; gap: 10px; width: 100%; text-align: left; border: 0; background: none; padding: 10px 14px; border-bottom: 1px solid #f1f3f7; align-items: center; }
        .sa-list button:hover, .sa-list button.act { background: var(--rm-soft, #f6f8fb); }
        .sa-list .n { font-weight: 600; }
        .sa-mono { font-family: ui-monospace, Menlo, monospace; font-size: .78rem; }
        .sa-quick { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 12px; }
        .sa-q { border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 4px 12px; font-size: .8rem; color: #374151; }
        .sa-q:hover { color: var(--rm-brand); border-color: #c9d8f6; }
        .sa-q.due { border-color: #f6d58a; background: #fffbeb; }
        #reader { margin-top: 12px; border-radius: 12px; overflow: hidden; }
        .sa-res { margin-top: 14px; display: none; }
        .sa-head { display: flex; gap: 16px; padding: 18px; align-items: flex-start; flex-wrap: wrap; }
        .sa-ph { width: 120px; height: 120px; border-radius: 14px; background: var(--rm-soft, #f6f8fb); border: 1px solid var(--rm-line); overflow: hidden; display: flex; align-items: center; justify-content: center; color: #9ca3af; font-size: 2.2rem; flex: none; }
        .sa-ph img { width: 100%; height: 100%; object-fit: cover; }
        .sa-name { font-size: 1.2rem; font-weight: 700; line-height: 1.25; }
        .kv { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 4px 10px; font-size: .88rem; margin-top: 10px; }
        .kv .k { color: var(--rm-sub); }
        .sa-acts { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; padding: 0 18px 18px; }
        @media (max-width: 600px) { .sa-acts { grid-template-columns: 1fr; } }
        .sa-act { border: 1px solid var(--rm-line); border-radius: 12px; background: #fff; padding: 14px; text-align: left; }
        .sa-act i { font-size: 1.3rem; }
        .sa-act b { display: block; margin-top: 6px; }
        .sa-act span { font-size: .78rem; color: var(--rm-sub); }
        .sa-act.ok:hover, .sa-act.ok.on { border-color: #9fd5b4; background: #f1faf4; } .sa-act.ok i { color: #1e7a46; }
        .sa-act.up:hover, .sa-act.up.on { border-color: #f6d58a; background: #fffbeb; } .sa-act.up i { color: #b45309; }
        .sa-act.bad:hover, .sa-act.bad.on { border-color: #f3c7c7; background: #fff5f5; } .sa-act.bad i { color: #b42318; }
        .sa-form { padding: 0 18px 18px; display: none; }
        .sa-form .form-label { font-size: .8rem; font-weight: 600; margin-bottom: 3px; }
        .sa-hist { border-top: 1px solid var(--rm-line); padding: 14px 18px; }
        .sa-hist h6 { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; }
        .sa-hist .r { display: flex; justify-content: space-between; gap: 8px; font-size: .84rem; padding: 4px 0; }
        .sa-done { padding: 26px 18px; text-align: center; display: none; }
        .sa-done i.big { font-size: 3rem; color: #1e7a46; }
        .sa-side { margin-top: 14px; padding: 14px 18px; }
        .sa-side h6 { font-size: .8rem; font-weight: 700; }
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

        <section class="section sa">
            <div class="sa-card sa-find">
                <h5>Check an asset</h5>
                <div class="sa-sub">Type the asset name, its ID or the person it is with – or scan the QR label.</div>
                <div class="sa-box">
                    <i class="bi bi-search"></i>
                    <input type="text" class="form-control" id="q" placeholder="e.g. laptop, A17011 or a person's name" autocomplete="off" value="<?= $h($start) ?>">
                    <button type="button" class="btn btn-light cam" id="camBtn"><i class="bi bi-qr-code-scan"></i> <span class="d-none d-sm-inline">Scan</span></button>
                    <div class="sa-list" id="list"></div>
                </div>
                <div id="reader" style="display:none"></div>
                <?php if ($dueMine): ?>
                    <div class="sa-quick"><span class="sa-sub align-self-center me-1">Your assets to check:</span>
                        <?php foreach (array_slice($dueMine, 0, 8) as $a): ?><button type="button" class="sa-q due" data-id="<?= $h($a['itemid']) ?>"><?= $h(mb_strimwidth($a['itemname'], 0, 28, '…')) ?></button><?php endforeach; ?>
                        <?php if (count($dueMine) > 8): ?><a class="sa-q" href="gps.php?check=due">+<?= count($dueMine) - 8 ?> more</a><?php endif; ?>
                    </div>
                <?php elseif ($mine): ?>
                    <div class="sa-quick"><span class="sa-sub align-self-center me-1">Your assets:</span>
                        <?php foreach (array_slice($mine, 0, 8) as $a): ?><button type="button" class="sa-q" data-id="<?= $h($a['itemid']) ?>"><?= $h(mb_strimwidth($a['itemname'], 0, 28, '…')) ?></button><?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="sa-card sa-res" id="res">
                <div id="resBody"></div>
                <div class="sa-done" id="done">
                    <i class="bi bi-check-circle-fill big"></i>
                    <h5 class="mt-2" id="doneTitle">Saved</h5>
                    <div class="sa-sub" id="doneMsg"></div>
                    <button type="button" class="btn btn-primary mt-3" id="nextBtn"><i class="bi bi-arrow-repeat"></i> Check another asset</button>
                </div>
            </div>

            <?php if ($today): ?>
                <div class="sa-card sa-side">
                    <h6>You checked today (<?= count($today) ?>)</h6>
                    <?php foreach ($today as $t): [$l, $tone] = as_ver_label($t['verification_status']); ?>
                        <div class="d-flex justify-content-between py-1" style="font-size:.86rem"><span><?= $h($t['itemname']) ?> <span class="sa-mono sa-sub"><?= $h($t['asset_id']) ?></span></span><span class="rm-pill <?= $tone ?>"><?= $h($l) ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/image-compressor-100kb.js"></script>
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <script>
        (function() {
            const ME = <?= json_encode($me) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const pill = (t, c) => `<span class="rm-pill ${c}">${esc(t)}</span>`;
            const q = document.getElementById('q'), list = document.getElementById('list'), res = document.getElementById('res'), body = document.getElementById('resBody'), done = document.getElementById('done');
            let items = [], act = -1, timer = null, cur = null, scanner = null;

            // ---------- Type-ahead ----------
            const draw = () => {
                if (!items.length) { list.innerHTML = '<div class="p-3 sa-sub">No asset matches. Try part of the name, or the ID on the label.</div>'; list.style.display = 'block'; return; }
                list.innerHTML = items.map((a, i) => `<button type="button" data-i="${i}" class="${i === act ? 'act' : ''}"><div class="flex-grow-1"><div class="n">${esc(a.name)} ${a.mine ? '<span class="rm-pill info">yours</span>' : ''}</div>
                    <div class="sa-sub"><span class="sa-mono">${esc(a.id)}</span>${a.with ? ' · ' + esc(a.with) : ' · not tagged'}${a.loc ? ' · ' + esc(a.loc) : ''}</div></div>
                    <div class="text-end">${pill(a.due, a.dk === 'ok' ? 'ok' : a.dk === 'never' ? 'bad' : 'wait')}${a.status !== 'Active' ? '<div class="sa-sub">' + esc(a.status) + '</div>' : ''}</div></button>`).join('');
                list.style.display = 'block';
            };
            q.addEventListener('input', () => {
                clearTimeout(timer);
                const t = q.value.trim();
                if (t.length < 2) { list.style.display = 'none'; return; }
                timer = setTimeout(() => fetch('scan-asset.php?ajax=search&q=' + encodeURIComponent(t)).then(r => r.json()).then(d => { items = d; act = d.length ? 0 : -1; draw(); }), 200);
            });
            q.addEventListener('keydown', e => {
                if (e.key === 'Enter') { e.preventDefault(); if (list.style.display === 'block' && act >= 0 && items[act]) return pick(items[act].id); if (q.value.trim()) return load(q.value.trim()); }
                if (list.style.display !== 'block' || !items.length) return;
                if (e.key === 'ArrowDown') { act = Math.min(items.length - 1, act + 1); draw(); e.preventDefault(); }
                if (e.key === 'ArrowUp') { act = Math.max(0, act - 1); draw(); e.preventDefault(); }
                if (e.key === 'Escape') list.style.display = 'none';
            });
            list.addEventListener('mousedown', e => { const b = e.target.closest('button[data-i]'); if (!b) return; e.preventDefault(); pick(items[+b.dataset.i].id); });
            q.addEventListener('blur', () => setTimeout(() => list.style.display = 'none', 150));
            document.querySelectorAll('.sa-q[data-id]').forEach(b => b.addEventListener('click', () => pick(b.dataset.id)));
            const pick = id => { list.style.display = 'none'; load(id); };

            // ---------- Scanner ----------
            const stopScan = () => { if (scanner) { scanner.clear().catch(() => {}); scanner = null; } document.getElementById('reader').style.display = 'none'; };
            document.getElementById('camBtn').addEventListener('click', () => {
                if (scanner) return stopScan();
                if (!window.Html5QrcodeScanner) { alert('The scanner could not load. Type the asset ID instead.'); return; }
                document.getElementById('reader').style.display = 'block';
                scanner = new Html5QrcodeScanner('reader', { fps: 10, qrbox: 240, aspectRatio: 1.0, showTorchButtonIfSupported: true });
                scanner.render(text => { stopScan(); q.value = text; load(text); }, () => {});
            });

            // ---------- One asset ----------
            function load(id) {
                res.style.display = 'block'; done.style.display = 'none';
                body.innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span></div>';
                fetch('scan-asset.php?ajax=asset&id=' + encodeURIComponent(id)).then(r => r.json()).then(d => {
                    if (!d.ok) { body.innerHTML = `<div class="rm-empty py-5"><i class="bi bi-search"></i>${esc(d.msg)}</div>`; return; }
                    cur = d.a; q.value = d.a.id; render(d);
                    const u = new URL(location.href); u.searchParams.set('asset_id', d.a.id); u.searchParams.delete('scan'); history.replaceState(null, '', u);
                }).catch(() => body.innerHTML = '<div class="rm-empty py-5"><i class="bi bi-wifi-off"></i>Could not load the asset. Please try again.</div>');
            }
            function render(d) {
                const a = d.a;
                body.innerHTML = `<div class="sa-head">
                    <div class="sa-ph">${a.thumb ? `<a href="${esc(a.photo)}" target="_blank" rel="noopener"><img src="${esc(a.thumb)}" alt="" onerror="this.remove()"></a>` : '<i class="bi bi-image"></i>'}</div>
                    <div class="flex-grow-1" style="min-width:220px">
                        <div class="sa-name">${esc(a.name)}</div>
                        <div class="sa-sub"><span class="sa-mono">${esc(a.id)}</span> · ${esc(a.cat)} · ${esc(a.type || '')}</div>
                        <div class="d-flex gap-2 flex-wrap mt-2">${pill(a.status, a.status === 'Active' ? 'ok' : 'muted')} ${pill(a.due, a.dtone)} ${a.open ? pill(a.open + ' report waiting for review', 'wait') : ''}</div>
                        <div class="kv"><span class="k">With</span><span>${a.with ? esc(a.with) + (a.mine ? ' <span class="sa-sub">(you)</span>' : '') : '<span class="sa-sub">Not tagged</span>'}</span>
                            <span class="k">Location</span><span>${esc(a.loc || '–')}</span><span class="k">Quantity</span><span>${a.qty}</span><span class="k">Issued by</span><span>${esc(a.by || '–')}</span>
                            ${a.pdate ? `<span class="k">Purchased</span><span>${esc(a.pdate)}</span>` : ''}<span class="k">Photo · bill</span><span>${a.photo ? 'photo ✓' : '<span style="color:#b45309">no photo</span>'} · ${a.bill ? 'bill ✓' : '<span class="sa-sub">no bill</span>'}</span></div>
                    </div></div>
                    <div class="sa-acts">
                        <button type="button" class="sa-act ok" data-a="verified"><i class="bi bi-check-circle"></i><b>All correct</b><span>The asset is here and the details match</span></button>
                        <button type="button" class="sa-act up" data-a="update"><i class="bi bi-pencil-square"></i><b>Update</b><span>Change the quantity or add a missing photo / bill</span></button>
                        <button type="button" class="sa-act bad" data-a="discrepancy"><i class="bi bi-exclamation-triangle"></i><b>Report an issue</b><span>Missing, damaged, wrong place or wrong details</span></button>
                    </div>
                    <form class="sa-form" id="vf" enctype="multipart/form-data"></form>
                    ${d.vers.length ? '<div class="sa-hist"><h6>Earlier checks</h6>' + d.vers.map(v => `<div class="r"><span>${pill(v.label, v.tone)} <span class="sa-sub">${esc(v.on)} · ${esc(v.by)}</span></span><span class="sa-sub">${esc(v.review)}</span></div>`).join('') + `<a class="sa-sub" href="gps_history.php?assetid=${encodeURIComponent(a.id)}">Full history →</a></div>` : ''}`;
                body.querySelectorAll('.sa-act').forEach(b => b.addEventListener('click', () => { body.querySelectorAll('.sa-act').forEach(x => x.classList.toggle('on', x === b)); form(b.dataset.a); }));
            }
            function form(kind) {
                const a = cur, f = document.getElementById('vf');
                let html = `<input type="hidden" name="asset_id" value="${esc(a.id)}"><input type="hidden" name="verified_by" value="${esc(ME)}"><input type="hidden" name="action_type" value="${kind}">`;
                if (kind === 'verified') html += `<label class="form-label">Note (optional)</label><textarea name="remarks" class="form-control" rows="2" placeholder="Anything worth noting"></textarea>
                    <label class="form-check mt-2"><input type="checkbox" class="form-check-input" required> I have seen this asset and the details are correct</label>`;
                if (kind === 'update') html += `<div class="row g-2"><div class="col-md-4"><label class="form-label">Quantity</label><input type="number" min="1" name="new_quantity" class="form-control" value="${a.qty}" id="nq"><div class="sa-sub">A change needs Admin approval</div></div>
                    <div class="col-md-4"><label class="form-label">Photo</label>${a.photo ? '<div class="form-control bg-light sa-sub">Already added</div>' : '<input type="file" name="asset_photo" id="np" class="form-control" accept="image/*" onchange="if (typeof compressImageBeforeUpload === \'function\') compressImageBeforeUpload(this)">'}</div>
                    <div class="col-md-4"><label class="form-label">Bill</label>${a.bill ? '<div class="form-control bg-light sa-sub">Already added</div>' : '<input type="file" name="verification_bill" id="nb" class="form-control" accept=".pdf,image/*">'}</div>
                    <div class="col-12"><label class="form-label">What changed and why? *</label><textarea name="update_reason" class="form-control" rows="2" required></textarea></div></div>`;
                if (kind === 'discrepancy') html += `<div class="row g-2"><div class="col-md-5"><label class="form-label">What is wrong? *</label><select name="issue_type" class="form-select" required><option value="">Choose</option>
                    <option value="missing">Asset is missing</option><option value="damaged">Damaged or broken</option><option value="incorrect_info">Details are wrong</option><option value="wrong_location">In the wrong place</option><option value="unauthorized_use">Used without permission</option><option value="other">Something else</option></select></div>
                    <div class="col-md-7"><label class="form-label">Photo (optional)</label><input type="file" name="verification_photo" class="form-control" accept="image/*" onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this)"></div>
                    <div class="col-12"><label class="form-label">Describe it *</label><textarea name="issue_description" class="form-control" rows="3" required placeholder="Where it is, what condition, anything the Admin should know"></textarea></div></div>`;
                html += `<div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-light" id="vfCancel">Cancel</button><button class="btn ${kind === 'verified' ? 'btn-success' : kind === 'update' ? 'btn-warning' : 'btn-danger'}" type="submit" id="vfGo">${kind === 'verified' ? 'Confirm check' : kind === 'update' ? 'Send update' : 'Send report'}</button></div>`;
                f.innerHTML = html; f.style.display = 'block';
                document.getElementById('vfCancel').onclick = () => { f.style.display = 'none'; body.querySelectorAll('.sa-act').forEach(x => x.classList.remove('on')); };
                f.onsubmit = e => {
                    e.preventDefault();
                    if (kind === 'update') {
                        const nq = +document.getElementById('nq').value, np = document.getElementById('np'), nb = document.getElementById('nb');
                        if (nq === a.qty && !(np && np.files.length) && !(nb && nb.files.length)) { alert('Nothing to update: change the quantity or add a photo or bill.'); return; }
                    }
                    const b = document.getElementById('vfGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                    fetch('submit_verification.php', { method: 'POST', body: new FormData(f) }).then(r => r.json()).then(x => {
                        if (!x.success) { b.disabled = false; b.textContent = 'Try again'; alert(x.message || 'Could not save.'); return; }
                        body.innerHTML = ''; done.style.display = 'block';
                        document.getElementById('doneTitle').textContent = kind === 'verified' ? 'Check recorded' : kind === 'update' ? 'Update sent' : 'Issue reported';
                        document.getElementById('doneMsg').textContent = (x.message || '') + ' · ' + a.name + ' (' + a.id + ')';
                    }).catch(() => { b.disabled = false; b.textContent = 'Try again'; alert('Could not save. Please check your connection.'); });
                };
                f.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            document.getElementById('nextBtn').addEventListener('click', () => { res.style.display = 'none'; q.value = ''; q.focus(); const u = new URL(location.href); u.searchParams.delete('asset_id'); history.replaceState(null, '', u); });

            if (q.value.trim()) load(q.value.trim()); else q.focus();
            if (<?= $scan ? 'true' : 'false' ?>) document.getElementById('camBtn').click();
        })();
    </script>
</body>

</html>
