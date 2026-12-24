<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include_once(__DIR__ . "/../image_functions.php");
require_once __DIR__ . "/gems_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Gems Mart: associates spend their gems on products.
 * Products: `products` (managed in gems_mart_products.php). Orders: orders + order_items (status shown in my-orders.php).
 * Balance is shared with voucher / bank redemptions (gems_util.php), so gems can only be spent once.
 * Rules: balance of at least GEMS_MIN_TO_REDEEM, at least GEMS_MIN_SERVICE_YEARS since joining, order total within the balance.
 * Prices always come from the products table, never from the browser.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
$me = (string)($associatenumber ?? '');
if (empty($doj) && $me !== '') {   // normally set by validation(); read it if not
    $dr = pg_query_params($con, "SELECT doj FROM rssimyaccount_members WHERE associatenumber = $1", [$me]);
    $doj = $dr && pg_num_rows($dr) ? pg_fetch_result($dr, 0, 0) : null;
}
$joined = !empty($doj) ? strtotime($doj) : false;
$eligibleOn = $joined ? strtotime('+' . GEMS_MIN_SERVICE_YEARS . ' year', $joined) : false;
$serviceOk = $eligibleOn && $eligibleOn <= time();

/* ------------------------------------------------------------------ place an order */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    header('Content-Type: application/json');
    $out = function (array $d) { echo json_encode($d); exit; };
    $lines = json_decode((string)($_POST['cart'] ?? '[]'), true);
    $want = [];
    if (is_array($lines)) foreach ($lines as $l) {
        $id = (int)($l['id'] ?? 0); $n = (int)($l['count'] ?? 0);
        if ($id > 0 && $n > 0) $want[$id] = min(20, ($want[$id] ?? 0) + $n);
    }
    if (!$want) $out(['success' => false, 'message' => 'Your cart is empty.']);
    if (!$serviceOk) $out(['success' => false, 'message' => 'You can shop in Gems Mart from ' . ($eligibleOn ? date('j M Y', $eligibleOn) : 'one year after joining') . ', one year after you joined.']);

    $r = pg_query_params($con, "SELECT id, name, price, sold_out, is_active FROM products WHERE id = ANY($1::int[])", ['{' . implode(',', array_keys($want)) . '}']);
    $found = [];
    while ($r && ($p = pg_fetch_assoc($r))) $found[(int)$p['id']] = $p;
    $items = []; $total = 0; $problems = [];
    foreach ($want as $id => $n) {
        $p = $found[$id] ?? null;
        if (!$p || $p['is_active'] !== 't') { $problems[] = 'An item in your cart is no longer available.'; continue; }
        if ($p['sold_out'] === 't') { $problems[] = '“' . $p['name'] . '” is sold out.'; continue; }
        $pts = (int)$p['price'] * $n;
        $items[] = ['id' => $id, 'n' => $n, 'points' => $pts, 'name' => $p['name']];
        $total += $pts;
    }
    if ($problems) $out(['success' => false, 'message' => implode(' ', array_unique($problems)) . ' Please update your cart.', 'refresh' => true]);

    pg_query($con, "BEGIN");
    pg_query_params($con, "SELECT pg_advisory_xact_lock(hashtext($1))", ['gems:' . $me]);   // one order at a time per person
    $bal = gems_balance($con, $me)['balance'];
    $fail = function (string $m) use ($con, $out) { pg_query($con, "ROLLBACK"); $out(['success' => false, 'message' => $m]); };
    if ($bal < GEMS_MIN_TO_REDEEM) $fail('You need at least ' . number_format(GEMS_MIN_TO_REDEEM) . ' gems to shop. Your balance is ' . number_format($bal) . '.');
    if ($total > $bal) $fail('This order needs ' . number_format($total) . ' gems, but your balance is ' . number_format($bal) . '.');
    $o = pg_query_params($con, "INSERT INTO orders (total_points, order_by) VALUES ($1, $2) RETURNING id, order_date", [$total, $me]);
    if (!$o) $fail('Could not place the order. Please try again.');
    $orderId = pg_fetch_result($o, 0, 'id');
    $orderDate = pg_fetch_result($o, 0, 'order_date');
    foreach ($items as $it) {
        if (!pg_query_params($con, "INSERT INTO order_items (order_id, product_id, quantity, product_points) VALUES ($1, $2, $3, $4)", [$orderId, $it['id'], $it['n'], $it['points']]))
            $fail('Could not place the order. Please try again.');
    }
    pg_query($con, "COMMIT");
    if (!empty($email)) {
        @sendEmail("redeem_apply", ["fullname" => $fullname ?? '', "totalPoints" => $total, "orderId" => $orderId,
            "now" => date("d/m/Y g:i a", strtotime($orderDate ?: 'now'))], $email);
    }
    $out(['success' => true, 'order_id' => (int)$orderId, 'message' => 'Order #' . $orderId . ' placed for ' . number_format($total) . ' gems.']);
}

