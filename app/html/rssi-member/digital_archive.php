<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/drive.php");
include("../../util/email.php");
require_once __DIR__ . "/doc_archive_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * My documents. Rules are in doc_archive_util.php:
 *   one-time documents (marksheets, PAN, Aadhaar, offer letter) lock by themselves once approved;
 *   certificates, previous employment and other documents can be added any time, and every upload is kept.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$uploadedfor = (string)($associatenumber ?? '');
$m = pg_query_params($con, "SELECT fullname, eduq, engagement, applicationnumber, email FROM rssimyaccount_members WHERE associatenumber = $1", [$uploadedfor]);
$member = $m ? (pg_fetch_assoc($m) ?: []) : [];
$datafor = $member['fullname'] ?? '';
$applicationnumber = (string)($member['applicationnumber'] ?? '');
$required = da_required($member['eduq'] ?? '', $member['engagement'] ?? '');

/* ------------------------------------------------------------------ upload */
if (($_POST['form-type'] ?? '') === 'archive') {
    $ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');
    $groups = da_group(da_rows($con, $uploadedfor, $applicationnumber));
    $now = date('Y-m-d H:i:s');
    $transaction_id = (string)time();
    $done = [];
    $problems = [];
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    // what was sent: one file per one-time document, and any number of new rows for the others
    $jobs = [];
    foreach (DA_TYPES as $key => $t) {
        if ($t[1] === 'once' && !empty($_FILES['f_' . $key]['name'])) $jobs[] = [$key, $_FILES['f_' . $key], null];
    }
    $mf = $_FILES['m_file'] ?? null;
    if ($mf && is_array($mf['name'])) {
        foreach ($mf['name'] as $i => $n) {
            if ($n === '' || $n === null) continue;
            $file = ['name' => $n, 'type' => $mf['type'][$i], 'tmp_name' => $mf['tmp_name'][$i], 'error' => $mf['error'][$i], 'size' => $mf['size'][$i]];
            $jobs[] = [(string)($_POST['m_type'][$i] ?? ''), $file, trim((string)($_POST['m_name'][$i] ?? ''))];
        }
    }

    foreach ($jobs as [$key, $file, $name]) {
        $type = DA_TYPES[$key] ?? null;
        $label = $type ? $type[0] : 'Document';
        if (!$type) { $problems[] = 'Unknown document type.'; continue; }
        if ($type[1] === 'once' && da_locked($groups[$key]['latest'] ?? null)) { $problems[] = "$label is already approved. Ask HR if it has to be changed."; continue; }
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
            $link = uploadeToDrive(['name' => $file['name'], 'type' => $mime, 'tmp_name' => $file['tmp_name']], '1S6uLPt5G7hX4Iacgzx73gqdXsO-uKA4R', $uploadedfor . "_" . $key . "_" . time() . "_" . count($done));
        } catch (Throwable $e) {
            error_log('[digital_archive] ' . $e->getMessage());
            $link = null;
        }
        if (!$link) { $problems[] = "\"{$file['name']}\" could not be saved to Google Drive. Please try again."; continue; }
        $r = pg_query_params($con, "INSERT INTO archive (file_name, file_path, uploaded_for, uploaded_by, uploaded_on, transaction_id, certificate_name)
            VALUES ($1, $2, $3, $4, $5, $6, $7) RETURNING doc_id", [$key, $link, $uploadedfor, $uploadedfor, $now, $transaction_id, $name ?: null]);
        if (!$r) { $problems[] = "\"{$file['name']}\" could not be recorded. Please try again."; continue; }
        $done[] = ['title' => da_title(['file_name' => $key, 'certificate_name' => $name]), 'doc_id' => pg_fetch_result($r, 0, 0)];
    }

    if ($done && !empty($member['email'])) {
        $rowsHtml = '';
        foreach ($done as $d) $rowsHtml .= '<tr><td>' . $h($d['title']) . '</td><td>' . $h($transaction_id) . '</td><td>' . date('d/m/Y g:i a', strtotime($now)) . '</td><td>' . $h($d['doc_id']) . '</td></tr>';
        sendEmail("doc_upload", [
            "datafor" => $datafor,
            "uploaded_files" => '<table border="1" cellpadding="5" cellspacing="0" style="width:100%;border-collapse:collapse"><thead><tr><th>Document</th><th>Transaction ID</th><th>Uploaded on</th><th>Document ID</th></tr></thead><tbody>' . $rowsHtml . '</tbody></table>',
        ], $member['email']);
    }
    $_SESSION['da_flash'] = ['done' => array_column($done, 'title'), 'problems' => $problems];
    if ($ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => (bool)$done || !$problems, 'done' => count($done), 'problems' => $problems]);
        exit;
    }
    header('Location: digital_archive.php');
    exit;
}
$flash = $_SESSION['da_flash'] ?? null;
unset($_SESSION['da_flash']);

