<?php
/*
 * Stock In – record items received (purchase, donation…), several items at once.
 *   An item keeps the unit it was first received in, so its stock adds up (same rule as before).
 *   All rows are checked first and saved together, so a problem in one row saves nothing.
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
$units = pg_fetch_all(pg_query($con, "SELECT unit_id AS id, unit_name AS text FROM stock_item_unit WHERE COALESCE(is_active, true) ORDER BY unit_name")) ?: [];
$unitName = array_column($units, 'text', 'id');
// unit each item was last received in
$itemUnits = [];
foreach (pg_fetch_all(pg_query($con, "SELECT DISTINCT ON (item_id) item_id, unit_id FROM stock_add WHERE unit_id IS NOT NULL ORDER BY item_id, timestamp DESC")) ?: [] as $r) $itemUnits[$r['item_id']] = $r['unit_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date_received'] ?? '') ? $_POST['date_received'] : '';
    $source = htmlspecialchars(trim((string)($_POST['source'] ?? '')), ENT_QUOTES, 'UTF-8');          // stored escaped, as before
    $desc = htmlspecialchars(trim((string)($_POST['description'] ?? '')), ENT_QUOTES, 'UTF-8');
    $rows = [];
    $err = '';
    foreach ((array)($_POST['item_id'] ?? []) as $i => $item) {
        $item = (int)$item; $unit = (int)($_POST['unit_id'][$i] ?? 0); $qty = (string)($_POST['quantity_received'][$i] ?? '');
        if (!$item && !$unit && $qty === '') continue;
        if (!$item || !$unit || !is_numeric($qty) || (float)$qty <= 0) { $err = 'Each row needs an item, a unit and a quantity above 0.'; break; }
        if (isset($itemUnits[$item]) && (int)$itemUnits[$item] !== $unit) {
            $nm = pg_fetch_result(pg_query_params($con, "SELECT item_name FROM stock_item WHERE item_id = $1", [$item]), 0, 0);
            $err = "\"$nm\" was received before in " . ($unitName[$itemUnits[$item]] ?? 'another unit') . '. Please use the same unit.'; break;
        }
        $rows[] = [$item, $unit, $qty];
    }
    if (!$err && !$date) $err = 'Please choose the date received.';
    if (!$err && $date > date('Y-m-d')) $err = 'The date received cannot be in the future.';
    if (!$err && $source === '') $err = 'Please say where the items came from.';
    if (!$err && !$rows) $err = 'Please add at least one item.';
    if (!$err) {
        pg_query($con, 'BEGIN');
        $ts = date('Y-m-d H:i:s');
        $ok = true;
        foreach ($rows as [$item, $unit, $qty]) {
            if (!pg_query_params($con, "INSERT INTO stock_add (date_received, source, item_id, unit_id, description, quantity_received, timestamp, added_by) VALUES ($1, $2, $3, $4, $5, $6, $7, $8)",
                [$date, $source, $item, $unit, $desc, $qty, $ts, $associatenumber])) { $ok = false; break; }
        }
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        $_SESSION['st_msg'] = $ok ? ['ok', 'Saved ' . count($rows) . ' item' . (count($rows) === 1 ? '' : 's') . ' received from ' . html_entity_decode($source) . '.'] : ['bad', 'Could not save. Nothing was recorded. Please try again.'];
    } else $_SESSION['st_msg'] = ['bad', $err];
    header('Location: stock_add.php');
    exit;
}

$msg = $_SESSION['st_msg'] ?? null;
unset($_SESSION['st_msg']);
$recent = pg_fetch_all(pg_query($con, "SELECT a.*, i.item_name, u.unit_name, m.fullname AS by_name FROM stock_add a JOIN stock_item i ON i.item_id = a.item_id
    LEFT JOIN stock_item_unit u ON u.unit_id = a.unit_id LEFT JOIN rssimyaccount_members m ON m.associatenumber = a.added_by ORDER BY a.timestamp DESC NULLS LAST LIMIT 30")) ?: [];
$sources = array_column(pg_fetch_all(pg_query($con, "SELECT source FROM stock_add WHERE COALESCE(source, '') <> '' GROUP BY source ORDER BY MAX(timestamp) DESC NULLS LAST LIMIT 15")) ?: [], 'source');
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
        .si-row { display: grid; grid-template-columns: minmax(0, 1fr) 150px 120px 36px; gap: 8px; align-items: start; margin-bottom: 8px; }
        @media (max-width: 760px) { .si-row { grid-template-columns: 1fr 1fr; } }
        .si-lock { font-size: .72rem; color: var(--rm-sub); margin-top: 2px; }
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
            <?= st_nav('stock_add.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="st-grid">
                <form method="post" class="st-card st-pad" id="inForm" autocomplete="off">
                    <h6 class="fw-bold mb-1">Record items received</h6>
                    <div class="st-sub mb-3">Add every item that came in together, for example one delivery or one donation.</div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-3"><label class="form-label" for="date_received">Date received *</label><input type="date" class="form-control" id="date_received" name="date_received" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                        <div class="col-md-4"><label class="form-label" for="source">From (supplier / donor) *</label><input class="form-control" id="source" name="source" list="srcList" maxlength="150" required placeholder="e.g. ABC Stationers"><datalist id="srcList"><?php foreach ($sources as $s): ?><option value="<?= $h(html_entity_decode($s)) ?>"><?php endforeach; ?></datalist></div>
                        <div class="col-md-5"><label class="form-label" for="description">Notes</label><input class="form-control" id="description" name="description" maxlength="500" placeholder="e.g. Bill no. 1234"></div>
                    </div>
                    <div class="si-row st-sub fw-semibold mb-1"><span>Item</span><span>Unit</span><span>Quantity</span><span></span></div>
                    <div id="rows"></div>
                    <button type="button" class="btn btn-sm btn-light" id="addRow"><i class="bi bi-plus-lg"></i> Add another item</button>
                    <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top flex-wrap gap-2">
                        <span class="st-sub" id="sumTxt"></span>
                        <button class="btn btn-primary" id="saveBtn"><i class="bi bi-check2"></i> Save stock in</button>
                    </div>
                </form>

                <div class="st-card">
                    <div class="st-head"><h6>Recently received</h6><a class="st-sub" href="inventory-insights.php">All records</a></div>
                    <?php if (!$recent): ?><div class="rm-empty py-4"><i class="bi bi-inbox"></i>Nothing recorded yet.</div><?php else: ?>
                        <div style="max-height:620px;overflow:auto"><table class="st-t"><tbody>
                            <?php foreach ($recent as $r): ?>
                                <tr><td><b><?= $h($r['item_name']) ?></b><div class="st-sub"><?= $h(html_entity_decode((string)$r['source'])) ?><?= $r['description'] ? ' · ' . $h(html_entity_decode($r['description'])) : '' ?></div></td>
                                    <td class="num" style="white-space:nowrap"><b>+<?= $h(st_num($r['quantity_received'])) ?></b> <span class="st-sub"><?= $h($r['unit_name']) ?></span><div class="st-sub"><?= $r['date_received'] ? date('d M Y', strtotime($r['date_received'])) : '' ?><?= $r['by_name'] ? ' · ' . $h(strtok($r['by_name'], ' ')) : '' ?></div></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const UNITS = <?= json_encode($units) ?>, ITEM_UNITS = <?= json_encode($itemUnits) ?>;
            const box = document.getElementById('rows');
            const unitOpts = '<option value="">Unit</option>' + UNITS.map(u => `<option value="${u.id}">${String(u.text).replace(/</g, '&lt;')}</option>`).join('');
            function addRow() {
                const row = document.createElement('div');
                row.className = 'si-row';
                row.innerHTML = `<div><select name="item_id[]" class="form-select item"></select></div>
                    <div><select name="unit_id[]" class="form-select unit">${unitOpts}</select><div class="si-lock" hidden><i class="bi bi-lock"></i> same unit as before</div></div>
                    <div><input type="number" name="quantity_received[]" class="form-control qty" min="0.01" step="0.01" placeholder="0"></div>
                    <button type="button" class="btn btn-light js-rm" title="Remove"><i class="bi bi-x-lg"></i></button>`;
                box.appendChild(row);
                $(row.querySelector('.item')).select2({
                    ajax: { url: 'search_products.php', dataType: 'json', delay: 250, data: p => ({ search: p.term, add_stock: 'true' }), processResults: d => ({ results: (d.results || []).map(i => ({ id: i.id, text: i.name })) }), cache: true },
                    minimumInputLength: 2, placeholder: 'Search the item', allowClear: true, theme: 'bootstrap-5', width: '100%'
                }).on('change', function () {
                    const u = row.querySelector('.unit'), lock = ITEM_UNITS[this.value];
                    if (lock) { u.value = lock; u.dataset.locked = '1'; } else delete u.dataset.locked;
                    u.style.pointerEvents = lock ? 'none' : ''; u.style.background = lock ? '#f6f8fb' : '';
                    row.querySelector('.si-lock').hidden = !lock;
                    const dup = [...box.querySelectorAll('.item')].filter(s => s.value && s.value === this.value).length > 1;
                    if (dup) { alert('This item is already in the list. Change the quantity there instead.'); $(this).val(null).trigger('change'); }
                    sum();
                });
                row.querySelector('.js-rm').onclick = () => { if (box.children.length > 1) row.remove(); else { $(row.querySelector('.item')).val(null).trigger('change'); row.querySelector('.qty').value = ''; } sum(); };
                row.querySelector('.qty').oninput = sum;
                sum();
            }
            function sum() {
                const n = [...box.children].filter(r => r.querySelector('.item').value && +r.querySelector('.qty').value > 0).length;
                document.getElementById('sumTxt').textContent = n ? `${n} item${n === 1 ? '' : 's'} ready to save` : 'Add the items received';
            }
            document.getElementById('addRow').onclick = addRow;
            addRow();
            document.getElementById('inForm').addEventListener('submit', e => {
                const rows = [...box.children], bad = rows.filter(r => { const a = r.querySelector('.item').value, u = r.querySelector('.unit').value, q = +r.querySelector('.qty').value; return (a || u || q) && !(a && u && q > 0); });
                rows.forEach(r => r.style.outline = bad.includes(r) ? '2px solid #f3b4b4' : '');
                if (bad.length) { e.preventDefault(); alert('Each row needs an item, a unit and a quantity above 0.'); return; }
                if (!rows.some(r => r.querySelector('.item').value)) { e.preventDefault(); alert('Please add at least one item.'); return; }
                const b = document.getElementById('saveBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
        })();
    </script>
</body>

</html>
