<?php
/*
 * Leave Admin – apply leave on someone's behalf, with their balance in view.
 *   Pick the person and leave year → balance (allocated + adjusted − taken, same rule as leave.php), their leaves
 *   for the year, and the form. The leave is saved like before (leavedb_leavedb, id RSL…, applied by you) and the
 *   person gets the "leaveapply_admin" email. Allocation and adjustment pages are one click away.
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
$TYPES = ['Sick Leave', 'Casual Leave', 'Leave Without Pay', 'Adjustment Leave'];
$OTHER = ['Late entry', 'Timesheet leave', 'Earned/Vacation/Privilege Leave', 'Sabbatical Leave', 'Marriage leave', 'Compensatory leaves', 'Maternity Leave', 'Paternity leaves', 'Compassionate leaves', 'Other'];
$CATS = [
    'Sick Leave' => ['Abdominal/Pelvic pain', 'Anemia', 'Appendicitis / Pancreatitis', 'Asthma / bronchitis / pneumonia', 'Burns', 'Cancer -Carcinoma/ Malignant neoplasm', 'Cardiac related ailments or Heart Disease',
        'Chest Pain', 'Convulsions/ Epilepsy', 'Dental Related Ailments - Tooth Ache / Impacted Tooth', 'Emotional Well Being', 'Digestive System Disorders/Indigestion/Food Poisoning/Diarrhea/Dysentry/Gastritis & Enteritis',
        'Excessive vomiting in pregnancy/Pregnancy induced hypertension', 'Eye Related Ailments -Low Vision/Blindness/Eye Infections', 'Fever/Cough/Cold',
        'Fracture/Injury/Dislocation/Sprain/Strain of joints/Ligaments of knee/Internal derangement/Other Orthopedic related ailments', 'Gynecological Ailments/Disorders -Endometriosis/Fibroids',
        'Haemorrhoids (Piles)/Fissure/Fistula', 'Headache/Nausea/Vomiting', 'Hernia - Inguinal / Umbilical / Ventral', 'Hepatitis', 'Liver Related Ailments', 'Maternity-Normal Delivery/Caesarean Section/Abortion',
        'Nervous Disorders', 'Quarantine Leave', 'Respiratory Related Ailments-Sinusitis/Tonsillitis,/Chronic rhinitis/Nasopharyngitis and pharyngitis/Congenital malformations of nose bronchitis',
        'Skin Related Ailments-Abscess/Swelling', 'Spondilitis/ Intervertebral Disc Disorders / Spondylosis', 'Urinary Tract Infections/Disorders', 'Varicose veins of other sites'],
    'Casual Leave' => $OTHER, 'Leave Without Pay' => $OTHER, 'Adjustment Leave' => $OTHER,
];
$years = lv_year_options(5);
$person = function ($id) use ($con) {
    $r = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, email, phone, position AS info, 'Associate' AS kind FROM rssimyaccount_members WHERE associatenumber = $1
        UNION ALL SELECT student_id, studentname, emailaddress, contact, category, 'Student' FROM rssimyprofile_student WHERE student_id = $1 LIMIT 1", [$id]);
    return $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
};

// ---------- Apply leave ----------
if (($_POST['form-type'] ?? '') === 'leaveapply') {
    $who = strtoupper(trim((string)($_POST['applicantid'] ?? '')));
    $from = (string)($_POST['fromdate'] ?? '');
    $to = (string)($_POST['todate'] ?? '');
    $type = (string)($_POST['typeofleave'] ?? '');
    $cat = trim((string)($_POST['creason'] ?? ''));
    $comment = htmlspecialchars(trim((string)($_POST['comment'] ?? '')), ENT_QUOTES, 'UTF-8');   // stored escaped, as before
    $half = !empty($_POST['is_userh']) ? 1 : 0;
    $lyear = in_array($_POST['lyear'] ?? '', $years, true) ? $_POST['lyear'] : lv_current_year();
    $p = $who !== '' ? $person($who) : null;
    $isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    $err = !$p ? 'Please choose the person.' : (!$isDate($from) || !$isDate($to) ? 'Please choose the dates.' : ($to < $from ? 'The end date is before the start date.'
        : (!in_array($type, $TYPES, true) ? 'Please choose the leave type.' : ($cat === '' || !in_array($cat, $CATS[$type], true) ? 'Please choose the category.' : ''))));
    if (!$err) {
        $diff = (strtotime($to) - strtotime($from)) / 86400 + 1;
        $day = $half === 1 ? round($diff) / 2 : round($diff);
        $leaveid = 'RSL' . time();
        for ($t = time(); pg_num_rows(pg_query_params($con, "SELECT 1 FROM leavedb_leavedb WHERE leaveid = $1", [$leaveid])); ) $leaveid = 'RSL' . (++$t);   // keep the reference unique
        $now = date('Y-m-d H:i:s');
        $ok = pg_query_params($con, "INSERT INTO leavedb_leavedb (timestamp, leaveid, applicantid, fromdate, todate, typeofleave, creason, comment, appliedby, lyear, days, halfday)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12)", [$now, $leaveid, $who, $from, $to, $type, $cat, $comment, $associatenumber, $lyear, $day, $half]);
        if ($ok && pg_affected_rows($ok) === 1) {
            if (!empty($p['email'])) {
                sendEmail("leaveapply_admin", [
                    "leaveid" => $leaveid, "applicantid" => $who, "applicantname" => $p['name'], "fromdate" => date("d/m/Y", strtotime($from)), "todate" => date("d/m/Y", strtotime($to)),
                    "typeofleave" => $type, "category" => $cat, "day" => $day, "now" => $now,
                ], $p['email'], false);
            }
            $_SESSION['la_msg'] = ['ok', "Leave applied for {$p['name']} ($who): " . lv_num($day) . ' day' . ($day == 1 ? '' : 's') . " of $type, " . lv_range($from, $to) . ". Reference $leaveid."];
        } else $_SESSION['la_msg'] = ['bad', 'Could not save the leave. Please try again.'];
    } else $_SESSION['la_msg'] = ['bad', $err];
    header('Location: leave_admin.php?' . http_build_query(['who' => $who, 'lyear' => $lyear]));
    exit;
}

// ---------- Page data ----------
$who = strtoupper(trim((string)($_GET['who'] ?? $_POST['get_appid'] ?? '')));
$lyear = in_array($_GET['lyear'] ?? $_POST['lyear'] ?? '', $years, true) ? ($_GET['lyear'] ?? $_POST['lyear']) : lv_current_year();
$p = $who !== '' ? $person($who) : null;
$bal = $p ? lv_balance($con, $who, $lyear) : null;
$lwp = 0.0;
$mine = [];
if ($p) {
    $lwp = (float)pg_fetch_result(pg_query_params($con, "SELECT COALESCE((SELECT SUM(days) FROM leavedb_leavedb WHERE applicantid = $1 AND lyear = $2 AND typeofleave IN ('Leave Without Pay', 'Adjustment Leave') AND (status IS NULL OR status <> 'Rejected')), 0)
        - COALESCE((SELECT SUM(adj_day) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_academicyear = $2 AND adj_leavetype IN ('Leave Without Pay', 'Adjustment Leave')), 0)", [$who, $lyear]), 0, 0);
    $mine = pg_fetch_all(pg_query_params($con, "SELECT l.*, a.fullname AS applied_by_name, r.fullname AS reviewer_name FROM leavedb_leavedb l LEFT JOIN rssimyaccount_members a ON a.associatenumber = l.appliedby LEFT JOIN rssimyaccount_members r ON r.associatenumber = l.reviewer_id
        WHERE l.applicantid = $1 AND l.lyear = $2 ORDER BY l.fromdate DESC, l.timestamp DESC", [$who, $lyear])) ?: [];
}
// Without a person: leave recently applied on someone's behalf
$recent = $p ? [] : (pg_fetch_all(pg_query_params($con, "SELECT l.*, COALESCE(m.fullname, s.studentname) AS person_name, a.fullname AS applied_by_name
    FROM leavedb_leavedb l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.applicantid LEFT JOIN rssimyprofile_student s ON s.student_id = l.applicantid
    LEFT JOIN rssimyaccount_members a ON a.associatenumber = l.appliedby
    WHERE l.lyear = $1 AND COALESCE(l.appliedby, '') <> '' AND l.appliedby <> l.applicantid ORDER BY l.timestamp DESC LIMIT 25", [$lyear])) ?: []);
$msg = $_SESSION['la_msg'] ?? null;
unset($_SESSION['la_msg']);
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .lv-nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .lv-nav a { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; color: #3c4b6b; font-size: .84rem; font-weight: 600; text-decoration: none; }
        .lv-nav a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
        .lv-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; }
        .lv-pick { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .lv-pick .form-label, .lv-form .form-label { font-size: .76rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
        .lv-grid { display: grid; grid-template-columns: minmax(0, 1fr) 400px; gap: 16px; align-items: start; }
        @media (max-width: 1199px) { .lv-grid { grid-template-columns: 1fr; } }
        .lv-who { display: flex; gap: 12px; align-items: center; }
        .lv-av { width: 44px; height: 44px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
        .lv-bal { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
        @media (max-width: 700px) { .lv-bal { grid-template-columns: 1fr; } }
        .lv-b { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px; }
        .lv-b .k { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .lv-b .v { font-size: 1.6rem; font-weight: 700; line-height: 1.2; }
        .lv-b .v.neg { color: #b42318; }
        .lv-b .n { font-size: .76rem; color: var(--rm-sub); }
        .lv-b .bar { height: 5px; background: #eef1f5; border-radius: 5px; overflow: hidden; margin-top: 6px; }
        .lv-b .bar i { display: block; height: 100%; background: var(--rm-brand); }
        .lv-sub { font-size: .78rem; color: var(--rm-sub); }
        table.lv-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.lv-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.lv-t td { padding: 9px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .lv-calc { border-radius: 10px; background: var(--rm-soft, #f6f8fb); padding: 10px 12px; font-size: .86rem; }
        .lv-calc.warn { background: #fff7e6; color: #7a4b00; }
        .lv-form .select2-container { width: 100% !important; }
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
            <div class="lv-nav">
                <a class="on" href="leave_admin.php"><i class="bi bi-calendar-plus"></i> Apply on behalf</a>
                <a href="leaveallo.php<?= $p ? '?' . $h(http_build_query(['allo_applicantid' => $who, 'allo_academicyear_search' => $lyear])) : '' ?>"><i class="bi bi-gift"></i> Allocation</a>
                <a href="leaveadjustment.php<?= $p ? '?' . $h(http_build_query(['who' => $who, 'lyear' => $lyear])) : '' ?>"><i class="bi bi-sliders"></i> Adjustment</a>
                <a href="leave_approval.php"><i class="bi bi-check2-square"></i> Approvals</a>
            </div>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <form method="get" class="lv-card lv-pick mb-3">
                <div style="min-width:300px;flex:1;max-width:480px"><label class="form-label" for="who">Person</label>
                    <select class="form-select" id="who" name="who"><?php if ($p): ?><option value="<?= $h($who) ?>" selected><?= $h($p['name'] . ' - ' . $who) ?></option><?php endif; ?></select></div>
                <div><label class="form-label" for="lyear">Leave year</label>
                    <select class="form-select" id="lyear" name="lyear"><?php foreach ($years as $y): ?><option <?= $y === $lyear ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?></select></div>
                <button class="btn btn-primary"><i class="bi bi-search"></i> Show</button>
                <?php if ($p): ?><a class="btn btn-light" href="leave_admin.php">Clear</a><?php endif; ?>
            </form>

            <?php if (!$p): ?>
                <div class="lv-card">
                    <h6 class="fw-bold mb-1">Leave applied on someone's behalf · <?= $h($lyear) ?></h6>
                    <div class="lv-sub mb-2">Choose a person above to see their balance and apply leave for them.</div>
                    <?php if (!$recent): ?><div class="rm-empty py-4"><i class="bi bi-inbox"></i>None yet this leave year.</div><?php else: ?>
                        <div class="table-responsive"><table class="lv-t"><thead><tr><th>Person</th><th>Dates</th><th>Days</th><th>Type</th><th>Status</th><th>Applied by</th></tr></thead><tbody>
                            <?php foreach ($recent as $l): ?>
                                <tr><td><a href="leave_admin.php?<?= $h(http_build_query(['who' => $l['applicantid'], 'lyear' => $lyear])) ?>"><b><?= $h($l['person_name'] ?: $l['applicantid']) ?></b></a><div class="lv-sub"><?= $h($l['applicantid']) ?></div></td>
                                    <td><?= $h(lv_range($l['fromdate'], $l['todate'])) ?></td><td><?= $h(lv_num($l['days'])) ?><?= (int)$l['halfday'] === 1 ? ' <span class="lv-sub">half day</span>' : '' ?></td>
                                    <td><?= $h($l['typeofleave']) ?><div class="lv-sub"><?= $h($l['creason']) ?></div></td><td><?= lv_pill($l['status']) ?></td>
                                    <td><?= $h($l['applied_by_name'] ?: $l['appliedby']) ?><div class="lv-sub"><?= $l['timestamp'] ? date('d M Y', strtotime($l['timestamp'])) : '' ?></div></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="lv-grid">
                    <div>
                        <div class="lv-card mb-3">
                            <div class="lv-who mb-3"><span class="lv-av"><?= $h(mb_strtoupper(mb_substr((string)$p['name'], 0, 1))) ?></span>
                                <div><div class="fw-bold"><?= $h($p['name']) ?></div><div class="lv-sub"><?= $h($who) ?> · <?= $h($p['kind']) ?><?= $p['info'] ? ' · ' . $h($p['info']) : '' ?> · leave year <?= $h($lyear) ?></div></div></div>
                            <div class="lv-bal">
                                <?php foreach (['sl' => 'Sick leave', 'cl' => 'Casual leave'] as $k => $label): $cr = $bal[$k . '_credit']; $used = $bal[$k . '_used']; $left = $bal[$k]; ?>
                                    <div class="lv-b"><div class="k"><?= $label ?> left</div><div class="v <?= $left < 0 ? 'neg' : '' ?>"><?= $h(lv_num($left)) ?></div>
                                        <div class="n"><?= $h(lv_num($used)) ?> taken of <?= $h(lv_num($cr)) ?> given</div><div class="bar"><i style="width:<?= $cr > 0 ? min(100, round(100 * $used / $cr)) : ($used > 0 ? 100 : 0) ?>%"></i></div></div>
                                <?php endforeach; ?>
                                <div class="lv-b"><div class="k">Without pay / adjustment</div><div class="v"><?= $h(lv_num($lwp)) ?></div><div class="n">days taken, after adjustments</div></div>
                            </div>
                            <div class="lv-sub mt-2">Balance = given (allocation + adjustment) − taken. Pending requests count as taken; rejected ones don't.</div>
                        </div>

                        <div class="lv-card">
                            <h6 class="fw-bold mb-2">Their leave in <?= $h($lyear) ?> <span class="lv-sub fw-normal">(<?= count($mine) ?>)</span></h6>
                            <?php if (!$mine): ?><div class="rm-empty py-4"><i class="bi bi-calendar"></i>No leave this year.</div><?php else: ?>
                                <div class="table-responsive"><table class="lv-t"><thead><tr><th>Dates</th><th>Days</th><th>Type</th><th>Status</th><th>Applied by</th><th>Reference</th></tr></thead><tbody>
                                    <?php foreach ($mine as $l): ?>
                                        <tr><td style="white-space:nowrap"><?= $h(lv_range($l['fromdate'], $l['todate'])) ?></td>
                                            <td><?= $h(lv_num($l['days'])) ?><?= (int)$l['halfday'] === 1 ? '<div class="lv-sub">half day</div>' : '' ?></td>
                                            <td><?= $h($l['typeofleave']) ?><div class="lv-sub"><?= $h(mb_strimwidth((string)$l['creason'], 0, 60, '…')) ?></div></td>
                                            <td><?= lv_pill($l['status']) ?><?= ($l['reviewer_id'] ?? '') !== '' ? '<div class="lv-sub">by ' . $h(($l['reviewer_name'] ?? '') ?: 'System') . '</div>' : '' ?></td>
                                            <td><?= $l['appliedby'] === $l['applicantid'] ? 'Self' : $h($l['applied_by_name'] ?: $l['appliedby']) ?><div class="lv-sub"><?= $l['timestamp'] ? date('d M Y', strtotime($l['timestamp'])) : '' ?></div></td>
                                            <td class="lv-sub"><?= $h($l['leaveid']) ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody></table></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="post" class="lv-card lv-form" id="applyForm" autocomplete="off">
                        <input type="hidden" name="form-type" value="leaveapply">
                        <input type="hidden" name="applicantid" value="<?= $h($who) ?>">
                        <input type="hidden" name="lyear" value="<?= $h($lyear) ?>">
                        <h6 class="fw-bold mb-1">Apply leave for <?= $h(strtok((string)$p['name'], ' ')) ?></h6>
                        <div class="lv-sub mb-3">It is saved in <?= $h($lyear) ?>, shows you as "applied by", and <?= $p['email'] ? 'an email goes to ' . $h($p['email']) : 'no email is sent (no email on record)' ?>.</div>
                        <div class="row g-2 mb-2">
                            <div class="col-6"><label class="form-label" for="fromdate">From *</label><input type="date" class="form-control" id="fromdate" name="fromdate" required></div>
                            <div class="col-6"><label class="form-label" for="todate">To *</label><input type="date" class="form-control" id="todate" name="todate" required></div>
                        </div>
                        <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="is_userh" id="is_userh" value="1"> <span class="small">Half day</span></label>
                        <div class="mb-2"><label class="form-label" for="typeofleave">Type of leave *</label>
                            <select class="form-select" id="typeofleave" name="typeofleave" required><option value="">Choose</option><?php foreach ($TYPES as $t): ?><option><?= $h($t) ?></option><?php endforeach; ?></select></div>
                        <div class="mb-2"><label class="form-label" for="creason">Category *</label>
                            <select class="form-select" id="creason" name="creason" required disabled><option value="">Choose the type first</option></select></div>
                        <div class="mb-3"><label class="form-label" for="comment">Remarks</label><textarea class="form-control" id="comment" name="comment" rows="2" maxlength="1000"></textarea></div>
                        <div class="lv-calc mb-3" id="calc">Choose the dates to see how many days this is.</div>
                        <button class="btn btn-primary w-100" id="applyBtn"><i class="bi bi-check2"></i> Apply leave</button>
                    </form>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            $('#who').select2({
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results || d }), cache: true },
                minimumInputLength: 2, placeholder: 'Type a name or ID', allowClear: true, theme: 'bootstrap-5', width: '100%'
            }).on('select2:select', function () { this.form.submit(); });
            const form = document.getElementById('applyForm');
            if (!form) return;
            const CATS = <?= json_encode($CATS) ?>;
            const BAL = <?= json_encode($bal ? ['Sick Leave' => $bal['sl'], 'Casual Leave' => $bal['cl']] : []) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const f = form.fromdate, t = form.todate, half = form.is_userh, type = form.typeofleave, cat = form.creason;
            const num = n => String(Math.round(n * 100) / 100);
            type.addEventListener('change', () => {
                const list = CATS[type.value] || [];
                cat.innerHTML = list.length ? '<option value="">Choose</option>' + list.map(c => `<option>${esc(c)}</option>`).join('') : '<option value="">Choose the type first</option>';
                cat.disabled = !list.length; calc();
            });
            const days = () => {
                if (!f.value || !t.value || t.value < f.value) return null;
                const d = Math.round((new Date(t.value) - new Date(f.value)) / 864e5) + 1;
                return half.checked ? d / 2 : d;
            };
            function calc() {
                t.min = f.value || '';
                const box = document.getElementById('calc'), d = days();
                box.classList.remove('warn');
                if (f.value && t.value && t.value < f.value) { box.textContent = 'The end date is before the start date.'; box.classList.add('warn'); return; }
                if (d === null) { box.textContent = 'Choose the dates to see how many days this is.'; return; }
                let txt = `<b>${num(d)} day${d === 1 ? '' : 's'}</b>${half.checked ? ' (half day)' : ''}`;
                if (type.value in BAL) {
                    const after = BAL[type.value] - d;
                    txt += ` · ${esc(type.value.toLowerCase())} left after this: <b>${num(after)}</b>`;
                    if (after < 0) { txt += '<br>This is more than the balance. You can still apply, or choose Leave Without Pay.'; box.classList.add('warn'); }
                }
                box.innerHTML = txt;
            }
            [f, t, half].forEach(el => el.addEventListener('change', calc));
            form.addEventListener('submit', e => {
                if (days() === null) { e.preventDefault(); alert('Please choose valid dates.'); return; }
                if (!confirm(`Apply ${num(days())} day(s) of ${type.value || 'leave'}?`)) { e.preventDefault(); return; }
                const b = document.getElementById('applyBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });
        })();
    </script>
</body>

</html>
