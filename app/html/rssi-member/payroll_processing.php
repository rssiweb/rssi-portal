<?php
/*
 * Payroll – create a payslip for one associate and month.
 *   1. Pick the associate (and leave year for the balance shown).
 *   2. Choose month / year; days paid fills in from the month; "Fetch from salary structure" loads the components.
 *   3. Add, change or remove earnings and deductions; totals and net pay update as you type.
 *   4. Preview, then save. Saved to payslip_entry + payslip_component (as before) and the "payslip" email is sent.
 */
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
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$startY = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$years = [$startY . '-' . ($startY + 1), ($startY - 1) . '-' . $startY];
$MONTHS = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

$who = strtoupper(trim((string)($_GET['lookupEmployeeId'] ?? $_POST['employeeId'] ?? '')));
$lyear = in_array($_GET['academicYear'] ?? $_POST['lyear'] ?? '', $years, true) ? ($_GET['academicYear'] ?? $_POST['lyear']) : $years[0];

$person = null;
if ($who !== '') {
    $r = pg_query_params($con, "
        SELECT m.*, lb.name AS basebranch_name, ld.name AS depb_name,
            COALESCE(lv.sltd, 0) AS sltd, COALESCE(lv.cltd, 0) AS cltd, COALESCE(lv.lwptd, 0) AS lwptd,
            COALESCE(la.slad, 0) AS slad, COALESCE(la.clad, 0) AS clad,
            COALESCE(ad.sladd, 0) AS sladd, COALESCE(ad.cladd, 0) AS cladd, COALESCE(ad.lwpadd, 0) AS lwpadd
        FROM rssimyaccount_members m
        LEFT JOIN office_locations lb ON lb.id::text = m.basebranch::text
        LEFT JOIN office_locations ld ON ld.id::text = m.depb::text
        LEFT JOIN (SELECT applicantid, SUM(CASE WHEN typeofleave = 'Sick Leave' THEN days ELSE 0 END) AS sltd, SUM(CASE WHEN typeofleave = 'Casual Leave' THEN days ELSE 0 END) AS cltd,
                          SUM(CASE WHEN typeofleave = 'Leave Without Pay' THEN days ELSE 0 END) AS lwptd
                   FROM leavedb_leavedb WHERE lyear = $2 AND status = 'Approved' GROUP BY applicantid) lv ON lv.applicantid = m.associatenumber
        LEFT JOIN (SELECT allo_applicantid, SUM(CASE WHEN allo_leavetype = 'Sick Leave' THEN allo_daycount ELSE 0 END) AS slad, SUM(CASE WHEN allo_leavetype = 'Casual Leave' THEN allo_daycount ELSE 0 END) AS clad
                   FROM leaveallocation WHERE allo_academicyear = $2 GROUP BY allo_applicantid) la ON la.allo_applicantid = m.associatenumber
        LEFT JOIN (SELECT adj_applicantid, SUM(CASE WHEN adj_leavetype = 'Sick Leave' THEN adj_day ELSE 0 END) AS sladd, SUM(CASE WHEN adj_leavetype = 'Casual Leave' THEN adj_day ELSE 0 END) AS cladd,
                          SUM(CASE WHEN adj_leavetype = 'Leave Without Pay' THEN adj_day ELSE 0 END) AS lwpadd
                   FROM leaveadjustment WHERE adj_academicyear = $2 GROUP BY adj_applicantid) ad ON ad.adj_applicantid = m.associatenumber
        WHERE m.associatenumber = $1", [$who, $lyear]);
    $person = $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
}
$active = $person && $person['filterstatus'] === 'Active';

// ---------- Save ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'salaryForm') {
    $back = 'payroll_processing.php?' . http_build_query(['lookupEmployeeId' => $who, 'academicYear' => $lyear]);
    $month = (int)($_POST['payMonth'] ?? 0);
    $year = (int)($_POST['payYear'] ?? 0);
    $days = (float)($_POST['dayspaid'] ?? 0);
    $comment = trim((string)($_POST['comment'] ?? ''));
    $types = (array)($_POST['componentName'] ?? []);
    $subs = (array)($_POST['subCategory'] ?? []);
    $amts = (array)($_POST['amount'] ?? []);
    $lines = [];
    foreach ($types as $i => $t) {
        $t = (string)$t; $s = trim((string)($subs[$i] ?? '')); $a = $amts[$i] ?? '';
        if ($t === '' && $s === '' && $a === '') continue;
        if (!in_array($t, ['Earning', 'Deduction'], true) || $s === '' || !is_numeric($a) || (float)$a < 0) { $err = 'Each row needs a type, a component and an amount of 0 or more.'; break; }
        $lines[] = [$t, $s, round((float)$a, 2)];
    }
    $daysInMonth = $month >= 1 && $month <= 12 && $year ? cal_days_in_month(CAL_GREGORIAN, $month, $year) : 31;
    $err = $err ?? (!$person ? 'Associate not found.' : (!$active ? 'Payslip creation for inactive associate is not possible. Please make them active before proceeding.'
        : ($month < 1 || $month > 12 || $year < 2000 ? 'Choose the pay month and year.' : ($days <= 0 || $days > $daysInMonth ? "Days paid must be between 1 and $daysInMonth." : (!$lines ? 'Add at least one earning.' : '')))));
    if (!$err) {
        $dup = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM payslip_entry WHERE employeeid = $1 AND paymonth::text = $2 AND payyear::text = $3", [$who, (string)$month, (string)$year]), 0, 0);
        if ($dup && empty($_POST['confirm_duplicate'])) $err = 'A payslip for ' . $MONTHS[$month] . " $year already exists for this associate. Tick \"Create another payslip for this month\" if you really want a second one.";
    }
    if ($err) {
        $_SESSION['pp_msg'] = ['bad', $err];
        $_SESSION['pp_form'] = $_POST;
        header("Location: $back");
        exit;
    }
    $id = uniqid();
    pg_query($con, 'BEGIN');
    $ok = pg_query_params($con, "INSERT INTO payslip_entry (payslip_entry_id, employeeid, paymonth, payyear, dayspaid, comment, payslip_issued_by, payslip_issued_on, payslip_issued_ip)
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)", [$id, $who, (string)$month, $year, $days, $comment, $associatenumber, date('Y-m-d H:i:s'), $_SERVER['REMOTE_ADDR'] ?? '']);
    foreach ($lines as [$t, $s, $a]) {
        $ok = $ok && pg_query_params($con, "INSERT INTO payslip_component (payslip_entry_id, components, subcategory, amount) VALUES ($1, $2, $3, $4)", [$id, $t, $s, $a]);
    }
    if (!$ok) {
        pg_query($con, 'ROLLBACK');
        $_SESSION['pp_msg'] = ['bad', 'Could not save the payslip. Nothing was saved, please try again.'];
        $_SESSION['pp_form'] = $_POST;
        header("Location: $back");
        exit;
    }
    pg_query($con, 'COMMIT');
    if (!empty($person['email'])) {
        @sendEmail("payslip", ["month" => $MONTHS[$month], "year" => $year, "fullname" => $person['fullname'], "associatenumber" => $who, "payslipid" => $id], $person['email'], false);
    }
    $_SESSION['pp_msg'] = ['ok', "Payslip created for {$person['fullname']}, {$MONTHS[$month]} $year. Payslip ID: $id" . (!empty($person['email']) ? '. Email sent to ' . $person['email'] . '.' : '.')];
    header("Location: $back");
    exit;
}

