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

$isAdmin = ($role == 'Admin');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/* ------------------------------------------------------------------ HR comment (admin only) */
if (($_POST['form-type'] ?? '') === 'pay_comment') {
    header('Content-Type: application/json');
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only admins can edit comments.']);
        exit;
    }
    $ref = trim((string)($_POST['payslip_entry_id'] ?? ''));
    $comment = trim((string)($_POST['comment'] ?? ''));
    if ($ref === '' || mb_strlen($comment) > 1000) {
        echo json_encode(['ok' => false, 'error' => 'The comment could not be saved.']);
        exit;
    }
    $r = pg_query_params($con, "UPDATE payslip_entry SET comment = $1 WHERE payslip_entry_id = $2", [$comment, $ref]);
    echo json_encode(['ok' => $r && pg_affected_rows($r) === 1, 'comment' => $comment]);
    exit;
}

/* ------------------------------------------------------------------ filters */
$thisYear = (int)date('Y');
$searched = isset($_POST['get_year']) || isset($_POST['get_month']) || isset($_POST['search_by_id']);
$year = isset($_POST['get_year']) ? (string)$_POST['get_year'] : (string)$thisYear;
$year = preg_match('/^\d{4}$/', $year) ? $year : '';
$months = $_POST['get_month'] ?? [];
$months = array_values(array_unique(array_filter(array_map('intval', (array)$months), fn($m) => $m >= 1 && $m <= 12)));
sort($months);
$id = $isAdmin ? strtoupper(trim((string)($_POST['get_aid'] ?? ''))) : '';

$where = [];
$params = [];
$add = function ($sql, $v) use (&$where, &$params) { $params[] = $v; $where[] = str_replace('?', '$' . count($params), $sql); };
if (!$isAdmin) $add('e.employeeid = ?', $associatenumber);
elseif ($id !== '') $add('e.employeeid = ?', $id);
if ($year !== '') $add('e.payyear::integer = ?', (int)$year);
if ($months) $add('e.paymonth::integer = ANY(?::int[])', '{' . implode(',', $months) . '}');

$resultArr = [];
if ($year !== '' || $months) {
    // One query: each payslip with its gross (earnings without bonus) and net (all earnings less deductions)
    $sql = "SELECT e.*, m.associatenumber, m.fullname, m.email, m.phone,
                   COALESCE(c.gross, 0) AS gross_pay,
                   COALESCE(c.earn_all, 0) - COALESCE(c.deduct, 0) AS net_pay,
                   COALESCE(c.bonus, 0) AS bonus_pay,
                   COALESCE(c.deduct, 0) AS deductions
              FROM payslip_entry e
              LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.employeeid
              LEFT JOIN (
                    SELECT payslip_entry_id,
                           SUM(amount) FILTER (WHERE components = 'Earning' AND subcategory IS DISTINCT FROM 'Bonus Payout') AS gross,
                           SUM(amount) FILTER (WHERE components = 'Earning' AND subcategory = 'Bonus Payout') AS bonus,
                           SUM(amount) FILTER (WHERE components = 'Earning') AS earn_all,
                           SUM(amount) FILTER (WHERE components = 'Deduction') AS deduct
                      FROM payslip_component
                     GROUP BY payslip_entry_id
              ) c ON c.payslip_entry_id = e.payslip_entry_id
             WHERE " . ($where ? implode(' AND ', $where) : 'TRUE') . "
             ORDER BY e.payyear::integer DESC, e.paymonth::integer DESC, e.payslip_issued_on DESC";
    $result = pg_query_params($con, $sql, $params);
    if (!$result) {
        echo "An error occurred.\n";
        exit;
    }
    $resultArr = pg_fetch_all($result) ?: [];
}

