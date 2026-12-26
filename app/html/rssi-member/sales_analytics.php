<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

/*
 * Sales Analytics (Community Supply / e-mart): sales, freebies and line items for a date range, optionally for some
 * products and one payment mode. Cancelled, refunded and failed orders are left out everywhere.
 *   Paid order  = total_amount > 0; freebie = total_amount = 0.
 *   Line value  = MRP (base price, else custom price, else unit price) less the line's discount %, times quantity.
 * All queries share the same parameters: $1 from, $2 to, $3 payment mode ('' = all), $4 product ids (int array).
 */

/* ------------------------------------------------------------ filters */
$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
if (!$validDate($dateFrom) || !$validDate($dateTo)) { $dateFrom = date('Y-m-01'); $dateTo = date('Y-m-t'); }
if ($dateTo < $dateFrom) [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
$paymentMode = trim((string) ($_GET['payment_mode'] ?? ''));
$productFilter = $_GET['product_id'] ?? [];
if (!is_array($productFilter)) $productFilter = [$productFilter];
$productFilter = array_values(array_unique(array_filter(array_map('intval', $productFilter))));

$P = [$dateFrom, $dateTo, $paymentMode, '{' . implode(',', $productFilter) . '}'];
// common WHERE: dates, not cancelled, products; payment mode unless $withPayment is false
$where = fn(bool $withPayment = true) => "o.order_date::date BETWEEN $1::date AND $2::date
      AND (o.status IS NULL OR o.status NOT IN ('cancelled','refunded','failed'))
      AND (cardinality($4::int[]) = 0 OR oi.product_id = ANY($4::int[]))
      AND " . ($withPayment ? "($3::text = '' OR o.payment_mode = $3::text)" : "$3::text IS NOT DISTINCT FROM $3::text");
$q = function (string $sql) use ($con, $P) {
    $r = pg_query_params($con, $sql, $P);
    if (!$r) error_log('sales_analytics: ' . pg_last_error($con));
    return $r ? (pg_fetch_all($r) ?: []) : [];
};

$mrp = "COALESCE(NULLIF(oi.base_price,0), NULLIF(oi.custom_price,0), oi.unit_price)";
$final = "($mrp * (1 - COALESCE(oi.discount_percent,0)/100.0))";
$line = "($final * oi.quantity)";
$from = "FROM emart_orders o JOIN emart_order_items oi ON oi.order_id = o.order_id";
$people = "LEFT JOIN rssimyprofile_student s ON o.beneficiary = s.student_id
        LEFT JOIN rssimyaccount_members m ON o.beneficiary = m.associatenumber
        LEFT JOIN public_health_records h ON o.beneficiary = h.id::text";

/* ------------------------------------------------------------ CSV export of every line item */
if (($_GET['export'] ?? '') === 'line_items') {
    $rows = $q("SELECT o.order_id, o.order_number, o.order_date, o.payment_mode, o.total_amount AS order_total,
            COALESCE(s.studentname, m.fullname, h.name) AS customer_name, oi.product_id,
            COALESCE(si.item_name, 'Product #' || oi.product_id) AS product_name, oi.quantity,
            $mrp AS mrp, COALESCE(oi.discount_percent,0) AS discount_percent, ($mrp - $final) AS discount_amount,
            $final AS final_price, ($mrp * oi.quantity) AS mrp_value, $line AS line_total
        $from LEFT JOIN stock_item si ON si.item_id = oi.product_id $people
        WHERE " . $where() . " ORDER BY o.order_date DESC, o.order_id DESC, oi.item_id ASC");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="detailed_line_items_' . date('Y-m-d_His') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Order ID', 'Order Number', 'Order Date', 'Customer', 'Product ID', 'Product Name', 'Quantity', 'MRP', 'Discount %', 'Discount Amount', 'Final Price', 'MRP Value', 'Line Total', 'Order Total', 'Payment Mode']);
    $n2 = fn($v) => number_format((float) $v, 2, '.', '');
    foreach ($rows as $r) {
        fputcsv($out, [$r['order_id'], $r['order_number'], date('d/m/Y', strtotime($r['order_date'])), $r['customer_name'] ?? '', $r['product_id'], $r['product_name'],
            (int) $r['quantity'], $n2($r['mrp']), $n2($r['discount_percent']), $n2($r['discount_amount']), $n2($r['final_price']), $n2($r['mrp_value']), $n2($r['line_total']),
            $n2($r['order_total']), ucfirst($r['payment_mode'] ?? '')]);
    }
    fclose($out);
    exit;
}

