<?php
/*
 * Items – the list of things kept in stock: name, category, who can use them (access scope), picture, flags
 * (featured, ration, cash flow with its category) and active / inactive. Items are never deleted, only made inactive.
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
$CATEGORIES = ['Stationery & Writing', 'Books & Educational Material', 'Laboratory Equipment', 'Science & Physics Tools', 'Classroom Supplies', 'Art & Craft Supplies',
    'Technology & Electronics', 'Sports & Physical Education', 'School Uniform & Identity', 'Cleaning & Maintenance', 'Cleaning Supplies', 'Health & Hygiene', 'Food & Ration Items',
    'Clothing & Textiles', 'Hair accessories', 'Gift Cards & Coupons', 'Furniture & Storage', 'Office Supplies', 'Pantry items', 'Musical Instruments', 'Teaching Aids', 'Miscellaneous'];
$cashCats = pg_fetch_all(@pg_query($con, "SELECT id, name FROM cashflow_categories WHERE is_active = TRUE AND type = 'earning' ORDER BY name")) ?: [];
$cashName = array_column($cashCats, 'name', 'id');
$scopes = array_column(pg_fetch_all(pg_query($con, "SELECT DISTINCT access_scope FROM stock_item WHERE COALESCE(access_scope, '') <> '' ORDER BY 1")) ?: [], 'access_scope');
if (!$scopes) $scopes = ['Public'];
$back = function () { $q = array_intersect_key($_GET, array_flip(['q', 'category', 'scope', 'st', 'flag', 'page', 'sort'])); header('Location: items_management.php' . ($q ? '?' . http_build_query($q) : '')); exit; };

// ---------- Save ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['item_id'] ?? 0);
    try {
        if ($action === 'add' || $action === 'edit') {
            $name = trim((string)($_POST['item_name'] ?? '')); $scope = trim((string)($_POST['access_scope'] ?? '')); $cat = trim((string)($_POST['category'] ?? ''));
            if ($name === '' || $scope === '' || $cat === '') throw new Exception('Name, category and access scope are needed.');
            $cash = !empty($_POST['is_cashflow']);
            $map = $cash ? (string)($_POST['cashflow_category_id'] ?? '') : '';
            if ($cash && !ctype_digit($map)) throw new Exception('Choose the cash flow category for a cash flow item.');
            $dup = pg_query_params($con, "SELECT 1 FROM stock_item WHERE lower(item_name) = lower($1) AND item_id <> $2", [$name, $id]);
            if ($dup && pg_num_rows($dup)) throw new Exception("An item called \"$name\" already exists.");
            $vals = [$name, $scope, trim((string)($_POST['image_url'] ?? '')), trim((string)($_POST['description'] ?? '')), !empty($_POST['is_featured']) ? 't' : 'f',
                (float)($_POST['rating'] ?? 0), (int)($_POST['review_count'] ?? 0), $cat, !empty($_POST['is_active']) ? 't' : 'f', !empty($_POST['is_ration']) ? 't' : 'f', $cash ? 't' : 'f',
                $cash ? (int)$map : null, $associatenumber];
            if ($action === 'add') {
                $ok = pg_query_params($con, "INSERT INTO stock_item (item_name, access_scope, image_url, description, is_featured, rating, review_count, category, is_active, is_ration, is_cashflow, cashflow_category_id, created_at, created_by)
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, NOW(), $13)", $vals);
                $msg = "Added $name.";
            } else {
                $vals[] = $id;
                $ok = pg_query_params($con, "UPDATE stock_item SET item_name = $1, access_scope = $2, image_url = $3, description = $4, is_featured = $5, rating = $6, review_count = $7, category = $8,
                    is_active = $9, is_ration = $10, is_cashflow = $11, cashflow_category_id = $12, updated_at = NOW(), updated_by = $13 WHERE item_id = $14", $vals);
                $msg = "Saved $name.";
            }
            if (!$ok) throw new Exception('Could not save the item. Please try again.');
            $_SESSION['st_msg'] = ['ok', $msg];
        } elseif (in_array($action, ['delete', 'activate', 'toggle_featured'], true) && $id) {
            $sql = ['delete' => "is_active = FALSE", 'activate' => "is_active = TRUE", 'toggle_featured' => "is_featured = NOT COALESCE(is_featured, FALSE)"][$action];
            pg_query_params($con, "UPDATE stock_item SET $sql, updated_at = NOW(), updated_by = $1 WHERE item_id = $2", [$associatenumber, $id]);
            $_SESSION['st_msg'] = ['ok', ['delete' => 'Item made inactive. It is hidden from stock out and the store.', 'activate' => 'Item is active again.', 'toggle_featured' => 'Featured changed.'][$action]];
        }
    } catch (Exception $e) {
        $_SESSION['st_msg'] = ['bad', $e->getMessage()];
        $_SESSION['st_old'] = $_POST;
    }
    $back();
}

// ---------- List ----------
$q = trim((string)($_GET['q'] ?? ''));
$fcat = (string)($_GET['category'] ?? '');
$fscope = (string)($_GET['scope'] ?? '');
$fst = in_array($_GET['st'] ?? '', ['active', 'inactive', 'all'], true) ? $_GET['st'] : 'active';
$fflag = in_array($_GET['flag'] ?? '', ['featured', 'ration', 'cashflow'], true) ? $_GET['flag'] : '';
$sort = in_array($_GET['sort'] ?? '', ['name', 'new', 'category', 'stock'], true) ? $_GET['sort'] : 'name';
$p = []; $w = [];
$add = function ($sql, $v) use (&$w, &$p) { $p[] = $v; $w[] = str_replace('?', '$' . count($p), $sql); };
if ($q !== '') $add('(i.item_name ILIKE ? OR i.description ILIKE ?)', '%' . $q . '%');
if ($fcat !== '') $add('i.category = ?', $fcat);
if ($fscope !== '') $add('i.access_scope = ?', $fscope);
if ($fst !== 'all') $w[] = $fst === 'active' ? 'i.is_active = TRUE' : 'COALESCE(i.is_active, FALSE) = FALSE';
if ($fflag) $w[] = "COALESCE(i.is_$fflag, FALSE) = TRUE";
$where = $w ? 'WHERE ' . implode(' AND ', $w) : '';
$total = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM stock_item i $where", $p), 0, 0);
$PER = 25; $page = max(1, (int)($_GET['page'] ?? 1));
$order = ['name' => 'i.item_name', 'new' => 'i.item_id DESC', 'category' => 'i.category, i.item_name', 'stock' => 'COALESCE(s.left_qty, 0) ASC, i.item_name'][$sort];
$items = pg_fetch_all(pg_query_params($con, "SELECT i.*, s.left_qty, s.units FROM stock_item i
    LEFT JOIN (SELECT a.item_id, SUM(a.qty - COALESCE(o.qty, 0)) AS left_qty, string_agg(DISTINCT u.unit_name, ', ') AS units
               FROM (SELECT item_id, unit_id, SUM(quantity_received) qty FROM stock_add GROUP BY 1, 2) a
               LEFT JOIN (SELECT item_distributed, unit, SUM(quantity_distributed) qty FROM stock_out GROUP BY 1, 2) o ON o.item_distributed = a.item_id AND o.unit = a.unit_id
               LEFT JOIN stock_item_unit u ON u.unit_id = a.unit_id GROUP BY a.item_id) s ON s.item_id = i.item_id
    $where ORDER BY $order LIMIT $PER OFFSET " . (($page - 1) * $PER), $p)) ?: [];
$counts = pg_fetch_assoc(pg_query($con, "SELECT COUNT(*) FILTER (WHERE is_active) AS active, COUNT(*) FILTER (WHERE NOT COALESCE(is_active, FALSE)) AS inactive,
    COUNT(*) FILTER (WHERE is_active AND is_featured) AS featured, COUNT(*) FILTER (WHERE is_active AND is_ration) AS ration FROM stock_item")) ?: [];
$msg = $_SESSION['st_msg'] ?? null; $old = $_SESSION['st_old'] ?? null;
unset($_SESSION['st_msg'], $_SESSION['st_old']);
$url = fn(array $o) => 'items_management.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'category' => $fcat, 'scope' => $fscope, 'st' => $fst === 'active' ? '' : $fst, 'flag' => $fflag, 'sort' => $sort === 'name' ? '' : $sort], $o), fn($v) => $v !== '' && $v !== null));
$tf = fn($v) => $v === 't' || $v === true || $v === '1';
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
    <style>
        .it-flags .rm-pill { margin-right: 3px; }
        .offcanvas.it-panel { width: min(520px, 100vw); }
        .it-prev { width: 64px; height: 64px; border-radius: 10px; object-fit: cover; border: 1px solid var(--rm-line); background: #f6f8fb; }
        .it-sw { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .it-sw label { border: 1px solid var(--rm-line); border-radius: 10px; padding: 8px 10px; margin: 0; display: flex; gap: 8px; align-items: center; font-size: .86rem; cursor: pointer; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-2">
            <div class="pagetitle mb-0"><h1><?php echo getPageTitle(); ?></h1><?php echo generateDynamicBreadcrumb(); ?></div>
            <button class="btn btn-primary btn-sm" id="newBtn"><i class="bi bi-plus-lg"></i> New item</button>
        </div>

        <section class="section">
            <?= st_nav('items_management.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats mb-3">
                <a class="rm-stat hl text-decoration-none" href="<?= $h($url(['st' => '', 'flag' => '', 'page' => ''])) ?>"><i class="bi bi-box-seam"></i><div class="k">Active items</div><div class="v"><?= (int)($counts['active'] ?? 0) ?></div><div class="n">can be stocked and given out</div></a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['flag' => 'featured', 'page' => ''])) ?>"><i class="bi bi-star"></i><div class="k">Featured</div><div class="v"><?= (int)($counts['featured'] ?? 0) ?></div><div class="n">shown first in the store</div></a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['flag' => 'ration', 'page' => ''])) ?>"><i class="bi bi-basket"></i><div class="k">Ration items</div><div class="v"><?= (int)($counts['ration'] ?? 0) ?></div><div class="n">part of ration kits</div></a>
                <a class="rm-stat text-decoration-none" href="<?= $h($url(['st' => 'inactive', 'flag' => '', 'page' => ''])) ?>"><i class="bi bi-eye-slash"></i><div class="k">Inactive</div><div class="v"><?= (int)($counts['inactive'] ?? 0) ?></div><div class="n">hidden, history kept</div></a>
            </div>

            <div class="st-card">
                <form method="get" class="st-bar">
                    <div class="input-group input-group-sm" style="max-width:260px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" class="form-control" name="q" value="<?= $h($q) ?>" placeholder="Name or description"></div>
                    <select class="form-select form-select-sm" name="category" style="width:auto"><option value="">All categories</option><?php foreach (array_unique(array_merge($CATEGORIES, array_filter(array_column(pg_fetch_all(pg_query($con, "SELECT DISTINCT category FROM stock_item WHERE COALESCE(category, '') <> ''")) ?: [], 'category')))) as $c): ?><option <?= $fcat === $c ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?></select>
                    <select class="form-select form-select-sm" name="scope" style="width:auto"><option value="">Any access</option><?php foreach ($scopes as $s): ?><option <?= $fscope === $s ? 'selected' : '' ?>><?= $h($s) ?></option><?php endforeach; ?></select>
                    <select class="form-select form-select-sm" name="st" style="width:auto"><option value="active">Active</option><option value="inactive" <?= $fst === 'inactive' ? 'selected' : '' ?>>Inactive</option><option value="all" <?= $fst === 'all' ? 'selected' : '' ?>>All</option></select>
                    <select class="form-select form-select-sm" name="flag" style="width:auto"><option value="">Any type</option><option value="featured" <?= $fflag === 'featured' ? 'selected' : '' ?>>Featured</option><option value="ration" <?= $fflag === 'ration' ? 'selected' : '' ?>>Ration</option><option value="cashflow" <?= $fflag === 'cashflow' ? 'selected' : '' ?>>Cash flow</option></select>
                    <select class="form-select form-select-sm" name="sort" style="width:auto"><option value="name">Sort: name</option><option value="new" <?= $sort === 'new' ? 'selected' : '' ?>>Newest first</option><option value="category" <?= $sort === 'category' ? 'selected' : '' ?>>Category</option><option value="stock" <?= $sort === 'stock' ? 'selected' : '' ?>>Least in stock</option></select>
                    <button class="btn btn-sm btn-primary">Show</button>
                    <span class="st-sub ms-auto"><?= $total ?> item<?= $total === 1 ? '' : 's' ?></span>
                </form>
                <?php if (!$items): ?><div class="rm-empty py-5"><i class="bi bi-inbox"></i>No items match these filters.</div><?php else: ?>
                    <div class="table-responsive"><table class="st-t">
                        <thead><tr><th>Item</th><th>Category</th><th>Access</th><th></th><th class="num">In stock</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            <?php foreach ($items as $it): $active = $tf($it['is_active']); $left = $it['left_qty'];
                                $d = ['item_id' => (int)$it['item_id'], 'item_name' => $it['item_name'], 'access_scope' => $it['access_scope'], 'image_url' => $it['image_url'], 'description' => $it['description'], 'category' => $it['category'],
                                    'rating' => $it['rating'], 'review_count' => $it['review_count'], 'is_featured' => $tf($it['is_featured']), 'is_active' => $active, 'is_ration' => $tf($it['is_ration']), 'is_cashflow' => $tf($it['is_cashflow']), 'cashflow_category_id' => $it['cashflow_category_id']]; ?>
                                <tr data-d="<?= $h(json_encode($d)) ?>" style="<?= $active ? '' : 'opacity:.6' ?>">
                                    <td><div class="d-flex gap-2 align-items-center"><?php if ($it['image_url']): ?><img class="st-img" src="<?= $h($it['image_url']) ?>" alt="" loading="lazy" onerror="this.outerHTML='<span class=&quot;st-img&quot;><i class=&quot;bi bi-image&quot;></i></span>'"><?php else: ?><span class="st-img"><i class="bi bi-box"></i></span><?php endif; ?>
                                        <div><b><?= $h($it['item_name']) ?></b><div class="st-sub">#<?= (int)$it['item_id'] ?><?= $it['description'] ? ' · ' . $h(mb_strimwidth($it['description'], 0, 60, '…')) : '' ?></div></div></div></td>
                                    <td><?= $h($it['category']) ?: '–' ?></td>
                                    <td><?= $h($it['access_scope']) ?></td>
                                    <td class="it-flags"><?= $tf($it['is_featured']) ? '<span class="rm-pill info"><i class="bi bi-star-fill"></i> featured</span>' : '' ?><?= $tf($it['is_ration']) ? '<span class="rm-pill ok">ration</span>' : '' ?><?= $tf($it['is_cashflow']) ? '<span class="rm-pill muted" title="' . $h($cashName[$it['cashflow_category_id']] ?? '') . '">cash flow</span>' : '' ?></td>
                                    <td class="num"><?= $left === null ? '<span class="st-sub">no stock yet</span>' : '<span class="st-' . ((float)$left <= 0 ? 'out' : ((float)$left <= 5 ? 'low' : 'ok')) . '">' . $h(st_num($left)) . '</span> <span class="st-sub">' . $h($it['units']) . '</span>' ?></td>
                                    <td><?= $active ? '<span class="rm-pill ok">Active</span>' : '<span class="rm-pill muted">Inactive</span>' ?></td>
                                    <td class="text-end" style="white-space:nowrap">
                                        <button type="button" class="btn btn-sm btn-light js-edit" title="Edit"><i class="bi bi-pencil"></i></button>
                                        <form method="post" action="<?= $h($_SERVER['REQUEST_URI']) ?>" class="d-inline"><input type="hidden" name="item_id" value="<?= (int)$it['item_id'] ?>">
                                            <button class="btn btn-sm btn-light" name="action" value="toggle_featured" title="<?= $tf($it['is_featured']) ? 'Remove from featured' : 'Make featured' ?>"><i class="bi <?= $tf($it['is_featured']) ? 'bi-star-fill text-warning' : 'bi-star' ?>"></i></button>
                                            <?php if ($active): ?><button class="btn btn-sm btn-light" name="action" value="delete" title="Make inactive" onclick="return confirm('Make this item inactive? It will be hidden from stock out and the store. Its history stays.')"><i class="bi bi-eye-slash"></i></button>
                                            <?php else: ?><button class="btn btn-sm btn-light" name="action" value="activate" title="Make active again"><i class="bi bi-eye"></i></button><?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <?php if ($total > $PER): $pages = (int)ceil($total / $PER); ?>
                        <div class="d-flex justify-content-between align-items-center p-3"><span class="st-sub"><?= ($page - 1) * $PER + 1 ?>–<?= min($total, $page * $PER) ?> of <?= $total ?></span>
                            <span class="d-flex gap-1"><?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page - 1])) ?>">‹ Previous</a><?php endif; ?><?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page + 1])) ?>">Next ›</a><?php endif; ?></span></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- Add / edit -->
    <div class="offcanvas offcanvas-end it-panel" tabindex="-1" id="itPanel">
        <div class="offcanvas-header border-bottom"><h5 class="offcanvas-title" id="itTitle">New item</h5><button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button></div>
        <div class="offcanvas-body">
            <form method="post" id="itForm" action="<?= $h($_SERVER['REQUEST_URI']) ?>" autocomplete="off">
                <input type="hidden" name="action" id="fAction" value="add"><input type="hidden" name="item_id" id="fId">
                <div class="mb-2"><label class="form-label" for="item_name">Name *</label><input class="form-control" id="item_name" name="item_name" maxlength="150" required></div>
                <div class="row g-2 mb-2">
                    <div class="col-7"><label class="form-label" for="category">Category *</label><select class="form-select" id="category" name="category" required><option value="">Choose</option><?php foreach ($CATEGORIES as $c): ?><option><?= $h($c) ?></option><?php endforeach; ?></select></div>
                    <div class="col-5"><label class="form-label" for="access_scope">Access *</label><input class="form-control" id="access_scope" name="access_scope" list="scopeList" required value="<?= $h($scopes[0]) ?>"><datalist id="scopeList"><?php foreach ($scopes as $s): ?><option value="<?= $h($s) ?>"><?php endforeach; ?></datalist></div>
                </div>
                <div class="mb-2"><label class="form-label" for="description">Description</label><textarea class="form-control" id="description" name="description" rows="2" maxlength="1000"></textarea></div>
                <div class="d-flex gap-2 align-items-end mb-2"><img class="it-prev" id="prev" alt="" hidden><div class="flex-grow-1"><label class="form-label" for="image_url">Picture link</label><input class="form-control" id="image_url" name="image_url" maxlength="500" placeholder="https://…"></div></div>
                <div class="row g-2 mb-3">
                    <div class="col-6"><label class="form-label" for="rating">Rating (0–5)</label><input type="number" class="form-control" id="rating" name="rating" min="0" max="5" step="0.1"></div>
                    <div class="col-6"><label class="form-label" for="review_count">Number of reviews</label><input type="number" class="form-control" id="review_count" name="review_count" min="0" step="1"></div>
                </div>
                <div class="it-sw mb-2">
                    <label><input class="form-check-input m-0" type="checkbox" name="is_active" id="is_active" value="1" checked> Active</label>
                    <label><input class="form-check-input m-0" type="checkbox" name="is_featured" id="is_featured" value="1"> Featured</label>
                    <label><input class="form-check-input m-0" type="checkbox" name="is_ration" id="is_ration" value="1"> Ration item</label>
                    <label><input class="form-check-input m-0" type="checkbox" name="is_cashflow" id="is_cashflow" value="1"> Cash flow item</label>
                </div>
                <div class="mb-3" id="cashBox" hidden><label class="form-label" for="cashflow_category_id">Cash flow category *</label>
                    <select class="form-select" id="cashflow_category_id" name="cashflow_category_id"><option value="">Choose</option><?php foreach ($cashCats as $c): ?><option value="<?= (int)$c['id'] ?>"><?= $h($c['name']) ?></option><?php endforeach; ?></select>
                    <div class="st-sub mt-1">Money from selling this item is counted under this category.</div></div>
                <button class="btn btn-primary w-100" id="itSave"><i class="bi bi-check2"></i> Save item</button>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const panel = new bootstrap.Offcanvas(document.getElementById('itPanel')), f = document.getElementById('itForm');
            const cash = () => { const on = f.is_cashflow.checked; document.getElementById('cashBox').hidden = !on; f.cashflow_category_id.required = on; };
            const prev = () => { const u = f.image_url.value.trim(), im = document.getElementById('prev'); im.hidden = !u; if (u) { im.src = u; im.onerror = () => im.hidden = true; } };
            f.is_cashflow.onchange = cash; f.image_url.oninput = prev;
            function open(d) {
                f.reset();
                document.getElementById('itTitle').textContent = d ? 'Edit ' + d.item_name : 'New item';
                document.getElementById('fAction').value = d ? 'edit' : 'add'; document.getElementById('fId').value = d ? d.item_id : '';
                if (d) {
                    ['item_name', 'access_scope', 'image_url', 'description', 'rating', 'review_count'].forEach(k => f[k].value = d[k] ?? '');
                    if (d.category && ![...f.category.options].some(o => o.value === d.category)) f.category.add(new Option(d.category, d.category));
                    f.category.value = d.category || '';
                    ['is_active', 'is_featured', 'is_ration', 'is_cashflow'].forEach(k => f[k].checked = !!d[k]);
                    f.cashflow_category_id.value = d.cashflow_category_id || '';
                }
                cash(); prev(); panel.show();
                setTimeout(() => f.item_name.focus(), 300);
            }
            document.getElementById('newBtn').onclick = () => open(null);
            document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => open(JSON.parse(b.closest('tr').dataset.d)));
            f.addEventListener('submit', () => { const b = document.getElementById('itSave'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…'; });
            <?php if ($old): ?>open(<?= json_encode(['item_id' => (int)($old['item_id'] ?? 0) ?: '', 'item_name' => $old['item_name'] ?? '', 'access_scope' => $old['access_scope'] ?? '', 'image_url' => $old['image_url'] ?? '', 'description' => $old['description'] ?? '',
                'category' => $old['category'] ?? '', 'rating' => $old['rating'] ?? '', 'review_count' => $old['review_count'] ?? '', 'is_active' => !empty($old['is_active']), 'is_featured' => !empty($old['is_featured']), 'is_ration' => !empty($old['is_ration']),
                'is_cashflow' => !empty($old['is_cashflow']), 'cashflow_category_id' => $old['cashflow_category_id'] ?? '']) ?>); <?php if (($old['action'] ?? '') === 'add'): ?>document.getElementById('fAction').value = 'add'; document.getElementById('itTitle').textContent = 'New item';<?php endif; ?><?php endif; ?>
            <?php if (isset($_GET['edit']) && ctype_digit((string)$_GET['edit'])): $e = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM stock_item WHERE item_id = $1", [(int)$_GET['edit']])); if ($e): ?>
                open(<?= json_encode(['item_id' => (int)$e['item_id'], 'item_name' => $e['item_name'], 'access_scope' => $e['access_scope'], 'image_url' => $e['image_url'], 'description' => $e['description'], 'category' => $e['category'], 'rating' => $e['rating'], 'review_count' => $e['review_count'],
                    'is_active' => $tf($e['is_active']), 'is_featured' => $tf($e['is_featured']), 'is_ration' => $tf($e['is_ration']), 'is_cashflow' => $tf($e['is_cashflow']), 'cashflow_category_id' => $e['cashflow_category_id']]) ?>);
            <?php endif; endif; ?>
        })();
    </script>
</body>

</html>
