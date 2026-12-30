<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/notice_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Write a notice in the portal (Admins and Offline Managers, like "New notice" on ams.php):
 * write → live preview on the letterhead → publish. On publishing the notice gets the next notice ID and its
 * reference number (KBS-RSSI/<year>/<month>/<notice ID>), the writer's signature, a share link and a QR code that opens
 * the public check page (notice.php). It is listed on the Announcement portal like any other notice.
 * Signatures (and the organisation seal, Admin) are uploaded here once and reused. Needs migrations/notice_compose.sql.
 * Other pages can hand over a ready text: $_SESSION['nt_prefill'][key] = [category, subject, body, copy_to], then ?prefill=key.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$canAdd = ($role == 'Admin' || $role == 'Offline Manager');
$isAdmin = $role === 'Admin';
$CATEGORIES = ['Internal', 'Public', 'News & Press Releases'];
$me = (string)$associatenumber;
$ready = nt_ready($con);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $out = function (array $a, int $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; };
    if (($_SERVER['HTTP_X_NOTICE'] ?? '') !== '1') $out(['ok' => false, 'message' => 'Bad request.'], 400);
    if (!$canAdd) $out(['ok' => false, 'message' => 'Only Admins and Offline Managers can write notices.'], 403);
    if (!$ready) $out(['ok' => false, 'message' => 'Please run migrations/notice_compose.sql first.'], 409);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $act = (string)($in['action'] ?? '');

    if ($act === 'preview') {
        $sig = nt_signature($con, $me); $seal = nt_signature($con, '__seal__');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['date'] ?? '')) ? $in['date'] : date('Y-m-d');
        $html = nt_render(['ref' => preg_replace('~/\d+$~', '/…', nt_ref(0, $date)) . '  (number given on publishing)', 'date' => $date, 'body' => nt_purify((string)($in['body'] ?? '')),
            'copy_to' => (string)($in['copy_to'] ?? NT_DEFAULT_COPY), 'draft' => true, 'qr_url' => '',
            'sign' => nt_sign_block($sig, $seal)]);
        $out(['ok' => true, 'html' => $html]);
    }
    if ($act === 'sign_save') {   // signature, own seal, sizes and (Admin) organisation seal, saved together
        if (!nt_sign_cols_ready($con)) $out(['ok' => false, 'message' => 'Please run the updated migrations/notice_compose.sql (it adds seal and size columns).'], 409);
        $img = function ($v, string $what) use ($out) {
            $v = (string)$v; if ($v === '') return null;
            $c = nt_clean_image($v);
            if (!$c) $out(['ok' => false, 'message' => "The $what image could not be used. Please choose a PNG or JPG photo again."], 422);
            return $c;
        };
        $sigImg = $img($in['image'] ?? '', 'signature');
        $ownSeal = $img($in['own_seal'] ?? '', 'seal');
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        $des = trim(mb_substr((string)($in['designation'] ?? ''), 0, 80));
        $place = trim(mb_substr((string)($in['place'] ?? ''), 0, 80));
        if (!$sigImg) $out(['ok' => false, 'message' => 'Please choose your signature image.'], 422);
        if ($name === '' || $des === '') $out(['ok' => false, 'message' => 'Please give your name and designation.'], 422);
        $org = is_array($in['org'] ?? null) ? $in['org'] : null;
        if ($org && !$isAdmin) $out(['ok' => false, 'message' => 'Only an Admin can change the organisation seal.'], 403);
        $orgImg = $org ? $img($org['image'] ?? '', 'organisation seal') : null;

        pg_query($con, 'BEGIN');
        $ok = pg_query_params($con, "INSERT INTO notice_signatures (associatenumber, image, display_name, designation, place_line, sig_height, seal_image, seal_height, show_text, updated_at)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, now())
            ON CONFLICT (associatenumber) DO UPDATE SET image = EXCLUDED.image, display_name = EXCLUDED.display_name, designation = EXCLUDED.designation,
            place_line = EXCLUDED.place_line, sig_height = EXCLUDED.sig_height, seal_image = EXCLUDED.seal_image, seal_height = EXCLUDED.seal_height,
            show_text = EXCLUDED.show_text, updated_at = now()",
            [$me, $sigImg, $name, $des, $place ?: null, nt_size($in['sig_h'] ?? null, 'sig'), $ownSeal, nt_size($in['own_seal_h'] ?? null, 'own_seal'),
             ($ownSeal && empty($in['show_text'])) ? 'f' : 't']);
        if ($ok && $org) {
            $ok = $orgImg
                ? pg_query_params($con, "INSERT INTO notice_signatures (associatenumber, image, sig_height, updated_at) VALUES ('__seal__', $1, $2, now())
                    ON CONFLICT (associatenumber) DO UPDATE SET image = EXCLUDED.image, sig_height = EXCLUDED.sig_height, updated_at = now()", [$orgImg, nt_size($org['h'] ?? null, 'seal')])
                : pg_query($con, "DELETE FROM notice_signatures WHERE associatenumber = '__seal__'");
        }
        if (!$ok) { pg_query($con, 'ROLLBACK'); $out(['ok' => false, 'message' => 'Could not save. Nothing was changed – please try again.'], 500); }
        pg_query($con, 'COMMIT');
        $out(['ok' => true]);
    }
    if ($act === 'signature' || $act === 'seal') {
        if ($act === 'seal' && !$isAdmin) $out(['ok' => false, 'message' => 'Only an Admin can change the seal.'], 403);
        $who = $act === 'seal' ? '__seal__' : $me;
        if (!empty($in['remove'])) {
            pg_query_params($con, "DELETE FROM notice_signatures WHERE associatenumber = $1", [$who]);
            $out(['ok' => true]);
        }
        $img = nt_clean_image((string)($in['image'] ?? ''));
        if (!$img) $out(['ok' => false, 'message' => 'Please choose a PNG or JPG image (the page makes it small before saving).'], 422);
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        $des = trim(mb_substr((string)($in['designation'] ?? ''), 0, 80));
        $place = trim(mb_substr((string)($in['place'] ?? ''), 0, 80));
        if ($act === 'signature' && ($name === '' || $des === '')) $out(['ok' => false, 'message' => 'Please give your name and designation.'], 422);
        $r = pg_query_params($con, "INSERT INTO notice_signatures (associatenumber, image, display_name, designation, place_line, updated_at) VALUES ($1, $2, $3, $4, $5, now())
            ON CONFLICT (associatenumber) DO UPDATE SET image = EXCLUDED.image, display_name = EXCLUDED.display_name, designation = EXCLUDED.designation,
            place_line = EXCLUDED.place_line, updated_at = now()", [$who, $img, $name ?: null, $des ?: null, $place ?: null]);
        $out($r ? ['ok' => true] : ['ok' => false, 'message' => 'Could not save.'], $r ? 200 : 500);
    }
    if ($act === 'publish') {
        $cat = (string)($in['category'] ?? '');
        $sub = trim(mb_substr((string)($in['subject'] ?? ''), 0, 200));
        if (!in_array($cat, $CATEGORIES, true) || $sub === '') $out(['ok' => false, 'message' => 'Category and subject are required.'], 422);
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['date'] ?? '')) ? $in['date'] . ' ' . date('H:i:s') : null;
        $copy = trim(mb_substr((string)($in['copy_to'] ?? ''), 0, 600));
        $res = nt_publish($con, $me, $cat, $sub, (string)($in['body'] ?? ''), $copy !== '' ? $copy : NT_DEFAULT_COPY, $date);
        if (isset($res['error'])) $out(['ok' => false, 'message' => $res['error']], 422);
        // a notice prepared by another page (e.g. the monthly ration check): link it back and forget the prepared text
        $pk = (string)($in['prefill'] ?? '');
        if ($pk !== '' && !empty($_SESSION['nt_prefill'][$pk])) {
            if (!empty($_SESSION['nt_prefill'][$pk]['ration_run'])) @pg_query_params($con, "UPDATE ration_runs SET notice_id = $1 WHERE id = $2", [$res['id'], (int)$_SESSION['nt_prefill'][$pk]['ration_run']]);
            unset($_SESSION['nt_prefill'][$pk]);
        }
        $out(['ok' => true] + $res);
    }
    $out(['ok' => false, 'message' => 'Unknown action.'], 400);
}

