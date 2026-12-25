<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Gems Mart orders (orders + order_items, placed in gems-mart.php).
 * Everyone sees their own orders; Admin sees everyone's and moves each item along:
 * Pending -> Shipped -> Delivered, or Refunded (refunded gems go back to the balance, see gems_util.php).
 * Delivered and Refunded are final.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
const MO_STATUSES = ['Pending', 'Shipped', 'Delivered', 'Refunded'];
const MO_FINAL = ['Delivered', 'Refunded'];

function mo_back(string $kind, string $msg): void
{
    $_SESSION['mo_flash'] = [$kind, $msg];
    $qs = $_POST['back'] ?? '';
    header('Location: my-orders.php' . (preg_match('/^[\w=&%.\-+]*$/', $qs) && $qs !== '' ? '?' . $qs : ''));
    exit;
}

/* ---------- Admin: update one item ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['entry_id'])) {
    if (!$isAdmin) mo_back('danger', 'Only admins can update orders.');
    $entryId = (int) $_POST['entry_id'];
    $status = (string) ($_POST['status'] ?? '');
    $remarks = trim((string) ($_POST['remarks'] ?? ''));
    if (!in_array($status, MO_STATUSES, true)) mo_back('danger', 'Choose a valid status.');
    if ($status === 'Refunded' && $remarks === '') mo_back('danger', 'Please add a remark saying why the order is refunded.');

    $r = pg_query_params($con, "
        SELECT oi.id, oi.order_id, oi.status, oi.quantity, oi.product_points, o.order_by, o.order_date,
               p.name, p.price, m.fullname, m.email
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN products p ON p.id = oi.product_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = o.order_by
        WHERE oi.id = $1", [$entryId]);
    $it = $r ? pg_fetch_assoc($r) : null;
    if (!$it) mo_back('danger', 'That order item was not found.');
    if (in_array($it['status'], MO_FINAL, true)) mo_back('warning', 'This item is already ' . strtolower($it['status']) . ' and cannot be changed.');
    if ($status === ($it['status'] ?: 'Pending') && $remarks === '') mo_back('warning', 'Nothing was changed.');
    if ($status === 'Pending' && ($it['status'] ?? '') === 'Shipped') mo_back('warning', 'A shipped item cannot go back to Pending.');

    $now = date('Y-m-d H:i:s');
    $u = pg_query_params($con, "UPDATE order_items SET status = $1, remarks = $2, updated_by = $3, updated_on = $4
                                WHERE id = $5 AND (status IS NULL OR status NOT IN ('Delivered', 'Refunded'))",
        [$status, $remarks !== '' ? $remarks : null, $associatenumber, $now, $entryId]);
    if (!$u || pg_affected_rows($u) !== 1) mo_back('danger', 'The order could not be updated. Please try again.');

    $mailed = false;
    if (!empty($it['email'])) {
        try {
            sendEmail("redeem_update", [
                "fullname" => $it['fullname'],
                "orderId" => $it['order_id'] . '/' . $it['id'],
                "status" => $status,
                "remarks" => $remarks,
                "quantity" => $it['quantity'],
                "price" => $it['price'],
                "name" => $it['name'],
                "orderDate" => date("d/m/Y g:i a", strtotime($it['order_date'])),
                "updated_on" => date("d/m/Y g:i a", strtotime($now)),
            ], $it['email']);
            $mailed = true;
        } catch (Throwable $t) {
            error_log('my-orders email: ' . $t->getMessage());
        }
    }
    mo_back('success', 'Order ' . $it['order_id'] . '/' . $it['id'] . ' is now ' . $status . '.' . ($mailed ? ' ' . $it['fullname'] . ' has been emailed.' : ''));
}

$flash = $_SESSION['mo_flash'] ?? null;
unset($_SESSION['mo_flash']);

/* ---------- Data ---------- */
$thisYear = (int) date('Y');
$yearParam = $_GET['year'] ?? (string) $thisYear;
$year = $yearParam === 'all' ? null : (int) $yearParam;
if ($year !== null && ($year < 2000 || $year > $thisYear + 1)) $year = $thisYear;