/* ------------------------------------------------------------------ what this person has */
$groups = da_group(da_rows($con, $uploadedfor, $applicationnumber));
$reqDone = 0;
$reqNeeded = [];
foreach ($required as $k) {
    $st = $groups[$k]['latest'] ? da_row_state($groups[$k]['latest']) : 'missing';
    if ($st === 'approved') $reqDone++;
    elseif ($st !== 'pending') $reqNeeded[] = DA_TYPES[$k][0];
}
$flags = da_review_flags(da_rows($con, $uploadedfor, $applicationnumber), $uploadedfor);
$waiting = count(array_filter($flags, fn($f) => $f !== 'replaced'));
$fmt = fn($d) => $d ? date('j M Y', strtotime($d)) : '';
$chip = function (string $state, ?array $row = null) use ($h) {
    $map = [
        'approved' => ['ok', 'bi-check-circle-fill', 'Approved'],
        'locked'   => ['ok', 'bi-lock-fill', 'Approved'],
        'pending'  => ['wait', 'bi-hourglass-split', 'Waiting for review'],
        'rejected' => ['bad', 'bi-x-circle-fill', 'Not accepted'],
        'missing'  => ['none', 'bi-circle', 'Not uploaded'],
        'reopen'   => ['wait', 'bi-unlock', 'Re-upload allowed'],
        'replaced' => ['none', 'bi-clock-history', 'Replaced by newer copy'],
    ];
    [$c, $i, $t] = $map[$state];
    return '<span class="da-chip ' . $c . '"><i class="bi ' . $i . '"></i> ' . $t . '</span>';
};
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
    <style>
        .da { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; max-width: 980px; }
        .da-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .da-sum { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 24px; }
        .da-ring { width: 64px; height: 64px; border-radius: 50%; display: grid; place-items: center; font-weight: 700; color: #1f2937; flex: none; }
        .da-ring span { width: 50px; height: 50px; border-radius: 50%; background: #fff; display: grid; place-items: center; font-size: 15px; }
        .da-sum h2 { font-size: 18px; font-weight: 600; margin: 0 0 4px; }
        .da-sum p { margin: 0; color: var(--sub); font-size: 14px; }
        .da-rules { margin-left: auto; font-size: 13px; color: var(--sub); max-width: 340px; }
        .da-rules div { display: flex; gap: 8px; margin: 3px 0; }
        .da-rules i { color: var(--blue); }
        .da-sec h3 { font-size: 15px; font-weight: 600; color: #374151; margin: 0 0 6px; text-transform: uppercase; letter-spacing: .04em; font-size: 12.5px; }
        .da-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 16px; align-items: center; padding: 14px 0; border-top: 1px solid var(--line); }
        .da-row:first-of-type { border-top: 0; }
        .da-name { font-weight: 600; color: #1f2937; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
        .da-req { font-size: 11px; font-weight: 600; color: #b45309; background: #fef3e0; border-radius: 10px; padding: 1px 8px; }
        .da-meta { font-size: 13px; color: var(--sub); margin-top: 3px; display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: center; }
        .da-meta a { font-weight: 500; }
        .da-note { font-size: 13px; border-radius: 10px; padding: 6px 10px; margin-top: 6px; }
        .da-note.bad { background: #fdecea; color: #8c1d18; }
        .da-note.info { background: #eef4fe; color: #1e4fa3; }
        .da-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .da-chip.ok { background: #e6f4ea; color: #137333; }
        .da-chip.wait { background: #fff4d6; color: #8a5a00; }
        .da-chip.bad { background: #fdecea; color: #b3261e; }
        .da-chip.none { background: #f1f3f4; color: #5f6368; }
        .da-act { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
        .da-pick { display: inline-flex; align-items: center; gap: 7px; border: 1px solid #d5dce7; background: #fff; border-radius: 10px; padding: 6px 12px; font-size: 13.5px; font-weight: 500; color: #1f2937; cursor: pointer; white-space: nowrap; }
        .da-pick:hover { border-color: #9ab8f0; background: #f6f9ff; }
        .da-pick input { display: none; }
        .da-chosen { display: none; align-items: center; gap: 6px; font-size: 13px; background: #e8f0fe; color: #1a4ea8; border-radius: 10px; padding: 4px 6px 4px 10px; max-width: 280px; }
        .da-chosen.on { display: inline-flex; }
        .da-chosen span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .da-chosen button { border: 0; background: none; color: inherit; padding: 0 4px; }
        .da-lockmsg { font-size: 12.5px; color: var(--sub); display: flex; align-items: center; gap: 6px; }
        .da-items { margin: 6px 0 0; padding: 0; list-style: none; }
        .da-items li { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; padding: 7px 10px; background: var(--soft); border-radius: 10px; margin-bottom: 6px; font-size: 13.5px; }
        .da-items li .t { font-weight: 500; color: #1f2937; }
        .da-items li .d { color: var(--sub); font-size: 12.5px; }
        .da-items li .r { margin-left: auto; display: flex; align-items: center; gap: 10px; }
        .da-new { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) auto; gap: 8px; align-items: center; margin-top: 8px; background: #f6f9ff; border: 1px dashed #b9cdf6; border-radius: 12px; padding: 8px; }
        .da-new .form-control, .da-new .form-select { font-size: 14px; }
        .da-new .x { border: 0; background: none; color: #6b7280; font-size: 18px; }
        .da-add { border: 0; background: none; color: var(--blue); font-weight: 600; font-size: 13.5px; padding: 6px 0; }
        .da-bar { position: sticky; bottom: 0; z-index: 20; background: rgba(255, 255, 255, .96); backdrop-filter: blur(6px); border-top: 1px solid var(--line); padding: 12px 20px; display: flex; align-items: center; gap: 12px; border-radius: 16px 16px 0 0; box-shadow: 0 -6px 18px rgba(15, 23, 42, .06); }
        .da-bar .n { font-size: 14px; color: #374151; }
        .da-bar .btn { margin-left: auto; border-radius: 10px; padding: 8px 18px; }
        .da-prog { display: none; flex: 1; height: 8px; border-radius: 6px; background: #e3e7ee; overflow: hidden; }
        .da-prog i { display: block; height: 100%; width: 0; background: var(--blue); transition: width .2s; }
        .da-bar.busy .da-prog { display: block; }
        @media (max-width: 640px) {
            .da-row { grid-template-columns: minmax(0, 1fr); }
            .da-act { align-items: flex-start; }
            .da-new { grid-template-columns: minmax(0, 1fr); }
            .da-rules { margin-left: 0; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section da">
            <?php if ($flash): ?>
                <?php if ($flash['done']): ?>
                    <div class="alert alert-success alert-dismissible" role="alert"><i class="bi bi-check2-circle"></i>
                        Uploaded: <?php echo $h(implode(', ', $flash['done'])); ?>. HR will review <?php echo count($flash['done']) === 1 ? 'it' : 'them'; ?> soon.
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                <?php endif; ?>
                <?php if ($flash['problems']): ?>
                    <div class="alert alert-danger alert-dismissible" role="alert"><i class="bi bi-exclamation-triangle"></i>
                        <?php echo count($flash['problems']) === 1 ? 'One file was not uploaded:' : 'Some files were not uploaded:'; ?>
                        <ul class="mb-0 mt-1"><?php foreach ($flash['problems'] as $p) echo '<li>' . $h($p) . '</li>'; ?></ul>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                <?php endif; ?>
            <?php endif; ?>

            <!-- summary -->
            <div class="da-card da-sum">
                <?php $pct = $required ? round($reqDone / count($required) * 100) : 100; ?>
                <div class="da-ring" style="background: conic-gradient(#1e8e3e <?php echo $pct; ?>%, #e6e9ef 0)"><span><?php echo $reqDone; ?>/<?php echo count($required); ?></span></div>
                <div>
                    <h2><?php echo $reqDone === count($required) ? 'All required documents approved' : 'Your documents'; ?></h2>
                    <p>
                        <?php if ($reqNeeded): ?>Still needed: <b><?php echo $h(implode(', ', $reqNeeded)); ?></b>.<?php endif; ?>
                        <?php if ($waiting): ?> <?php echo $waiting; ?> waiting for HR review.<?php endif; ?>
                        <?php if (!$reqNeeded && !$waiting): ?>Nothing is waiting. You can still add certificates any time.<?php endif; ?>
                    </p>
                </div>
                <div class="da-rules">
                    <div><i class="bi bi-lock"></i><span>ID, marksheets and the offer letter lock once approved.</span></div>
                    <div><i class="bi bi-plus-circle"></i><span>Certificates and other documents can be added any time. Older ones are kept.</span></div>
                    <div><i class="bi bi-file-earmark-check"></i><span>PDF or photo, up to <?php echo DA_MAX_MB; ?> MB each. Upload only the files you are adding.</span></div>
                </div>
            </div>

            <form method="post" enctype="multipart/form-data" id="daForm" novalidate>
                <input type="hidden" name="form-type" value="archive">
                <?php foreach (DA_SECTIONS as $sec => $secLabel): ?>
                    <div class="da-card da-sec">
                        <h3><?php echo $h($secLabel); ?></h3>
                        <?php foreach (DA_TYPES as $key => [$label, $kind, $s, $hint, $nameKind]): if ($s !== $sec) continue;
                            $g = $groups[$key];
                            $latest = $g['latest'];
                            $isReq = in_array($key, $required, true);
                        ?>
                            <?php if ($kind === 'once'):
                                $locked = da_locked($latest);
                                $state = !$latest ? 'missing' : ($locked ? 'locked' : (da_row_state($latest) === 'approved' ? 'reopen' : da_row_state($latest)));
                            ?>
                                <div class="da-row">
                                    <div>
                                        <div class="da-name"><?php echo $h($label); ?><?php if ($isReq && $state !== 'locked'): ?><span class="da-req">Required</span><?php endif; ?></div>
                                        <div class="da-meta">
                                            <?php echo $chip($state); ?>
                                            <?php if ($latest): ?>
                                                <span>Uploaded <?php echo $fmt($latest['uploaded_on']); ?></span>
                                                <a href="<?php echo $h($latest['file_path']); ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> View</a>
                                            <?php elseif ($hint): ?><span><?php echo $h($hint); ?></span><?php endif; ?>
                                        </div>
                                        <?php if ($state === 'rejected'): ?>
                                            <div class="da-note bad"><b>Why:</b> <?php $why = trim((string)$latest['remarks']) ?: 'No reason given'; echo $h(preg_match('/[.!?]$/', $why) ? $why : $why . '.'); ?> Please upload a new copy.</div>
                                        <?php elseif ($state === 'reopen'): ?>
                                            <div class="da-note info">HR has allowed you to upload a new copy.</div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="da-act">
                                        <?php if ($locked): ?>
                                            <span class="da-lockmsg"><i class="bi bi-lock"></i> Locked. Ask HR if it has to change.</span>
                                        <?php else: ?>
                                            <label class="da-pick"><i class="bi bi-upload"></i> <?php echo $state === 'missing' ? 'Choose file' : ($state === 'pending' ? 'Replace file' : 'Upload new copy'); ?>
                                                <input type="file" name="f_<?php echo $key; ?>" accept=".pdf,image/jpeg,image/png,image/webp" data-label="<?php echo $h($label); ?>"></label>
                                            <span class="da-chosen"><i class="bi bi-paperclip"></i><span></span><button type="button" aria-label="Remove">✕</button></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="da-row" style="grid-template-columns: minmax(0, 1fr)">
                                    <div>
                                        <div class="da-name"><?php echo $h($label); ?><span class="da-meta" style="margin:0">· <?php echo count($g['all']); ?> uploaded</span></div>
                                        <?php if ($hint): ?><div class="da-meta"><?php echo $h($hint); ?></div><?php endif; ?>
                                        <?php if ($g['all']): ?>
                                            <ul class="da-items">
                                                <?php foreach ($g['all'] as $r): $st = da_row_state($r); if (($flags[$r['doc_id']] ?? '') === 'replaced') $st = 'replaced'; ?>
                                                    <li>
                                                        <span class="t"><?php echo $h(trim(substr(da_title($r), strlen($label) + 1)) ?: $label); ?></span>
                                                        <span class="d"><?php echo $fmt($r['uploaded_on']); ?></span>
                                                        <span class="r"><?php echo $chip($st); ?><a href="<?php echo $h($r['file_path']); ?>" target="_blank" rel="noopener">View</a></span>
                                                        <?php if ($st === 'rejected' && $r['remarks']): ?><div class="da-note bad w-100 mt-0"><b>Why:</b> <?php echo $h($r['remarks']); ?></div><?php endif; ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                        <div class="da-newbox" data-type="<?php echo $key; ?>" data-name="<?php echo $nameKind; ?>"></div>
                                        <button type="button" class="da-add" data-add="<?php echo $key; ?>"><i class="bi bi-plus-lg"></i> Add <?php echo $key === 'previous_employment_information' ? 'a job' : ($key === 'additional_certificate' ? 'a certificate' : 'a document'); ?></button>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>

                <div class="da-bar" id="daBar">
                    <span class="n" id="daCount">Choose the files you want to add.</span>
                    <div class="da-prog"><i></i></div>
                    <button type="submit" class="btn btn-primary" id="daSubmit" disabled><i class="bi bi-cloud-upload"></i> Upload</button>
                </div>
            </form>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const MAX = <?php echo DA_MAX_MB; ?> * 1024 * 1024;
            const OK = /^(application\/pdf|image\/(jpeg|png|webp))$/;
            const OTHER = <?php echo json_encode(DA_OTHER_TYPES); ?>;
            const form = document.getElementById('daForm');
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
                document.getElementById('daCount').textContent = files ? `${files} file${files === 1 ? '' : 's'} ready to upload` : 'Choose the files you want to add.';
                document.getElementById('daSubmit').disabled = !files;
            }
            // one-time documents: show the chosen file next to the button
            form.querySelectorAll('.da-pick input').forEach(inp => inp.addEventListener('change', () => {
                const chosen = inp.closest('.da-act').querySelector('.da-chosen');
                if (checkFile(inp) && inp.files[0]) { chosen.querySelector('span').textContent = inp.files[0].name; chosen.classList.add('on'); }
                else chosen.classList.remove('on');
                count();
            }));
            form.querySelectorAll('.da-chosen button').forEach(b => b.addEventListener('click', () => {
                const act = b.closest('.da-act'); act.querySelector('input').value = ''; act.querySelector('.da-chosen').classList.remove('on'); count();
            }));
            // repeat documents: add as many rows as needed
            form.querySelectorAll('[data-add]').forEach(btn => btn.addEventListener('click', () => {
                const box = form.querySelector(`.da-newbox[data-type="${btn.dataset.add}"]`);
                const kind = box.dataset.name, type = btn.dataset.add;
                const name = kind === 'select'
                    ? `<select class="form-select" name="m_name[]" required><option value="">What is it?</option>${Object.entries(OTHER).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select>`
                    : `<input class="form-control" name="m_name[]" maxlength="120" required placeholder="${type === 'previous_employment_information' ? 'Organisation name' : 'Certificate or training name'}">`;
                const row = document.createElement('div');
                row.className = 'da-new';
                row.innerHTML = `<input type="hidden" name="m_type[]" value="${type}">${name}
                    <input class="form-control" type="file" name="m_file[]" accept=".pdf,image/jpeg,image/png,image/webp" required>
                    <button type="button" class="x" aria-label="Remove this row">✕</button>`;
                box.appendChild(row);
                row.querySelector('input[type=file]').addEventListener('change', (e) => { checkFile(e.target); count(); });
                row.querySelector('.x').addEventListener('click', () => { row.remove(); count(); });
                row.querySelector('[name="m_name[]"]').focus();
            }));
            // send with a progress bar; the page then reloads and shows what was saved
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                // a new row needs its name and its file
                for (const row of form.querySelectorAll('.da-new')) {
                    const n = row.querySelector('[name="m_name[]"]'), f = row.querySelector('input[type=file]');
                    if (!f.files.length && !n.value) { row.remove(); continue; }
                    if (!n.value.trim()) { n.focus(); n.reportValidity(); return; }
                    if (!f.files.length) { f.focus(); f.reportValidity(); return; }
                }
                count();
                if (document.getElementById('daSubmit').disabled) return;
                const bar = document.getElementById('daBar'), btn = document.getElementById('daSubmit');
                bar.classList.add('busy'); btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading…';
                document.getElementById('daCount').textContent = 'Please keep this page open.';
                const x = new XMLHttpRequest();
                x.open('POST', 'digital_archive.php'); x.setRequestHeader('X-Requested-With', 'fetch');
                x.upload.onprogress = (ev) => { if (ev.lengthComputable) bar.querySelector('.da-prog i').style.width = Math.round(ev.loaded / ev.total * 95) + '%'; };
                x.onload = () => { bar.querySelector('.da-prog i').style.width = '100%'; bar.classList.remove('busy'); location.href = 'digital_archive.php'; };
                x.onerror = () => { alert('The upload stopped. Please check your connection and try again.'); bar.classList.remove('busy'); btn.disabled = false; btn.innerHTML = '<i class="bi bi-cloud-upload"></i> Upload'; count(); };
                x.send(new FormData(form));
            });
            window.addEventListener('beforeunload', (e) => { if (document.getElementById('daBar').classList.contains('busy')) { e.preventDefault(); e.returnValue = ''; } });
        })();
    </script>
</body>

</html>
