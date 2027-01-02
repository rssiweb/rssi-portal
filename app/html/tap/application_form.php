<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_tap.php");
include("../../util/email.php");
include("../../util/drive.php");
require_once __DIR__ . "/../../util/tap_journey.php";

if (!isLoggedIn("tid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();

// Current data (with branch name resolved)
$a = tj_load($con, (string)$application_number);
if (!$a) {
    echo "An error occurred.\n";
    exit;
}
$resultArr = [$a];
$applicant_email = $a['email'];
$applicant_name = $a['applicant_name'];
$application_number = $a['application_number'];
$photo_verification_status = $a['photo_verification'];

/* ---------------------------------------------------------------- Interview preferences
 * Mode (interns: in-person / online with a college ID) and 3 preferred interview times.
 * The applicant can change them until the technical interview is scheduled. */
require_once __DIR__ . "/../../util/interview_slots_util.php";
$iRow = $resultArr[0] ?? [];
$iReady = isl_ready($con);
$iLocked = !empty($iRow['tech_interview_schedule']) || !empty($iRow['hr_interview_schedule']);
$iFlash = $_SESSION['interview_prefs_flash'] ?? null;
unset($_SESSION['interview_prefs_flash']);
if ($iReady && $_SERVER["REQUEST_METHOD"] == "POST" && ($_POST["form-type"] ?? '') === 'interview_prefs') {
    $flash = ['icon' => 'success', 'title' => 'Saved', 'text' => 'Your interview preferences have been updated.'];
    if ($iLocked) {
        $flash = ['icon' => 'info', 'title' => 'Interview already scheduled', 'text' => 'Your interview has been scheduled, so these preferences can no longer be changed.'];
    } else {
        $iBranch = ($iRow['branch'] ?? '') !== '' ? (int)$iRow['branch'] : null;
        [$picked, $err] = isl_check_choice($con, $iBranch, $_POST['interview_slots'] ?? []);
        $mode = $iRow['interview_mode'] ?? null;
        $collegeDoc = $iRow['college_id_document'] ?? null;
        if (!$err && ($iRow['association'] ?? '') === 'Intern') {
            $mode = ($_POST['interview_mode'] ?? '') === 'Online' ? 'Online' : 'In-person';
            if ($mode === 'Online' && !empty($_FILES['college_id']['name'])) {
                $collegeDoc = uploadeToDrive($_FILES['college_id'], '1wxt6Q2lIvgWyP0fzMx8cjY5iVImmoxVA', "collegeid_{$application_number}_" . time());
            }
            if ($mode === 'Online' && empty($collegeDoc)) $err = 'For an online interview, please upload your college ID card or college letter.';
        }
        if ($err) {
            $flash = ['icon' => 'warning', 'title' => 'Not saved', 'text' => $err];
        } else {
            pg_query_params($con, "UPDATE signup SET interview_mode = $1, college_id_document = $2 WHERE application_number = $3", [$mode, $collegeDoc, $application_number]);
            isl_save_prefs($con, $application_number, $picked);
        }
    }
    $_SESSION['interview_prefs_flash'] = $flash;
    if (!headers_sent()) header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '#interview-prefs');
    else echo '<script>location.href = location.pathname + "#interview-prefs";</script>';
    exit;
}
$iPrefs = $iReady ? isl_get_prefs($con, $application_number) : [];

// ---------------------------------------------------------------- Save the application form
$afLabels = [
    'telephone' => 'Phone number', 'postal_address' => 'Current address', 'permanent_address' => 'Permanent address',
    'education_qualification' => 'Educational qualification', 'college_name' => 'College/University', 'enrollment_number' => 'Enrolment number',
    'specialization' => 'Area of specialisation', 'work_experience' => 'Work experience', 'caste' => 'Caste',
    'caste_document' => 'Caste certificate', 'applicant_photo' => 'Photo', 'resume_upload' => 'Resume',
];
$afFlash = $_SESSION['af_flash'] ?? null;
unset($_SESSION['af_flash']);
$afLocked = !empty($a['tech_interview_schedule']);

if ($_SERVER["REQUEST_METHOD"] == "POST" && ($_POST["form-type"] ?? '') === "signup") {
    $back = function ($tone, $title, $text) {
        $_SESSION['af_flash'] = ['icon' => $tone, 'title' => $title, 'text' => $text];
        header('Location: application_form.php');
        exit;
    };
    if ($afLocked) $back('info', 'Form locked', 'Your interview has been scheduled, so the application form can no longer be changed. Please contact us if something is wrong.');

    $set = [];      // column => new value
    $tel = preg_replace('/\D/', '', (string)($_POST['telephone'] ?? ''));
    if (strlen($tel) === 12 && strncmp($tel, '91', 2) === 0) $tel = substr($tel, 2);
    if (strlen($tel) === 11 && $tel[0] === '0') $tel = substr($tel, 1);
    if ($tel !== '' && $tel !== (string)$a['telephone']) {
        if (!preg_match('/^\d{10}$/', $tel)) $back('warning', 'Not saved', 'Please enter a 10-digit phone number.');
        $set['telephone'] = $tel;
    }
    foreach (['postal_address', 'permanent_address', 'education_qualification', 'college_name', 'enrollment_number', 'specialization', 'work_experience', 'caste'] as $f) {
        $v = isset($_POST[$f]) ? trim((string)$_POST[$f]) : '';
        if ($v !== '' && $v !== trim((string)($a[$f] ?? ''))) $set[$f] = $v;
    }

    // files
    $file = fn($k) => (!empty($_FILES[$k]['name']) && ($_FILES[$k]['error'] ?? 1) === UPLOAD_ERR_OK) ? $_FILES[$k] : null;
    $mime = function ($f) {
        $fi = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
        return $fi ? (string)finfo_file($fi, $f['tmp_name']) : (string)$f['type'];
    };
    if ($f = $file('applicant_photo')) {
        if ($a['photo_verification'] === 'Approved') $back('info', 'Photo already accepted', 'Your photo has already been accepted and cannot be changed.');
        if (!in_array($mime($f), ['image/jpeg', 'image/png'], true)) $back('warning', 'Not saved', 'The photo must be a JPG or PNG image.');
        if ($f['size'] > 300000) $back('warning', 'Not saved', 'The photo is too large. Please upload one under 300 KB.');
    }
    if (($f = $file('caste_document')) && !in_array($mime($f), ['application/pdf', 'image/jpeg', 'image/png'], true)) $back('warning', 'Not saved', 'The caste certificate must be a PDF, JPG or PNG file.');
    if (($f = $file('resume_upload')) && $f['size'] > 5 * 1024 * 1024) $back('warning', 'Not saved', 'The resume is too large. Please upload one under 5 MB.');

    if ($f = $file('caste_document')) $set['caste_document'] = uploadeToDrive($f, '1SGPfr_1b85s4KAuvt8n098VXIrvkBGY9', "caste_{$application_number}_" . time());
    if ($f = $file('applicant_photo')) $set['applicant_photo'] = uploadeToDrive($f, '1gv6JnDX5QTzlcZV-CekoherLdKeriH-A', "photo_{$application_number}_" . time());
    if ($f = $file('resume_upload')) $set['resume_upload'] = uploadeToDrive($f, '1wxt6Q2lIvgWyP0fzMx8cjY5iVImmoxVA', "resume_{$application_number}_" . time());
    $set = array_filter($set, fn($v) => $v !== null && $v !== false && $v !== '');

    if (!$set) $back('info', 'No changes', 'Nothing was changed.');

    $changed = array_map(fn($k) => $afLabels[$k] ?? $k, array_keys($set));
    // Early on, changes go back for review. Later, the status stays as it is, so the application does not move backwards.
    if (in_array($a['application_status'], ['Application Submitted', 'Application Re-Submitted', 'Photo Verification Failed'], true) || isset($set['applicant_photo'])) {
        $set['application_status'] = 'Application Re-Submitted';
    }
    $cols = [];
    $params = [];
    foreach ($set as $k => $v) {
        $params[] = $v;
        $cols[] = "$k = $" . count($params);
    }
    $params[] = $application_number;
    $res = pg_query_params($con, "UPDATE signup SET " . implode(', ', $cols) . " WHERE application_number = $" . count($params), $params);
    if (!$res || pg_affected_rows($res) !== 1) $back('error', 'Not saved', 'We could not save your changes. Please try again.');

    sendEmail("tap_application_resubmitted", [
        "application_number" => $application_number,
        "applicant_name" => $applicant_name,
        "changed_fields" => implode(", ", $changed),
    ], 'info@rssi.in');
    $back('success', 'Saved', 'Updated: ' . implode(', ', $changed) . '.');
}
?>
<?php
$x = tj_extras($con, $a);
$check = tj_checklist($a, $x);
$doneCount = count(array_filter($check, fn($c) => $c['done']));
$pct = (int)round($doneCount * 100 / max(1, count($check)));
$dis = $afLocked ? 'disabled' : '';
$photoOk = $a['photo_verification'] === 'Approved';
$v = fn($k) => tj_e($a[$k] ?? '');
$fileLink = function ($url, $label = 'View uploaded file') {
    return $url ? '<a href="' . tj_e($url) . '" target="_blank" rel="noopener"><i class="bi bi-file-earmark-check"></i> ' . $label . '</a>' : '<span class="text-muted">Not uploaded yet</span>';
};
$photoPill = $photoOk ? ['ok', 'Accepted'] : ($a['photo_verification'] === 'Rejected' ? ['bad', 'Not accepted'] : (!empty($a['applicant_photo']) ? ['info', 'Being checked'] : ['warn', 'Missing']));
$ro = [
    'Preferred branch' => $a['branch_name'] ?: ($a['branch'] ?? ''),
    'Type of association' => $a['association'] ?? '',
    'Post applied for' => $a['post_select'] ?? '',
    'Job code' => $a['job_select'] ?? '',
    'Subject preferences' => implode(', ', array_filter([$a['subject1'] ?? '', $a['subject2'] ?? '', $a['subject3'] ?? ''])),
    'Medium of instruction' => $a['medium'] ?? '',
    'Availability' => $a['availability'] ?? '',
    'Duration' => $a['duration'] ?? '',
    'Work you are most interested in' => $a['interests'] ?? '',
    'Purpose of volunteering' => $a['purpose'] ?? '',
    'Purpose of membership' => $a['membership_purpose'] ?? '',
    'Where you heard about RSSI' => $a['heard_about'] ?? '',
];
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

    <title>Application Form</title>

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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <?php echo tj_css(); ?>
    <style>
        .af-nav { position: sticky; top: 70px; z-index: 5; background: #f6f9ff; padding: 6px 0 10px; display: flex; gap: 6px; overflow-x: auto; scrollbar-width: none; }
        .af-nav a { white-space: nowrap; border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 5px 12px; font-size: .85rem; font-weight: 600; color: var(--rm-sub); text-decoration: none; }
        .af-nav a:hover { color: var(--rm-brand); border-color: var(--rm-brand); }
        .af-sec { scroll-margin-top: 130px; }
        .af-sec .card-title i { color: var(--rm-brand); margin-right: 4px; }
        .af-ro { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px 24px; margin: 0; }
        .af-ro dt { font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .af-ro dd { margin: 2px 0 0; font-weight: 500; overflow-wrap: anywhere; }
        .af-sec .form-label { font-weight: 600; font-size: .9rem; margin-bottom: 4px; }
        .af-sec .form-text { font-size: .8rem; }
        .req::after { content: ' *'; color: var(--rm-bad); }
        .af-photo { width: 120px; height: 150px; border-radius: 10px; border: 1px solid var(--rm-line); background: var(--rm-soft); overflow: hidden; display: flex; align-items: center; justify-content: center; color: var(--rm-sub); font-size: .8rem; text-align: center; position: relative; flex: none; }
        .af-photo img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .af-file { border: 1px dashed var(--rm-line); border-radius: 12px; padding: 12px 14px; }
        .af-file + .af-file { margin-top: 12px; }
        .af-save { position: sticky; bottom: 0; z-index: 5; background: #fff; border-top: 1px solid var(--rm-line); padding: 12px 16px; margin: 0 -1px; border-radius: 0 0 var(--rm-radius) var(--rm-radius); display: flex; gap: 12px; align-items: center; flex-wrap: wrap; box-shadow: 0 -4px 12px rgba(15, 23, 42, .04); }
        fieldset[disabled] .af-save { display: none; }
    </style>
</head>

<body class="rm">

    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Application Form</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item active">Application Form</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section">
            <!-- Summary -->
            <div class="card">
                <div class="card-body">
                    <div class="tj-hero">
                        <?php echo tj_avatar($a); ?>
                        <div class="flex-grow-1">
                            <h2><?php echo $v('applicant_name'); ?></h2>
                            <div class="tj-meta">
                                <span><i class="bi bi-hash"></i><?php echo $v('application_number'); ?></span>
                                <span><i class="bi bi-flag"></i> <?php echo tj_e($a['application_status'] ?: 'Application Submitted'); ?></span>
                                <span><i class="bi bi-calendar"></i> Applied <?php echo tj_e(tj_date($a['timestamp'])); ?></span>
                            </div>
                        </div>
                        <div style="min-width:200px;flex:1;max-width:300px">
                            <div class="d-flex justify-content-between small mb-1"><span class="text-muted">Profile complete</span><b><?php echo $doneCount; ?> of <?php echo count($check); ?></b></div>
                            <div class="tj-bar"><i style="width:<?php echo $pct; ?>%"></i></div>
                            <a class="small" href="dashboard.php">See where your application stands</a>
                        </div>
                    </div>
                    <?php if ($afLocked): ?>
                        <div class="tj-status info mt-3"><i class="bi bi-lock-fill ic"></i>
                            <div>
                                <h3>Your form is locked</h3>
                                <p>Your interview has been scheduled, so these details can no longer be changed here. If something is wrong, call <?php echo TJ_PHONE; ?> or email <?php echo TJ_EMAIL; ?>.</p>
                            </div>
                        </div>
                    <?php elseif ($doneCount < count($check)): ?>
                        <div class="mt-3"><?php echo tj_checklist_html(array_values(array_filter($check, fn($c) => !$c['done']))); ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <nav class="af-nav" aria-label="Sections">
                <?php if ($iReady): ?><a href="#interview-prefs">Interview times</a><?php endif; ?>
                <a href="#sec-personal">Personal</a>
                <a href="#sec-contact">Contact</a>
                <a href="#sec-education">Education</a>
                <a href="#sec-photo">Photo</a>
                <a href="#sec-docs">Documents</a>
                <a href="#sec-application">Role applied for</a>
            </nav>
            <div class="row">
                <!-- Interview preferences -->
                <?php if ($iReady): ?>
                <div class="col-12 af-sec" id="interview-prefs">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title mb-1"><i class="bi bi-calendar-check"></i> Interview preferences</h5>
                            <?php if ($iLocked): ?>
                                <div class="alert alert-success py-2 small mb-3"><i class="bi bi-lock"></i>
                                    Your interview has been scheduled<?php echo !empty($iRow['tech_interview_schedule']) ? ' for <b>' . htmlspecialchars(date('D, d M Y, g:i A', strtotime($iRow['tech_interview_schedule']))) . '</b>' : ''; ?>.
                                    These preferences can no longer be changed.</div>
                            <?php else: ?>
                                <p class="small text-muted mb-3">You can change these until your interview is scheduled. We will try to fit your interview into one of
                                    your preferred times, but the final schedule depends on our requirements and will be confirmed by email.</p>
                            <?php endif; ?>
                            <form method="post" enctype="multipart/form-data" id="interviewPrefsForm">
                                <input type="hidden" name="form-type" value="interview_prefs">
                                <fieldset <?php echo $iLocked ? 'disabled' : ''; ?>>
                                    <?php if (($iRow['association'] ?? '') === 'Intern'): $iMode = $iRow['interview_mode'] ?: 'In-person'; ?>
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold d-block">Interview mode</label>
                                            <div class="form-check form-check-inline">
                                                <input class="form-check-input" type="radio" name="interview_mode" id="im-in" value="In-person" <?php echo $iMode !== 'Online' ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="im-in">In-person at the branch</label>
                                            </div>
                                            <div class="form-check form-check-inline">
                                                <input class="form-check-input" type="radio" name="interview_mode" id="im-on" value="Online" <?php echo $iMode === 'Online' ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="im-on">Online (outstation students only)</label>
                                            </div>
                                            <div class="form-text">You can choose an online interview if you live outside the city of your preferred branch and are currently
                                                studying at a college outside that city. You will need to upload your college ID card or a letter from your college.</div>
                                            <div id="im-college" class="mt-2" style="<?php echo $iMode === 'Online' ? '' : 'display:none'; ?>">
                                                <label class="form-label small mb-1" for="college_id">College ID / college letter</label>
                                                <?php if (!empty($iRow['college_id_document'])): ?>
                                                    <div class="small mb-1"><i class="bi bi-check-circle text-success"></i> Uploaded:
                                                        <a href="<?php echo htmlspecialchars($iRow['college_id_document']); ?>" target="_blank">view</a> – upload again only to replace it.</div>
                                                <?php endif; ?>
                                                <input type="file" class="form-control" id="college_id" name="college_id" accept="image/*,application/pdf" style="max-width:420px"
                                                    data-has="<?php echo empty($iRow['college_id_document']) ? '0' : '1'; ?>">
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <label class="form-label fw-semibold d-block">When can you attend the interview?</label>
                                    <div id="slotPicker"></div>
                                    <?php if (!$iLocked): ?>
                                        <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-check2"></i> Save interview preferences</button>
                                    <?php endif; ?>
                                </fieldset>
                            </form>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="col-12">
                    <form name="signup" id="signup" action="application_form.php" method="post" enctype="multipart/form-data">
                        <input type="hidden" name="form-type" value="signup">
                        <fieldset <?php echo $dis; ?>>

                            <div class="card af-sec" id="sec-personal">
                                <div class="card-body">
                                    <h5 class="card-title"><i class="bi bi-person"></i> Personal details <span>· from your application, cannot be changed here</span></h5>
                                    <dl class="af-ro">
                                        <div><dt>Application number</dt><dd><?php echo $v('application_number'); ?></dd></div>
                                        <div><dt>Name</dt><dd><?php echo $v('applicant_name'); ?></dd></div>
                                        <div><dt>Date of birth</dt><dd><?php echo tj_e(tj_date($a['date_of_birth']) ?: $a['date_of_birth']); ?></dd></div>
                                        <div><dt>Gender</dt><dd><?php echo $v('gender'); ?></dd></div>
                                        <div><dt>Email</dt><dd><?php echo $v('email'); ?></dd></div>
                                    </dl>
                                </div>
                            </div>

                            <div class="card af-sec" id="sec-contact">
                                <div class="card-body">
                                    <h5 class="card-title"><i class="bi bi-telephone"></i> Contact</h5>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label req" for="telephone">Phone number</label>
                                            <input class="form-control" type="tel" name="telephone" id="telephone" inputmode="numeric"
                                                value="<?php echo $v('telephone'); ?>" pattern="^\d{10}$" required title="Please enter a valid 10-digit phone number">
                                            <div class="form-text">10 digits, without +91. We use it to reach you about interviews.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Email</label>
                                            <div class="form-control-plaintext"><?php echo $v('email'); ?></div>
                                            <div class="form-text">All updates are sent here. To change it, please contact us.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label req" for="postal_address">Current address</label>
                                            <textarea class="form-control" id="postal_address" name="postal_address" rows="3" placeholder="House, street, area, city, PIN code" required><?php echo $v('postal_address'); ?></textarea>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label req" for="permanent_address">Permanent address</label>
                                            <textarea class="form-control" id="permanent_address" name="permanent_address" rows="3" placeholder="House, street, area, city, PIN code" required><?php echo $v('permanent_address'); ?></textarea>
                                            <div class="form-check mt-1">
                                                <input type="checkbox" class="form-check-input" id="same-address">
                                                <label class="form-check-label small" for="same-address">Same as current address</label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card af-sec" id="sec-education">
                                <div class="card-body">
                                    <h5 class="card-title"><i class="bi bi-mortarboard"></i> Education and experience</h5>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label for="education_qualification" class="form-label req">Educational qualification</label>
                                            <select class="form-select" id="education_qualification" name="education_qualification" required>
                                                <option value="" disabled <?php echo empty($a['education_qualification']) ? 'selected' : ''; ?>>Select your qualification</option>
                                                <?php
                                                foreach (["Bachelor Degree Regular", "Bachelor Degree Correspondence", "Master Degree", "PhD (Doctorate Degree)", "Post Doctorate or 5 years experience", "Culture, Art & Sports etc.", "Class 12th Pass"] as $o) {
                                                    echo '<option value="' . tj_e($o) . '"' . (($a['education_qualification'] ?? '') === $o ? ' selected' : '') . '>' . tj_e($o) . '</option>';
                                                }
                                                ?>
                                            </select>
                                            <div class="form-text">Decides which certificates you are asked for during document verification.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label for="college_name" class="form-label req">College / University</label>
                                            <input type="text" class="form-control" id="college_name" name="college_name" placeholder="Full name of your college or university" value="<?php echo $v('college_name'); ?>" required>
                                            <div class="form-text">Where you study now or studied most recently.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label for="enrollment_number" class="form-label req">Enrolment number</label>
                                            <input type="text" class="form-control" id="enrollment_number" name="enrollment_number" placeholder="e.g. 2024CS12345" value="<?php echo $v('enrollment_number'); ?>" required>
                                            <div class="form-text">Your official enrolment or registration number at the college/university.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label for="specialization" class="form-label req">Area of specialisation</label>
                                            <input type="text" class="form-control" id="specialization" name="specialization" placeholder="e.g. Computer Science, Physics, Fine Arts" value="<?php echo $v('specialization'); ?>" required>
                                            <div class="form-text">The subject or stream of your graduation or master's.</div>
                                        </div>
                                        <div class="col-12">
                                            <label for="work_experience" class="form-label">Work experience</label>
                                            <input type="text" class="form-control" id="work_experience" name="work_experience" placeholder="e.g. 3 years teaching, 2 years in marketing" value="<?php echo $v('work_experience'); ?>">
                                            <div class="form-text">Job title and how long, if any.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label for="caste" class="form-label">Caste category</label>
                                            <select class="form-select" id="caste" name="caste">
                                                <option value="" disabled <?php echo empty($a['caste']) ? 'selected' : ''; ?>>Select your category</option>
                                                <?php
                                                foreach (["General" => "General", "SC" => "Scheduled Caste (SC)", "ST" => "Scheduled Tribe (ST)", "OBC" => "Other Backward Class (OBC)", "EWS" => "Economically Weaker Section (EWS)", "Prefer not to disclose" => "Prefer not to disclose"] as $o => $l) {
                                                    echo '<option value="' . tj_e($o) . '"' . (($a['caste'] ?? '') === $o ? ' selected' : '') . '>' . tj_e($l) . '</option>';
                                                }
                                                ?>
                                            </select>
                                            <div class="form-text">As per government records.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label for="caste_document" class="form-label">Caste certificate</label>
                                            <input type="file" class="form-control" id="caste_document" name="caste_document" accept=".pdf,.jpg,.jpeg,.png">
                                            <div class="form-text">PDF, JPG or PNG. <?php echo $fileLink($a['caste_document'] ?? ''); ?></div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card af-sec" id="sec-photo">
                                <div class="card-body">
                                    <h5 class="card-title"><i class="bi bi-person-square"></i> Photo <span class="tj-pill <?php echo $photoPill[0]; ?>"><?php echo $photoPill[1]; ?></span></h5>
                                    <div class="d-flex gap-3 flex-wrap align-items-start">
                                        <div class="af-photo" id="photoPreview">
                                            <?php if (!empty($a['applicant_photo']) && preg_match('~/d/([a-zA-Z0-9_-]+)~', $a['applicant_photo'], $pm)): ?>
                                                No preview<img src="../proxy_image.php?id=<?php echo tj_e($pm[1]); ?>&w=300&h=400" alt="Your photo" onerror="this.remove()">
                                            <?php else: ?>
                                                No photo yet
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex-grow-1" style="min-width:240px">
                                            <?php if ($photoOk): ?>
                                                <p class="mb-1"><i class="bi bi-check-circle-fill text-success"></i> Your photo has been accepted, so it can no longer be changed.</p>
                                            <?php else: ?>
                                                <?php if ($a['photo_verification'] === 'Rejected'): ?>
                                                    <p class="text-danger small mb-2"><i class="bi bi-exclamation-circle"></i> Your last photo was not accepted. Please upload a new one.</p>
                                                <?php endif; ?>
                                                <label for="applicant_photo" class="form-label">Upload a new photo</label>
                                                <input type="file" class="form-control" id="applicant_photo" name="applicant_photo" accept=".jpg,.jpeg,.png" style="max-width:420px">
                                            <?php endif; ?>
                                            <ul class="small text-muted mt-2 mb-0 ps-3">
                                                <li>Recent, passport-size, in colour</li>
                                                <li>Face clearly visible, plain light background, no caps or sunglasses</li>
                                                <li>JPG or PNG, up to 300 KB</li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card af-sec" id="sec-docs">
                                <div class="card-body">
                                    <h5 class="card-title"><i class="bi bi-folder2-open"></i> Documents</h5>
                                    <div class="af-file">
                                        <label for="resume_upload" class="form-label">Resume / CV</label>
                                        <div class="d-flex gap-3 flex-wrap align-items-center">
                                            <input type="file" class="form-control" id="resume_upload" name="resume_upload" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" style="max-width:420px">
                                            <?php echo $fileLink($a['resume_upload'] ?? '', 'View your resume'); ?>
                                        </div>
                                        <div class="form-text">PDF or Word preferred, up to 5 MB. Uploading again replaces the old one.</div>
                                    </div>
                                    <div class="af-file d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <div><b>Government ID</b>
                                            <div class="small text-muted"><?php echo !empty($a['supporting_document']) ? tj_e(($a['identifier'] ?: 'ID') . ' uploaded') . ' · ' . tj_e($a['identity_verification'] ?: 'being verified') : 'Not uploaded yet'; ?></div>
                                        </div>
                                        <a class="btn btn-sm btn-outline-primary" href="identity_verification.php">Identity verification</a>
                                    </div>
                                    <div class="af-file d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <div><b>Education certificates</b>
                                            <div class="small text-muted"><?php
                                                $need = $x['docs_needed'];
                                                $have = count(array_filter($need, fn($d) => !empty($x['docs'][$d])));
                                                echo $need ? "$have of " . count($need) . ' uploaded: ' . tj_e(implode(', ', array_map(fn($d) => TJ_DOC_NAMES[$d] ?? ucfirst(str_replace('_', ' ', (string)$d)), $need))) : 'Uploaded on the Document Verification page';
                                                echo $a['identity_verification'] !== 'Approved' ? '. Opens after your identity is verified.' : '';
                                            ?></div>
                                        </div>
                                        <a class="btn btn-sm btn-outline-primary" href="document_verification.php">Document verification</a>
                                    </div>
                                    <?php if (!empty($a['payment_photo'])): ?>
                                        <div class="af-file"><b>Payment screenshot</b>
                                            <div class="small"><?php echo preg_match('~^https?://~', (string)$a['payment_photo']) ? $fileLink($a['payment_photo'], 'View') : tj_e($a['payment_photo']); ?></div>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="af-save">
                                    <button type="submit" class="btn btn-primary" id="afSave"><i class="bi bi-check2"></i> Save changes</button>
                                    <span class="small text-muted">Only the fields you change are updated. Our team is told what changed.</span>
                                </div>
                            </div>
                        </fieldset>
                    </form>

                    <div class="card af-sec" id="sec-application">
                        <div class="card-body">
                            <h5 class="card-title"><i class="bi bi-briefcase"></i> Role applied for <span>· from your application</span></h5>
                            <dl class="af-ro">
                                <?php foreach ($ro as $k => $val): if (trim((string)$val) === '') continue; ?>
                                    <div><dt><?php echo tj_e($k); ?></dt><dd><?php echo tj_e($val); ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                            <p class="small text-muted mt-3 mb-0">To change any of these, please email <?php echo TJ_EMAIL; ?> with your application number.</p>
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
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <?php if ($iReady): ?>
    <script src="../assets_new/js/interview-slot-picker.js?v=1.0.0"></script>
    <script>
        (function () {
            var picker = InterviewSlotPicker.mount(document.getElementById('slotPicker'), {
                api: '../api/interview_slots.php',
                branch: <?php echo json_encode(($iRow['branch'] ?? '') === '' ? null : (string)$iRow['branch']); ?>,
                name: 'interview_slots[]',
                readOnly: <?php echo $iLocked ? 'true' : 'false'; ?>,
                selected: <?php echo json_encode(array_map(fn($p) => ['id' => (int)$p['slot_id'], 'start' => date('Y-m-d H:i', strtotime($p['slot_start'])), 'end' => date('Y-m-d H:i', strtotime($p['slot_end']))], $iPrefs)); ?>
            });
            var col = document.getElementById('im-college');
            document.querySelectorAll('input[name="interview_mode"]').forEach(function (r) {
                r.addEventListener('change', function () {
                    var online = document.getElementById('im-on').checked;
                    col.style.display = online ? '' : 'none';
                    var f = document.getElementById('college_id');
                    f.required = online && f.dataset.has !== '1';
                });
            });
            var on = document.getElementById('im-on');
            if (on) { var f = document.getElementById('college_id'); f.required = on.checked && f.dataset.has !== '1'; }
            <?php if ($iFlash): ?>
            Swal.fire(<?php echo json_encode($iFlash); ?>);
            <?php endif; ?>
        })();
    </script>
    <?php endif; ?>
    <script>
        (function () {
            // phone: digits only, at most 10
            var tel = document.getElementById('telephone');
            tel && tel.addEventListener('input', function () {
                var d = this.value.replace(/\D/g, '');
                if (d.length > 10 && d.indexOf('91') === 0) d = d.slice(2);      // +91 pasted in front
                else if (d.length === 11 && d[0] === '0') d = d.slice(1);       // leading 0
                this.value = d.slice(0, 10);
            });

            // permanent address = current address
            var same = document.getElementById('same-address'), cur = document.getElementById('postal_address'), perm = document.getElementById('permanent_address');
            if (same) {
                same.checked = cur.value.trim() !== '' && cur.value.trim() === perm.value.trim();
                var sync = function () { if (same.checked) perm.value = cur.value; perm.readOnly = same.checked; };
                same.addEventListener('change', sync);
                cur.addEventListener('input', function () { if (same.checked) perm.value = cur.value; });
                sync();
            }

            // photo: type and size, with a preview
            var ph = document.getElementById('applicant_photo');
            ph && ph.addEventListener('change', function () {
                var f = this.files[0];
                if (!f) return;
                if (['image/jpeg', 'image/png'].indexOf(f.type) < 0) { Swal.fire({ icon: 'warning', text: 'Please choose a JPG or PNG image.' }); this.value = ''; return; }
                if (f.size > 300 * 1024) { Swal.fire({ icon: 'warning', text: 'This photo is larger than 300 KB. Please choose a smaller one.' }); this.value = ''; return; }
                var box = document.getElementById('photoPreview');
                box.innerHTML = 'Preview<img alt="Preview">';
                box.querySelector('img').src = URL.createObjectURL(f);
            });
            var cv = document.getElementById('resume_upload');
            cv && cv.addEventListener('change', function () {
                if (this.files[0] && this.files[0].size > 5 * 1024 * 1024) { Swal.fire({ icon: 'warning', text: 'The resume is larger than 5 MB. Please choose a smaller file.' }); this.value = ''; }
            });

            // saving: one click, then wait
            var form = document.getElementById('signup'), btn = document.getElementById('afSave');
            form && form.addEventListener('submit', function (e) {
                if (form.dataset.sent) { e.preventDefault(); return; }
                form.dataset.sent = '1';
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving… please keep this page open';
            });
            // leaving with unsaved changes
            var dirty = false;
            form && form.addEventListener('input', function () { dirty = true; });
            form && form.addEventListener('change', function () { dirty = true; });
            form && form.addEventListener('submit', function () { dirty = false; });
            window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

            <?php if ($afFlash): ?>
            Swal.fire(<?php echo json_encode($afFlash); ?>);
            <?php endif; ?>
        })();
    </script>
</body>

</html>
