<?php
/*
 * Inventory insights – every stock record for an academic year (1 Apr – 31 Mar).
 *   view=stock_add           what came in
 *   view=stock_distribution  what was given out, to whom
 *   view=user_distribution   totals per person and item
 *   view=item_summary        per item: received, given out, people reached
 * Filters run in SQL; the table pages 50 rows at a time; "Download CSV" gives every row for the filters.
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

// Academic years: the current one and the four before it (as before).
$startNow = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$years = [];
for ($i = 0; $i <= 4; $i++) $years[] = ($startNow - $i) . '-' . ($startNow - $i + 1);
$year = in_array($_GET['year'] ?? '', $years, true) ? $_GET['year'] : $years[0];
[$y1, $y2] = array_map('intval', explode('-', $year));
$from = "$y1-04-01";
$to = "$y2-03-31";

$views = [
    'stock_add' => ['Received', 'bi-box-arrow-in-down'],
    'stock_distribution' => ['Given out', 'bi-box-arrow-up'],
    'user_distribution' => ['By person', 'bi-people'],
    'item_summary' => ['By item', 'bi-box-seam'],
];
$view = isset($views[$_GET['view'] ?? '']) ? $_GET['view'] : 'stock_add';
$q = trim((string)($_GET['q'] ?? ''));
$item = (int)($_GET['item'] ?? 0);
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 50;

$who = "COALESCE(m.fullname, s.studentname, hr.name)";
$whoJoin = "LEFT JOIN rssimyaccount_members m ON m.associatenumber = d.distributed_to
            LEFT JOIN rssimyprofile_student s ON s.student_id = d.distributed_to
            LEFT JOIN public_health_records hr ON hr.id::text = d.distributed_to";
$params = [$from, $to];
$cond = [];
if ($item) { $params[] = $item; $cond[] = 'i.item_id = $' . count($params); }
$like = $q !== '' ? '%' . $q . '%' : null;

switch ($view) {
    case 'stock_add':
        if ($like) { $params[] = $like; $n = count($params); $cond[] = "(i.item_name ILIKE \$$n OR a.source ILIKE \$$n OR a.description ILIKE \$$n OR ab.fullname ILIKE \$$n OR a.transaction_id::text = \$$n)"; }
        $base = "FROM stock_add a JOIN stock_item i ON i.item_id = a.item_id JOIN stock_item_unit u ON u.unit_id = a.unit_id
                 LEFT JOIN rssimyaccount_members ab ON ab.associatenumber = a.added_by
                 WHERE a.date_received BETWEEN \$1 AND \$2" . ($cond ? ' AND ' . implode(' AND ', $cond) : '');
        $select = "SELECT a.transaction_id AS ref, a.date_received AS date, i.item_name, a.quantity_received AS qty, u.unit_name, a.source, a.description, a.timestamp, a.added_by, ab.fullname AS added_by_name $base ORDER BY a.date_received DESC, a.timestamp DESC";
        $cols = ['ref' => 'Ref', 'date' => 'Date received', 'item_name' => 'Item', 'qty' => 'Qty', 'unit_name' => 'Unit', 'source' => 'Source', 'description' => 'Notes', 'added_by_name' => 'Added by', 'timestamp' => 'Saved on'];
        break;
    case 'stock_distribution':
        if ($like) { $params[] = $like; $n = count($params); $cond[] = "(i.item_name ILIKE \$$n OR d.distributed_to ILIKE \$$n OR $who ILIKE \$$n OR d.description ILIKE \$$n OR d.transaction_out_id::text = \$$n)"; }
        $base = "FROM stock_out d JOIN stock_item i ON i.item_id = d.item_distributed JOIN stock_item_unit u ON u.unit_id = d.unit $whoJoin
                 LEFT JOIN rssimyaccount_members db ON db.associatenumber = d.distributed_by
                 WHERE d.date BETWEEN \$1 AND \$2" . ($cond ? ' AND ' . implode(' AND ', $cond) : '');
        $select = "SELECT d.transaction_out_id AS ref, d.date, d.distributed_to, $who AS distributed_to_name, i.item_name, d.quantity_distributed AS qty, u.unit_name, d.description, d.timestamp, db.fullname AS distributed_by_name $base ORDER BY d.date DESC, d.timestamp DESC";
        $cols = ['ref' => 'Ref', 'date' => 'Date', 'distributed_to_name' => 'Given to', 'item_name' => 'Item', 'qty' => 'Qty', 'unit_name' => 'Unit', 'description' => 'Notes', 'distributed_by_name' => 'Given by', 'timestamp' => 'Saved on'];
        break;
    case 'user_distribution':
        if ($like) { $params[] = $like; $n = count($params); $cond[] = "(i.item_name ILIKE \$$n OR d.distributed_to ILIKE \$$n OR $who ILIKE \$$n)"; }
        $base = "FROM stock_out d JOIN stock_item i ON i.item_id = d.item_distributed JOIN stock_item_unit u ON u.unit_id = d.unit $whoJoin
                 WHERE d.date BETWEEN \$1 AND \$2" . ($cond ? ' AND ' . implode(' AND ', $cond) : '') . "
                 GROUP BY d.distributed_to, m.fullname, s.studentname, hr.name, i.item_id, i.item_name, u.unit_id, u.unit_name";
        $select = "SELECT d.distributed_to, $who AS distributed_to_name, i.item_name, SUM(d.quantity_distributed) AS qty, u.unit_name, COUNT(*) AS times, MIN(d.date) AS first_date, MAX(d.date) AS last_date $base ORDER BY $who NULLS LAST, d.distributed_to, i.item_name";
        $cols = ['distributed_to_name' => 'Person', 'item_name' => 'Item', 'qty' => 'Total given', 'unit_name' => 'Unit', 'times' => 'Times', 'first_date' => 'First', 'last_date' => 'Last'];
        break;
    case 'item_summary':
        if ($like) { $params[] = $like; $cond[] = 'i.item_name ILIKE $' . count($params); }
        $base = "FROM stock_item i CROSS JOIN stock_item_unit u
                 LEFT JOIN (SELECT item_id, unit_id, SUM(quantity_received) AS got, COUNT(*) AS ins FROM stock_add WHERE date_received BETWEEN \$1 AND \$2 GROUP BY 1, 2) a ON a.item_id = i.item_id AND a.unit_id = u.unit_id
                 LEFT JOIN (SELECT item_distributed, unit, SUM(quantity_distributed) AS gave, COUNT(DISTINCT distributed_to) AS people FROM stock_out WHERE date BETWEEN \$1 AND \$2 GROUP BY 1, 2) o ON o.item_distributed = i.item_id AND o.unit = u.unit_id
                 WHERE (a.got IS NOT NULL OR o.gave IS NOT NULL)" . ($cond ? ' AND ' . implode(' AND ', $cond) : '');
        $select = "SELECT i.item_name, u.unit_name, COALESCE(a.got, 0) AS got, COALESCE(a.ins, 0) AS ins, COALESCE(o.gave, 0) AS gave, COALESCE(o.people, 0) AS people $base ORDER BY COALESCE(o.gave, 0) DESC, i.item_name";
        $cols = ['item_name' => 'Item', 'unit_name' => 'Unit', 'got' => 'Received', 'ins' => 'Deliveries', 'gave' => 'Given out', 'people' => 'People reached'];
        break;
}

$fmt = function ($k, $v) {
    if ($v === null || $v === '') return '';
    if ($k === 'timestamp') return date('d/m/Y h:i A', strtotime($v));
    if (in_array($k, ['date', 'first_date', 'last_date'], true)) return date('d/m/Y', strtotime($v));
    if (in_array($k, ['qty', 'got', 'gave'], true)) return st_num($v);
    return (string)$v;
};

// CSV of every row for these filters.
if (isset($_GET['csv'])) {
    $r = pg_query_params($con, $select, $params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock-' . $view . '-' . $year . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $csvCols = $cols;
    if (isset($csvCols['distributed_to_name'])) $csvCols = ['distributed_to' => 'ID'] + $csvCols;
    fputcsv($out, array_values($csvCols));
    while ($r && ($row = pg_fetch_assoc($r))) {
        if (isset($row['added_by_name']) && !$row['added_by_name']) $row['added_by_name'] = $row['added_by'];
        fputcsv($out, array_map(fn($k) => $fmt($k, $row[$k] ?? ''), array_keys($csvCols)));
    }
    exit;
}

$total = (int)@pg_fetch_result(pg_query_params($con, $view === 'user_distribution' || $view === 'item_summary' ? "SELECT COUNT(*) FROM (SELECT 1 $base) t" : "SELECT COUNT(*) $base", $params), 0, 0);
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$rows = pg_fetch_all(pg_query_params($con, $select . " LIMIT $per OFFSET " . (($page - 1) * $per), $params)) ?: [];

// Year totals for the cards (not affected by search).
$st = pg_fetch_assoc(pg_query_params($con, "SELECT
    (SELECT COUNT(*) FROM stock_add WHERE date_received BETWEEN \$1 AND \$2) AS ins,
    (SELECT COUNT(DISTINCT item_id) FROM stock_add WHERE date_received BETWEEN \$1 AND \$2) AS in_items,
    (SELECT COUNT(*) FROM stock_out WHERE date BETWEEN \$1 AND \$2) AS outs,
    (SELECT COUNT(DISTINCT distributed_to) FROM stock_out WHERE date BETWEEN \$1 AND \$2) AS people,
    (SELECT COUNT(DISTINCT item_distributed) FROM stock_out WHERE date BETWEEN \$1 AND \$2) AS out_items", [$from, $to])) ?: [];
$top = pg_fetch_all(pg_query_params($con, "SELECT i.item_name, u.unit_name, SUM(d.quantity_distributed) AS qty FROM stock_out d JOIN stock_item i ON i.item_id = d.item_distributed JOIN stock_item_unit u ON u.unit_id = d.unit WHERE d.date BETWEEN \$1 AND \$2 GROUP BY 1, 2 ORDER BY 3 DESC LIMIT 5", [$from, $to])) ?: [];
$itemList = pg_fetch_all(pg_query($con, "SELECT item_id, item_name FROM stock_item ORDER BY item_name")) ?: [];

$link = function (array $over = []) use ($view, $year, $q, $item) {
    $a = array_filter(array_merge(['view' => $view, 'year' => $year, 'q' => $q, 'item' => $item ?: null], $over), fn($v) => $v !== null && $v !== '');
    return 'inventory-insights.php?' . http_build_query($a);
};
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
        .ii-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line, #e5e7eb); padding: 0 12px; overflow-x: auto; }
        .ii-tabs a { padding: 10px 12px; color: var(--rm-sub, #64748b); text-decoration: none; border-bottom: 2px solid transparent; white-space: nowrap; font-weight: 600; font-size: .9rem; }
        .ii-tabs a.on { color: var(--rm-brand, #2563eb); border-color: var(--rm-brand, #2563eb); }
        .ii-top li { display: flex; justify-content: space-between; padding: 3px 0; font-size: .85rem; }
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
            <?= st_nav('inventory-insights.php') ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><div class="k">Received in <?= $h($year) ?></div><div class="v"><?= (int)($st['ins'] ?? 0) ?></div><div class="n">records · <?= (int)($st['in_items'] ?? 0) ?> different items</div></div>
                <div class="rm-stat"><div class="k">Given out</div><div class="v"><?= (int)($st['outs'] ?? 0) ?></div><div class="n">records · <?= (int)($st['out_items'] ?? 0) ?> different items</div></div>
                <div class="rm-stat"><div class="k">People reached</div><div class="v"><?= (int)($st['people'] ?? 0) ?></div><div class="n">got at least one item</div></div>
                <div class="rm-stat"><div class="k">Most given out</div>
                    <?php if ($top): ?><ul class="list-unstyled mb-0 mt-1 ii-top"><?php foreach (array_slice($top, 0, 3) as $t): ?><li><span><?= $h($t['item_name']) ?></span><b><?= st_num($t['qty']) ?> <small class="st-sub fw-normal"><?= $h($t['unit_name']) ?></small></b></li><?php endforeach; ?></ul>
                    <?php else: ?><div class="n mt-2">nothing given out yet</div><?php endif; ?></div>
            </div>

            <div class="st-card">
                <div class="ii-tabs">
                    <?php foreach ($views as $k => [$label, $icon]): ?>
                        <a href="<?= $h($link(['view' => $k, 'p' => null])) ?>" class="<?= $k === $view ? 'on' : '' ?>"><i class="bi <?= $icon ?>"></i> <?= $label ?></a>
                    <?php endforeach; ?>
                </div>
                <form method="get" class="st-bar">
                    <input type="hidden" name="view" value="<?= $h($view) ?>">
                    <select name="year" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Academic year">
                        <?php foreach ($years as $y): ?><option value="<?= $y ?>" <?= $y === $year ? 'selected' : '' ?>><?= $y ?> (Apr–Mar)</option><?php endforeach; ?>
                    </select>
                    <select name="item" class="form-select form-select-sm" style="width:auto;max-width:220px" onchange="this.form.submit()" aria-label="Item">
                        <option value="">All items</option>
                        <?php foreach ($itemList as $it): ?><option value="<?= (int)$it['item_id'] ?>" <?= (int)$it['item_id'] === $item ? 'selected' : '' ?>><?= $h($it['item_name']) ?></option><?php endforeach; ?>
                    </select>
                    <div class="input-group input-group-sm" style="max-width:280px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" name="q" class="form-control" value="<?= $h($q) ?>" placeholder="<?= $view === 'stock_add' ? 'Item, source, notes, ref' : ($view === 'item_summary' ? 'Item name' : 'Person, ID, item') ?>"></div>
                    <button class="btn btn-sm btn-primary">Show</button>
                    <?php if ($q !== '' || $item): ?><a class="btn btn-sm btn-light" href="<?= $h('inventory-insights.php?view=' . $view . '&year=' . $year) ?>">Clear</a><?php endif; ?>
                    <span class="st-sub ms-auto"><?= $total ?> row<?= $total === 1 ? '' : 's' ?></span>
                    <?php if ($total): ?><a class="btn btn-sm btn-light" href="<?= $h($link(['csv' => 1])) ?>"><i class="bi bi-download"></i> Download CSV</a><?php endif; ?>
                </form>

                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-inboxes"></i><?= $q !== '' || $item ? 'Nothing matches these filters.' : 'No records in ' . $h($year) . '.' ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="st-t">
                            <thead><tr><?php foreach ($cols as $k => $label): ?><th class="<?= in_array($k, ['qty', 'got', 'gave', 'ins', 'people', 'times'], true) ? 'text-end' : '' ?>"><?= $label ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <?php foreach ($cols as $k => $label): $v = $r[$k] ?? ''; ?>
                                            <?php if ($k === 'distributed_to_name'): ?>
                                                <td><b><?= $h($v ?: $r['distributed_to']) ?></b><?= $v ? '<div class="st-sub small">' . $h($r['distributed_to']) . '</div>' : '' ?></td>
                                            <?php elseif ($k === 'added_by_name'): ?>
                                                <td><?= $h($v ?: $r['added_by']) ?></td>
                                            <?php elseif ($k === 'ref'): ?>
                                                <td class="st-sub">#<?= $h($v) ?></td>
                                            <?php elseif ($k === 'item_name'): ?>
                                                <td><b><?= $h($v) ?></b></td>
                                            <?php elseif ($k === 'gave' || $k === 'got'): ?>
                                                <td class="text-end <?= $k === 'gave' ? 'fw-semibold' : '' ?>"><?= $h($fmt($k, $v)) ?></td>
                                            <?php else: ?>
                                                <td class="<?= in_array($k, ['qty', 'ins', 'people', 'times'], true) ? 'text-end' : '' ?><?= $k === 'timestamp' || $k === 'description' ? ' st-sub small' : '' ?>"><?= $h($fmt($k, $v)) ?></td>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($pages > 1): ?>
                        <div class="d-flex justify-content-between align-items-center p-3 border-top">
                            <span class="st-sub small">Page <?= $page ?> of <?= $pages ?></span>
                            <div class="btn-group btn-group-sm">
                                <a class="btn btn-light<?= $page <= 1 ? ' disabled' : '' ?>" href="<?= $h($link(['p' => $page - 1])) ?>">‹ Previous</a>
                                <a class="btn btn-light<?= $page >= $pages ? ' disabled' : '' ?>" href="<?= $h($link(['p' => $page + 1])) ?>">Next ›</a>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
