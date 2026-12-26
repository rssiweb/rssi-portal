<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

/*
 * RSSI Identity Card of the logged-in associate.
 * The card itself (front and back images, photo, name, ID, position, QR code and the vertical "rssi.in") is the
 * approved design: its markup, sizes, fonts and positions are kept exactly as before inside .idc-card.
 * Printing outputs only the two card faces.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$verifyUrl = 'https://login.rssi.in/rssi-member/verification.php?get_id=' . rawurlencode((string) $associatenumber);
$qrUrl = 'https://qrcode.tec-it.com/API/QRCode?data=' . $verifyUrl;
$hasPhoto = trim((string) ($photo ?? '')) !== '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Ubuntu&family=Ubuntu+Condensed&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Comfortaa:wght@300..700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        /* ---------- page */
        .idc-wrap { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 18px; align-items: start; max-width: 1100px; }
        @media (max-width: 991px) { .idc-wrap { grid-template-columns: 1fr; } }
        .idc-panel { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .idc-panel > .hd { padding: 12px 16px; border-bottom: 1px solid var(--rm-line); display: flex; align-items: center; gap: 10px; }
        .idc-panel > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .idc-panel > .bd { padding: 16px; }
        .idc-stage { display: flex; gap: 28px; justify-content: center; flex-wrap: wrap; padding: 26px 16px; background: #f6f8fb; border-radius: 0 0 var(--rm-radius) var(--rm-radius); }
        .idc-face { display: flex; flex-direction: column; align-items: center; gap: 8px; }
        .idc-face > span { font-size: .74rem; text-transform: uppercase; letter-spacing: .06em; color: var(--rm-sub); font-weight: 600; }
        .idc-shadow { box-shadow: 0 6px 22px rgba(15, 23, 42, .12); border-radius: 6px; overflow: hidden; line-height: 0; }
        .idc-dl { display: grid; grid-template-columns: 96px 1fr; gap: 8px 12px; margin: 0 0 14px; font-size: .9rem; }
        .idc-dl dt { color: var(--rm-sub); font-weight: 500; }
        .idc-dl dd { margin: 0; font-weight: 600; word-break: break-word; }
        .idc-tips { font-size: .82rem; color: var(--rm-sub); padding-left: 1.1rem; margin: 0; line-height: 1.55; }
        .idc-tips li { margin-bottom: 4px; }

        /* ---------- the card: approved design, kept exactly as before (do not change sizes or positions) */
        .idc-card { font-family: "Roboto"; font-size: 13px; color: #444; line-height: 1.42857143; }
        .idc-card p { margin: 0 0 10px; }
        .idc-card .containerdiv { border: 0; position: relative; width: 246px; display: inline-block; }
        .idc-card .containerdiv > img:first-child { display: block; width: 100%; }
        .idc-card .first-txt { position: absolute; top: 49%; width: 235px !important; text-align: center; font-family: "Ubuntu"; font-style: normal; font-size: 14.5px; font-weight: bold; color: black; }
        .idc-card .second-txt { position: absolute; top: 56%; width: 235px !important; text-align: center; font-family: "Ubuntu"; font-size: 13px; font-weight: bold; color: black; z-index: 2; }
        .idc-card .third-txt { position: absolute; top: 61%; width: 235px !important; text-align: center; font-family: "Ubuntu"; font-size: 13px; font-weight: bold; color: black; z-index: 2; }
        .idc-card .cornerimage { border: 0; position: absolute; top: 6%; right: 28%; }
        .idc-card .qrimage { border: 0; position: absolute; top: 69%; right: 30%; z-index: 1; }
        .idc-card .vertical-text { writing-mode: vertical-rl; transform: rotate(180deg); position: absolute; top: 10%; left: 3%; width: 235px !important; text-align: center; font-family: Comfortaa; font-size: 30px; font-weight: bold; color: black; z-index: 2; }

        /* ---------- print: only the two card faces, actual size, side by side */
        @media print {
            @page { margin: 12mm; }
            body * { visibility: hidden !important; }
            #idcPrint, #idcPrint * { visibility: visible !important; }
            #idcPrint { position: absolute; left: 0; top: 0; display: flex !important; gap: 10mm; padding: 0 !important; background: none !important; }
            #idcPrint .idc-face > span { display: none !important; }
            #idcPrint .idc-shadow { box-shadow: none; border-radius: 0; }
            body { background: #fff !important; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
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
            <?php if (!$hasPhoto): ?>
                <div class="alert alert-warning" style="max-width:1100px"><i class="bi bi-exclamation-triangle"></i> Your profile has no photo, so the card has an empty photo space. Add a photo in your <a href="hrms.php">profile</a> before printing.</div>
            <?php endif; ?>

            <div class="idc-wrap">
                <div class="idc-panel">
                    <div class="hd"><h2>Your identity card</h2><span class="text-muted small">Front and back</span></div>
                    <div class="idc-stage" id="idcPrint">
                        <div class="idc-face">
                            <span>Front</span>
                            <div class="idc-shadow idc-card">
                                <div class="containerdiv">
                                    <img src="https://res.cloudinary.com/hs4stt5kg/image/upload/v1711773170/ID%20Card/id_card_front_v1.jpg" width="100%" alt="ID card front">
                                    <?php if ($hasPhoto): ?><img class="cornerimage" src="<?= $h($photo) ?>" width="110" alt="Photo"><?php endif; ?>
                                    <p class="first-txt"><?= $h($fullname) ?></p>
                                    <p class="second-txt"><?= $h($associatenumber) ?></p>
                                    <p class="third-txt"><?= $h($position) ?></p>
                                    <img class="qrimage" src="<?= $h($qrUrl) ?>" width="100" alt="QR code">
                                    <div class="vertical-text">rssi.in</div>
                                </div>
                            </div>
                        </div>
                        <div class="idc-face">
                            <span>Back</span>
                            <div class="idc-shadow idc-card">
                                <div class="containerdiv">
                                    <img src="https://res.cloudinary.com/hs4stt5kg/image/upload/v1713469925/ID%20Card/id_card_back.jpg" width="100%" alt="ID card back">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="idc-panel mb-3">
                        <div class="hd"><h2>On the card</h2></div>
                        <div class="bd">
                            <dl class="idc-dl">
                                <dt>Name</dt><dd><?= $h($fullname) ?></dd>
                                <dt>ID</dt><dd><?= $h($associatenumber) ?></dd>
                                <dt>Position</dt><dd><?= $h($position) ?></dd>
                                <dt>Photo</dt><dd><?= $hasPhoto ? '<span class="rm-pill ok">Added</span>' : '<span class="rm-pill wait">Missing</span>' ?></dd>
                            </dl>
                            <button type="button" class="btn btn-primary w-100 mb-2" onclick="window.print()"><i class="bi bi-printer"></i> Print or save as PDF</button>
                            <a class="btn btn-light w-100" href="<?= $h($verifyUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-patch-check"></i> Open verification page</a>
                        </div>
                    </div>
                    <div class="idc-panel">
                        <div class="hd"><h2>Good to know</h2></div>
                        <div class="bd">
                            <ul class="idc-tips">
                                <li>Printing gives just the front and back side by side. To keep a copy, choose <b>Save as PDF</b> as the printer.</li>
                                <li>Print at <b>100% / actual size</b>, then cut along the edges and fold or laminate back to back.</li>
                                <li>The QR code opens your verification page, so anyone can check the card is genuine.</li>
                                <li>Name, position or photo wrong? Update them in your <a href="hrms.php">profile</a>; the card follows your profile.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
