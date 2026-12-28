<?php
/*
 * ID Card Order Management – collect ID card requests in batches, then Admin places the order with the vendor.
 *   Open batches (status Pending) on the left; the chosen batch on the right. Anyone can add people to a Public
 *   batch; Restricted batches are only for their creator and Admin. Admin places the order (vendor, date, remarks)
 *   and can export the batch. Data and rules live in id_process_order.php (unchanged API).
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

$isAdmin = $role === 'Admin';
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$st = pg_fetch_assoc(pg_query_params($con, "SELECT
        (SELECT COUNT(*) FROM id_card_batches WHERE status = 'Pending' AND (batch_type = 'Public' OR created_by = $1 OR $2)) AS open_batches,
        (SELECT COUNT(*) FROM id_card_orders o JOIN id_card_batches b ON b.batch_id = o.batch_id WHERE o.status = 'Pending' AND (b.batch_type = 'Public' OR b.created_by = $1 OR $2)) AS waiting,
        (SELECT COUNT(*) FROM id_card_orders WHERE status = 'Ordered') AS ordered,
        (SELECT COUNT(*) FROM id_card_orders WHERE status = 'Delivered' AND delivered_date >= date_trunc('month', CURRENT_DATE)) AS delivered_month", [$associatenumber, $isAdmin ? 't' : 'f'])) ?: [];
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
        .ic-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .ic-grid { display: grid; grid-template-columns: 300px minmax(0, 1fr); gap: 16px; align-items: start; }
        @media (max-width: 1100px) { .ic-grid { grid-template-columns: 1fr; } }
        .ic-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ic-list { padding: 10px; display: flex; flex-direction: column; gap: 8px; max-height: calc(100vh - 260px); overflow: auto; }
        .ic-b { border: 1px solid var(--rm-line); border-radius: 12px; padding: 10px 12px; cursor: pointer; background: #fff; transition: border-color .12s, box-shadow .12s; }
        .ic-b:hover { border-color: #b9c8ee; }
        .ic-b.on { border-color: var(--rm-brand); box-shadow: 0 0 0 1px var(--rm-brand) inset; background: #fafcff; }
        .ic-b .nm { font-weight: 650; }
        .ic-b .cnt { font-weight: 700; color: var(--rm-brand); }
        .ic-sub { font-size: .77rem; color: var(--rm-sub); }
        .ic-head { padding: 14px 16px; border-bottom: 1px solid var(--rm-line); display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: center; }
        table.ic-t { width: 100%; border-collapse: collapse; font-size: .85rem; }
        table.ic-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.ic-t td { padding: 9px 10px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        table.ic-t tr.sel td { background: #f3f7ff; }
        .ic-ph { width: 36px; height: 44px; border-radius: 6px; object-fit: cover; background: #eef2f8; display: inline-flex; align-items: center; justify-content: center; color: #9aa3b2; flex: none; }
        .ic-bar { position: sticky; bottom: 12px; z-index: 20; display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); flex-wrap: wrap; }
        .ic-type { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .ic-type input { display: none; }
        .ic-type label { border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px; cursor: pointer; margin: 0; }
        .ic-type input:checked + label { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .ic-type b { display: block; }
        .modal .select2-container { width: 100% !important; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="ic-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="d-flex gap-2"><a class="btn btn-light btn-sm" href="id_history.php"><i class="bi bi-clock-history"></i> Order history</a><button class="btn btn-primary btn-sm" id="newBatchBtn"><i class="bi bi-plus-lg"></i> New batch</button></div>
        </div>

        <section class="section">
            <div id="alertBox"></div>
            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-collection"></i><div class="k">Open batches</div><div class="v" id="stOpen"><?= (int)($st['open_batches'] ?? 0) ?></div><div class="n">collecting requests</div></div>
                <div class="rm-stat"><i class="bi bi-person-vcard"></i><div class="k">Cards waiting to be ordered</div><div class="v" id="stWait"><?= (int)($st['waiting'] ?? 0) ?></div><div class="n">in open batches</div></div>
                <a class="rm-stat text-decoration-none" href="id_history.php?status=Ordered"><i class="bi bi-truck"></i><div class="k">With the vendor</div><div class="v"><?= (int)($st['ordered'] ?? 0) ?></div><div class="n">ordered, not delivered yet</div></a>
                <a class="rm-stat text-decoration-none" href="id_history.php?status=Delivered"><i class="bi bi-check2-circle"></i><div class="k">Delivered this month</div><div class="v"><?= (int)($st['delivered_month'] ?? 0) ?></div><div class="n">cards handed over</div></a>
            </div>

            <div class="ic-grid">
                <div class="ic-card">
                    <div class="ic-head"><b>Open batches</b><span class="ic-sub" id="batchCount"></span></div>
                    <div class="ic-list" id="batchList"><div class="text-center py-4"><span class="spinner-border spinner-border-sm text-primary"></span></div></div>
                </div>
                <div class="ic-card" id="batchPane">
                    <div class="rm-empty py-5"><i class="bi bi-person-vcard"></i>Choose a batch on the left, or start a new one.</div>
                </div>
            </div>
        </section>
    </main>

    <!-- New batch -->
    <div class="modal fade" id="batchModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">New batch</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label class="form-label small fw-semibold" for="bName">Name <span class="ic-sub">(optional)</span></label>
                    <input class="form-control mb-3" id="bName" maxlength="100" placeholder="e.g. January – new admissions">
                    <label class="form-label small fw-semibold">Who can add to it</label>
                    <div class="ic-type">
                        <input type="radio" name="bType" id="tPub" value="Public" checked><label for="tPub"><b><i class="bi bi-people"></i> Public</b><span class="ic-sub">Anyone can add people to it</span></label>
                        <input type="radio" name="bType" id="tRes" value="Restricted"><label for="tRes"><b><i class="bi bi-lock"></i> Restricted</b><span class="ic-sub">Only you and Admin</span></label>
                    </div>
                    <div class="alert alert-warning py-2 small mt-3 mb-0" id="pubWarn" hidden>There is already an open public batch. Adding to it is usually better than starting another.</div>
                </div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="bCreate">Create batch</button></div>
            </div>
        </div>
    </div>

    <!-- Add people -->
    <div class="modal fade" id="addModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Add to the batch</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label class="form-label small fw-semibold">Students or associates *</label>
                    <select id="addWho" multiple></select>
                    <div class="ic-sub mt-1 mb-3">You can pick several. People already in this batch, or waiting in another batch, are skipped.</div>
                    <label class="form-label small fw-semibold">Card</label>
                    <div class="ic-type mb-3">
                        <input type="radio" name="aType" id="aNew" value="New" checked><label for="aNew"><b>New</b><span class="ic-sub">First ID card</span></label>
                        <input type="radio" name="aType" id="aRe" value="Reissue"><label for="aRe"><b>Reissue</b><span class="ic-sub">Lost or damaged card</span></label>
                    </div>
                    <div class="mb-3" id="aPayBox" hidden><label class="form-label small fw-semibold" for="aPay">Payment *</label>
                        <select class="form-select" id="aPay"><option value="">Choose</option><option>Paid</option><option>Unpaid</option><option>Partial Payment</option><option>Fee Waived</option></select></div>
                    <label class="form-label small fw-semibold" for="aRemarks">Remarks</label>
                    <textarea class="form-control" id="aRemarks" rows="2" maxlength="500"></textarea>
                </div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="aGo"><i class="bi bi-plus-lg"></i> Add</button></div>
            </div>
        </div>
    </div>

    <!-- Edit one -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title mb-0">Edit</h5><div class="ic-sub" id="eWho"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="eId">
                    <div class="row g-2 mb-2">
                        <div class="col-6"><label class="form-label small fw-semibold" for="eType">Card</label><select class="form-select" id="eType"><option>New</option><option>Reissue</option></select></div>
                        <div class="col-6"><label class="form-label small fw-semibold" for="ePay">Payment</label><select class="form-select" id="ePay"><option value="">—</option><option>Paid</option><option>Unpaid</option><option>Partial Payment</option><option>Fee Waived</option></select></div>
                    </div>
                    <div class="mb-2"><label class="form-label small fw-semibold" for="ePid">Payment ID</label><input class="form-control" id="ePid" maxlength="60"></div>
                    <label class="form-label small fw-semibold" for="eRemarks">Remarks</label><textarea class="form-control" id="eRemarks" rows="2" maxlength="500"></textarea>
                </div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="eGo">Save</button></div>
            </div>
        </div>
    </div>

    <!-- Place order (Admin) -->
    <div class="modal fade" id="orderModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title mb-0">Place the order</h5><div class="ic-sub" id="oWhat"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-semibold" for="oVendor">Vendor *</label><input class="form-control" id="oVendor" maxlength="120" list="vendorList"><datalist id="vendorList"></datalist></div>
                    <div class="mb-2"><label class="form-label small fw-semibold" for="oDate">Ordered on *</label><input type="datetime-local" class="form-control" id="oDate"></div>
                    <label class="form-label small fw-semibold" for="oRemarks">Remarks for the order</label><textarea class="form-control" id="oRemarks" rows="2" maxlength="500"></textarea>
                    <div class="ic-sub mt-2">All cards in the batch move to <b>Ordered</b>. You'll find them in Order history to mark as delivered.</div>
                </div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="oGo"><i class="bi bi-send-check"></i> Place order</button></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const API = 'id_process_order.php', ME = <?= json_encode($associatenumber) ?>, IS_ADMIN = <?= json_encode($isAdmin) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const dt = s => s ? new Date(String(s).replace(' ', 'T')).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
            const get = p => fetch(API + '?' + new URLSearchParams(p)).then(r => r.json());
            const post = p => fetch(API, { method: 'POST', body: new URLSearchParams(p) }).then(r => r.json());
            const say = (m, t = 'success') => { const b = document.getElementById('alertBox'); b.innerHTML = `<div class="alert alert-${t} alert-dismissible fade show" style="white-space:pre-line">${esc(m)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`; if (t === 'success') setTimeout(() => b.innerHTML = '', 6000); };
            const M = id => new bootstrap.Modal(document.getElementById(id));
            const batchModal = M('batchModal'), addModal = M('addModal'), editModal = M('editModal'), orderModal = M('orderModal');
            let batches = [], cur = new URLSearchParams(location.search).get('batch'), curData = null;

            // ---------- Batch list ----------
            function loadList() {
                return get({ action: 'get_open_batches' }).then(d => {
                    batches = (d.data || []).filter(b => b.batch_type !== 'Restricted' || b.created_by === ME || IS_ADMIN);
                    document.getElementById('batchCount').textContent = batches.length ? batches.length + ' open' : '';
                    document.getElementById('stOpen').textContent = batches.length;
                    document.getElementById('stWait').textContent = batches.reduce((n, b) => n + (+b.item_count || 0), 0);
                    document.getElementById('batchList').innerHTML = batches.length ? batches.map(b => `<div class="ic-b ${b.batch_id === cur ? 'on' : ''}" data-id="${esc(b.batch_id)}">
                        <div class="d-flex justify-content-between gap-2"><span class="nm">${esc(b.batch_name || 'ID card batch')}</span><span class="rm-pill ${b.batch_type === 'Public' ? 'info' : 'muted'}">${b.batch_type === 'Public' ? 'Public' : '<i class="bi bi-lock"></i> Restricted'}</span></div>
                        <div class="ic-sub">${esc(b.batch_id)}</div>
                        <div class="d-flex justify-content-between mt-1"><span class="ic-sub"><i class="bi bi-person"></i> ${esc(b.created_by_name)} · ${dt(b.created_date)}</span><span class="cnt">${+b.item_count} <span class="ic-sub">card${+b.item_count === 1 ? '' : 's'}</span></span></div></div>`).join('')
                        : '<div class="rm-empty py-4"><i class="bi bi-inbox"></i>No open batches. Start a new one.</div>';
                    if (!cur && batches.length) cur = batches[0].batch_id;
                }).catch(() => document.getElementById('batchList').innerHTML = '<div class="text-danger small p-2">Could not load the batches.</div>');
            }
            document.getElementById('batchList').addEventListener('click', e => { const b = e.target.closest('.ic-b'); if (b) open(b.dataset.id); });

            // ---------- One batch ----------
            function open(id) {
                cur = id;
                document.querySelectorAll('.ic-b').forEach(x => x.classList.toggle('on', x.dataset.id === id));
                const u = new URL(location.href); u.searchParams.set('batch', id); history.replaceState(null, '', u);
                const pane = document.getElementById('batchPane');
                pane.innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span></div>';
                get({ action: 'get_batch_details', batch_id: id }).then(d => {
                    if (!d.success) { pane.innerHTML = `<div class="rm-empty py-5"><i class="bi bi-exclamation-circle"></i>${esc(d.message || 'Batch not found')}</div>`; return; }
                    curData = d; draw();
                }).catch(() => pane.innerHTML = '<div class="rm-empty py-5"><i class="bi bi-wifi-off"></i>Could not load the batch.</div>');
            }
            function draw() {
                const { batch: b, items } = curData, pane = document.getElementById('batchPane');
                const canAdd = b.status === 'Pending';                                   // anyone who can see an open batch can add to it
                const canEdit = b.status === 'Pending' && (b.created_by === ME || IS_ADMIN);   // edit / remove: batch creator or Admin
                const reissues = items.filter(i => i.order_type === 'Reissue').length;
                pane.innerHTML = `<div class="ic-head"><div><div class="d-flex gap-2 align-items-center flex-wrap"><b style="font-size:1.05rem">${esc(b.batch_name || 'ID card batch')}</b>
                        <span class="rm-pill ${b.batch_type === 'Public' ? 'info' : 'muted'}">${esc(b.batch_type)}</span><span class="rm-pill ${b.status === 'Pending' ? 'wait' : 'ok'}">${b.status === 'Pending' ? 'Collecting' : esc(b.status)}</span></div>
                        <div class="ic-sub">${esc(b.batch_id)} · started by ${esc(b.created_by_name)} on ${dt(b.created_date)} · ${items.length} card${items.length === 1 ? '' : 's'}${reissues ? ` (${reissues} reissue)` : ''}</div></div>
                        ${canAdd ? '<button class="btn btn-sm btn-primary" id="addBtn"><i class="bi bi-person-plus"></i> Add people</button>' : ''}</div>
                    ${items.length ? `<div class="table-responsive"><table class="ic-t"><thead><tr>${IS_ADMIN ? '<th style="width:32px"><input type="checkbox" class="form-check-input" id="selAll"></th>' : ''}<th>Person</th><th>Card</th><th>Payment</th><th>Remarks</th><th>Issued before</th><th>Requested</th>${canEdit ? '<th></th>' : ''}</tr></thead><tbody>
                        ${items.map(i => `<tr data-id="${i.id}">
                            ${IS_ADMIN ? `<td><input type="checkbox" class="form-check-input pick" value="${i.id}"></td>` : ''}
                            <td><div class="d-flex gap-2 align-items-center">${i.photourl ? `<img class="ic-ph" src="${esc(i.photourl)}" alt="" loading="lazy" onerror="this.outerHTML='<span class=&quot;ic-ph&quot;><i class=&quot;bi bi-person&quot;></i></span>'">` : '<span class="ic-ph"><i class="bi bi-person"></i></span>'}
                                <div><b>${esc(i.studentname || '—')}</b><div class="ic-sub">${esc(i.student_id)}${i.class ? ' · ' + esc(i.class) : ''}${i.filterstatus && i.filterstatus !== 'Active' ? ` · <span class="text-danger">${esc(i.filterstatus)}</span>` : ''}</div></div></div></td>
                            <td><span class="rm-pill ${i.order_type === 'New' ? 'info' : 'muted'}">${esc(i.order_type)}</span></td>
                            <td>${esc(i.payment_status || '—')}${i.payment_id ? `<div class="ic-sub">${esc(i.payment_id)}</div>` : ''}</td>
                            <td class="ic-sub" style="max-width:200px">${esc(i.remarks || '—')}</td>
                            <td>${+i.times_issued ? `${+i.times_issued}×<div class="ic-sub">last ${dt(i.last_issued)}</div>` : '<span class="ic-sub">never</span>'}</td>
                            <td>${esc(i.order_placed_by_name)}<div class="ic-sub">${dt(i.order_date)}</div></td>
                            ${canEdit ? `<td class="text-end" style="white-space:nowrap"><button class="btn btn-sm btn-light js-edit" title="Edit"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-light js-rm" title="Remove"><i class="bi bi-trash"></i></button></td>` : ''}
                        </tr>`).join('')}</tbody></table></div>`
                        : `<div class="rm-empty py-5"><i class="bi bi-person-vcard"></i>No one in this batch yet.${canAdd ? '<div class="mt-2"><button class="btn btn-sm btn-primary" id="addBtn2"><i class="bi bi-person-plus"></i> Add people</button></div>' : ''}</div>`}
                    ${IS_ADMIN && items.length ? `<div class="ic-bar"><span id="selInfo">${items.length} card${items.length === 1 ? '' : 's'} in this batch</span><span class="d-flex gap-2">
                        <button class="btn btn-sm btn-outline-light" id="expBtn"><i class="bi bi-download"></i> <span id="expLabel">Export all</span></button>
                        ${b.status === 'Pending' ? '<button class="btn btn-sm btn-success" id="placeBtn"><i class="bi bi-send-check"></i> Place order</button>' : ''}</span></div>` : ''}`;
                ['addBtn', 'addBtn2'].forEach(x => document.getElementById(x)?.addEventListener('click', openAdd));
                const picks = () => [...pane.querySelectorAll('.pick:checked')].map(c => c.value);
                const sync = () => {
                    const n = picks().length;
                    pane.querySelectorAll('.pick').forEach(c => c.closest('tr').classList.toggle('sel', c.checked));
                    const lab = document.getElementById('expLabel'); if (lab) lab.textContent = n ? `Export ${n} selected` : 'Export all';
                    const info = document.getElementById('selInfo'); if (info) info.textContent = n ? `${n} of ${items.length} selected` : `${items.length} card${items.length === 1 ? '' : 's'} in this batch`;
                };
                document.getElementById('selAll')?.addEventListener('change', e => { pane.querySelectorAll('.pick').forEach(c => c.checked = e.target.checked); sync(); });
                pane.addEventListener('change', e => { if (e.target.classList.contains('pick')) sync(); });
                document.getElementById('expBtn')?.addEventListener('click', () => { const ids = picks(); location.href = 'id_export_batch.php?batch_id=' + encodeURIComponent(b.batch_id) + (ids.length ? '&ids=' + ids.join(',') : ''); });
                document.getElementById('placeBtn')?.addEventListener('click', () => {
                    document.getElementById('oWhat').textContent = `${b.batch_name || b.batch_id} · ${items.length} card${items.length === 1 ? '' : 's'}`;
                    const now = new Date(); now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                    document.getElementById('oDate').value = now.toISOString().slice(0, 16);
                    try { const v = JSON.parse(localStorage.getItem('icVendors') || '[]'); document.getElementById('vendorList').innerHTML = v.map(x => `<option value="${esc(x)}">`).join(''); if (v[0]) document.getElementById('oVendor').value = v[0]; } catch (e) {}
                    orderModal.show();
                });
                pane.querySelectorAll('.js-edit').forEach(btn => btn.onclick = () => {
                    const i = items.find(x => x.id == btn.closest('tr').dataset.id);
                    document.getElementById('eId').value = i.id; document.getElementById('eWho').textContent = `${i.studentname} · ${i.student_id}`;
                    document.getElementById('eType').value = i.order_type; document.getElementById('ePay').value = i.payment_status || '';
                    document.getElementById('ePid').value = i.payment_id || ''; document.getElementById('eRemarks').value = i.remarks || '';
                    editRules(); editModal.show();
                });
                pane.querySelectorAll('.js-rm').forEach(btn => btn.onclick = () => {
                    const i = items.find(x => x.id == btn.closest('tr').dataset.id);
                    if (!confirm(`Remove ${i.studentname} (${i.student_id}) from this batch?`)) return;
                    post({ action: 'remove_item', id: i.id }).then(d => { if (d.success) { say('Removed.'); refresh(); } else say(d.message || 'Could not remove.', 'danger'); });
                });
            }
            const refresh = () => loadList().then(() => cur && open(cur));

            // ---------- New batch ----------
            document.getElementById('newBatchBtn').onclick = () => { document.getElementById('bName').value = ''; document.getElementById('tPub').checked = true; pubWarn(); batchModal.show(); };
            const pubWarn = () => document.getElementById('pubWarn').hidden = !(document.getElementById('tPub').checked && batches.some(b => b.batch_type === 'Public'));
            document.querySelectorAll('[name=bType]').forEach(r => r.onchange = pubWarn);
            document.getElementById('bCreate').onclick = function () {
                const type = document.querySelector('[name=bType]:checked').value;
                this.disabled = true;
                post({ action: 'create_batch', batch_name: document.getElementById('bName').value.trim(), batch_type: type, created_by: ME }).then(d => {
                    this.disabled = false;
                    if (!d.success) return alert(d.message || 'Could not create the batch.');
                    batchModal.hide(); cur = d.batch_id; refresh(); say('Batch started. Add people to it.');
                }).catch(() => { this.disabled = false; alert('Could not create the batch.'); });
            };

            // ---------- Add people ----------
            $('#addWho').select2({
                ajax: { url: 'search_beneficiaries.php', dataType: 'json', delay: 400, data: p => ({ q: p.term, isStockout: true }), processResults: d => ({ results: d.results || [] }), cache: true },
                minimumInputLength: 2, placeholder: 'Type a name or ID', theme: 'bootstrap-5', width: '100%', dropdownParent: $('#addModal')
            });
            const payRule = () => { const re = document.getElementById('aRe').checked; document.getElementById('aPayBox').hidden = !re; if (!re) document.getElementById('aPay').value = ''; };
            document.querySelectorAll('[name=aType]').forEach(r => r.onchange = payRule);
            function openAdd() { $('#addWho').val(null).trigger('change'); document.getElementById('aNew').checked = true; document.getElementById('aRemarks').value = ''; payRule(); addModal.show(); }
            document.getElementById('aGo').onclick = async function () {
                const ids = $('#addWho').val() || [], type = document.querySelector('[name=aType]:checked').value, pay = document.getElementById('aPay').value;
                if (!ids.length) return alert('Please choose at least one person.');
                if (type === 'Reissue' && !pay) return alert('Please choose the payment for a reissue.');
                const inBatch = new Set((curData?.items || []).map(i => i.student_id));
                const fresh = ids.filter(i => !inBatch.has(i)), skipped = ids.filter(i => inBatch.has(i));
                this.disabled = true; this.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Adding…';
                const res = await Promise.all(fresh.map(id => post({ action: 'add', batch_id: cur, student_id: id, order_type: type, payment_status: pay, remarks: document.getElementById('aRemarks').value.trim() }).catch(() => ({ success: false, message: 'Network error', student_id: id }))));
                this.disabled = false; this.innerHTML = '<i class="bi bi-plus-lg"></i> Add';
                const ok = res.filter(r => r.success).length, bad = res.filter(r => !r.success);
                addModal.hide(); refresh();
                let m = `Added ${ok} of ${ids.length}.`;
                if (skipped.length) m += `\nAlready in this batch: ${skipped.join(', ')}`;
                bad.forEach(r => m += `\n${r.student_id || ''}: ${r.message}`);
                say(m, bad.length || skipped.length ? 'warning' : 'success');
            };

            // ---------- Edit ----------
            function editRules() {
                const re = document.getElementById('eType').value === 'Reissue', pay = document.getElementById('ePay'), pid = document.getElementById('ePid');
                pay.disabled = !re; if (!re) pay.value = '';
                pid.disabled = !(re && pay.value === 'Paid'); if (pid.disabled) pid.value = '';
            }
            ['eType', 'ePay'].forEach(id => document.getElementById(id).onchange = editRules);
            document.getElementById('eGo').onclick = () => {
                const t = document.getElementById('eType').value, p = document.getElementById('ePay').value, pid = document.getElementById('ePid').value.trim();
                if (t === 'Reissue' && !p) return alert('Please choose the payment for a reissue.');
                if (t === 'Reissue' && p === 'Paid' && !pid) return alert('Please enter the payment ID.');
                post({ action: 'update_order', id: document.getElementById('eId').value, order_type: t, payment_status: p, payment_id: pid, remarks: document.getElementById('eRemarks').value.trim() })
                    .then(d => { if (d.success) { editModal.hide(); say('Saved.'); open(cur); } else alert(d.message || 'Could not save.'); });
            };

            // ---------- Place order (Admin) ----------
            document.getElementById('oGo').onclick = function () {
                const v = document.getElementById('oVendor').value.trim(), dte = document.getElementById('oDate').value;
                if (!v) return alert('Please enter the vendor.');
                if (!dte) return alert('Please choose when it was ordered.');
                this.disabled = true;
                post({ action: 'place_orders', batch_ids: JSON.stringify([cur]), vendor_name: v, order_date: dte.replace('T', ' ') + ':00', admin_remarks: document.getElementById('oRemarks').value.trim() }).then(d => {
                    this.disabled = false;
                    if (!d.success) return alert(d.message || 'Could not place the order.');
                    try { const list = JSON.parse(localStorage.getItem('icVendors') || '[]').filter(x => x !== v); list.unshift(v); localStorage.setItem('icVendors', JSON.stringify(list.slice(0, 8))); } catch (e) {}
                    orderModal.hide(); say(`Order placed with ${v}. Track it in Order history.`); cur = null; history.replaceState(null, '', 'icom.php');
                    document.getElementById('batchPane').innerHTML = `<div class="rm-empty py-5"><i class="bi bi-truck"></i>Order placed. <a href="id_history.php?status=Ordered">Open Order history</a></div>`;
                    loadList();
                }).catch(() => { this.disabled = false; alert('Could not place the order.'); });
            };

            loadList().then(() => cur ? open(cur) : null);
        })();
    </script>
</body>

</html>
