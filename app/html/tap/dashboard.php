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
$todo = count(array_filter($check, fn($c) => !$c['done']));
$locked = !empty($a['tech_interview_schedule']) || !empty($a['hr_interview_schedule']);

$subjects = implode(', ', array_filter([$a['subject1'] ?? '', $a['subject2'] ?? '', $a['subject3'] ?? '']));
$summary = array_filter([
  'Application number' => $a['application_number'],
  'Applied on' => tj_date($a['timestamp'], 'd M Y'),
  'Type of association' => $a['association'] ?? '',
  'Post applied for' => $a['post_select'] ?? '',
  'Job code' => $a['job_select'] ?? '',
  'Preferred branch' => $a['branch_name'] ?: ($a['branch'] ?? ''),
  'Subjects' => $subjects,
  'Interview mode' => ($a['association'] ?? '') === 'Intern' ? ($a['interview_mode'] ?: 'In-person') : '',
  'Availability' => $a['availability'] ?? '',
  'Duration' => $a['duration'] ?? '',
], fn($v) => trim((string)$v) !== '');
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

  <title>My Application</title>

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
    .db-sum { margin: 0; }
    .db-sum div { display: flex; justify-content: space-between; gap: 12px; padding: 7px 0; border-bottom: 1px solid var(--rm-line); font-size: .9rem; }
    .db-sum div:last-child { border-bottom: 0; }
    .db-sum dt { font-weight: 400; color: var(--rm-sub); }
    .db-sum dd { margin: 0; text-align: right; font-weight: 600; }
    .db-prog { min-width: 200px; flex: 1; max-width: 320px; }
  </style>
</head>

<body class="rm">

  <?php include 'header.php'; ?>
  <?php include 'inactive_session_expire_check.php'; ?>

  <main id="main" class="main">

    <div class="pagetitle">
      <h1>My Application</h1>
      <nav>
        <ol class="breadcrumb">
          <li class="breadcrumb-item"><a href="home.php">Home</a></li>
          <li class="breadcrumb-item active">My Application</li>
        </ol>
      </nav>
    </div><!-- End Page Title -->

    <section class="section">
      <!-- Who and where -->
      <div class="card">
        <div class="card-body">
          <div class="tj-hero mb-3">
            <?php echo tj_avatar($a); ?>
            <div class="flex-grow-1">
              <h2><?php echo tj_e($a['applicant_name']); ?></h2>
              <div class="tj-meta">
                <span><i class="bi bi-hash"></i><?php echo tj_e($a['application_number']); ?></span>
                <?php if (!empty($a['post_select']) || !empty($a['association'])): ?><span><i class="bi bi-briefcase"></i> <?php echo tj_e(trim(($a['post_select'] ?? '') . ' · ' . ($a['association'] ?? ''), ' ·')); ?></span><?php endif; ?>
                <?php if (!empty($a['branch_name'])): ?><span><i class="bi bi-geo-alt"></i> <?php echo tj_e($a['branch_name']); ?></span><?php endif; ?>
              </div>
            </div>
            <div class="db-prog">
              <div class="d-flex justify-content-between small mb-1"><span class="text-muted">Progress</span><b><?php echo $progress; ?>%</b></div>
              <div class="tj-bar"><i style="width:<?php echo $progress; ?>%"></i></div>
              <div class="small text-muted mt-1">Current status: <?php echo tj_e($a['application_status'] ?: 'Application Submitted'); ?></div>
            </div>
          </div>
          <?php echo tj_headline_html($head); ?>
        </div>
      </div>

      <div class="row">
        <div class="col-lg-8">
          <?php if ($iv): ?>
            <div class="card">
              <div class="card-body">
                <h5 class="card-title">Your upcoming <?php echo tj_e(strtolower($iv['kind'])); ?></h5>
                <?php echo tj_interview_html($iv, (string)$a['application_number']); ?>
              </div>
            </div>
          <?php endif; ?>

          <div class="card">
            <div class="card-body">
              <h5 class="card-title">Your journey <span>· each step and where it stands</span></h5>
              <?php echo tj_steps_html($steps); ?>
            </div>
          </div>

          <div class="card">
            <div class="card-body">
              <h5 class="card-title">Questions candidates often ask</h5>
              <div class="accordion tj-faq" id="faq">
                <?php
                $faq = [
                  ['How will I hear from RSSI?', 'Every update is emailed to ' . $a['email'] . ' and also shows on this page. Please check your spam folder if you are expecting an email.'],
                  ['Can I change my details?', 'Yes, on the Application Form page, until your interview is scheduled. After that the form is locked. Your photo cannot be changed once it has been accepted.'],
                  ['When can I upload my education documents?', 'After your identity is verified, the Document Verification page opens for uploads.'],
                  ['I cannot attend at the scheduled time. What should I do?', 'Call ' . TJ_PHONE . ' or email ' . TJ_EMAIL . ' as early as possible with your application number, and we will try to find another time.'],
                  ['I was marked absent by mistake.', 'Please contact us at ' . TJ_EMAIL . ' with your application number and we will look into it.'],
                  ['What happens if I am selected?', 'You receive an offer letter by email, followed by a joining letter with your start details.'],
                ];
                foreach ($faq as $i => [$q, $ans]): ?>
                  <div class="accordion-item">
                    <h2 class="accordion-header"><button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq<?php echo $i; ?>"><?php echo tj_e($q); ?></button></h2>
                    <div id="faq<?php echo $i; ?>" class="accordion-collapse collapse" data-bs-parent="#faq">
                      <div class="accordion-body"><?php echo tj_e($ans); ?></div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
        </div>

        <div class="col-lg-4">
          <div class="card">
            <div class="card-body">
              <h5 class="card-title">Your to-do list <span>· <?php echo $todo ? $todo . ' left' : 'all done'; ?></span></h5>
              <?php echo tj_checklist_html($check); ?>
            </div>
          </div>

          <div class="card">
            <div class="card-body">
              <h5 class="card-title">Application details</h5>
              <dl class="db-sum">
                <?php foreach ($summary as $k => $v): ?>
                  <div><dt><?php echo tj_e($k); ?></dt><dd><?php echo tj_e($v); ?></dd></div>
                <?php endforeach; ?>
              </dl>
              <a class="btn btn-sm btn-outline-primary mt-3" href="application_form.php"><?php echo $locked ? 'View application form' : 'View or edit application form'; ?></a>
            </div>
          </div>

          <div class="card">
            <div class="card-body">
              <h5 class="card-title">Need help?</h5>
              <?php echo tj_help_html(); ?>
            </div>
          </div>
        </div>
      </div>
    </section>

  </main><!-- End #main -->

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

  <!-- Vendor JS Files -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

  <!-- Template Main JS File -->
  <script src="../assets_new/js/main.js"></script>

</body>

</html>
