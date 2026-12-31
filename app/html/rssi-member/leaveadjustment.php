<?php
/*
 * Leave Adjustment – add days back to (or count against) a person's leave for a year.
 *   Admin: record an adjustment by dates or by a number of days ("with salary / other"); the person gets the
 *   "leaveadjustment" email. Everyone else sees only their own adjustments.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/leave_balance.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
include("../../util/email.php");
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role == "Admin" && $filterstatus == 'Active');
$TYPES = ['Sick Leave', 'Casual Leave', 'Leave Without Pay', 'Adjustment Leave'];
$years = lv_year_options(5);
$person = function ($id) use ($con) {
    $r = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, email, phone, 'Associate' AS kind FROM rssimyaccount_members WHERE associatenumber = $1
        UNION ALL SELECT student_id, studentname, emailaddress, contact, 'Student' FROM rssimyprofile_student WHERE student_id = $1 LIMIT 1", [$id]);
    return $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
};

// ---------- Record an adjustment (Admin) ----------
if ($isAdmin && ($_POST['form-type'] ?? '') === 'leaveadj') {
    $who = strtoupper(trim((string)($_POST['adj_applicantid'] ?? '')));
    $type = (string)($_POST['adj_leavetype'] ?? '');
    $reason = trim((string)($_POST['adj_reason'] ?? ''));
    $year = in_array($_POST['adj_academicyear'] ?? '', $years, true) ? $_POST['adj_academicyear'] : '';
    $byDays = !empty($_POST['by_days']);
    $from = $to = null;
    $day = 0;
    $isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d);
    $p = $who !== '' ? $person($who) : null;
    $err = !$p ? 'Please choose the person.' : (!in_array($type, $TYPES, true) ? 'Please choose the leave type.' : (!$year ? 'Please choose the leave year.' : ''));
    if (!$err && $byDays) {
        $raw = trim((string)($_POST['adj_day'] ?? ''));
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $raw) || (float)$raw <= 0) $err = 'Enter the number of days, such as 1, 0.5 or 2.';
        else $day = (float)$raw;
    } elseif (!$err) {
        $from = $_POST['adj_fromdate'] ?? ''; $to = $_POST['adj_todate'] ?? '';
        if (!$isDate($from) || !$isDate($to)) $err = 'Please choose the dates.';
        elseif ($to < $from) $err = 'The end date is before the start date.';
        else $day = round((strtotime($to) - strtotime($from)) / 86400 + 1);
    }
    if (!$err) {
        $id = 'RSD' . time();
        for ($t = time(); pg_num_rows(pg_query_params($con, "SELECT 1 FROM leaveadjustment WHERE leaveadjustmentid = $1", [$id])); ) $id = 'RSD' . (++$t);   // keep the reference unique
        $now = date('Y-m-d H:i:s');
        $ok = pg_query_params($con, "INSERT INTO leaveadjustment (adj_regdate, leaveadjustmentid, adj_applicantid, adj_fromdate, adj_todate, adj_reason, adj_leavetype, adj_appliedby, adj_academicyear, adj_day, adj_appliedby_name)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11)", [$now, $id, $who, $from, $to, $reason, $type, $associatenumber, $year, $day, $fullname]);
        if ($ok && pg_affected_rows($ok) === 1) {
            if (!empty($p['email'])) {
                sendEmail("leaveadjustment", [
                    "leaveadjustmentid" => $id, "adj_applicantid" => $who, "adj_applicantname" => $p['name'],
                    "adj_fromdate" => $from ? date("d/m/Y", strtotime($from)) : "N/A", "adj_todate" => $to ? date("d/m/Y", strtotime($to)) : "N/A",
                    "adj_day" => $day, "adj_leavetype" => $type, "now" => date("d/m/Y g:i a", strtotime($now)), "adj_appliedby" => $associatenumber, "adj_reason" => $reason,
                ], $p['email'], false);
            }
            $_SESSION['adj_msg'] = ['ok', 'Adjusted ' . lv_num($day) . ' day' . ($day == 1 ? '' : 's') . " of $type for {$p['name']} ($who), $year. Reference $id."];
        } else $_SESSION['adj_msg'] = ['bad', 'Could not save the adjustment. Please try again.'];
    } else $_SESSION['adj_msg'] = ['bad', $err];
    header('Location: leaveadjustment.php?' . http_build_query(['who' => $who, 'lyear' => $year ?: lv_current_year()]));
    exit;
}

// ---------- List ----------
$who = $isAdmin ? strtoupper(trim((string)($_GET['who'] ?? $_GET['adj_applicantid_search'] ?? $_GET['adj_applicantid'] ?? ''))) : $associatenumber;
$lyear = $_GET['lyear'] ?? $_GET['adj_academicyear_search'] ?? lv_current_year();
if (!in_array($lyear, $years, true)) $lyear = lv_current_year();
$ref = strtoupper(trim((string)($_GET['ref'] ?? $_GET['leaveadjustmentid'] ?? '')));
$p = $who !== '' ? $person($who) : null;
$params = [];
$w = [];
$add = function ($sql, $v) use (&$w, &$params) { $params[] = $v; $w[] = str_replace('?', '$' . count($params), $sql); };
if ($ref !== '') { $add('la.leaveadjustmentid = ?', $ref); if (!$isAdmin) $add('la.adj_applicantid = ?', $associatenumber); }
else { $add('la.adj_academicyear = ?', $lyear); if ($who !== '') $add('la.adj_applicantid = ?', $who); }
$rows = pg_fetch_all(pg_query_params($con, "SELECT la.*, COALESCE(fac.fullname, stu.studentname) AS person_name, COALESCE(fac.phone, stu.contact) AS phone
    FROM leaveadjustment la LEFT JOIN rssimyaccount_members fac ON la.adj_applicantid = fac.associatenumber LEFT JOIN rssimyprofile_student stu ON la.adj_applicantid = stu.student_id
    WHERE " . implode(' AND ', $w) . " ORDER BY la.adj_regdate DESC", $params)) ?: [];
$sum = [];
foreach ($rows as $r) $sum[$r['adj_leavetype']] = ($sum[$r['adj_leavetype']] ?? 0) + (float)$r['adj_day'];
$bal = $p ? lv_balance($con, $who, $lyear) : null;
$msg = $_SESSION['adj_msg'] ?? null;
unset($_SESSION['adj_msg']);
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
    <?php if ($isAdmin): ?>
        <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
        <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <?php endif; ?>
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .lv-nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .lv-nav a { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; color: #3c4b6b; font-size: .84rem; font-weight: 600; text-decoration: none; }
        .lv-nav a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
        .lv-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; }
        .lv-grid { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 16px; align-items: start; }
        @media (max-width: 1199px) { .lv-grid { grid-template-columns: 1fr; } }
        .lv-pick { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .lv-card .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
        .lv-sub { font-size: .78rem; color: var(--rm-sub); }
        .lv-seg { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid var(--rm-line); border-radius: 10px; overflow: hidden; }
        .lv-seg input { display: none; }
        .lv-seg label { text-align: center; padding: 7px; font-size: .84rem; font-weight: 600; cursor: pointer; margin: 0; color: #5f6368; }
        .lv-seg input:checked + label { background: var(--rm-brand-soft); color: var(--rm-brand); }
        table.lv-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.lv-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.lv-t td { padding: 9px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .lv-chips { display: flex; gap: 8px; flex-wrap: wrap; }
        .lv-chips span { border: 1px solid var(--rm-line); border-radius: 999px; padding: 3px 10px; font-size: .8rem; }
        .lv-card .select2-container { width: 100% !important; }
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
            <?php if ($isAdmin): ?>
                <div class="lv-nav">
                    <a href="leave_admin.php<?= $p ? '?' . $h(http_build_query(['who' => $who, 'lyear' => $lyear])) : '' ?>"><i class="bi bi-calendar-plus"></i> Apply on behalf</a>
                    <a href="leaveallo.php<?= $p ? '?' . $h(http_build_query(['allo_applicantid' => $who, 'allo_academicyear_search' => $lyear])) : '' ?>"><i class="bi bi-gift"></i> Allocation</a>
                    <a class="on" href="leaveadjustment.php"><i class="bi bi-sliders"></i> Adjustment</a>
                    <a href="leave_approval.php"><i class="bi bi-check2-square"></i> Approvals</a>
                </div>
            <?php endif; ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="<?= $isAdmin ? 'lv-grid' : '' ?>">
                <div class="lv-card">
                    <form method="get" class="lv-pick mb-3">
                        <?php if ($isAdmin): ?>
                            <div style="min-width:260px;flex:1;max-width:420px"><label class="form-label" for="who">Person</label>
                                <select class="form-select" id="who" name="who"><?php if ($p): ?><option value="<?= $h($who) ?>" selected><?= $h($p['name'] . ' - ' . $who) ?></option><?php endif; ?></select></div>
                        <?php endif; ?>
                        <div><label class="form-label" for="lyear">Leave year</label>
                            <select class="form-select" id="lyear" name="lyear"><?php foreach ($years as $y): ?><option <?= $y === $lyear ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label" for="ref">or reference</label><input class="form-control" id="ref" name="ref" value="<?= $h($ref) ?>" placeholder="RSD…" style="width:150px"></div>
                        <button class="btn btn-primary"><i class="bi bi-search"></i> Show</button>
                        <?php if (($isAdmin && $who !== '') || $ref !== ''): ?><a class="btn btn-light" href="leaveadjustment.php">Clear</a><?php endif; ?>
                    </form>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <h6 class="fw-bold mb-0"><?= $ref !== '' ? 'Reference ' . $h($ref) : ($p && $isAdmin ? $h($p['name']) . ' · ' : ($isAdmin ? 'Everyone · ' : 'Your adjustments · ')) . $h($lyear) ?> <span class="lv-sub fw-normal">(<?= count($rows) ?>)</span></h6>
                        <?php if ($sum): ?><div class="lv-chips"><?php foreach ($sum as $t => $d): ?><span><?= $h($t) ?>: <b><?= $h(lv_num($d)) ?></b></span><?php endforeach; ?></div><?php endif; ?>
                    </div>
                    <?php if ($p && $bal && $ref === ''): ?>
                        <div class="lv-sub mb-2">Balance now: sick leave <b><?= $h(lv_num($bal['sl'])) ?></b> left of <?= $h(lv_num($bal['sl_credit'])) ?> · casual leave <b><?= $h(lv_num($bal['cl'])) ?></b> left of <?= $h(lv_num($bal['cl_credit'])) ?></div>
                    <?php endif; ?>
                    <?php if (!$rows): ?><div class="rm-empty py-4"><i class="bi bi-inbox"></i>No adjustments found.</div><?php else: ?>
                        <div class="table-responsive"><table class="lv-t"><thead><tr><th>Person</th><th>Days</th><th>Leave type</th><th>For dates</th><th>Reason</th><th>Recorded</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead><tbody>
                            <?php foreach ($rows as $r): ?>
                                <tr>
                                    <td><?php if ($isAdmin): ?><a href="leaveadjustment.php?<?= $h(http_build_query(['who' => $r['adj_applicantid'], 'lyear' => $r['adj_academicyear']])) ?>"><b><?= $h($r['person_name'] ?: $r['adj_applicantid']) ?></b></a><?php else: ?><b><?= $h($r['person_name'] ?: $r['adj_applicantid']) ?></b><?php endif; ?>
                                        <div class="lv-sub"><?= $h($r['adj_applicantid']) ?> · <?= $h($r['leaveadjustmentid']) ?></div></td>
                                    <td><b><?= $h(lv_num($r['adj_day'])) ?></b></td>
                                    <td><?= $h($r['adj_leavetype']) ?><div class="lv-sub"><?= $h($r['adj_academicyear']) ?></div></td>
                                    <td style="white-space:nowrap"><?= $r['adj_fromdate'] ? $h(lv_range($r['adj_fromdate'], $r['adj_todate'])) : '<span class="lv-sub">by day count</span>' ?></td>
                                    <td class="lv-sub" style="max-width:240px"><?= $h($r['adj_reason']) ?: '–' ?></td>
                                    <td style="white-space:nowrap"><?= $h($r['adj_appliedby_name'] ?: $r['adj_appliedby']) ?><div class="lv-sub"><?= $r['adj_regdate'] ? date('d M Y, h:i A', strtotime($r['adj_regdate'])) : '' ?></div></td>
                                    <?php if ($isAdmin): ?><td><?php if ($r['phone']): ?><a class="btn btn-sm btn-light" target="_blank" title="Send on WhatsApp"
                                        href="https://api.whatsapp.com/send?phone=91<?= $h(rawurlencode((string)$r['phone'])) ?>&text=<?= $h(rawurlencode("Dear " . ($r['person_name'] ?: '') . " ({$r['adj_applicantid']}),\n\nYour " . lv_num($r['adj_day']) . " day(s) {$r['adj_leavetype']} has been adjusted in the system.\n\n--RSSI")) ?>"><i class="bi bi-whatsapp text-success"></i></a><?php endif; ?></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </div>

                <?php if ($isAdmin): ?>
                    <form method="post" class="lv-card" id="adjForm" autocomplete="off">
                        <input type="hidden" name="form-type" value="leaveadj">
                        <h6 class="fw-bold mb-1">Record an adjustment</h6>
                        <div class="lv-sub mb-3">The days are added to the person's leave for the year (balance = given − taken). An email is sent to them.</div>
                        <div class="mb-2"><label class="form-label" for="adjWho">Person *</label>
                            <select class="form-select" id="adjWho" name="adj_applicantid" required><?php if ($p): ?><option value="<?= $h($who) ?>" selected><?= $h($p['name'] . ' - ' . $who) ?></option><?php endif; ?></select></div>
                        <div class="lv-seg mb-2">
                            <input type="radio" name="by_days" id="m_dates" value="" checked><label for="m_dates">By dates</label>
                            <input type="radio" name="by_days" id="m_days" value="1"><label for="m_days">By days (salary / other)</label>
                        </div>
                        <div class="row g-2 mb-2" id="datesBox">
                            <div class="col-6"><label class="form-label" for="adj_fromdate">From *</label><input type="date" class="form-control" id="adj_fromdate" name="adj_fromdate"></div>
                            <div class="col-6"><label class="form-label" for="adj_todate">To *</label><input type="date" class="form-control" id="adj_todate" name="adj_todate"></div>
                        </div>
                        <div class="mb-2" id="daysBox" hidden><label class="form-label" for="adj_day">Number of days *</label><input type="number" class="form-control" id="adj_day" name="adj_day" step="0.5" min="0.5" placeholder="e.g. 1 or 0.5"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-7"><label class="form-label" for="adj_leavetype">Leave type *</label><select class="form-select" id="adj_leavetype" name="adj_leavetype" required><option value="">Choose</option><?php foreach ($TYPES as $t): ?><option><?= $h($t) ?></option><?php endforeach; ?></select></div>
                            <div class="col-5"><label class="form-label" for="adj_academicyear">Leave year *</label><select class="form-select" id="adj_academicyear" name="adj_academicyear" required><?php foreach ($years as $y): ?><option <?= $y === $lyear ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?></select></div>
                        </div>
                        <div class="mb-3"><label class="form-label" for="adj_reason">Reason</label><textarea class="form-control" id="adj_reason" name="adj_reason" rows="2" maxlength="1000" placeholder="e.g. Worked on Sunday for the annual function"></textarea></div>
                        <div class="lv-sub mb-2" id="adjCalc"></div>
                        <button class="btn btn-primary w-100" id="adjBtn"><i class="bi bi-check2"></i> Save adjustment</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($isAdmin): ?><script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script><?php endif; ?>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($isAdmin): ?>
        <script>
            (function () {
                const s2 = { ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results || d }), cache: true },
                    minimumInputLength: 2, placeholder: 'Type a name or ID', allowClear: true, theme: 'bootstrap-5', width: '100%' };
                $('#who').select2(s2).on('select2:select', function () { this.form.submit(); });
                $('#adjWho').select2(s2);
                const form = document.getElementById('adjForm'), f = form.adj_fromdate, t = form.adj_todate, d = form.adj_day;
                const mode = () => {
                    const byDays = document.getElementById('m_days').checked;
                    document.getElementById('datesBox').hidden = byDays; document.getElementById('daysBox').hidden = !byDays;
                    f.required = t.required = !byDays; d.required = byDays; f.disabled = t.disabled = byDays; d.disabled = !byDays;
                    calc();
                };
                const count = () => document.getElementById('m_days').checked ? (+d.value || 0) : (f.value && t.value && t.value >= f.value ? Math.round((new Date(t.value) - new Date(f.value)) / 864e5) + 1 : 0);
                const calc = () => { t.min = f.value || ''; const n = count(); document.getElementById('adjCalc').innerHTML = n ? `This adjusts <b>${n} day${n === 1 ? '' : 's'}</b>.` : ''; };
                form.querySelectorAll('[name=by_days]').forEach(r => r.addEventListener('change', mode));
                [f, t, d].forEach(el => el.addEventListener('input', calc));
                form.addEventListener('submit', e => {
                    if (!$('#adjWho').val()) { e.preventDefault(); alert('Please choose the person.'); return; }
                    if (!count()) { e.preventDefault(); alert('Please enter valid dates or a number of days.'); return; }
                    if (!confirm(`Save an adjustment of ${count()} day(s) of ${form.adj_leavetype.value}?`)) { e.preventDefault(); return; }
                    const b = document.getElementById('adjBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                });
                mode();
            })();
        </script>
    <?php endif; ?>
</body>

</html>
