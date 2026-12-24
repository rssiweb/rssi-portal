<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    header("Location: books.php");
    exit;
}

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$money = fn($n) => '₹' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2);
$isAdmin = ($role === 'Admin');

/* ------------------------------------------------------------ academic year (April–March) */
$curStart = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0);
$current_academic_year = $curStart . '-' . ($curStart + 1);
$academic_years = [];
for ($y = $curStart + 1; $y >= $curStart - 4; $y--) $academic_years[] = $y . '-' . ($y + 1);
$selected_academic_year = $_GET['academic_year'] ?? $_POST['academic_year'] ?? $current_academic_year;
if (!preg_match('/^(\d{4})-(\d{4})$/', $selected_academic_year, $ym) || (int)$ym[2] !== (int)$ym[1] + 1) $selected_academic_year = $current_academic_year;
[$ys, $ye] = array_map('intval', explode('-', $selected_academic_year));
$yStart = "$ys-04-01";
$yEnd = "$ye-03-31";

function bo_back($msg, $ok = true)
{
    $_SESSION[$ok ? 'message' : 'error'] = $msg;
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: book_orders.php' . ($qs ? '?' . $qs : ''));
    exit;
}

/* ------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $oid = (int)($_POST['order_id'] ?? 0);

    if (isset($_POST['issue_book'])) {
        $due = (string)($_POST['due_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < date('Y-m-d')) bo_back('Choose a due date from today onwards.', false);
        $r = pg_query_params($con, "UPDATE book_orders SET status = 'issued', issued_by = $1, issue_date = NOW(), due_date = $2 WHERE order_id = $3 AND status = 'pending' RETURNING order_id", [$fullname, $due, $oid]);
        bo_back($r && pg_num_rows($r) ? "Order #$oid issued. Due back on " . date('d M Y', strtotime($due)) . '.' : 'This order was already handled.', $r && pg_num_rows($r));
    }

    if (isset($_POST['return_book'])) {
        $fine = trim((string)($_POST['fine_amount'] ?? '0'));
        if ($fine === '') $fine = '0';
        if (!is_numeric($fine) || (float)$fine < 0) bo_back('Fine must be 0 or more.', false);
        pg_query($con, 'BEGIN');
        $r = pg_query_params($con, "UPDATE book_orders SET status = 'returned', return_date = NOW(), fine_amount = $1, fine_settled = false WHERE order_id = $2 AND status = 'issued' RETURNING book_id", [(float)$fine, $oid]);
        if (!$r || !pg_num_rows($r)) { pg_query($con, 'ROLLBACK'); bo_back('This order was already returned.', false); }
        pg_query_params($con, "UPDATE books SET available_copies = LEAST(available_copies + 1, total_copies) WHERE book_id = $1", [pg_fetch_result($r, 0, 0)]);
        pg_query($con, 'COMMIT');
        bo_back("Order #$oid returned" . ((float)$fine > 0 ? ' with a fine of ' . $money($fine) : '') . '.');
    }

    if (isset($_POST['settle_fines'])) {
        if (!$isAdmin) bo_back('Only an Admin can settle fines.', false);
        $sd = (string)($_POST['settlement_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd) || $sd < $yStart || $sd > $yEnd) bo_back("Settlement date must be between " . date('d M Y', strtotime($yStart)) . ' and ' . date('d M Y', strtotime($yEnd)) . '.', false);
        pg_query($con, 'BEGIN');
        $u = pg_query_params($con, "UPDATE book_orders SET fine_settled = true
            WHERE status = 'returned' AND fine_amount > 0 AND (fine_settled IS NULL OR fine_settled = false) AND return_date BETWEEN $1 AND $2 RETURNING fine_amount", [$yStart, $yEnd]);
        $n = $u ? pg_num_rows($u) : 0;
        $sum = 0.0;
        while ($u && ($row = pg_fetch_row($u))) $sum += (float)$row[0];
        if ($n === 0) { pg_query($con, 'ROLLBACK'); bo_back("No unsettled fines in $selected_academic_year.", false); }
        $ok = pg_query_params($con, "INSERT INTO fine_settlements (settlement_date, amount, settled_by, notes, fine_count, academic_year) VALUES ($1, $2, $3, $4, $5, $6)",
            [$sd, $sum, $fullname, trim((string)($_POST['settlement_notes'] ?? '')), $n, $selected_academic_year]);
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        bo_back($ok ? "Settled " . $money($sum) . " from $n fine" . ($n === 1 ? '' : 's') . " for $selected_academic_year." : 'Could not record the settlement.', (bool)$ok);
    }
    bo_back('Nothing to do.', false);
}

/* ------------------------------------------------------------ data */
$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