/* ------------------------------------------------------------ figures */
$monthly = $q("SELECT TO_CHAR(o.order_date, 'YYYY-MM') AS month_key, TO_CHAR(o.order_date, 'Mon YYYY') AS month_label,
        SUM($line) AS total_amount, COUNT(DISTINCT o.order_id) AS order_count
    $from WHERE " . $where() . " AND o.total_amount > 0 GROUP BY 1, 2 ORDER BY 1");
// payment split: cash and online only, whatever payment mode is chosen
$payment = $q("SELECT LOWER(o.payment_mode) AS payment_mode, SUM($line) AS total_amount, COUNT(DISTINCT o.order_id) AS order_count
    $from WHERE " . $where(false) . " AND LOWER(o.payment_mode) IN ('cash','online') AND o.total_amount > 0
    GROUP BY 1 ORDER BY total_amount DESC");
$paidFree = $q("SELECT CASE WHEN o.total_amount > 0 THEN 'Paid' ELSE 'Freebie' END AS sale_type, COUNT(DISTINCT o.order_id) AS order_count,
        SUM(oi.quantity) AS total_qty, SUM($line) AS list_value
    $from WHERE " . $where() . " GROUP BY 1 ORDER BY 1");
$paidProducts = $q("SELECT oi.product_id, COALESCE(si.item_name, 'Product #' || oi.product_id) AS product_name, SUM(oi.quantity) AS total_qty,
        SUM($mrp * oi.quantity) AS mrp_value, SUM($mrp * oi.quantity) - SUM($line) AS discount_value, SUM($line) AS paid_amount,
        COUNT(DISTINCT o.order_id) AS order_count
    $from LEFT JOIN stock_item si ON si.item_id = oi.product_id
    WHERE " . $where() . " AND o.total_amount > 0 GROUP BY oi.product_id, si.item_name ORDER BY paid_amount DESC, total_qty DESC");
$freeProducts = $q("SELECT oi.product_id, COALESCE(si.item_name, 'Product #' || oi.product_id) AS product_name, SUM(oi.quantity) AS total_qty,
        SUM($mrp * oi.quantity) AS mrp_value, COUNT(DISTINCT o.order_id) AS order_count
    $from LEFT JOIN stock_item si ON si.item_id = oi.product_id
    WHERE " . $where() . " AND o.total_amount = 0 GROUP BY oi.product_id, si.item_name ORDER BY mrp_value DESC, total_qty DESC");
// line items: one row per order + product + price (a product sold at two prices in one order shows twice)
$lines = $q("SELECT o.order_id, o.order_number, o.order_date::date::text AS order_date, o.payment_mode, o.total_amount AS order_total,
        COALESCE(s.studentname, m.fullname, h.name) AS customer_name, oi.product_id,
        COALESCE(si.item_name, 'Product #' || oi.product_id) AS product_name, $mrp AS mrp, $final AS final_price,
        COALESCE(oi.discount_percent, 0) AS discount_percent, SUM(oi.quantity) AS quantity,
        SUM($mrp * oi.quantity) - SUM($line) AS discount_amount, SUM($line) AS line_total
    $from LEFT JOIN stock_item si ON si.item_id = oi.product_id $people
    WHERE " . $where() . "
    GROUP BY o.order_id, o.order_number, o.order_date, o.payment_mode, o.total_amount, COALESCE(s.studentname, m.fullname, h.name),
        oi.product_id, si.item_name, $mrp, $final, COALESCE(oi.discount_percent, 0)
    ORDER BY o.order_id DESC");
$kpi = $q("SELECT SUM($line) AS total_paid, COUNT(DISTINCT o.order_id) AS total_orders, SUM(oi.quantity) AS total_qty
    $from WHERE " . $where() . " AND o.total_amount > 0")[0] ?? [];
$grandTotal = (float) ($kpi['total_paid'] ?? 0);
$totalOrders = (int) ($kpi['total_orders'] ?? 0);
$totalQty = (int) ($kpi['total_qty'] ?? 0);
$free = ['qty' => 0, 'value' => 0.0, 'orders' => 0];
$paid = ['qty' => 0, 'value' => 0.0, 'orders' => 0];
foreach ($paidFree as $r) {
    $t = $r['sale_type'] === 'Freebie' ? 'free' : 'paid';
    ${$t} = ['qty' => (int) $r['total_qty'], 'value' => (float) $r['list_value'], 'orders' => (int) $r['order_count']];
}

$modes = pg_fetch_all_columns(pg_query($con, "SELECT DISTINCT payment_mode FROM emart_orders WHERE payment_mode IS NOT NULL AND TRIM(payment_mode) <> '' ORDER BY 1")) ?: [];
$selectedProducts = $productFilter
    ? (pg_fetch_all(pg_query_params($con, "SELECT item_id, item_name FROM stock_item WHERE item_id = ANY($1::int[]) ORDER BY item_name", [$P[3]])) ?: [])
    : [];

$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$rs = fn($v, $d = 2) => '₹' . number_format((float) $v, $d);
$fmtD = fn($d) => date('d M Y', strtotime($d));
// date presets
$today = new DateTime('today');
$sessStart = (int) $today->format('n') >= 4 ? (int) $today->format('Y') : (int) $today->format('Y') - 1;
$presets = [
    'This month' => [date('Y-m-01'), date('Y-m-t')],
    'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'Last 3 months' => [date('Y-m-01', strtotime('first day of -2 months')), date('Y-m-t')],
    'This session' => [$sessStart . '-04-01', ($sessStart + 1) . '-03-31'],
];
$exportUrl = '?' . http_build_query(array_merge($_GET, ['date_from' => $dateFrom, 'date_to' => $dateTo, 'export' => 'line_items']));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php'; ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <style>
        .sa-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); margin-bottom: 14px; }
        .sa-card > .hd { padding: 12px 16px; border-bottom: 1px solid var(--rm-line); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .sa-card > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .sa-card > .bd { padding: 14px 16px; }
        .sa-sub { font-size: .78rem; color: var(--rm-sub); }
        .sa-filters { display: grid; grid-template-columns: 150px 150px minmax(220px, 1fr) 160px auto; gap: 10px; align-items: end; }
        @media (max-width: 991px) { .sa-filters { grid-template-columns: 1fr 1fr; } }
        .sa-filters .form-label { font-size: .78rem; font-weight: 600; margin-bottom: 3px; color: var(--rm-sub); }
        .sa-presets { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
        .sa-presets a { font-size: .78rem; padding: 3px 10px; border-radius: 999px; border: 1px solid var(--rm-line); color: #5f6368; text-decoration: none; }
        .sa-presets a.on, .sa-presets a:hover { background: var(--rm-brand-soft); border-color: #cfdcf8; color: var(--rm-brand); }
        .sa-charts { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 14px; }
        @media (max-width: 991px) { .sa-charts { grid-template-columns: 1fr; } }
        .sa-chart { position: relative; height: 280px; }
        .sa-cmp { display: flex; flex-direction: column; gap: 14px; }
        .sa-cmp .row-l { display: flex; justify-content: space-between; font-size: .84rem; margin-bottom: 4px; }
        .sa-bar { height: 8px; border-radius: 6px; background: #eef1f6; overflow: hidden; display: flex; }
        .sa-bar i { display: block; height: 100%; }
        .sa-bar i.p { background: #8fa9e6; }
        .sa-bar i.f { background: #f1c27d; }
        .sa-key { display: flex; gap: 12px; font-size: .76rem; color: var(--rm-sub); }
        .sa-key span::before { content: ''; display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin-right: 4px; background: var(--c); }
        .sa-tabs { display: inline-flex; background: #f3f5f8; border-radius: 9px; padding: 3px; }
        .sa-tabs button { border: 0; background: none; padding: 5px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #5f6368; }
        .sa-tabs button.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .sa-tabs .n { font-weight: 500; color: #98a2b3; margin-left: 3px; }
        .sa-table { margin: 0; font-size: .87rem; }
        .sa-table th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; white-space: nowrap; }
        .sa-table tfoot td { font-weight: 650; background: #fafbfc; }
        .sa-table tr > :first-child { padding-left: 16px; }
        .sa-table tr > :last-child { padding-right: 16px; }
        .sa-note { font-size: .78rem; color: var(--rm-sub); padding: 10px 16px; border-top: 1px solid var(--rm-line); }
        .sa-pane[hidden] { display: none; }
        .rmg-tbl tr.free td { background: #fffaf0; }
        .sa-tag { font-size: .7rem; padding: 1px 6px; border-radius: 6px; background: #fff4e5; color: #9a5b00; margin-left: 4px; }
        .select2-container--bootstrap-5 .select2-selection { min-height: 31px; font-size: .875rem; }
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
            <!-- filters -->
            <form method="get" class="sa-card" id="filterForm">
                <div class="bd">
                    <div class="sa-filters">
                        <div><label class="form-label" for="dateFrom">From</label><input type="date" class="form-control form-control-sm" id="dateFrom" name="date_from" value="<?= $h($dateFrom) ?>" required></div>
                        <div><label class="form-label" for="dateTo">To</label><input type="date" class="form-control form-control-sm" id="dateTo" name="date_to" value="<?= $h($dateTo) ?>" required></div>
                        <div><label class="form-label" for="productFilter">Products</label>
                            <select name="product_id[]" id="productFilter" multiple>
                                <?php foreach ($selectedProducts as $p): ?><option value="<?= (int) $p['item_id'] ?>" selected><?= $h($p['item_name']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div><label class="form-label" for="payMode">Payment mode</label>
                            <select name="payment_mode" id="payMode" class="form-select form-select-sm">
                                <option value="">All</option>
                                <?php foreach ($modes as $m): ?><option value="<?= $h($m) ?>" <?= $paymentMode === $m ? 'selected' : '' ?>><?= $h(ucfirst($m)) ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="d-flex gap-2"><button class="btn btn-primary btn-sm"><i class="bi bi-funnel"></i> Apply</button><a class="btn btn-light btn-sm" href="sales_analytics.php">Reset</a></div>
                    </div>
                    <div class="sa-presets">
                        <?php foreach ($presets as $lbl => [$a, $b]):
                            $url = '?' . http_build_query(array_merge($_GET, ['date_from' => $a, 'date_to' => $b])); ?>
                            <a href="<?= $h($url) ?>" class="<?= $a === $dateFrom && $b === $dateTo ? 'on' : '' ?>"><?= $h($lbl) ?></a>
                        <?php endforeach; ?>
                        <span class="sa-sub ms-1 align-self-center">Showing <?= $fmtD($dateFrom) ?> – <?= $fmtD($dateTo) ?><?= $paymentMode !== '' ? ' · ' . $h(ucfirst($paymentMode)) : '' ?><?= $selectedProducts ? ' · ' . count($selectedProducts) . ' product' . (count($selectedProducts) === 1 ? '' : 's') : '' ?>. Cancelled, refunded and failed orders are not counted.</span>
                    </div>
                </div>
            </form>

            <!-- totals -->
            <div class="rm-stats">
                <div class="rm-stat hl"><i class="bi bi-currency-rupee"></i><div class="k">Sales (paid)</div><div class="v"><?= $rs($grandTotal) ?></div><div class="n">After discounts</div></div>
                <div class="rm-stat"><i class="bi bi-cart-check"></i><div class="k">Paid orders</div><div class="v"><?= number_format($totalOrders) ?></div><div class="n"><?= $totalOrders ? 'Average ' . $rs($grandTotal / $totalOrders) . ' an order' : '–' ?></div></div>
                <div class="rm-stat"><i class="bi bi-box-seam"></i><div class="k">Items sold</div><div class="v"><?= number_format($totalQty) ?></div><div class="n">In paid orders</div></div>
                <div class="rm-stat"><i class="bi bi-gift"></i><div class="k">Given free</div><div class="v"><?= number_format($free['qty']) ?> <span class="sa-sub">items</span></div><div class="n">Worth <?= $rs($free['value']) ?> at list price · <?= $free['orders'] ?> order<?= $free['orders'] === 1 ? '' : 's' ?></div></div>
            </div>

            <!-- charts -->
            <div class="sa-charts">
                <div class="sa-card">
                    <div class="hd"><h2>Sales by month</h2><span class="sa-sub">Paid sales (bars) and paid orders (line)</span></div>
                    <div class="bd"><div class="sa-chart"><canvas id="monthlyChart"></canvas></div></div>
                </div>
                <div class="sa-card">
                    <div class="hd"><h2>Cash and online</h2><span class="sa-sub">Paid sales by payment mode</span></div>
                    <div class="bd"><div class="sa-chart"><canvas id="paymentChart"></canvas></div></div>
                </div>
                <div class="sa-card">
                    <div class="hd"><h2>Paid sales by product</h2><span class="sa-sub"><?= count($paidProducts) > 15 ? 'Top 15 of ' . count($paidProducts) : 'All products' ?></span></div>
                    <div class="bd"><div class="sa-chart" style="height:<?= max(180, min(15, count($paidProducts)) * 28 + 40) ?>px"><canvas id="productChart"></canvas></div></div>
                </div>
                <div class="sa-card">
                    <div class="hd"><h2>Paid and free</h2><span class="sa-sub">Share of items and list value</span></div>
                    <div class="bd sa-cmp">
                        <?php
                        $pct = fn($a, $b) => ($a + $b) > 0 ? round($a * 100 / ($a + $b)) : 0;
                        foreach ([['Items', $paid['qty'], $free['qty'], fn($v) => number_format($v)], ['List value', $paid['value'], $free['value'], fn($v) => $rs($v, 0)], ['Orders', $paid['orders'], $free['orders'], fn($v) => number_format($v)]] as [$lbl, $a, $b, $f]):
                            $pp = $pct($a, $b); ?>
                            <div>
                                <div class="row-l"><b><?= $lbl ?></b><span><?= $f($a) ?> paid · <?= $f($b) ?> free</span></div>
                                <div class="sa-bar"><i class="p" style="width:<?= ($a + $b) > 0 ? $pp : 0 ?>%"></i><i class="f" style="width:<?= ($a + $b) > 0 ? 100 - $pp : 0 ?>%"></i></div>
                            </div>
                        <?php endforeach; ?>
                        <div class="sa-key"><span style="--c:#8fa9e6">Paid</span><span style="--c:#f1c27d">Free (₹0 orders)</span></div>
                    </div>
                </div>
            </div>

            <!-- tables -->
            <div class="sa-card">
                <div class="hd">
                    <span class="sa-tabs" id="saTabs">
                        <button type="button" class="on" data-p="pProducts">Products sold<span class="n"><?= count($paidProducts) ?></span></button>
                        <button type="button" data-p="pFree">Given free<span class="n"><?= count($freeProducts) ?></span></button>
                        <button type="button" data-p="pLines">Line items<span class="n"><?= count($lines) ?></span></button>
                    </span>
                    <div class="ms-auto d-flex gap-2 align-items-center" id="lineTools" hidden>
                        <input type="search" class="form-control form-control-sm" id="lineSearch" placeholder="Search order, customer, product" style="min-width:230px">
                        <a href="<?= $h($exportUrl) ?>" class="btn btn-outline-secondary btn-sm text-nowrap"><i class="bi bi-download"></i> Export CSV</a>
                    </div>
                </div>

                <div class="sa-pane" id="pProducts">
                    <?php if (!$paidProducts): ?>
                        <div class="rm-empty py-4"><i class="bi bi-cart"></i><div>No paid sales for these filters.</div></div>
                    <?php else:
                        $sq = $sm = $sd = $sp = 0; ?>
                        <div class="table-responsive">
                            <table class="table sa-table">
                                <thead><tr><th>Product</th><th class="text-end">Qty sold</th><th class="text-end">Orders</th><th class="text-end">MRP value</th><th class="text-end">Discount</th><th class="text-end">Paid sales</th></tr></thead>
                                <tbody>
                                    <?php foreach ($paidProducts as $p):
                                        $sq += (int) $p['total_qty']; $sm += (float) $p['mrp_value']; $sd += (float) $p['discount_value']; $sp += (float) $p['paid_amount']; ?>
                                        <tr>
                                            <td><?= $h($p['product_name']) ?> <span class="sa-sub">#<?= (int) $p['product_id'] ?></span></td>
                                            <td class="text-end"><?= number_format($p['total_qty']) ?></td>
                                            <td class="text-end"><?= number_format($p['order_count']) ?></td>
                                            <td class="text-end"><?= $rs($p['mrp_value']) ?></td>
                                            <td class="text-end text-danger"><?= (float) $p['discount_value'] > 0 ? '− ' . $rs($p['discount_value']) : '–' ?></td>
                                            <td class="text-end fw-semibold"><?= $rs($p['paid_amount']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><td>Total</td><td class="text-end"><?= number_format($sq) ?></td><td class="text-end"><?= number_format($totalOrders) ?></td><td class="text-end"><?= $rs($sm) ?></td><td class="text-end text-danger"><?= $sd > 0 ? '− ' . $rs($sd) : '–' ?></td><td class="text-end"><?= $rs($sp) ?></td></tr></tfoot>
                            </table>
                        </div>
                        <div class="sa-note">MRP value − discount = paid sales. “Orders” counts the paid orders that include the product; one order can include several products, so the total is the number of different paid orders.</div>
                    <?php endif; ?>
                </div>

                <div class="sa-pane" id="pFree" hidden>
                    <?php if (!$freeProducts): ?>
                        <div class="rm-empty py-4"><i class="bi bi-gift"></i><div>Nothing was given free for these filters.</div></div>
                    <?php else:
                        $fq = $fm = 0; ?>
                        <div class="table-responsive">
                            <table class="table sa-table">
                                <thead><tr><th>Product</th><th class="text-end">Qty given</th><th class="text-end">Orders</th><th class="text-end">Value at list price</th></tr></thead>
                                <tbody>
                                    <?php foreach ($freeProducts as $p): $fq += (int) $p['total_qty']; $fm += (float) $p['mrp_value']; ?>
                                        <tr><td><?= $h($p['product_name']) ?> <span class="sa-sub">#<?= (int) $p['product_id'] ?></span></td><td class="text-end"><?= number_format($p['total_qty']) ?></td><td class="text-end"><?= number_format($p['order_count']) ?></td><td class="text-end fw-semibold"><?= $rs($p['mrp_value']) ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><td>Total</td><td class="text-end"><?= number_format($fq) ?></td><td class="text-end"><?= number_format($free['orders']) ?></td><td class="text-end"><?= $rs($fm) ?></td></tr></tfoot>
                            </table>
                        </div>
                        <div class="sa-note">Items in orders with a total of ₹0, valued at their list price (MRP).</div>
                    <?php endif; ?>
                </div>

                <div class="sa-pane" id="pLines" hidden>
                    <div id="lineGrid"></div>
                    <div class="sa-note">Rows with a light yellow background are free orders (₹0). A product sold at two prices in the same order shows as two lines. The CSV has every line with order totals.</div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="../assets_new/js/rm-grid.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const monthlyData = <?= json_encode($monthly) ?>;
        const paymentData = <?= json_encode($payment) ?>;
        const productData = <?= json_encode(array_slice($paidProducts, 0, 15)) ?>;
        const LINES = <?= json_encode(array_map(fn($r) => $r + ['k' => $r['order_id'] . '-' . $r['product_id'] . '-' . $r['final_price'], 'free' => (float) $r['order_total'] == 0.0 || strtolower((string) $r['payment_mode']) === 'freebie'], $lines)) ?>;
        const inr = v => '₹' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
        const esc = RMGrid.esc || (s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])));

        // products filter: search as you type (search_products.php)
        $('#productFilter').select2({
            theme: 'bootstrap-5', width: '100%', placeholder: 'All products (type to search)', minimumInputLength: 1, closeOnSelect: false,
            ajax: { url: 'search_products.php', dataType: 'json', delay: 250, cache: true,
                data: p => ({ search: p.term, itemsPerPage: 50, page: 1 }),
                processResults: d => ({ results: (d.products || d.results || []).map(p => ({ id: p.id, text: p.name || p.text || ('Product #' + p.id) })) }) }
        });
        $('#productFilter').on('select2:select', () => $('#productFilter').next('.select2-container').find('.select2-search__field').val('').trigger('input'));

        // tabs
        let grid = null;
        document.getElementById('saTabs').addEventListener('click', e => {
            const b = e.target.closest('button'); if (!b) return;
            document.querySelectorAll('#saTabs button').forEach(x => x.classList.toggle('on', x === b));
            document.querySelectorAll('.sa-pane').forEach(p => p.hidden = p.id !== b.dataset.p);
            document.getElementById('lineTools').hidden = b.dataset.p !== 'pLines';
            if (b.dataset.p === 'pLines' && !grid) makeGrid();
        });
        function makeGrid() {
            grid = RMGrid({
                el: '#lineGrid', rows: LINES, key: 'k', search: '#lineSearch', pageSize: 25,
                text: r => [r.order_number, r.customer_name, r.product_name, r.payment_mode].join(' '),
                empty: 'No line items for these filters.',
                rowClass: r => r.free ? 'free' : '',
                columns: [
                    { label: 'Order', html: r => esc(r.order_number), sort: r => +r.order_id, cls: 'text-nowrap' },
                    { label: 'Date', html: r => esc(r.order_date.split('-').reverse().join('/')), sort: r => r.order_date, cls: 'text-nowrap' },
                    { label: 'Customer', html: r => esc(r.customer_name || '–'), sort: r => r.customer_name || '' },
                    { label: 'Product', html: r => esc(r.product_name) + (r.free ? '<span class="sa-tag">free</span>' : ''), sort: r => r.product_name },
                    { label: 'Qty', html: r => esc(r.quantity), sort: r => +r.quantity, cls: 'text-end' },
                    { label: 'MRP', html: r => inr(r.mrp), sort: r => +r.mrp, cls: 'text-end' },
                    { label: 'Discount', html: r => +r.discount_percent ? esc(+(+r.discount_percent).toFixed(2)) + '% <span class="text-danger">(− ' + inr(r.discount_amount) + ')</span>' : '–', sort: r => +r.discount_amount, cls: 'text-end text-nowrap' },
                    { label: 'Price each', html: r => inr(r.final_price), sort: r => +r.final_price, cls: 'text-end' },
                    { label: 'Line total', html: r => '<b>' + inr(r.line_total) + '</b>', sort: r => +r.line_total, cls: 'text-end' },
                    { label: 'Payment', html: r => esc((r.payment_mode || '').replace(/^./, c => c.toUpperCase())), sort: r => r.payment_mode || '' },
                ]
            });
        }

        // charts (muted colours to match the portal)
        Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        Chart.defaults.color = '#6b7280';
        const grid0 = { color: '#eef1f6' };
        new Chart(document.getElementById('monthlyChart'), {
            type: 'bar',
            data: { labels: monthlyData.map(d => d.month_label), datasets: [
                { label: 'Sales', data: monthlyData.map(d => +d.total_amount), backgroundColor: 'rgba(53,103,214,.55)', borderRadius: 6, yAxisID: 'y' },
                { label: 'Orders', data: monthlyData.map(d => +d.order_count), type: 'line', borderColor: '#9aa5b8', backgroundColor: '#9aa5b8', tension: .3, pointRadius: 3, yAxisID: 'y1' }] },
            options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
                plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => c.dataset.label === 'Sales' ? 'Sales: ' + inr(c.parsed.y) : 'Orders: ' + c.parsed.y } } },
                scales: { y: { beginAtZero: true, grid: grid0, ticks: { callback: v => inr(v) } }, y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false }, ticks: { precision: 0 } }, x: { grid: { display: false } } } }
        });
        new Chart(document.getElementById('paymentChart'), {
            type: 'doughnut',
            data: { labels: paymentData.map(d => d.payment_mode.replace(/^./, c => c.toUpperCase())), datasets: [{ data: paymentData.map(d => +d.total_amount),
                backgroundColor: paymentData.map(d => ({ cash: '#8cc7b0', online: '#8fa9e6' })[d.payment_mode] || '#c7b8ea'), borderWidth: 2, borderColor: '#fff' }] },
            options: { responsive: true, maintainAspectRatio: false, cutout: '62%', plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => {
                const t = c.dataset.data.reduce((a, b) => a + b, 0); return c.label + ': ' + inr(c.parsed) + (t ? ' (' + (c.parsed * 100 / t).toFixed(1) + '%)' : ''); } } } } }
        });
        new Chart(document.getElementById('productChart'), {
            type: 'bar',
            data: { labels: productData.map(d => d.product_name), datasets: [{ label: 'Paid sales', data: productData.map(d => +d.paid_amount), backgroundColor: 'rgba(53,103,214,.45)', borderRadius: 5 }] },
            options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => 'Paid: ' + inr(c.parsed.x) } } },
                scales: { x: { beginAtZero: true, grid: grid0, ticks: { callback: v => inr(v) } }, y: { grid: { display: false } } } }
        });
    </script>
</body>

</html>