if (!$canAdd) { http_response_code(403); exit('Only Admins and Offline Managers can write notices.'); }
$sig = $ready ? nt_signature($con, $me) : null;
$seal = $ready ? nt_signature($con, '__seal__') : null;
$meRow = pg_fetch_assoc(pg_query_params($con, "SELECT fullname, position FROM rssimyaccount_members WHERE associatenumber = $1", [$me])) ?: [];
$pre = ['category' => 'Public', 'subject' => '', 'body' => '', 'copy_to' => NT_DEFAULT_COPY];
$preKey = (string)($_GET['prefill'] ?? '');
if ($preKey !== '' && !empty($_SESSION['nt_prefill'][$preKey])) $pre = array_merge($pre, $_SESSION['nt_prefill'][$preKey]);
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <?= nt_styles(false) ?>
    <style>
        .nc-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; align-items: start; }
        @media (max-width: 1199px) { .nc-grid { grid-template-columns: 1fr; } }
        .nc-card { padding: 16px 18px; }
        .nc-card h2 { font-size: 1rem; font-weight: 700; margin: 0 0 12px; color: #1f2937; }
        .nc-tools { display: flex; gap: 2px; flex-wrap: wrap; border: 1px solid var(--rm-line); border-bottom: 0; border-radius: 10px 10px 0 0; padding: 4px; background: #fafbfc; }
        .nc-tools button { border: 0; background: none; padding: 5px 8px; border-radius: 6px; color: #374151; font-size: .9rem; }
        .nc-tools button:hover { background: #eef1f5; }
        .nc-tools .sep { width: 1px; background: var(--rm-line); margin: 3px 4px; }
        .nc-editor { min-height: 320px; max-height: 60vh; overflow: auto; border: 1px solid var(--rm-line); border-radius: 0 0 10px 10px; padding: 14px 16px; background: #fff; outline: none;
                     font-family: "Times New Roman", Times, "Noto Serif Devanagari", "Nirmala UI", serif; font-size: 12.5pt; line-height: 1.5; }
        .nc-editor:focus { border-color: #9ab8f0; box-shadow: 0 0 0 3px rgba(53, 103, 214, .10); }
        .nc-editor:empty::before { content: attr(data-placeholder); color: #9aa3af; }
        .nc-editor table { border-collapse: collapse; margin: 6px 0; }
        .nc-editor th, .nc-editor td { border: 1px solid #555; padding: 2px 8px; min-width: 60px; }
        .nc-editor p { margin: 0 0 8px; }
        .nc-sig { display: flex; gap: 14px; align-items: center; background: #f7f9fc; border-radius: 12px; padding: 10px 14px; }
        .nc-sig img { max-height: 42px; max-width: 120px; flex: none; background: #fff; border-radius: 6px; padding: 2px; }
        .nc-sig .none { color: #b3261e; font-size: .88rem; }
        .nc-prev { position: sticky; top: 76px; }
        .nc-prev .frame { background: #eef1f5; border-radius: 12px; padding: 12px; overflow: hidden; }
        .nc-prev .scaler { transform-origin: top left; }
        .nc-bar { display: flex; gap: 10px; align-items: center; margin-top: 14px; flex-wrap: wrap; }
        .nc-crop { background: repeating-conic-gradient(#f1f3f6 0% 25%, #fff 0% 50%) 50% / 16px 16px; border: 1px solid var(--rm-line); border-radius: 10px; min-height: 110px; display: flex; align-items: center; justify-content: center; padding: 8px; }
        .nc-crop img { max-width: 100%; max-height: 140px; }
        .nc-crop.sm { min-height: 78px; } .nc-crop.sm img { max-height: 90px; }
        .nc-crop.busy { position: relative; } .nc-crop.busy::after { content: ''; position: absolute; inset: 0; background: rgba(255,255,255,.7) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='28' height='28' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='9' fill='none' stroke='%233567d6' stroke-width='2.5' stroke-dasharray='42 14'%3E%3CanimateTransform attributeName='transform' type='rotate' from='0 12 12' to='360 12 12' dur='.8s' repeatCount='indefinite'/%3E%3C/circle%3E%3C/svg%3E") center no-repeat; border-radius: 10px; }
        .sg-sec { border-bottom: 1px solid var(--rm-line); padding-bottom: 14px; margin-bottom: 14px; }
        .sg-h { font-weight: 600; font-size: .92rem; margin-bottom: 6px; color: #1f2937; }
        .sg-size { display: flex; align-items: center; gap: 10px; margin-top: 8px; font-size: .85rem; color: #4b5563; }
        .sg-size .form-range { flex: 1; } .sg-size span { width: 48px; text-align: right; font-variant-numeric: tabular-nums; }
        .sg-paper { background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px; overflow: hidden; height: 300px; }
        .sg-inner { transform: scale(.5); transform-origin: top left; width: 200%; display: flex; align-items: flex-end; justify-content: space-between; font-family: 'Times New Roman', serif; font-size: 12pt; line-height: 1.35; }
        .sg-inner img { display: block; margin-bottom: 1mm; } .sg-inner .des { font-weight: 700; }
        .nc-frame-wrap { position: relative; }
        .nc-loading { position: absolute; top: 18px; right: 18px; background: rgba(255,255,255,.92); border-radius: 20px; padding: 4px 12px; font-size: .8rem; color: #4b5563; box-shadow: 0 1px 4px rgba(0,0,0,.08); display: flex; gap: 6px; align-items: center; z-index: 2; }
        .nc-done { padding: 22px; text-align: center; }
        .nc-done .link { display: flex; gap: 8px; max-width: 620px; margin: 14px auto 0; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Write notice</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item"><a href="ams.php">Announcements</a></li><li class="breadcrumb-item active">Write notice</li></ol></nav>
        </div>

        <section class="section">
            <?php if (!$ready): ?><div class="alert alert-warning">Please run <code>migrations/notice_compose.sql</code> first.</div><?php endif; ?>
            <div id="ncDone" class="ui-card mb-3" hidden></div>

            <div class="nc-grid" id="ncMain">
                <div class="ui-card nc-card">
                    <h2>Notice</h2>
                    <div class="row g-2 mb-2">
                        <div class="col-md-4"><label class="form-label" for="ncCat">Category</label>
                            <select class="form-select" id="ncCat"><?php foreach ($CATEGORIES as $c): ?><option <?= $c === $pre['category'] ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-5"><label class="form-label" for="ncSub">Subject <span class="ui-sub">(for the notice list)</span></label><input class="form-control" id="ncSub" maxlength="200" value="<?= $h($pre['subject']) ?>" placeholder="e.g. Ration distribution – December 2026"></div>
                        <div class="col-md-3"><label class="form-label" for="ncDate">Date</label><input type="date" class="form-control" id="ncDate" value="<?= date('Y-m-d') ?>"></div>
                    </div>
                    <label class="form-label">Text of the notice</label>
                    <div class="nc-tools" role="toolbar" aria-label="Formatting">
                        <button type="button" data-cmd="bold" title="Bold"><i class="bi bi-type-bold"></i></button>
                        <button type="button" data-cmd="italic" title="Italic"><i class="bi bi-type-italic"></i></button>
                        <button type="button" data-cmd="underline" title="Underline"><i class="bi bi-type-underline"></i></button>
                        <span class="sep"></span>
                        <button type="button" data-cmd="insertUnorderedList" title="Bullet list"><i class="bi bi-list-ul"></i></button>
                        <button type="button" data-cmd="insertOrderedList" title="Numbered list"><i class="bi bi-list-ol"></i></button>
                        <span class="sep"></span>
                        <button type="button" data-cmd="justifyLeft" title="Align left"><i class="bi bi-text-left"></i></button>
                        <button type="button" data-cmd="justifyCenter" title="Centre"><i class="bi bi-text-center"></i></button>
                        <button type="button" data-cmd="justifyFull" title="Justify"><i class="bi bi-justify"></i></button>
                        <span class="sep"></span>
                        <button type="button" id="ncTable" title="Insert table"><i class="bi bi-table"></i></button>
                        <button type="button" data-cmd="removeFormat" title="Clear formatting"><i class="bi bi-eraser"></i></button>
                    </div>
                    <div class="nc-editor" id="ncBody" contenteditable="true" data-placeholder="Dear Parents/Guardians, …   (English or Hindi)"><?= nt_purify((string)$pre['body']) ?></div>
                    <div class="row g-2 mt-2">
                        <div class="col-12"><label class="form-label" for="ncCopy">Copy to <span class="ui-sub">(one per line)</span></label><textarea class="form-control" id="ncCopy" rows="2"><?= $h($pre['copy_to']) ?></textarea></div>
                        <div class="col-12"><label class="form-label">Signed by</label>
                            <div class="nc-sig" id="ncSig">
                                <?php if ($sig): ?><img src="<?= $h($sig['image']) ?>" alt="Your signature"><div><b><?= $h($sig['designation']) ?></b><div class="ui-sub"><?= $h($sig['display_name']) ?><?= $sig['place_line'] ? ' · ' . $h($sig['place_line']) : '' ?></div></div>
                                <?php else: ?><span class="none"><i class="bi bi-exclamation-circle"></i> Add your signature to publish</span><?php endif; ?>
                                <button type="button" class="btn btn-sm btn-light ms-auto" data-bs-toggle="modal" data-bs-target="#sigModal"><?= $sig ? 'Change' : 'Add signature' ?></button>
                            </div></div>
                    </div>
                    <div class="nc-bar">
                        <button type="button" class="btn btn-primary" id="ncPublish" <?= $ready ? '' : 'disabled' ?>><i class="bi bi-send"></i> Publish notice</button>
                        <a href="ams.php" class="btn btn-light">Cancel</a>
                        <span class="ui-sub ms-auto" id="ncSaved"></span>
                    </div>
                </div>

                <div class="nc-prev">
                    <div class="d-flex align-items-center mb-2"><b>Preview</b><span class="ui-sub ms-2">exactly as it will be printed</span>
                        <button type="button" class="btn btn-sm btn-light ms-auto" id="ncBig"><i class="bi bi-arrows-fullscreen"></i> Full size</button></div>
                    <div class="nc-frame-wrap"><div class="nc-loading" id="ncLoad"><span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span> Loading preview…</div>
                        <div class="frame" id="ncFrame"><div class="scaler" id="ncScaler"></div></div></div>
                </div>
            </div>
        </section>
    </main>

    <!-- full-size preview / confirm -->
    <div class="modal fade" id="prevModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="prevTitle">Preview</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body" style="background:#eef1f5"><div id="prevBody"></div></div>
            <div class="modal-footer" id="prevFoot">
                <span class="ui-sub me-auto">On publishing it gets its reference number and QR code, and is listed on the Announcement portal. It can't be changed afterwards.</span>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep editing</button>
                <button type="button" class="btn btn-primary" id="ncGo"><i class="bi bi-send"></i> Publish now</button>
            </div>
        </div></div>
    </div>

    <!-- signature, own seal and (Admin) organisation seal – saved together with one button -->
    <?php $sz = fn($row, $k, $kind) => nt_size($row[$k] ?? null, $kind); $showText = !$sig || !isset($sig['show_text']) || $sig['show_text'] === 't'; ?>
    <div class="modal fade" id="sigModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Signature and seal</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div class="row g-4">
                    <div class="col-lg-7">
                        <div class="sg-sec">
                            <div class="sg-h">Signature <span class="text-danger">*</span></div>
                            <div class="nc-crop sm" id="sigPrev"><?= $sig ? '<img src="' . $h($sig['image']) . '" alt="">' : '<span class="ui-sub">No signature yet</span>' ?></div>
                            <div class="d-flex gap-2 align-items-center mt-2">
                                <label class="btn btn-sm btn-light mb-0"><i class="bi bi-upload"></i> <?= $sig ? 'Change' : 'Choose' ?> image<input type="file" id="sigFile" accept="image/png,image/jpeg,image/webp" hidden></label>
                                <span class="ui-sub">Sign on white paper; the white is removed.</span>
                            </div>
                            <div class="sg-size"><label for="sigH">Size</label><input type="range" class="form-range" id="sigH" min="10" max="35" step="1" value="<?= $sz($sig, 'sig_height', 'sig') ?>"><span id="sigHv"></span></div>
                        </div>
                        <div class="sg-sec">
                            <div class="sg-h">Seal below signature <span class="ui-sub fw-normal">(optional – e.g. Centre In-Charge or Director stamp)</span></div>
                            <div class="nc-crop sm" id="ownPrev"><?= !empty($sig['seal_image']) ? '<img src="' . $h($sig['seal_image']) . '" alt="">' : '<span class="ui-sub">No seal</span>' ?></div>
                            <div class="d-flex gap-2 align-items-center mt-2">
                                <label class="btn btn-sm btn-light mb-0"><i class="bi bi-upload"></i> Choose image<input type="file" id="ownFile" accept="image/png,image/jpeg,image/webp" hidden></label>
                                <button type="button" class="btn btn-sm btn-light text-danger" id="ownDel" <?= empty($sig['seal_image']) ? 'hidden' : '' ?>>Remove</button>
                            </div>
                            <div class="sg-size"><label for="ownH">Size</label><input type="range" class="form-range" id="ownH" min="12" max="40" step="1" value="<?= $sz($sig, 'seal_height', 'own_seal') ?>"><span id="ownHv"></span></div>
                            <div class="form-check mt-1" id="txtWrap"><input class="form-check-input" type="checkbox" id="sigText" <?= $showText ? 'checked' : '' ?>><label class="form-check-label small" for="sigText">Also print designation, name and place as text (untick if the seal already shows them)</label></div>
                        </div>
                        <div class="row g-2">
                            <div class="col-6"><label class="form-label" for="sigDes">Designation *</label><input class="form-control" id="sigDes" maxlength="80" value="<?= $h($sig['designation'] ?? ($meRow['position'] ?? '')) ?>" placeholder="e.g. Centre In-Charge"></div>
                            <div class="col-6"><label class="form-label" for="sigName">Name *</label><input class="form-control" id="sigName" maxlength="80" value="<?= $h($sig['display_name'] ?? ($meRow['fullname'] ?? '')) ?>"></div>
                            <div class="col-12"><label class="form-label" for="sigPlace">Place line</label><input class="form-control" id="sigPlace" maxlength="80" value="<?= $h($sig['place_line'] ?? '') ?>" placeholder="e.g. Gomti Nagar, Lucknow"></div>
                        </div>
                        <?php if ($isAdmin): ?>
                            <div class="sg-sec mt-3">
                                <div class="sg-h">Organisation seal <span class="ui-sub fw-normal">(Admin – printed on every notice, to the right)</span></div>
                                <div class="nc-crop sm" id="orgPrev"><?= $seal ? '<img src="' . $h($seal['image']) . '" alt="">' : '<span class="ui-sub">No seal</span>' ?></div>
                                <div class="d-flex gap-2 align-items-center mt-2">
                                    <label class="btn btn-sm btn-light mb-0"><i class="bi bi-upload"></i> Choose image<input type="file" id="orgFile" accept="image/png,image/jpeg,image/webp" hidden></label>
                                    <button type="button" class="btn btn-sm btn-light text-danger" id="orgDel" <?= $seal ? '' : 'hidden' ?>>Remove</button>
                                </div>
                                <div class="sg-size"><label for="orgH">Size</label><input type="range" class="form-range" id="orgH" min="15" max="45" step="1" value="<?= $sz($seal, 'sig_height', 'seal') ?>"><span id="orgHv"></span></div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="col-lg-5">
                        <div class="sg-h">How it prints</div>
                        <div class="sg-paper"><div class="sg-inner" id="sgLive"></div></div>
                        <div class="ui-sub mt-1">Shown at about half size. Sizes are the height on the A4 page.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <span class="text-danger small me-auto" id="sigErr" role="alert"></span>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="sigSave">Save</button>
            </div>
        </div></div>
    </div>

    <div class="toast-container position-fixed top-0 start-50 translate-middle-x p-3" style="z-index:1090"><div class="toast align-items-center border-0" id="ncToast" role="status" aria-live="polite"><div class="d-flex"><div class="toast-body" id="ncToastMsg"></div><button type="button" class="btn-close me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div></div></div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const ed = $('ncBody');
            try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) {}
            if (!ed.innerHTML.trim()) ed.innerHTML = '';
            ed.addEventListener('focus', () => { if (!ed.textContent.trim() && !ed.querySelector('table')) { ed.innerHTML = '<p><br></p>'; const r = document.createRange(); r.setStart(ed.firstChild, 0); r.collapse(true); const sel = getSelection(); sel.removeAllRanges(); sel.addRange(r); } });
            const DRAFT = 'rssi-notice-draft' + <?= json_encode($preKey !== '' ? '-' . $preKey : '') ?>;
            const api = body => fetch('notice_compose.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Notice': '1' }, body: JSON.stringify(body) })
                .then(r => r.json().catch(() => ({ ok: false, message: r.status === 413 ? 'The image is too large for the server. Please use a smaller photo.' : 'Unexpected answer from the server (' + r.status + '). Please try again.' })))
                .catch(() => ({ ok: false, message: 'Could not reach the server. Please check the internet connection and try again.' }));
            const busy = (btn, on, label) => { if (on) { btn.dataset.html = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + label; } else { btn.disabled = false; if (btn.dataset.html) btn.innerHTML = btn.dataset.html; } };
            const toast = (msg, bad) => { const t = $('ncToast'); t.className = 'toast align-items-center border-0 text-white ' + (bad ? 'bg-danger' : 'bg-success'); $('ncToastMsg').textContent = msg; bootstrap.Toast.getOrCreateInstance(t, { delay: bad ? 8000 : 3000 }).show(); };
            const PREFILL = <?= json_encode($preKey !== '' && !empty($_SESSION['nt_prefill'][$preKey]) ? $preKey : '') ?>;
            const data = () => ({ category: $('ncCat').value, subject: $('ncSub').value.trim(), date: $('ncDate').value, body: ed.innerHTML, copy_to: $('ncCopy').value, prefill: PREFILL });

            // keep a draft in this browser so a closed tab doesn't lose the text
            try {
                const d = JSON.parse(localStorage.getItem(DRAFT) || 'null');
                if (d && !<?= json_encode($preKey !== '') ?> && d.body && !ed.textContent.trim()) {
                    ed.innerHTML = d.body; $('ncSub').value = d.subject || ''; $('ncCopy').value = d.copy_to || $('ncCopy').value; $('ncCat').value = d.category || $('ncCat').value;
                    $('ncSaved').textContent = 'Draft restored';
                }
            } catch (e) {}
            const saveDraft = () => { try { localStorage.setItem(DRAFT, JSON.stringify(data())); $('ncSaved').textContent = 'Draft saved in this browser'; } catch (e) {} };

            // toolbar
            document.querySelectorAll('.nc-tools [data-cmd]').forEach(b => b.addEventListener('mousedown', e => { e.preventDefault(); document.execCommand(b.dataset.cmd, false, null); ed.focus(); changed(); }));
            $('ncTable').addEventListener('mousedown', e => {
                e.preventDefault();
                const spec = prompt('Table size – columns × rows (e.g. 5x8). The first row is the heading.', '5x6');
                const m = spec && spec.match(/(\d+)\s*[x×*]\s*(\d+)/i); if (!m) return;
                const c = Math.min(+m[1], 10), r = Math.min(+m[2], 60);
                let t = '<table><thead><tr>' + Array(c).fill('<th>Heading</th>').join('') + '</tr></thead><tbody>';
                for (let i = 0; i < r; i++) t += '<tr>' + Array(c).fill('<td>&nbsp;</td>').join('') + '</tr>';
                document.execCommand('insertHTML', false, t + '</tbody></table><p><br></p>');
                changed();
            });
            ed.addEventListener('paste', e => {   // paste as clean text (Word / WhatsApp formatting is not kept)
                const html = (e.clipboardData || window.clipboardData).getData('text/html');
                if (html && /<table/i.test(html)) return;   // tables from Excel/Word: let the server clean them
                e.preventDefault();
                const t = (e.clipboardData || window.clipboardData).getData('text/plain');
                document.execCommand('insertHTML', false, t.split(/\r?\n/).map(l => esc(l) || '<br>').map(l => '<p>' + l + '</p>').join(''));
            });

            // live preview from the server (same drawing as the published notice)
            let tmr = null, seq = 0;
            const fit = () => { const f = $('ncFrame'), p = $('ncScaler').firstElementChild; if (!p) return; const s = (f.clientWidth - 24) / p.offsetWidth; $('ncScaler').style.transform = 'scale(' + s + ')'; f.style.height = (p.offsetHeight * s + 24) + 'px'; };
            const preview = () => {
                const my = ++seq;
                $('ncLoad').hidden = false; $('ncLoad').lastChild.textContent = $('ncScaler').innerHTML ? ' Updating…' : ' Loading preview…';
                api(Object.assign({ action: 'preview' }, data())).then(d => {
                    if (my !== seq) return;
                    $('ncLoad').hidden = true;
                    if (!d.ok) { toast(d.message || 'Preview could not be loaded.', true); return; }
                    $('ncScaler').innerHTML = d.html; requestAnimationFrame(fit);
                });
            };
            const changed = () => { clearTimeout(tmr); tmr = setTimeout(() => { preview(); saveDraft(); }, 600); };
            [ed, $('ncSub'), $('ncCopy'), $('ncDate'), $('ncCat')].forEach(el => el.addEventListener('input', changed));
            window.addEventListener('resize', fit);
            preview();

            const modal = id => bootstrap.Modal.getOrCreateInstance($(id));
            $('ncBig').addEventListener('click', () => { $('prevTitle').textContent = 'Preview'; $('prevFoot').hidden = true; $('prevBody').innerHTML = $('ncScaler').innerHTML; modal('prevModal').show(); });
            $('ncPublish').addEventListener('click', () => {
                const d = data();
                if (!d.subject) { alert('Please give the subject.'); $('ncSub').focus(); return; }
                if (!ed.textContent.trim()) { alert('Please write the notice.'); ed.focus(); return; }
                $('prevTitle').textContent = 'Check and publish'; $('prevFoot').hidden = false; $('prevBody').innerHTML = $('ncScaler').innerHTML; modal('prevModal').show();
            });
            $('ncGo').addEventListener('click', () => {
                busy($('ncGo'), true, 'Publishing…');
                api(Object.assign({ action: 'publish' }, data())).then(d => {
                    busy($('ncGo'), false);
                    if (!d.ok) { toast(d.message, true); return; }
                    modal('prevModal').hide();
                    try { localStorage.removeItem(DRAFT); } catch (e) {}
                    $('ncMain').hidden = true;
                    $('ncDone').hidden = false;
                    $('ncDone').innerHTML = `<div class="nc-done"><div style="font-size:2rem;color:#18794e"><i class="bi bi-check-circle"></i></div><h2 class="h5 mt-1">Notice published</h2>
                        <div class="ui-sub">Ref. <b>${esc(d.ref)}</b> · notice #${d.id} · listed on the Announcement portal</div>
                        <div class="link"><input class="form-control" id="ncUrl" readonly value="${esc(d.url)}"><button class="btn btn-light" id="ncCopyUrl"><i class="bi bi-copy"></i> Copy link</button></div>
                        <div class="mt-3 d-flex gap-2 justify-content-center"><a class="btn btn-primary" href="${esc(d.url)}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open notice</a>
                        <a class="btn btn-light" href="ams.php">Back to notices</a><a class="btn btn-light" href="notice_compose.php">Write another</a></div></div>`;
                    $('ncCopyUrl').addEventListener('click', function() { navigator.clipboard?.writeText(d.url); this.innerHTML = '<i class="bi bi-check2"></i> Copied'; });
                });
            });

            // signature / seal: white background made transparent, trimmed and made small in the browser
            function prepare(file, maxW, maxH, clearWhite) {
                return new Promise((ok, bad) => {
                    if (!file || !/^image\//.test(file.type)) return bad('Please choose an image.');
                    const img = new Image();
                    img.onload = () => {
                        const c = document.createElement('canvas'), x = c.getContext('2d');
                        c.width = img.naturalWidth; c.height = img.naturalHeight; x.drawImage(img, 0, 0);
                        const d = x.getImageData(0, 0, c.width, c.height), p = d.data;
                        let minX = c.width, minY = c.height, maxX = 0, maxY = 0;
                        for (let i = 0; i < p.length; i += 4) {
                            const lum = 0.299 * p[i] + 0.587 * p[i + 1] + 0.114 * p[i + 2];
                            if (clearWhite) { if (lum > 200) p[i + 3] = 0; else if (lum > 150) p[i + 3] = Math.round(p[i + 3] * (200 - lum) / 50); }
                            if (p[i + 3] > 20) { const k = i / 4, px = k % c.width, py = (k / c.width) | 0; if (px < minX) minX = px; if (px > maxX) maxX = px; if (py < minY) minY = py; if (py > maxY) maxY = py; }
                        }
                        x.putImageData(d, 0, 0);
                        if (maxX <= minX || maxY <= minY) return bad('Nothing was found in the image – try a clearer photo.');
                        const w = maxX - minX + 1, h = maxY - minY + 1, s = Math.min(1, maxW / w, maxH / h);
                        const o = document.createElement('canvas'); o.width = Math.round(w * s); o.height = Math.round(h * s);
                        o.getContext('2d').drawImage(c, minX, minY, w, h, 0, 0, o.width, o.height);
                        ok(o.toDataURL('image/png'));
                    };
                    img.onerror = () => bad('Could not read this image.');
                    img.src = URL.createObjectURL(file);
                });
            }
            // signature modal: everything is kept in the page and saved with one request
            const st = {
                image: <?= json_encode($sig['image'] ?? '') ?>, own: <?= json_encode($sig['seal_image'] ?? '') ?>,
                org: <?= json_encode($seal['image'] ?? '') ?>, orgChanged: false
            };
            const mm = id => +($(id) ? $(id).value : 0);
            const thumb = (box, url, none) => { $(box).innerHTML = url ? '<img src="' + url + '" alt="">' : '<span class="ui-sub">' + none + '</span>'; };
            function live() {
                ['sigH', 'ownH', 'orgH'].forEach(k => { if ($(k)) $(k + 'v').textContent = $(k).value + ' mm'; });
                $('txtWrap').hidden = !st.own;
                const txt = !st.own || $('sigText').checked;
                const sh = mm('sigH'), oh = mm('ownH'), gh = mm('orgH') || <?= json_encode(nt_size($seal['sig_height'] ?? null, 'seal')) ?>;
                $('sgLive').innerHTML = '<div>' +
                    (st.image ? `<img src="${st.image}" style="max-height:${sh}mm;max-width:${(sh * 3.2).toFixed(1)}mm" alt="">` : '<div style="height:16mm"></div>') +
                    (st.own ? `<img src="${st.own}" style="max-height:${oh}mm;max-width:${(oh * 2.6).toFixed(1)}mm" alt="">` : '') +
                    (txt ? `<div class="des">${esc($('sigDes').value)}</div><div>${esc($('sigName').value)}</div><div><?= $h(NT_ORG) ?></div><div>${esc($('sigPlace').value)}</div>` : '') +
                    '</div>' + (st.org ? `<img src="${st.org}" style="max-height:${gh}mm;max-width:${gh}mm;margin-right:18mm;opacity:.92" alt="">` : '');
            }
            function pick(input, box, maxW, maxH, done) {
                $(input).addEventListener('change', e => {
                    const f = e.target.files[0]; if (!f) return;
                    $('sigErr').textContent = ''; $(box).classList.add('busy'); $('sigSave').disabled = true;
                    prepare(f, maxW, maxH, true).then(u => { done(u); thumb(box, u); live(); })
                        .catch(m => { $('sigErr').textContent = m; })
                        .finally(() => { $(box).classList.remove('busy'); $('sigSave').disabled = false; e.target.value = ''; });
                });
            }
            pick('sigFile', 'sigPrev', 700, 260, u => st.image = u);
            pick('ownFile', 'ownPrev', 500, 500, u => { st.own = u; $('ownDel').hidden = false; });
            $('ownDel').addEventListener('click', () => { st.own = ''; thumb('ownPrev', '', 'No seal'); $('ownDel').hidden = true; live(); });
            if ($('orgFile')) {
                pick('orgFile', 'orgPrev', 500, 500, u => { st.org = u; st.orgChanged = true; $('orgDel').hidden = false; });
                $('orgDel').addEventListener('click', () => { st.org = ''; st.orgChanged = true; thumb('orgPrev', '', 'No seal'); $('orgDel').hidden = true; live(); });
                $('orgH').addEventListener('input', () => st.orgChanged = true);
            }
            ['sigH', 'ownH', 'orgH', 'sigText', 'sigDes', 'sigName', 'sigPlace'].forEach(k => $(k) && $(k).addEventListener('input', live));
            $('sigModal').addEventListener('shown.bs.modal', live);
            live();

            $('sigSave').addEventListener('click', () => {
                $('sigErr').textContent = '';
                if (!st.image) { $('sigErr').textContent = 'Please choose your signature image.'; return; }
                if (!$('sigDes').value.trim() || !$('sigName').value.trim()) { $('sigErr').textContent = 'Please give your name and designation.'; return; }
                const body = { action: 'sign_save', image: st.image, sig_h: mm('sigH'), own_seal: st.own, own_seal_h: mm('ownH'), show_text: $('sigText').checked ? 1 : 0,
                    name: $('sigName').value, designation: $('sigDes').value, place: $('sigPlace').value };
                if (st.orgChanged) body.org = { image: st.org, h: mm('orgH') };
                busy($('sigSave'), true, 'Saving…');
                api(body).then(d => {
                    busy($('sigSave'), false);
                    if (!d.ok) { $('sigErr').textContent = d.message; return; }
                    st.orgChanged = false;
                    $('ncSig').innerHTML = `<img src="${st.image}" alt="Your signature"><div><b>${esc($('sigDes').value)}</b><div class="ui-sub">${esc($('sigName').value)}${$('sigPlace').value ? ' · ' + esc($('sigPlace').value) : ''}${st.own ? ' · with seal' : ''}</div></div>
                        <button type="button" class="btn btn-sm btn-light ms-auto" data-bs-toggle="modal" data-bs-target="#sigModal">Change</button>`;
                    modal('sigModal').hide();
                    toast('Signature and seal saved.');
                    preview();
                });
            });
        })();
    </script>
</body>

</html>
