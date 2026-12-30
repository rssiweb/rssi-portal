<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

ob_start();

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"]        = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Cash flow: money coming in (earnings) and going out (expenses).
 * Uses the existing helpers, unchanged:
 *   get_balance.php       current balance
 *   get_transactions.php  history (filters, pages)
 *   get_summary.php       totals and categories for a date range (max 90 days)
 *   add_transaction.php   saves rows[i][type|amount|category_name|transaction_date|notes|receipt]
 *   export_csv.php        CSV download for a date range (max 90 days)
 * Expenses cannot take the balance below zero (checked in add_transaction.php).
 */
$aid = $_SESSION['aid'] ?? ($associatenumber ?? 'unknown');

// -------- Categories --------
$catRes = pg_query($con, "SELECT id, name, type FROM cashflow_categories
                          WHERE is_active = TRUE ORDER BY type, name");
$categories = pg_fetch_all($catRes) ?: [];

// -------- Balance (first paint) --------
$balRes = pg_query($con, "
    SELECT
        COALESCE(SUM(CASE WHEN type = 'earning' THEN amount ELSE 0 END), 0)  AS total_earnings,
        COALESCE(SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END), 0)  AS total_expenses,
        COALESCE(SUM(CASE WHEN type = 'earning' THEN amount ELSE -amount END), 0) AS current_balance
    FROM cashflow_transactions
");
$balance = pg_fetch_assoc($balRes) ?: ['total_earnings' => 0, 'total_expenses' => 0, 'current_balance' => 0];

// -------- Flash messages (kept for older links) --------
$flashSuccess = $_SESSION['cashflow_flash_success'] ?? null;
unset($_SESSION['cashflow_flash_success']);
$flashError = $_SESSION['cashflow_flash_error'] ?? null;
unset($_SESSION['cashflow_flash_error']);
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$inr = fn($n) => '₹' . number_format((float)$n, 2);
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .cf { --line: var(--rm-line); --sub: var(--rm-sub); --soft: var(--rm-soft); --ink: var(--rm-ink); --in: #18794e; --in-bg: #e9f5ee; --out: #b3261e; --out-bg: #fdeeec; --in-bar: #5bb98a; --out-bar: #ec8a80; }
        .cf-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px 18px; margin-bottom: 16px; }
        .cf-card h2 { font-size: 1rem; font-weight: 700; color: var(--ink); margin: 0; }
        .cf-card h2 i { color: var(--rm-brand); }
        .cf-sub { color: var(--sub); font-size: 13px; }
        /* top */
        .cf-top { display: grid; grid-template-columns: 1.25fr 1fr 1fr 1fr; gap: 12px; margin-bottom: 16px; }
        .cf-bal { background: var(--rm-brand-soft); border: 1px solid #cfdcf8; color: var(--ink); border-radius: var(--rm-radius); padding: 14px 18px; position: relative; }
        .cf-bal small { color: var(--sub); font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; }
        .cf-bal small i { color: var(--rm-brand); }
        .cf-bal b { display: block; font-size: 1.75rem; line-height: 1.2; margin: 2px 0 4px; color: #1d4ab0; }
        .cf-bal b.neg { color: var(--out); }
        .cf-bal.busy::after { content: ''; position: absolute; top: 16px; right: 16px; width: 15px; height: 15px; border: 2px solid #cfdcf8; border-top-color: var(--rm-brand); border-radius: 50%; animation: cfspin .8s linear infinite; }
        @keyframes cfspin { to { transform: rotate(360deg); } }
        .cf-bal .all { font-size: .78rem; color: var(--sub); display: flex; gap: 12px; flex-wrap: wrap; }
        .cf-stat { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px 16px; }
        .cf-stat small { color: var(--sub); font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; display: flex; align-items: center; gap: 6px; }
        .cf-stat small i { width: 22px; height: 22px; border-radius: 7px; display: grid; place-items: center; font-size: 12px; }
        .cf-stat b { display: block; font-size: 1.4rem; color: var(--ink); margin-top: 4px; }
        .cf-load { display: inline-block; height: 1em; width: 7.5em; max-width: 100%; vertical-align: -2px; border-radius: 8px; background: linear-gradient(90deg, #eef1f5 25%, #e2e6ec 37%, #eef1f5 63%); background-size: 400% 100%; animation: cfsk 1.3s ease infinite; }
                .cf-sum.loading { display: block; }
        .cf-sum.loading .cf-load { display: block; height: 12px; width: 100%; margin: 10px 0; }
        .cf-sum.loading .cf-load:nth-child(odd) { width: 70%; }
        .cf-stat .in { background: var(--in-bg); color: var(--in); } .cf-stat .out { background: var(--out-bg); color: var(--out); } .cf-stat .net { background: var(--rm-brand-soft); color: var(--rm-brand); }
        /* entry */
        .cf-entry-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
        .cf-entry-head .bal { margin-left: auto; font-size: 13px; color: var(--sub); }
        .cf-entry-head .bal b { color: var(--ink); }
        .cf-row { display: grid; grid-template-columns: 150px 140px 1fr 150px 1.2fr 150px 34px; gap: 8px; align-items: start; padding: 10px; border-radius: 12px; background: var(--soft); border: 1px solid #eef1f5; margin-bottom: 8px; }
        .cf-row label.l { display: none; font-size: 12px; color: var(--sub); font-weight: 600; margin-bottom: 2px; }
        .cf-type { display: grid; grid-template-columns: 1fr 1fr; background: #fff; border: 1px solid var(--rm-line); border-radius: 9px; overflow: hidden; height: 34px; padding: 2px; gap: 2px; }
        .cf-type label { display: grid; place-items: center; font-size: 13px; font-weight: 600; cursor: pointer; color: #6b7280; margin: 0; border-radius: 7px; transition: background .15s, color .15s; }
        .cf-type input { display: none; }
        .cf-type label:has(input[value=earning]:checked) { background: var(--in-bg); color: var(--in); }
        .cf-type label:has(input[value=expense]:checked) { background: var(--out-bg); color: var(--out); }
        .cf-row .form-control, .cf-row .form-select { height: 34px; font-size: 14px; border-radius: 9px; border-color: var(--rm-line); }
        .cf-amt { position: relative; }
        .cf-amt span { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--sub); font-size: 14px; }
        .cf-amt input { padding-left: 22px; font-weight: 600; }
        .cf-file { position: relative; }
        .cf-file label.btn { width: 100%; height: 34px; border-radius: 9px; border: 1px dashed #c3cdd9; background: #fff; font-size: 13px; color: #4b5563; display: flex; align-items: center; justify-content: center; gap: 6px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; padding: 0 8px; }
        .cf-file label.btn.has { border-style: solid; border-color: #cfdcf8; color: var(--rm-brand); background: var(--rm-brand-soft); }
        .cf-file input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .cf-rm { border: 0; background: none; color: #9aa3af; width: 34px; height: 34px; border-radius: 10px; }
        .cf-rm:hover:not(:disabled) { color: var(--out); background: #fff; }
        .cf-rm:disabled { opacity: .3; }
        .cf-row.bad { box-shadow: 0 0 0 2px #f3b4ae inset; background: #fffafa; }
        .cf-entry-foot { display: flex; align-items: center; gap: 10px 16px; flex-wrap: wrap; margin-top: 10px; }
        .cf-entry-foot .tot { font-size: 14px; color: var(--sub); flex: 1; }
        .cf-entry-foot .tot b.in { color: var(--in); } .cf-entry-foot .tot b.out { color: var(--out); }
        .cf-entry-foot .btn { border-radius: 9px; font-weight: 600; white-space: nowrap; }
        .cf-warn { border-radius: 10px; padding: 9px 12px; font-size: 13.5px; margin-top: 10px; display: none; }
        .cf-warn.on { display: block; }
        .cf-warn.bad { background: var(--out-bg); color: var(--rm-bad); }
        .cf-warn.ok { background: var(--in-bg); color: var(--rm-ok); }
        /* history */
        .cf-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 12px 0; }
        .cf-chip { border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 4px 12px; font-size: 13px; font-weight: 500; color: #374151; }
        .cf-chip:hover { border-color: #cfdcf8; background: #f8faff; }
        .cf-chip.on { background: var(--rm-brand-soft); border-color: #cfdcf8; color: #1d4ab0; font-weight: 600; }
        .cf-seg { display: inline-flex; background: #f1f4f8; border-radius: 9px; padding: 3px; }
        .cf-seg button { border: 0; background: none; border-radius: 8px; padding: 4px 11px; font-size: 13px; font-weight: 600; color: #4b5563; }
        .cf-seg button.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .cf-seg button.on[data-type=earning] { color: var(--in); } .cf-seg button.on[data-type=expense] { color: var(--out); }
        .cf-filters .form-select, .cf-filters .form-control { width: auto; height: 34px; font-size: 13.5px; border-radius: 9px; border-color: var(--rm-line); }
        .cf-find { position: relative; flex: 1 1 220px; }
        .cf-find i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .cf-find input { width: 100% !important; padding-left: 32px; }
        .cf-custom { display: none; gap: 6px; align-items: center; font-size: 13px; color: var(--sub); }
        .cf-custom.on { display: inline-flex; }
        .cf-range { font-size: 13px; color: var(--sub); }
        .cf-range.err { color: var(--out); }
        /* range summary */
        .cf-sum { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; background: var(--soft); border: 1px solid #eef1f5; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
        .cf-sum h3 { font-size: 13px; font-weight: 700; margin: 0 0 8px; display: flex; justify-content: space-between; }
        .cf-sum h3.in { color: var(--in); } .cf-sum h3.out { color: var(--out); }
        .cf-bar { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 10px; font-size: 13px; margin-bottom: 6px; }
        .cf-bar .t { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #374151; }
        .cf-bar .v { font-weight: 600; color: var(--ink); }
        .cf-bar .track { grid-column: 1 / -1; height: 6px; background: #edf0f5; border-radius: 4px; overflow: hidden; }
        .cf-bar .track i { display: block; height: 100%; border-radius: 4px; }
        .cf-sum .net { grid-column: 1 / -1; display: flex; gap: 18px; flex-wrap: wrap; font-size: 14px; border-top: 1px solid #e3e7ee; padding-top: 10px; }
        .cf-sum .net b.in { color: var(--in); } .cf-sum .net b.out { color: var(--out); }
        /* table */
        .cf-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .cf-table th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--line); text-align: left; white-space: nowrap; }
        .cf-table td { padding: 11px 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .cf-table tr:last-child td { border-bottom: 0; }
        .cf-table .amt { text-align: right; font-weight: 700; white-space: nowrap; }
        .cf-table .amt.in { color: var(--in); } .cf-table .amt.out { color: var(--out); }
        .cf-dot { width: 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; font-size: 15px; flex: none; }
        .cf-dot.in { background: var(--in-bg); color: var(--in); } .cf-dot.out { background: var(--out-bg); color: var(--out); }
        .cf-what { display: flex; gap: 10px; align-items: center; }
        .cf-what b { display: block; font-weight: 600; color: var(--ink); }
        .cf-what span { font-size: 12.5px; color: var(--sub); }
        .cf-table .by { font-size: 12.5px; color: var(--sub); white-space: nowrap; }
        .cf-table .by b { color: #374151; font-weight: 500; display: block; }
        .cf-rcpt { font-size: 13px; text-decoration: none; white-space: nowrap; }
        .cf-pages { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 12px; font-size: 13px; color: var(--sub); }
        .cf-pages .btns { display: flex; gap: 4px; }
        .cf-pages button { border: 1px solid var(--rm-line); background: #fff; border-radius: 9px; min-width: 34px; height: 34px; font-weight: 600; color: #374151; font-size: 13px; }
        .cf-pages button.on { background: var(--rm-brand-soft); color: #1d4ab0; border-color: #cfdcf8; }
        .cf-pages button:disabled { opacity: .4; }
        .cf-empty { text-align: center; color: var(--sub); padding: 34px 10px; }
        .cf-empty i { font-size: 32px; color: #c3cfe2; display: block; margin-bottom: 6px; }
        .cf-skel td { padding: 14px 10px; } .cf-skel span { display: block; height: 14px; border-radius: 6px; background: linear-gradient(90deg, #f1f3f6 25%, #e8ebf0 37%, #f1f3f6 63%); background-size: 400% 100%; animation: cfsk 1.3s ease infinite; }
        @keyframes cfsk { 0% { background-position: 100% 50%; } 100% { background-position: 0 50%; } }
        .cf-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #18794e; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 1199px) {
            .cf-row { grid-template-columns: 1fr 1fr 1fr; }
            .cf-row label.l { display: block; }
            .cf-row .notes { grid-column: span 2; }
            .cf-row .cf-rm { position: absolute; right: 6px; top: 6px; }
            .cf-row { position: relative; padding-top: 12px; }
        }
        @media (max-width: 991px) { .cf-top { grid-template-columns: 1fr 1fr; } .cf-bal { grid-column: 1 / -1; } }
        @media (max-width: 576px) {
            .cf-card { padding: 14px; }
            .cf-top { grid-template-columns: 1fr 1fr 1fr; gap: 8px; }
            .cf-stat { padding: 10px 12px; } .cf-stat b { font-size: 16px; } .cf-stat small i { display: none; }
            .cf-row { grid-template-columns: 1fr 1fr; }
            .cf-row .notes { grid-column: 1 / -1; }
            .cf-sum { grid-template-columns: 1fr; }
            .cf-table thead { display: none; }
            .cf-table tr { display: grid; grid-template-columns: minmax(0, 1fr) auto; border-bottom: 1px solid var(--line); padding: 8px 0; }
            .cf-table td { border: 0; padding: 2px 4px; }
            .cf-table td.d { display: none; }
            .cf-table td.amt { grid-column: 2; grid-row: 1; }
            .cf-table td.by, .cf-table td.r { grid-column: 1 / -1; padding-left: 46px; }
            .cf-table td.r.none { display: none; }
            .cf-table .by b { display: inline; }
            .cf-table .by b::after { content: ' · '; color: var(--sub); }
            .cf-entry-foot .btn { flex: 1; }
        }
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

        <section class="section cf">
            <!-- where the money stands -->
            <div class="cf-top">
                <div class="cf-bal">
                    <small><i class="bi bi-piggy-bank me-1"></i>Current balance</small>
                    <b id="currentBalanceDisplay" class="<?php echo (float)$balance['current_balance'] < 0 ? 'neg' : ''; ?>"><?php echo $inr($balance['current_balance']); ?></b>
                    <div class="all"><span>All time in <span id="totalEarningsDisplay"><?php echo $inr($balance['total_earnings']); ?></span></span><span>out <span id="totalExpensesDisplay"><?php echo $inr($balance['total_expenses']); ?></span></span></div>
                </div>
                <div class="cf-stat" aria-busy="true"><small><i class="bi bi-arrow-down-left in"></i><span id="mLabelIn">In this month</span></small><b id="mIn"><span class="cf-load"></span></b></div>
                <div class="cf-stat" aria-busy="true"><small><i class="bi bi-arrow-up-right out"></i>Out this month</small><b id="mOut"><span class="cf-load"></span></b></div>
                <div class="cf-stat" aria-busy="true"><small><i class="bi bi-plus-slash-minus net"></i>Net this month</small><b id="mNet"><span class="cf-load"></span></b></div>
            </div>

            <!-- add -->
            <div class="cf-card">
                <div class="cf-entry-head">
                    <h2><i class="bi bi-pencil-square me-1"></i> Record money in or out</h2>
                    <span class="bal">Balance now <b id="quickBalanceHint"><?php echo $inr($balance['current_balance']); ?></b></span>
                </div>
                <form id="transactionForm" enctype="multipart/form-data" novalidate>
                    <div id="txnRows"></div>
                    <div class="cf-warn" id="cfWarn"></div>
                    <div class="cf-entry-foot">
                        <button type="button" class="btn btn-light" id="addRowBtn"><i class="bi bi-plus-lg me-1"></i>Add another</button>
                        <div class="tot" id="cfTot"></div>
                        <button type="submit" class="btn btn-primary px-4" id="submitTransactionBtn"><i class="bi bi-check-lg me-1"></i>Save</button>
                    </div>
                </form>
            </div>

            <!-- history -->
            <div class="cf-card">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h2><i class="bi bi-clock-history me-1"></i> History</h2>
                    <span class="cf-sub ms-auto" id="rowCountInfo"></span>
                    <button type="button" class="btn btn-sm btn-light" id="exportCsvBtn" style="border-radius:9px"><i class="bi bi-download me-1"></i>Export CSV</button>
                </div>
                <div class="cf-filters">
                    <div class="d-flex flex-wrap gap-2" id="cfPeriods">
                        <button type="button" class="cf-chip on" data-p="all">All time</button>
                        <button type="button" class="cf-chip" data-p="month">This month</button>
                        <button type="button" class="cf-chip" data-p="lastmonth">Last month</button>
                        <button type="button" class="cf-chip" data-p="7">Last 7 days</button>
                        <button type="button" class="cf-chip" data-p="90">Last 90 days</button>
                        <button type="button" class="cf-chip" data-p="custom"><i class="bi bi-calendar-range me-1"></i>Dates</button>
                    </div>
                    <span class="cf-custom" id="cfCustom"><input type="date" class="form-control" id="fFrom" aria-label="From date"> to <input type="date" class="form-control" id="fTo" aria-label="To date"></span>
                    <span class="cf-range" id="dateFeedback"></span>
                </div>
                <div class="cf-filters" style="margin-top:0">
                    <div class="cf-seg" id="fType" role="group" aria-label="Type">
                        <button type="button" class="on" data-type="">All</button>
                        <button type="button" data-type="earning">Money in</button>
                        <button type="button" data-type="expense">Money out</button>
                    </div>
                    <select class="form-select" id="fCategory" aria-label="Category">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $c): ?><option value="<?php echo $h($c['name']); ?>" data-type="<?php echo $h($c['type']); ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
                    </select>
                    <div class="cf-find"><i class="bi bi-search"></i><input type="search" class="form-control" id="fSearch" placeholder="Search notes, category or amount" aria-label="Search"></div>
                </div>

                <div class="cf-sum" id="cfSum" hidden></div>

                <div class="table-responsive">
                    <table class="cf-table" id="cashflowTable">
                        <thead><tr><th>Date</th><th>What</th><th>Receipt</th><th>Added by</th><th style="text-align:right">Amount</th></tr></thead>
                        <tbody id="tableBody"></tbody>
                    </table>
                </div>
                <div class="cf-pages"><span id="pageInfo"></span><div class="btns" id="pagination"></div></div>
            </div>
            <p class="text-muted small"><i class="bi bi-info-circle me-1"></i>Money out cannot take the balance below zero. Receipts are saved in Google Drive. Summaries and exports cover up to 90 days at a time.</p>
        </section>
    </main>

    <template id="txnRowTemplate">
        <div class="cf-row earning">
            <div><label class="l">Type</label>
                <div class="cf-type"><label><input type="radio" name="rows[__idx__][type]" value="earning" checked>In</label><label><input type="radio" name="rows[__idx__][type]" value="expense">Out</label></div></div>
            <div><label class="l">Amount</label><div class="cf-amt"><span>₹</span><input type="number" step="0.01" min="0.01" inputmode="decimal" class="form-control" name="rows[__idx__][amount]" placeholder="0.00" aria-label="Amount"></div></div>
            <div><label class="l">Category</label>
                <select class="form-select" name="rows[__idx__][category_name]" aria-label="Category">
                    <option value="">Category</option>
                    <?php foreach ($categories as $c): ?><option value="<?php echo $h($c['name']); ?>" data-type="<?php echo $h($c['type']); ?>"><?php echo $h($c['name']); ?></option><?php endforeach; ?>
                </select></div>
            <div><label class="l">Date</label><input type="date" class="form-control" name="rows[__idx__][transaction_date]" aria-label="Date"></div>
            <div class="notes"><label class="l">Notes</label><input type="text" class="form-control" name="rows[__idx__][notes]" maxlength="500" placeholder="e.g. Bill no., donor name" aria-label="Notes"></div>
            <div class="cf-file"><label class="l">Receipt</label><label class="btn"><i class="bi bi-paperclip"></i><span>Receipt</span><input type="file" name="rows[__idx__][receipt]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label></div>
            <button type="button" class="cf-rm" title="Remove this line" aria-label="Remove this line"><i class="bi bi-x-lg"></i></button>
        </div>
    </template>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $id = (s) => document.getElementById(s);
            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const money = (n) => { const v = parseFloat(n) || 0; return (v < 0 ? '−' : '') + '₹' + Math.abs(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
            const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            const today = () => { const d = new Date(); d.setHours(0, 0, 0, 0); return d; };
            const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
            const fmtDate = (s) => { if (!s) return ''; const [y, m, d] = String(s).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }); };
            const fmtWhen = (s) => { const d = new Date(String(s || '').replace(' ', 'T')); return isNaN(d) ? '' : d.toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); };
            const toast = (m) => { const t = document.createElement('div'); t.className = 'cf-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 2600); };
            const MAX_DAYS = 90;
            let balanceNow = <?php echo json_encode((float)$balance['current_balance']); ?>;
            try { const m = sessionStorage.getItem('cfToast'); if (m) { sessionStorage.removeItem('cfToast'); toast(m); } } catch (e) { }

            /* ---------------- balance and this month */
            function refreshBalance() {
                const card = document.querySelector('.cf-bal'); card.setAttribute('aria-busy', 'true'); card.classList.add('busy');
                fetch('get_balance.php?_t=' + Date.now(), { cache: 'no-store' }).finally(() => { card.removeAttribute('aria-busy'); card.classList.remove('busy'); }).then(r => r.json()).then(res => {
                    if (!res.success) return;
                    const b = res.balance; balanceNow = parseFloat(b.current_balance) || 0;
                    $id('currentBalanceDisplay').textContent = money(b.current_balance);
                    $id('currentBalanceDisplay').classList.toggle('neg', balanceNow < 0);
                    $id('totalEarningsDisplay').textContent = money(b.total_earnings);
                    $id('totalExpensesDisplay').textContent = money(b.total_expenses);
                    $id('quickBalanceHint').textContent = money(b.current_balance);
                    checkRows();
                }).catch(() => { });
            }
            function loadMonth() {
                const t = today(), from = ymd(new Date(t.getFullYear(), t.getMonth(), 1));
                fetch(`get_summary.php?from=${from}&to=${ymd(t)}&_t=${Date.now()}`, { cache: 'no-store' }).then(r => r.json()).then(res => {
                    if (!res.success) throw 0;
                    $id('mIn').textContent = money(res.totals.earnings); $id('mOut').textContent = money(res.totals.expenses);
                    $id('mNet').textContent = money(res.totals.net);
                    $id('mNet').style.color = res.totals.net < 0 ? 'var(--out)' : 'var(--in)';
                }).catch(() => { ['mIn', 'mOut', 'mNet'].forEach(i => $id(i).textContent = '–'); })
                  .finally(() => document.querySelectorAll('.cf-stat').forEach(c => c.removeAttribute('aria-busy')));
            }

            /* ---------------- entry rows */
            let rowCounter = 0;
            const rowsBox = $id('txnRows');
            function filterCats(row) {
                const type = row.querySelector('input[type=radio]:checked').value, sel = row.querySelector('select');
                row.classList.toggle('earning', type === 'earning'); row.classList.toggle('expense', type === 'expense');
                [...sel.options].forEach(o => { if (!o.value) return; const t = o.dataset.type || 'both'; const ok = t === 'both' || t === type; o.hidden = !ok; o.disabled = !ok; });
                if (sel.selectedOptions[0] && sel.selectedOptions[0].disabled) sel.value = '';
            }
            function addRow(v = {}) {
                const wrap = document.createElement('div');
                wrap.innerHTML = $id('txnRowTemplate').innerHTML.replace(/__idx__/g, rowCounter++);
                const row = wrap.firstElementChild;
                if (v.type) row.querySelector(`input[value=${v.type}]`).checked = true;
                row.querySelector('[name$="[transaction_date]"]').value = v.date || ymd(today());
                row.querySelector('[name$="[transaction_date]"]').max = ymd(today());
                rowsBox.appendChild(row); filterCats(row); updateRm(); checkRows();
                return row;
            }
            function updateRm() { const rs = rowsBox.querySelectorAll('.cf-row'); rs.forEach(r => r.querySelector('.cf-rm').disabled = rs.length === 1); }
            $id('addRowBtn').addEventListener('click', () => {
                const last = rowsBox.lastElementChild;
                const r = addRow({ type: last ? last.querySelector('input[type=radio]:checked').value : 'earning', date: last ? last.querySelector('[name$="[transaction_date]"]').value : '' });
                r.querySelector('[name$="[amount]"]').focus();
            });
            rowsBox.addEventListener('click', (e) => { const b = e.target.closest('.cf-rm'); if (b && !b.disabled) { b.closest('.cf-row').remove(); updateRm(); checkRows(); } });
            rowsBox.addEventListener('change', (e) => {
                const row = e.target.closest('.cf-row'); if (!row) return;
                if (e.target.type === 'radio') filterCats(row);
                if (e.target.type === 'file') {
                    const f = e.target.files[0], lab = e.target.closest('label.btn');
                    if (f && !['application/pdf', 'image/jpeg', 'image/png'].includes(f.type)) { alert('Please use a PDF, JPG or PNG file.'); e.target.value = ''; }
                    else if (f && f.size > 5 * 1048576) { alert('The receipt is larger than 5 MB.'); e.target.value = ''; }
                    const ok = e.target.files[0];
                    lab.classList.toggle('has', !!ok); lab.querySelector('span').textContent = ok ? ok.name : 'Receipt'; lab.title = ok ? ok.name : '';
                }
                row.classList.remove('bad'); checkRows();
            });
            rowsBox.addEventListener('input', (e) => { const row = e.target.closest('.cf-row'); if (row) row.classList.remove('bad'); checkRows(); });
            function totals() {
                let i = 0, o = 0;
                rowsBox.querySelectorAll('.cf-row').forEach(r => { const a = parseFloat(r.querySelector('[name$="[amount]"]').value) || 0; if (r.querySelector('input[type=radio]:checked').value === 'earning') i += a; else o += a; });
                return { i, o };
            }
            function checkRows() {
                const { i, o } = totals(), after = balanceNow + i - o, w = $id('cfWarn');
                $id('cfTot').innerHTML = i || o ? `${i ? `In <b class="in">${money(i)}</b>` : ''}${i && o ? ' · ' : ''}${o ? `Out <b class="out">${money(o)}</b>` : ''} · balance after <b>${money(after)}</b>` : '';
                if (after < 0) { w.className = 'cf-warn bad on'; w.innerHTML = `<i class="bi bi-exclamation-triangle me-1"></i>This would take the balance to <b>${money(after)}</b>. Money out cannot be more than the balance. Record the money that came in first, or lower the amount.`; }
                else w.className = 'cf-warn';
                return after >= 0;
            }
            $id('transactionForm').addEventListener('submit', (e) => {
                e.preventDefault();
                const rows = [...rowsBox.querySelectorAll('.cf-row')];
                let first = null;
                rows.forEach(r => {
                    const a = parseFloat(r.querySelector('[name$="[amount]"]').value), c = r.querySelector('select').value, d = r.querySelector('[name$="[transaction_date]"]').value;
                    const bad = !(a > 0) || !c || !d; r.classList.toggle('bad', bad); if (bad && !first) first = r;
                });
                if (first) { const w = $id('cfWarn'); w.className = 'cf-warn bad on'; w.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Please fill in the amount, category and date on the highlighted line' + (rowsBox.querySelectorAll('.cf-row.bad').length > 1 ? 's' : '') + '.'; first.querySelector('input,select').focus(); return; }
                if (!checkRows()) return;
                const btn = $id('submitTransactionBtn');
                btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Saving…';
                fetch('add_transaction.php', { method: 'POST', body: new FormData(e.target), cache: 'no-store' })
                    .then(r => r.json())
                    .then(res => {
                        if (!res.success) throw new Error(res.error || 'Could not save.');
                        try { sessionStorage.setItem('cfToast', `${res.inserted} entr${res.inserted === 1 ? 'y' : 'ies'} saved.`); } catch (er) { }
                        location.reload();
                    })
                    .catch(err => { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save'; const w = $id('cfWarn'); w.className = 'cf-warn bad on'; w.innerHTML = '<i class="bi bi-x-circle me-1"></i>' + esc(err.message || 'Could not save.'); });
            });

            /* ---------------- history */
            const st = { from: '', to: '', type: '', category: '', q: '', page: 1, pageSize: 15, period: 'all' };
            function setPeriod(p) {
                st.period = p; const t = today();
                if (p === 'all') { st.from = ''; st.to = ''; }
                else if (p === 'month') { st.from = ymd(new Date(t.getFullYear(), t.getMonth(), 1)); st.to = ymd(t); }
                else if (p === 'lastmonth') { st.from = ymd(new Date(t.getFullYear(), t.getMonth() - 1, 1)); st.to = ymd(new Date(t.getFullYear(), t.getMonth(), 0)); }
                else if (p === '7' || p === '90') { st.from = ymd(addDays(t, -(+p - 1))); st.to = ymd(t); }
                else if (p === 'custom') { st.from = $id('fFrom').value || ymd(addDays(t, -29)); st.to = $id('fTo').value || ymd(t); }
                $id('fFrom').value = st.from; $id('fTo').value = st.to;
                document.querySelectorAll('#cfPeriods .cf-chip').forEach(b => b.classList.toggle('on', b.dataset.p === p));
                $id('cfCustom').classList.toggle('on', p === 'custom');
            }
            function rangeOk() {
                const fb = $id('dateFeedback'); fb.classList.remove('err'); fb.textContent = '';
                if (!st.from || !st.to) return true;
                const days = Math.round((new Date(st.to) - new Date(st.from)) / 86400000) + 1;
                if (days < 1) { fb.classList.add('err'); fb.textContent = 'The start date must be before the end date.'; return false; }
                if (days > MAX_DAYS) { fb.classList.add('err'); fb.textContent = `Pick ${MAX_DAYS} days or fewer.`; return false; }
                if (st.period === 'custom') fb.textContent = `${days} day${days > 1 ? 's' : ''}`;
                return true;
            }
            const params = (extra = {}) => new URLSearchParams(Object.assign({ from: st.from, to: st.to, category: st.category, type: st.type, q: st.q }, extra));
            let seq = 0;
            function load() {
                if (!rangeOk()) { $id('tableBody').innerHTML = ''; $id('cfSum').hidden = true; return; }
                const my = ++seq;
                $id('tableBody').innerHTML = Array.from({ length: 5 }, () => '<tr class="cf-skel"><td colspan="5"><span></span></td></tr>').join('');
                fetch('get_transactions.php?' + params({ page: st.page, page_size: st.pageSize, _t: Date.now() }), { cache: 'no-store' })
                    .then(r => r.json()).then(res => { if (my !== seq) return; if (!res.success) throw new Error(res.error || 'Could not load.'); table(res.data || []); pages(res.pagination); })
                    .catch(err => { if (my === seq) $id('tableBody').innerHTML = `<tr><td colspan="5"><div class="cf-empty"><i class="bi bi-exclamation-circle"></i>${esc(err.message)}</div></td></tr>`; });
                summary(my);
            }
            function table(rows) {
                if (!rows.length) { $id('tableBody').innerHTML = `<tr><td colspan="5"><div class="cf-empty"><i class="bi bi-inbox"></i>No entries ${st.from ? 'in this period' : 'yet'}${st.q || st.type || st.category ? ' for these filters' : ''}.</div></td></tr>`; return; }
                $id('tableBody').innerHTML = rows.map(t => {
                    const isIn = t.type === 'earning';
                    return `<tr>
                        <td class="d" style="white-space:nowrap">${esc(fmtDate(t.transaction_date))}</td>
                        <td><div class="cf-what"><span class="cf-dot ${isIn ? 'in' : 'out'}"><i class="bi ${isIn ? 'bi-arrow-down-left' : 'bi-arrow-up-right'}"></i></span>
                            <div><b>${esc(t.category_name || 'No category')}</b><span>${esc(t.notes || '')}<span class="d-sm-none">${t.notes ? ' · ' : ''}${esc(fmtDate(t.transaction_date))}</span></span></div></div></td>
                        <td class="r ${t.receipt_drive_url ? '' : 'none'}">${t.receipt_drive_url ? `<a class="cf-rcpt" href="${esc(t.receipt_drive_url)}" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> Receipt</a>` : '<span class="cf-sub">–</span>'}</td>
                        <td class="by"><b>${esc(t.created_by_name || t.created_by || '–')}</b>${esc(fmtWhen(t.created_at))}</td>
                        <td class="amt ${isIn ? 'in' : 'out'}">${isIn ? '+' : '−'} ${money(t.amount)}</td></tr>`;
                }).join('');
            }
            function pages(pg) {
                const box = $id('pagination'); box.innerHTML = '';
                if (!pg) { $id('pageInfo').textContent = ''; return; }
                const { page, page_size, total, total_pages } = pg;
                $id('rowCountInfo').textContent = total ? `${total} entr${total === 1 ? 'y' : 'ies'}` : '';
                $id('pageInfo').textContent = total ? `${(page - 1) * page_size + 1}–${Math.min(page * page_size, total)} of ${total}` : '';
                if (total_pages <= 1) return;
                const btn = (label, p, dis, on) => `<button type="button" data-page="${p}" ${dis ? 'disabled' : ''} class="${on ? 'on' : ''}">${label}</button>`;
                let s = Math.max(1, page - 2), e = Math.min(total_pages, s + 4); s = Math.max(1, e - 4);
                let html = btn('<i class="bi bi-chevron-left"></i>', page - 1, page === 1);
                for (let p = s; p <= e; p++) html += btn(p, p, false, p === page);
                box.innerHTML = html + btn('<i class="bi bi-chevron-right"></i>', page + 1, page === total_pages);
            }
            $id('pagination').addEventListener('click', (e) => { const b = e.target.closest('[data-page]'); if (b && !b.disabled) { st.page = +b.dataset.page; load(); } });
            function summary(my) {
                const box = $id('cfSum');
                if (!st.from || !st.to) { box.hidden = true; return; }
                box.classList.add('loading'); box.hidden = false;
                box.innerHTML = '<span class="cf-load"></span><span class="cf-load"></span><span class="cf-load"></span><span class="cf-load"></span>';
                fetch('get_summary.php?' + params({ _t: Date.now() }), { cache: 'no-store' }).then(r => r.json()).then(res => {
                    if (my !== seq) return;
                    if (!res.success) { box.classList.remove('loading'); box.hidden = true; return; }
                    const bars = (list, total, color) => list.length ? list.map(c => `<div class="cf-bar"><span class="t" title="${esc(c.category)}">${esc(c.category)}</span><span class="v">${money(c.total)}</span><span class="track"><i style="width:${total ? Math.max(2, c.total / total * 100) : 0}%;background:${color}"></i></span></div>`).join('') : '<div class="cf-sub">Nothing in this period.</div>';
                    const t = res.totals;
                    box.innerHTML = `
                        <div><h3 class="in"><span><i class="bi bi-arrow-down-left me-1"></i>Money in</span><span>${money(t.earnings)}</span></h3>${bars(res.categories.earnings, t.earnings, 'var(--in-bar)')}</div>
                        <div><h3 class="out"><span><i class="bi bi-arrow-up-right me-1"></i>Money out</span><span>${money(t.expenses)}</span></h3>${bars(res.categories.expenses, t.expenses, 'var(--out-bar)')}</div>
                        <div class="net"><span>${esc(fmtDate(res.meta.from))} – ${esc(fmtDate(res.meta.to))} · ${res.meta.days} day${res.meta.days > 1 ? 's' : ''}</span><span class="ms-auto">Net <b class="${t.net < 0 ? 'out' : 'in'}">${t.net < 0 ? '−' : '+'} ${money(Math.abs(t.net))}</b></span></div>`;
                    box.classList.remove('loading'); box.hidden = false;
                }).catch(() => { box.classList.remove('loading'); box.hidden = true; });
            }
            $id('cfPeriods').addEventListener('click', (e) => { const b = e.target.closest('[data-p]'); if (!b) return; setPeriod(b.dataset.p); st.page = 1; load(); });
            ['fFrom', 'fTo'].forEach(i => $id(i).addEventListener('change', () => { st.from = $id('fFrom').value; st.to = $id('fTo').value; st.page = 1; load(); }));
            $id('fType').addEventListener('click', (e) => {
                const b = e.target.closest('[data-type]'); if (!b) return;
                st.type = b.dataset.type; document.querySelectorAll('#fType button').forEach(x => x.classList.toggle('on', x === b));
                [...$id('fCategory').options].forEach(o => { if (!o.value) return; const t = o.dataset.type || 'both'; o.hidden = !!st.type && t !== 'both' && t !== st.type; });
                if ($id('fCategory').selectedOptions[0]?.hidden) { $id('fCategory').value = ''; st.category = ''; }
                st.page = 1; load();
            });
            $id('fCategory').addEventListener('change', (e) => { st.category = e.target.value; st.page = 1; load(); });
            let typing; $id('fSearch').addEventListener('input', (e) => { clearTimeout(typing); typing = setTimeout(() => { st.q = e.target.value.trim(); st.page = 1; load(); }, 350); });
            $id('exportCsvBtn').addEventListener('click', () => {
                if (!st.from || !st.to) { setPeriod('month'); st.page = 1; load(); toast('Exports need a period of up to 90 days. Showing this month; press Export again to download it.'); return; }
                if (!rangeOk()) return;
                location.href = 'export_csv.php?' + params();
            });

            addRow();
            refreshBalance(); loadMonth(); setPeriod('all'); load();
            <?php if ($flashSuccess): ?>toast(<?php echo json_encode($flashSuccess); ?>);<?php endif; ?>
            <?php if ($flashError): ?>alert(<?php echo json_encode($flashError); ?>);<?php endif; ?>
        })();
    </script>
</body>

</html>
