<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Fee settlement – money collected (fee_payments) is handed over and recorded as a settlement (settlements).
 *   Unsettled: payments not yet settled; Admin ticks them and creates a settlement (date, settled by, notes).
 *   Settled:   settlements in a date range, with the payments inside each one (view / print / export).
 *   Find:      any payment, settled or not, by transaction ID, payment ID, student ID or name – shows which
 *              settlement it went into, and for a student the settled and unsettled totals.
 * Location filter: a payer's centre (student preferredbranch, associate basebranch, public health location_id).
 * Print and CSV export still use print_settlement.php and export_settlement.php (same parameters as before).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$inr = function ($n, int $dec = 2): string {   // ₹12,34,567.00
    $neg = $n < 0; $n = abs((float)$n);
    [$int, $frac] = array_pad(explode('.', number_format($n, $dec, '.', '')), 2, '');
    if (strlen($int) > 3) $int = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($int, 0, -3)) . ',' . substr($int, -3);
    return ($neg ? '−' : '') . '₹' . $int . ($frac !== '' ? '.' . $frac : '');
};
$isD = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v);
$isAdmin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;
$q = function (string $sql, array $p = []) use ($con): array {
    $r = $p ? pg_query_params($con, $sql, $p) : pg_query($con, $sql);
    return $r ? (pg_fetch_all($r) ?: []) : [];
};

// who paid, the payer's centre and what the payment was for – shared by every list
const ST_PAYMENT_SQL = "SELECT p.id, p.student_id, p.amount, LOWER(COALESCE(p.payment_type, '')) AS payment_type, p.transaction_id, p.month, p.academic_year,
           p.collection_date, p.created_at, p.is_settled, p.settlement_id, p.notes,
           COALESCE(s.studentname, m.fullname, h.name) AS payer, s.class,
           CASE WHEN s.student_id IS NOT NULL THEN 'Student' WHEN m.associatenumber IS NOT NULL THEN 'Associate' WHEN h.id IS NOT NULL THEN 'Public health' ELSE '' END AS payer_type,
           fc.category_name AS fee_category, eo.order_number, c.fullname AS collector,
           st.settlement_date, sb.fullname AS settled_by_name
    FROM fee_payments p
    LEFT JOIN rssimyprofile_student s ON p.student_id = s.student_id
    LEFT JOIN rssimyaccount_members m ON p.student_id = m.associatenumber
    LEFT JOIN public_health_records h ON p.student_id = h.id::text
    LEFT JOIN fee_categories fc ON fc.id = p.category_id
    LEFT JOIN emart_orders eo ON eo.payment_id = p.id
    LEFT JOIN rssimyaccount_members c ON p.collected_by = c.associatenumber
    LEFT JOIN settlements st ON st.id = p.settlement_id
    LEFT JOIN rssimyaccount_members sb ON sb.associatenumber = st.settled_by";
const ST_LOC_SQL = "(s.preferredbranch::text = %1\$s OR m.basebranch::text = %1\$s OR h.location_id::text = %1\$s)";

