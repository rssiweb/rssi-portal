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
$applicant_name = $a['applicant_name'];

const IV_TYPES = ['Aadhaar' => 'Aadhaar'];   // more can be added here later (PAN, Voter ID, Passport ...)
const IV_MAX_MB = 5;

/* What the candidate may do now:
 *   approved   - verified, nothing to do
 *   submitted  - sent, waiting for RSSI (a new copy can't be sent until it is checked)
 *   rejected   - not accepted, send again
 *   open       - nothing sent yet */
function iv_state(array $a): string
{
    if (($a['identity_verification'] ?? '') === 'Approved') return 'approved';
    if (empty($a['supporting_document'])) return 'open';
    if (($a['identity_verification'] ?? '') === 'Rejected' && ($a['application_status'] ?? '') !== 'Identity verification document submitted') return 'rejected';
    return 'submitted';
}
$state = iv_state($a);
$canSend = in_array($state, ['open', 'rejected'], true);

// ---------------------------------------------------------------- Submit
if ($_SERVER["REQUEST_METHOD"] == "POST" && ($_POST["form-type"] ?? '') === "verification") {
    $back = function ($icon, $title, $text) {
        $_SESSION['iv_flash'] = compact('icon', 'title', 'text');
        header('Location: identity_verification.php');
        exit;
    };
    if ($state === 'approved') $back('info', 'Already verified', 'Your identity is already verified, so there is nothing more to send.');
    if (!$canSend) $back('info', 'Already sent', 'We already have your ID and are checking it. You can send a new one only if it is not accepted.');

    $type = (string)($_POST['identifier'] ?? '');
    $number = preg_replace('/\s+/', '', (string)($_POST['identifierNumber'] ?? ''));
    $file = $_FILES['supportingDocument'] ?? null;
    if (!isset(IV_TYPES[$type])) $back('warning', 'Not sent', 'Please choose the type of ID.');
    if ($type === 'Aadhaar' && !preg_match('/^[2-9]\d{11}$/', $number)) $back('warning', 'Not sent', 'An Aadhaar number has 12 digits and does not start with 0 or 1. Please check it.');
    if (empty($_POST['agreeConfidentiality'])) $back('warning', 'Not sent', 'Please tick the box to accept the confidentiality statement.');
    if (!$file || empty($file['name']) || $file['error'] !== UPLOAD_ERR_OK) $back('warning', 'Not sent', 'Please attach a copy of your ID. If you did, the file may be too large.');
    if ($file['size'] > IV_MAX_MB * 1024 * 1024) $back('warning', 'Not sent', 'The file is larger than ' . IV_MAX_MB . ' MB. Please upload a smaller copy.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) $back('warning', 'Not sent', 'Please upload a PDF or a photo (JPG, PNG or WebP).');

    $link = uploadeToDrive(['name' => $file['name'], 'type' => $mime, 'tmp_name' => $file['tmp_name']], '1Y2cwzAYoU0__F2i2-4XnZDz9uH-xDcTn', $type . "_" . $application_number . "_" . time());
    if (!$link) $back('error', 'Not sent', 'Your file could not be saved. Please try again.');

    $r = pg_query_params($con, "UPDATE signup SET identifier = $1, identifier_number = $2, supporting_document = $3,
                                    application_status = 'Identity verification document submitted'
                                WHERE application_number = $4", [$type, $number, $link, $application_number]);
    if (!$r || pg_affected_rows($r) !== 1) $back('error', 'Not sent', 'We could not save your details. Please try again.');

    sendEmail("tap_identity_document_submitted", [
        "application_number" => $application_number,
        "applicant_name" => $applicant_name,
    ], 'info@rssi.in');
    $back('success', 'Sent', 'Thank you. We will verify your ID and email you the result.');
}
$flash = $_SESSION['iv_flash'] ?? null;
unset($_SESSION['iv_flash']);

$num = (string)($a['identifier_number'] ?? '');
$masked = $num !== '' ? str_repeat('•', max(0, strlen($num) - 4)) . substr($num, -4) : '';
$masked = trim(chunk_split($masked, 4, ' '));
$docId = preg_match('~/d/([a-zA-Z0-9_-]+)~', (string)($a['supporting_document'] ?? ''), $m) ? $m[1] : '';
$look = [
    'approved' => ['ok', 'bi-patch-check-fill', 'Your identity is verified', 'Thank you. Nothing more is needed here.'],
    'submitted' => ['info', 'bi-hourglass-split', 'We are checking your ID', 'You will get an email when it is done. You do not need to send it again.'],
    'rejected' => ['bad', 'bi-x-circle-fill', 'Your ID was not accepted', 'Please send a clear copy of a valid ID again, using the form below.'],
    'open' => ['warn', 'bi-person-vcard', 'Please send a copy of your ID', 'We need to verify your identity before your interview can be scheduled.'],
][$state];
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

    <title>Identity Verification</title>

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
        .iv-wrap { max-width: 920px; }
        .iv-sent { display: flex; gap: 18px; flex-wrap: wrap; align-items: flex-start; }
        .iv-thumb { width: 220px; height: 140px; border-radius: 12px; border: 1px solid var(--rm-line); background: var(--rm-soft); overflow: hidden; position: relative; display: flex; align-items: center; justify-content: center; color: var(--rm-sub); font-size: .85rem; flex: none; }
        .iv-thumb img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .iv-sent dl { margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 6px 16px; font-size: .92rem; }
        .iv-sent dt { color: var(--rm-sub); font-weight: 400; }
        .iv-sent dd { margin: 0; font-weight: 600; }
        .iv-drop { border: 2px dashed var(--rm-line); border-radius: 14px; padding: 18px; text-align: center; background: var(--rm-soft); cursor: pointer; transition: border-color .15s, background .15s; }
        .iv-drop:hover, .iv-drop.over { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .iv-drop input { display: none; }
        .iv-drop i { font-size: 28px; color: var(--rm-brand); }
        .iv-drop .chosen { font-weight: 600; color: var(--rm-ink); }
        .iv-prev { max-height: 220px; max-width: 100%; border-radius: 10px; margin-top: 10px; display: none; }
        .iv-tips { list-style: none; padding: 0; margin: 0; font-size: .88rem; }
        .iv-tips li { display: flex; gap: 8px; padding: 4px 0; }
        .iv-tips i { color: var(--rm-ok); }
        .iv-policy { max-height: 220px; overflow-y: auto; font-size: .84rem; color: var(--rm-sub); background: var(--rm-soft); border-radius: 10px; padding: 12px 16px; }
        .iv-policy h6 { font-size: .86rem; color: var(--rm-ink); margin: 10px 0 4px; }
        .iv-policy h6:first-child { margin-top: 0; }
        .iv-policy p { margin-bottom: 6px; }
        .req::after { content: ' *'; color: var(--rm-bad); }
    </style>
</head>

<body class="rm">

    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Identity Verification</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item active">Identity Verification</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section iv-wrap">
            <div class="card">
                <div class="card-body">
                    <div class="tj-status <?php echo $look[0]; ?>"><i class="bi <?php echo $look[1]; ?> ic"></i>
                        <div>
                            <h3><?php echo tj_e($look[2]); ?></h3>
                            <p><?php echo tj_e($look[3]); ?></p>
                            <?php if ($state === 'approved'): ?>
                                <a class="btn btn-sm btn-outline-primary mt-2" href="document_verification.php">Next: upload your documents <i class="bi bi-arrow-right"></i></a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($a['supporting_document'])): ?>
                        <h5 class="card-title mt-3 pb-2">What you sent</h5>
                        <div class="iv-sent">
                            <div class="iv-thumb">
                                <span><i class="bi bi-file-earmark-text"></i> Document</span>
                                <?php if ($docId): ?><img src="../proxy_image.php?id=<?php echo tj_e($docId); ?>&w=500&h=320" alt="Your ID" onerror="this.remove()"><?php endif; ?>
                            </div>
                            <dl>
                                <dt>ID type</dt>
                                <dd><?php echo tj_e($a['identifier'] ?: '—'); ?></dd>
                                <dt>Number</dt>
                                <dd><?php echo tj_e($masked ?: '—'); ?></dd>
                                <dt>Status</dt>
                                <dd><?php
                                    $pill = ['approved' => ['ok', 'Verified'], 'submitted' => ['info', 'Being checked'], 'rejected' => ['bad', 'Not accepted'], 'open' => ['', '']][$state];
                                    echo '<span class="tj-pill ' . $pill[0] . '">' . $pill[1] . '</span>';
                                    ?></dd>
                                <dt>File</dt>
                                <dd><a href="<?php echo tj_e($a['supporting_document']); ?>" target="_blank" rel="noopener">Open</a></dd>
                            </dl>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($canSend): ?>
                <div class="row">
                    <div class="col-lg-8">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title"><?php echo $state === 'rejected' ? 'Send your ID again' : 'Send your ID'; ?></h5>
                                <form name="verification" id="verification" action="identity_verification.php" method="post" enctype="multipart/form-data">
                                    <input type="hidden" name="form-type" value="verification">
                                    <div class="row g-3">
                                        <div class="col-md-5">
                                            <label class="form-label req fw-semibold" for="identifier">Type of ID</label>
                                            <select class="form-select" id="identifier" name="identifier" required>
                                                <?php foreach (IV_TYPES as $v => $l): ?>
                                                    <option value="<?php echo tj_e($v); ?>" <?php echo ($a['identifier'] ?? 'Aadhaar') === $v ? 'selected' : ''; ?>><?php echo tj_e($l); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-7">
                                            <label class="form-label req fw-semibold" for="identifierNumber">ID number</label>
                                            <input type="text" class="form-control" id="identifierNumber" name="identifierNumber" inputmode="numeric" autocomplete="off"
                                                placeholder="1234 5678 9012" value="<?php echo tj_e(trim(chunk_split($num, 4, ' '))); ?>" required>
                                            <div class="form-text">The 12-digit number printed on your Aadhaar card.</div>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label req fw-semibold" for="supportingDocument">Copy of your ID</label>
                                            <label class="iv-drop w-100" id="ivDrop">
                                                <input type="file" id="supportingDocument" name="supportingDocument" accept=".pdf,image/jpeg,image/png,image/webp" required>
                                                <i class="bi bi-cloud-arrow-up"></i>
                                                <div class="chosen" id="ivChosen">Tap to choose a file, or drop it here</div>
                                                <div class="small text-muted">PDF or photo, up to <?php echo IV_MAX_MB; ?> MB. Include both sides of the card.</div>
                                                <img class="iv-prev" id="ivPrev" alt="Preview">
                                            </label>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-semibold">Confidentiality statement</label>
                                            <div class="iv-policy">
                                                <h6>1. Personal information collection</h6>
                                                <p>All personal information collected by RSSI is done so exclusively with your consent, by means of a form posted on our website, an email received from you, or by telephone. No information is collected automatically.</p>
                                                <h6>2. Use of your personal information</h6>
                                                <p>The personal information collected is only used by RSSI staff for the purposes defined at the time of the collection or a use that complies with these purposes. We do not share your information with any third parties.</p>
                                                <p>As mentioned above, we use your personal information to appropriately process your requests and present you with the information you need to access. We also use all of the information you provide voluntarily in order to make your visits on our site possible. This information might, at a later time, allow us to add customized elements to our site or to plan its content more appropriately, based on user interests.</p>
                                                <p>If you have granted us the permission to, we can use your personal information in order to send you newsletters, with the intent of offering you the best service possible.</p>
                                                <h6>3. Sharing of your personal information</h6>
                                                <p>We will not, in any circumstances, share your personal information with other individuals or organizations without your permission, including public organizations, corporations, or individuals, except when applicable by law. We do not sell, communicate, or divulge your information to any mailing lists. We can offer to add your address to an RSSI Network mailing list or list server if you request it. In this last case, you may at any time ask us to remove your name from such lists.</p>
                                                <p>The only exception is if the law or a court order compels us to. We will share your information with government agencies if they need or request it.</p>
                                                <h6>4. Storage and safety of your personal information</h6>
                                                <p>We store your file ourselves. In addition, we use and apply the appropriate security measures to preserve the confidentiality of your information.</p>
                                                <p>RSSI notably uses software to monitor traffic on its network in order to detect unauthorized attempts to download or change information, or to otherwise damage the site. This software receives and records the IP address of the computer used by the person visiting our website, the date and time of the visit, and the pages viewed. We do not attempt to make the connection between these addresses and the identities of the individuals who visit our site, unless an intrusion or disruption attempt is detected.</p>
                                            </div>
                                            <div class="form-check mt-2">
                                                <input class="form-check-input" type="checkbox" id="agreeConfidentiality" name="agreeConfidentiality" required>
                                                <label class="form-check-label" for="agreeConfidentiality">I have read and understood the Confidentiality Statement. I give my consent to the processing of my personal data by RSSI.</label>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="d-flex justify-content-end mt-3">
                                        <button type="submit" class="btn btn-primary" id="ivSend"><i class="bi bi-send"></i> Send for verification</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">For a quick approval</h5>
                                <ul class="iv-tips">
                                    <li><i class="bi bi-check2-circle"></i> Front and back of the card, in one file if you can</li>
                                    <li><i class="bi bi-check2-circle"></i> All four corners visible, nothing cut off</li>
                                    <li><i class="bi bi-check2-circle"></i> Sharp and readable, no glare or shadows</li>
                                    <li><i class="bi bi-check2-circle"></i> The name matches the name on your application</li>
                                    <li><i class="bi bi-check2-circle"></i> The number you type matches the card</li>
                                </ul>
                                <a class="small d-inline-block mt-2" href="https://myaadhaar.uidai.gov.in/genricDownloadAadhaar/en" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Download your e-Aadhaar</a>
                            </div>
                        </div>
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">What happens next</h5>
                                <p class="small text-muted mb-0">Our team checks your ID and emails you the result. Once it is verified, the Document Verification page opens and we schedule your interview.</p>
                            </div>
                        </div>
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
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (function() {
            const form = document.getElementById('verification');
            if (form) {
                const num = document.getElementById('identifierNumber'), file = document.getElementById('supportingDocument'),
                    drop = document.getElementById('ivDrop'), chosen = document.getElementById('ivChosen'), prev = document.getElementById('ivPrev');
                // number: digits only, shown in groups of 4
                num.addEventListener('input', () => {
                    const d = num.value.replace(/\D/g, '').slice(0, 12);
                    num.value = d.replace(/(\d{4})(?=\d)/g, '$1 ');
                    num.setCustomValidity(d.length === 0 || /^[2-9]\d{11}$/.test(d) ? '' : 'Please enter the 12-digit Aadhaar number.');
                });
                const show = () => {
                    const f = file.files[0];
                    prev.style.display = 'none';
                    if (!f) { chosen.textContent = 'Tap to choose a file, or drop it here'; return; }
                    if (f.size > <?php echo IV_MAX_MB; ?> * 1024 * 1024) { Swal.fire({ icon: 'warning', text: 'This file is larger than <?php echo IV_MAX_MB; ?> MB. Please choose a smaller one.' }); file.value = ''; return show(); }
                    if (f.type && !/^(application\/pdf|image\/(jpeg|png|webp))$/.test(f.type)) { Swal.fire({ icon: 'warning', text: 'Please choose a PDF or a photo (JPG, PNG or WebP).' }); file.value = ''; return show(); }
                    chosen.innerHTML = '<i class="bi bi-paperclip"></i> ' + f.name.replace(/[&<>"']/g, '');
                    if (f.type.startsWith('image/')) { prev.src = URL.createObjectURL(f); prev.style.display = 'block'; }
                };
                file.addEventListener('change', show);
                ['dragover', 'dragenter'].forEach(ev => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
                ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, () => drop.classList.remove('over')));
                drop.addEventListener('drop', (e) => { e.preventDefault(); if (e.dataTransfer.files.length) { file.files = e.dataTransfer.files; show(); } });
                form.addEventListener('submit', (e) => {
                    if (form.dataset.sent) { e.preventDefault(); return; }
                    form.dataset.sent = '1';
                    const b = document.getElementById('ivSend');
                    b.disabled = true;
                    b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending… please keep this page open';
                });
            }
            <?php if ($flash): ?>Swal.fire(<?php echo json_encode($flash); ?>);<?php endif; ?>
        })();
    </script>
</body>

</html>