$selected_status = in_array($_GET['status'] ?? '', ['pending', 'issued', 'overdue', 'returned'], true) ? $_GET['status'] : '';
$search = trim((string)($_GET['search'] ?? ''));

$inYear = "(o.issue_date BETWEEN $1 AND $2 OR (o.issue_date IS NULL AND o.order_date::date BETWEEN $1 AND $2))";
$params = [$yStart, $yEnd];
$extra = '';
if ($search !== '') {
    $params[] = '%' . $search . '%';
    $extra = " AND (b.title ILIKE $3 OR b.author ILIKE $3 OR o.user_id ILIKE $3 OR s.studentname ILIKE $3 OR m.fullname ILIKE $3)";
}
$orders = pg_fetch_all(pg_query_params($con, "SELECT o.*, b.title, b.author, b.isbn, b.publisher, b.category,
        CASE WHEN o.user_type = 'student' THEN s.studentname ELSE m.fullname END AS user_name,
        CASE WHEN o.user_type = 'student' THEN s.emailaddress ELSE m.email END AS user_email,
        CASE WHEN o.user_type = 'student' THEN s.contact ELSE m.phone END AS user_mobile,
        CASE WHEN o.user_type = 'student' THEN s.class ELSE m.position END AS user_details,
        ob.fullname AS ordered_by_name
    FROM book_orders o
    JOIN books b ON o.book_id = b.book_id
    LEFT JOIN rssimyprofile_student s ON o.user_type = 'student' AND s.student_id = o.user_id
    LEFT JOIN rssimyaccount_members m ON o.user_type <> 'student' AND m.associatenumber = o.user_id
    LEFT JOIN rssimyaccount_members ob ON ob.associatenumber = o.ordered_by
    WHERE $inYear $extra
    ORDER BY CASE o.status WHEN 'pending' THEN 1 WHEN 'issued' THEN 2 ELSE 3 END, o.order_date DESC", $params)) ?: [];

$today = date('Y-m-d');
$count = ['' => count($orders), 'pending' => 0, 'issued' => 0, 'overdue' => 0, 'returned' => 0];
foreach ($orders as &$o) {
    $o['overdue'] = $o['status'] === 'issued' && $o['due_date'] && $o['due_date'] < $today;
    if (isset($count[$o['status']])) $count[$o['status']]++;
    if ($o['overdue']) $count['overdue']++;
}
unset($o);
$shown = array_values(array_filter($orders, fn($o) => $selected_status === '' || ($selected_status === 'overdue' ? $o['overdue'] : $o['status'] === $selected_status)));

$fines = pg_fetch_assoc(pg_query_params($con, "SELECT COALESCE(SUM(fine_amount), 0) AS due, COUNT(*) AS n FROM book_orders
    WHERE status = 'returned' AND fine_amount > 0 AND (fine_settled IS NULL OR fine_settled = false) AND return_date BETWEEN $1 AND $2", [$yStart, $yEnd]));
$last_settlement = pg_fetch_assoc(pg_query($con, "SELECT * FROM fine_settlements ORDER BY settlement_id DESC LIMIT 1"));
$settlements = pg_fetch_all(pg_query_params($con, "SELECT * FROM fine_settlements WHERE settlement_date BETWEEN $1 AND $2 ORDER BY settlement_id DESC", [$yStart, $yEnd])) ?: [];

$qs = fn($extra) => '?' . http_build_query(array_filter(array_merge(['academic_year' => $selected_academic_year, 'status' => $selected_status, 'search' => $search], $extra), fn($v) => $v !== ''));
$d = fn($v, $f = 'd M Y') => $v ? date($f, strtotime($v)) : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .bo-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .bo-bar .form-select, .bo-bar .form-control { width: auto; }
        .bo-seg { display: inline-flex; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 3px; flex-wrap: wrap; }
        .bo-seg a { padding: 5px 12px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: #5f6368; text-decoration: none; }
        .bo-seg a.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .bo-seg a .n { color: #9aa0a6; font-weight: 500; margin-left: 3px; }
        .bo-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 6px 18px; }
        .bo-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .bo-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .bo-t td { padding: 11px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .bo-t tr:last-child td { border-bottom: 0; }
        .bo-t .b { font-weight: 600; }
        .bo-dates { font-size: .8rem; color: var(--rm-sub); white-space: nowrap; line-height: 1.55; }
        .bo-dates b { color: #374151; font-weight: 600; }
        .bo-acts { display: flex; gap: 6px; justify-content: flex-end; white-space: nowrap; }
        .bo-icon { width: 32px; height: 31px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; }
        .bo-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .bo-late { color: var(--rm-bad); font-weight: 600; font-size: .78rem; }
        .bo-dl { display: grid; grid-template-columns: 120px 1fr; gap: 6px 12px; font-size: .9rem; margin: 0; }
        .bo-dl dt { color: var(--rm-sub); font-weight: 500; }
        .bo-dl dd { margin: 0; }
        .bo-sum { background: var(--rm-soft); border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px 12px; margin-bottom: 14px; font-size: .9rem; }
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
            <?php if ($message): ?><div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check2-circle"></i> <?= $h($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle"></i> <?= $h($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat <?= $count['pending'] ? 'hl' : '' ?>"><i class="bi bi-hourglass-split"></i><div class="k">To issue</div><div class="v"><?= $count['pending'] ?></div><div class="n">Orders waiting</div></div>
                <div class="rm-stat"><i class="bi bi-arrow-up-right-square"></i><div class="k">With readers</div><div class="v"><?= $count['issued'] ?></div><div class="n"><?= $count['overdue'] ? '<span class="bo-late">' . $count['overdue'] . ' overdue</span>' : 'None overdue' ?></div></div>
                <div class="rm-stat"><i class="bi bi-arrow-return-left"></i><div class="k">Returned</div><div class="v"><?= $count['returned'] ?></div><div class="n">In <?= $h($selected_academic_year) ?></div></div>
                <div class="rm-stat"><i class="bi bi-cash-coin"></i><div class="k">Fines to settle</div><div class="v"><?= $money($fines['due']) ?></div><div class="n"><?= (int)$fines['n'] ?> fine<?= (int)$fines['n'] === 1 ? '' : 's' ?><?= $last_settlement ? ' · last settled ' . $h($d($last_settlement['settlement_date'])) : '' ?></div></div>
            </div>

            <form method="GET" class="bo-bar">
                <select name="academic_year" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Academic year">
                    <?php foreach ($academic_years as $y): ?><option value="<?= $y ?>" <?= $y === $selected_academic_year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                </select>
                <nav class="bo-seg">
                    <?php foreach (['' => 'All', 'pending' => 'To issue', 'issued' => 'Issued', 'overdue' => 'Overdue', 'returned' => 'Returned'] as $k => $label): ?>
                        <a href="<?= $h($qs(['status' => $k])) ?>" class="<?= $selected_status === $k ? 'on' : '' ?>"><?= $label ?><span class="n"><?= $count[$k] ?></span></a>
                    <?php endforeach; ?>
                </nav>
                <?php if ($selected_status !== ''): ?><input type="hidden" name="status" value="<?= $h($selected_status) ?>"><?php endif; ?>
                <input type="search" name="search" class="form-control form-control-sm" style="min-width:220px" placeholder="Book, author, name or ID…" value="<?= $h($search) ?>">
                <div class="ms-auto d-flex gap-2">
                    <a href="books.php" class="btn btn-light btn-sm"><i class="bi bi-book"></i> Catalogue</a>
                    <button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#historyModal"><i class="bi bi-clock-history"></i> Settlements</button>
                    <?php if ($isAdmin): ?><button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#settleModal" <?= (float)$fines['due'] <= 0 ? 'disabled title="No fines to settle"' : '' ?>><i class="bi bi-cash-coin"></i> Settle fines</button><?php endif; ?>
                </div>
            </form>

            <div class="bo-card">
                <?php if (!$shown): ?>
                    <div class="rm-empty"><i class="bi bi-inbox"></i>No orders here<?= $search !== '' ? ' matching “' . $h($search) . '”' : '' ?>.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="bo-t">
                            <thead><tr><th>Book</th><th>Reader</th><th>Dates</th><th>Status</th><th class="text-end">Fine</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($shown as $o):
                                    $st = $o['status'];
                                    $daysLeft = $st === 'issued' && $o['due_date'] ? (int)floor((strtotime($o['due_date']) - strtotime($today)) / 86400) : null;
                                    $detail = [
                                        'order_id' => $o['order_id'], 'title' => $o['title'], 'author' => $o['author'], 'isbn' => $o['isbn'], 'publisher' => $o['publisher'], 'category' => $o['category'],
                                        'user' => $o['user_name'] ?: $o['user_id'], 'user_id' => $o['user_id'], 'type' => ucfirst((string)$o['user_type']), 'details' => $o['user_details'], 'email' => $o['user_email'], 'phone' => $o['user_mobile'],
                                        'ordered' => $d($o['order_date'], 'd M Y, g:i a'), 'ordered_by' => $o['ordered_by_name'] ?: $o['ordered_by'], 'issued' => $d($o['issue_date']), 'issued_by' => $o['issued_by'], 'due' => $d($o['due_date']), 'returned' => $d($o['return_date']),
                                        'fine' => (float)$o['fine_amount'] > 0 ? $money($o['fine_amount']) . ($o['fine_settled'] === 't' ? ' (settled)' : ' (not settled)') : '', 'status' => ucfirst($st),
                                    ]; ?>
                                    <tr>
                                        <td><div class="b"><?= $h($o['title']) ?></div><div class="rm-meta"><?= $h($o['author']) ?> · #<?= (int)$o['order_id'] ?></div></td>
                                        <td><div class="b"><?= $h($o['user_name'] ?: $o['user_id']) ?></div><div class="rm-meta"><?= $h(ucfirst((string)$o['user_type'])) ?><?= $o['user_details'] ? ' · ' . $h($o['user_details']) : '' ?><?= $o['user_mobile'] ? ' · ' . $h($o['user_mobile']) : '' ?></div></td>
                                        <td class="bo-dates">
                                            Ordered <b><?= $h($d($o['order_date'])) ?></b>
                                            <?php if ($o['issue_date']): ?><br>Issued <b><?= $h($d($o['issue_date'])) ?></b> · due <b><?= $h($d($o['due_date'])) ?></b><?php endif; ?>
                                            <?php if ($o['return_date']): ?><br>Returned <b><?= $h($d($o['return_date'])) ?></b><?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($st === 'pending'): ?><span class="rm-pill wait">To issue</span>
                                            <?php elseif ($st === 'issued'): ?><span class="rm-pill <?= $o['overdue'] ? 'bad' : 'info' ?>"><?= $o['overdue'] ? 'Overdue' : 'Issued' ?></span>
                                                <div class="rm-meta mt-1"><?= $daysLeft < 0 ? '<span class="bo-late">' . abs($daysLeft) . ' day' . (abs($daysLeft) === 1 ? '' : 's') . ' late</span>' : ($daysLeft === 0 ? 'Due today' : $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left') ?></div>
                                            <?php else: ?><span class="rm-pill ok">Returned</span><?php endif; ?>
                                        </td>
                                        <td class="text-end" style="white-space:nowrap">
                                            <?php if ((float)$o['fine_amount'] > 0): ?><?= $money($o['fine_amount']) ?><div class="rm-meta"><?= $o['fine_settled'] === 't' ? 'Settled' : 'Not settled' ?></div><?php else: ?><span class="rm-meta">—</span><?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="bo-acts">
                                                <?php if ($st === 'pending'): ?><button type="button" class="btn btn-primary btn-sm js-issue" data-id="<?= (int)$o['order_id'] ?>" data-title="<?= $h($o['title']) ?>" data-user="<?= $h($o['user_name'] ?: $o['user_id']) ?>">Issue</button>
                                                <?php elseif ($st === 'issued'): ?><button type="button" class="btn btn-light btn-sm js-return" data-id="<?= (int)$o['order_id'] ?>" data-title="<?= $h($o['title']) ?>" data-user="<?= $h($o['user_name'] ?: $o['user_id']) ?>" data-due="<?= $h($d($o['due_date'])) ?>" data-late="<?= $daysLeft !== null && $daysLeft < 0 ? abs($daysLeft) : 0 ?>">Return</button><?php endif; ?>
                                                <button type="button" class="bo-icon js-detail" title="Details" data-o="<?= $h(json_encode($detail)) ?>"><i class="bi bi-info-lg"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- Issue -->
    <div class="modal fade" id="issueModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Issue book</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="order_id" id="i_id">
                    <div class="bo-sum"><b id="i_title"></b><div class="rm-meta" id="i_user"></div></div>
                    <label class="form-label" for="i_due">Due back on *</label>
                    <input type="date" class="form-control" name="due_date" id="i_due" required min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+14 days')) ?>">
                    <div class="d-flex gap-2 mt-2"><?php foreach ([7, 14, 30] as $n): ?><button type="button" class="btn btn-light btn-sm js-due" data-d="<?= date('Y-m-d', strtotime("+$n days")) ?>"><?= $n ?> days</button><?php endforeach; ?></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button name="issue_book" value="1" class="btn btn-primary">Issue</button></div>
            </form>
        </div>
    </div>

    <!-- Return -->
    <div class="modal fade" id="returnModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Return book</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="order_id" id="r_id">
                    <div class="bo-sum"><b id="r_title"></b><div class="rm-meta" id="r_user"></div></div>
                    <label class="form-label" for="r_fine">Fine (₹)</label>
                    <input type="number" class="form-control" name="fine_amount" id="r_fine" min="0" step="0.01" value="0">
                    <div class="form-text">Leave 0 if there is no fine.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button name="return_book" value="1" class="btn btn-primary">Mark returned</button></div>
            </form>
        </div>
    </div>

    <!-- Details -->
    <div class="modal fade" id="detailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Order <span id="d_id"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body"><div class="row g-4"><div class="col-md-6"><p class="fw-semibold mb-2">Book</p><dl class="bo-dl" id="d_book"></dl></div><div class="col-md-6"><p class="fw-semibold mb-2">Reader</p><dl class="bo-dl" id="d_user"></dl></div><div class="col-12"><p class="fw-semibold mb-2">Timeline</p><dl class="bo-dl" id="d_time"></dl></div></div></div>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
        <!-- Settle fines -->
        <div class="modal fade" id="settleModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" class="modal-content">
                    <div class="modal-header"><h5 class="modal-title">Settle fines · <?= $h($selected_academic_year) ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="academic_year" value="<?= $h($selected_academic_year) ?>">
                        <div class="bo-sum"><span class="rm-meta">Unsettled fines from returns between <?= $h($d($yStart)) ?> and <?= $h($d($yEnd)) ?></span><div class="fs-4 fw-bold"><?= $money($fines['due']) ?> <span class="fs-6 fw-normal text-muted">from <?= (int)$fines['n'] ?> fine<?= (int)$fines['n'] === 1 ? '' : 's' ?></span></div></div>
                        <label class="form-label" for="s_date">Settlement date *</label>
                        <input type="date" class="form-control mb-3" name="settlement_date" id="s_date" required min="<?= $yStart ?>" max="<?= $yEnd ?>" value="<?= min(max(date('Y-m-d'), $yStart), $yEnd) ?>">
                        <label class="form-label" for="s_notes">Notes</label>
                        <textarea class="form-control" name="settlement_notes" id="s_notes" rows="2" placeholder="e.g. Cash handed to accounts"></textarea>
                        <?php if ($last_settlement): ?><div class="rm-meta mt-3">Last settlement: <?= $money($last_settlement['amount']) ?> on <?= $h($d($last_settlement['settlement_date'])) ?> by <?= $h($last_settlement['settled_by']) ?></div><?php endif; ?>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button name="settle_fines" value="1" class="btn btn-primary">Settle <?= $money($fines['due']) ?></button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Settlement history -->
    <div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Fine settlements · <?= $h($selected_academic_year) ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <?php if (!$settlements): ?><div class="rm-empty"><i class="bi bi-inbox"></i>No settlements in <?= $h($selected_academic_year) ?>.</div>
                    <?php else: ?>
                        <table class="bo-t"><thead><tr><th>Date</th><th class="text-end">Amount</th><th class="text-end">Fines</th><th>Settled by</th><th>Notes</th></tr></thead><tbody>
                            <?php foreach ($settlements as $s): ?><tr><td><?= $h($d($s['settlement_date'])) ?></td><td class="text-end"><?= $money($s['amount']) ?></td><td class="text-end"><?= (int)$s['fine_count'] ?></td><td><?= $h($s['settled_by']) ?></td><td><?= $s['notes'] ? $h($s['notes']) : '<span class="rm-meta">—</span>' ?></td></tr><?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const q = (s) => document.querySelector(s);
        const show = (id) => bootstrap.Modal.getOrCreateInstance(q(id)).show();
        document.querySelectorAll('.js-issue').forEach(b => b.addEventListener('click', () => {
            q('#i_id').value = b.dataset.id; q('#i_title').textContent = b.dataset.title; q('#i_user').textContent = 'For ' + b.dataset.user; show('#issueModal');
        }));
        document.querySelectorAll('.js-due').forEach(b => b.addEventListener('click', () => q('#i_due').value = b.dataset.d));
        document.querySelectorAll('.js-return').forEach(b => b.addEventListener('click', () => {
            q('#r_id').value = b.dataset.id; q('#r_title').textContent = b.dataset.title;
            q('#r_user').textContent = b.dataset.user + ' · due ' + b.dataset.due + (+b.dataset.late ? ' · ' + b.dataset.late + ' days late' : '');
            q('#r_fine').value = 0; show('#returnModal');
        }));
        const dl = (el, rows) => {
            el.replaceChildren();
            rows.forEach(([k, v]) => { if (!v) return; const dt = document.createElement('dt'); dt.textContent = k; const dd = document.createElement('dd'); dd.textContent = v; el.append(dt, dd); });
        };
        document.querySelectorAll('.js-detail').forEach(b => b.addEventListener('click', () => {
            const o = JSON.parse(b.dataset.o);
            q('#d_id').textContent = '#' + o.order_id + ' · ' + o.status;
            dl(q('#d_book'), [['Title', o.title], ['Author', o.author], ['ISBN', o.isbn], ['Publisher', o.publisher], ['Category', o.category]]);
            dl(q('#d_user'), [['Name', o.user], ['ID', o.user_id], ['Type', o.type], [o.type === 'Student' ? 'Class' : 'Position', o.details], ['Email', o.email], ['Phone', o.phone]]);
            dl(q('#d_time'), [['Ordered', o.ordered + (o.ordered_by ? ' by ' + o.ordered_by : '')], ['Issued', o.issued ? o.issued + (o.issued_by ? ' by ' + o.issued_by : '') : ''], ['Due', o.due], ['Returned', o.returned], ['Fine', o.fine]]);
            show('#detailModal');
        }));
    </script>
</body>

</html>
