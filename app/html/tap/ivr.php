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

$a = tj_load($con, (string)$application_number);
if (!$a) {
    echo "An error occurred.\n";
    exit;
}
$app = (string)$a['application_number'];
$initiated = ($a['online_interview_initiated'] ?? '') === 't';
const IVR_MAX_SEC = 60;

/** The latest video sent, or null. */
function ivr_latest($con, string $app): ?array
{
    $r = pg_query_params($con, "SELECT id, drive_file_link, status, timestamp FROM vrc WHERE application_number = $1 ORDER BY timestamp DESC LIMIT 1", [$app]);
    $v = $r ? pg_fetch_assoc($r) : null;
    return ($v && !empty($v['drive_file_link']) && $v['drive_file_link'] !== 'NULL') ? $v : null;
}
$latest = ivr_latest($con, $app);
$vstate = !$latest ? 'none' : (strtolower((string)$latest['status']) === 'rejected' ? 'rejected' : (strtolower((string)$latest['status']) === 'pending' || $latest['status'] === null ? 'pending' : 'reviewed'));
$canRecord = $initiated && in_array($vstate, ['none', 'rejected'], true);

// ---------------------------------------------------------------- Upload (sent by the recorder below)
if ($_SERVER["REQUEST_METHOD"] == "POST" && ($_POST['action'] ?? '') === 'upload_interview_video') {
    $ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');
    $finish = function ($ok, $text) use ($ajax) {
        $_SESSION['ivr_flash'] = ['icon' => $ok ? 'success' : 'error', 'title' => $ok ? 'Video sent' : 'Not sent', 'text' => $text];
        if ($ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => $ok, 'message' => $text]);
        } else {
            header('Location: ivr.php');
        }
        exit;
    };
    // the video is always saved for the signed-in applicant, never for a number sent by the page
    if (!$initiated) $finish(false, 'The online interview has not been started for your application.');
    if (!$canRecord) $finish(false, 'We already have your video. You can record again only if it is not accepted.');
    $f = $_FILES['video_file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        error_log("[ivr] upload error " . ($f['error'] ?? 'none') . " for $app");
        $finish(false, 'The video did not arrive. Please check your connection and try again.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, ['video/webm', 'video/mp4', 'video/x-msvideo', 'video/quicktime', 'video/x-matroska'], true)) {
        $finish(false, 'This video format is not supported. Please try again in Chrome, Edge or Safari.');
    }
    $ext = $mime === 'video/mp4' || $mime === 'video/quicktime' ? 'mp4' : 'webm';
    $link = uploadeToDrive(['name' => "interview_video_{$app}.{$ext}", 'type' => $mime, 'tmp_name' => $f['tmp_name'], 'error' => 0, 'size' => $f['size']],
        '1f7c9h0_k7_Biatgh4XrAhas8wxXuWW3V', "interview_video_{$app}_" . time());
    if (!$link || !is_string($link)) {
        error_log("[ivr] Drive upload failed for $app");
        $finish(false, 'The video could not be saved. Please try again.');
    }
    $now = date('Y-m-d H:i:s');
    $r = pg_query_params($con, "INSERT INTO vrc (application_number, drive_file_link, timestamp, status) VALUES ($1, $2, $3, 'pending') RETURNING id", [$app, $link, $now]);
    if (!$r) {
        error_log("[ivr] insert failed after Drive upload. App $app, file $link: " . pg_last_error($con));
        $finish(false, 'Your video was uploaded but could not be recorded. Please contact us.');
    }
    $id = pg_fetch_result($r, 0, 0);
    try {
        if (!empty($a['email'])) {
            sendEmail("interview_video_submission", [
                "reference_number" => $id,
                "application_number" => $app,
                "applicant_name" => $a['applicant_name'],
                "drive_file_link" => $link,
                "submission_date" => date("d/m/Y g:i a", strtotime($now)),
            ], $a['email']);
        }
    } catch (Throwable $e) {
        error_log("[ivr] email failed: " . $e->getMessage());
    }
    $finish(true, 'Thank you. Your interview video has been sent. We will review it and email you the result.');
}
$flash = $_SESSION['ivr_flash'] ?? null;
unset($_SESSION['ivr_flash']);

// documents (step 1 of the online interview)
$x = tj_extras($con, $a);
$need = array_values(array_unique(array_merge(['aadhar_card'], $x['docs_needed'])));
$haveDocs = count(array_filter($need, fn($d) => !empty($x['docs'][$d]) && ($x['docs'][$d]['verification_status'] ?? '') !== 'Rejected'));
$deadline = !empty($a['tech_interview_schedule']) ? strtotime($a['tech_interview_schedule']) : null;
$daysLeft = $deadline ? (int)floor((strtotime(date('Y-m-d', $deadline)) - strtotime(date('Y-m-d'))) / 86400) : null;

