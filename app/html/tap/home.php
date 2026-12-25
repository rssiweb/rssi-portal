<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util_tap.php");
require_once __DIR__ . "/../../util/tap_journey.php";

if (!isLoggedIn("tid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();

$a = tj_load($con, (string)$application_number);
if (!$a) {
    echo "We could not load your application. Please sign in again.";
    exit;
}
$x = tj_extras($con, $a);
$steps = tj_steps($a, $x);
$head = tj_headline($a, $steps);
$check = tj_checklist($a, $x);
$iv = tj_interview($a);
$progress = tj_progress($steps);
$pending = array_values(array_filter($check, fn($c) => !$c['done']));

$firstName = explode(' ', trim((string)$a['applicant_name']))[0];
$h = (int)date('H');
$greeting = $h >= 5 && $h < 12 ? 'Good morning' : ($h < 17 && $h >= 12 ? 'Good afternoon' : 'Good evening');
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google Ads Tracking -->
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
    <meta name="robots" content="noindex">
    <title>Home | RSSI Applicant Portal</title>

    <!-- Favicons -->
    <link href="/img/favicon.ico" rel="icon">
    <link href="/img/apple-touch-icon.png" rel="apple-touch-icon">
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>

    <!-- Vendor CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Main CSS -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">

    <!-- Cookie Consent -->
    <script defer src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        window.addEventListener('load', function() {
            if (typeof glowCookies !== 'undefined') {
                glowCookies.start('en', {
                    analytics: 'G-S25QWTFJ2S',
                    policyLink: 'https://www.rssi.in/disclaimer'
                });
            }
        });
    </script>
    <?php echo tj_css(); ?>
    <style>
        .hm-hello h1 { font-size: 1.5rem; font-weight: 700; color: #012970; margin: 0; }
        .hm-hello p { color: var(--rm-sub); margin: 2px 0 0; }
        .hm-links a { display: flex; align-items: center; gap: 8px; padding: 6px 0; color: var(--rm-ink); text-decoration: none; font-size: .92rem; }
        .hm-links a:hover { color: var(--rm-brand); }
        .hm-links i { color: var(--rm-sub); }
    </style>
</head>

<body class="rm">

    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle hm-hello mb-3">
            <h1><?php echo tj_e("$greeting, $firstName!"); ?></h1>
            <p>Application <?php echo tj_e($a['application_number']); ?><?php echo !empty($a['post_select']) ? ' · ' . tj_e($a['post_select']) : ''; ?><?php echo !empty($a['branch_name']) ? ' · ' . tj_e($a['branch_name']) : ''; ?></p>
        </div>

        <section class="section">
            <div class="row">
                <div class="col-lg-8">
                    <!-- Where my application stands -->
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                <h5 class="card-title m-0 p-0">Your application</h5>
                                <a href="dashboard.php" class="small fw-semibold">See full journey <i class="bi bi-arrow-right"></i></a>
                            </div>
                            <div class="d-flex justify-content-between small mb-1"><span class="text-muted"><?php echo tj_e($a['application_status'] ?: 'Application Submitted'); ?></span><b><?php echo $progress; ?>% complete</b></div>
                            <div class="tj-bar mb-3"><i style="width:<?php echo $progress; ?>%"></i></div>
                            <?php echo tj_headline_html($head); ?>
                            <?php if ($iv): ?>
                                <div class="mt-3"><?php echo tj_interview_html($iv, (string)$a['application_number']); ?></div>
                            <?php endif; ?>
                            <?php if ($pending): ?>
                                <!-- on phones the to-do list sits here, right under the status -->
                                <div class="d-lg-none mt-3">
                                    <div class="fw-semibold mb-1">Your to-do list <span class="text-muted small fw-normal">· <?php echo count($pending); ?> left</span></div>
                                    <?php echo tj_checklist_html($pending); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Steps at a glance <span>· <a href="dashboard.php">details</a></span></h5>
                            <?php echo tj_steps_html($steps, true); ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-4">
                    <div class="card <?php echo $pending ? 'd-none d-lg-block' : ''; ?>">
                        <div class="card-body">
                            <h5 class="card-title">Your to-do list <span>· <?php echo $pending ? count($pending) . ' left' : 'all done'; ?></span></h5>
                            <?php if ($pending): ?>
                                <?php echo tj_checklist_html($pending); ?>
                            <?php else: ?>
                                <p class="text-muted small mb-0"><i class="bi bi-check-circle-fill text-success"></i> You have given us everything we need for now. We will email you about the next step.</p>
                            <?php endif; ?>
                        </div>
                    </div>


                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Useful links</h5>
                            <div class="hm-links">
                                <a href="application_form.php"><i class="bi bi-file-earmark-person"></i> My application form</a>
                                <a href="identity_verification.php"><i class="bi bi-person-badge"></i> Identity verification</a>
                                <a href="document_verification.php"><i class="bi bi-folder-check"></i> Document verification</a>
                                <a href="https://myaadhaar.uidai.gov.in/genricDownloadAadhaar/en" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Download your Aadhaar</a>
                                <a href="https://onlineservices.proteantech.in/paam/endUserRegisterContact.html" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Apply for a PAN card online</a>
                                <a href="https://www.rssi.in/announcements" target="_blank" rel="noopener"><i class="bi bi-megaphone"></i> See RSSI's latest news on www.rssi.in</a>
                                <a href="https://www.rssi.in" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> About RSSI</a>
                            </div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Need help?</h5>
                            <?php echo tj_help_html(); ?>
                            <iframe class="mt-2 rounded" title="RSSI Lucknow on the map" src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3559.230194800712!2d81.0229821760294!3d26.864426562162908!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x399be3fc575228e3%3A0xbbc4182b61aa1609!2sRSSI%20NGO!5e0!3m2!1sen!2sin!4v1757013981236!5m2!1sen!2sin" width="100%" height="220" style="border:0;" allowfullscreen loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

</body>

</html>
