<?php
/*
 * Units – what items are counted in (piece, packet, kg …). A unit that is used anywhere (stock in / out, prices,
 * groups) cannot be deleted; make it inactive instead so it is no longer offered.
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
$has = fn($t) => @pg_fetch_result(pg_query($con, "SELECT to_regclass('public.$t') IS NOT NULL"), 0, 0) === 't';
$usageSql = "COALESCE((SELECT COUNT(*) FROM stock_add a WHERE a.unit_id = u.unit_id), 0) AS ins,
    COALESCE((SELECT COUNT(*) FROM stock_out o WHERE o.unit = u.unit_id), 0) AS outs,
    " . ($has('stock_item_price') ? "COALESCE((SELECT COUNT(*) FROM stock_item_price p WHERE p.unit_id = u.unit_id), 0)" : '0') . " AS prices,
    " . ($has('stock_item_group_items') ? "COALESCE((SELECT COUNT(*) FROM stock_item_group_items g WHERE g.unit_id = u.unit_id), 0)" : '0') . " AS groups,
    COALESCE((SELECT COUNT(DISTINCT a.item_id) FROM stock_add a WHERE a.unit_id = u.unit_id), 0) AS items";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['unit_id'] ?? 0);
    $name = trim((string)($_POST['unit_name'] ?? ''));
    try {
        if ($action === 'add' || $action === 'edit') {
            if ($name === '') throw new Exception('Please give the unit a name.');
            $dup = pg_query_params($con, "SELECT 1 FROM stock_item_unit WHERE lower(unit_name) = lower($1) AND unit_id <> $2", [$name, $id]);
            if ($dup && pg_num_rows($dup)) throw new Exception("A unit called \"$name\" already exists.");
            $vals = [$name, trim((string)($_POST['description'] ?? '')), !empty($_POST['is_active']) ? 't' : 'f', $associatenumber];
            $ok = $action === 'add'
                ? pg_query_params($con, "INSERT INTO stock_item_unit (unit_name, description, is_active, created_at, created_by) VALUES ($1, $2, $3, NOW(), $4)", $vals)
                : pg_query_params($con, "UPDATE stock_item_unit SET unit_name = $1, description = $2, is_active = $3, updated_at = NOW(), updated_by = $4 WHERE unit_id = $5", array_merge($vals, [$id]));
            if (!$ok) throw new Exception('Could not save the unit.');
            $_SESSION['st_msg'] = ['ok', ($action === 'add' ? 'Added ' : 'Saved ') . $name . '.'];
        } elseif ($action === 'delete' && $id) {
            $u = pg_fetch_assoc(pg_query_params($con, "SELECT u.unit_name, $usageSql FROM stock_item_unit u WHERE u.unit_id = $1", [$id]));
            if (!$u) throw new Exception('Unit not found.');
            if ($u['ins'] + $u['outs'] + $u['prices'] + $u['groups'] > 0) throw new Exception("\"{$u['unit_name']}\" is in use, so it cannot be deleted. Make it inactive instead.");
            pg_query_params($con, "DELETE FROM stock_item_unit WHERE unit_id = $1", [$id]);
            $_SESSION['st_msg'] = ['ok', "Deleted {$u['unit_name']}."];
        }
    } catch (Exception $e) {
        $_SESSION['st_msg'] = ['bad', $e->getMessage()];
    }
    header('Location: units_management.php');
    exit;
}

$units = pg_fetch_all(pg_query($con, "SELECT u.*, $usageSql FROM stock_item_unit u ORDER BY COALESCE(u.is_active, TRUE) DESC, u.unit_name")) ?: [];
$msg = $_SESSION['st_msg'] ?? null;
unset($_SESSION['st_msg']);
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
    <?= st_css() ?>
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
            <?= st_nav('units_management.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="st-grid">
                <div class="st-card">
                    <div class="st-bar">
                        <div class="input-group input-group-sm" style="max-width:260px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" class="form-control" id="q" placeholder="Find a unit"></div>
                        <label class="form-check mb-0 st-sub"><input class="form-check-input" type="checkbox" id="showOff"> Show inactive</label>
                        <span class="st-sub ms-auto"><?= count($units) ?> unit<?= count($units) === 1 ? '' : 's' ?></span>
                    </div>
                    <?php if (!$units): ?><div class="rm-empty py-5"><i class="bi bi-rulers"></i>No units yet. Add the first one.</div><?php else: ?>
                        <div class="table-responsive"><table class="st-t" id="tbl">
                            <thead><tr><th>Unit</th><th>Used for</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($units as $u): $active = ($u['is_active'] ?? 't') !== 'f'; $used = $u['ins'] + $u['outs'] + $u['prices'] + $u['groups']; ?>
                                    <tr data-off="<?= $active ? 0 : 1 ?>" data-q="<?= $h(strtolower($u['unit_name'] . ' ' . $u['description'])) ?>" data-d="<?= $h(json_encode(['unit_id' => (int)$u['unit_id'], 'unit_name' => $u['unit_name'], 'description' => $u['description'], 'is_active' => $active])) ?>" <?= $active ? '' : 'hidden' ?>>
                                        <td><b><?= $h($u['unit_name']) ?></b><?= $u['description'] ? '<div class="st-sub">' . $h($u['description']) . '</div>' : '' ?></td>
                                        <td class="st-sub"><?= $used ? implode(' · ', array_filter([(int)$u['items'] ? (int)$u['items'] . ' item' . ((int)$u['items'] === 1 ? '' : 's') . ' in stock' : '', (int)$u['prices'] ? (int)$u['prices'] . ' price' . ((int)$u['prices'] === 1 ? '' : 's') : '', (int)$u['groups'] ? (int)$u['groups'] . ' group item' . ((int)$u['groups'] === 1 ? '' : 's') : '', (int)$u['outs'] ? (int)$u['outs'] . ' given out' : ''])) : 'not used yet' ?></td>
                                        <td><?= $active ? '<span class="rm-pill ok">Active</span>' : '<span class="rm-pill muted">Inactive</span>' ?></td>
                                        <td class="text-end" style="white-space:nowrap"><button type="button" class="btn btn-sm btn-light js-edit" title="Edit"><i class="bi bi-pencil"></i></button>
                                            <?php if (!$used): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this unit?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="unit_id" value="<?= (int)$u['unit_id'] ?>"><button class="btn btn-sm btn-light" title="Delete"><i class="bi bi-trash"></i></button></form><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                </div>

                <form method="post" class="st-card st-pad" id="uForm" autocomplete="off">
                    <input type="hidden" name="action" id="fAction" value="add"><input type="hidden" name="unit_id" id="fId">
                    <div class="d-flex justify-content-between align-items-center mb-2"><h6 class="fw-bold mb-0" id="fTitle">Add a unit</h6><button type="button" class="btn btn-sm btn-link p-0" id="fNew" hidden>+ New unit instead</button></div>
                    <div class="mb-2"><label class="form-label" for="unit_name">Name *</label><input class="form-control" id="unit_name" name="unit_name" maxlength="60" required placeholder="e.g. Packet of 10"></div>
                    <div class="mb-2"><label class="form-label" for="description">Description</label><input class="form-control" id="description" name="description" maxlength="250"></div>
                    <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="is_active" id="is_active" value="1" checked> <span class="small">Active (offered when recording stock)</span></label>
                    <button class="btn btn-primary w-100"><i class="bi bi-check2"></i> <span id="fBtn">Add unit</span></button>
                </form>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const f = document.getElementById('uForm');
            const set = d => {
                f.reset(); document.getElementById('fAction').value = d ? 'edit' : 'add'; document.getElementById('fId').value = d ? d.unit_id : '';
                document.getElementById('fTitle').textContent = d ? 'Edit ' + d.unit_name : 'Add a unit'; document.getElementById('fBtn').textContent = d ? 'Save changes' : 'Add unit';
                document.getElementById('fNew').hidden = !d;
                if (d) { f.unit_name.value = d.unit_name; f.description.value = d.description || ''; f.is_active.checked = d.is_active; }
                f.unit_name.focus();
            };
            document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => set(JSON.parse(b.closest('tr').dataset.d)));
            document.getElementById('fNew').onclick = () => set(null);
            const rows = [...document.querySelectorAll('#tbl tbody tr')];
            const apply = () => { const q = document.getElementById('q').value.trim().toLowerCase(), off = document.getElementById('showOff').checked; rows.forEach(r => r.hidden = (r.dataset.off === '1' && !off) || (q && !r.dataset.q.includes(q))); };
            document.getElementById('q').addEventListener('input', apply); document.getElementById('showOff').addEventListener('change', apply);
        })();
    </script>
</body>

</html>
