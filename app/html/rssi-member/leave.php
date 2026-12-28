<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// Leave year runs April to March
$lyear = (date('m') <= 3) ? (date('Y') - 1) . '-' . date('Y') : date('Y') . '-' . (date('Y') + 1);
$currentAcademicYear = $lyear;
$today = date('Y-m-d');
$canApply = ($filterstatus == 'Active');
$isIntern = ($position === 'Intern');
$allowedTypes = ['Sick Leave', 'Casual Leave', $isIntern ? 'Adjustment Leave' : 'Leave Without Pay'];
$LEAVE_DOC_FOLDER = '1zbevlcQJg2sZcldp23ix1uGqy5cy5Un-Sy8x8cwz0L15GRhSSdFy0k7HjMjraVwefgB6TfL0';

/* ------------------------------------------------------------------ balances */
function leave_balances($con, string $who, string $lyear): array
{
    $r = pg_query_params($con, "SELECT
            (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Sick Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS sl_used,
            (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Casual Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS cl_used,
            (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Sick Leave' AND adj_academicyear = $2) AS sl_adj,
            (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Casual Leave' AND adj_academicyear = $2) AS cl_adj,
            (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Sick Leave' AND allo_academicyear = $2) AS sl_allo,
            (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Casual Leave' AND allo_academicyear = $2) AS cl_allo", [$who, $lyear]);
    $b = $r ? pg_fetch_assoc($r) : [];
    $f = fn($k) => (float)($b[$k] ?? 0);
    return [
        'sl_credit' => $f('sl_allo') + $f('sl_adj'), 'sl_used' => $f('sl_used'), 'sl' => $f('sl_allo') + $f('sl_adj') - $f('sl_used'),
        'cl_credit' => $f('cl_allo') + $f('cl_adj'), 'cl_used' => $f('cl_used'), 'cl' => $f('cl_allo') + $f('cl_adj') - $f('cl_used'),
    ];
}
$bal = leave_balances($con, $associatenumber, $lyear);
$slbalance = $bal['sl'];
$clbalance = $bal['cl'];
$num = fn($n) => rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.');

/* ------------------------------------------------------------------ apply */
$formErrors = [];
$old = [];
if (($_POST['form-type'] ?? '') === 'leaveapply') {
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    $fromdate = $p('fromdate');
    $todate = $p('todate');
    $typeofleave = $p('typeofleave');
    $creason = $p('creason') !== '' ? $p('creason') : null;
    $shift = $p('shift') !== '' ? $p('shift') : null;
    $applicantcomment = htmlspecialchars($p('applicantcomment'), ENT_QUOTES, 'UTF-8'); // stored escaped, as before
    $ack = ($_POST['ack'] ?? '') === '1' ? '1' : '0';
    $halfday = ($_POST['is_userh'] ?? '') === '1' ? 1 : 0;
    $old = compact('fromdate', 'todate', 'typeofleave', 'creason', 'shift', 'halfday') + ['applicantcomment' => $p('applicantcomment'), 'ack' => $ack];

    $validDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    if (!$canApply) $formErrors[] = 'Only active associates can apply for leave.';
    if (!$validDate($fromdate) || !$validDate($todate)) $formErrors[] = 'Choose a start date and an end date.';
    elseif ($todate < $fromdate) $formErrors[] = 'The end date cannot be before the start date.';
    if (!in_array($typeofleave, $allowedTypes, true)) $formErrors[] = 'Choose the type of leave.';
    if (in_array($typeofleave, ['Sick Leave', 'Casual Leave'], true) && !$creason) $formErrors[] = 'Choose the leave category.';

    if (!$formErrors) {
        $span = (int)round((strtotime($todate) - strtotime($fromdate)) / 86400) + 1;
        if ($halfday && $span !== 1) $formErrors[] = 'A half day can only be taken for a single date.';
        if ($halfday && !$shift) $formErrors[] = 'Choose which half of the day you will be away.';
        $day = $halfday ? $span / 2 : $span;
        if ($typeofleave === 'Casual Leave' && $fromdate <= $today) $formErrors[] = 'Casual Leave can only be applied for future dates. For today or past dates, use Sick Leave or ' . ($isIntern ? 'Adjustment Leave' : 'Leave Without Pay') . '.';
        if ($typeofleave === 'Sick Leave' && $day > $slbalance) $formErrors[] = 'You have ' . $num($slbalance) . ' day(s) of Sick Leave left, but this request is for ' . $num($day) . '.';
        if ($typeofleave === 'Casual Leave' && $day > $clbalance) $formErrors[] = 'You have ' . $num($clbalance) . ' day(s) of Casual Leave left, but this request is for ' . $num($day) . '.';
        if ($typeofleave === 'Sick Leave' && $day > 2 && $ack !== '1') $formErrors[] = 'Please confirm that you will submit medical documents (needed for more than 2 days of Sick Leave).';

        // Half days: Sick and Casual Leave cannot be mixed on the same date (Leave Without Pay is fine)
        if (!$formErrors && $halfday) {
            $r = pg_query_params($con, "SELECT typeofleave FROM leavedb_leavedb WHERE applicantid = $1 AND fromdate = $2 AND halfday = 1 AND (status IS NULL OR status <> 'Rejected') LIMIT 1", [$associatenumber, $fromdate]);
            $existing = ($r && pg_num_rows($r) > 0) ? pg_fetch_result($r, 0, 0) : null;   // no half day on that date yet: no row (reading row 0 would print a warning and stop the redirect)
            if ($existing && in_array($existing, ['Sick Leave', 'Casual Leave'], true) && in_array($typeofleave, ['Sick Leave', 'Casual Leave'], true) && $existing !== $typeofleave) {
                $formErrors[] = "You already have a half-day $existing on this date. Sick and Casual Leave cannot be mixed on one day; apply for the same type or use Leave Without Pay.";
            }
        }
    }

    // Supporting document (optional)
    $doclink = null;
    $file = $_FILES['medicalcertificate'] ?? null;
    if (!$formErrors && $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK) $formErrors[] = 'The document could not be uploaded. Please try again.';
        elseif ($file['size'] > 10 * 1024 * 1024) $formErrors[] = 'The document must be 10 MB or smaller.';
        else {
            $leaveid = 'RSL' . time();
            $doclink = uploadeToDrive($file, $LEAVE_DOC_FOLDER, "doc_{$leaveid}_{$associatenumber}_" . time());
            if ($doclink === null) $formErrors[] = 'The document could not be saved. Please try again.';
        }
    }

    if (!$formErrors) {
        $leaveid = $leaveid ?? ('RSL' . time());
        $now = date('Y-m-d H:i:s');
        $ok = pg_query_params(
            $con,
            "INSERT INTO leavedb_leavedb (timestamp, leaveid, applicantid, fromdate, todate, typeofleave, creason, appliedby, lyear, applicantcomment, days, halfday, doc, ack, shift)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14, $15)",
            [$now, $leaveid, $associatenumber, $fromdate, $todate, $typeofleave, $creason, $associatenumber, $currentAcademicYear, $applicantcomment, $day, $halfday, $doclink, $ack, $shift]
        );
        if ($ok) {
            $sup = pg_query_params($con, "SELECT COALESCE(NULLIF(s.alt_email, ''), s.email) FROM rssimyaccount_members m JOIN rssimyaccount_members s ON s.associatenumber = m.supervisor WHERE m.associatenumber = $1", [$associatenumber]);
            $supervisorEmail = ($sup && pg_num_rows($sup)) ? (string)pg_fetch_result($sup, 0, 0) : '';
            if (!empty($email)) {
                sendEmail("leaveapply", [
                    "leaveid" => $leaveid,
                    "applicantid" => $associatenumber,
                    "applicantname" => $fullname,
                    "fromdate" => date("d/m/Y", strtotime($fromdate)),
                    "todate" => date("d/m/Y", strtotime($todate)),
                    "typeofleave" => $typeofleave,
                    "category" => $creason,
                    "day" => $day,
                    "now" => date("d/m/Y g:i a", strtotime($now)),
                ], $email, true, $supervisorEmail);
            }
            $_SESSION['leave_flash'] = ['id' => $leaveid, 'type' => $typeofleave, 'days' => $day, 'from' => $fromdate, 'to' => $todate];
            header('Location: leave.php');
            exit;
        }
        $formErrors[] = 'Your leave request could not be saved. Please try again.';
    }
}
$flash = $_SESSION['leave_flash'] ?? null;
unset($_SESSION['leave_flash']);

/* ------------------------------------------------------------------ recent requests */
$recent = [];
$r = pg_query_params($con, "SELECT leaveid, fromdate, todate, typeofleave, days, halfday, status, timestamp FROM leavedb_leavedb WHERE applicantid = $1 AND lyear = $2 ORDER BY timestamp DESC NULLS LAST LIMIT 5", [$associatenumber, $lyear]);
if ($r) $recent = pg_fetch_all($r) ?: [];
$statusPill = function ($s) use ($h) {
    $s = $s ?: 'Pending';
    $cls = ['Approved' => 'ok', 'Rejected' => 'bad', 'Pending' => 'wait', 'Under review' => 'wait'][$s] ?? 'muted';
    return '<span class="rm-pill ' . $cls . '">' . $h($s) . '</span>';
};
$fmtRange = function ($a, $b) {
    $a = strtotime($a); $b = strtotime($b);
    if ($a === $b) return date('d M Y', $a);
    return date('Y', $a) === date('Y', $b) ? date('d M', $a) . ' – ' . date('d M Y', $b) : date('d M Y', $a) . ' – ' . date('d M Y', $b);
};
$typeOptions = [
    'Sick Leave' => ['icon' => 'bi-thermometer-half', 'hint' => 'Illness or a medical reason. Documents needed for more than 2 days.', 'bal' => $slbalance],
    'Casual Leave' => ['icon' => 'bi-sun', 'hint' => 'Planned time off. Future dates only.', 'bal' => $clbalance],
];
if ($isIntern) $typeOptions['Adjustment Leave'] = ['icon' => 'bi-arrow-left-right', 'hint' => 'Time you will make up later.', 'bal' => null];
else $typeOptions['Leave Without Pay'] = ['icon' => 'bi-calendar-x', 'hint' => 'Unpaid leave when no balance is left.', 'bal' => null];
?>
<!doctype html>
<html lang="en">

<head>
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
    <!-- Shared modern look (colours, cards, tables, forms) -->
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .lv-grid { display: grid; grid-template-columns: 320px minmax(0, 1fr); gap: 18px; align-items: start; }
        @media (max-width: 991px) { .lv-grid { grid-template-columns: 1fr; } }
        .lv-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 18px 20px; margin-bottom: 16px; }
        .lv-card h2 { font-size: 1rem; font-weight: 650; margin: 0 0 2px; }
        .lv-card .sub { color: var(--rm-sub); font-size: .82rem; margin-bottom: 14px; }
        .bal { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-top: 1px solid #eef1f5; }
        .bal:first-of-type { border-top: 0; padding-top: 2px; }
        .bal .ic { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; background: var(--rm-brand-soft); color: var(--rm-brand); font-size: 1.1rem; flex: none; }
        .bal .t { font-weight: 600; font-size: .92rem; }
        .bal .m { font-size: .76rem; color: var(--rm-sub); }
        .bal .v { margin-left: auto; text-align: right; }
        .bal .v b { font-size: 1.5rem; line-height: 1; display: block; }
        .bal .v span { font-size: .72rem; color: var(--rm-sub); }
        .bal .bar { height: 5px; border-radius: 99px; background: #eef1f5; margin-top: 6px; overflow: hidden; }
        .bal .bar i { display: block; height: 100%; background: var(--rm-brand); border-radius: 99px; }
        .links a { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 9px; color: #334155; text-decoration: none; font-size: .9rem; }
        .links a:hover { background: var(--rm-soft); color: var(--rm-brand); }
        .recent .it { display: flex; gap: 10px; align-items: flex-start; padding: 9px 0; border-top: 1px solid #eef1f5; font-size: .86rem; }
        .recent .it:first-child { border-top: 0; }
        .recent .it .d { font-weight: 600; }
        .step-h { display: flex; align-items: center; gap: 10px; margin: 4px 0 12px; }
        .step-h .n { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .8rem; display: flex; align-items: center; justify-content: center; }
        .step-h .t { font-weight: 650; }
        .sec { padding: 4px 0 18px; border-bottom: 1px solid #eef1f5; margin-bottom: 18px; }
        .sec:last-of-type { border-bottom: 0; }
        .summary { display: flex; align-items: center; gap: 10px; background: var(--rm-soft); border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px 12px; font-size: .9rem; margin-top: 12px; }
        .summary b { font-size: 1.05rem; }
        .halves { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .chip { position: relative; margin: 0; }
        .chip input { position: absolute; opacity: 0; pointer-events: none; }
        .chip span { display: inline-block; border: 1px solid var(--rm-line); border-radius: 999px; padding: 6px 14px; font-size: .86rem; cursor: pointer; background: #fff; }
        .chip input:checked + span { background: var(--rm-brand-soft); border-color: var(--rm-brand); color: var(--rm-brand); font-weight: 600; }
        .chip input:focus-visible + span { box-shadow: 0 0 0 3px rgba(53, 103, 214, .2); }
        .types { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
        @media (max-width: 767px) { .types { grid-template-columns: 1fr; } }
        .type { position: relative; display: block; border: 1.5px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; cursor: pointer; margin: 0; transition: border-color .15s, background .15s; }
        .type input { position: absolute; opacity: 0; pointer-events: none; }
        .type .h { display: flex; align-items: center; gap: 8px; font-weight: 600; font-size: .93rem; }
        .type .h i { color: var(--rm-brand); }
        .type .b { margin-left: auto; font-size: .76rem; font-weight: 600; color: var(--rm-sub); }
        .type .s { font-size: .78rem; color: var(--rm-sub); margin-top: 4px; }
        .type .why { font-size: .76rem; color: #a61b1b; margin-top: 6px; display: none; }
        .type:has(input:checked) { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .type:has(input:focus-visible) { box-shadow: 0 0 0 3px rgba(53, 103, 214, .2); }
        .type.off { cursor: not-allowed; background: #fafbfc; }
        .type.off .h, .type.off .s { opacity: .55; }
        .type.off .why { display: block; }
        .req { color: #dc2626; margin-left: 2px; }
        .actions { display: flex; justify-content: flex-end; gap: 10px; padding-top: 4px; }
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
                <div class="alert alert-success alert-dismissible d-flex gap-2 align-items-start" role="alert">
                    <i class="bi bi-check2-circle fs-5"></i>
                    <div><b>Leave request sent.</b> <?php echo $h($flash['type']); ?>, <?php echo $h($fmtRange($flash['from'], $flash['to'])); ?> (<?php echo $h($num($flash['days'])); ?> day<?php echo (float)$flash['days'] == 1 ? '' : 's'; ?>). Reference <b><?php echo $h($flash['id']); ?></b>. Your supervisor has been informed.</div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if ($formErrors): ?>
                <div class="alert alert-danger" role="alert">
                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle"></i> Your request was not sent:</div>
                    <ul class="mb-0 ps-3"><?php foreach ($formErrors as $e): ?><li><?php echo $h($e); ?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>
            <?php if (!$canApply): ?>
                <div class="alert alert-warning"><i class="bi bi-lock"></i> Leave can only be applied for by active associates. You can still see your balance and records.</div>
            <?php endif; ?>

            <div class="lv-grid">
                <!-- Left: balance, links, recent requests -->
                <aside>
                    <div class="lv-card">
                        <h2>Your leave balance</h2>
                        <div class="sub">Leave year <?php echo $h($lyear); ?>. Credits are added by the 5th of each month.</div>
                        <?php foreach ([['Sick Leave', 'bi-thermometer-half', 'sl'], ['Casual Leave', 'bi-sun', 'cl']] as [$label, $icon, $k]):
                            $credit = $bal[$k . '_credit']; $left = $bal[$k];
                            $pct = $credit > 0 ? max(0, min(100, $left / $credit * 100)) : 0; ?>
                            <div class="bal">
                                <div class="ic"><i class="bi <?php echo $icon; ?>"></i></div>
                                <div class="flex-grow-1">
                                    <div class="t"><?php echo $label; ?></div>
                                    <div class="m"><?php echo $num($bal[$k . '_used']); ?> used of <?php echo $num($credit); ?> credited</div>
                                    <div class="bar"><i style="width: <?php echo round($pct); ?>%"></i></div>
                                </div>
                                <div class="v"><b><?php echo $num($left); ?></b><span>days left</span></div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="lv-card">
                        <h2 class="mb-2">Recent requests</h2>
                        <?php if ($recent): ?>
                            <div class="recent">
                                <?php foreach ($recent as $lv): ?>
                                    <div class="it">
                                        <div class="flex-grow-1">
                                            <div class="d"><?php echo $h($fmtRange($lv['fromdate'], $lv['todate'])); ?></div>
                                            <div class="rm-meta"><?php echo $h($lv['typeofleave']); ?> · <?php echo $h($num($lv['days'])); ?> day<?php echo (float)$lv['days'] == 1 ? '' : 's'; ?> · <?php echo $h($lv['leaveid']); ?></div>
                                        </div>
                                        <?php echo $statusPill($lv['status']); ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="rm-meta">No leave requests yet this year.</div>
                        <?php endif; ?>
                        <div class="links mt-2 border-top pt-2">
                            <a href="my_leave.php"><i class="bi bi-journal-text"></i> My leave record</a>
                            <a href="leaveallo.php"><i class="bi bi-bar-chart"></i> Leave allocation report</a>
                        </div>
                    </div>
                </aside>

                <!-- Right: the request -->
                <div class="lv-card">
                    <h2>Apply for leave</h2>
                    <div class="sub">Your supervisor gets an email as soon as you send the request.</div>

                    <form autocomplete="off" name="leaveapply" id="leaveapply" action="leave.php" method="POST" enctype="multipart/form-data" novalidate>
                        <fieldset <?php echo $canApply ? '' : 'disabled'; ?>>
                            <input type="hidden" name="form-type" value="leaveapply">

                            <div class="sec">
                                <div class="step-h"><span class="n">1</span><span class="t">When</span></div>
                                <div class="row g-3">
                                    <div class="col-sm-6">
                                        <label for="fromdate" class="form-label">Start date<span class="req">*</span></label>
                                        <input type="date" class="form-control" name="fromdate" id="fromdate" required value="<?php echo $h($old['fromdate'] ?? ''); ?>">
                                    </div>
                                    <div class="col-sm-6">
                                        <label for="todate" class="form-label">End date<span class="req">*</span></label>
                                        <input type="date" class="form-control" name="todate" id="todate" required value="<?php echo $h($old['todate'] ?? ''); ?>">
                                    </div>
                                </div>
                                <div class="form-check form-switch mt-3">
                                    <input class="form-check-input" type="checkbox" role="switch" name="is_userh" id="is_userh" value="1" disabled <?php echo !empty($old['halfday']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="is_userh">Half day <span class="rm-meta" id="halfHint">(only for a single date)</span></label>
                                </div>
                                <div id="shiftField" hidden>
                                    <div class="halves" role="radiogroup" aria-label="Which half">
                                        <?php $shifts = ($job_type != 'Full-time')
                                            ? ['MFH' => 'Morning – first half', 'MSH' => 'Morning – second half', 'AFH' => 'Afternoon – first half', 'ASH' => 'Afternoon – second half']
                                            : ['MOR' => 'Morning', 'AFN' => 'Afternoon'];
                                        foreach ($shifts as $code => $label): ?>
                                            <label class="chip"><input type="radio" name="shift" value="<?php echo $code; ?>" <?php echo ($old['shift'] ?? '') === $code ? 'checked' : ''; ?>><span><?php echo $h($label); ?></span></label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <input type="hidden" name="numdays2" id="numdays2">
                                <div class="summary" id="summary" hidden><i class="bi bi-calendar-check text-primary"></i><span id="summaryText"></span></div>
                            </div>

                            <div class="sec">
                                <div class="step-h"><span class="n">2</span><span class="t">Type of leave<span class="req">*</span></span></div>
                                <div class="types" id="types">
                                    <?php foreach ($typeOptions as $t => $o): ?>
                                        <label class="type" data-type="<?php echo $h($t); ?>">
                                            <input type="radio" name="typeofleave" value="<?php echo $h($t); ?>" <?php echo ($old['typeofleave'] ?? '') === $t ? 'checked' : ''; ?>>
                                            <div class="h"><i class="bi <?php echo $o['icon']; ?>"></i><?php echo $h($t); ?>
                                                <?php if ($o['bal'] !== null): ?><span class="b"><?php echo $num($o['bal']); ?> left</span><?php endif; ?></div>
                                            <div class="s"><?php echo $h($o['hint']); ?></div>
                                            <div class="why"></div>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div id="catWrap" class="mt-3" hidden></div>
                            </div>

                            <div class="sec" id="docSec" hidden>
                                <div class="step-h"><span class="n">3</span><span class="t">Medical documents</span></div>
                                <input type="file" name="medicalcertificate" id="medicalcertificate" class="form-control" accept=".pdf,image/*">
                                <div class="form-text">Optional now. PDF or photo, up to 10 MB.</div>
                                <div class="form-check mt-2" id="ackWrap">
                                    <input class="form-check-input" type="checkbox" name="ack" id="ack" value="1" <?php echo ($old['ack'] ?? '') === '1' ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="ack">I will submit the supporting medical documents if the leave is longer than 2 days.</label>
                                </div>
                            </div>

                            <div class="sec">
                                <label for="applicantcomment" class="form-label">Remarks <span class="fw-normal text-muted">(optional)</span></label>
                                <textarea name="applicantcomment" id="applicantcomment" class="form-control" rows="2" placeholder="Anything your supervisor should know"><?php echo $h($old['applicantcomment'] ?? ''); ?></textarea>
                            </div>

                            <div class="alert alert-danger py-2" id="clientErr" hidden></div>
                            <div class="actions">
                                <button type="submit" class="btn btn-primary px-4" id="submitBtn"><i class="bi bi-send"></i> Send request</button>
                            </div>
                        </fieldset>
                    </form>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <div class="modal fade" id="myModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content">
                <div class="modal-body text-center py-4">
                    <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Sending…</span></div>
                    <p class="mt-3 mb-0" id="loadingMessage">Sending your request.<br><span class="small text-muted">Please do not close or reload this page.</span></p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            'use strict';
            const q = (s, r = document) => r.querySelector(s);
            const BAL = { 'Sick Leave': <?php echo json_encode($slbalance); ?>, 'Casual Leave': <?php echo json_encode($clbalance); ?> };
            const TODAY = <?php echo json_encode($today); ?>;
            const OLD_CAT = <?php echo json_encode($old['creason'] ?? ''); ?>;
            const form = q('#leaveapply'), from = q('#fromdate'), to = q('#todate'), half = q('#is_userh');
            const fmt = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
            const nice = (n) => (Math.round(n * 10) / 10).toString();

            function span() {
                if (!from.value || !to.value || to.value < from.value) return 0;
                return Math.round((new Date(to.value) - new Date(from.value)) / 86400000) + 1;
            }
            function days() { const s = span(); return half.checked && s === 1 ? 0.5 : s; }

            // Dates: keep the end date on or after the start, offer half day only for one date, show a summary
            function onDates() {
                if (from.value) to.min = from.value;
                if (to.value) from.max = to.value;
                if (from.value && !to.value) to.value = from.value;
                const s = span();
                half.disabled = s !== 1;
                if (half.disabled) half.checked = false;
                q('#halfHint').hidden = s === 1;
                q('#shiftField').hidden = !half.checked;
                if (!half.checked) form.querySelectorAll('input[name=shift]').forEach((r) => { r.checked = false; });
                const d = days();
                q('#numdays2').value = d || '';
                q('#summary').hidden = !d;
                if (d) q('#summaryText').innerHTML = `<b>${nice(d)} day${d === 1 ? '' : 's'}</b> · ${s === 1 ? fmt(from.value) : fmt(from.value) + ' to ' + fmt(to.value)}${half.checked ? ' (half day)' : ''}`;
                refreshTypes();
            }

            // Leave types: switch off the ones that cannot be used for these dates, and say why
            function refreshTypes() {
                const d = days();
                document.querySelectorAll('.type').forEach((card) => {
                    const t = card.dataset.type, input = card.querySelector('input');
                    let why = '';
                    if (t in BAL) {
                        if (BAL[t] <= 0) why = 'No balance left.';
                        else if (d && BAL[t] < d) why = `Only ${nice(BAL[t])} day${BAL[t] === 1 ? '' : 's'} left for ${nice(d)} requested.`;
                    }
                    if (t === 'Casual Leave' && from.value && from.value <= TODAY) why = why || 'Only for future dates.';
                    card.classList.toggle('off', !!why);
                    input.disabled = !!why;
                    card.querySelector('.why').textContent = why;
                    if (why && input.checked) { input.checked = false; onType(); }
                });
                q('#ackWrap').hidden = !(current() === 'Sick Leave' && d > 2);
            }
            const current = () => (form.querySelector('input[name=typeofleave]:checked') || {}).value || '';

            // Category list for the chosen type comes from process-request.php, as before
            function onType() {
                const t = current();
                q('#docSec').hidden = t !== 'Sick Leave';
                if (t !== 'Sick Leave') { q('#medicalcertificate').value = ''; q('#ack').checked = false; }
                q('#ackWrap').hidden = !(t === 'Sick Leave' && days() > 2);
                const wrap = q('#catWrap');
                if (t !== 'Sick Leave' && t !== 'Casual Leave') { wrap.hidden = true; wrap.innerHTML = ''; return; }
                jQuery.post('process-request.php', { typeofleave: t }).done((html) => {
                    if (current() !== t) return;
                    wrap.innerHTML = html;
                    const lab = wrap.querySelector('label');
                    if (lab) lab.innerHTML = 'Category<span class="req">*</span>';
                    const sel = wrap.querySelector('select');
                    if (sel && OLD_CAT) { [...sel.options].forEach((o) => { if (o.value === OLD_CAT || o.text === OLD_CAT) sel.value = o.value || o.text; }); }
                    wrap.hidden = false;
                });
            }

            from.addEventListener('change', onDates);
            to.addEventListener('change', onDates);
            half.addEventListener('change', onDates);
            form.querySelectorAll('input[name=typeofleave]').forEach((r) => r.addEventListener('change', onType));

            // Check before sending, and say what is missing in plain words
            form.addEventListener('submit', (e) => {
                const errs = [];
                if (!from.value || !to.value) errs.push('Choose a start date and an end date.');
                if (half.checked && !form.querySelector('input[name=shift]:checked')) errs.push('Choose which half of the day you will be away.');
                const t = current();
                if (!t) errs.push('Choose the type of leave.');
                const cat = q('#creason');
                if ((t === 'Sick Leave' || t === 'Casual Leave') && cat && !cat.value) errs.push('Choose the leave category.');
                if (t === 'Sick Leave' && days() > 2 && !q('#ack').checked) errs.push('Tick the box to confirm you will submit medical documents.');
                const box = q('#clientErr');
                if (errs.length) {
                    e.preventDefault();
                    box.innerHTML = errs.map((x) => '<div>• ' + x + '</div>').join('');
                    box.hidden = false;
                    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
                box.hidden = true;
                q('#submitBtn').disabled = true;
                new bootstrap.Modal('#myModal').show();
            });

            onDates();
            if (current()) onType();
        })();
    </script>
</body>

</html>