$params = [];
$where = [];
if ($year !== null) {
    $params[] = $year;
    $where[] = "EXTRACT(YEAR FROM o.order_date) = $" . count($params);
}
if (!$isAdmin) {
    $params[] = $associatenumber;
    $where[] = "o.order_by = $" . count($params);
}
$res = pg_query_params($con, "
    SELECT o.id AS order_id, o.order_date, o.order_by, m.fullname AS associate_name,
           oi.id, oi.product_id, oi.quantity, oi.product_points, COALESCE(oi.status, 'Pending') AS status,
           oi.remarks, oi.updated_on, oi.updated_by, up.fullname AS updated_by_name,
           p.name AS product_name, p.image_url
    FROM orders o
    JOIN order_items oi ON oi.order_id = o.id
    JOIN products p ON p.id = oi.product_id
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = o.order_by
    LEFT JOIN rssimyaccount_members up ON up.associatenumber = oi.updated_by
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY o.order_date DESC, oi.id", $params);
if (!$res) {
    // products.image_url may not exist on every copy of the database
    $res = pg_query_params($con, "
        SELECT o.id AS order_id, o.order_date, o.order_by, m.fullname AS associate_name,
               oi.id, oi.product_id, oi.quantity, oi.product_points, COALESCE(oi.status, 'Pending') AS status,
               oi.remarks, oi.updated_on, oi.updated_by, up.fullname AS updated_by_name,
               p.name AS product_name, NULL AS image_url
        FROM orders o
        JOIN order_items oi ON oi.order_id = o.id
        JOIN products p ON p.id = oi.product_id
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = o.order_by
        LEFT JOIN rssimyaccount_members up ON up.associatenumber = oi.updated_by
        " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
        ORDER BY o.order_date DESC, oi.id", $params);
}
$items = $res ? (pg_fetch_all($res) ?: []) : [];

// Group into orders
$orders = [];
$st = ['orders' => 0, 'items' => 0, 'gems' => 0, 'open' => 0, 'Pending' => 0, 'Shipped' => 0, 'Delivered' => 0, 'Refunded' => 0];
foreach ($items as $it) {
    $oid = $it['order_id'];
    if (!isset($orders[$oid])) {
        $orders[$oid] = ['id' => (int) $oid, 'date' => $it['order_date'], 'by' => $it['order_by'], 'name' => $it['associate_name'] ?: $it['order_by'], 'items' => [], 'gems' => 0, 'open' => 0];
        $st['orders']++;
    }
    $orders[$oid]['items'][] = $it;
    $st['items']++;
    $st[$it['status']] = ($st[$it['status']] ?? 0) + 1;
    if ($it['status'] !== 'Refunded') {
        $orders[$oid]['gems'] += (float) $it['product_points'];
        $st['gems'] += (float) $it['product_points'];
    }
    if (!in_array($it['status'], MO_FINAL, true)) {
        $orders[$oid]['open']++;
        $st['open']++;
    }
}
$orders = array_values($orders);

$pill = fn($s) => '<span class="rm-pill ' . (['Pending' => 'wait', 'Shipped' => 'info', 'Delivered' => 'ok', 'Refunded' => 'muted'][$s] ?? 'muted') . '">'
    . '<i class="bi ' . (['Pending' => 'bi-hourglass-split', 'Shipped' => 'bi-truck', 'Delivered' => 'bi-check2-circle', 'Refunded' => 'bi-arrow-counterclockwise'][$s] ?? 'bi-dot') . '"></i> ' . $s . '</span>';
$num = fn($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
$backQs = http_build_query(array_intersect_key($_GET, ['year' => 1]));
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
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .mo-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
        .mo-bar .form-control { flex: 1 1 220px; max-width: 360px; }
        .mo-bar .form-select { width: auto; }
        .mo-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .mo-chip { border: 1px solid var(--rm-line); background: #fff; border-radius: 999px; padding: 4px 12px; font-size: .84rem; color: var(--rm-ink); }
        .mo-chip.on { background: var(--rm-brand-soft); border-color: #cfdcf8; color: var(--rm-brand); font-weight: 600; }
        .mo-chip b { font-weight: 600; color: var(--rm-sub); margin-left: 4px; }
        .mo-order { border: 1px solid var(--rm-line); border-radius: var(--rm-radius, 12px); background: #fff; margin-bottom: 12px; }
        .mo-oh { display: flex; flex-wrap: wrap; gap: 6px 16px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
        .mo-oh .no { font-weight: 700; }
        .mo-oh .meta { color: var(--rm-sub); font-size: .86rem; }
        .mo-oh .tot { margin-left: auto; font-weight: 600; white-space: nowrap; }
        .mo-item { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: center; padding: 12px 16px; }
        .mo-item + .mo-item { border-top: 1px dashed var(--rm-line); }
        .mo-img { width: 46px; height: 46px; border-radius: 10px; background: #f3f5f9; display: flex; align-items: center; justify-content: center; color: var(--rm-sub); overflow: hidden; flex: none; }
        .mo-img img { width: 100%; height: 100%; object-fit: cover; }
        .mo-what { flex: 1 1 220px; min-width: 0; }
        .mo-what .t { font-weight: 600; }
        .mo-what .s { color: var(--rm-sub); font-size: .84rem; }
        .mo-gems { white-space: nowrap; font-weight: 600; min-width: 90px; text-align: right; }
        .mo-gems.off { text-decoration: line-through; color: var(--rm-sub); font-weight: 400; }
        .mo-steps { display: flex; align-items: center; gap: 4px; font-size: .72rem; color: var(--rm-sub); min-width: 190px; }
        .mo-steps span { display: flex; align-items: center; gap: 4px; }
        .mo-steps i.dot { width: 9px; height: 9px; border-radius: 50%; background: #dfe4ec; display: inline-block; }
        .mo-steps span.done i.dot { background: var(--rm-ok); }
        .mo-steps span.done { color: var(--rm-ink); }
        .mo-steps em { flex: 0 0 14px; height: 2px; background: #dfe4ec; }
        .mo-steps em.done { background: var(--rm-ok); }
        .mo-note { width: 100%; font-size: .84rem; color: var(--rm-sub); padding-left: 62px; }
        .mo-note b { color: var(--rm-ink); font-weight: 600; }
        .gem { color: #7c4dff; }
        @media (max-width: 575px) { .mo-note { padding-left: 0; } .mo-steps { min-width: 0; } }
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
            <?php if ($flash): ?>
                <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-bag"></i><div class="k"><?= $isAdmin ? 'Orders' : 'Your orders' ?></div><div class="v"><?= (int) $st['orders'] ?></div><div class="n"><?= (int) $st['items'] ?> item<?= $st['items'] == 1 ? '' : 's' ?> · <?= $year ? $year : 'all years' ?></div></div>
                <div class="rm-stat"><i class="bi bi-gem"></i><div class="k">Gems spent</div><div class="v"><?= $num($st['gems']) ?></div><div class="n">Refunded items not counted</div></div>
                <div class="rm-stat <?= $isAdmin && $st['open'] ? 'hl' : '' ?>"><i class="bi bi-hourglass-split"></i><div class="k"><?= $isAdmin ? 'Waiting for action' : 'On the way' ?></div><div class="v"><?= (int) $st['open'] ?></div><div class="n"><?= (int) $st['Pending'] ?> pending · <?= (int) $st['Shipped'] ?> shipped</div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Delivered</div><div class="v"><?= (int) $st['Delivered'] ?></div><div class="n"><?= (int) $st['Refunded'] ?> refunded</div></div>
            </div>

            <div class="card">
                <div class="card-body pt-3">
                    <div class="mo-bar">
                        <input type="search" class="form-control" id="q" placeholder="<?= $isAdmin ? 'Search order no., name, ID or product' : 'Search order no. or product' ?>" autocomplete="off">
                        <form method="get" class="d-flex gap-2 align-items-center">
                            <select name="year" class="form-select" onchange="this.form.submit()" aria-label="Year">
                                <?php for ($y = $thisYear; $y >= $thisYear - 4; $y--): ?>
                                    <option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option>
                                <?php endfor; ?>
                                <option value="all" <?= $year === null ? 'selected' : '' ?>>All years</option>
                            </select>
                        </form>
                        <a href="gems-mart.php" class="btn btn-light ms-auto"><i class="bi bi-shop"></i> Gems Mart</a>
                    </div>
                    <div class="mo-chips mb-3" id="chips">
                        <?php foreach (['all' => 'All', 'open' => $isAdmin ? 'Needs action' : 'On the way', 'Pending' => 'Pending', 'Shipped' => 'Shipped', 'Delivered' => 'Delivered', 'Refunded' => 'Refunded'] as $k => $label):
                            $n = $k === 'all' ? $st['items'] : ($k === 'open' ? $st['open'] : ($st[$k] ?? 0)); ?>
                            <button type="button" class="mo-chip <?= $k === 'all' ? 'on' : '' ?>" data-f="<?= $k ?>"><?= $h($label) ?><b><?= (int) $n ?></b></button>
                        <?php endforeach; ?>
                    </div>

                    <div id="list">
                        <?php foreach ($orders as $o):
                            $search = mb_strtolower($o['id'] . ' ' . $o['name'] . ' ' . $o['by'] . ' ' . implode(' ', array_map(fn($i) => $i['order_id'] . '/' . $i['id'] . ' ' . $i['product_name'], $o['items']))); ?>
                            <div class="mo-order" data-search="<?= $h($search) ?>">
                                <div class="mo-oh">
                                    <span class="no">Order #<?= (int) $o['id'] ?></span>
                                    <span class="meta"><i class="bi bi-calendar3"></i> <?= $h(date('d M Y, g:i a', strtotime($o['date']))) ?></span>
                                    <?php if ($isAdmin): ?><span class="meta"><i class="bi bi-person"></i> <?= $h($o['name']) ?> (<?= $h($o['by']) ?>)</span><?php endif; ?>
                                    <span class="tot"><i class="bi bi-gem gem"></i> <?= $num($o['gems']) ?> gems</span>
                                </div>
                                <?php foreach ($o['items'] as $it):
                                    $s = $it['status'];
                                    $final = in_array($s, MO_FINAL, true);
                                    $lvl = ['Pending' => 1, 'Shipped' => 2, 'Delivered' => 3][$s] ?? 0; ?>
                                    <div class="mo-item" data-status="<?= $h($s) ?>" data-open="<?= $final ? 0 : 1 ?>">
                                        <div class="mo-img"><?php if (!empty($it['image_url'])): ?><img src="<?= $h($it['image_url']) ?>" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-box-seam'}))"><?php else: ?><i class="bi bi-box-seam"></i><?php endif; ?></div>
                                        <div class="mo-what">
                                            <div class="t"><?= $h($it['product_name']) ?></div>
                                            <div class="s">Item <?= (int) $it['order_id'] ?>/<?= (int) $it['id'] ?> · Qty <?= (int) $it['quantity'] ?></div>
                                        </div>
                                        <?php if ($s === 'Refunded'): ?>
                                            <div class="mo-steps"><?= $pill($s) ?></div>
                                        <?php else: ?>
                                            <div class="mo-steps" aria-label="Status: <?= $h($s) ?>">
                                                <span class="<?= $lvl >= 1 ? 'done' : '' ?>"><i class="dot"></i>Placed</span><em class="<?= $lvl >= 2 ? 'done' : '' ?>"></em>
                                                <span class="<?= $lvl >= 2 ? 'done' : '' ?>"><i class="dot"></i>Shipped</span><em class="<?= $lvl >= 3 ? 'done' : '' ?>"></em>
                                                <span class="<?= $lvl >= 3 ? 'done' : '' ?>"><i class="dot"></i>Delivered</span>
                                            </div>
                                        <?php endif; ?>
                                        <div class="mo-gems <?= $s === 'Refunded' ? 'off' : '' ?>"><i class="bi bi-gem gem"></i> <?= $num($it['product_points']) ?></div>
                                        <?php if ($isAdmin): ?>
                                            <div>
                                                <?php if ($final): ?>
                                                    <span class="small text-muted"><i class="bi bi-lock"></i> Closed</span>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-sm btn-outline-primary" data-upd="<?= (int) $it['id'] ?>"
                                                        data-label="<?= $h($it['order_id'] . '/' . $it['id'] . ' · ' . $it['product_name'] . ' · ' . $o['name']) ?>"
                                                        data-status="<?= $h($s) ?>" data-remarks="<?= $h($it['remarks']) ?>"><i class="bi bi-pencil-square"></i> Update</button>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($it['remarks']) || !empty($it['updated_on'])): ?>
                                            <div class="mo-note">
                                                <?php if (!empty($it['remarks'])): ?><b>Note:</b> <?= $h($it['remarks']) ?><?php endif; ?>
                                                <?php if (!empty($it['updated_on'])): ?><span class="ms-1">· Updated <?= $h(date('d M Y, g:i a', strtotime($it['updated_on']))) ?><?= $it['updated_by'] ? ' by ' . $h($it['updated_by_name'] ?: $it['updated_by']) : '' ?></span><?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="rm-empty" id="empty" <?= $orders ? 'hidden' : '' ?>>
                        <i class="bi bi-bag"></i>
                        <span id="emptyText"><?= $orders ? 'No orders match.' : ($isAdmin ? 'No orders in ' . ($year ?: 'any year') . '.' : 'You have not ordered anything' . ($year ? ' in ' . $year : '') . ' yet.') ?></span>
                        <?php if (!$orders && !$isAdmin): ?><div class="mt-2"><a href="gems-mart.php" class="btn btn-primary btn-sm">Visit Gems Mart</a></div><?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <!-- Update an item -->
        <div class="modal fade" id="updModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" class="modal-content" id="updForm">
                    <div class="modal-header">
                        <h5 class="modal-title">Update order item</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="entry_id" id="uId">
                        <input type="hidden" name="back" value="<?= $h($backQs) ?>">
                        <div class="small text-muted mb-3" id="uLabel"></div>
                        <label class="form-label">Status</label>
                        <div class="d-flex flex-wrap gap-2 mb-3" id="uStatus">
                            <?php foreach (MO_STATUSES as $s): ?>
                                <input type="radio" class="btn-check" name="status" id="us<?= $s ?>" value="<?= $s ?>">
                                <label class="btn btn-sm btn-outline-primary" for="us<?= $s ?>"><?= $s ?></label>
                            <?php endforeach; ?>
                        </div>
                        <label class="form-label" for="uRemarks">Note for the associate <span class="text-muted small" id="uReq">(optional)</span></label>
                        <textarea name="remarks" id="uRemarks" class="form-control" rows="3" maxlength="500" placeholder="e.g. Courier name and tracking number"></textarea>
                        <div class="form-text" id="uHint">The associate gets an email with the new status and your note.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button class="btn btn-primary" id="uSave">Save and email</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const q = document.getElementById('q'), chips = document.getElementById('chips');
            let f = 'all';

            function apply() {
                const words = q.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
                let shown = 0;
                document.querySelectorAll('.mo-order').forEach(o => {
                    const textOk = words.every(w => o.dataset.search.includes(w));
                    let any = 0;
                    o.querySelectorAll('.mo-item').forEach(it => {
                        const ok = textOk && (f === 'all' || (f === 'open' ? it.dataset.open === '1' : it.dataset.status === f));
                        it.hidden = !ok;
                        any += ok;
                    });
                    o.hidden = !any;
                    shown += any ? 1 : 0;
                });
                const total = document.querySelectorAll('.mo-order').length;
                document.getElementById('empty').hidden = shown > 0 || total === 0;
                if (total) document.getElementById('emptyText').textContent = 'No orders match.';
            }
            q.addEventListener('input', apply);
            chips.addEventListener('click', e => {
                const b = e.target.closest('[data-f]');
                if (!b) return;
                f = b.dataset.f;
                chips.querySelectorAll('.mo-chip').forEach(c => c.classList.toggle('on', c === b));
                apply();
            });

            const modalEl = document.getElementById('updModal');
            if (!modalEl) return;
            const modal = new bootstrap.Modal(modalEl);
            const order = ['Pending', 'Shipped', 'Delivered'];

            function rules() {
                const v = (document.querySelector('#uStatus input:checked') || {}).value;
                const refund = v === 'Refunded';
                document.getElementById('uRemarks').required = refund;
                document.getElementById('uReq').textContent = refund ? '(required)' : '(optional)';
                document.getElementById('uHint').textContent = refund ? 'The gems go back to the associate\'s balance. Delivered and Refunded cannot be changed later.' :
                    v === 'Delivered' ? 'Delivered is final and cannot be changed later. The associate gets an email.' : 'The associate gets an email with the new status and your note.';
            }
            document.getElementById('uStatus').addEventListener('change', rules);
            document.getElementById('list').addEventListener('click', e => {
                const b = e.target.closest('[data-upd]');
                if (!b) return;
                document.getElementById('uId').value = b.dataset.upd;
                document.getElementById('uLabel').textContent = b.dataset.label;
                document.getElementById('uRemarks').value = b.dataset.remarks || '';
                const cur = b.dataset.status;
                // A status cannot go backwards (e.g. Shipped back to Pending)
                document.querySelectorAll('#uStatus input').forEach(r => {
                    r.disabled = order.includes(r.value) && order.indexOf(r.value) < order.indexOf(cur);
                    r.checked = r.value === cur;
                });
                rules();
                modal.show();
            });
            document.getElementById('updForm').addEventListener('submit', e => {
                const v = (document.querySelector('#uStatus input:checked') || {}).value;
                if ((v === 'Delivered' || v === 'Refunded') && !confirm('Mark this item as ' + v + '? This cannot be changed later.')) {
                    e.preventDefault();
                    return;
                }
                const s = document.getElementById('uSave');
                s.disabled = true;
                s.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
        })();
    </script>
</body>

</html>
