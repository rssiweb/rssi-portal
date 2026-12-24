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
 * eMart: associates sell items to beneficiaries.
 * Products come from search_products.php (source=emart), beneficiaries from search_beneficiaries.php,
 * and the order is saved by process_order.php (stock, fee payments, cash flow). The request sent to
 * process_order.php is the same as before this redesign.
 * Fixed-price items use the catalogue price. Dynamic-price items get a price (and discount) per unit at checkout.
 * The cart is kept in this browser tab (sessionStorage), so changing page or reloading does not empty it.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$startPage = isset($_GET['page']) ? max(1, (int)$_GET['page']) : (int)($_SESSION['emart_page'] ?? 1);
$startSearch = (string)($_GET['search'] ?? $_SESSION['emart_search'] ?? '');
$startPer = isset($_GET['itemsPerPage']) ? max(5, min(100, (int)$_GET['itemsPerPage'])) : (int)($_SESSION['emart_items_per_page'] ?? 12);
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
    <?php include 'includes/meta.php'; ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .em { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; --brand: #1a73e8; }
        .em-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); }
        /* top bar */
        .em-top { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: center; padding: 14px 16px; margin-bottom: 14px; }
        .em-search { position: relative; flex: 1 1 280px; }
        .em-search i.bi-search { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .em-search input { width: 100%; border: 1px solid #dde3ea; border-radius: 12px; padding: 10px 36px 10px 40px; font-size: 15px; background: var(--soft); }
        .em-search input:focus { outline: none; border-color: #8ab4f8; background: #fff; box-shadow: 0 0 0 3px #e8f0fe; }
        .em-search .x { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); border: 0; background: none; color: #9aa3af; font-size: 17px; display: none; }
        .em-search.has .x { display: block; }
        .em-top select { border: 1px solid #dde3ea; border-radius: 10px; padding: 7px 10px; font-size: 13.5px; background: #fff; }
        .em-found { font-size: 13px; color: var(--sub); margin-left: auto; }
        /* products */
        .em-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 14px; }
        .em-prod { display: flex; flex-direction: column; overflow: hidden; position: relative; transition: box-shadow .15s; }
        .em-prod:hover { box-shadow: 0 2px 4px rgba(15, 23, 42, .05), 0 12px 28px rgba(15, 23, 42, .09); }
        .em-prod.out { opacity: .62; }
        .em-prod.in-cart { box-shadow: 0 0 0 2px var(--brand), 0 6px 18px rgba(26, 115, 232, .12); }
        .em-img { aspect-ratio: 4 / 3; background: var(--soft); display: grid; place-items: center; overflow: hidden; }
        .em-img img { width: 100%; height: 100%; object-fit: cover; }
        .em-img .ph { font-size: 34px; color: #c3cfe2; }
        .em-tags { position: absolute; top: 8px; left: 8px; display: flex; gap: 4px; flex-wrap: wrap; }
        .em-tag { font-size: 10.5px; font-weight: 700; border-radius: 20px; padding: 2px 8px; background: rgba(255, 255, 255, .94); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .em-tag.dyn { color: #b06000; } .em-tag.cf { color: #6f42c1; } .em-tag.off { color: #b3261e; }
        .em-body { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 4px; flex: 1; }
        .em-name { font-weight: 600; color: var(--ink); font-size: 14.5px; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .em-desc { font-size: 12.5px; color: var(--sub); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .em-price { display: flex; align-items: baseline; gap: 6px; flex-wrap: wrap; margin-top: 2px; }
        .em-price b { font-size: 17px; color: var(--ink); }
        .em-price s { font-size: 12.5px; color: #9aa3af; }
        .em-price span { font-size: 12px; color: var(--sub); }
        .em-stock { font-size: 12px; font-weight: 600; }
        .em-stock.ok { color: #137333; } .em-stock.low { color: #b06000; } .em-stock.none { color: #b3261e; }
        .em-buy { margin-top: auto; padding-top: 8px; }
        .em-add { width: 100%; border: 0; border-radius: 10px; padding: 7px; font-weight: 600; font-size: 14px; background: #e8f0fe; color: #1967d2; }
        .em-add:hover { background: #d7e5fd; }
        .em-add:disabled { background: #f1f3f4; color: #9aa3af; }
        .em-step { display: flex; align-items: center; border-radius: 10px; background: var(--brand); color: #fff; overflow: hidden; }
        .em-step button { border: 0; background: none; color: inherit; width: 36px; height: 34px; font-size: 17px; flex: none; }
        .em-step button:hover { background: rgba(255, 255, 255, .15); }
        .em-step button:disabled { opacity: .4; }
        .em-step input { flex: 1; min-width: 0; border: 0; background: none; color: inherit; text-align: center; font-weight: 700; font-size: 15px; -moz-appearance: textfield; }
        .em-step input::-webkit-inner-spin-button { -webkit-appearance: none; }
        .em-step.sm { background: var(--soft); color: var(--ink); border-radius: 9px; width: 108px; }
        .em-step.sm button { width: 30px; height: 30px; font-size: 15px; }
        .em-step.sm button:hover { background: #e8ebf0; }
        .em-pages { display: flex; justify-content: center; gap: 6px; margin: 18px 0 6px; flex-wrap: wrap; }
        .em-pages button { border: 1px solid #dde3ea; background: #fff; border-radius: 10px; min-width: 38px; height: 38px; font-weight: 600; color: #374151; }
        .em-pages button.on { background: var(--ink); color: #fff; border-color: var(--ink); }
        .em-pages button:disabled { opacity: .4; }
        .em-skel { border-radius: 16px; background: linear-gradient(90deg, #f1f3f6 25%, #e8ebf0 37%, #f1f3f6 63%); background-size: 400% 100%; animation: emsk 1.3s ease infinite; height: 300px; }
        @keyframes emsk { 0% { background-position: 100% 50%; } 100% { background-position: 0 50%; } }
        .em-empty { grid-column: 1 / -1; text-align: center; color: var(--sub); padding: 40px 10px; }
        .em-empty i { font-size: 36px; color: #c3cfe2; display: block; margin-bottom: 6px; }
        /* cart */
        .em-cart { position: sticky; top: 76px; padding: 16px; display: flex; flex-direction: column; max-height: calc(100vh - 96px); }
        .em-cart h2 { font-size: 17px; font-weight: 600; margin: 0; display: flex; align-items: center; gap: 8px; }
        .em-cart h2 .n { font-size: 12px; background: var(--brand); color: #fff; border-radius: 10px; padding: 1px 8px; }
        .em-cart .clear { margin-left: auto; border: 0; background: none; color: var(--sub); font-size: 13px; }
        .em-cart .clear:hover { color: #b3261e; }
        .em-lines { overflow-y: auto; margin: 10px -4px 0; padding: 0 4px; flex: 1; min-height: 60px; }
        .em-line { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 10px; padding: 10px 0; border-top: 1px solid var(--line); align-items: center; }
        .em-line:first-child { border-top: 0; }
        .em-line .nm { font-weight: 600; font-size: 14px; color: var(--ink); line-height: 1.3; }
        .em-line .pr { font-size: 12.5px; color: var(--sub); }
        .em-line .pr .dyn { color: #b06000; font-weight: 600; }
        .em-line .tot { font-weight: 700; color: var(--ink); text-align: right; font-size: 14px; }
        .em-line .rm { border: 0; background: none; color: #9aa3af; font-size: 13px; padding: 0; }
        .em-line .rm:hover { color: #b3261e; }
        .em-cart-empty { text-align: center; color: var(--sub); padding: 26px 6px; font-size: 14px; }
        .em-cart-empty i { font-size: 32px; color: #c3cfe2; display: block; margin-bottom: 6px; }
        .em-sum { border-top: 1px solid var(--line); margin-top: 8px; padding-top: 12px; }
        .em-sum .row1 { display: flex; justify-content: space-between; align-items: baseline; }
        .em-sum .row1 b { font-size: 22px; color: var(--ink); }
        .em-note { font-size: 12.5px; color: #8a5a00; background: #fff4d6; border-radius: 9px; padding: 6px 10px; margin-top: 8px; }
        .em-go { width: 100%; border-radius: 12px; padding: 11px; font-weight: 600; margin-top: 12px; font-size: 15px; }
        .em-bar { display: none; }
        /* checkout */
        .em-modal .modal-content { border-radius: 18px; }
        .em-sec { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: #6b7280; margin: 18px 0 8px; display: flex; gap: 8px; align-items: center; }
        .em-sec b { width: 20px; height: 20px; border-radius: 50%; background: #e8f0fe; color: #1967d2; display: grid; place-items: center; font-size: 11px; }
        .em-sec:first-child { margin-top: 0; }
        .em-co-item { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 8px 12px; align-items: center; padding: 9px 0; border-top: 1px solid var(--line); font-size: 14px; }
        .em-co-item:first-child { border-top: 0; }
        .em-co-item .nm { font-weight: 600; color: var(--ink); }
        .em-co-item .sub { font-size: 12.5px; color: var(--sub); }
        .em-co-item .tot { font-weight: 700; min-width: 76px; text-align: right; }
        .em-co-item.dyn { background: #fffaf0; margin: 0 -10px; padding: 9px 10px; border-radius: 10px; border-top: 0; margin-top: 4px; }
        .em-unit { display: flex; gap: 6px; align-items: center; }
        .em-unit .input-group { width: 120px; }
        .em-unit .disc { width: 86px; }
        .em-unit .input-group-text { padding: 0 8px; font-size: 13px; }
        .em-unit input { font-size: 14px; }
        .em-co-total { display: flex; justify-content: space-between; align-items: baseline; border-top: 2px solid var(--line); margin-top: 6px; padding-top: 10px; }
        .em-co-total b { font-size: 20px; }
        .em-pay { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
        .em-pay label { border: 1px solid #dde3ea; border-radius: 12px; padding: 10px; text-align: center; cursor: pointer; font-weight: 600; font-size: 14px; }
        .em-pay label i { display: block; font-size: 20px; color: #6b7280; margin-bottom: 2px; }
        .em-pay input { display: none; }
        .em-pay label:has(input:checked) { border-color: var(--brand); background: #f3f7ff; box-shadow: 0 0 0 1px var(--brand) inset; color: #1967d2; }
        .em-pay label:has(input:checked) i { color: var(--brand); }
        .em-pay label:has(input:disabled) { opacity: .4; cursor: not-allowed; }
        .em-collect { border-radius: 12px; padding: 10px 14px; font-size: 14px; margin-top: 12px; display: flex; gap: 10px; align-items: center; background: #e6f4ea; color: #0d5323; }
        .em-collect.many { background: #fff4d6; color: #6b4500; }
        .em-collect i { font-size: 20px; }
        .em-err { white-space: pre-line; }
        .em-modal .select2-container--default .select2-selection--multiple { border: 1px solid #ced4da; border-radius: 10px; min-height: 42px; padding: 2px 4px; }
        .em-modal .select2-container--default.select2-container--focus .select2-selection--multiple { border-color: #8ab4f8; box-shadow: 0 0 0 3px #e8f0fe; }
        .em-modal .select2-container--default .select2-selection--multiple .select2-selection__choice { background: #e8f0fe; border: 0; border-radius: 8px; color: #174ea6; padding: 2px 8px; margin-top: 5px; }
        #submissionOverlay { position: fixed; inset: 0; background: rgba(255, 255, 255, .75); z-index: 2000; display: none; place-items: center; }
        #submissionOverlay.show { display: grid; }
        #submissionDialog { background: #fff; border-radius: 16px; padding: 22px 26px; text-align: center; box-shadow: 0 12px 34px rgba(0, 0, 0, .15); max-width: 320px; }
        .em-toast { position: fixed; left: 50%; bottom: 84px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 9px 16px; font-size: 14px; z-index: 2100; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 991px) {
            .em-cart { position: static; max-height: none; }
            .em-bar { display: flex; position: fixed; left: 12px; right: 12px; bottom: 12px; z-index: 1030; background: #1f2937; color: #fff; border-radius: 14px; padding: 10px 12px 10px 16px; align-items: center; gap: 10px; box-shadow: 0 10px 28px rgba(0, 0, 0, .25); }
            .em-bar.empty { display: none; }
            .em-bar .t { flex: 1; font-size: 14px; }
            .em-bar .t b { font-size: 17px; }
            .em-bar .btn { border-radius: 10px; font-weight: 600; }
            .em { padding-bottom: 76px; }
        }
        @media (max-width: 576px) {
            .em-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .em-body { padding: 8px 10px 10px; }
            .em-name { font-size: 13.5px; }
            .em-desc { display: none; }
            .em-pay { grid-template-columns: 1fr 1fr 1fr; }
            .em-co-item { grid-template-columns: minmax(0, 1fr) auto; }
            .em-co-item .em-unit { grid-column: 1 / -1; }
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

        <section class="section em">
            <div class="row g-3">
                <div class="col-lg-8">
                    <div class="em-card em-top">
                        <div class="em-search" id="emSearchBox">
                            <i class="bi bi-search"></i>
                            <input type="search" id="searchInput" placeholder="Search products" value="<?php echo $h($startSearch); ?>" autocomplete="off" aria-label="Search products">
                            <button type="button" class="x" id="clearSearch" aria-label="Clear search"><i class="bi bi-x-circle-fill"></i></button>
                        </div>
                        <select id="itemsPerPage" aria-label="Products per page">
                            <?php foreach ([12, 24, 48, 96] as $n): ?><option value="<?php echo $n; ?>"><?php echo $n; ?> per page</option><?php endforeach; ?>
                        </select>
                        <span class="em-found" id="emFound"></span>
                    </div>
                    <div class="em-grid" id="productList"></div>
                    <div class="em-pages" id="paginationContainer"></div>
                </div>

                <div class="col-lg-4" id="emCartCol">
                    <aside class="em-card em-cart" aria-label="Cart">
                        <h2><i class="bi bi-bag"></i> Cart <span class="n cart-count" style="display:none">0</span><button type="button" class="clear" id="emClear" hidden>Empty cart</button></h2>
                        <div class="em-lines" id="cartList"></div>
                        <div class="em-sum">
                            <div class="row1"><span>Total</span><b id="cartTotal">₹0</b></div>
                            <div class="em-note" id="emDynNote" hidden><i class="bi bi-pencil-square me-1"></i>Some items have no fixed price. You set their price at checkout.</div>
                            <button type="button" class="btn btn-success em-go" id="emCheckout" disabled><i class="bi bi-arrow-right-circle me-1"></i> Checkout</button>
                        </div>
                    </aside>
                </div>
            </div>

            <div class="em-bar empty" id="emBar">
                <div class="t"><span id="emBarCount">0 items</span> · <b id="emBarTotal">₹0</b></div>
                <button type="button" class="btn btn-light btn-sm" id="emBarCart">Cart</button>
                <button type="button" class="btn btn-success btn-sm" id="emBarGo">Checkout</button>
            </div>
        </section>
    </main>

    <!-- Checkout -->
    <div class="modal fade em-modal" id="orderConfirmationModal" tabindex="-1" aria-labelledby="orderConfirmationModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
            <form class="modal-content" id="orderForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="orderConfirmationModalLabel">Checkout</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="em-sec"><b>1</b> Items</div>
                    <div id="orderSummaryBody"></div>
                    <div class="em-co-total"><span>Order total</span><b id="orderTotal">₹0.00</b></div>

                    <div class="em-sec"><b>2</b> Who is it for?</div>
                    <select id="beneficiarySelect" name="beneficiaries" multiple="multiple" style="width:100%"></select>
                    <div class="form-text">Search by name, ID or phone. The same order is made for each person you add. New here? <a href="register_beneficiary.php" target="_blank" rel="noopener">Register a beneficiary</a></div>

                    <div class="em-sec"><b>3</b> Payment</div>
                    <div class="em-pay" role="radiogroup" aria-label="Payment">
                        <label><input type="radio" name="paymentMode" value="cash"><i class="bi bi-cash-coin"></i>Cash</label>
                        <label><input type="radio" name="paymentMode" value="online"><i class="bi bi-phone"></i>Online</label>
                        <label><input type="radio" name="paymentMode" value="freebie"><i class="bi bi-gift"></i>Free</label>
                    </div>
                    <div id="transactionIdContainer" class="mt-3" hidden>
                        <label class="form-label fw-semibold" for="transactionId">Transaction ID</label>
                        <input type="text" id="transactionId" class="form-control" placeholder="From the payment app or receipt" autocomplete="off">
                        <div class="form-text">One payment can cover all the people in this order. <a href="https://secure.paytmpayments.com/link/paymentForm/47760/LL_790393889" target="_blank" rel="noopener">Open the payment link</a></div>
                    </div>
                    <div class="em-collect" id="emCollect" hidden><i class="bi bi-wallet2"></i><span></span></div>

                    <div class="em-sec"><b>4</b> Remarks <span class="text-muted fw-normal text-lowercase" style="letter-spacing:0">(optional)</span></div>
                    <textarea id="remarks" class="form-control" rows="2" placeholder="Anything to note about this order"></textarea>
                    <div class="alert alert-danger em-err mt-3 mb-0" id="emErr" hidden></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Back to products</button>
                    <button type="submit" id="submitOrderBtn" class="btn btn-primary px-4"><i class="bi bi-check2-circle me-1"></i> Place order</button>
                </div>
            </form>
        </div>
    </div>

    <div id="submissionOverlay" aria-hidden="true">
        <div id="submissionDialog">
            <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading…</span></div>
            <p class="mt-2 mb-0" id="submissionMessage">Placing the order. Please do not close or reload this page.</p>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const ME = <?php echo json_encode([
                'associatenumber' => (string)($associatenumber ?? ''),
                'fullname' => (string)($fullname ?? ''),
                'doj' => (string)($doj ?? ''),
                'email' => (string)($email ?? ''),
            ]); ?>;
            const $id = (s) => document.getElementById(s);
            const esc = (v) => v === null || v === undefined ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
            const money = (n) => '₹' + (Math.round((+n || 0) * 100) / 100).toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
            const money2 = (n) => '₹' + (+n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const yes = (v) => v === true || v === 1 || v === '1' || v === 't' || v === 'true';
            const toast = (m) => { const t = document.createElement('div'); t.className = 'em-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 2200); };

            let page = <?php echo (int)$startPage; ?>, search = <?php echo json_encode($startSearch); ?>, per = <?php echo (int)$startPer; ?>;
            let totalPages = 1, products = [], loadSeq = 0;
            if (![12, 24, 48, 96].includes(per)) per = 12;
            $id('itemsPerPage').value = per;

            /* ---------------- cart: [{id, name, price, count, unitName, unitQty, stock, isFixedPrice, isCashflow, units:[{price, discount}]}] */
            let cart = [];
            try { cart = JSON.parse(sessionStorage.getItem('emartCart') || '[]') || []; } catch (e) { cart = []; }
            const save = () => { try { sessionStorage.setItem('emartCart', JSON.stringify(cart)); } catch (e) { } };
            const inCart = (id) => cart.find(i => i.id == id);
            const unitTotal = (u) => (parseFloat(u.price) || 0) * (1 - (parseFloat(u.discount) || 0) / 100);
            const lineTotal = (i) => i.isFixedPrice ? i.price * i.count : (i.units || []).reduce((s, u) => s + unitTotal(u), 0);
            const orderTotal = () => cart.reduce((s, i) => s + lineTotal(i), 0);

            function setCount(p, n) {
                const stock = parseInt(p.in_stock ?? p.stock) || 0;
                n = Math.max(0, Math.min(parseInt(n) || 0, stock));
                const idx = cart.findIndex(i => i.id == p.id);
                if (n === 0) { if (idx >= 0) cart.splice(idx, 1); }
                else {
                    const fixed = yes(p.is_fixed_price ?? p.isFixedPrice);
                    const old = idx >= 0 ? cart[idx] : null;
                    const price = parseFloat(p.price) || 0;
                    const units = fixed ? [] : Array.from({ length: n }, (_, k) => (old && old.units && old.units[k]) ? old.units[k] : { price, discount: 0 });
                    const item = {
                        id: parseInt(p.id), name: p.name, price, count: n, unitName: p.unit_name ?? p.unitName, unitQty: p.unit_quantity ?? p.unitQty,
                        stock, isFixedPrice: fixed, isCashflow: yes(p.is_cashflow ?? p.isCashflow), units
                    };
                    if (idx >= 0) cart[idx] = item; else cart.push(item);
                }
                save(); renderCart(); paintProduct(p.id);
            }

            /* ---------------- products */
            function load(pg, term) {
                page = Math.max(1, parseInt(pg) || 1); search = term;
                const my = ++loadSeq;
                $id('productList').innerHTML = Array.from({ length: Math.min(per, 8) }, () => '<div class="em-skel"></div>').join('');
                const u = new URLSearchParams(); if (page > 1) u.set('page', page); if (search) u.set('search', search); if (per !== 12) u.set('itemsPerPage', per);
                history.replaceState(null, '', u.toString() ? '?' + u : location.pathname);
                $id('emSearchBox').classList.toggle('has', !!search);
                return fetch(`search_products.php?page=${page}&search=${encodeURIComponent(search)}&itemsPerPage=${per}&source=emart`, { credentials: 'same-origin' })
                    .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
                    .then(d => {
                        if (my !== loadSeq) return;
                        products = d.products || []; totalPages = parseInt(d.totalPages) || 1;
                        // keep cart stock in step with the latest numbers
                        products.forEach(p => { const c = inCart(p.id); if (c) c.stock = parseInt(p.in_stock) || 0; });
                        const n = parseInt(d.totalItems);
                        $id('emFound').textContent = isNaN(n) ? '' : (search ? `${n} match${n === 1 ? '' : 'es'}` : `${n} product${n === 1 ? '' : 's'}`);
                        renderProducts(); renderPages();
                    })
                    .catch(() => { if (my === loadSeq) $id('productList').innerHTML = '<div class="em-empty"><i class="bi bi-wifi-off"></i>Could not load products. <a href="#" id="emRetry">Try again</a></div>'; });
            }
            function productHtml(p) {
                const stock = parseInt(p.in_stock) || 0, c = inCart(p.id), n = c ? c.count : 0;
                const fixed = yes(p.is_fixed_price), cf = yes(p.is_cashflow);
                const disc = parseFloat(p.discount_percentage) || 0, orig = parseFloat(p.original_price) || 0, price = parseFloat(p.price) || 0;
                const shown = disc > 0 ? orig * (1 - disc / 100) : price;
                const unit = `${p.unit_quantity && p.unit_quantity != 1 ? esc(p.unit_quantity) + ' ' : ''}${esc(p.unit_name || 'unit')}`;
                return `
                    <div class="em-img">${p.image ? `<img src="${esc(p.image)}" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-box-seam ph'}))">` : '<i class="bi bi-box-seam ph"></i>'}</div>
                    <div class="em-tags">${!fixed ? '<span class="em-tag dyn">Set price</span>' : ''}${cf ? '<span class="em-tag cf">Cash flow</span>' : ''}${disc > 0 ? `<span class="em-tag off">${disc}% off</span>` : ''}</div>
                    <div class="em-body">
                        <div class="em-name" title="${esc(p.name)}">${esc(p.name)}</div>
                        ${p.description ? `<div class="em-desc">${esc(p.description)}</div>` : ''}
                        <div class="em-price">${fixed ? `<b>${money(shown)}</b>${disc > 0 ? `<s>${money(orig)}</s>` : ''}` : `<b>${money(price)}</b>`}<span>per ${unit}</span></div>
                        <div class="em-stock ${stock <= 0 ? 'none' : stock <= 5 ? 'low' : 'ok'}">${stock <= 0 ? 'Out of stock' : stock <= 5 ? `Only ${stock} left` : `${stock} in stock`}</div>
                        <div class="em-buy">${stock <= 0 ? '<button type="button" class="em-add" disabled>Out of stock</button>'
                            : n ? `<div class="em-step"><button type="button" data-dec aria-label="One less"><i class="bi bi-dash"></i></button><input type="number" inputmode="numeric" value="${n}" min="0" max="${stock}" aria-label="Quantity"><button type="button" data-inc aria-label="One more" ${n >= stock ? 'disabled' : ''}><i class="bi bi-plus"></i></button></div>`
                            : '<button type="button" class="em-add" data-inc><i class="bi bi-plus-lg me-1"></i>Add</button>'}</div>
                    </div>`;
            }
            function renderProducts() {
                const box = $id('productList');
                if (!products.length) { box.innerHTML = `<div class="em-empty"><i class="bi bi-search"></i>${search ? `Nothing matches “${esc(search)}”.` : 'No products yet.'}</div>`; return; }
                box.innerHTML = products.map(p => `<article class="em-card em-prod ${(parseInt(p.in_stock) || 0) <= 0 ? 'out' : ''} ${inCart(p.id) ? 'in-cart' : ''}" data-id="${p.id}">${productHtml(p)}</article>`).join('');
            }
            function paintProduct(id) {
                const el = document.querySelector(`.em-prod[data-id="${id}"]`), p = products.find(x => x.id == id);
                if (!el || !p) return;
                const had = document.activeElement && el.contains(document.activeElement) && document.activeElement.tagName === 'INPUT';
                el.innerHTML = productHtml(p); el.classList.toggle('in-cart', !!inCart(id));
                if (had) { const i = el.querySelector('input'); if (i) { i.focus(); i.select(); } }
            }
            function renderPages() {
                const c = $id('paginationContainer');
                if (totalPages <= 1) { c.innerHTML = ''; return; }
                const nums = new Set([1, totalPages, page - 1, page, page + 1].filter(n => n >= 1 && n <= totalPages));
                let html = `<button type="button" data-page="${page - 1}" ${page <= 1 ? 'disabled' : ''} aria-label="Previous"><i class="bi bi-chevron-left"></i></button>`, last = 0;
                [...nums].sort((a, b) => a - b).forEach(n => { if (n - last > 1) html += '<button type="button" disabled>…</button>'; html += `<button type="button" data-page="${n}" class="${n === page ? 'on' : ''}">${n}</button>`; last = n; });
                c.innerHTML = html + `<button type="button" data-page="${page + 1}" ${page >= totalPages ? 'disabled' : ''} aria-label="Next"><i class="bi bi-chevron-right"></i></button>`;
            }
            $id('productList').addEventListener('click', (e) => {
                if (e.target.closest('#emRetry')) { e.preventDefault(); load(page, search); return; }
                const card = e.target.closest('.em-prod'); if (!card) return;
                const p = products.find(x => x.id == card.dataset.id); if (!p) return;
                const n = inCart(p.id)?.count || 0;
                if (e.target.closest('[data-inc]')) { if (n >= (parseInt(p.in_stock) || 0)) toast(`Only ${p.in_stock} in stock.`); else setCount(p, n + 1); }
                else if (e.target.closest('[data-dec]')) setCount(p, n - 1);
            });
            $id('productList').addEventListener('change', (e) => {
                if (e.target.tagName !== 'INPUT') return;
                const p = products.find(x => x.id == e.target.closest('.em-prod').dataset.id); if (!p) return;
                const v = parseInt(e.target.value) || 0, stock = parseInt(p.in_stock) || 0;
                if (v > stock) toast(`Only ${stock} in stock.`);
                setCount(p, v);
            });
            $id('paginationContainer').addEventListener('click', (e) => { const b = e.target.closest('[data-page]'); if (b && !b.disabled) { load(b.dataset.page, search); window.scrollTo({ top: 0, behavior: 'smooth' }); } });
            let typing; $id('searchInput').addEventListener('input', (e) => { clearTimeout(typing); typing = setTimeout(() => load(1, e.target.value.trim()), 300); });
            $id('searchInput').addEventListener('keydown', (e) => { if (e.key === 'Enter') { clearTimeout(typing); load(1, e.target.value.trim()); } });
            $id('clearSearch').addEventListener('click', () => { $id('searchInput').value = ''; load(1, ''); $id('searchInput').focus(); });
            $id('itemsPerPage').addEventListener('change', (e) => {
                per = parseInt(e.target.value);
                fetch('update_session.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'itemsPerPage=' + per }).catch(() => { });
                load(1, search);
            });

            /* ---------------- cart panel */
            function renderCart() {
                const list = $id('cartList'), count = cart.reduce((s, i) => s + i.count, 0);
                document.querySelectorAll('.cart-count').forEach(el => { el.textContent = count; el.style.display = count ? 'inline-block' : 'none'; });
                $id('emClear').hidden = !cart.length;
                if (!cart.length) list.innerHTML = '<div class="em-cart-empty"><i class="bi bi-bag"></i>Your cart is empty.<br>Add products to start an order.</div>';
                else list.innerHTML = cart.map(i => `
                    <div class="em-line" data-id="${i.id}">
                        <div><div class="nm">${esc(i.name)}</div>
                            <div class="pr">${i.isFixedPrice ? `${money(i.price)} each` : '<span class="dyn">Price set at checkout</span>'}${i.isCashflow ? ' · cash flow' : ''}</div></div>
                        <div class="tot">${i.isFixedPrice ? money(lineTotal(i)) : ''}</div>
                        <div class="em-step sm"><button type="button" data-dec aria-label="One less"><i class="bi bi-dash"></i></button><input type="number" value="${i.count}" min="0" max="${i.stock}" aria-label="Quantity"><button type="button" data-inc aria-label="One more" ${i.count >= i.stock ? 'disabled' : ''}><i class="bi bi-plus"></i></button></div>
                        <div class="text-end"><button type="button" class="rm" data-rm>Remove</button></div>
                    </div>`).join('');
                const hasDyn = cart.some(i => !i.isFixedPrice), fixedTotal = cart.filter(i => i.isFixedPrice).reduce((s, i) => s + lineTotal(i), 0);
                $id('cartTotal').textContent = money(fixedTotal) + (hasDyn ? ' +' : '');
                $id('emDynNote').hidden = !hasDyn;
                $id('emCheckout').disabled = !cart.length;
                $id('emBar').classList.toggle('empty', !cart.length);
                $id('emBarCount').textContent = count + ' item' + (count === 1 ? '' : 's');
                $id('emBarTotal').textContent = money(fixedTotal) + (hasDyn ? ' +' : '');
            }
            $id('cartList').addEventListener('click', (e) => {
                const line = e.target.closest('.em-line'); if (!line) return;
                const i = inCart(line.dataset.id); if (!i) return;
                if (e.target.closest('[data-rm]')) setCount(i, 0);
                else if (e.target.closest('[data-inc]')) { if (i.count >= i.stock) toast(`Only ${i.stock} in stock.`); else setCount(i, i.count + 1); }
                else if (e.target.closest('[data-dec]')) setCount(i, i.count - 1);
            });
            $id('cartList').addEventListener('change', (e) => { if (e.target.tagName !== 'INPUT') return; const i = inCart(e.target.closest('.em-line').dataset.id); if (i) setCount(i, e.target.value); });
            $id('emClear').addEventListener('click', () => { if (!confirm('Remove everything from the cart?')) return; const ids = cart.map(i => i.id); cart = []; save(); renderCart(); ids.forEach(paintProduct); });
            $id('emBarCart').addEventListener('click', () => $id('emCartCol').scrollIntoView({ behavior: 'smooth' }));

            /* ---------------- checkout */
            const modalEl = $id('orderConfirmationModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl, { backdrop: 'static', keyboard: false });
            const payMode = () => (document.querySelector('input[name=paymentMode]:checked') || {}).value || '';
            const people = () => $('#beneficiarySelect').val() || [];
            function openCheckout() {
                if (!cart.length) { toast('Your cart is empty.'); return; }
                document.querySelectorAll('input[name=paymentMode]').forEach(r => r.checked = false);
                $id('transactionId').value = ''; $id('remarks').value = ''; $id('emErr').hidden = true;
                $id('submitOrderBtn').disabled = false;
                renderCheckout(); modal.show();
            }
            $id('emCheckout').addEventListener('click', openCheckout);
            $id('emBarGo').addEventListener('click', openCheckout);
            function renderCheckout() {
                $id('orderSummaryBody').innerHTML = cart.map(i => i.isFixedPrice
                    ? `<div class="em-co-item"><div><div class="nm">${esc(i.name)}</div><div class="sub">${i.count} × ${money2(i.price)}${i.isCashflow ? ' · cash flow' : ''}</div></div><div></div><div class="tot">${money2(lineTotal(i))}</div></div>`
                    : (i.units || []).map((u, k) => `
                        <div class="em-co-item dyn" data-id="${i.id}" data-unit="${k}">
                            <div><div class="nm">${esc(i.name)}</div><div class="sub">Unit ${k + 1} of ${i.units.length}${i.isCashflow ? ' · cash flow' : ''} · set the price</div></div>
                            <div class="em-unit">
                                <div class="input-group input-group-sm"><span class="input-group-text">₹</span><input type="number" class="form-control" data-f="price" value="${u.price}" min="0" step="0.01" aria-label="Price for unit ${k + 1}"></div>
                                <div class="input-group input-group-sm disc"><input type="number" class="form-control" data-f="discount" value="${u.discount}" min="0" max="100" step="0.01" aria-label="Discount for unit ${k + 1}"><span class="input-group-text">%</span></div>
                                <button type="button" class="btn btn-sm btn-link text-danger p-0 ms-1" data-rmu title="Remove this unit" aria-label="Remove this unit"><i class="bi bi-x-lg"></i></button>
                            </div>
                            <div class="tot">${money2(unitTotal(u))}</div>
                        </div>`).join('')).join('');
                totals();
            }
            function totals() {
                const t = orderTotal();
                $id('orderTotal').textContent = money2(t);
                // nothing to pay -> free; something to pay -> cash or online
                const free = document.querySelector('input[name=paymentMode][value=freebie]');
                document.querySelectorAll('input[name=paymentMode]').forEach(r => { r.disabled = (t > 0) === (r.value === 'freebie'); if (r.disabled) r.checked = false; });
                if (t <= 0) free.checked = true;
                $id('transactionIdContainer').hidden = payMode() !== 'online';
                const n = people().length, mode = payMode(), box = $id('emCollect');
                if (!n || !mode) { box.hidden = true; return; }
                box.hidden = false; box.classList.toggle('many', n > 1);
                $('span', box).html(mode === 'freebie' ? `Nothing to collect. ${n > 1 ? `The items go to all ${n} people.` : ''}`
                    : `Collect <b>${money2(t * n)}</b> ${mode === 'cash' ? 'in cash' : 'online'}${n > 1 ? ` in total: ${money2(t)} × ${n} people.` : '.'}`);
            }
            $id('orderSummaryBody').addEventListener('input', (e) => {
                const row = e.target.closest('.em-co-item.dyn'); if (!row) return;
                const i = inCart(row.dataset.id), u = i && i.units[row.dataset.unit]; if (!u) return;
                let v = parseFloat(e.target.value); if (isNaN(v) || v < 0) v = 0;
                if (e.target.dataset.f === 'discount' && v > 100) { v = 100; e.target.value = 100; }
                u[e.target.dataset.f] = v; save();
                row.querySelector('.tot').textContent = money2(unitTotal(u)); totals();
            });
            $id('orderSummaryBody').addEventListener('click', (e) => {
                if (!e.target.closest('[data-rmu]')) return;
                const row = e.target.closest('.em-co-item.dyn'), i = inCart(row.dataset.id); if (!i) return;
                i.units.splice(+row.dataset.unit, 1); i.count = i.units.length;
                if (!i.count) cart.splice(cart.indexOf(i), 1);
                save(); renderCart(); paintProduct(i.id);
                if (!cart.length) { modal.hide(); return; }
                renderCheckout();
            });
            document.querySelectorAll('input[name=paymentMode]').forEach(r => r.addEventListener('change', () => { totals(); if (payMode() === 'online') setTimeout(() => $id('transactionId').focus(), 50); }));
            modalEl.addEventListener('shown.bs.modal', () => {
                const sel = $('#beneficiarySelect');
                if (sel.hasClass('select2-hidden-accessible')) sel.select2('destroy');
                sel.empty().select2({
                    dropdownParent: $('#orderConfirmationModal'), width: '100%', minimumInputLength: 2, closeOnSelect: true,
                    placeholder: 'Search by name, ID or phone',
                    ajax: { url: 'search_beneficiaries.php', dataType: 'json', delay: 250, data: (p) => ({ q: p.term }), processResults: (d) => ({ results: d.results || [] }) }
                }).on('change', totals);
                setTimeout(() => sel.select2('open'), 150);
            });
            modalEl.addEventListener('hidden.bs.modal', () => { const sel = $('#beneficiarySelect'); if (sel.hasClass('select2-hidden-accessible')) sel.select2('destroy'); });

            $id('orderForm').addEventListener('submit', (e) => {
                e.preventDefault();
                const err = (m) => { $id('emErr').textContent = m; $id('emErr').hidden = false; $id('emErr').scrollIntoView({ block: 'nearest' }); };
                const who = people(), mode = payMode(), txn = $id('transactionId').value.trim();
                if (!cart.length) { err('Your cart is empty.'); return; }
                if (!who.length) { err('Please add at least one person this order is for.'); $('#beneficiarySelect').select2('open'); return; }
                if (!mode) { err('Please choose how they are paying.'); return; }
                if (mode === 'online' && !txn) { err('Please enter the transaction ID of the online payment.'); $id('transactionId').focus(); return; }
                $id('emErr').hidden = true;

                // same request as before the redesign
                const lines = [];
                cart.forEach(i => {
                    if (i.isFixedPrice) lines.push({ productId: i.id, count: i.count, productPoints: i.price * i.count, customPrice: null, discount: 0, isFixedPrice: true, isCashflow: !!i.isCashflow });
                    else i.units.forEach((u, k) => {
                        const price = parseFloat(u.price) || 0, discount = parseFloat(u.discount) || 0;
                        lines.push({ productId: i.id, count: 1, productPoints: price * (1 - discount / 100), customPrice: price, discount, isFixedPrice: false, isCashflow: !!i.isCashflow, unitNumber: k + 1 });
                    });
                });
                const total = lines.reduce((s, l) => s + (parseFloat(l.productPoints) || 0), 0);
                const body = new URLSearchParams({
                    'form-type': 'orders', associatenumber: ME.associatenumber, fullname: ME.fullname, doj: ME.doj, email: ME.email,
                    totalPoints: total.toFixed(2), cart: JSON.stringify(lines), paymentMode: mode, transactionId: mode === 'online' ? txn : '',
                    remarks: $id('remarks').value.trim(), beneficiaries: JSON.stringify(who)
                });
                $id('submitOrderBtn').disabled = true; $id('submissionOverlay').classList.add('show');
                window.onbeforeunload = () => true;
                fetch('process_order.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
                    .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                    .then(d => {
                        window.onbeforeunload = null;
                        if (d.status === 'success') {
                            cart = []; save();
                            location.href = 'order_confirmation.php?id=' + encodeURIComponent(d.order_id);
                            return;
                        }
                        $id('submissionOverlay').classList.remove('show'); $id('submitOrderBtn').disabled = false;
                        err(d.message || 'The order could not be placed.');
                        load(page, search);   // refresh stock numbers
                    })
                    .catch(() => {
                        window.onbeforeunload = null;
                        $id('submissionOverlay').classList.remove('show'); $id('submitOrderBtn').disabled = false;
                        err('Could not reach the server. Check your connection and try again. The order was not placed if you do not see a confirmation.');
                    });
            });

            renderCart();
            load(page, search);
        })();
    </script>
</body>

</html>
