<?php
/*
 * Item groups – ready-made bundles (e.g. "School kit") that Stock out can add in one go.
 * Create, edit and delete all happen on this page; the editor opens in a side panel.
 * edit_group.php now just sends people here.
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
    $gid = (int)($_POST['group_id'] ?? 0);
    try {
        if (isset($_POST['delete_group'])) {
            if (!$gid) throw new Exception('Group not found.');
            $name = @pg_fetch_result(pg_query_params($con, "SELECT group_name FROM stock_item_groups WHERE group_id = $1", [$gid]), 0, 0);
            pg_query($con, 'BEGIN');
            pg_query_params($con, "DELETE FROM stock_item_group_items WHERE group_id = $1", [$gid]);
            pg_query_params($con, "DELETE FROM stock_item_groups WHERE group_id = $1", [$gid]);
            pg_query($con, 'COMMIT');
            $_SESSION['st_msg'] = ['ok', 'Deleted ' . ($name ?: 'the group') . '.'];
            header('Location: group_management.php');
            exit;
        }

        $name = trim((string)($_POST['group_name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        if ($name === '') throw new Exception('Please give the group a name.');
        $dup = pg_query_params($con, "SELECT 1 FROM stock_item_groups WHERE lower(group_name) = lower($1) AND group_id <> $2", [$name, $gid]);
        if ($dup && pg_num_rows($dup)) throw new Exception("A group called \"$name\" already exists.");

        // Items: item_id[] / unit_id[] / quantity[]; the same item+unit twice is merged.
        $rows = [];
        foreach ((array)($_POST['item_id'] ?? []) as $i => $it) {
            $it = (int)$it;
            $un = (int)($_POST['unit_id'][$i] ?? 0);
            $q = (float)($_POST['quantity'][$i] ?? 0);
            if (!$it || !$un) continue;
            if ($q <= 0) throw new Exception('Each item needs a quantity above 0.');
            $k = "$it-$un";
            $rows[$k] = ['item' => $it, 'unit' => $un, 'qty' => ($rows[$k]['qty'] ?? 0) + $q];
        }
        if (!$rows) throw new Exception('Add at least one item to the group.');

        pg_query($con, 'BEGIN');
        if ($gid) {
            $ok = pg_query_params($con, "UPDATE stock_item_groups SET group_name = $1, description = $2, updated_at = NOW(), updated_by = $3 WHERE group_id = $4", [$name, $desc, $associatenumber, $gid]);
            if (!$ok || !pg_affected_rows($ok)) throw new Exception('Group not found.');
            pg_query_params($con, "DELETE FROM stock_item_group_items WHERE group_id = $1", [$gid]);
        } else {
            $r = pg_query_params($con, "INSERT INTO stock_item_groups (group_name, description, created_by, created_at) VALUES ($1, $2, $3, NOW()) RETURNING group_id", [$name, $desc, $associatenumber]);
            if (!$r) throw new Exception('Could not create the group.');
            $gid = (int)pg_fetch_result($r, 0, 0);
        }
        foreach ($rows as $row) {
            if (!pg_query_params($con, "INSERT INTO stock_item_group_items (group_id, item_id, quantity, unit_id) VALUES ($1, $2, $3, $4)", [$gid, $row['item'], $row['qty'], $row['unit']])) {
                throw new Exception('Could not save the items.');
            }
        }
        pg_query($con, 'COMMIT');
        $_SESSION['st_msg'] = ['ok', 'Saved ' . $name . ' with ' . count($rows) . ' item' . (count($rows) === 1 ? '' : 's') . '.'];
        header('Location: group_management.php');
        exit;
    } catch (Exception $e) {
        @pg_query($con, 'ROLLBACK');
        $_SESSION['st_msg'] = ['bad', $e->getMessage()];
        $_SESSION['st_form'] = $_POST;
        header('Location: group_management.php' . ($gid ? '?edit=' . $gid : '?new=1'));
        exit;
    }
}

$groups = pg_fetch_all(pg_query($con, "
    SELECT g.*, rm.fullname AS updated_by_name, rmc.fullname AS created_by_name
    FROM stock_item_groups g
    LEFT JOIN rssimyaccount_members rm ON rm.associatenumber = g.updated_by
    LEFT JOIN rssimyaccount_members rmc ON rmc.associatenumber = g.created_by
    ORDER BY g.group_name")) ?: [];

// Items of every group, with what is in stock now for that item + unit.
$lv = [];
foreach (st_levels($con) as $l) $lv[$l['item_id'] . '-' . $l['unit_id']] = (float)$l['in_stock'];
$items = [];
foreach (pg_fetch_all(pg_query($con, "
    SELECT gi.group_id, gi.item_id, gi.unit_id, gi.quantity, i.item_name, u.unit_name
    FROM stock_item_group_items gi
    JOIN stock_item i ON i.item_id = gi.item_id
    JOIN stock_item_unit u ON u.unit_id = gi.unit_id
    ORDER BY i.item_name")) ?: [] as $r) {
    $r['in_stock'] = $lv[$r['item_id'] . '-' . $r['unit_id']] ?? 0;
    $items[$r['group_id']][] = $r;
}
$units = pg_fetch_all(pg_query($con, "SELECT unit_id, unit_name FROM stock_item_unit WHERE COALESCE(is_active, TRUE) ORDER BY unit_name")) ?: [];

$msg = $_SESSION['st_msg'] ?? null;
$old = $_SESSION['st_form'] ?? null;
unset($_SESSION['st_msg'], $_SESSION['st_form']);

// What to open in the panel on load: ?edit=ID, ?new=1, or a failed save.
$open = null;
if (isset($_GET['edit'])) {
    foreach ($groups as $g) if ((int)$g['group_id'] === (int)$_GET['edit']) $open = (int)$g['group_id'];
}
$openNew = isset($_GET['new']);
$oldJson = null;
if ($old) {
    $oi = [];
    foreach ((array)($old['item_id'] ?? []) as $i => $it) $oi[] = ['item_id' => (int)$it, 'unit_id' => (int)($old['unit_id'][$i] ?? 0), 'quantity' => $old['quantity'][$i] ?? '', 'item_name' => $old['item_name'][$i] ?? ''];
    $oldJson = ['group_id' => (int)($old['group_id'] ?? 0), 'group_name' => $old['group_name'] ?? '', 'description' => $old['description'] ?? '', 'items' => $oi];
}
$data = [];
foreach ($groups as $g) $data[(int)$g['group_id']] = ['group_id' => (int)$g['group_id'], 'group_name' => $g['group_name'], 'description' => $g['description'], 'items' => array_map(fn($r) => ['item_id' => (int)$r['item_id'], 'unit_id' => (int)$r['unit_id'], 'quantity' => (float)$r['quantity'], 'item_name' => $r['item_name']], $items[$g['group_id']] ?? [])];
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <?= st_css() ?>
    <style>
        .gm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px; }
        .gm-card { display: flex; flex-direction: column; }
        .gm-card h6 { font-weight: 700; margin: 0; }
        .gm-items { list-style: none; padding: 0; margin: .6rem 0 0; font-size: .85rem; }
        .gm-items li { display: flex; justify-content: space-between; gap: 8px; padding: 4px 0; border-top: 1px dashed var(--rm-line, #e5e7eb); }
        .gm-foot { margin-top: auto; padding-top: .6rem; display: flex; gap: 6px; align-items: center; }
        .gm-row { display: grid; grid-template-columns: 1fr 90px 120px 32px; gap: 6px; align-items: center; margin-bottom: 6px; }
        .gm-row .nm { font-size: .88rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #gPanel { width: 520px; max-width: 100%; }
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
            <?= st_nav('group_management.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="st-card st-pad mb-3 d-flex flex-wrap gap-2 align-items-center">
                <div><b>Item groups</b> <span class="st-sub">· ready-made bundles you can add to Stock out in one click</span></div>
                <div class="input-group input-group-sm ms-auto" style="max-width:240px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" class="form-control" id="q" placeholder="Find a group or item"></div>
                <button type="button" class="btn btn-primary btn-sm" id="btnNew"><i class="bi bi-plus-lg"></i> New group</button>
            </div>

            <?php if (!$groups): ?>
                <div class="st-card"><div class="rm-empty py-5"><i class="bi bi-collection"></i>No groups yet. Make one, for example a school kit, so Stock out can add all its items at once.</div></div>
            <?php else: ?>
                <div class="gm-grid" id="grid">
                    <?php foreach ($groups as $g): $gi = $items[$g['group_id']] ?? []; $short = array_filter($gi, fn($r) => $r['in_stock'] < $r['quantity']); ?>
                        <div class="st-card st-pad gm-card" data-q="<?= $h(strtolower($g['group_name'] . ' ' . $g['description'] . ' ' . implode(' ', array_column($gi, 'item_name')))) ?>">
                            <div class="d-flex justify-content-between gap-2">
                                <h6><?= $h($g['group_name']) ?></h6>
                                <span class="rm-pill <?= $short ? 'wait' : 'ok' ?>"><?= count($gi) ?> item<?= count($gi) === 1 ? '' : 's' ?></span>
                            </div>
                            <?php if ($g['description']): ?><div class="st-sub mt-1"><?= $h($g['description']) ?></div><?php endif; ?>
                            <?php if ($gi): ?>
                                <ul class="gm-items">
                                    <?php foreach ($gi as $r): $low = $r['in_stock'] < $r['quantity']; ?>
                                        <li><span><?= $h($r['item_name']) ?></span><span><?= st_num($r['quantity']) ?> <?= $h($r['unit_name']) ?> <small class="<?= $low ? 'text-danger' : 'st-sub' ?>" title="In stock now">· <?= st_num($r['in_stock']) ?> left</small></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?><div class="st-sub mt-2">No items in this group.</div><?php endif; ?>
                            <div class="gm-foot">
                                <span class="st-sub small me-auto"><?= $g['updated_at'] ? 'Edited ' . date('d M Y', strtotime($g['updated_at'])) . ($g['updated_by_name'] ? ' by ' . $h($g['updated_by_name']) : '') : ($g['created_at'] ? 'Made ' . date('d M Y', strtotime($g['created_at'])) . ($g['created_by_name'] ? ' by ' . $h($g['created_by_name']) : '') : '') ?></span>
                                <button type="button" class="btn btn-sm btn-light js-edit" data-id="<?= (int)$g['group_id'] ?>"><i class="bi bi-pencil"></i> Edit</button>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete the group <?= $h(addslashes($g['group_name'])) ?>? Items and stock are not affected.')"><input type="hidden" name="group_id" value="<?= (int)$g['group_id'] ?>"><button class="btn btn-sm btn-light text-danger" name="delete_group" value="1" title="Delete"><i class="bi bi-trash"></i></button></form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="rm-empty py-4" id="noHit" hidden>No group matches.</div>
            <?php endif; ?>
        </section>
    </main>

    <div class="offcanvas offcanvas-end" tabindex="-1" id="gPanel">
        <div class="offcanvas-header border-bottom"><h5 class="offcanvas-title" id="gTitle">New group</h5><button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button></div>
        <div class="offcanvas-body">
            <form method="post" id="gForm" autocomplete="off">
                <input type="hidden" name="group_id" id="gId">
                <div class="mb-2"><label class="form-label small fw-semibold" for="gName">Group name *</label><input class="form-control" id="gName" name="group_name" maxlength="120" required placeholder="e.g. School kit"></div>
                <div class="mb-3"><label class="form-label small fw-semibold" for="gDesc">Description</label><input class="form-control" id="gDesc" name="description" maxlength="250" placeholder="Who it is for, when it is given"></div>
                <label class="form-label small fw-semibold mb-1">Items in this group *</label>
                <select id="gSearch" class="form-select"></select>
                <div class="st-sub small mt-1 mb-2">Search and pick an item; set how many each person gets.</div>
                <div class="gm-row st-sub small fw-semibold mb-1"><span>Item</span><span>Quantity</span><span>Unit</span><span></span></div>
                <div id="gRows"></div>
                <div class="rm-empty py-3" id="gNone">No items yet.</div>
                <button class="btn btn-primary w-100 mt-3"><i class="bi bi-check2"></i> Save group</button>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const GROUPS = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const UNITS = <?= json_encode(array_map(fn($u) => ['id' => (int)$u['unit_id'], 'name' => $u['unit_name']], $units), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const OLD = <?= json_encode($oldJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const panel = new bootstrap.Offcanvas('#gPanel');
            const rowsBox = document.getElementById('gRows');
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            function addRow(it) {
                const same = [...rowsBox.querySelectorAll('.gm-row')].find(r => r.dataset.item == it.item_id && r.querySelector('select').value == it.unit_id);
                if (same) { const q = same.querySelector('input[type=number]'); q.focus(); q.select(); return; }
                const units = UNITS.some(u => u.id == it.unit_id) ? UNITS : UNITS.concat(it.unit_id ? [{ id: it.unit_id, name: it.unit_name || ('Unit ' + it.unit_id) }] : []);
                const d = document.createElement('div');
                d.className = 'gm-row'; d.dataset.item = it.item_id;
                d.innerHTML = `<span class="nm" title="${esc(it.item_name)}">${esc(it.item_name)}</span>
                    <input type="hidden" name="item_id[]" value="${+it.item_id}"><input type="hidden" name="item_name[]" value="${esc(it.item_name)}">
                    <input type="number" class="form-control form-control-sm" name="quantity[]" min="0.01" step="any" required value="${esc(it.quantity || 1)}">
                    <select class="form-select form-select-sm" name="unit_id[]" required>${units.map(u => `<option value="${u.id}" ${u.id == it.unit_id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select>
                    <button type="button" class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-x-lg"></i></button>`;
                d.querySelector('button').onclick = () => { d.remove(); sync(); };
                rowsBox.appendChild(d); sync();
            }
            const sync = () => document.getElementById('gNone').hidden = !!rowsBox.children.length;

            function open(g) {
                document.getElementById('gTitle').textContent = g && g.group_id ? 'Edit ' + g.group_name : 'New group';
                document.getElementById('gId').value = g && g.group_id ? g.group_id : '';
                document.getElementById('gName').value = g ? g.group_name || '' : '';
                document.getElementById('gDesc').value = g ? g.description || '' : '';
                rowsBox.innerHTML = ''; (g && g.items || []).forEach(addRow); sync();
                panel.show();
            }

            $('#gSearch').select2({
                theme: 'bootstrap-5', dropdownParent: $('#gPanel'), placeholder: 'Type 2 letters to find an item', minimumInputLength: 2, width: '100%',
                ajax: {
                    url: 'search_products.php', dataType: 'json', delay: 250,
                    data: p => ({ search: p.term, for_stock_management: true }),
                    processResults: d => ({ results: (d.results || []).map(x => ({ id: x.id + '|' + (x.unit_id || ''), text: x.name + (x.unit_name ? ' (' + x.unit_name + ')' : '') + ' · ' + (x.in_stock || 0) + ' in stock', item: x })) })
                }
            }).on('select2:select', e => {
                const x = e.params.data.item;
                addRow({ item_id: x.id, item_name: x.name, unit_id: +x.unit_id || (UNITS[0] && UNITS[0].id), unit_name: x.unit_name, quantity: 1 });
                $('#gSearch').val(null).trigger('change');
            });

            document.getElementById('gForm').addEventListener('submit', e => {
                if (!rowsBox.children.length) { e.preventDefault(); alert('Add at least one item to the group.'); }
            });
            document.getElementById('btnNew').onclick = () => open(null);
            document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => open(GROUPS[b.dataset.id]));

            const q = document.getElementById('q'), cards = [...document.querySelectorAll('#grid > .gm-card')];
            q && q.addEventListener('input', () => {
                const t = q.value.trim().toLowerCase(); let n = 0;
                cards.forEach(c => { c.hidden = !!t && !c.dataset.q.includes(t); n += !c.hidden; });
                const nh = document.getElementById('noHit'); if (nh) nh.hidden = n > 0;
            });

            if (OLD) open(OLD);
            else if (<?= $open ? 'true' : 'false' ?>) open(GROUPS[<?= (int)$open ?>]);
            else if (<?= $openNew ? 'true' : 'false' ?>) open(null);
        })();
    </script>
</body>

</html>