/* ------------------------------------------------------------ settlement details (modal) */
if (($_GET['ajax'] ?? '') === 'details') {
    header('Content-Type: application/json');
    $id = (string)($_GET['id'] ?? '');
    $st = ctype_digit($id) ? $q("SELECT st.*, COALESCE(m.fullname, st.settled_by) AS settled_by_name FROM settlements st
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = st.settled_by WHERE st.id = $1", [$id]) : [];
    if (!$st) { echo json_encode(['ok' => false, 'message' => 'Settlement not found.']); exit; }
    $pays = $q(ST_PAYMENT_SQL . " WHERE p.settlement_id = $1 ORDER BY p.collection_date, p.id", [$id]);
    echo json_encode(['ok' => true, 'settlement' => $st[0], 'payments' => $pays], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------ create a settlement (Admin) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_settlement'])) {
    $back = function (string $msg, bool $ok) {
        $_SESSION['st_flash'] = [$ok, $msg];
        header('Location: settlement.php?' . http_build_query(array_filter(['view' => 'unsettled', 'location' => $_POST['location'] ?? ''])));
        exit;
    };
    if (!$isAdmin) $back('Only an Admin can create a settlement.', false);
    $ids = array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($_POST['payment_ids'] ?? ''))), 'ctype_digit')));
    $date = $isD($_POST['settlement_date'] ?? '') ? $_POST['settlement_date'] : '';
    $by = trim((string)($_POST['settled_by'] ?? ''));
    $notes = trim(mb_substr((string)($_POST['notes'] ?? ''), 0, 1000));
    if (!$ids || $date === '' || $by === '') $back('Please choose the payments, the settlement date and who settled them.', false);
    $arr = '{' . implode(',', $ids) . '}';
    pg_query($con, 'BEGIN');
    // lock the payments and make sure none was settled in the meantime (e.g. in another tab)
    $rows = $q("SELECT id, amount, LOWER(COALESCE(payment_type, '')) AS t FROM fee_payments WHERE id = ANY($1::int[]) AND is_settled = FALSE FOR UPDATE", [$arr]);
    if (count($rows) !== count($ids)) { pg_query($con, 'ROLLBACK'); $back((count($ids) - count($rows)) . ' of the chosen payments were already settled or no longer exist. Nothing was saved – please check the list again.', false); }
    $tot = $cash = $online = 0.0;
    foreach ($rows as $r) { $tot += (float)$r['amount']; if ($r['t'] === 'cash') $cash += (float)$r['amount']; elseif ($r['t'] === 'online') $online += (float)$r['amount']; }
    $ins = pg_query_params($con, "INSERT INTO settlements (settlement_date, total_amount, cash_amount, online_amount, settled_by, notes) VALUES ($1, $2, $3, $4, $5, $6) RETURNING id",
        [$date, $tot, $cash, $online, $by, $notes !== '' ? $notes : null]);
    $sid = $ins ? (int)pg_fetch_result($ins, 0, 0) : 0;
    $upd = $sid ? pg_query_params($con, "UPDATE fee_payments SET is_settled = TRUE, settlement_id = $1 WHERE id = ANY($2::int[]) AND is_settled = FALSE", [$sid, $arr]) : false;
    if (!$upd || pg_affected_rows($upd) !== count($ids)) { pg_query($con, 'ROLLBACK'); $back('Could not save the settlement. Nothing was changed.', false); }
    pg_query($con, 'COMMIT');
    $back("Settlement #$sid created – " . count($ids) . ' payment' . (count($ids) === 1 ? '' : 's') . ', ' . $inr($tot) . '.', true);
}
$flash = $_SESSION['st_flash'] ?? null;
unset($_SESSION['st_flash']);