$totalGrossPay = array_sum(array_map(fn($r) => (float)$r['gross_pay'], $resultArr));
$totalNetPay = array_sum(array_map(fn($r) => (float)$r['net_pay'], $resultArr));
$totalBonus = array_sum(array_map(fn($r) => (float)$r['bonus_pay'], $resultArr));
$inr = fn($n) => '₹' . number_format((float)$n, 2);
$monthName = fn($m) => date('F', mktime(0, 0, 0, (int)$m, 1));
$monthShort = fn($m) => date('M', mktime(0, 0, 0, (int)$m, 1));
$people = count(array_unique(array_column($resultArr, 'employeeid')));
$periodLabel = ($months ? implode(', ', array_map($monthShort, $months)) . ' ' : '') . ($year ?: 'all years');
?>
<!DOCTYPE html>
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
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <style>
        .pd { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; color: var(--ink); }
        .pd [hidden] { display: none !important; }
        .pd-card { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(15, 23, 42, .04); }
        .pd .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
        .pd .btn-primary:hover { background: #2c58bb; border-color: #2c58bb; }
        .pd .btn-light { border-radius: 9px; }
        .stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
        @media (max-width: 767px) { .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .stat { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px; }
        .stat .k { font-size: .78rem; color: var(--sub); text-transform: uppercase; letter-spacing: .04em; }
        .stat .v { font-size: 1.4rem; font-weight: 700; line-height: 1.25; margin-top: 2px; }
        .stat .v small { font-size: .8rem; color: var(--sub); font-weight: 500; }
        .stat .n { font-size: .76rem; color: var(--sub); margin-top: 2px; }
        .stat i { float: right; font-size: 1.3rem; color: #c3cfe2; }
        .stat.hl { background: var(--brand-soft); border-color: #cfdcf8; }
        .stat.hl .v { color: #1d4ab0; }
        .filters { display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end; }
        .filters label.l { display: block; font-size: .78rem; font-weight: 600; color: #475569; margin-bottom: 5px; }
        .filters .form-control, .filters .form-select { border-radius: 9px; border-color: #d5dde7; }
        .months { display: flex; flex-wrap: wrap; gap: 6px; }
        .mchip { position: relative; margin: 0; }
        .mchip input { position: absolute; opacity: 0; pointer-events: none; }
        .mchip span { display: inline-block; min-width: 46px; text-align: center; border: 1px solid var(--line); border-radius: 999px; padding: 5px 10px; font-size: .84rem; cursor: pointer; background: #fff; color: #334155; user-select: none; transition: background .12s, border-color .12s; }
        .mchip span:hover { border-color: #b8c6dc; }
        .mchip input:checked + span { background: var(--brand-soft); border-color: var(--brand); color: var(--brand); font-weight: 600; }
        .mchip input:focus-visible + span { box-shadow: 0 0 0 3px rgba(53, 103, 214, .2); }
        .linkbtn { border: 0; background: none; padding: 0; font-size: .78rem; color: var(--brand); }
        .list-h { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 8px; }
        .list-h .t { font-weight: 650; }
        .list-h .s { color: var(--sub); font-size: .85rem; }
        .pd #table-id thead th { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; background: var(--soft); border-bottom: 1px solid var(--line); white-space: nowrap; text-align: left; }
        .pd #table-id td { vertical-align: middle; border-color: #eef1f5; font-size: .9rem; text-align: left; }
        .pd #table-id th.text-end, .pd #table-id td.text-end { text-align: right !important; }
        .pd #table-id tbody tr:hover > * { background: #fafbfd; }
        .mon { display: flex; align-items: center; gap: 10px; }
        .cal { width: 42px; height: 44px; border-radius: 9px; border: 1px solid var(--line); text-align: center; overflow: hidden; flex: none; background: #fff; }
        .cal .m { background: var(--brand); color: #fff; font-size: .62rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; line-height: 16px; }
        .cal .y { font-size: .8rem; font-weight: 700; line-height: 27px; }
        .mon .t { font-weight: 600; }
        .meta { font-size: .78rem; color: var(--sub); }
        .amt { font-weight: 650; white-space: nowrap; }
        .net { color: #1e6b3a; }
        .tag { display: inline-block; font-size: .7rem; font-weight: 600; border-radius: 6px; padding: 1px 6px; background: #fff4d6; color: #7a5600; }
        .cmt { width: 260px; min-width: 200px; max-width: 280px; }
        .cmt .view > .flex-grow-1 { min-width: 0; }
        .cmt .txt { font-size: .86rem; color: #334155; white-space: pre-wrap; overflow-wrap: anywhere; word-break: break-word; }
        .cmt .js-edit { flex: none; }
        .cmt .none { color: #94a3b8; font-size: .84rem; }
        .cmt textarea { font-size: .86rem; border-radius: 8px; }
        .ic-btn { border: 0; background: none; color: var(--sub); padding: 2px 4px; border-radius: 6px; }
        .ic-btn:hover { background: #eef1f5; color: var(--brand); }
        .empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .empty i { font-size: 2rem; display: block; color: #c3cfe2; margin-bottom: 6px; }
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

        <section class="section pd">

            <!-- Figures for the payslips shown -->
            <div class="stats">
                <div class="stat"><i class="bi bi-file-earmark-text"></i>
                    <div class="k">Payslips</div>
                    <div class="v"><?php echo count($resultArr); ?><?php if ($isAdmin && $people > 1): ?> <small>· <?php echo $people; ?> people</small><?php endif; ?></div>
                    <div class="n"><?php echo $h($periodLabel); ?></div>
                </div>
                <div class="stat"><i class="bi bi-graph-up"></i>
                    <div class="k">Gross pay</div>
                    <div class="v"><?php echo $inr($totalGrossPay); ?></div>
                    <div class="n">Earnings before deductions, without bonus</div>
                </div>
                <div class="stat"><i class="bi bi-gift"></i>
                    <div class="k">Bonus</div>
                    <div class="v"><?php echo $inr($totalBonus); ?></div>
                    <div class="n">Bonus payouts in this period</div>
                </div>
                <div class="stat hl"><i class="bi bi-wallet2"></i>
                    <div class="k">Net pay</div>
                    <div class="v"><?php echo $inr($totalNetPay); ?></div>
                    <div class="n">What was paid, including bonus</div>
                </div>
            </div>

            <!-- Filters -->
            <div class="pd-card">
                <form action="" method="POST" class="filters" id="filterForm">
                    <?php if ($isAdmin): ?>
                        <div>
                            <label class="l" for="get_aid">Associate</label>
                            <input name="get_aid" id="get_aid" class="form-control" placeholder="All associates" title="Leave empty to see everyone" value="<?php echo $h($id); ?>" style="min-width:230px">
                        </div>
                    <?php endif; ?>
                    <div>
                        <label class="l" for="get_year">Year</label>
                        <select name="get_year" id="get_year" class="form-select" style="min-width:120px">
                            <?php $years = range($thisYear, $thisYear - 5);
                            if ($year !== '' && !in_array((int)$year, $years, true)) $years[] = (int)$year;
                            foreach ($years as $y): ?>
                                <option value="<?php echo $y; ?>" <?php echo (string)$y === $year ? 'selected' : ''; ?>><?php echo $y; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="flex-grow-1">
                        <label class="l">Months <span class="fw-normal text-muted">(all if none picked)</span>
                            <button type="button" class="linkbtn ms-2" id="clearMonths" <?php echo $months ? '' : 'hidden'; ?>>Clear</button></label>
                        <div class="months">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <label class="mchip" title="<?php echo $monthName($m); ?>"><input type="checkbox" name="get_month[]" value="<?php echo $m; ?>" <?php echo in_array($m, $months, true) ? 'checked' : ''; ?>><span><?php echo $monthShort($m); ?></span></label>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <div>
                        <button type="submit" name="search_by_id" class="btn btn-primary"><i class="bi bi-search"></i> Show</button>
                    </div>
                </form>
            </div>

            <!-- Payslips -->
            <div class="pd-card">
                <div class="list-h">
                    <div>
                        <div class="t"><?php echo $isAdmin ? 'Payslips issued' : 'My payslips'; ?></div>
                        <div class="s"><?php echo $h($periodLabel); ?><?php echo $isAdmin && $id !== '' ? ' · ' . $h($id) : ''; ?></div>
                    </div>
                    <?php if ($isAdmin && $resultArr): ?>
                        <form method="POST" action="export_function.php" class="ms-auto">
                            <input type="hidden" value="paydetails" name="export_type" />
                            <input type="hidden" value="<?php echo $h($id); ?>" name="id" />
                            <input type="hidden" value="<?php echo $h($year); ?>" name="year" />
                            <?php foreach ($months as $month): ?>
                                <input type="hidden" value="<?php echo (int)$month; ?>" name="months[]" />
                            <?php endforeach; ?>
                            <button type="submit" id="export" name="export" class="btn btn-light border btn-sm" title="Export the payslips shown as CSV"><i class="bi bi-file-earmark-excel"></i> Export</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if ($resultArr): ?>
                    <div class="table-responsive">
                        <table class="table" id="table-id">
                            <thead>
                                <tr>
                                    <th>Pay month</th>
                                    <?php if ($isAdmin): ?><th>Associate</th><?php endif; ?>
                                    <th class="text-end">Days paid</th>
                                    <th class="text-end">Gross pay</th>
                                    <th class="text-end">Net pay</th>
                                    <th>HR comments</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($resultArr as $array):
                                    $ref = $array['payslip_entry_id'];
                                    $sortKey = sprintf('%04d%02d', (int)$array['payyear'], (int)$array['paymonth']); ?>
                                    <tr>
                                        <td data-order="<?php echo $sortKey; ?>">
                                            <div class="mon">
                                                <div class="cal"><div class="m"><?php echo $monthShort($array['paymonth']); ?></div><div class="y"><?php echo $h(substr((string)$array['payyear'], -2)); ?></div></div>
                                                <div>
                                                    <div class="t"><?php echo $monthName($array['paymonth']) . ' ' . $h($array['payyear']); ?></div>
                                                    <div class="meta">Ref <?php echo $h($ref); ?><?php if ($array['payslip_issued_on'] !== null): ?> · issued <?php echo date('d M Y', strtotime($array['payslip_issued_on'])); ?><?php endif; ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <?php if ($isAdmin): ?>
                                            <td><?php echo $h($array['fullname'] ?: '—'); ?><div class="meta"><?php echo $h($array['employeeid']); ?></div></td>
                                        <?php endif; ?>
                                        <td class="text-end"><?php echo $h($array['dayspaid']); ?></td>
                                        <td class="text-end amt" data-order="<?php echo (float)$array['gross_pay']; ?>"><?php echo $inr($array['gross_pay']); ?>
                                            <?php if ((float)$array['deductions'] > 0): ?><div class="meta">− <?php echo $inr($array['deductions']); ?> deductions</div><?php endif; ?></td>
                                        <td class="text-end amt net" data-order="<?php echo (float)$array['net_pay']; ?>"><?php echo $inr($array['net_pay']); ?>
                                            <?php if ((float)$array['bonus_pay'] > 0): ?><div><span class="tag">incl. <?php echo $inr($array['bonus_pay']); ?> bonus</span></div><?php endif; ?></td>
                                        <td class="cmt" data-ref="<?php echo $h($ref); ?>">
                                            <div class="view d-flex align-items-start gap-1">
                                                <span class="flex-grow-1"><?php echo trim((string)$array['comment']) !== '' ? '<span class="txt">' . $h($array['comment']) . '</span>' : '<span class="none">—</span>'; ?></span>
                                                <?php if ($isAdmin): ?><button type="button" class="ic-btn js-edit" title="Edit comment" aria-label="Edit comment"><i class="bi bi-pencil"></i></button><?php endif; ?>
                                            </div>
                                            <?php if ($isAdmin): ?>
                                                <div class="edit" hidden>
                                                    <textarea class="form-control" rows="2" maxlength="1000"><?php echo $h($array['comment']); ?></textarea>
                                                    <div class="d-flex gap-1 mt-1 justify-content-end">
                                                        <button type="button" class="btn btn-light border btn-sm js-cancel">Cancel</button>
                                                        <button type="button" class="btn btn-primary btn-sm js-save">Save</button>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <a class="btn btn-light border btn-sm" href="payslip.php?ref=<?php echo urlencode($ref); ?>" target="_blank" title="Download payslip"><i class="bi bi-file-earmark-pdf"></i> Payslip</a>
                                            <?php if ($isAdmin && !empty($array['phone'])):
                                                $message = "Dear {$array['fullname']} ({$array['associatenumber']}),\n\n" .
                                                    "Your salary slip for the month of " . $monthName($array['paymonth']) . " {$array['payyear']} has been issued.\n\n" .
                                                    "Please check your email for more details. Your salary payment has been processed. It may take standard time for it to be reflected in your account.\n\n" .
                                                    "Need help? Call us at +91 7980168159 or contact us at info@rssi.in.\n\n" .
                                                    "--RSSI\n\n**This is an automatically generated SMS";
                                                $whatsapp_url = "https://api.whatsapp.com/send?phone=91" . urlencode($array['phone']) . "&text=" . urlencode($message); ?>
                                                <a class="btn btn-light border btn-sm" href="<?php echo $h($whatsapp_url); ?>" target="_blank" rel="noopener" title="Send on WhatsApp"><i class="bi bi-whatsapp"></i></a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty"><i class="bi bi-inbox"></i>
                        No payslips found for <?php echo $h($periodLabel); ?>.
                        <?php if (!$isAdmin): ?><div class="small mt-1">If you think this is wrong, or you are not on the payroll, please contact HR.</div><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            'use strict';
            const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            // months: a "Clear" link appears once any month is picked
            const boxes = [...document.querySelectorAll('.months input')], clear = document.getElementById('clearMonths');
            const sync = () => { clear.hidden = !boxes.some((b) => b.checked); };
            boxes.forEach((b) => b.addEventListener('change', sync));
            clear.addEventListener('click', () => { boxes.forEach((b) => { b.checked = false; }); sync(); });

            <?php if ($resultArr): ?>
            $('#table-id').DataTable({
                order: [], pageLength: 25, lengthMenu: [10, 25, 50, 100],
                columnDefs: [{ orderable: false, targets: [-1, -2] }],
                language: { search: '', searchPlaceholder: 'Search payslips…' },
            });
            <?php endif; ?>

            <?php if ($isAdmin): ?>
            // HR comments: edit in place and save without reloading
            document.addEventListener('click', (e) => {
                const cell = e.target.closest('.cmt');
                if (!cell) return;
                const view = cell.querySelector('.view'), edit = cell.querySelector('.edit'), ta = edit.querySelector('textarea');
                if (e.target.closest('.js-edit')) { view.hidden = true; edit.hidden = false; ta.dataset.was = ta.value; ta.focus(); }
                if (e.target.closest('.js-cancel')) { ta.value = ta.dataset.was || ''; edit.hidden = true; view.hidden = false; }
                const save = e.target.closest('.js-save');
                if (save) {
                    save.disabled = true; save.textContent = 'Saving…';
                    const fd = new FormData();
                    fd.append('form-type', 'pay_comment'); fd.append('payslip_entry_id', cell.dataset.ref); fd.append('comment', ta.value);
                    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
                        if (!d.ok) throw new Error(d.error || 'The comment could not be saved.');
                        view.querySelector('.flex-grow-1').innerHTML = d.comment ? `<span class="txt">${esc(d.comment)}</span>` : '<span class="none">—</span>';
                        edit.hidden = true; view.hidden = false;
                    }).catch((err) => alert(err.message || 'The comment could not be saved.'))
                        .finally(() => { save.disabled = false; save.textContent = 'Save'; });
                }
            });
            <?php endif; ?>
        })();
    </script>
</body>

</html>