/* ------------------------------------------------------------------ page data */
$bal = gems_balance($con, $me);
$products = [];
$r = pg_query($con, "SELECT id, name, price, image_url, sold_out FROM products WHERE is_active = TRUE ORDER BY sold_out, price, name");
while ($r && ($p = pg_fetch_assoc($r))) {
    $products[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'price' => (int)$p['price'],
        'image' => $p['image_url'] ? (function_exists('processImageUrl') ? processImageUrl($p['image_url']) : $p['image_url']) : '',
        'soldOut' => $p['sold_out'] === 't'];
}
$canShop = $serviceOk && $bal['balance'] >= GEMS_MIN_TO_REDEEM;
$gap = max(0, GEMS_MIN_TO_REDEEM - $bal['balance']);
$fmtN = fn($n) => number_format((float)$n);
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .gm { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; --gem: #7c3aed; }
        .gm-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); }
        /* wallet */
        .gm-wallet { padding: 20px 22px; margin-bottom: 18px; display: grid; grid-template-columns: auto 1fr auto; gap: 14px 22px; align-items: center; background: linear-gradient(135deg, #f5f0ff 0%, #fff 55%); }
        .gm-gem { width: 62px; height: 62px; border-radius: 18px; background: var(--gem); color: #fff; display: grid; place-items: center; font-size: 30px; box-shadow: 0 8px 20px rgba(124, 58, 237, .28); }
        .gm-bal small { display: block; color: var(--sub); font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
        .gm-bal > b { font-size: 34px; color: var(--ink); line-height: 1.1; }
        .gm-bal > b span { font-size: 16px; color: var(--sub); font-weight: 600; margin-left: 4px; }
        .gm-break { display: flex; gap: 6px 16px; flex-wrap: wrap; font-size: 13px; color: var(--sub); margin-top: 4px; }
        .gm-break b { color: var(--ink); font-weight: 600; }
        .gm-links { display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }
        .gm-link { border: 1px solid #dde3ea; border-radius: 10px; padding: 7px 13px; font-size: 13.5px; font-weight: 600; color: #374151; background: #fff; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .gm-link:hover { border-color: #b9c3d0; color: #111; }
        .gm-status { grid-column: 1 / -1; border-radius: 12px; padding: 10px 14px; font-size: 14px; display: flex; gap: 10px; align-items: center; }
        .gm-status.ok { background: #e6f4ea; color: #0d5323; }
        .gm-status.no { background: #fff4d6; color: #6b4500; }
        .gm-status i { font-size: 19px; }
        .gm-meter { flex: 1; max-width: 260px; height: 8px; border-radius: 5px; background: rgba(0, 0, 0, .08); overflow: hidden; margin-left: auto; }
        .gm-meter i { display: block; height: 100%; background: #e8a400; border-radius: 5px; }
        /* products */
        .gm-bar { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .gm-bar h2 { font-size: 17px; font-weight: 600; margin: 0 auto 0 0; }
        .gm-seg { display: inline-flex; background: #eef1f5; border-radius: 10px; padding: 3px; }
        .gm-seg button { border: 0; background: none; border-radius: 8px; padding: 5px 12px; font-size: 13px; font-weight: 600; color: #4b5563; }
        .gm-seg button.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .gm-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 14px; }
        .gm-prod { overflow: hidden; display: flex; flex-direction: column; position: relative; transition: box-shadow .15s; }
        .gm-prod:hover { box-shadow: 0 2px 4px rgba(15, 23, 42, .05), 0 12px 28px rgba(15, 23, 42, .09); }
        .gm-prod.in { box-shadow: 0 0 0 2px var(--gem), 0 6px 18px rgba(124, 58, 237, .14); }
        .gm-prod.sold { opacity: .6; }
        .gm-img { aspect-ratio: 1 / 1; background: var(--soft); display: grid; place-items: center; overflow: hidden; }
        .gm-img img { width: 100%; height: 100%; object-fit: cover; }
        .gm-img .ph { font-size: 38px; color: #cdbdf5; }
        .gm-flag { position: absolute; top: 8px; left: 8px; font-size: 11px; font-weight: 700; border-radius: 20px; padding: 2px 9px; background: rgba(255, 255, 255, .95); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .gm-flag.sold { color: #b3261e; } .gm-flag.reach { color: #8a5a00; }
        .gm-body { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 6px; flex: 1; }
        .gm-name { font-weight: 600; color: var(--ink); font-size: 14.5px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .gm-price { font-weight: 700; color: var(--gem); font-size: 16px; display: flex; align-items: center; gap: 5px; }
        .gm-buy { margin-top: auto; }
        .gm-add { width: 100%; border: 0; border-radius: 10px; padding: 7px; font-weight: 600; font-size: 14px; background: #f1ebff; color: #5b21b6; }
        .gm-add:hover { background: #e6dbff; }
        .gm-add:disabled { background: #f1f3f4; color: #9aa3af; }
        .gm-step { display: flex; align-items: center; border-radius: 10px; background: var(--gem); color: #fff; overflow: hidden; }
        .gm-step button { border: 0; background: none; color: inherit; width: 36px; height: 34px; font-size: 17px; }
        .gm-step button:hover { background: rgba(255, 255, 255, .15); }
        .gm-step span { flex: 1; text-align: center; font-weight: 700; }
        .gm-empty { grid-column: 1 / -1; text-align: center; color: var(--sub); padding: 40px 10px; }
        .gm-empty i { font-size: 36px; color: #cdbdf5; display: block; margin-bottom: 6px; }
        /* cart */
        .gm-cart { position: sticky; top: 76px; padding: 16px; }
        .gm-cart h2 { font-size: 17px; font-weight: 600; margin: 0 0 6px; }
        .gm-line { display: flex; gap: 10px; align-items: center; padding: 9px 0; border-top: 1px solid var(--line); font-size: 14px; }
        .gm-line:first-of-type { border-top: 0; }
        .gm-line .nm { flex: 1; min-width: 0; }
        .gm-line .nm b { display: block; font-weight: 600; color: var(--ink); }
        .gm-line .nm span { font-size: 12.5px; color: var(--sub); }
        .gm-line .pts { font-weight: 700; white-space: nowrap; }
        .gm-mini { display: flex; align-items: center; background: var(--soft); border-radius: 8px; }
        .gm-mini button { border: 0; background: none; width: 26px; height: 26px; }
        .gm-mini span { min-width: 18px; text-align: center; font-weight: 700; font-size: 13px; }
        .gm-sum { border-top: 1px solid var(--line); margin-top: 6px; padding-top: 10px; font-size: 14px; }
        .gm-sum div { display: flex; justify-content: space-between; padding: 2px 0; color: var(--sub); }
        .gm-sum div b { color: var(--ink); }
        .gm-sum .tot b { font-size: 19px; color: var(--gem); }
        .gm-sum .left.bad b { color: #b3261e; }
        .gm-go { width: 100%; border-radius: 12px; padding: 11px; font-weight: 600; margin-top: 12px; background: var(--gem); border-color: var(--gem); }
        .gm-go:hover { background: #6d28d9; border-color: #6d28d9; }
        .gm-why { font-size: 13px; color: #8a5a00; margin-top: 8px; text-align: center; }
        .gm-cart-empty { color: var(--sub); text-align: center; padding: 18px 4px; font-size: 14px; }
        .gm-cart-empty i { font-size: 30px; color: #cdbdf5; display: block; margin-bottom: 4px; }
        .gm-mbar { display: none; }
        @media (max-width: 991px) {
            .gm-cart { position: static; }
            .gm-mbar { display: flex; position: fixed; left: 12px; right: 12px; bottom: 12px; z-index: 1030; background: #1f2937; color: #fff; border-radius: 14px; padding: 10px 12px 10px 16px; gap: 10px; align-items: center; box-shadow: 0 10px 28px rgba(0, 0, 0, .25); }
            .gm-mbar.off { display: none; }
            .gm-mbar .t { flex: 1; font-size: 14px; }
            .gm { padding-bottom: 76px; }
        }
        @media (max-width: 576px) {
            .gm-wallet { grid-template-columns: auto 1fr; padding: 16px; }
            .gm-links { grid-column: 1 / -1; justify-content: flex-start; }
            .gm-bal > b { font-size: 28px; }
            .gm-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .gm-meter { display: none; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section gm">
            <div class="gm-card gm-wallet">
                <div class="gm-gem"><i class="bi bi-gem"></i></div>
                <div class="gm-bal">
                    <small>Your gems</small>
                    <b id="gmBal"><?php echo $fmtN($bal['balance']); ?><span>gems</span></b>
                    <div class="gm-break"><span>Earned <b><?php echo $fmtN($bal['earned']); ?></b></span><span>Spent in Mart <b><?php echo $fmtN($bal['mart']); ?></b></span><span>Vouchers and bank <b><?php echo $fmtN($bal['voucher']); ?></b></span></div>
                </div>
                <div class="gm-links">
                    <a class="gm-link" href="my-orders.php"><i class="bi bi-box-seam"></i> My orders</a>
                    <!-- <a class="gm-link" href="redeem_gems.php"><i class="bi bi-ticket-perforated"></i> Voucher or bank</a> -->
                    <?php if ($isAdmin): ?><a class="gm-link" href="gems_mart_products.php"><i class="bi bi-gear"></i> Manage products</a><?php endif; ?>
                </div>
                <?php if ($canShop): ?>
                    <div class="gm-status ok"><i class="bi bi-check-circle-fill"></i><span>You can shop. Pick what you like; your order is reviewed and delivered by HR.</span></div>
                <?php elseif (!$serviceOk): ?>
                    <div class="gm-status no"><i class="bi bi-calendar-event"></i><span>You can shop from <b><?php echo $eligibleOn ? date('j M Y', $eligibleOn) : 'one year after joining'; ?></b>, one year after you joined. Your gems stay safe until then.</span></div>
                <?php else: ?>
                    <div class="gm-status no"><i class="bi bi-hourglass-split"></i><span>You need <b><?php echo $fmtN($gap); ?> more gems</b> to start shopping (minimum <?php echo $fmtN(GEMS_MIN_TO_REDEEM); ?>).</span>
                        <div class="gm-meter" title="<?php echo $fmtN($bal['balance']) . ' of ' . $fmtN(GEMS_MIN_TO_REDEEM); ?>"><i style="width:<?php echo max(2, min(100, $bal['balance'] / GEMS_MIN_TO_REDEEM * 100)); ?>%"></i></div></div>
                <?php endif; ?>
            </div>

            <div class="row g-3">
                <div class="col-lg-8">
                    <div class="gm-bar">
                        <h2>Products</h2>
                        <div class="gm-seg" id="gmShow" role="group" aria-label="Show">
                            <button type="button" class="on" data-show="all">All</button>
                            <button type="button" data-show="fits">Within my gems</button>
                        </div>
                        <select class="form-select form-select-sm w-auto" id="gmSort" aria-label="Sort">
                            <option value="low">Fewest gems first</option>
                            <option value="high">Most gems first</option>
                            <option value="az">Name A–Z</option>
                        </select>
                    </div>
                    <div class="gm-grid" id="gmGrid"></div>
                </div>
                <div class="col-lg-4" id="gmCartCol">
                    <aside class="gm-card gm-cart" aria-label="Cart">
                        <h2><i class="bi bi-bag-heart me-1"></i> Your cart</h2>
                        <div id="gmLines"></div>
                        <div class="gm-sum" id="gmSum" hidden>
                            <div class="tot"><span>Total</span><b id="gmTotal">0</b></div>
                            <div class="left" id="gmLeftRow"><span>Left after this order</span><b id="gmLeft">0</b></div>
                        </div>
                        <button type="button" class="btn btn-primary gm-go" id="gmOrder" disabled><i class="bi bi-gem me-1"></i> Place order</button>
                        <div class="gm-why" id="gmWhy"></div>
                    </aside>
                </div>
            </div>
            <div class="gm-mbar off" id="gmMbar"><div class="t" id="gmMtext"></div><button type="button" class="btn btn-light btn-sm" id="gmMcart">Cart</button></div>
        </section>
    </main>

    <!-- confirm -->
    <div class="modal fade" id="gmConfirm" tabindex="-1" aria-labelledby="gmConfirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius:16px">
                <div class="modal-header"><h5 class="modal-title" id="gmConfirmTitle">Place this order?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><div id="gmConfirmBody"></div><div class="alert alert-danger py-2 mt-3 mb-0" id="gmErr" hidden></div></div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Not yet</button><button type="button" class="btn btn-primary gm-go m-0 w-auto px-4" id="gmYes">Yes, place order</button></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const PRODUCTS = <?php echo json_encode($products); ?>;
            const BAL = <?php echo json_encode((float)$bal['balance']); ?>, CAN = <?php echo json_encode($canShop); ?>;
            const WHY = <?php echo json_encode($canShop ? '' : (!$serviceOk ? 'You can order from ' . ($eligibleOn ? date('j M Y', $eligibleOn) : 'one year after joining') . '.' : 'You need ' . $fmtN($gap) . ' more gems to order.')); ?>;
            const $id = (s) => document.getElementById(s);
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const n = (x) => Math.round(x).toLocaleString('en-IN');
            let cart = {}; try { cart = JSON.parse(sessionStorage.getItem('gmCart') || '{}') || {}; } catch (e) { }
            Object.keys(cart).forEach(id => { const p = PRODUCTS.find(x => x.id == id); if (!p || p.soldOut) delete cart[id]; });
            const save = () => { try { sessionStorage.setItem('gmCart', JSON.stringify(cart)); } catch (e) { } };
            const total = () => Object.entries(cart).reduce((s, [id, c]) => s + (PRODUCTS.find(p => p.id == id)?.price || 0) * c, 0);
            let show = 'all', sort = 'low';

            function card(p) {
                const c = cart[p.id] || 0, left = BAL - total(), reach = !p.soldOut && p.price > BAL;
                return `<article class="gm-card gm-prod ${p.soldOut ? 'sold' : ''} ${c ? 'in' : ''}" data-id="${p.id}">
                    <div class="gm-img">${p.image ? `<img src="${esc(p.image)}" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-gift ph'}))">` : '<i class="bi bi-gift ph"></i>'}</div>
                    ${p.soldOut ? '<span class="gm-flag sold">Sold out</span>' : reach ? `<span class="gm-flag reach">${n(p.price - BAL)} more gems</span>` : ''}
                    <div class="gm-body"><div class="gm-name" title="${esc(p.name)}">${esc(p.name)}</div>
                        <div class="gm-price"><i class="bi bi-gem"></i> ${n(p.price)}</div>
                        <div class="gm-buy">${p.soldOut ? '<button type="button" class="gm-add" disabled>Sold out</button>'
                            : c ? `<div class="gm-step"><button type="button" data-dec aria-label="One less"><i class="bi bi-dash"></i></button><span>${c}</span><button type="button" data-inc aria-label="One more" ${p.price > left ? 'disabled' : ''}><i class="bi bi-plus"></i></button></div>`
                            : `<button type="button" class="gm-add" data-inc ${p.price > left ? 'disabled title="Not enough gems left"' : ''}><i class="bi bi-plus-lg me-1"></i>Add</button>`}</div></div></article>`;
            }
            function render() {
                let list = PRODUCTS.filter(p => show === 'all' || (!p.soldOut && p.price <= BAL));
                list = list.slice().sort((a, b) => (a.soldOut - b.soldOut) || (sort === 'az' ? a.name.localeCompare(b.name) : sort === 'high' ? b.price - a.price : a.price - b.price));
                $id('gmGrid').innerHTML = list.length ? list.map(card).join('') : `<div class="gm-empty"><i class="bi bi-gift"></i>${PRODUCTS.length ? 'Nothing within your gems yet. Keep collecting!' : 'No products yet. Check back soon.'}</div>`;
                const ids = Object.keys(cart), t = total(), left = BAL - t;
                $id('gmLines').innerHTML = ids.length ? ids.map(id => { const p = PRODUCTS.find(x => x.id == id); return `
                    <div class="gm-line" data-id="${id}"><div class="nm"><b>${esc(p.name)}</b><span>${n(p.price)} gems each</span></div>
                        <div class="gm-mini"><button type="button" data-dec aria-label="One less">−</button><span>${cart[id]}</span><button type="button" data-inc aria-label="One more" ${p.price > left ? 'disabled' : ''}>+</button></div>
                        <div class="pts">${n(p.price * cart[id])}</div></div>`; }).join('') : '<div class="gm-cart-empty"><i class="bi bi-bag"></i>Add something you like.</div>';
                $id('gmSum').hidden = !ids.length;
                $id('gmTotal').textContent = n(t) + ' gems';
                $id('gmLeft').textContent = n(left) + ' gems';
                $id('gmLeftRow').classList.toggle('bad', left < 0);
                $id('gmOrder').disabled = !ids.length || !CAN || left < 0;
                $id('gmWhy').textContent = ids.length && !CAN ? WHY : (left < 0 ? 'This is more than your gems.' : '');
                const count = Object.values(cart).reduce((s, c) => s + c, 0);
                $id('gmMbar').classList.toggle('off', !count);
                $id('gmMtext').innerHTML = `${count} item${count === 1 ? '' : 's'} · <b>${n(t)} gems</b>`;
            }
            function change(id, d) {
                const p = PRODUCTS.find(x => x.id == id); if (!p || p.soldOut) return;
                const c = (cart[id] || 0) + d;
                if (d > 0 && total() + p.price > BAL) return;
                if (c <= 0) delete cart[id]; else cart[id] = Math.min(20, c);
                save(); render();
            }
            document.addEventListener('click', (e) => {
                const host = e.target.closest('[data-id]'); if (!host) return;
                if (e.target.closest('[data-inc]')) change(host.dataset.id, 1);
                else if (e.target.closest('[data-dec]')) change(host.dataset.id, -1);
            });
            $id('gmShow').addEventListener('click', (e) => { const b = e.target.closest('[data-show]'); if (!b) return; show = b.dataset.show; document.querySelectorAll('#gmShow button').forEach(x => x.classList.toggle('on', x === b)); render(); });
            $id('gmSort').addEventListener('change', (e) => { sort = e.target.value; render(); });
            $id('gmMcart').addEventListener('click', () => $id('gmCartCol').scrollIntoView({ behavior: 'smooth' }));

            const confirmM = new bootstrap.Modal('#gmConfirm');
            $id('gmOrder').addEventListener('click', () => {
                const t = total();
                $id('gmConfirmBody').innerHTML = `<ul class="list-unstyled mb-2">${Object.keys(cart).map(id => { const p = PRODUCTS.find(x => x.id == id); return `<li class="d-flex justify-content-between py-1"><span>${esc(p.name)} × ${cart[id]}</span><b>${n(p.price * cart[id])}</b></li>`; }).join('')}</ul>
                    <div class="d-flex justify-content-between border-top pt-2"><span>Total</span><b style="color:#7c3aed">${n(t)} gems</b></div>
                    <div class="d-flex justify-content-between text-muted" style="font-size:14px"><span>Left after this order</span><span>${n(BAL - t)} gems</span></div>
                    <p class="text-muted mt-3 mb-0" style="font-size:13.5px">The gems are taken from your balance now. If HR cannot deliver an item, it is refunded.</p>`;
                $id('gmErr').hidden = true; $id('gmYes').disabled = false; $id('gmYes').textContent = 'Yes, place order';
                confirmM.show();
            });
            $id('gmYes').addEventListener('click', async () => {
                $id('gmYes').disabled = true; $id('gmYes').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Placing…';
                const fd = new FormData(); fd.append('cart', JSON.stringify(Object.entries(cart).map(([id, count]) => ({ id: +id, count }))));
                try {
                    const r = await fetch('gems-mart.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } });
                    const d = await r.json();
                    if (d.success) { cart = {}; save(); location.href = 'my-orders.php'; return; }
                    $id('gmErr').textContent = d.message; $id('gmErr').hidden = false;
                    if (d.refresh) setTimeout(() => location.reload(), 2500);
                } catch (e) { $id('gmErr').textContent = 'Could not reach the server. Please try again.'; $id('gmErr').hidden = false; }
                $id('gmYes').disabled = false; $id('gmYes').textContent = 'Try again';
            });
            render();
        })();
    </script>
</body>

</html>
