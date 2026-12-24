<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");
include(__DIR__ . "/../image_functions.php");
include(__DIR__ . "/includes/handover_ui.php");

/** Deputed branch as "id - location name" (depb holds the office_locations id); the raw value if not found */
if (!function_exists('depb_label')) {
    function depb_label($con, $depb)
    {
        $depb = trim((string)$depb);
        if ($depb === '') return '';
        $r = @pg_query_params($con, "SELECT name FROM office_locations WHERE id::text = $1", [$depb]);
        $name = ($r && pg_num_rows($r)) ? (string)pg_fetch_result($r, 0, 0) : '';
        return $name !== '' ? $depb . ' - ' . $name : $depb;
    }
}

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$canManage = ($role == 'Admin' || $role == 'Offline Manager');
$PHOTO_FOLDER = '194ONgGFdOrfpxmrYZAH1y8-MsDZRHT8s';
$CLEARANCES = [
    'asset' => ['Asset', 'Laptops, phones and other equipment returned in working order.'],
    'financial' => ['Financial', 'Any money owed (advances, unpaid expenses) settled.'],
    'security' => ['Security', 'Access cards, keys and passwords handed back; confidential material returned.'],
    'hr' => ['HR', 'Goal sheet, internship report (if any) and a <a href="https://www.google.com/search?q=rssi+ngo&amp;oq=rssi+ngo&amp;aqs=chrome.0.35i39i355i650j46i39i175i199i650j69i64j0i512j69i60l2j69i61j69i65.2251j0j4&amp;sourceid=chrome&amp;ie=UTF-8#lrd=0x399be3fc575228e3:0xbbc4182b61aa1609,1,,,," target="_blank" rel="noopener">Google review</a> submitted.'],
    'work' => ['Work', 'Pending work finished or handed over to the right person.'],
    'legal' => ['Legal', 'No open contract or intellectual-property issues.'],
];

/* ------------------------------------------------------------ submit (AJAX) */
if (($_POST['form-type'] ?? '') === 'exit') {
    if (!$canManage) { echo 'not_allowed'; exit; }
    $who = strtoupper(trim((string)($_POST['otp_initiatedfor_main'] ?? '')));
    $row = pg_fetch_assoc(pg_query_params($con, "SELECT exit_gen_otp_associate, exit_gen_otp_center_incharge, exit_flag, exit_photo FROM associate_exit WHERE exit_associate_id = $1", [$who]));
    if (!$row) { echo 'error'; exit; }
    if ($row['exit_flag'] === 'yes') { echo 'already_done'; exit; }
    $otpA = (string)($_POST['otp-associate'] ?? '');
    $otpC = (string)($_POST['otp-center-incharge'] ?? '');
    if (!$row['exit_gen_otp_associate'] || !$row['exit_gen_otp_center_incharge']
        || !password_verify($otpA, $row['exit_gen_otp_associate']) || !password_verify($otpC, $row['exit_gen_otp_center_incharge'])) {
        echo 'auth_failed_dialog';
        exit;
    }
    $picked = (array)($_POST['clearance'] ?? []);
    $cl = [];
    foreach (array_keys($CLEARANCES) as $k) $cl[$k] = in_array("$k-clearance", $picked, true) ? 't' : 'f';
    $photo = hv_upload_photo((string)($_POST['photo_base64'] ?? ''), 'exit_photo_', $who, $PHOTO_FOLDER) ?? ($row['exit_photo'] ?: null);
    $donate = in_array($_POST['donate_security_deposit'] ?? '', ['yes', 'no'], true) ? $_POST['donate_security_deposit'] : 'no';
    $when = trim((string)($_POST['exit-date-time'] ?? ''));
    $r = pg_query_params($con, "UPDATE associate_exit SET
            exit_photo = $1, exit_date_time = $2, otp_associate = $3, otp_center_incharge = $4, exit_submitted_by = $5, exit_submitted_on = $6,
            exit_flag = 'yes', ip_address = $7, remarks = $8,
            asset_clearance = $9, financial_clearance = $10, security_clearance = $11, hr_clearance = $12, work_clearance = $13, legal_clearance = $14,
            exit_interview = $15, donate_security_deposit = $16
        WHERE exit_associate_id = $17", [
        $photo, $when !== '' ? $when : null, $otpA, $otpC, $associatenumber, date('Y-m-d H:i:s'), hv_ip(),
        htmlspecialchars((string)($_POST['reason-for-leaving'] ?? ''), ENT_QUOTES, 'UTF-8'),   // stored escaped, as before
        $cl['asset'], $cl['financial'], $cl['security'], $cl['hr'], $cl['work'], $cl['legal'],
        htmlspecialchars((string)($_POST['exit-interview'] ?? ''), ENT_QUOTES, 'UTF-8'), $donate, $who,
    ]);
    echo ($r && pg_affected_rows($r) === 1) ? 'cmdtuples=1' : 'error';
    exit;
}