/* ------------------------------------------------------------ filters */
$view = $_GET['view'] ?? (($_GET['status'] ?? '') === 'settled' ? 'settled' : 'unsettled');
if (!in_array($view, ['unsettled', 'settled', 'find'], true)) $view = 'unsettled';
$location = preg_match('/^\d+$/', (string)($_GET['location'] ?? '')) ? (string)$_GET['location'] : '';
$dateFrom = $isD($_GET['date_from'] ?? '') ? $_GET['date_from'] : date('Y-m-d', strtotime('-30 days'));
$dateTo = $isD($_GET['date_to'] ?? '') ? $_GET['date_to'] : date('Y-m-d');
if ($dateFrom > $dateTo) [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
$find = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
$locations = $q("SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name");
$locName = array_column($locations, 'name', 'id');
$tabUrl = fn(string $v, array $extra = []) => 'settlement.php?' . http_build_query(array_filter(['view' => $v, 'location' => $v !== 'find' ? $location : ''] + $extra));

$payments = $settlements = $found = [];
$payer = null;
if ($view === 'unsettled') {
    $p = []; $w = 'p.is_settled = FALSE';
    if ($location !== '') { $p[] = $location; $w .= ' AND ' . sprintf(ST_LOC_SQL, '$1'); }
    $payments = $q(ST_PAYMENT_SQL . " WHERE $w ORDER BY p.collection_date DESC, p.id DESC", $p);
    $sum = ['n' => count($payments), 'total' => 0, 'cash' => 0, 'online' => 0, 'other' => 0, 'oldest' => null];
    foreach ($payments as $r) {
        $a = (float)$r['amount']; $sum['total'] += $a;
        $sum[in_array($r['payment_type'], ['cash', 'online'], true) ? $r['payment_type'] : 'other'] += $a;
        if ($sum['oldest'] === null || $r['collection_date'] < $sum['oldest']) $sum['oldest'] = $r['collection_date'];
    }
    $people = $q("SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus = 'Active' OR associatenumber = $1 ORDER BY fullname", [$me]);
    if (!$people) $people = $q("SELECT associatenumber, fullname FROM rssimyaccount_members ORDER BY fullname");
} elseif ($view === 'settled') {
    $p = [$dateFrom, $dateTo]; $w = 'st.settlement_date BETWEEN $1 AND $2';
    if ($location !== '') {
        $p[] = $location;
        $w .= " AND st.id IN (SELECT p.settlement_id FROM fee_payments p LEFT JOIN rssimyprofile_student s ON p.student_id = s.student_id
                LEFT JOIN rssimyaccount_members m ON p.student_id = m.associatenumber LEFT JOIN public_health_records h ON p.student_id = h.id::text
                WHERE p.settlement_id IS NOT NULL AND " . sprintf(ST_LOC_SQL, '$3') . ")";
    }
    $settlements = $q("SELECT st.id, st.settlement_date, st.total_amount, st.cash_amount, st.online_amount, st.notes, COALESCE(sb.fullname, st.settled_by) AS settled_by_name,
            (SELECT COUNT(*) FROM fee_payments x WHERE x.settlement_id = st.id) AS n,
            (SELECT STRING_AGG(DISTINCT ol.name, ', ') FROM fee_payments x
                LEFT JOIN rssimyprofile_student s ON x.student_id = s.student_id LEFT JOIN rssimyaccount_members m ON x.student_id = m.associatenumber
                LEFT JOIN public_health_records h ON x.student_id = h.id::text
                JOIN office_locations ol ON ol.id::text = COALESCE(s.preferredbranch::text, m.basebranch::text, h.location_id::text)
             WHERE x.settlement_id = st.id) AS centres
        FROM settlements st LEFT JOIN rssimyaccount_members sb ON sb.associatenumber = st.settled_by
        WHERE $w ORDER BY st.settlement_date DESC, st.id DESC", $p);
    $sum = ['n' => count($settlements), 'total' => array_sum(array_column($settlements, 'total_amount')), 'cash' => array_sum(array_column($settlements, 'cash_amount')),
            'online' => array_sum(array_column($settlements, 'online_amount')), 'pays' => array_sum(array_column($settlements, 'n'))];
} elseif ($find !== '') {
    // exact payment ID, exact student/payer ID, or part of a transaction ID or payer name
    $found = $q(ST_PAYMENT_SQL . " WHERE (p.id::text = $1 OR LOWER(p.student_id) = LOWER($1) OR p.transaction_id ILIKE '%' || $1 || '%'
            OR COALESCE(s.studentname, m.fullname, h.name) ILIKE '%' || $1 || '%')
        ORDER BY p.collection_date DESC, p.id DESC LIMIT 500", [$find]);
    $ids = array_unique(array_column($found, 'student_id'));
    if (count($ids) === 1 && strcasecmp((string)reset($ids), $find) === 0) $payer = $found[0];   // the search was one payer's ID
    $sum = ['n' => count($found), 'total' => 0, 'settled' => 0, 'unsettled' => 0, 'n_settled' => 0];
    foreach ($found as $r) {
        $a = (float)$r['amount']; $sum['total'] += $a;
        if ($r['is_settled'] === 't') { $sum['settled'] += $a; $sum['n_settled']++; } else $sum['unsettled'] += $a;
    }
}
$typeLabel = fn($t) => $t === '' ? '—' : ucfirst($t);
$forMonth = fn($r) => trim(($r['month'] ?? '') . ' ' . ($r['academic_year'] ?? ''));
$exportUrl = $view === 'unsettled' ? 'export_settlement.php?' . http_build_query(array_filter(['status' => 'unsettled', 'settlement_date' => date('Y-m-d'), 'location' => $location]))
    : 'export_settlement.php?' . http_build_query(array_filter(['status' => 'settled', 'date_from' => $dateFrom, 'date_to' => $dateTo, 'location' => $location]));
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
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <?= ui_css() ?>
    <style>
        .st-bar { padding: 12px 16px; display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .st-bar > div { min-width: 0; }
        .st-bar .loc { flex: 0 1 240px; } .st-bar .dt { flex: 0 1 170px; }
        .st-bar .fq { flex: 1 1 380px; }
        .st-bar .end { margin-left: auto; display: flex; gap: 8px; }
        .rm-stats.st4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        .rm-stats.st3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        @media (max-width: 767px) { .rm-stats.st4, .rm-stats.st3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .st-head { display: flex; align-items: center; gap: 10px; padding: 12px 16px 4px; flex-wrap: wrap; }
        .st-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .ui-t td .meta { font-size: .76rem; color: var(--rm-sub); }
        .ui-t th.ck, .ui-t td.ck { width: 34px; padding-right: 0; }
        .st-sel { position: sticky; bottom: 12px; z-index: 5; margin: 10px 16px 14px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; display: flex; gap: 14px; align-items: center; flex-wrap: wrap; box-shadow: 0 6px 18px rgba(15, 23, 42, .18); }
        .st-sel .sub { color: #cbd5e1; font-size: .84rem; }
        .st-id { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; border: 1px dashed #c5ccd6; border-radius: 6px; padding: 1px 6px; cursor: copy; background: #fafbfc; white-space: nowrap; }
        .st-id.ok { border-color: #18794e; color: #18794e; }
        .st-link { border: 0; background: none; padding: 0; color: var(--rm-brand); font-weight: 600; }
        .st-link:hover { text-decoration: underline; }
        .st-kv { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
        @media (max-width: 767px) { .st-kv { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .st-kv div { background: #f7f9fc; border-radius: 10px; padding: 8px 12px; } .st-kv b { display: block; font-size: 1.02rem; }
        .st-kv span { font-size: .76rem; color: var(--rm-sub); }
        .st-payer { display: flex; gap: 12px; align-items: center; padding: 12px 16px; background: #f7f9fc; border-radius: 12px; margin-bottom: 12px; }
        .dt-container .dt-search input { border-radius: 9px; }
        .dt-container .dt-layout-row { padding: 4px 12px; }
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
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="ui-card mb-3">
                <div class="ui-tabs">
                    <a href="<?= $h($tabUrl('unsettled')) ?>" class="<?= $view === 'unsettled' ? 'on' : '' ?>">Unsettled</a>
                    <a href="<?= $h($tabUrl('settled', ['date_from' => $dateFrom, 'date_to' => $dateTo])) ?>" class="<?= $view === 'settled' ? 'on' : '' ?>">Settled</a>
                    <a href="<?= $h($tabUrl('find', ['q' => $find])) ?>" class="<?= $view === 'find' ? 'on' : '' ?>"><i class="bi bi-search"></i> Find a payment</a>
                </div>
                <form method="get" class="st-bar">
                    <input type="hidden" name="view" value="<?= $h($view) ?>">
                    <?php if ($view === 'find'): ?>
                        <div class="fq"><label class="form-label" for="fq">Transaction ID, payment ID, student ID or name</label>
                            <input type="search" class="form-control" id="fq" name="q" value="<?= $h($find) ?>" placeholder="e.g. T2412300045 · 1532 · KB24002 · Riya" autofocus required minlength="2"></div>
                        <div class="end"><button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Find</button></div>
                    <?php else: ?>
                        <?php if ($view === 'settled'): ?>
                            <div class="dt"><label class="form-label" for="df">Settled from</label><input type="date" class="form-control" id="df" name="date_from" value="<?= $h($dateFrom) ?>"></div>
                            <div class="dt"><label class="form-label" for="dto">to</label><input type="date" class="form-control" id="dto" name="date_to" value="<?= $h($dateTo) ?>"></div>
                        <?php endif; ?>
                        <div class="loc"><label class="form-label" for="loc">Centre</label>
                            <select class="form-select" id="loc" name="location" onchange="this.form.submit()"><option value="">All centres</option>
                                <?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $location === (string)$l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="end">
                            <?php if ($view === 'settled'): ?><button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Show</button><?php endif; ?>
                            <a class="btn btn-light" href="<?= $h($exportUrl) ?>"><i class="bi bi-download"></i> Export CSV</a>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <?php if ($view === 'unsettled'): ?>
                <div class="rm-stats st4">
                    <div class="rm-stat hl"><i class="bi bi-hourglass-split"></i><div class="k">Not settled</div><div class="v"><?= $inr($sum['total']) ?></div><div class="n"><?= $sum['n'] ?> payment<?= $sum['n'] === 1 ? '' : 's' ?><?= $location !== '' ? ' · ' . $h($locName[$location] ?? '') : '' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-cash"></i><div class="k">Cash</div><div class="v"><?= $inr($sum['cash']) ?></div><div class="n">to hand over</div></div>
                    <div class="rm-stat"><i class="bi bi-phone"></i><div class="k">Online</div><div class="v"><?= $inr($sum['online']) ?></div><div class="n"><?= $sum['other'] > 0 ? $inr($sum['other']) . ' other modes' : 'received online' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-calendar-event"></i><div class="k">Oldest unsettled</div><div class="v" style="font-size:1.15rem"><?= $sum['oldest'] ? $h(date('j M Y', strtotime($sum['oldest']))) : '—' ?></div><div class="n"><?= $sum['oldest'] ? (int)floor((time() - strtotime($sum['oldest'])) / 86400) . ' days ago' : 'nothing waiting' ?></div></div>
                </div>
                <div class="ui-card mb-3">
                    <div class="st-head"><h2>Payments waiting to be settled</h2>
                        <span class="ui-sub"><?= $isAdmin ? 'Tick the payments handed over, then create the settlement.' : 'Only an Admin can create a settlement.' ?></span></div>
                    <?php if (!$payments): ?>
                        <div class="rm-empty py-5"><i class="bi bi-check2-circle d-block mb-2" style="font-size:2rem"></i>Everything is settled<?= $location !== '' ? ' for this centre' : '' ?>.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="ui-t" id="payTable">
                                <thead><tr><?php if ($isAdmin): ?><th class="ck"><input type="checkbox" class="form-check-input" id="ckAll" aria-label="Select all shown"></th><?php endif; ?>
                                    <th>Payment</th><th>Collected</th><th>Payer</th><th>For</th><th class="num">Amount</th><th>Mode / transaction</th><th>Collected by</th></tr></thead>
                                <tbody>
                                    <?php foreach ($payments as $r): ?>
                                        <tr data-amt="<?= (float)$r['amount'] ?>" data-type="<?= $h($r['payment_type']) ?>">
                                            <?php if ($isAdmin): ?><td class="ck"><input type="checkbox" class="form-check-input pk" value="<?= (int)$r['id'] ?>" aria-label="Select payment <?= (int)$r['id'] ?>"></td><?php endif; ?>
                                            <td>#<?= (int)$r['id'] ?><div class="meta"><?= $h($r['fee_category'] ?? '') ?><?= $r['order_number'] ? ' · e-Mart ' . $h($r['order_number']) : '' ?></div></td>
                                            <td data-order="<?= $h($r['collection_date']) ?>"><?= $h(date('j M Y', strtotime($r['collection_date']))) ?><div class="meta">entered <?= $h(date('j M, g:i a', strtotime($r['created_at']))) ?></div></td>
                                            <td><?= $h($r['payer'] ?: '—') ?><div class="meta"><?= $h($r['student_id']) ?><?= $r['class'] ? ' · ' . $h($r['class']) : ($r['payer_type'] && $r['payer_type'] !== 'Student' ? ' · ' . $h($r['payer_type']) : '') ?></div></td>
                                            <td><?= $h($forMonth($r)) ?></td>
                                            <td class="num" data-order="<?= (float)$r['amount'] ?>"><?= $inr($r['amount']) ?></td>
                                            <td><?= $h($typeLabel($r['payment_type'])) ?><?php if ($r['transaction_id']): ?><div><span class="st-id" title="Click to copy"><?= $h($r['transaction_id']) ?></span></div><?php endif; ?></td>
                                            <td><?= $h($r['collector'] ?? '') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($isAdmin): ?>
                            <div class="st-sel" id="stSel" hidden>
                                <div><b id="selN"></b> selected · <b id="selT"></b><div class="sub" id="selSplit"></div></div>
                                <button type="button" class="btn btn-light btn-sm ms-auto" id="selClear">Clear</button>
                                <button type="button" class="btn btn-success btn-sm" id="selGo"><i class="bi bi-check2-square"></i> Create settlement</button>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <?php if ($isAdmin && $payments): ?>
                    <div class="modal fade" id="newModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content" id="newForm">
                            <div class="modal-header"><h5 class="modal-title">Create settlement</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                            <div class="modal-body">
                                <input type="hidden" name="create_settlement" value="1"><input type="hidden" name="payment_ids" id="nIds"><input type="hidden" name="location" value="<?= $h($location) ?>">
                                <div class="st-kv" style="grid-template-columns:repeat(3,minmax(0,1fr))"><div><span>Total</span><b id="nTot"></b></div><div><span>Cash</span><b id="nCash"></b></div><div><span>Online</span><b id="nOn"></b></div></div>
                                <div class="ui-sub mb-3" id="nCount"></div>
                                <div class="row g-2">
                                    <div class="col-6"><label class="form-label" for="nDate">Settlement date *</label><input type="date" class="form-control" id="nDate" name="settlement_date" value="<?= $h(date('Y-m-d')) ?>" max="<?= $h(date('Y-m-d')) ?>" required></div>
                                    <div class="col-6"><label class="form-label" for="nBy">Settled by *</label>
                                        <select class="form-select" id="nBy" name="settled_by" required><?php foreach ($people as $pp): ?><option value="<?= $h($pp['associatenumber']) ?>" <?= $pp['associatenumber'] === $me ? 'selected' : '' ?>><?= $h($pp['fullname']) ?></option><?php endforeach; ?></select></div>
                                    <div class="col-12"><label class="form-label" for="nNotes">Notes</label><textarea class="form-control" id="nNotes" name="notes" rows="2" maxlength="1000" placeholder="e.g. Cash handed to the accounts team"></textarea></div>
                                </div>
                            </div>
                            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="nGo">Create settlement</button></div>
                        </form></div>
                    </div>
                <?php endif; ?>

            <?php elseif ($view === 'settled'): ?>
                <div class="rm-stats st4">
                    <div class="rm-stat hl"><i class="bi bi-check2-square"></i><div class="k">Settled</div><div class="v"><?= $inr($sum['total']) ?></div><div class="n"><?= $h(date('j M', strtotime($dateFrom))) ?> – <?= $h(date('j M Y', strtotime($dateTo))) ?></div></div>
                    <div class="rm-stat"><i class="bi bi-collection"></i><div class="k">Settlements</div><div class="v"><?= $sum['n'] ?></div><div class="n"><?= (int)$sum['pays'] ?> payments in them</div></div>
                    <div class="rm-stat"><i class="bi bi-cash"></i><div class="k">Cash</div><div class="v"><?= $inr($sum['cash']) ?></div><div class="n">&nbsp;</div></div>
                    <div class="rm-stat"><i class="bi bi-phone"></i><div class="k">Online</div><div class="v"><?= $inr($sum['online']) ?></div><div class="n">&nbsp;</div></div>
                </div>
                <div class="ui-card mb-3">
                    <?php if (!$settlements): ?>
                        <div class="rm-empty py-5">No settlements between <?= $h(date('j M Y', strtotime($dateFrom))) ?> and <?= $h(date('j M Y', strtotime($dateTo))) ?><?= $location !== '' ? ' for this centre' : '' ?>.
                            <div class="mt-2 ui-sub">Looking for one payment? Use <a href="<?= $h($tabUrl('find')) ?>">Find a payment</a>.</div></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="ui-t" id="setTable">
                                <thead><tr><th>Settlement</th><th>Date</th><th class="num">Payments</th><th class="num">Total</th><th class="num">Cash</th><th class="num">Online</th><th>Settled by</th><th>Centres</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($settlements as $s): ?>
                                        <tr>
                                            <td><button type="button" class="st-link js-view" data-id="<?= (int)$s['id'] ?>">#<?= (int)$s['id'] ?></button><?php if ($s['notes']): ?><div class="meta text-truncate" style="max-width:200px" title="<?= $h($s['notes']) ?>"><?= $h($s['notes']) ?></div><?php endif; ?></td>
                                            <td data-order="<?= $h($s['settlement_date']) ?>"><?= $h(date('j M Y', strtotime($s['settlement_date']))) ?></td>
                                            <td class="num"><?= (int)$s['n'] ?></td>
                                            <td class="num" data-order="<?= (float)$s['total_amount'] ?>"><b><?= $inr($s['total_amount']) ?></b></td>
                                            <td class="num"><?= $inr($s['cash_amount']) ?></td>
                                            <td class="num"><?= $inr($s['online_amount']) ?></td>
                                            <td><?= $h($s['settled_by_name']) ?></td>
                                            <td><?= $h($s['centres'] ?: '—') ?></td>
                                            <td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-light js-view" data-id="<?= (int)$s['id'] ?>"><i class="bi bi-eye"></i> View</button>
                                                <a class="btn btn-sm btn-light" href="print_settlement.php?settlement_id=<?= (int)$s['id'] ?>" target="_blank" rel="noopener" title="Print"><i class="bi bi-printer"></i></a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <?php if ($find === ''): ?>
                    <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-search d-block mb-2" style="font-size:2rem"></i>Search any payment, settled or not – by its <b>transaction ID</b>, <b>payment ID</b>, a <b>student ID</b> (all their payments and what has been settled) or a name.</div></div>
                <?php elseif (!$found): ?>
                    <div class="ui-card"><div class="rm-empty py-5">No payment matches “<?= $h($find) ?>”.</div></div>
                <?php else: ?>
                    <?php if ($payer): ?>
                        <div class="st-payer"><i class="bi bi-person-circle" style="font-size:1.6rem;color:#64748b"></i>
                            <div><b><?= $h($payer['payer'] ?: $payer['student_id']) ?></b><div class="ui-sub"><?= $h($payer['student_id']) ?><?= $payer['class'] ? ' · Class ' . $h($payer['class']) : '' ?><?= $payer['payer_type'] ? ' · ' . $h($payer['payer_type']) : '' ?></div></div></div>
                    <?php endif; ?>
                    <div class="rm-stats st3">
                        <div class="rm-stat hl"><i class="bi bi-receipt"></i><div class="k">Payments found</div><div class="v"><?= $sum['n'] ?></div><div class="n"><?= $inr($sum['total']) ?> in all<?= $sum['n'] >= 500 ? ' · first 500 shown' : '' ?></div></div>
                        <div class="rm-stat"><i class="bi bi-check2-square"></i><div class="k">Settled</div><div class="v"><?= $inr($sum['settled']) ?></div><div class="n"><?= $sum['n_settled'] ?> payment<?= $sum['n_settled'] === 1 ? '' : 's' ?></div></div>
                        <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Not settled</div><div class="v"><?= $inr($sum['unsettled']) ?></div><div class="n"><?= $sum['n'] - $sum['n_settled'] ?> payment<?= $sum['n'] - $sum['n_settled'] === 1 ? '' : 's' ?></div></div>
                    </div>
                    <div class="ui-card mb-3">
                        <div class="table-responsive">
                            <table class="ui-t" id="findTable">
                                <thead><tr><th>Payment</th><th>Collected</th><th>Payer</th><th>For</th><th class="num">Amount</th><th>Mode / transaction</th><th>Settlement</th></tr></thead>
                                <tbody>
                                    <?php foreach ($found as $r): $set = $r['is_settled'] === 't'; ?>
                                        <tr>
                                            <td>#<?= (int)$r['id'] ?><div class="meta"><?= $h($r['fee_category'] ?? '') ?><?= $r['order_number'] ? ' · e-Mart ' . $h($r['order_number']) : '' ?></div></td>
                                            <td data-order="<?= $h($r['collection_date']) ?>"><?= $h(date('j M Y', strtotime($r['collection_date']))) ?><div class="meta"><?= $h($r['collector'] ?? '') ?></div></td>
                                            <td><?= $h($r['payer'] ?: '—') ?><div class="meta"><?= $h($r['student_id']) ?><?= $r['class'] ? ' · ' . $h($r['class']) : '' ?></div></td>
                                            <td><?= $h($forMonth($r)) ?></td>
                                            <td class="num" data-order="<?= (float)$r['amount'] ?>"><?= $inr($r['amount']) ?></td>
                                            <td><?= $h($typeLabel($r['payment_type'])) ?><?php if ($r['transaction_id']): ?><div><span class="st-id" title="Click to copy"><?= $h($r['transaction_id']) ?></span></div><?php endif; ?></td>
                                            <td><?php if ($set && $r['settlement_id']): ?><span class="rm-pill ok">Settled</span> <button type="button" class="st-link js-view" data-id="<?= (int)$r['settlement_id'] ?>">#<?= (int)$r['settlement_id'] ?></button>
                                                    <div class="meta"><?= $r['settlement_date'] ? $h(date('j M Y', strtotime($r['settlement_date']))) : '' ?><?= $r['settled_by_name'] ? ' · ' . $h($r['settled_by_name']) : '' ?></div>
                                                <?php elseif ($set): ?><span class="rm-pill ok">Settled</span>
                                                <?php else: ?><span class="rm-pill wait">Not settled</span><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <div class="modal fade" id="viewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="vTitle">Settlement</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body" id="vBody"></div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><a class="btn btn-primary" id="vPrint" target="_blank" rel="noopener"><i class="bi bi-printer"></i> Print</a></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const inr = n => '₹' + (+n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const day = d => d ? new Date(String(d).replace(' ', 'T')).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
            const dtOpts = { paging: false, info: true, order: [], language: { search: '', searchPlaceholder: 'Search this list' } };
            ['setTable', 'findTable'].forEach(id => { if ($(id)) new DataTable('#' + id, dtOpts); });
            let payDT = $('payTable') ? new DataTable('#payTable', Object.assign({}, dtOpts, { columnDefs: [{ targets: 0, orderable: <?= $isAdmin ? 'false' : 'true' ?> }] })) : null;

            // click a transaction ID to copy it
            document.addEventListener('click', e => {
                const c = e.target.closest('.st-id'); if (!c) return;
                navigator.clipboard?.writeText(c.textContent.trim()); const t = c.textContent; c.classList.add('ok'); c.textContent = 'Copied';
                setTimeout(() => { c.textContent = t; c.classList.remove('ok'); }, 900);
            });

            // selection → create settlement
            if ($('stSel')) {
                const picked = () => [...document.querySelectorAll('.pk:checked')];
                const totals = () => picked().reduce((a, c) => { const tr = c.closest('tr'), v = +tr.dataset.amt; a.t += v; a[tr.dataset.type === 'cash' ? 'c' : tr.dataset.type === 'online' ? 'o' : 'x'] += v; return a; }, { t: 0, c: 0, o: 0, x: 0 });
                const upd = () => {
                    const p = picked(), s = totals();
                    $('stSel').hidden = !p.length;
                    $('selN').textContent = p.length + ' payment' + (p.length === 1 ? '' : 's'); $('selT').textContent = inr(s.t);
                    $('selSplit').textContent = 'Cash ' + inr(s.c) + ' · Online ' + inr(s.o) + (s.x ? ' · Other ' + inr(s.x) : '');
                };
                document.addEventListener('change', e => { if (e.target.classList.contains('pk')) upd(); });
                $('ckAll').addEventListener('change', e => {   // only the rows the list search is showing
                    payDT.rows({ search: 'applied' }).nodes().toArray().forEach(tr => { const c = tr.querySelector('.pk'); if (c) c.checked = e.target.checked; });
                    upd();
                });
                $('selClear').addEventListener('click', () => { document.querySelectorAll('.pk, #ckAll').forEach(c => c.checked = false); upd(); });
                $('selGo').addEventListener('click', () => {
                    const p = picked(), s = totals();
                    $('nIds').value = p.map(c => c.value).join(',');
                    $('nTot').textContent = inr(s.t); $('nCash').textContent = inr(s.c); $('nOn').textContent = inr(s.o);
                    $('nCount').textContent = p.length + ' payment' + (p.length === 1 ? '' : 's') + (s.x ? ' · ' + inr(s.x) + ' in other modes is counted in the total only' : '');
                    bootstrap.Modal.getOrCreateInstance($('newModal')).show();
                });
                $('newForm').addEventListener('submit', () => { $('nGo').disabled = true; $('nGo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…'; });
            }

            // settlement details
            document.addEventListener('click', e => {
                const b = e.target.closest('.js-view'); if (!b) return;
                const id = b.dataset.id;
                $('vTitle').textContent = 'Settlement #' + id; $('vPrint').href = 'print_settlement.php?settlement_id=' + id;
                $('vBody').innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span><div class="ui-sub mt-2">Loading…</div></div>';
                bootstrap.Modal.getOrCreateInstance($('viewModal')).show();
                fetch('settlement.php?ajax=details&id=' + encodeURIComponent(id), { credentials: 'same-origin' }).then(r => r.json()).then(d => {
                    if (!d.ok) { $('vBody').innerHTML = '<div class="rm-empty py-4">' + esc(d.message) + '</div>'; return; }
                    const s = d.settlement;
                    $('vBody').innerHTML = `<div class="st-kv"><div><span>Date</span><b>${esc(day(s.settlement_date))}</b></div><div><span>Total</span><b>${inr(s.total_amount)}</b></div>
                        <div><span>Cash · Online</span><b>${inr(s.cash_amount)} · ${inr(s.online_amount)}</b></div><div><span>Settled by</span><b>${esc(s.settled_by_name)}</b></div></div>
                        ${s.notes ? `<p class="ui-sub mb-3"><b>Notes:</b> ${esc(s.notes)}</p>` : ''}
                        <div class="table-responsive"><table class="ui-t"><thead><tr><th>Payment</th><th>Collected</th><th>Payer</th><th>For</th><th class="num">Amount</th><th>Mode / transaction</th><th>Collected by</th></tr></thead><tbody>
                        ${d.payments.map(p => `<tr><td>#${p.id}<div class="meta">${esc(p.fee_category || '')}${p.order_number ? ' · e-Mart ' + esc(p.order_number) : ''}</div></td><td>${esc(day(p.collection_date))}</td>
                            <td>${esc(p.payer || '—')}<div class="meta">${esc(p.student_id)}${p.class ? ' · ' + esc(p.class) : ''}</div></td><td>${esc(((p.month || '') + ' ' + (p.academic_year || '')).trim())}</td>
                            <td class="num">${inr(p.amount)}</td><td>${esc(p.payment_type ? p.payment_type[0].toUpperCase() + p.payment_type.slice(1) : '—')}${p.transaction_id ? `<div><span class="st-id" title="Click to copy">${esc(p.transaction_id)}</span></div>` : ''}</td>
                            <td>${esc(p.collector || '')}</td></tr>`).join('') || '<tr><td colspan="7"><div class="rm-empty">No payments in this settlement.</div></td></tr>'}
                        </tbody><tfoot><tr><th colspan="4">${d.payments.length} payment${d.payments.length === 1 ? '' : 's'}</th><th class="num">${inr(d.payments.reduce((a, p) => a + (+p.amount || 0), 0))}</th><th colspan="2"></th></tr></tfoot></table></div>`;
                }).catch(() => $('vBody').innerHTML = '<div class="rm-empty py-4">Could not load the settlement. Please try again.</div>');
            });
        })();
    </script>
</body>

</html>
