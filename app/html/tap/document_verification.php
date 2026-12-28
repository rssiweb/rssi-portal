<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_tap.php");
include("../../util/email.php");
include("../../util/drive.php");
require_once __DIR__ . "/../../util/tap_journey.php";
require_once __DIR__ . "/../rssi-member/doc_archive_util.php";

if (!isLoggedIn("tid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();

/*
 * The applicant's documents. Same rules as the associates' page (rssi-member/digital_archive.php, doc_archive_util.php):
 *   one-time documents (Aadhaar, PAN, marksheets) lock once approved; while one waits for review, a new upload replaces it;
 *   certificates, previous employment and other documents can be added any time.
 * Uploads open once the identity is verified (as before), and close after a missed interview.
 */
$a = tj_load($con, (string)$application_number);
if (!$a) {
    echo "An error occurred.\n";
    exit;
}
$uploadedfor = (string)$a['application_number'];
const DV_TYPES = ['aadhar_card', 'pan_card', 'highschool', 'intermediate', 'graduation', 'post_graduation', 'previous_employment_information', 'additional_certificate', 'additional_doc'];
const DV_SECTIONS = ['id' => 'Identity', 'edu' => 'Education', 'work' => 'Work experience', 'more' => 'Certificates and other documents'];
$required = tj_required_docs($a['education_qualification'] ?? null, $a['association'] ?? null);   // set on Interview requirements
$noShow = !empty($a['tech_interview_schedule']) && $a['application_status'] === 'No-Show';
$open = $a['identity_verification'] === 'Approved' && !$noShow;

/* ------------------------------------------------------------------ upload */
if (($_POST['form-type'] ?? '') === 'archive') {
    $ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');
    $done = [];
    $problems = [];
    if (!$open) {
        $problems[] = $noShow ? 'Uploads are closed because the interview was missed. Please contact us.' : 'You can upload documents after your identity is verified.';
    } else {
        $groups = da_group(da_rows($con, $uploadedfor, ''));
        $now = date('Y-m-d H:i:s');
        $transaction_id = (string)time();
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $jobs = [];
        foreach (DV_TYPES as $key) {
            if (DA_TYPES[$key][1] === 'once' && !empty($_FILES['f_' . $key]['name'])) $jobs[] = [$key, $_FILES['f_' . $key], null];
        }
        $mf = $_FILES['m_file'] ?? null;
        if ($mf && is_array($mf['name'])) {
            foreach ($mf['name'] as $i => $n) {
                if ($n === '' || $n === null) continue;
                $jobs[] = [(string)($_POST['m_type'][$i] ?? ''), ['name' => $n, 'type' => $mf['type'][$i], 'tmp_name' => $mf['tmp_name'][$i], 'error' => $mf['error'][$i], 'size' => $mf['size'][$i]], trim((string)($_POST['m_name'][$i] ?? ''))];
            }
        }
        foreach ($jobs as [$key, $file, $name]) {
            if (!in_array($key, DV_TYPES, true)) { $problems[] = 'Unknown document type.'; continue; }
            $type = DA_TYPES[$key];
            $label = $type[0];
            if ($type[1] === 'once' && da_locked($groups[$key]['latest'] ?? null)) { $problems[] = "$label is already approved. Please contact us if it has to be changed."; continue; }
            if ($type[1] === 'many') {
                if ($key === 'additional_doc' && !isset(DA_OTHER_TYPES[$name])) { $problems[] = "Please choose what kind of document \"{$file['name']}\" is."; continue; }
                if ($key !== 'additional_doc' && $name === '') { $problems[] = "Please give a name for \"{$file['name']}\"."; continue; }
                $name = mb_substr($name, 0, 120);
            }
            if ($file['error'] !== UPLOAD_ERR_OK) { $problems[] = "\"{$file['name']}\" did not arrive. It may be too large."; continue; }
            if ($file['size'] > DA_MAX_MB * 1024 * 1024) { $problems[] = "\"{$file['name']}\" is larger than " . DA_MAX_MB . " MB."; continue; }
            $mime = $finfo->file($file['tmp_name']);
            if (!isset(DA_FILE_TYPES[$mime])) { $problems[] = "\"{$file['name']}\" is not a PDF or photo (JPG, PNG, WebP)."; continue; }
            try {
                $link = uploadeToDrive(['name' => $file['name'], 'type' => $mime, 'tmp_name' => $file['tmp_name']], '1PLipvcQ5qtyEHvmH9cRVM6usy2wuwDwq', $uploadedfor . "_" . $key . "_" . time() . "_" . count($done));
            } catch (Throwable $e) {
                error_log('[tap document_verification] ' . $e->getMessage());
                $link = null;
            }
            if (!$link) { $problems[] = "\"{$file['name']}\" could not be saved. Please try again."; continue; }
            $r = pg_query_params($con, "INSERT INTO archive (file_name, file_path, uploaded_for, uploaded_by, uploaded_on, transaction_id, certificate_name)
                VALUES ($1, $2, $3, $4, $5, $6, $7) RETURNING doc_id", [$key, $link, $uploadedfor, $uploadedfor, $now, $transaction_id, $name ?: null]);
            if (!$r) { $problems[] = "\"{$file['name']}\" could not be recorded. Please try again."; continue; }
            $done[] = ['title' => da_title(['file_name' => $key, 'certificate_name' => $name]), 'doc_id' => pg_fetch_result($r, 0, 0)];
        }
        if ($done && !empty($a['email'])) {
            $rowsHtml = '';
            foreach ($done as $d) $rowsHtml .= '<tr><td>' . tj_e($d['title']) . '</td><td>' . tj_e($transaction_id) . '</td><td>' . date('d/m/Y g:i a', strtotime($now)) . '</td><td>' . tj_e($d['doc_id']) . '</td></tr>';
            sendEmail("doc_upload", [
                "datafor" => $a['applicant_name'],
                "uploaded_files" => '<table border="1" cellpadding="5" cellspacing="0" style="width:100%;border-collapse:collapse"><thead><tr><th>Document</th><th>Transaction ID</th><th>Uploaded on</th><th>Document ID</th></tr></thead><tbody>' . $rowsHtml . '</tbody></table>',
            ], $a['email']);
        }
    }
    $_SESSION['dv_flash'] = ['done' => array_column($done, 'title'), 'problems' => $problems];
    if ($ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => (bool)$done || !$problems, 'done' => count($done), 'problems' => $problems]);
        exit;
    }
    header('Location: document_verification.php');
    exit;
}
$flash = $_SESSION['dv_flash'] ?? null;
unset($_SESSION['dv_flash']);

/* ------------------------------------------------------------------ what this applicant has */
$rows = da_rows($con, $uploadedfor, '');
$groups = da_group($rows);
$reqDone = 0;
$reqWaiting = 0;
$reqNeeded = [];
foreach ($required as $k) {
    $st = $groups[$k]['latest'] ? da_row_state($groups[$k]['latest']) : 'missing';
    if ($st === 'approved') $reqDone++;
    elseif ($st === 'pending') $reqWaiting++;
    else $reqNeeded[] = DA_TYPES[$k][0];
}
// a waiting copy that a newer copy of the same document replaced
$replaced = [];
$seen = [];
foreach ($rows as $r) {
    $k = da_copy_key($r);
    if (isset($seen[$k]) && da_row_state($r) === 'pending') $replaced[$r['doc_id']] = true;
    $seen[$k] = true;
}
$fmt = fn($d) => $d ? date('j M Y', strtotime($d)) : '';
$chip = function (string $state) {
    $map = [
        'approved' => ['ok', 'bi-check-circle-fill', 'Approved'],
        'locked' => ['ok', 'bi-lock-fill', 'Approved'],
        'pending' => ['info', 'bi-hourglass-split', 'Waiting for review'],
        'rejected' => ['bad', 'bi-x-circle-fill', 'Not accepted'],
        'missing' => ['', 'bi-circle', 'Not uploaded'],
        'reopen' => ['warn', 'bi-unlock', 'New copy allowed'],
        'replaced' => ['', 'bi-clock-history', 'Replaced by newer copy'],
    ];
    [$c, $i, $t] = $map[$state];
    return '<span class="tj-pill ' . $c . '"><i class="bi ' . $i . '"></i> ' . $t . '</span>';
};
$pct = $required ? (int)round(($reqDone + $reqWaiting) * 100 / count($required)) : 100;
$online = ($a['online_interview_initiated'] ?? '') === 't';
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

    <title>Document Verification</title>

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
        .dv { max-width: 980px; }
        .dv-sum { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 24px; }
        .dv-ring { width: 64px; height: 64px; border-radius: 50%; display: grid; place-items: center; font-weight: 700; flex: none; }
        .dv-ring span { width: 50px; height: 50px; border-radius: 50%; background: #fff; display: grid; place-items: center; font-size: 15px; }
        .dv-sum h2 { font-size: 1.1rem; font-weight: 700; margin: 0 0 4px; }
        .dv-sum p { margin: 0; color: var(--rm-sub); font-size: .9rem; }
        .dv-rules { margin-left: auto; font-size: .82rem; color: var(--rm-sub); max-width: 330px; }
        .dv-rules div { display: flex; gap: 8px; margin: 3px 0; }
        .dv-rules i { color: var(--rm-brand); }
        .dv-sec h3 { font-size: .78rem; font-weight: 700; color: var(--rm-sub); margin: 0 0 4px; text-transform: uppercase; letter-spacing: .05em; }
        .dv-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 16px; align-items: center; padding: 14px 0; border-top: 1px solid var(--rm-line); }
        .dv-row:first-of-type { border-top: 0; }
        .dv-name { font-weight: 650; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
        .dv-req { font-size: .7rem; font-weight: 700; color: var(--rm-warn); background: var(--rm-warn-soft); border-radius: 10px; padding: 1px 8px; }
        .dv-meta { font-size: .82rem; color: var(--rm-sub); margin-top: 4px; display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: center; }
        .dv-note { font-size: .84rem; border-radius: 10px; padding: 6px 10px; margin-top: 6px; }
        .dv-note.bad { background: var(--rm-bad-soft); color: var(--rm-bad); }
        .dv-note.info { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .dv-act { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
        .dv-pick { display: inline-flex; align-items: center; gap: 7px; border: 1px solid var(--rm-line); background: #fff; border-radius: 10px; padding: 6px 12px; font-size: .86rem; font-weight: 600; cursor: pointer; white-space: nowrap; margin: 0; }
        .dv-pick:hover { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .dv-pick input { display: none; }
        .dv-chosen { display: none; align-items: center; gap: 6px; font-size: .82rem; background: var(--rm-brand-soft); color: var(--rm-brand); border-radius: 10px; padding: 4px 6px 4px 10px; max-width: 260px; }
        .dv-chosen.on { display: inline-flex; }
        .dv-chosen span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dv-chosen button { border: 0; background: none; color: inherit; padding: 0 4px; }
        .dv-lock { font-size: .8rem; color: var(--rm-sub); display: flex; align-items: center; gap: 6px; }
        .dv-items { margin: 6px 0 0; padding: 0; list-style: none; }
        .dv-items li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; padding: 7px 10px; background: var(--rm-soft); border-radius: 10px; margin-bottom: 6px; font-size: .86rem; }
        .dv-items li .t { font-weight: 600; }
        .dv-items li .d { color: var(--rm-sub); font-size: .8rem; }
        .dv-items li .r { margin-left: auto; display: flex; align-items: center; gap: 10px; }
        .dv-new { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) auto; gap: 8px; align-items: center; margin-top: 8px; background: var(--rm-brand-soft); border: 1px dashed #b9cdf6; border-radius: 12px; padding: 8px; }
        .dv-new .x { border: 0; background: none; color: var(--rm-sub); font-size: 18px; }
        .dv-add { border: 0; background: none; color: var(--rm-brand); font-weight: 600; font-size: .86rem; padding: 6px 0; }
        .dv-bar { position: sticky; bottom: 0; z-index: 20; background: rgba(255, 255, 255, .96); backdrop-filter: blur(6px); border: 1px solid var(--rm-line); padding: 12px 20px; display: flex; align-items: center; gap: 12px; border-radius: var(--rm-radius); box-shadow: 0 -4px 16px rgba(15, 23, 42, .06); margin-bottom: 18px; }
        .dv-bar .n { font-size: .9rem; }
        .dv-bar .btn { margin-left: auto; }
        .dv-prog { display: none; flex: 1; height: 8px; border-radius: 6px; background: var(--rm-line); overflow: hidden; }
        .dv-prog i { display: block; height: 100%; width: 0; background: var(--rm-brand); transition: width .2s; }
        .dv-bar.busy .dv-prog { display: block; }
        fieldset[disabled] .dv-pick, fieldset[disabled] .dv-add { opacity: .5; pointer-events: none; }
        @media (max-width: 640px) {
            .dv-row { grid-template-columns: minmax(0, 1fr); }
            .dv-act { align-items: flex-start; }
            .dv-new { grid-template-columns: minmax(0, 1fr); }
            .dv-rules { margin-left: 0; }
        }
    </style>
</head>

<body class="rm">

    <?php include 'header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Document Verification</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item active">Document Verification</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section dv">
            <?php if ($flash): ?>
                <?php if ($flash['done']): ?>
                    <div class="alert alert-success alert-dismissible" role="alert"><i class="bi bi-check2-circle"></i>
                        Uploaded: <?php echo tj_e(implode(', ', $flash['done'])); ?>. Our team will check <?php echo count($flash['done']) === 1 ? 'it' : 'them'; ?> soon. A confirmation has been emailed to you.
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                <?php endif; ?>
                <?php if ($flash['problems']): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert"><i class="bi bi-exclamation-triangle"></i>
                        <?php echo count($flash['problems']) === 1 ? 'One file was not uploaded:' : 'Some files were not uploaded:'; ?>
                        <ul class="mb-0 mt-1"><?php foreach ($flash['problems'] as $p) echo '<li>' . tj_e($p) . '</li>'; ?></ul>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!$open): ?>
                <div class="tj-status <?php echo $noShow ? 'bad' : 'info'; ?> mb-3"><i class="bi <?php echo $noShow ? 'bi-x-circle-fill' : 'bi-lock-fill'; ?> ic"></i>
                    <div>
                        <h3><?php echo $noShow ? 'Uploads are closed' : 'Uploads open after your identity is verified'; ?></h3>
                        <p><?php echo $noShow ? 'You were marked as not attending your interview. If this is a mistake, please call ' . TJ_PHONE . ' or email ' . TJ_EMAIL . '.'
                                : 'First send your ID on the Identity Verification page. Once we verify it, you can upload your documents here. Below is the list, so you can keep them ready.'; ?></p>
                        <?php if (!$noShow && $a['identity_verification'] !== 'Approved'): ?><a class="btn btn-sm btn-primary mt-2" href="identity_verification.php">Go to Identity Verification</a><?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- summary -->
            <div class="card">
                <div class="card-body dv-sum">
                    <div class="dv-ring" style="background: conic-gradient(var(--rm-ok) <?php echo $pct; ?>%, var(--rm-line) 0)"><span><?php echo $reqDone + $reqWaiting; ?>/<?php echo count($required); ?></span></div>
                    <div style="flex:1;min-width:240px">
                        <h2><?php echo $reqDone === count($required) ? 'All required documents approved' : ($reqNeeded ? 'Documents we need from you' : 'All required documents sent'); ?></h2>
                        <p>
                            <?php if ($reqNeeded): ?>Still needed: <b><?php echo tj_e(implode(', ', $reqNeeded)); ?></b>.<?php endif; ?>
                            <?php if ($reqWaiting): ?> <?php echo $reqWaiting; ?> waiting for our review.<?php endif; ?>
                            <?php if (!$reqNeeded && !$reqWaiting): ?>Thank you. You can still add certificates if you have more.<?php endif; ?>
                        </p>
                        <?php if ($online): ?><p class="mt-1"><i class="bi bi-camera-video"></i> Online interview: upload these<?php echo !empty($a['tech_interview_schedule']) ? ' by <b>' . tj_e(tj_date($a['tech_interview_schedule'])) . '</b>' : ''; ?>, then <a href="ivr.php">record your video</a>.</p><?php endif; ?>
                    </div>
                    <div class="dv-rules">
                        <div><i class="bi bi-file-earmark-check"></i><span>Clear scans or photos of the <b>original</b> documents. PDF or photo, up to <?php echo DA_MAX_MB; ?> MB each.</span></div>
                        <div><i class="bi bi-lock"></i><span>ID and marksheets lock once approved.</span></div>
                        <div><i class="bi bi-briefcase"></i><span>Bring the originals to your interview too.</span></div>
                    </div>
                </div>
            </div>

            <form method="post" enctype="multipart/form-data" id="dvForm" action="document_verification.php" novalidate>
                <input type="hidden" name="form-type" value="archive">
                <fieldset <?php echo $open ? '' : 'disabled'; ?>>
                    <?php foreach (DV_SECTIONS as $sec => $secLabel): ?>
                        <div class="card dv-sec">
                            <div class="card-body">
                                <h3><?php echo tj_e($secLabel); ?></h3>
                                <?php foreach (DV_TYPES as $key): [$label, $kind, $s, $hint, $nameKind] = DA_TYPES[$key]; if ($s !== $sec) continue;
                                    $g = $groups[$key];
                                    $latest = $g['latest'];
                                    $isReq = in_array($key, $required, true);
                                ?>
                                    <?php if ($kind === 'once'):
                                        $locked = da_locked($latest);
                                        $state = !$latest ? 'missing' : ($locked ? 'locked' : (da_row_state($latest) === 'approved' ? 'reopen' : da_row_state($latest)));
                                    ?>
                                        <div class="dv-row">
                                            <div>
                                                <div class="dv-name"><?php echo tj_e($label); ?><?php if ($isReq && $state !== 'locked'): ?><span class="dv-req">Required</span><?php endif; ?></div>
                                                <div class="dv-meta">
                                                    <?php echo $chip($state); ?>
                                                    <?php if ($latest): ?>
                                                        <span>Uploaded <?php echo $fmt($latest['uploaded_on']); ?></span>
                                                        <a href="<?php echo tj_e($latest['file_path']); ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> View</a>
                                                    <?php elseif ($hint): ?><span><?php echo tj_e($hint); ?></span><?php endif; ?>
                                                </div>
                                                <?php if ($state === 'rejected'): ?>
                                                    <div class="dv-note bad"><b>Why:</b> <?php $why = trim((string)$latest['remarks']) ?: 'No reason given'; echo tj_e(preg_match('/[.!?]$/', $why) ? $why : $why . '.'); ?> Please upload a new copy.</div>
                                                <?php elseif ($state === 'reopen'): ?>
                                                    <div class="dv-note info">You may upload a new copy of this document.</div>
                                                <?php endif; ?>
                                            </div>
                                            <div class="dv-act">
                                                <?php if ($locked): ?>
                                                    <span class="dv-lock"><i class="bi bi-lock"></i> Locked. Contact us if it has to change.</span>
                                                <?php else: ?>
                                                    <label class="dv-pick"><i class="bi bi-upload"></i> <?php echo $state === 'missing' ? 'Choose file' : ($state === 'pending' ? 'Replace file' : 'Upload new copy'); ?>
                                                        <input type="file" name="f_<?php echo $key; ?>" accept=".pdf,image/jpeg,image/png,image/webp"></label>
                                                    <span class="dv-chosen"><i class="bi bi-paperclip"></i><span></span><button type="button" aria-label="Remove">✕</button></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <div class="dv-row" style="grid-template-columns: minmax(0, 1fr)">
                                            <div>
                                                <div class="dv-name"><?php echo tj_e($label); ?><span class="dv-meta" style="margin:0">· <?php echo count($g['all']); ?> uploaded · optional</span></div>
                                                <?php if ($hint): ?><div class="dv-meta"><?php echo tj_e($hint); ?></div><?php endif; ?>
                                                <?php if ($g['all']): ?>
                                                    <ul class="dv-items">
                                                        <?php foreach ($g['all'] as $r): $st = isset($replaced[$r['doc_id']]) ? 'replaced' : da_row_state($r); ?>
                                                            <li>
                                                                <span class="t"><?php echo tj_e(trim(substr(da_title($r), strlen($label) + 1)) ?: $label); ?></span>
                                                                <span class="d"><?php echo $fmt($r['uploaded_on']); ?></span>
                                                                <span class="r"><?php echo $chip($st); ?><a href="<?php echo tj_e($r['file_path']); ?>" target="_blank" rel="noopener">View</a></span>
                                                                <?php if ($st === 'rejected' && $r['remarks']): ?><div class="dv-note bad w-100 mt-0"><b>Why:</b> <?php echo tj_e($r['remarks']); ?></div><?php endif; ?>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php endif; ?>
                                                <div class="dv-newbox" data-type="<?php echo $key; ?>" data-name="<?php echo $nameKind; ?>"></div>
                                                <button type="button" class="dv-add" data-add="<?php echo $key; ?>"><i class="bi bi-plus-lg"></i> Add <?php echo $key === 'previous_employment_information' ? 'a job' : ($key === 'additional_certificate' ? 'a certificate' : 'a document'); ?></button>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($open): ?>
                        <div class="dv-bar" id="dvBar">
                            <span class="n" id="dvCount">Choose the files you want to add.</span>
                            <div class="dv-prog"><i></i></div>
                            <button type="submit" class="btn btn-primary" id="dvSubmit" disabled><i class="bi bi-cloud-upload"></i> Upload</button>
                        </div>
                    <?php endif; ?>
                </fieldset>
            </form>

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
    <?php if ($open): ?>
        <script>
            (function() {
                const MAX = <?php echo DA_MAX_MB; ?> * 1024 * 1024;
                const OK = /^(application\/pdf|image\/(jpeg|png|webp))$/;
                const OTHER = <?php echo json_encode(DA_OTHER_TYPES); ?>;
                const form = document.getElementById('dvForm');
                const esc = (s) => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                function checkFile(input) {
                    const f = input.files[0];
                    if (!f) return true;
                    if (f.size > MAX) { alert(`"${f.name}" is larger than <?php echo DA_MAX_MB; ?> MB. Please choose a smaller file.`); input.value = ''; return false; }
                    if (f.type && !OK.test(f.type)) { alert(`"${f.name}" is not a PDF or photo (JPG, PNG, WebP).`); input.value = ''; return false; }
                    return true;
                }
                function count() {
                    const files = [...form.querySelectorAll('input[type=file]')].filter(i => i.files.length).length;
                    document.getElementById('dvCount').textContent = files ? `${files} file${files === 1 ? '' : 's'} ready to upload` : 'Choose the files you want to add.';
                    document.getElementById('dvSubmit').disabled = !files;
                }
                form.querySelectorAll('.dv-pick input').forEach(inp => inp.addEventListener('change', () => {
                    const chosen = inp.closest('.dv-act').querySelector('.dv-chosen');
                    if (checkFile(inp) && inp.files[0]) { chosen.querySelector('span').textContent = inp.files[0].name; chosen.classList.add('on'); }
                    else chosen.classList.remove('on');
                    count();
                }));
                form.querySelectorAll('.dv-chosen button').forEach(b => b.addEventListener('click', () => {
                    const act = b.closest('.dv-act'); act.querySelector('input').value = ''; act.querySelector('.dv-chosen').classList.remove('on'); count();
                }));
                form.querySelectorAll('[data-add]').forEach(btn => btn.addEventListener('click', () => {
                    const box = form.querySelector(`.dv-newbox[data-type="${btn.dataset.add}"]`);
                    const kind = box.dataset.name, type = btn.dataset.add;
                    const name = kind === 'select'
                        ? `<select class="form-select" name="m_name[]" required><option value="">What is it?</option>${Object.entries(OTHER).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select>`
                        : `<input class="form-control" name="m_name[]" maxlength="120" required placeholder="${type === 'previous_employment_information' ? 'Organisation name' : 'Certificate or training name'}">`;
                    const row = document.createElement('div');
                    row.className = 'dv-new';
                    row.innerHTML = `<input type="hidden" name="m_type[]" value="${type}">${name}
                        <input class="form-control" type="file" name="m_file[]" accept=".pdf,image/jpeg,image/png,image/webp" required>
                        <button type="button" class="x" aria-label="Remove this row">✕</button>`;
                    box.appendChild(row);
                    row.querySelector('input[type=file]').addEventListener('change', (e) => { checkFile(e.target); count(); });
                    row.querySelector('.x').addEventListener('click', () => { row.remove(); count(); });
                    row.querySelector('[name="m_name[]"]').focus();
                }));
                form.addEventListener('submit', (e) => {
                    e.preventDefault();
                    for (const row of form.querySelectorAll('.dv-new')) {
                        const n = row.querySelector('[name="m_name[]"]'), f = row.querySelector('input[type=file]');
                        if (!f.files.length && !n.value) { row.remove(); continue; }
                        if (!n.value.trim()) { n.focus(); n.reportValidity(); return; }
                        if (!f.files.length) { f.focus(); f.reportValidity(); return; }
                    }
                    count();
                    if (document.getElementById('dvSubmit').disabled) return;
                    const bar = document.getElementById('dvBar'), btn = document.getElementById('dvSubmit');
                    bar.classList.add('busy'); btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading…';
                    document.getElementById('dvCount').textContent = 'Please keep this page open.';
                    const x = new XMLHttpRequest();
                    x.open('POST', 'document_verification.php'); x.setRequestHeader('X-Requested-With', 'fetch');
                    x.upload.onprogress = (ev) => { if (ev.lengthComputable) bar.querySelector('.dv-prog i').style.width = Math.round(ev.loaded / ev.total * 95) + '%'; };
                    x.onload = () => { bar.querySelector('.dv-prog i').style.width = '100%'; bar.classList.remove('busy'); location.href = 'document_verification.php'; };
                    x.onerror = () => { alert('The upload stopped. Please check your connection and try again.'); bar.classList.remove('busy'); btn.disabled = false; btn.innerHTML = '<i class="bi bi-cloud-upload"></i> Upload'; count(); };
                    x.send(new FormData(form));
                });
                window.addEventListener('beforeunload', (e) => { if (document.getElementById('dvBar').classList.contains('busy')) { e.preventDefault(); e.returnValue = ''; } });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
