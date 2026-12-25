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
    echo "An error occurred.\n";
    exit;
}

// The online test set up for this applicant (signup.exam_id + rtet_session_id), if any
$examId = (string)($a['exam_id'] ?? '');
$rtetSessionId = (string)($a['rtet_session_id'] ?? '');
$examDetails = null;
if ($examId !== '') {
    $r = @pg_query_params($con, "SELECT name, total_questions, total_duration, language FROM test_exams WHERE id::text = $1", [$examId]);
    $examDetails = $r ? (pg_fetch_assoc($r) ?: null) : null;
}
$faculty = tj_is_faculty($a);
$startUrl = $examDetails ? 'redirect_iexplore.php?' . http_build_query(['path' => 'exam', 'exam_id' => $examId, 'session_name' => $rtetSessionId]) : '';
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

    <title>Assessment</title>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <?php echo tj_css(); ?>
    <style>
        .as-wrap { max-width: 920px; }
        .as-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin: 4px 0 0; }
        .as-fact { background: var(--rm-soft); border-radius: 12px; padding: 12px 14px; }
        .as-fact span { display: block; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .as-fact b { font-size: 1.15rem; }
        .as-rules { list-style: none; padding: 0; margin: 0; counter-reset: r; }
        .as-rules li { counter-increment: r; display: flex; gap: 10px; padding: 7px 0; font-size: .92rem; }
        .as-rules li::before { content: counter(r); width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .78rem; display: flex; align-items: center; justify-content: center; flex: none; }
        .as-topics { display: flex; flex-wrap: wrap; gap: 6px; }
    </style>
</head>

<body class="rm">

    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Assessment</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item active">Assessment</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section as-wrap">
            <?php if (!$examDetails): ?>
                <div class="card">
                    <div class="card-body">
                        <div class="tj-status info"><i class="bi bi-journal-check ic"></i>
                            <div>
                                <h3>No test has been set up for you yet</h3>
                                <p><?php echo $faculty
                                        ? 'For teaching roles, a 30-minute online test is part of your interview day. It is taken at the RSSI centre and will appear here when it is set up for you.'
                                        : 'Not every role has an online test. If yours does, it will appear here and we will tell you when to take it.'; ?></p>
                            </div>
                        </div>
                        <?php if ($faculty): ?>
                            <h5 class="card-title mt-3 pb-1">What the test covers</h5>
                            <div class="as-topics mb-2">
                                <span class="tj-pill info">Language</span><span class="tj-pill info">Subject knowledge</span><span class="tj-pill info">Teaching methods (pedagogy)</span><span class="tj-pill info">General aptitude</span>
                            </div>
                            <p class="small text-muted mb-0">After the test and document checks, you take a 45-minute demo class on a topic given to you in advance.</p>
                        <?php endif; ?>
                        <a class="btn btn-sm btn-outline-primary mt-3" href="dashboard.php">See where your application stands</a>
                    </div>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title pb-1"><?php echo tj_e($examDetails['name']); ?></h5>
                        <div class="as-facts">
                            <div class="as-fact"><span>Questions</span><b><?php echo tj_e($examDetails['total_questions']); ?></b></div>
                            <div class="as-fact"><span>Time allowed</span><b><?php echo tj_e($examDetails['total_duration']); ?> min</b></div>
                            <div class="as-fact"><span>Language</span><b><?php echo tj_e($examDetails['language']); ?></b></div>
                        </div>
                    </div>
                </div>
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">Before you start</h5>
                        <ol class="as-rules">
                            <li>Make sure your internet connection is stable.</li>
                            <li>Do not refresh or close the page during the test.</li>
                            <li>The test is password-protected. Ask the centre in-charge for the OTP when you are ready.</li>
                            <li>Any suspicious activity may lead to disqualification.</li>
                        </ol>
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" id="confirmCheckbox">
                            <label class="form-check-label" for="confirmCheckbox">I have read and understood the instructions, and I am ready to start.</label>
                        </div>
                        <a class="btn btn-primary mt-3 disabled" id="startExamButton" href="<?php echo tj_e($startUrl); ?>" aria-disabled="true"><i class="bi bi-play-fill"></i> Start the test</a>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-body">
                    <h5 class="card-title">Need help?</h5>
                    <?php echo tj_help_html(); ?>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const box = document.getElementById('confirmCheckbox'), btn = document.getElementById('startExamButton');
            if (!box) return;
            box.addEventListener('change', () => { btn.classList.toggle('disabled', !box.checked); btn.setAttribute('aria-disabled', box.checked ? 'false' : 'true'); });
        })();
    </script>
</body>

</html>