/* ------------------------------------------------------------ look up */
$associate_number = strtoupper(trim((string)($_GET['associate-number'] ?? '')));
$a = null;
if ($associate_number !== '') {
    $a = pg_fetch_assoc(pg_query_params($con, "SELECT m.fullname, m.associatenumber, m.doj, m.effectivedate, m.remarks AS reason_remarks, m.photo, m.engagement,
            m.position, m.depb, m.filterstatus, m.email,
            x.exit_initiated_by, x.exit_initiated_on, x.exit_flag, x.exit_photo, x.exit_date_time, x.asset_clearance, x.financial_clearance,
            x.security_clearance, x.hr_clearance, x.work_clearance, x.legal_clearance, x.donate_security_deposit, x.ip_address,
            x.exit_submitted_by, x.exit_submitted_on, x.remarks AS exit_remarks, x.exit_interview,
            o.security_deposit_amount, o.security_deposit_currency
        FROM rssimyaccount_members m
        LEFT JOIN associate_exit x ON x.exit_associate_id = m.associatenumber
        LEFT JOIN onboarding o ON o.onboarding_associate_id = m.associatenumber
        WHERE m.associatenumber = $1", [$associate_number])) ?: null;
}
$done = $a && $a['exit_flag'] === 'yes';
$photoSrc = '';
if ($a && !empty($a['exit_photo'])) {
    $photoSrc = str_contains($a['exit_photo'], 'drive.google.com/file/') ? processImageUrl($a['exit_photo']) : $a['exit_photo'];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?php hv_css(); ?>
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
            <?php hv_lookup($associate_number, 'The exit form is completed with the associate present.'); ?>

            <?php if ($associate_number === ''): ?>
                <?php hv_blocked('Find an associate', 'Enter the associate number above to open their exit form.', 'bi-person-badge'); ?>
            <?php elseif (!$a): ?>
                <?php hv_blocked('Associate not found', "There is no associate with number $associate_number.", 'bi-person-x'); ?>
            <?php elseif (!$canManage): ?>
                <?php hv_blocked('Not allowed', 'Only Admins and Offline Managers can complete the exit process. Contact RSSI support if this is a mistake.'); ?>
            <?php elseif (!$a['exit_initiated_by']): ?>
                <?php hv_blocked('Exit not started', 'The exit process has not been started for this associate in the system. Please contact the RSSI support team.', 'bi-hourglass'); ?>
            <?php else:
                hv_profile($a, [
                    'Associate ID' => $a['associatenumber'],
                    'Joined on' => hv_dt($a['doj'], 'd M Y'),
                    'Last working day' => hv_dt($a['effectivedate'], 'd M Y'),
                    'Engagement' => $a['engagement'],
                    'Position' => implode('-', array_slice(explode('-', (string)$a['position']), 0, 2)),
                    'Deputed branch' => depb_label($con, $a['depb']),
                ]);
                hv_status('Exit', $a['exit_initiated_on'], $a['exit_initiated_by'], $a['exit_submitted_on'], $a['exit_submitted_by'], $a['ip_address']);
                $reason = $a['exit_remarks'] !== null ? hv_plain($a['exit_remarks']) : (string)$a['reason_remarks']; ?>

                <?php if ($done): ?><div class="alert alert-success"><i class="bi bi-check2-circle"></i> The exit process is complete. The form below is read-only.</div><?php endif; ?>

                <form method="post" id="a_exit" autocomplete="off">
                    <fieldset <?= $done ? 'disabled' : '' ?>>
                        <input type="hidden" name="form-type" value="exit">
                        <input type="hidden" name="otp_initiatedfor_main" value="<?= hv_e($a['associatenumber']) ?>">

                        <?php hv_photo(1, 'Photo at the centre', $photoSrc); ?>

                        <div class="hv-card">
                            <div class="hv-sec"><span class="n">2</span>Exit details</div>
                            <div class="row g-3">
                                <div class="col-md-8">
                                    <label class="form-label" for="reason-for-leaving">Reason for leaving<span class="hv-req">*</span></label>
                                    <textarea class="form-control" rows="3" name="reason-for-leaving" id="reason-for-leaving" required><?= hv_e($reason) ?></textarea>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label" for="exit-date-time">Exit form date &amp; time<span class="hv-req">*</span></label>
                                    <input type="datetime-local" class="form-control" id="exit-date-time" name="exit-date-time" value="<?= hv_e(hv_local($a['exit_date_time'])) ?>" required>
                                    <div class="form-text">When this form is being filled.</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="exit-interview">Exit interview notes</label>
                                    <textarea class="form-control" rows="3" name="exit-interview" id="exit-interview" placeholder="Feedback the associate shared while leaving"><?= hv_e(hv_plain($a['exit_interview'])) ?></textarea>
                                </div>
                            </div>
                        </div>

                        <div class="hv-card">
                            <div class="hv-sec"><span class="n">3</span>Clearances<span class="hv-req">*</span><span class="rm-meta fw-normal ms-1">All six are needed before release.</span></div>
                            <div class="hv-checks">
                                <?php foreach ($CLEARANCES as $k => [$label, $hint]): ?>
                                    <label class="hv-check"><input class="form-check-input mt-1" type="checkbox" name="clearance[]" value="<?= $k ?>-clearance" required <?= $a[$k . '_clearance'] === 't' ? 'checked' : '' ?>><span><?= $label ?> clearance<small><?= $hint ?></small></span></label>
                                <?php endforeach; ?>
                            </div>
                            <?php if (!empty($a['security_deposit_amount'])): ?>
                                <div class="mt-3 p-3 rounded-3" style="background:var(--rm-soft);border:1px solid var(--rm-line)">
                                    <div class="fw-semibold mb-1">Security deposit: <?= hv_e($a['security_deposit_currency']) ?> <?= hv_e($a['security_deposit_amount']) ?></div>
                                    <div class="rm-meta mb-2">Would the associate like to donate it to support students?</div>
                                    <div class="d-flex gap-3">
                                        <label class="form-check"><input class="form-check-input" type="radio" name="donate_security_deposit" value="yes" required <?= $a['donate_security_deposit'] === 'yes' ? 'checked' : '' ?>> <span class="form-check-label">Yes, donate</span></label>
                                        <label class="form-check"><input class="form-check-input" type="radio" name="donate_security_deposit" value="no" required <?= $a['donate_security_deposit'] === 'no' ? 'checked' : '' ?>> <span class="form-check-label">No, refund it</span></label>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php hv_otps(4, $a['email']); ?>

                        <div class="hv-actions mb-4 hv-hide-done">
                            <button type="submit" class="btn btn-primary" id="submitButton"><i class="bi bi-box-arrow-right"></i> Complete exit</button>
                        </div>
                    </fieldset>
                </form>

                <form name="exit_gen_otp_associate" id="exit_gen_otp_associate" method="POST" class="d-none">
                    <input type="hidden" name="form-type" value="exit_gen_otp_associate">
                    <input type="hidden" name="otp_initiatedfor" value="<?= hv_e($a['associatenumber']) ?>">
                    <input type="hidden" name="associate_name" value="<?= hv_e($a['fullname']) ?>">
                    <input type="hidden" name="associate_email" value="<?= hv_e($a['email']) ?>">
                </form>
                <form name="exit_gen_otp_centr" id="exit_gen_otp_centr" method="POST" class="d-none">
                    <input type="hidden" name="form-type" value="exit_gen_otp_centr">
                    <input type="hidden" name="otp_initiatedfor" value="<?= hv_e($a['associatenumber']) ?>">
                    <input type="hidden" name="centre_incharge_name" value="<?= hv_e($fullname) ?>">
                    <input type="hidden" name="centre_incharge_email" value="<?= hv_e($email) ?>">
                </form>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php hv_js(['form' => 'a_exit', 'endpoint' => 'exit.php', 'otpA' => 'exit_gen_otp_associate', 'otpC' => 'exit_gen_otp_centr', 'done' => 'The exit process has been completed.']); ?>
</body>

</html>