$questions = [
    ['Introduce yourself.', 'Show the front and back of your Aadhaar card, holding each side in the frame for 5 seconds. Make sure both your face and the card are clearly visible.', false],
    ['What do you know about RSSI NGO and its key projects?', '', false],
    ['Preferred shift: Pre-primary (11am–3pm) / Primary (2:30pm–6:30pm)?', 'Final allocation is subject to business requirements and operational feasibility.', false],
    ['Are you aware that the internship requires a minimum commitment of 1 month, with a schedule of 4 days/week, 4 hours/day? Will you be able to manage this?', 'If you are a student of UPES, the minimum internship duration is 2 months, with a commitment of 4 days per week and 4 hours per day.', true],
    ['What is your expected joining date?', '', false],
    ['Would you be able to relocate to Lucknow for the 1-month duration of the internship?', 'There is no provision for remote work or hybrid arrangements for this internship. Candidates must be able to work on-site in Lucknow for the entire duration of the internship.', false],
    ['Which language(s) are you comfortable with? Are you comfortable teaching in Hindi as the primary medium of instruction?', '', false],
    ['Are you comfortable visiting students\' homes and interacting with their parents to understand their lifestyle and challenges for your case study?', 'This internship involves fieldwork that requires visiting students\' homes and engaging with their parents to gain insights into their lifestyle and challenges. Candidates must be comfortable with this aspect of the role.', false],
];
?>
<!doctype html>
<html lang="en">

