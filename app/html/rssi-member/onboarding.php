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
$PHOTO_FOLDER = '1BLANVtrzzJ0tjcBJ8Lg_fpLD0A3bML1O';

/* ------------------------------------------------------------ submit (AJAX) */
if (($_POST['form-type'] ?? '') === 'onboarding') {
    if (!$canManage) { echo 'not_allowed'; exit; }
    $who = strtoupper(trim((string)($_POST['otp_initiatedfor_main'] ?? '')));
    $row = pg_fetch_assoc(pg_query_params($con, "SELECT onboarding_gen_otp_associate, onboarding_gen_otp_center_incharge, onboarding_flag, onboarding_photo FROM onboarding WHERE onboarding_associate_id = $1", [$who]));
    if (!$row) { echo 'error'; exit; }
    if ($row['onboarding_flag'] === 'yes') { echo 'already_done'; exit; }
    $otpA = (string)($_POST['otp-associate'] ?? '');
    $otpC = (string)($_POST['otp-center-incharge'] ?? '');
    if (!$row['onboarding_gen_otp_associate'] || !$row['onboarding_gen_otp_center_incharge']
        || !password_verify($otpA, $row['onboarding_gen_otp_associate']) || !password_verify($otpC, $row['onboarding_gen_otp_center_incharge'])) {
        echo 'auth_failed_dialog';
        exit;
    }
    $photo = hv_upload_photo((string)($_POST['photo_base64'] ?? ''), 'onboarding_photo_', $who, $PHOTO_FOLDER) ?? ($row['onboarding_photo'] ?: null);
    $reporting = trim((string)($_POST['reporting-date-time'] ?? ''));
    $dep = $_POST['securityDeposit'] ?? '';
    $r = pg_query_params($con, "UPDATE onboarding SET
            onboarding_photo = $1, reporting_date_time = $2, onboarding_otp_associate = $3, onboarding_otp_center_incharge = $4,
            onboarding_submitted_by = $5, onboarding_submitted_on = $6, onboarding_flag = 'yes', disclaimer = $7, ip_address = $8,
            security_deposit_amount = COALESCE($9, security_deposit_amount),
            security_deposit_currency = COALESCE($10, security_deposit_currency),
            security_deposit_transaction_id = COALESCE($11, security_deposit_transaction_id)
        WHERE onboarding_associate_id = $12", [
        $photo, $reporting !== '' ? $reporting : null, $otpA, $otpC, $associatenumber, date('Y-m-d H:i:s'),
        ($_POST['onboarding_complete'] ?? '') === 'yes' ? 'yes' : null, hv_ip(),
        is_numeric($dep) ? $dep : null, ($_POST['currency'] ?? '') !== '' ? $_POST['currency'] : null,
        trim((string)($_POST['transactionId'] ?? '')) !== '' ? trim($_POST['transactionId']) : null, $who,
    ]);
    echo ($r && pg_affected_rows($r) === 1) ? 'cmdtuples=1' : 'error';
    exit;
}

