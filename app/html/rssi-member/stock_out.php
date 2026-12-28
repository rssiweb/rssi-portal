<?php
/*
 * Stock Out – record items given out to one or more people (students, associates, beneficiaries).
 *   Build a bag of items (one by one, or from a saved item group), choose who received them, save.
 *   One stock_out row per item per person (as before). Quantity is per person; the total given out
 *   (quantity × people) cannot be more than what is in stock.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/stock_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : '';
    $desc = htmlspecialchars(trim((string)($_POST['description'] ?? '')), ENT_QUOTES, 'UTF-8');   // stored escaped, as before
    $people = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), (array)($_POST['distributed_to'] ?? [])), 'strlen')));
    $items = [];
    foreach ((array)($_POST['item_distributed'] ?? []) as $i => $item) {
        $item = (int)$item; $unit = (int)($_POST['unit'][$i] ?? 0); $qty = (string)($_POST['quantity_distributed'][$i] ?? '');
        if ($item && $unit && is_numeric($qty) && (float)$qty > 0) $items[] = [$item, $unit, (float)$qty];
    }
    $err = !$date ? 'Please choose the date.' : (!$people ? 'Please choose who received the items.' : (!$items ? 'Please add at least one item.' : ''));
    if (!$err) {
        foreach ($items as [$item, $unit, $qty]) {
            $lv = st_levels($con, 'i.item_id = $1 AND u.unit_id = $2', [$item, $unit]);
            $have = $lv ? (float)$lv[0]['in_stock'] : 0;
            if ($qty * count($people) > $have + 1e-9) { $err = 'Not enough ' . ($lv[0]['item_name'] ?? 'stock') . ': ' . st_num($qty * count($people)) . ' needed, ' . st_num($have) . ' in stock.'; break; }
        }
    }
    if (!$err) {
        pg_query($con, 'BEGIN');
        $ts = date('Y-m-d H:i:s');
        $ok = true;
        foreach ($items as [$item, $unit, $qty]) foreach ($people as $p) {
            if (!pg_query_params($con, "INSERT INTO stock_out (date, item_distributed, unit, description, quantity_distributed, distributed_to, distributed_by, timestamp) VALUES ($1, $2, $3, $4, $5, $6, $7, $8)",
                [$date, $item, $unit, $desc, $qty, $p, $associatenumber, $ts])) { $ok = false; break 2; }
        }
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        $_SESSION['st_msg'] = $ok ? ['ok', 'Saved: ' . count($items) . ' item' . (count($items) === 1 ? '' : 's') . ' given to ' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . '.'] : ['bad', 'Could not save. Nothing was recorded. Please try again.'];
    } else $_SESSION['st_msg'] = ['bad', $err];
    header('Location: stock_out.php');
    exit;
}

$msg = $_SESSION['st_msg'] ?? null;
unset($_SESSION['st_msg']);
$recent = pg_fetch_all(pg_query($con, "SELECT d.timestamp, d.date, d.description, i.item_name, u.unit_name, d.quantity_distributed, d.distributed_to,
        COALESCE(m.fullname, s.studentname, h.name) AS to_name, b.fullname AS by_name
    FROM (SELECT * FROM stock_out ORDER BY timestamp DESC NULLS LAST LIMIT 60) d JOIN stock_item i ON i.item_id = d.item_distributed LEFT JOIN stock_item_unit u ON u.unit_id = d.unit
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = d.distributed_to LEFT JOIN rssimyprofile_student s ON s.student_id = d.distributed_to
    LEFT JOIN public_health_records h ON h.id::text = d.distributed_to LEFT JOIN rssimyaccount_members b ON b.associatenumber = d.distributed_by
    ORDER BY d.timestamp DESC NULLS LAST")) ?: [];
// group the recent rows by one save (same time + person who saved)
$saves = [];
foreach ($recent as $r) {
    $k = $r['timestamp'] . '|' . $r['by_name'];
    $saves[$k] = $saves[$k] ?? ['when' => $r['timestamp'], 'date' => $r['date'], 'by' => $r['by_name'], 'desc' => $r['description'], 'items' => [], 'people' => []];
    $saves[$k]['items'][$r['item_name'] . ' ' . st_num($r['quantity_distributed']) . ' ' . $r['unit_name']] = true;
    $saves[$k]['people'][$r['to_name'] ?: $r['distributed_to']] = true;
}
$saves = array_slice(array_values($saves), 0, 12);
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <?= st_css() ?>
    <style>
        .so-step { display: flex; gap: 10px; align-items: center; font-weight: 650; margin: 6px 0 10px; }
        .so-step span { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-size: .8rem; }
        .so-add { display: grid; grid-template-columns: minmax(0, 1fr) 120px auto; gap: 8px; align-items: end; }
        @media (max-width: 760px) { .so-add { grid-template-columns: 1fr; } }
        .so-bag { border: 1px dashed #cfd8e6; border-radius: 12px; min-height: 70px; }
        .so-bag .row-i { display: grid; grid-template-columns: minmax(0, 1fr) 110px 70px 36px; gap: 8px; align-items: center; padding: 8px 12px; border-bottom: 1px solid #eef1f5; }
        .so-bag .row-i:last-child { border-bottom: 0; }
        .so-bag .row-i.bad { background: #fff7f7; }
        .so-save { position: sticky; bottom: 12px; z-index: 10; display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin-top: 14px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); flex-wrap: wrap; }
        .so-hist { padding: 10px 14px; border-bottom: 1px solid #eef1f5; font-size: .84rem; }
        .so-hist:last-child { border-bottom: 0; }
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
            <?= st_nav('stock_out.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="st-grid">
                <form method="post" class="st-card st-pad" id="outForm" autocomplete="off">
                    <div class="so-step"><span>1</span> What is given out</div>
                    <div class="so-add mb-2">
                        <div><label class="form-label">Item</label><select id="newItem"></select></div>
                        <div><label class="form-label" for="newQty">Quantity <span class="fw-normal" id="newUnit"></span></label><input type="number" step="any" min="0.01" class="form-control" id="newQty" placeholder="0"></div>
                        <button type="button" class="btn btn-primary" id="addItem"><i class="bi bi-plus-lg"></i> Add</button>
                    </div>
                    <div class="st-sub mb-2">or use a saved group: <select id="grp" style="width:240px"></select> <a href="group_management.php" class="ms-1">manage groups</a></div>
                    <div class="so-bag mb-3" id="bag"></div>

                    <div class="so-step"><span>2</span> Who received it</div>
                    <select id="to" name="distributed_to[]" multiple></select>
                    <div class="st-sub mt-1 mb-3">The quantity above is for each person. Choose several people to give the same items to each.</div>

                    <div class="so-step"><span>3</span> When</div>
                    <div class="row g-2">
                        <div class="col-md-4"><label class="form-label" for="date">Date *</label><input type="date" class="form-control" id="date" name="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                        <div class="col-md-8"><label class="form-label" for="description">Notes</label><input class="form-control" id="description" name="description" maxlength="500" placeholder="e.g. Monthly ration kit"></div>
                    </div>
                    <div id="hidden"></div>
                    <div class="so-save"><span id="sumTxt">Add items to the bag</span><button class="btn btn-success btn-sm" id="saveBtn"><i class="bi bi-check2"></i> Save stock out</button></div>
                </form>

                <div class="st-card">
                    <div class="st-head"><h6>Recently given out</h6><a class="st-sub" href="inventory-insights.php?view=stock_distribution">All records</a></div>
                    <?php if (!$saves): ?><div class="rm-empty py-4"><i class="bi bi-inbox"></i>Nothing recorded yet.</div><?php else: ?>
                        <div style="max-height:640px;overflow:auto">
                            <?php foreach ($saves as $s): $pp = array_keys($s['people']); ?>
                                <div class="so-hist"><div class="d-flex justify-content-between gap-2"><b><?= $h(count($pp) === 1 ? $pp[0] : count($pp) . ' people') ?></b><span class="st-sub"><?= $s['date'] ? date('d M Y', strtotime($s['date'])) : '' ?></span></div>
                                    <div class="st-sub"><?= $h(implode(' · ', array_keys($s['items']))) ?></div>
                                    <div class="st-sub"><?= $s['by'] ? 'by ' . $h($s['by']) : '' ?><?= $s['desc'] ? ' · ' . $h(html_entity_decode($s['desc'])) : '' ?></div></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <!-- Group review -->
    <div class="modal fade" id="grpModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title mb-0" id="grpTitle">Group</h5><div class="st-sub">Check the quantities, then add them to the bag.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body p-0" id="grpBody"></div>
                <div class="modal-footer"><button class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="grpAdd">Add to bag</button></div>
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
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const num = n => String(Math.round(n * 100) / 100);
            let bag = [];   // {item, unit, name, unitName, qty, stock}
            const people = () => ($('#to').val() || []).length || 1;

            $('#newItem').select2({
                ajax: { url: 'search_products.php', dataType: 'json', delay: 250, data: p => ({ search: p.term, for_stock_management: true }),
                    processResults: d => ({ results: (d.products || d.results || []).map(i => ({ id: (i.id || i.item_id) + '|' + i.unit_id, item: i.id || i.item_id, unit: i.unit_id, name: i.name || i.item_name, unitName: i.unit_name || '', stock: +i.in_stock || 0,
                        text: `${i.name || i.item_name} – ${i.unit_name || ''} (${+i.in_stock || 0} in stock)`, disabled: (+i.in_stock || 0) <= 0 })) }), cache: true },
                minimumInputLength: 2, placeholder: 'Search an item in stock', theme: 'bootstrap-5', width: '100%'
            }).on('select2:select', e => { document.getElementById('newUnit').textContent = e.params.data.unitName ? '(' + e.params.data.unitName + ')' : ''; document.getElementById('newQty').focus(); });
            $('#to').select2({
                ajax: { url: 'search_beneficiaries.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isStockout: true }), processResults: d => ({ results: d.results || [] }), cache: true },
                minimumInputLength: 2, placeholder: 'Search students, associates or beneficiaries', theme: 'bootstrap-5', width: '100%'
            }).on('change', draw);
            $('#grp').select2({
                ajax: { url: 'search_groups.php', dataType: 'json', delay: 250, data: p => ({ q: p.term || '' }), processResults: d => ({ results: d.results || [] }), cache: true },
                placeholder: 'Choose a group', allowClear: true, theme: 'bootstrap-5', width: '240px', minimumInputLength: 0
            }).on('select2:select', e => openGroup(e.params.data));

            function add(it, qty) {
                const ex = bag.find(b => b.item == it.item && b.unit == it.unit);
                if (ex) { ex.qty = Math.round((ex.qty + qty) * 100) / 100; ex.stock = it.stock; } else bag.push({ ...it, qty });
                draw();
            }
            document.getElementById('addItem').onclick = () => {
                const d = $('#newItem').select2('data')[0], q = +document.getElementById('newQty').value;
                if (!d || !d.item) return alert('Please choose the item.');
                if (!(q > 0)) return alert('Please enter the quantity.');
                add({ item: d.item, unit: d.unit, name: d.name, unitName: d.unitName, stock: d.stock }, q);
                $('#newItem').val(null).trigger('change'); document.getElementById('newQty').value = ''; document.getElementById('newUnit').textContent = '';
            };
            document.getElementById('newQty').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); document.getElementById('addItem').click(); } });

            function draw() {
                const n = people(), box = document.getElementById('bag');
                box.innerHTML = bag.length ? bag.map((b, i) => {
                    const total = b.qty * n, bad = total > b.stock + 1e-9;
                    return `<div class="row-i ${bad ? 'bad' : ''}"><div><b>${esc(b.name)}</b><div class="st-sub">${num(b.stock)} ${esc(b.unitName)} in stock${n > 1 ? ` · ${num(total)} for ${n} people` : ''}${bad ? ' · <span class="st-out">not enough</span>' : ''}</div></div>
                        <input type="number" step="any" min="0.01" class="form-control form-control-sm" value="${b.qty}" data-i="${i}"><span class="st-sub">${esc(b.unitName)}</span>
                        <button type="button" class="btn btn-sm btn-light" data-rm="${i}" title="Remove"><i class="bi bi-x-lg"></i></button></div>`;
                }).join('') : '<div class="rm-empty py-3"><i class="bi bi-bag"></i>The bag is empty. Add items above.</div>';
                document.getElementById('hidden').innerHTML = bag.map(b => `<input type="hidden" name="item_distributed[]" value="${b.item}"><input type="hidden" name="unit[]" value="${b.unit}"><input type="hidden" name="quantity_distributed[]" value="${b.qty}">`).join('');
                const p = ($('#to').val() || []).length;
                document.getElementById('sumTxt').textContent = bag.length ? `${bag.length} item${bag.length === 1 ? '' : 's'}${p ? ` · to ${p} ${p === 1 ? 'person' : 'people'}` : ' · choose who received them'}` : 'Add items to the bag';
            }
            document.getElementById('bag').addEventListener('input', e => { const i = e.target.dataset.i; if (i !== undefined) { bag[i].qty = +e.target.value || 0; const h = document.getElementById('hidden').querySelectorAll('[name="quantity_distributed[]"]')[i]; if (h) h.value = bag[i].qty; } });
            document.getElementById('bag').addEventListener('change', e => { if (e.target.dataset.i !== undefined) draw(); });
            document.getElementById('bag').addEventListener('click', e => { const r = e.target.closest('[data-rm]'); if (r) { bag.splice(+r.dataset.rm, 1); draw(); } });

            // ---------- groups ----------
            const grpModal = new bootstrap.Modal(document.getElementById('grpModal'));
            let grpItems = [];
            function openGroup(g) {
                document.getElementById('grpTitle').textContent = g.text;
                document.getElementById('grpBody').innerHTML = '<div class="text-center py-4"><span class="spinner-border text-primary"></span></div>';
                grpModal.show();
                fetch('get_group_items.php?group_id=' + encodeURIComponent(g.id) + '&with_stock=true').then(r => r.json()).then(list => {
                    grpItems = list.map(x => ({ item: x.item_id, unit: x.unit_id, name: x.item_name, unitName: x.unit_name, stock: +x.in_stock || 0, qty: +x.quantity || 1, use: (+x.in_stock || 0) > 0 }));
                    document.getElementById('grpBody').innerHTML = grpItems.length ? `<table class="st-t"><thead><tr><th style="width:36px"></th><th>Item</th><th class="num">In stock</th><th style="width:130px">Quantity</th></tr></thead><tbody>
                        ${grpItems.map((x, i) => `<tr><td><input type="checkbox" class="form-check-input" data-use="${i}" ${x.use ? 'checked' : 'disabled'}></td><td><b>${esc(x.name)}</b> <span class="st-sub">${esc(x.unitName)}</span>${x.stock <= 0 ? ' <span class="st-out">out of stock</span>' : ''}</td>
                            <td class="num">${num(x.stock)}</td><td><input type="number" step="any" min="0.01" class="form-control form-control-sm" data-q="${i}" value="${x.qty}" ${x.stock <= 0 ? 'disabled' : ''}></td></tr>`).join('')}</tbody></table>`
                        : '<div class="rm-empty py-4"><i class="bi bi-collection"></i>This group has no items.</div>';
                }).catch(() => document.getElementById('grpBody').innerHTML = '<div class="text-danger p-3">Could not load the group.</div>');
            }
            document.getElementById('grpAdd').onclick = () => {
                document.querySelectorAll('#grpBody [data-q]').forEach(el => grpItems[+el.dataset.q].qty = +el.value || 0);
                document.querySelectorAll('#grpBody [data-use]').forEach(el => grpItems[+el.dataset.use].use = el.checked);
                const use = grpItems.filter(x => x.use && x.qty > 0);
                if (!use.length) return alert('No items to add.');
                use.forEach(x => add(x, x.qty));
                grpModal.hide(); $('#grp').val(null).trigger('change');
            };

            document.getElementById('outForm').addEventListener('submit', e => {
                draw();
                if (!bag.length) { e.preventDefault(); return alert('Please add at least one item.'); }
                if (!($('#to').val() || []).length) { e.preventDefault(); return alert('Please choose who received the items.'); }
                const n = people(), short = bag.filter(b => b.qty * n > b.stock + 1e-9);
                if (bag.some(b => !(b.qty > 0))) { e.preventDefault(); return alert('Every item needs a quantity above 0.'); }
                if (short.length) { e.preventDefault(); return alert('Not enough stock for: ' + short.map(b => `${b.name} (${num(b.qty * n)} needed, ${num(b.stock)} in stock)`).join(', ')); }
                if (!confirm(`Save ${bag.length} item(s) given to ${n} ${n === 1 ? 'person' : 'people'}?`)) { e.preventDefault(); return; }
                const b = document.getElementById('saveBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
            draw();
        })();
    </script>
</body>

</html>