<head>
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
    <title>Online Interview</title>

    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <?php echo tj_css(); ?>
    <style>
        .iv-steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
        .iv-step { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; display: flex; gap: 12px; align-items: flex-start; }
        .iv-step .n { width: 28px; height: 28px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; display: flex; align-items: center; justify-content: center; flex: none; }
        .iv-step.done .n { background: var(--rm-ok); color: #fff; }
        .iv-step b { display: block; }
        .iv-step small { color: var(--rm-sub); }
        .iv-q { list-style: none; padding: 0; margin: 0; counter-reset: q; }
        .iv-q li { counter-increment: q; display: flex; gap: 12px; padding: 10px 0; border-top: 1px solid var(--rm-line); }
        .iv-q li:first-child { border-top: 0; }
        .iv-q li::before { content: counter(q); width: 26px; height: 26px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .8rem; display: flex; align-items: center; justify-content: center; flex: none; }
        .iv-q b { font-weight: 600; font-size: .93rem; }
        .iv-q small { display: block; color: var(--rm-sub); margin-top: 3px; }
        .iv-q small.hi { color: var(--rm-bad); }
        .iv-sticky { position: sticky; top: 80px; }
        .iv-screen { background: #0f172a; border-radius: 14px; overflow: hidden; aspect-ratio: 4 / 3; position: relative; display: flex; align-items: center; justify-content: center; color: #cbd5e1; text-align: center; }
        .iv-screen video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; background: #0f172a; display: none; }
        .iv-screen video.on { display: block; }
        .iv-screen .ph i { font-size: 40px; display: block; margin-bottom: 6px; }
        .iv-rec { position: absolute; top: 10px; left: 10px; background: rgba(220, 38, 38, .92); color: #fff; font-weight: 700; font-size: .8rem; border-radius: 20px; padding: 3px 10px; display: none; z-index: 2; }
        .iv-rec.on { display: inline-flex; gap: 6px; align-items: center; }
        .iv-rec i { width: 8px; height: 8px; border-radius: 50%; background: #fff; animation: ivb 1s infinite; }
        @keyframes ivb { 50% { opacity: .2; } }
        .iv-time { font-family: ui-monospace, monospace; font-weight: 700; font-size: 1.05rem; }
        .iv-tbar { height: 5px; background: var(--rm-line); border-radius: 4px; overflow: hidden; margin-top: 6px; }
        .iv-tbar i { display: block; height: 100%; width: 0; background: var(--rm-bad); transition: width .9s linear; }
        .iv-ctrl { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; margin-top: 12px; }
        .iv-ctrl .btn { border-radius: 30px; padding: 7px 18px; }
        .iv-status { font-size: .86rem; color: var(--rm-sub); text-align: center; margin-top: 8px; min-height: 1.3em; }
        .iv-prog { height: 8px; background: var(--rm-line); border-radius: 6px; overflow: hidden; display: none; margin-top: 10px; }
        .iv-prog i { display: block; height: 100%; width: 0; background: var(--rm-brand); transition: width .2s; }
        .iv-tips { font-size: .86rem; margin: 0; padding-left: 18px; color: var(--rm-ink); }
        .iv-tips li { margin: 3px 0; }
        @media (max-width: 991px) { .iv-sticky { position: static; } }
    </style>
</head>

<body class="rm">
    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Online Interview</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item active">Online Interview</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section">
            <?php if (!$initiated): ?>
                <div class="row">
                    <div class="col-lg-8">
                        <div class="card">
                            <div class="card-body">
                                <div class="tj-status info"><i class="bi bi-camera-video-off ic"></i>
                                    <div>
                                        <h3>Your online interview has not been started</h3>
                                        <p>Most candidates have an in-person interview at the branch. If you qualify for an online interview and we start it for you, you will get an email and the video recorder will appear here.</p>
                                    </div>
                                </div>
                                <h5 class="card-title mt-3 pb-1">Who can have an online interview?</h5>
                                <p class="mb-2">Only candidates for <b>internship or volunteer</b> roles who meet <b>all</b> of these:</p>
                                <ul class="iv-tips mb-3">
                                    <li>Currently enrolled in a course, diploma or degree</li>
                                    <li>Their college or university is outside the city of the preferred branch</li>
                                    <li>They live outside the city of the preferred branch (outstation candidate)</li>
                                </ul>
                                <h5 class="card-title pb-1">How to ask for one</h5>
                                <p class="mb-1">Email <a href="mailto:<?php echo TJ_EMAIL; ?>?subject=<?php echo rawurlencode('Online interview request ' . $app); ?>"><?php echo TJ_EMAIL; ?></a> with:</p>
                                <ul class="iv-tips">
                                    <li>Your application number (<?php echo tj_e($app); ?>)</li>
                                    <li>A college letter or a valid college ID card showing your institution is outside the preferred branch city</li>
                                </ul>
                                <?php if (($a['association'] ?? '') === 'Intern'): ?>
                                    <p class="small mt-2 mb-0">Interns can also choose <a href="application_form.php#interview-prefs">Online as the interview mode</a> on the Application Form and upload their college ID there.</p>
                                <?php endif; ?>
                                <div class="tj-status bad mt-3"><i class="bi bi-exclamation-circle ic"></i>
                                    <div>
                                        <p>Candidates who live, or study at an institution, in the preferred branch city cannot have an online interview. They attend in person at the branch.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">Need help?</h5>
                                <?php echo tj_help_html(); ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <!-- Where things stand -->
                <div class="card">
                    <div class="card-body">
                        <?php if ($vstate === 'pending'): ?>
                            <div class="tj-status ok"><i class="bi bi-check-circle-fill ic"></i>
                                <div>
                                    <h3>We have your video</h3>
                                    <p>Sent on <?php echo tj_e(tj_date($latest['timestamp'], 'd M Y, g:i A')); ?>. We will review it and email you the result. You do not need to do anything else here.</p>
                                </div>
                            </div>
                        <?php elseif ($vstate === 'reviewed'): ?>
                            <div class="tj-status ok"><i class="bi bi-patch-check-fill ic"></i>
                                <div>
                                    <h3>Your video has been reviewed</h3>
                                    <p>Please check your email and your <a href="dashboard.php">application page</a> for the next step.</p>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="tj-status <?php echo $vstate === 'rejected' ? 'bad' : 'warn'; ?>"><i class="bi <?php echo $vstate === 'rejected' ? 'bi-arrow-repeat' : 'bi-camera-video'; ?> ic"></i>
                                <div>
                                    <h3><?php echo $vstate === 'rejected' ? 'Please record your video again' : 'Complete your online interview'; ?></h3>
                                    <p><?php echo $vstate === 'rejected' ? 'Your last video could not be accepted. Please record a new one, following the tips below.' : 'Two steps: upload your documents, then record one short video answering the questions below.'; ?>
                                        <?php if ($deadline): ?> Please finish by <b><?php echo date('l, d M Y', $deadline); ?></b><?php echo $daysLeft !== null && $daysLeft >= 0 ? ' (' . ($daysLeft === 0 ? 'today' : ($daysLeft === 1 ? 'tomorrow' : "$daysLeft days left")) . ')' : ''; ?>.<?php endif; ?></p>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="iv-steps mt-3">
                            <div class="iv-step <?php echo $haveDocs === count($need) ? 'done' : ''; ?>"><span class="n"><?php echo $haveDocs === count($need) ? '<i class="bi bi-check-lg"></i>' : '1'; ?></span>
                                <div><b>Upload your documents</b><small><?php echo $haveDocs; ?> of <?php echo count($need); ?> required uploaded. Include your college ID under "Other document".</small>
                                    <a class="small fw-semibold" href="document_verification.php">Document Verification <i class="bi bi-arrow-right"></i></a></div>
                            </div>
                            <div class="iv-step <?php echo in_array($vstate, ['pending', 'reviewed'], true) ? 'done' : ''; ?>"><span class="n"><?php echo in_array($vstate, ['pending', 'reviewed'], true) ? '<i class="bi bi-check-lg"></i>' : '2'; ?></span>
                                <div><b>Record your video interview</b><small><?php echo in_array($vstate, ['pending', 'reviewed'], true) ? 'Sent on ' . tj_e(tj_date($latest['timestamp'])) . '.' : 'One video, up to 1 minute, answering all ' . count($questions) . ' questions in order.'; ?></small></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-6">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">Questions to answer <span>· <?php echo count($questions); ?> questions, in this order</span></h5>
                                <ol class="iv-q">
                                    <?php foreach ($questions as [$q, $note, $hi]): ?>
                                        <li>
                                            <div><b><?php echo tj_e($q); ?></b><?php if ($note): ?><small class="<?php echo $hi ? 'hi' : ''; ?>"><?php echo tj_e($note); ?></small><?php endif; ?></div>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="iv-sticky">
                            <?php if ($canRecord): ?>
                                <div class="card">
                                    <div class="card-body">
                                        <h5 class="card-title d-flex justify-content-between align-items-center">Record your answers <span class="iv-time" id="ivTime">0:00 / 1:00</span></h5>
                                        <div class="iv-screen">
                                            <span class="iv-rec" id="ivRec"><i></i> REC</span>
                                            <div class="ph" id="ivPh"><i class="bi bi-camera-video"></i>Your camera preview appears here</div>
                                            <video id="liveVideo" autoplay muted playsinline></video>
                                            <video id="previewVideo" controls playsinline></video>
                                        </div>
                                        <div class="iv-tbar"><i id="ivTbar"></i></div>
                                        <div class="iv-ctrl">
                                            <button type="button" class="btn btn-outline-primary" id="camBtn"><i class="bi bi-camera-video"></i> Turn on camera</button>
                                            <button type="button" class="btn btn-danger" id="startRecordBtn" hidden><i class="bi bi-record-circle"></i> Start recording</button>
                                            <button type="button" class="btn btn-dark" id="stopRecordBtn" hidden><i class="bi bi-stop-circle"></i> Stop</button>
                                            <button type="button" class="btn btn-outline-secondary" id="retakeBtn" hidden><i class="bi bi-arrow-repeat"></i> Record again</button>
                                            <button type="button" class="btn btn-primary" id="uploadToDriveBtn" hidden><i class="bi bi-cloud-upload"></i> Send my video</button>
                                        </div>
                                        <div class="iv-prog" id="ivProg"><i></i></div>
                                        <div class="iv-status" id="videoStatusText">Turn on your camera to start. You can watch your video and record again before sending.</div>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title">Before you start</h5>
                                    <ul class="iv-tips">
                                        <li>Answer all <?php echo count($questions); ?> questions in order, within <b>1 minute</b>. Keep each answer short.</li>
                                        <li>Sit in a quiet, well-lit place. Face the light, look at the camera and speak clearly.</li>
                                        <li>Keep your Aadhaar card ready to show for question 1.</li>
                                        <li>Allow camera and microphone access when your browser asks.</li>
                                        <li>Use Chrome, Edge or Safari, on a laptop or phone. Stay on this page while the video is sending.</li>
                                    </ul>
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
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        <?php if ($flash): ?>Swal.fire(<?php echo json_encode($flash); ?>);<?php endif; ?>
    </script>
    <?php if ($canRecord): ?>
        <script>
            (function() {
                const MAX_SEC = <?php echo IVR_MAX_SEC; ?>;
                const $ = (id) => document.getElementById(id);
                const live = $('liveVideo'), preview = $('previewVideo'), ph = $('ivPh'), rec = $('ivRec'), status = $('videoStatusText');
                const camBtn = $('camBtn'), startBtn = $('startRecordBtn'), stopBtn = $('stopRecordBtn'), retakeBtn = $('retakeBtn'), sendBtn = $('uploadToDriveBtn');
                let stream = null, recorder = null, chunks = [], blob = null, mime = '', secs = 0, tick = null, busy = false;

                // the first format this browser can record (Safari records MP4, others WebM)
                const pickType = () => ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4']
                    .find(t => window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(t)) || '';
                const fmt = (s) => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
                const show = (el, on) => { el.hidden = !on; };
                const say = (t) => { status.textContent = t; };
                const timer = () => { $('ivTime').textContent = fmt(secs) + ' / ' + fmt(MAX_SEC); $('ivTbar').style.width = Math.min(100, secs / MAX_SEC * 100) + '%'; };

                if (!navigator.mediaDevices || !window.MediaRecorder) {
                    camBtn.disabled = true;
                    say('This browser cannot record video. Please open this page in Chrome, Edge or Safari.');
                }

                async function cameraOn() {
                    try {
                        stream = await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' }, audio: true });
                        live.srcObject = stream;
                        live.classList.add('on'); preview.classList.remove('on'); ph.style.display = 'none';
                        show(camBtn, false); show(startBtn, true);
                        say('Camera is ready. Press "Start recording" when you are.');
                    } catch (e) {
                        say('We could not use your camera or microphone. Please allow access in your browser settings and try again.');
                    }
                }
                function cameraOff() {
                    if (stream) stream.getTracks().forEach(t => t.stop());
                    stream = null; live.srcObject = null; live.classList.remove('on');
                }
                function start() {
                    mime = pickType();
                    chunks = [];
                    try { recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined); }
                    catch (e) { say('Recording could not start: ' + e.message); return; }
                    recorder.ondataavailable = (e) => { if (e.data.size) chunks.push(e.data); };
                    recorder.onstop = done;
                    recorder.start(250);
                    secs = 0; timer();
                    tick = setInterval(() => { secs++; timer(); if (secs >= MAX_SEC) stop(); }, 1000);
                    rec.classList.add('on'); show(startBtn, false); show(stopBtn, true);
                    say('Recording… answer the questions in order.');
                }
                function stop() {
                    clearInterval(tick);
                    if (recorder && recorder.state === 'recording') recorder.stop();
                }
                function done() {
                    rec.classList.remove('on'); show(stopBtn, false);
                    cameraOff();
                    const b = new Blob(chunks, { type: (recorder.mimeType || mime || 'video/webm').split(';')[0] });
                    if (b.size < 5000) { say('That recording was too short. Please try again.'); show(camBtn, true); ph.style.display = ''; return; }
                    blob = b;
                    preview.src = URL.createObjectURL(b); preview.classList.add('on');
                    show(retakeBtn, true); show(sendBtn, true);
                    say('Watch your video. If you are happy with it, press "Send my video".');
                }
                function retake() {
                    if (blob && !confirm('Record a new video? The one you just made will be discarded.')) return;
                    blob = null;
                    if (preview.src) URL.revokeObjectURL(preview.src);
                    preview.removeAttribute('src'); preview.classList.remove('on');
                    show(retakeBtn, false); show(sendBtn, false);
                    secs = 0; timer();
                    cameraOn();
                }
                function send() {
                    if (!blob || busy) return;
                    busy = true;
                    sendBtn.disabled = retakeBtn.disabled = true;
                    sendBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending…';
                    say('Sending your video. Please keep this page open.');
                    const fd = new FormData();
                    fd.append('action', 'upload_interview_video');
                    fd.append('video_file', blob, 'interview_video.' + (blob.type.indexOf('mp4') >= 0 ? 'mp4' : 'webm'));
                    const x = new XMLHttpRequest(), prog = $('ivProg');
                    prog.style.display = 'block';
                    x.open('POST', 'ivr.php'); x.setRequestHeader('X-Requested-With', 'fetch');
                    x.upload.onprogress = (e) => { if (e.lengthComputable) prog.firstElementChild.style.width = Math.round(e.loaded / e.total * 95) + '%'; };
                    x.onload = () => { busy = false; blob = null; location.href = 'ivr.php'; };
                    x.onerror = () => {
                        busy = false; prog.style.display = 'none';
                        sendBtn.disabled = retakeBtn.disabled = false;
                        sendBtn.innerHTML = '<i class="bi bi-cloud-upload"></i> Send my video';
                        say('Sending stopped. Please check your connection and press "Send my video" again.');
                    };
                    x.send(fd);
                }
                camBtn.addEventListener('click', cameraOn);
                startBtn.addEventListener('click', start);
                stopBtn.addEventListener('click', stop);
                retakeBtn.addEventListener('click', retake);
                sendBtn.addEventListener('click', send);
                // leaving while sending, or with a recorded video not yet sent
                window.addEventListener('beforeunload', (e) => { if (busy || blob) { e.preventDefault(); e.returnValue = ''; } });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