/* ------------------------------------------------------------ look up */
$associate_number = strtoupper(trim((string)($_GET['associate-number'] ?? '')));
$a = null;
if ($associate_number !== '') {
    $a = pg_fetch_assoc(pg_query_params($con, "SELECT
            m.fullname, m.associatenumber, m.doj, m.photo, m.engagement, m.position, m.depb, m.filterstatus, m.email,
            c.certificate_url, c.certificate_no, c.issuedon,
            o.onboard_initiated_by, o.onboard_initiated_on, o.onboarding_flag, o.onboarding_photo, o.reporting_date_time, o.disclaimer,
            o.security_deposit_amount, o.security_deposit_currency, o.security_deposit_transaction_id, o.ip_address,
            o.onboarding_submitted_by, o.onboarding_submitted_on
        FROM rssimyaccount_members m
        LEFT JOIN LATERAL (SELECT certificate_url, certificate_no, issuedon FROM certificate
                           WHERE awarded_to_id = m.associatenumber
                           ORDER BY (badge_name = 'Joining Letter') DESC, issuedon DESC LIMIT 1) c ON TRUE
        LEFT JOIN onboarding o ON o.onboarding_associate_id = m.associatenumber
        WHERE m.associatenumber = $1", [$associate_number])) ?: null;
}
$done = $a && $a['onboarding_flag'] === 'yes';
$photoSrc = '';
if ($a && !empty($a['onboarding_photo'])) {
    $photoSrc = str_contains($a['onboarding_photo'], 'drive.google.com/file/') ? processImageUrl($a['onboarding_photo']) : $a['onboarding_photo'];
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
            <?php hv_lookup($associate_number, 'Onboarding is completed at the centre with the associate present.'); ?>

            <?php if ($associate_number === ''): ?>
                <?php hv_blocked('Find an associate', 'Enter the associate number above to open their onboarding form.', 'bi-person-badge'); ?>
            <?php elseif (!$a): ?>
                <?php hv_blocked('Associate not found', "There is no associate with number $associate_number.", 'bi-person-x'); ?>
            <?php elseif (!$canManage): ?>
                <?php hv_blocked('Not allowed', 'Only Admins and Offline Managers can complete onboarding. Contact RSSI support if this is a mistake.'); ?>
            <?php elseif (!$a['onboard_initiated_by']): ?>
                <?php hv_blocked('Onboarding not started', 'Onboarding has not been started for this associate in the system. Please contact the RSSI support team.', 'bi-hourglass'); ?>
            <?php elseif (!$a['certificate_url']): ?>
                <?php hv_blocked('Joining letter not issued', 'A joining letter must be issued before onboarding. Please contact the RSSI support team.', 'bi-file-earmark-x'); ?>
            <?php else:
                $letterId = hv_drive_id($a['certificate_url']);
                $letterBtn = $letterId ? '<button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#letterModal"><i class="bi bi-file-earmark-pdf"></i> Joining letter</button>' : '';
                hv_profile($a, [
                    'Associate ID' => $a['associatenumber'],
                    'Joined on' => hv_dt($a['doj'], 'd M Y'),
                    'Engagement' => $a['engagement'],
                    'Position' => implode('-', array_slice(explode('-', (string)$a['position']), 0, 2)),
                    'Deputed branch' => depb_label($con, $a['depb']),
                ], $letterBtn);
                hv_status('Onboarding', $a['onboard_initiated_on'], $a['onboard_initiated_by'], $a['onboarding_submitted_on'], $a['onboarding_submitted_by'], $a['ip_address']);
                $isIntern = $a['position'] === 'Intern'; ?>

                <?php if ($done): ?><div class="alert alert-success"><i class="bi bi-check2-circle"></i> Onboarding is complete. The form below is read-only.</div><?php endif; ?>

                <form method="post" id="a_onboard" autocomplete="off">
                    <fieldset <?= $done ? 'disabled' : '' ?>>
                        <input type="hidden" name="form-type" value="onboarding">
                        <input type="hidden" name="otp_initiatedfor_main" value="<?= hv_e($a['associatenumber']) ?>">

                        <?php hv_photo(1, 'Photo at the centre', $photoSrc); ?>

                        <div class="hv-card">
                            <div class="hv-sec"><span class="n">2</span>Joining details</div>
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label" for="reporting-date-time">Reporting date &amp; time<span class="hv-req">*</span></label>
                                    <input type="datetime-local" class="form-control" id="reporting-date-time" name="reporting-date-time" value="<?= hv_e(hv_local($a['reporting_date_time'])) ?>" required>
                                </div>
                                <?php if ($isIntern): ?>
                                    <div class="col-md-4">
                                        <label class="form-label" for="securityDeposit">Security deposit<span class="hv-req">*</span></label>
                                        <div class="input-group">
                                            <select class="form-select" id="currency" name="currency" style="max-width:90px" required><option value="INR" selected>INR</option></select>
                                            <input type="number" class="form-control" id="securityDeposit" name="securityDeposit" min="0" step="1" value="<?= hv_e($a['security_deposit_amount']) ?>" placeholder="Amount" required>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label" for="transactionId">Transaction ID</label>
                                        <input type="text" class="form-control" id="transactionId" name="transactionId" value="<?= hv_e($a['security_deposit_transaction_id']) ?>" placeholder="UPI / bank reference">
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php hv_otps(3, $a['email']); ?>

                        <div class="hv-card">
                            <div class="hv-sec"><span class="n">4</span>Confirm</div>
                            <label class="hv-check">
                                <input class="form-check-input mt-1" type="checkbox" name="onboarding_complete" value="yes" required <?= $a['disclaimer'] === 'yes' ? 'checked' : '' ?>>
                                <span>I confirm I have completed all onboarding tasks for this associate:
                                    <small>Went through the job description and responsibilities · Gave access to the tools and resources needed · Briefed them on the NGO's policies and procedures · Introduced them to their team</small>
                                </span>
                            </label>
                            <div class="hv-actions mt-3 hv-hide-done">
                                <button type="submit" class="btn btn-primary" id="submitButton"><i class="bi bi-check2-circle"></i> Complete onboarding</button>
                            </div>
                        </div>
                    </fieldset>
                </form>

                <form name="gen_otp_associate" id="gen_otp_associate" method="POST" class="d-none">
                    <input type="hidden" name="form-type" value="gen_otp_associate">
                    <input type="hidden" name="otp_initiatedfor" value="<?= hv_e($a['associatenumber']) ?>">
                    <input type="hidden" name="associate_name" value="<?= hv_e($a['fullname']) ?>">
                    <input type="hidden" name="associate_email" value="<?= hv_e($a['email']) ?>">
                </form>
                <form name="gen_otp_centr" id="gen_otp_centr" method="POST" class="d-none">
                    <input type="hidden" name="form-type" value="gen_otp_centr">
                    <input type="hidden" name="otp_initiatedfor" value="<?= hv_e($a['associatenumber']) ?>">
                    <input type="hidden" name="centre_incharge_name" value="<?= hv_e($fullname) ?>">
                    <input type="hidden" name="centre_incharge_email" value="<?= hv_e($email) ?>">
                </form>

                <?php if ($letterId): ?>
                    <div class="modal fade" id="letterModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <div class="modal-header"><h5 class="modal-title">Joining letter<?= $a['certificate_no'] ? ' · ' . hv_e($a['certificate_no']) : '' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                                <div class="modal-body p-0"><iframe src="https://drive.google.com/file/d/<?= hv_e($letterId) ?>/preview" style="width:100%;height:70vh;border:0" title="Joining letter"></iframe></div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php hv_js(['form' => 'a_onboard', 'endpoint' => 'onboarding.php', 'otpA' => 'gen_otp_associate', 'otpC' => 'gen_otp_centr', 'done' => 'The associate has been onboarded successfully.']); ?>
</body>

</html>
