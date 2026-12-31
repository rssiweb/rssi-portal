<?php
/*
 * ID Card Order History – follow ordered cards until they are handed over.
 *   Tabs: With the vendor (Ordered) · Delivered · Waiting to be ordered (Pending) · All. Filters: person, batch ID,
 *   ordered between. Orders are grouped by batch. Admin / Centre Incharge / Senior Centre Incharge can mark a whole
 *   batch or one card as delivered, and undo a delivery. Data comes from id_process_order.php.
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

$can_access = ($role === 'Admin' || $position === 'Centre Incharge' || $position === 'Senior Centre Incharge');
$isAdmin = $role === 'Admin';
$status = in_array($_GET['status'] ?? '', ['Pending', 'Ordered', 'Delivered', 'all'], true) ? $_GET['status'] : 'Ordered';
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .ih-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .ih-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ih-tabs { display: flex; gap: 4px; padding: 10px 14px 0; border-bottom: 1px solid var(--rm-line); flex-wrap: wrap; }
        .ih-tab { padding: 8px 12px; font-weight: 600; font-size: .88rem; color: var(--rm-sub); border: 0; background: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .ih-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .ih-tab .n { font-weight: 500; background: #f1f3f7; border-radius: 10px; padding: 0 7px; font-size: .74rem; margin-left: 4px; color: var(--rm-sub); }
        .ih-tab.on .n { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ih-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .ih-bar .form-label { font-size: .74rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 2px; }
        .ih-sub { font-size: .77rem; color: var(--rm-sub); }
        .ih-batch { border: 1px solid var(--rm-line); border-radius: 12px; margin: 12px 14px; overflow: hidden; }
        .ih-bh { display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: center; padding: 10px 14px; background: #fafbfd; cursor: pointer; }
        .ih-bh .chev { transition: transform .15s; color: var(--rm-sub); }
        .ih-batch.closed .chev { transform: rotate(-90deg); }
        .ih-batch.closed table { display: none; }
        .ih-prog { display: flex; height: 6px; border-radius: 6px; overflow: hidden; width: 140px; background: #eef1f5; }
        .ih-prog i { display: block; height: 100%; }
        table.ih-t { width: 100%; border-collapse: collapse; font-size: .85rem; }
        table.ih-t th { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 7px 12px; border-top: 1px solid var(--rm-line); border-bottom: 1px solid var(--rm-line); white-space: nowrap; background: #fff; }
        table.ih-t td { padding: 8px 12px; border-bottom: 1px solid #eef1f5; vertical-align: middle; }
        table.ih-t tr:last-child td { border-bottom: 0; }
        .ih-ph { width: 32px; height: 40px; border-radius: 6px; object-fit: cover; background: #eef2f8; display: inline-flex; align-items: center; justify-content: center; color: #9aa3b2; flex: none; }
        .ih-tl { list-style: none; padding: 0; margin: 0; position: relative; }
        .ih-tl li { position: relative; padding: 0 0 16px 26px; }
        .ih-tl li::before { content: ''; position: absolute; left: 7px; top: 18px; bottom: 0; width: 2px; background: #e5e9f0; }
        .ih-tl li:last-child::before { display: none; }
        .ih-tl li span.d { position: absolute; left: 0; top: 2px; width: 16px; height: 16px; border-radius: 50%; background: #e5e9f0; border: 3px solid #fff; box-shadow: 0 0 0 1px #d0d7e2; }
        .ih-tl li.ok span.d { background: #2e9b5f; } .ih-tl li.now span.d { background: #e0a400; }
        .ih-bar .select2-container { min-width: 260px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="ih-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <a class="btn btn-light btn-sm" href="icom.php"><i class="bi bi-collection"></i> Order management</a>
        </div>

        <section class="section">
            <div id="alertBox"></div>
            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-truck"></i><div class="k">With the vendor</div><div class="v" id="sOrdered">–</div><div class="n" id="sOrderedN">cards ordered, not delivered</div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Delivered</div><div class="v" id="sDelivered">–</div><div class="n" id="sDeliveredN">in the dates shown</div></div>
                <div class="rm-stat"><i class="bi bi-hourglass"></i><div class="k">Waiting to be ordered</div><div class="v" id="sPending">–</div><div class="n">still in open batches</div></div>
                <div class="rm-stat"><i class="bi bi-arrow-repeat"></i><div class="k">Reissues</div><div class="v" id="sRe">–</div><div class="n">of the cards shown</div></div>
            </div>

            <div class="ih-card">
                <div class="ih-tabs" id="tabs">
                    <button class="ih-tab" data-s="Ordered">With the vendor<span class="n" id="nOrdered">0</span></button>
                    <button class="ih-tab" data-s="Delivered">Delivered<span class="n" id="nDelivered">0</span></button>
                    <button class="ih-tab" data-s="Pending">Waiting to be ordered<span class="n" id="nPending">0</span></button>
                    <button class="ih-tab" data-s="all">All<span class="n" id="nAll">0</span></button>
                </div>
                <div class="ih-bar">
                    <div><label class="form-label">Person</label><select id="fWho" multiple></select></div>
                    <div><label class="form-label" for="fBatch">Batch ID</label><input class="form-control form-control-sm" id="fBatch" placeholder="ID-2026…, ID-2026…" style="width:220px"></div>
                    <div><label class="form-label" for="fFrom">Ordered from</label><input type="date" class="form-control form-control-sm" id="fFrom"></div>
                    <div><label class="form-label" for="fTo">to</label><input type="date" class="form-control form-control-sm" id="fTo"></div>
                    <button class="btn btn-sm btn-primary" id="fGo"><i class="bi bi-search"></i> Show</button>
                    <button class="btn btn-sm btn-light" id="fClear">Clear</button>
                    <span class="ih-sub ms-auto">The dates filter delivered cards; open orders are always shown.</span>
                </div>
                <div id="list"><div class="text-center py-5"><span class="spinner-border text-primary"></span></div></div>
            </div>
        </section>
    </main>

    <!-- Deliver -->
    <div class="modal fade" id="delModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title mb-0">Mark as delivered</h5><div class="ih-sub" id="delWhat"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-semibold" for="delDate">Delivered on *</label><input type="date" class="form-control" id="delDate"></div>
                    <label class="form-label small fw-semibold" for="delRemarks">Remarks</label><textarea class="form-control" id="delRemarks" rows="2" maxlength="500" placeholder="e.g. Handed over at the centre"></textarea>
                </div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="delGo"><i class="bi bi-check2"></i> Mark delivered</button></div>
            </div>
        </div>
    </div>

    <!-- Undo delivery -->
    <div class="modal fade" id="undoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title mb-0">Undo the delivery</h5><div class="ih-sub" id="undoWhat"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body"><div class="ih-sub mb-2">The card goes back to <b>With the vendor</b> (Ordered).</div>
                    <label class="form-label small fw-semibold" for="undoRemarks">Why? *</label><textarea class="form-control" id="undoRemarks" rows="2" maxlength="500"></textarea></div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-warning" id="undoGo">Undo delivery</button></div>
            </div>
        </div>
    </div>

    <!-- Details -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="detPanel" style="width:min(460px,100vw)">
        <div class="offcanvas-header border-bottom"><div><h5 class="offcanvas-title mb-0" id="detTitle"></h5><div class="ih-sub" id="detSub"></div></div><button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button></div>
        <div class="offcanvas-body" id="detBody"></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const API = 'id_process_order.php', CAN = <?= json_encode($can_access) ?>, IS_ADMIN = <?= json_encode($isAdmin) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const dt = (s, t) => s ? new Date(String(s).replace(' ', 'T')).toLocaleString('en-GB', t ? { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' } : { day: '2-digit', month: 'short', year: 'numeric' }) : '–';
            const get = p => fetch(API + '?' + new URLSearchParams(p)).then(r => r.json());
            const post = p => fetch(API, { method: 'POST', body: new URLSearchParams(p) }).then(r => r.json());
            const say = (m, t = 'success') => { const b = document.getElementById('alertBox'); b.innerHTML = `<div class="alert alert-${t} alert-dismissible fade show">${esc(m)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`; if (t === 'success') setTimeout(() => b.innerHTML = '', 5000); };
            const PILL = { Pending: ['Waiting to be ordered', 'wait'], Ordered: ['With the vendor', 'info'], Delivered: ['Delivered', 'ok'] };
            const pill = s => { const p = PILL[s] || [s, 'muted']; return `<span class="rm-pill ${p[1]}">${esc(p[0])}</span>`; };
            const iso = d => d.toISOString().slice(0, 10);
            let tab = <?= json_encode($status) ?>, all = [];
            const d6 = new Date(); d6.setMonth(d6.getMonth() - 6);
            document.getElementById('fFrom').value = iso(d6); document.getElementById('fTo').value = iso(new Date());

            $('#fWho').select2({
                ajax: { url: 'search_beneficiaries.php', dataType: 'json', delay: 400, data: p => ({ q: p.term, isStockout: true }), processResults: d => ({ results: d.results || [] }), cache: true },
                minimumInputLength: 2, placeholder: 'Anyone', allowClear: true, theme: 'bootstrap-5', width: '260px'
            });

            // Open orders (Pending, Ordered) always; delivered ones within the dates
            function load() {
                document.getElementById('list').innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span></div>';
                const base = {};
                const who = $('#fWho').val() || [], batch = document.getElementById('fBatch').value.trim();
                if (who.length) base.student_ids = who.join(',');
                if (batch) base.batch_ids = batch;
                const from = document.getElementById('fFrom').value, to = document.getElementById('fTo').value;
                const calls = [get({ action: 'get_order_history', status: 'Pending', ...base }), get({ action: 'get_order_history', status: 'Ordered', ...base }),
                    get({ action: 'get_order_history', status: 'Delivered', ...base, ...(from && to ? { from_date: from, to_date: to } : {}) })];
                Promise.all(calls).then(rs => {
                    all = rs.flatMap(r => r.data || []);
                    const c = s => all.filter(o => o.status === s).length;
                    document.getElementById('nPending').textContent = document.getElementById('sPending').textContent = c('Pending');
                    document.getElementById('nOrdered').textContent = document.getElementById('sOrdered').textContent = c('Ordered');
                    document.getElementById('nDelivered').textContent = document.getElementById('sDelivered').textContent = c('Delivered');
                    document.getElementById('nAll').textContent = all.length;
                    document.getElementById('sRe').textContent = all.filter(o => o.order_type === 'Reissue').length;
                    document.getElementById('sDeliveredN').textContent = from && to ? `ordered ${dt(from)} – ${dt(to)}` : 'all time';
                    const late = all.filter(o => o.status === 'Ordered' && o.ordered_date && (Date.now() - new Date(o.ordered_date.replace(' ', 'T'))) > 30 * 864e5).length;
                    document.getElementById('sOrderedN').textContent = late ? `${late} ordered more than 30 days ago` : 'cards ordered, not delivered';
                    draw();
                }).catch(() => document.getElementById('list').innerHTML = '<div class="rm-empty py-5"><i class="bi bi-wifi-off"></i>Could not load the orders.</div>');
            }
            function draw() {
                document.querySelectorAll('.ih-tab').forEach(b => b.classList.toggle('on', b.dataset.s === tab));
                const u = new URL(location.href); u.searchParams.set('status', tab); history.replaceState(null, '', u);
                const rows = all.filter(o => tab === 'all' || o.status === tab);
                if (!rows.length) { document.getElementById('list').innerHTML = `<div class="rm-empty py-5"><i class="bi bi-inbox"></i>${tab === 'Ordered' ? 'No cards are with the vendor right now.' : 'No orders for these filters.'}</div>`; return; }
                const groups = {};
                rows.forEach(o => (groups[o.batch_id] = groups[o.batch_id] || []).push(o));
                const order = Object.keys(groups).sort((a, b) => String(groups[b][0].ordered_date || groups[b][0].order_date).localeCompare(String(groups[a][0].ordered_date || groups[a][0].order_date)));
                document.getElementById('list').innerHTML = order.map((bid, gi) => {
                    const os = groups[bid], f = os[0], everyone = all.filter(o => o.batch_id === bid);
                    const n = s => everyone.filter(o => o.status === s).length, tot = everyone.length;
                    const ordered = n('Ordered');
                    return `<div class="ih-batch ${gi > 7 ? 'closed' : ''}" data-b="${esc(bid)}">
                        <div class="ih-bh"><div class="d-flex gap-2 align-items-center"><i class="bi bi-chevron-down chev"></i><div><b>${esc(f.batch_name || 'ID card batch')}</b> <span class="ih-sub">${esc(bid)}</span>
                            <div class="ih-sub">${f.ordered_date ? `Ordered ${dt(f.ordered_date)}${f.vendor_name ? ' with ' + esc(f.vendor_name) : ''}` : 'Not ordered yet'}${f.admin_remarks ? ' · “' + esc(f.admin_remarks) + '”' : ''}</div></div></div>
                            <div class="d-flex gap-3 align-items-center flex-wrap"><div><div class="ih-prog"><i style="width:${100 * n('Delivered') / tot}%;background:#2e9b5f"></i><i style="width:${100 * ordered / tot}%;background:#5b8def"></i><i style="width:${100 * n('Pending') / tot}%;background:#f0c24a"></i></div>
                                <div class="ih-sub mt-1">${n('Delivered')} of ${tot} delivered</div></div>
                                ${CAN && ordered ? `<button class="btn btn-sm btn-success js-delb" data-b="${esc(bid)}"><i class="bi bi-check2-all"></i> Deliver ${ordered}</button>` : ''}
                                ${IS_ADMIN ? `<a class="btn btn-sm btn-light" href="id_export_batch.php?batch_id=${encodeURIComponent(bid)}" title="Export this batch"><i class="bi bi-download"></i></a>` : ''}</div></div>
                        <table class="ih-t"><thead><tr><th>Person</th><th>Card</th><th>Payment</th><th>Requested</th><th>Status</th><th></th></tr></thead><tbody>
                        ${os.map(o => `<tr data-id="${o.id}">
                            <td><div class="d-flex gap-2 align-items-center">${o.photourl ? `<img class="ih-ph" src="${esc(o.photourl)}" alt="" loading="lazy" onerror="this.outerHTML='<span class=&quot;ih-ph&quot;><i class=&quot;bi bi-person&quot;></i></span>'">` : '<span class="ih-ph"><i class="bi bi-person"></i></span>'}<div><b>${esc(o.studentname || '–')}</b><div class="ih-sub">${esc(o.student_id)}${o.class ? ' · ' + esc(o.class) : ''}</div></div></div></td>
                            <td><span class="rm-pill ${o.order_type === 'New' ? 'info' : 'muted'}">${esc(o.order_type || '–')}</span></td>
                            <td>${esc(o.payment_status || '–')}</td>
                            <td>${esc(o.order_placed_by_name || '–')}<div class="ih-sub">${dt(o.order_date)}</div></td>
                            <td>${pill(o.status)}${o.status === 'Delivered' && o.delivered_date ? `<div class="ih-sub">${dt(o.delivered_date)}</div>` : ''}</td>
                            <td class="text-end" style="white-space:nowrap"><button class="btn btn-sm btn-light js-det" title="Details"><i class="bi bi-info-circle"></i></button>
                                ${CAN && o.status === 'Ordered' ? '<button class="btn btn-sm btn-light js-del" title="Mark delivered"><i class="bi bi-check2"></i></button>' : ''}
                                ${CAN && o.status === 'Delivered' ? '<button class="btn btn-sm btn-light js-undo" title="Undo delivery"><i class="bi bi-arrow-counterclockwise"></i></button>' : ''}</td></tr>`).join('')}
                        </tbody></table></div>`;
                }).join('');
            }
            document.getElementById('tabs').addEventListener('click', e => { const b = e.target.closest('.ih-tab'); if (b) { tab = b.dataset.s; draw(); } });
            document.getElementById('fGo').onclick = load;
            document.getElementById('fClear').onclick = () => { $('#fWho').val(null).trigger('change'); document.getElementById('fBatch').value = ''; document.getElementById('fFrom').value = iso(d6); document.getElementById('fTo').value = iso(new Date()); load(); };
            document.getElementById('fBatch').addEventListener('keydown', e => { if (e.key === 'Enter') load(); });

            // ---------- actions ----------
            const delModal = new bootstrap.Modal(document.getElementById('delModal')), undoModal = new bootstrap.Modal(document.getElementById('undoModal')), det = new bootstrap.Offcanvas(document.getElementById('detPanel'));
            let target = null;
            const byId = id => all.find(o => o.id == id);
            document.getElementById('list').addEventListener('click', e => {
                const bh = e.target.closest('.ih-bh');
                if (bh && !e.target.closest('button, a')) { bh.parentElement.classList.toggle('closed'); return; }
                const db = e.target.closest('.js-delb');
                if (db) { const n = all.filter(o => o.batch_id === db.dataset.b && o.status === 'Ordered').length; target = { batch: db.dataset.b }; document.getElementById('delWhat').textContent = `Whole batch ${db.dataset.b} · ${n} card${n === 1 ? '' : 's'}`; openDel(); return; }
                const tr = e.target.closest('tr[data-id]'); if (!tr) return;
                const o = byId(tr.dataset.id);
                if (e.target.closest('.js-del')) { target = { order: o.id }; document.getElementById('delWhat').textContent = `${o.studentname} · ${o.student_id}`; openDel(); }
                else if (e.target.closest('.js-undo')) { target = { order: o.id }; document.getElementById('undoWhat').textContent = `${o.studentname} · ${o.student_id}`; document.getElementById('undoRemarks').value = ''; undoModal.show(); }
                else if (e.target.closest('.js-det')) details(o);
            });
            function openDel() { document.getElementById('delDate').value = iso(new Date()); document.getElementById('delDate').max = iso(new Date()); document.getElementById('delRemarks').value = ''; delModal.show(); }
            document.getElementById('delGo').onclick = function () {
                const d = document.getElementById('delDate').value; if (!d) return alert('Please choose the delivery date.');
                this.disabled = true;
                const p = target.batch ? { action: 'mark_batch_delivered', batch_id: target.batch } : { action: 'mark_order_delivered', order_id: target.order };
                post({ ...p, delivery_date: d, remarks: document.getElementById('delRemarks').value.trim() }).then(r => {
                    this.disabled = false; if (!r.success) return alert(r.message || 'Could not save.');
                    delModal.hide(); say(target.batch ? 'Batch marked as delivered.' : 'Card marked as delivered.'); load();
                }).catch(() => { this.disabled = false; alert('Could not save.'); });
            };
            document.getElementById('undoGo').onclick = function () {
                const r = document.getElementById('undoRemarks').value.trim(); if (!r) return alert('Please say why.');
                this.disabled = true;
                post({ action: 'revert_to_pending', order_id: target.order, remarks: r }).then(x => {
                    this.disabled = false; if (!x.success) return alert(x.message || 'Could not undo.');
                    undoModal.hide(); say('Delivery undone. The card is back with the vendor.'); load();
                }).catch(() => { this.disabled = false; alert('Could not undo.'); });
            };
            function details(o) {
                document.getElementById('detTitle').textContent = o.studentname || o.student_id;
                document.getElementById('detSub').textContent = `${o.student_id} · ${o.batch_id}`;
                const body = document.getElementById('detBody'); body.innerHTML = '<div class="text-center py-4"><span class="spinner-border text-primary"></span></div>';
                det.show();
                get({ action: 'get_order_details_history', id: o.id }).then(r => {
                    if (!r.success) { body.innerHTML = `<div class="text-danger">${esc(r.message)}</div>`; return; }
                    const d = r.data, s = d.status;
                    const step = (cls, title, when, lines) => `<li class="${cls}"><span class="d"></span><b>${title}</b><div class="ih-sub">${when}</div>${lines.filter(Boolean).map(l => `<div class="small">${l}</div>`).join('')}</li>`;
                    body.innerHTML = `<div class="d-flex gap-2 mb-3">${pill(s)}<span class="rm-pill ${d.order_type === 'New' ? 'info' : 'muted'}">${esc(d.order_type)}</span>${d.payment_status ? `<span class="rm-pill muted">${esc(d.payment_status)}${d.payment_id ? ' · ' + esc(d.payment_id) : ''}</span>` : ''}</div>
                        <ul class="ih-tl">
                            ${step('ok', 'Requested', dt(d.order_date, true), [d.order_placed_by_name && 'by ' + esc(d.order_placed_by_name), d.remarks && '“' + esc(d.remarks) + '”', d.academic_year && 'Year ' + esc(d.academic_year)])}
                            ${step(s === 'Pending' ? 'now' : 'ok', s === 'Pending' ? 'Waiting to be ordered' : 'Ordered', d.ordered_date ? dt(d.ordered_date, true) : 'not yet', [d.vendor_name && 'Vendor: ' + esc(d.vendor_name)])}
                            ${d.pending_remarks ? step('now', 'Delivery undone', dt(d.updated_at, true), [d.updated_by_name && 'by ' + esc(d.updated_by_name), '“' + esc(d.pending_remarks) + '”']) : ''}
                            ${step(s === 'Delivered' ? 'ok' : (s === 'Ordered' ? 'now' : ''), s === 'Delivered' ? 'Delivered' : 'Not delivered yet', d.delivered_date && s === 'Delivered' ? dt(d.delivered_date) : '', s === 'Delivered' ? [d.delivered_by_name && 'by ' + esc(d.delivered_by_name), d.delivered_remarks && '“' + esc(d.delivered_remarks) + '”'] : [])}
                        </ul>`;
                }).catch(() => body.innerHTML = '<div class="text-danger">Could not load the details.</div>');
            }
            load();
        })();
    </script>
</body>

</html>
