<?php
/*
 * Stock Report – for each item and unit: received, given out and what is left (received − given out).
 *   Filter by active / inactive items, category or name; download as CSV.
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
$filter = in_array($_GET['filter'] ?? '', ['active', 'inactive', 'all'], true) ? $_GET['filter'] : 'active';
$rows = st_levels($con, ['active' => 'i.is_active = true', 'inactive' => 'i.is_active = false', 'all' => 'TRUE'][$filter]);
$LOW = 5;   // "running low" when this many or fewer are left
$cats = array_values(array_unique(array_filter(array_column($rows, 'category'))));
sort($cats);
$out = count(array_filter($rows, fn($r) => (float)$r['in_stock'] <= 0));
$low = count(array_filter($rows, fn($r) => (float)$r['in_stock'] > 0 && (float)$r['in_stock'] <= $LOW));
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
        .sr-bar { height: 6px; border-radius: 6px; background: #eef1f5; overflow: hidden; width: 110px; display: inline-block; vertical-align: middle; }
        .sr-bar i { display: block; height: 100%; background: #3567d6; }
        th.sort { cursor: pointer; } th.sort:hover { color: var(--rm-brand); }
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
            <?= st_nav('stock_in.php') ?>
            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-box-seam"></i><div class="k">Items in the report</div><div class="v"><?= count($rows) ?></div><div class="n"><?= $filter === 'all' ? 'active and inactive' : $filter ?> items with stock records</div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">In stock</div><div class="v"><?= count($rows) - $out - $low ?></div><div class="n">more than <?= $LOW ?> left</div></div>
                <div class="rm-stat"><i class="bi bi-exclamation-circle"></i><div class="k">Running low</div><div class="v" style="<?= $low ? 'color:#b45309' : '' ?>"><?= $low ?></div><div class="n"><?= $LOW ?> or fewer left</div></div>
                <div class="rm-stat"><i class="bi bi-x-circle"></i><div class="k">Out of stock</div><div class="v" style="<?= $out ? 'color:#b42318' : '' ?>"><?= $out ?></div><div class="n">nothing left</div></div>
            </div>

            <div class="st-card">
                <div class="st-bar">
                    <div class="input-group input-group-sm" style="max-width:260px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" class="form-control" id="q" placeholder="Find an item"></div>
                    <select class="form-select form-select-sm" id="cat" style="width:auto"><option value="">All categories</option><?php foreach ($cats as $c): ?><option><?= $h($c) ?></option><?php endforeach; ?></select>
                    <select class="form-select form-select-sm" id="lvl" style="width:auto"><option value="">Any stock level</option><option value="low">Running low</option><option value="out">Out of stock</option><option value="ok">In stock</option></select>
                    <form method="get" class="d-inline"><select class="form-select form-select-sm" name="filter" onchange="this.form.submit()" style="width:auto"><option value="active" <?= $filter === 'active' ? 'selected' : '' ?>>Active items</option><option value="inactive" <?= $filter === 'inactive' ? 'selected' : '' ?>>Inactive items</option><option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>All items</option></select></form>
                    <span class="st-sub ms-auto" id="cnt"></span>
                    <button class="btn btn-sm btn-light" id="csv"><i class="bi bi-download"></i> CSV</button>
                </div>
                <?php if (!$rows): ?><div class="rm-empty py-5"><i class="bi bi-inbox"></i>No stock recorded for these items.</div><?php else: ?>
                    <div class="table-responsive"><table class="st-t" id="tbl">
                        <thead><tr><th class="sort" data-k="name">Item</th><th class="sort" data-k="cat">Category</th><th>Unit</th><th class="num sort" data-k="added">Received</th><th class="num sort" data-k="given">Given out</th><th class="num sort" data-k="left">Left</th><th></th><th class="sort" data-k="last">Last movement</th></tr></thead>
                        <tbody>
                            <?php foreach ($rows as $r): $left = (float)$r['in_stock']; $added = (float)$r['added']; $lvl = $left <= 0 ? 'out' : ($left <= $LOW ? 'low' : 'ok'); $last = max((string)$r['last_in'], (string)$r['last_out']); ?>
                                <tr data-name="<?= $h(strtolower($r['item_name'])) ?>" data-cat="<?= $h($r['category']) ?>" data-lvl="<?= $lvl ?>" data-added="<?= $added ?>" data-given="<?= (float)$r['given'] ?>" data-left="<?= $left ?>" data-last="<?= $h($last) ?>">
                                    <td><b><?= $h($r['item_name']) ?></b><?= $r['is_active'] === 't' ? '' : ' <span class="rm-pill muted">inactive</span>' ?><div class="st-sub">#<?= (int)$r['item_id'] ?></div></td>
                                    <td><?= $h($r['category']) ?: '–' ?></td>
                                    <td><?= $h($r['unit_name']) ?></td>
                                    <td class="num"><?= $h(st_num($added)) ?></td>
                                    <td class="num"><?= $h(st_num($r['given'])) ?></td>
                                    <td class="num"><span class="st-<?= $lvl ?>"><?= $h(st_num($left)) ?></span></td>
                                    <td><span class="sr-bar" title="<?= $added > 0 ? round(100 * max(0, $left) / $added) : 0 ?>% left"><i style="width:<?= $added > 0 ? min(100, round(100 * max(0, $left) / $added)) : 0 ?>%;background:<?= $lvl === 'out' ? '#d14343' : ($lvl === 'low' ? '#e0a400' : '#2e9b5f') ?>"></i></span></td>
                                    <td class="st-sub" style="white-space:nowrap"><?= $r['last_in'] ? 'in ' . date('d M Y', strtotime($r['last_in'])) : '' ?><?= $r['last_out'] ? '<br>out ' . date('d M Y', strtotime($r['last_out'])) : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const tbl = document.getElementById('tbl'); if (!tbl) return;
            const body = tbl.tBodies[0], trs = [...body.rows];
            const apply = () => {
                const q = document.getElementById('q').value.trim().toLowerCase(), c = document.getElementById('cat').value, l = document.getElementById('lvl').value;
                let n = 0;
                trs.forEach(tr => { const show = (!q || tr.dataset.name.includes(q)) && (!c || tr.dataset.cat === c) && (!l || tr.dataset.lvl === l); tr.hidden = !show; if (show) n++; });
                document.getElementById('cnt').textContent = `${n} of ${trs.length} shown`;
            };
            ['q', 'cat', 'lvl'].forEach(id => document.getElementById(id).addEventListener('input', apply));
            let sk = null, dir = 1;
            tbl.querySelectorAll('th.sort').forEach(th => th.onclick = () => {
                const k = th.dataset.k; dir = sk === k ? -dir : 1; sk = k;
                const numK = ['added', 'given', 'left'].includes(k);
                trs.sort((a, b) => numK ? (a.dataset[k] - b.dataset[k]) * dir : String(a.dataset[k]).localeCompare(String(b.dataset[k])) * dir).forEach(tr => body.appendChild(tr));
            });
            document.getElementById('csv').onclick = () => {
                const q = v => '"' + String(v).replace(/"/g, '""') + '"';
                const lines = [['Item', 'Category', 'Unit', 'Received', 'Given out', 'Left'].map(q).join(',')];
                trs.filter(tr => !tr.hidden).forEach(tr => { const t = tr.cells; lines.push([t[0].querySelector('b').textContent, t[1].textContent, t[2].textContent, tr.dataset.added, tr.dataset.given, tr.dataset.left].map(q).join(',')); });
                const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\n')], { type: 'text/csv' })); a.download = 'stock_report_' + new Date().toISOString().slice(0, 10) + '.csv'; a.click();
            };
            apply();
        })();
    </script>
</body>

</html>