$msg = $_SESSION['pp_msg'] ?? null;
$old = $_SESSION['pp_form'] ?? null;
unset($_SESSION['pp_msg'], $_SESSION['pp_form']);

// Recent payslips of this associate
$recent = [];
if ($person) {
    $recent = pg_fetch_all(pg_query_params($con, "SELECT e.payslip_entry_id, e.paymonth, e.payyear, e.dayspaid, e.payslip_issued_on, ib.fullname AS issued_by,
            COALESCE(SUM(CASE WHEN c.components = 'Earning' THEN c.amount END), 0) AS earn, COALESCE(SUM(CASE WHEN c.components = 'Deduction' THEN c.amount END), 0) AS ded
        FROM payslip_entry e LEFT JOIN payslip_component c ON c.payslip_entry_id = e.payslip_entry_id
        LEFT JOIN rssimyaccount_members ib ON ib.associatenumber = e.payslip_issued_by
        WHERE e.employeeid = $1 GROUP BY 1, 2, 3, 4, 5, 6 ORDER BY e.payyear::int DESC, e.paymonth::int DESC, e.payslip_issued_on DESC LIMIT 6", [$who])) ?: [];
}
$done = array_map(fn($r) => (int)$r['paymonth'] . '-' . (int)$r['payyear'], $recent);
$num = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
$money = fn($n) => '₹' . number_format((float)$n, 2);
// Default month: last month
$defM = (int)($old['payMonth'] ?? date('n', strtotime('first day of last month')));
$defY = (int)($old['payYear'] ?? date('Y', strtotime('first day of last month')));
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .pp-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; }
        .pp-card .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
        .pp-grid { display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 16px; align-items: start; }
        @media (max-width: 1100px) { .pp-grid { grid-template-columns: 1fr; } }
        .pp-sub { font-size: .78rem; color: var(--rm-sub); }
        .pp-who { display: flex; gap: 12px; align-items: center; }
        .pp-av { width: 52px; height: 52px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.2rem; overflow: hidden; position: relative; flex: none; }
        .pp-av img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .pp-dl { display: grid; grid-template-columns: 120px 1fr; gap: 5px 10px; font-size: .86rem; margin: 12px 0 0; }
        .pp-dl dt { color: var(--rm-sub); font-weight: 600; font-size: .76rem; padding-top: 2px; }
        .pp-dl dd { margin: 0; }
        .pp-lv { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-top: 12px; }
        .pp-lv div { border: 1px solid var(--rm-line); border-radius: 10px; padding: 8px; text-align: center; }
        .pp-lv b { display: block; font-size: 1.15rem; }
        .pp-lv span { font-size: .7rem; color: var(--rm-sub); text-transform: uppercase; letter-spacing: .04em; }
        .pp-sec { display: flex; justify-content: space-between; align-items: center; margin: 14px 0 6px; }
        .pp-sec h6 { margin: 0; font-weight: 700; }
        .pp-row { display: grid; grid-template-columns: minmax(0, 1fr) 150px 36px; gap: 8px; align-items: center; margin-bottom: 6px; }
        .pp-tot { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 14px; }
        .pp-tot div { border-radius: 12px; padding: 12px; background: #f6f8fb; }
        .pp-tot .k { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .pp-tot .v { font-size: 1.35rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .pp-tot .pp-net { background: var(--rm-brand-soft); }
        .pp-tot .pp-net .v { color: var(--rm-brand); }
        .pp-months { display: flex; flex-wrap: wrap; gap: 4px; }
        .pp-months .m { font-size: .72rem; padding: 2px 7px; border-radius: 999px; background: #eef1f5; color: #64748b; }
        .pp-months .m.done { background: #e7f6ec; color: #146c2e; }
        table.pp-t { width: 100%; font-size: .84rem; border-collapse: collapse; }
        table.pp-t td, table.pp-t th { padding: 6px 4px; border-bottom: 1px solid #eef1f5; }
        table.pp-t th { font-size: .68rem; text-transform: uppercase; color: var(--rm-sub); letter-spacing: .04em; }
        .pp-pick { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        #pvBody table { width: 100%; }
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
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <form method="get" class="pp-card pp-pick mb-3">
                <div style="flex:1;min-width:280px;max-width:480px"><label class="form-label" for="lookupEmployeeId">Associate</label>
                    <select class="form-select" id="lookupEmployeeId" name="lookupEmployeeId" required><?php if ($person): ?><option value="<?= $h($who) ?>" selected><?= $h($person['fullname'] . ' - ' . $who) ?></option><?php endif; ?></select></div>
                <div><label class="form-label" for="academicYear">Leave year (for the balance)</label>
                    <select class="form-select" id="academicYear" name="academicYear"><?php foreach ($years as $y): ?><option <?= $y === $lyear ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></div>
                <button class="btn btn-primary"><i class="bi bi-search"></i> Show</button>
                <?php if ($who !== ''): ?><a href="payroll_processing.php" class="btn btn-light">Clear</a><?php endif; ?>
            </form>

            <?php if ($who === ''): ?>
                <div class="pp-card"><div class="rm-empty py-5"><i class="bi bi-wallet2"></i>Choose an associate above to create their payslip.</div></div>
            <?php elseif (!$person): ?>
                <div class="pp-card"><div class="rm-empty py-5"><i class="bi bi-person-x"></i>No associate found for <?= $h($who) ?>.</div></div>
            <?php else: ?>
                <div class="pp-grid">
                    <div>
                        <div class="pp-card mb-3">
                            <div class="pp-who"><span class="pp-av"><?= $h(mb_strtoupper(mb_substr(trim((string)$person['fullname']), 0, 1))) ?><?php if (!empty($person['photo']) && preg_match('~^https?://~', $person['photo'])): ?><img src="<?= $h($person['photo']) ?>" alt="" onerror="this.remove()"><?php endif; ?></span>
                                <div><div class="fw-bold"><?= $h($person['fullname']) ?></div><div class="pp-sub"><?= $h($who) ?></div>
                                    <span class="rm-pill <?= $active ? 'ok' : 'bad' ?>"><?= $h($person['filterstatus']) ?></span></div></div>
                            <dl class="pp-dl">
                                <dt>Engagement</dt><dd><?= $h($person['engagement']) ?></dd>
                                <dt>Position</dt><dd><?= $h(strpos((string)$person['position'], '-') !== false ? substr($person['position'], 0, strrpos($person['position'], '-')) : $person['position']) ?></dd>
                                <dt>Category</dt><dd><?= $h($person['job_type']) ?></dd>
                                <dt>Base / deputed</dt><dd><?= $h($person['basebranch_name'] ?? $person['basebranch']) ?> / <?= $h($person['depb_name'] ?? $person['depb']) ?></dd>
                                <dt>Joined</dt><dd><?= $person['doj'] ? $h(date('d M Y', strtotime($person['doj']))) : '–' ?></dd>
                                <dt>Base salary</dt><dd><b><?= $person['salary'] !== null && $person['salary'] !== '' ? $h($money($person['salary'])) : '–' ?></b> / month</dd>
                            </dl>
                            <div class="pp-lv">
                                <div><b><?= $h($num($person['slad'] + $person['sladd'] - $person['sltd'])) ?></b><span>Sick left</span></div>
                                <div><b><?= $h($num($person['clad'] + $person['cladd'] - $person['cltd'])) ?></b><span>Casual left</span></div>
                                <div><b><?= $h($num($person['lwptd'] - $person['lwpadd'])) ?></b><span>LWP taken</span></div>
                            </div>
                            <div class="pp-sub mt-1">Approved leave in <?= $h($lyear) ?>.</div>
                        </div>

                        <div class="pp-card">
                            <h6 class="fw-bold mb-2">Recent payslips</h6>
                            <?php if (!$recent): ?><div class="pp-sub">None yet.</div><?php else: ?>
                                <table class="pp-t"><thead><tr><th>Month</th><th class="text-end">Net pay</th><th></th></tr></thead><tbody>
                                    <?php foreach ($recent as $r): ?>
                                        <tr><td><?= $h(($MONTHS[(int)$r['paymonth']] ?? $r['paymonth']) . ' ' . $r['payyear']) ?><div class="pp-sub"><?= $h($num($r['dayspaid'])) ?> days · <?= $r['payslip_issued_on'] ? $h(date('d M Y', strtotime($r['payslip_issued_on']))) : '' ?></div></td>
                                            <td class="text-end fw-semibold"><?= $h($money($r['earn'] - $r['ded'])) ?></td>
                                            <td class="text-end"><a href="payslip.php?ref=<?= urlencode($r['payslip_entry_id']) ?>" target="_blank" class="btn btn-sm btn-light" title="Open payslip"><i class="bi bi-box-arrow-up-right"></i></a></td></tr>
                                    <?php endforeach; ?>
                                </tbody></table>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="post" class="pp-card" id="salaryForm" autocomplete="off">
                        <fieldset <?= $active ? '' : 'disabled' ?>>
                            <input type="hidden" name="form-type" value="salaryForm">
                            <input type="hidden" name="employeeId" id="employeeId" value="<?= $h($who) ?>">
                            <input type="hidden" name="lyear" value="<?= $h($lyear) ?>">
                            <?php if (!$active): ?><div class="alert alert-warning py-2">Payslip creation for inactive associate is not possible. Please make them active before proceeding.</div><?php endif; ?>
                            <div class="row g-2">
                                <div class="col-sm-4"><label class="form-label" for="payMonth">Pay month *</label>
                                    <select id="payMonth" name="payMonth" class="form-select" required><?php foreach ($MONTHS as $n => $m): ?><option value="<?= $n ?>" <?= $n === $defM ? 'selected' : '' ?>><?= $m ?><?= in_array("$n-$defY", $done, true) ? ' ✓' : '' ?></option><?php endforeach; ?></select></div>
                                <div class="col-sm-3"><label class="form-label" for="payYear">Year *</label>
                                    <select id="payYear" name="payYear" class="form-select" required><?php foreach ([(int)date('Y'), (int)date('Y') - 1] as $y): ?><option <?= $y === $defY ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></div>
                                <div class="col-sm-2"><label class="form-label" for="dayspaid">Days paid *</label>
                                    <input type="number" class="form-control" id="dayspaid" name="dayspaid" min="0.5" step="0.5" required value="<?= $h($old['dayspaid'] ?? '') ?>"></div>
                                <div class="col-sm-3 d-flex align-items-end"><button type="button" class="btn btn-outline-primary w-100" id="fetchBtn"><i class="bi bi-download"></i> Fetch from structure</button></div>
                            </div>
                            <div class="pp-sub mt-1" id="monthNote"></div>

                            <div class="pp-sec"><h6><i class="bi bi-plus-circle text-success"></i> Earnings</h6><button type="button" class="btn btn-sm btn-light" data-add="Earning"><i class="bi bi-plus-lg"></i> Add earning</button></div>
                            <div id="rows-Earning"></div>
                            <div class="pp-sec"><h6><i class="bi bi-dash-circle text-danger"></i> Deductions</h6><button type="button" class="btn btn-sm btn-light" data-add="Deduction"><i class="bi bi-plus-lg"></i> Add deduction</button></div>
                            <div id="rows-Deduction"></div>

                            <div class="pp-tot">
                                <div><div class="k">Earnings</div><div class="v" id="tE">₹0.00</div></div>
                                <div><div class="k">Deductions</div><div class="v" id="tD">₹0.00</div></div>
                                <div class="pp-net"><div class="k">Net pay</div><div class="v" id="tN">₹0.00</div></div>
                            </div>

                            <div class="mt-3"><label class="form-label" for="comment">Comment (shown on the payslip)</label><textarea id="comment" name="comment" class="form-control" rows="2"><?= $h($old['comment'] ?? '') ?></textarea></div>
                            <label class="form-check mt-2" id="dupBox" hidden><input type="checkbox" class="form-check-input" name="confirm_duplicate" value="1"> <span class="small">Create another payslip for this month</span></label>
                            <div class="d-flex gap-2 mt-3">
                                <button type="button" class="btn btn-light" id="pvBtn"><i class="bi bi-eye"></i> Preview</button>
                                <button class="btn btn-primary ms-auto" id="saveBtn"><i class="bi bi-check2"></i> Create payslip</button>
                            </div>
                        </fieldset>
                    </form>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <div class="modal fade" id="pvModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Payslip preview</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body" id="pvBody"></div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-primary" id="pvSave">Create payslip</button></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        $('#lookupEmployeeId').select2({
            theme: 'bootstrap-5', width: '100%', placeholder: 'Type a name or ID', minimumInputLength: 1,
            ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results || [] }), cache: true }
        }).on('select2:select', function () { this.form.submit(); });

        (function () {
            const form = document.getElementById('salaryForm');
            if (!form) return;
            const MONTHS = <?= json_encode(array_values($MONTHS)) ?>, DONE = <?= json_encode($done) ?>, OLD = <?= json_encode($old) ?>;
            const PERSON = <?= json_encode(['id' => $who, 'name' => $person['fullname'] ?? '', 'engagement' => $person['engagement'] ?? '', 'position' => $person['position'] ?? '']) ?>;
            let OPTIONS = { Earning: [], Deduction: [] };
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const rupee = n => '₹' + (Math.round(n * 100) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const m = form.payMonth, y = form.payYear, days = form.dayspaid;

            function addRow(type, name = '', amount = '') {
                const box = document.getElementById('rows-' + type), d = document.createElement('div');
                d.className = 'pp-row';
                const opts = OPTIONS[type].includes(name) || !name ? OPTIONS[type] : [name].concat(OPTIONS[type]);
                d.innerHTML = `<input type="hidden" name="componentName[]" value="${type}">
                    <select name="subCategory[]" class="form-select form-select-sm" required><option value="">Choose ${type.toLowerCase()}</option>${opts.map(o => `<option ${o === name ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select>
                    <div class="input-group input-group-sm"><span class="input-group-text">₹</span><input type="number" name="amount[]" class="form-control text-end" min="0" step="0.01" required value="${esc(amount)}"></div>
                    <button type="button" class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-x-lg"></i></button>`;
                d.querySelector('button').onclick = () => { d.remove(); total(); };
                d.querySelector('input[type=number]').addEventListener('input', total);
                box.appendChild(d); total();
                return d;
            }
            function total() {
                const sum = t => [...document.querySelectorAll(`#rows-${t} input[type=number]`)].reduce((a, i) => a + (parseFloat(i.value) || 0), 0);
                const e = sum('Earning'), dd = sum('Deduction');
                document.getElementById('tE').textContent = rupee(e); document.getElementById('tD').textContent = rupee(dd);
                const n = document.getElementById('tN'); n.textContent = rupee(e - dd); n.style.color = e - dd < 0 ? '#b42318' : '';
            }
            function monthChanged(setDays) {
                const dim = new Date(+y.value, +m.value, 0).getDate();
                days.max = dim;
                if (setDays) days.value = dim;
                const dup = DONE.includes(m.value + '-' + y.value);
                document.getElementById('dupBox').hidden = !dup;
                document.getElementById('monthNote').innerHTML = `${MONTHS[m.value - 1]} ${y.value} has ${dim} days.` + (dup ? ' <span class="text-danger fw-semibold">A payslip for this month already exists.</span>' : '');
            }
            [m, y].forEach(el => el.addEventListener('change', () => monthChanged(true)));
            document.querySelectorAll('[data-add]').forEach(b => b.onclick = () => addRow(b.dataset.add).querySelector('select').focus());

            document.getElementById('fetchBtn').onclick = async function () {
                const b = this, old = b.innerHTML;
                b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Fetching…';
                try {
                    const r = await fetch('fetch_salary_components.php', { method: 'POST', body: new URLSearchParams({ associate_number: PERSON.id, pay_month: m.value, pay_year: y.value }) });
                    const d = await r.json();
                    if (!d.success) throw new Error(d.message || 'No salary structure found for this month.');
                    const has = document.querySelectorAll('.pp-row').length;
                    if (has && !confirm('Replace the rows you have entered with the salary structure?')) return;
                    document.getElementById('rows-Earning').innerHTML = ''; document.getElementById('rows-Deduction').innerHTML = '';
                    (d.components || []).forEach(c => addRow(c.is_deduction ? 'Deduction' : 'Earning', c.component_name, c.monthly_amount));
                    if (!(d.components || []).length) alert('The salary structure has no components for this month.');
                } catch (e) { alert(e.message || 'Could not fetch the components.'); }
                finally { b.disabled = false; b.innerHTML = old; }
            };

            function preview() {
                const lines = t => [...document.querySelectorAll(`#rows-${t} .pp-row`)].map(r => [r.querySelector('select').value || '(not chosen)', parseFloat(r.querySelector('input[type=number]').value) || 0]);
                const E = lines('Earning'), D = lines('Deduction'), sE = E.reduce((a, x) => a + x[1], 0), sD = D.reduce((a, x) => a + x[1], 0);
                const tbl = (rows, label) => `<table class="table table-sm"><thead><tr><th>${label}</th><th class="text-end">Amount</th></tr></thead><tbody>${rows.length ? rows.map(([n, a]) => `<tr><td>${esc(n)}</td><td class="text-end">${rupee(a)}</td></tr>`).join('') : '<tr><td colspan="2" class="text-muted">None</td></tr>'}</tbody></table>`;
                document.getElementById('pvBody').innerHTML = `
                    <div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><div><b>${esc(PERSON.name)}</b><div class="text-muted small">${esc(PERSON.id)} · ${esc(PERSON.engagement)}</div></div>
                    <div class="text-end"><b>${MONTHS[m.value - 1]} ${y.value}</b><div class="text-muted small">Days paid: ${esc(days.value)}</div></div></div>
                    <div class="row"><div class="col-md-6">${tbl(E, 'Earnings')}</div><div class="col-md-6">${tbl(D, 'Deductions')}</div></div>
                    <table class="table"><tr><th>Total earnings</th><td class="text-end">${rupee(sE)}</td></tr><tr><th>Total deductions</th><td class="text-end">${rupee(sD)}</td></tr>
                    <tr class="table-primary"><th>Net pay</th><th class="text-end">${rupee(sE - sD)}</th></tr></table>
                    ${form.comment.value ? `<div class="small"><b>Comment:</b> ${esc(form.comment.value)}</div>` : ''}`;
                bootstrap.Modal.getOrCreateInstance('#pvModal').show();
            }
            document.getElementById('pvBtn').onclick = preview;
            document.getElementById('pvSave').onclick = () => { bootstrap.Modal.getInstance('#pvModal').hide(); form.requestSubmit(); };
            form.addEventListener('submit', e => {
                if (!document.querySelectorAll('#rows-Earning .pp-row').length) { e.preventDefault(); alert('Add at least one earning.'); return; }
                const net = document.getElementById('tN').textContent;
                if (!confirm(`Create the payslip for ${PERSON.name}, ${MONTHS[m.value - 1]} ${y.value}? Net pay ${net}. An email goes to the associate.`)) { e.preventDefault(); return; }
                const b = document.getElementById('saveBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });

            fetch('fetch_component_options.php').then(r => r.json()).then(d => { if (d.success) OPTIONS = d.options; }).catch(() => { }).finally(() => {
                if (OLD && OLD.componentName) OLD.componentName.forEach((t, i) => addRow(t, (OLD.subCategory || [])[i] || '', (OLD.amount || [])[i] || ''));
                total();
            });
            monthChanged(!days.value);
        })();
    </script>
</body>

</html>
