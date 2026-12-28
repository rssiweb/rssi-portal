<?php
/*
 * Asset management – the starting point: what needs attention, the assets with me, and links to every asset page.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include(__DIR__ . "/../image_functions.php");
require_once __DIR__ . "/../../util/asset_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = 'as_h';
$isAdmin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;
$lastOk = "(SELECT MAX(verification_date) FROM gps_verifications v WHERE v.asset_id = g.itemid AND (v.verification_status IN ('verified', 'file_uploaded') OR v.admin_review_status = 'approved'))";

$mine = pg_fetch_all(pg_query_params($con, "SELECT g.itemid, g.itemname, g.asset_category, g.asset_photo, ol.name AS loc, $lastOk AS last_ok
                                           FROM gps g LEFT JOIN office_locations ol ON ol.id = g.location
                                           WHERE g.taggedto = $1 AND g.asset_status = 'Active' ORDER BY g.itemname", [$me])) ?: [];
$mineDue = count(array_filter($mine, fn($a) => as_due($a['last_ok'])[0] !== 'ok'));
$org = $isAdmin ? (pg_fetch_assoc(pg_query($con, "SELECT COUNT(*) FILTER (WHERE g.asset_status = 'Active') AS active,
        COALESCE(SUM(CASE WHEN TRIM(g.unit_cost::text) ~ '^[0-9]+(\.[0-9]+)?$' THEN TRIM(g.unit_cost::text)::numeric ELSE 0 END
            * CASE WHEN TRIM(g.quantity::text) ~ '^[0-9]+$' THEN TRIM(g.quantity::text)::numeric ELSE 1 END) FILTER (WHERE g.asset_status = 'Active'), 0) AS value,
        COUNT(*) FILTER (WHERE g.asset_status = 'Active' AND ($lastOk IS NULL OR $lastOk < NOW() - INTERVAL '" . AS_VERIFY_DAYS . " days')) AS due,
        COUNT(*) FILTER (WHERE g.asset_status = 'Active' AND (g.taggedto IS NULL OR g.taggedto = '')) AS untagged
    FROM gps g")) ?: []) : [];
$pending = $isAdmin ? (int)pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM gps_verifications WHERE admin_review_status = 'pending'"), 0, 0) : 0;
$recent = pg_fetch_all(pg_query_params($con, "SELECT v.asset_id, v.verification_status, v.admin_review_status, v.reviewed_by, v.verification_date, g.itemname, m.fullname AS vname
                                             FROM gps_verifications v JOIN gps g ON g.itemid = v.asset_id LEFT JOIN rssimyaccount_members m ON m.associatenumber = v.verified_by
                                             WHERE $1 OR v.verified_by = $2 OR g.taggedto = $2 ORDER BY v.verification_date DESC LIMIT 8", [$isAdmin ? 't' : 'f', $me])) ?: [];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .am-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .am-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 12px; margin-bottom: 14px; }
        .am-tile { display: flex; gap: 12px; align-items: flex-start; padding: 16px; text-decoration: none; color: inherit; transition: border-color .15s, box-shadow .15s; }
        .am-tile:hover { border-color: #c9d8f6; box-shadow: 0 6px 18px rgba(53, 103, 214, .08); color: inherit; }
        .am-tile .ic { width: 42px; height: 42px; border-radius: 12px; background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-size: 1.25rem; flex: none; }
        .am-tile b { display: block; color: var(--rm-ink, #1f2937); }
        .am-tile span { font-size: .8rem; color: var(--rm-sub); }
        .am-tile .badge { background: #fff4d6 !important; color: #9a6b00 !important; font-weight: 600; margin-left: 4px; }
        .am-grid { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 14px; }
        @media (max-width: 991px) { .am-grid { grid-template-columns: 1fr; } }
        .am-h { display: flex; justify-content: space-between; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
        .am-h b { font-size: .92rem; }
        .am-row { display: flex; gap: 10px; align-items: center; padding: 10px 16px; border-bottom: 1px solid var(--rm-line); }
        .am-row:last-child { border-bottom: 0; }
        .am-ph { width: 38px; height: 38px; border-radius: 9px; background: var(--rm-soft, #f6f8fb); border: 1px solid var(--rm-line); flex: none; display: flex; align-items: center; justify-content: center; color: #9ca3af; overflow: hidden; }
        .am-ph img { width: 100%; height: 100%; object-fit: cover; }
        .am-sub { font-size: .76rem; color: var(--rm-sub); }
        .am-mono { font-family: ui-monospace, Menlo, monospace; font-size: .76rem; }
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
            <div class="rm-stats mb-3">
                <?php if ($isAdmin): ?>
                    <div class="rm-stat hl"><i class="bi bi-box-seam"></i><div class="k">Active assets</div><div class="v"><?= (int)($org['active'] ?? 0) ?></div><div class="n"><?= as_money($org['value'] ?? 0) ?> purchase value</div></div>
                    <a class="rm-stat text-decoration-none" href="gps.php?check=due"><i class="bi bi-calendar2-check"></i><div class="k">Check due</div><div class="v" style="<?= !empty($org['due']) ? 'color:#b45309' : '' ?>"><?= (int)($org['due'] ?? 0) ?></div><div class="n">not checked in 6 months</div></a>
                    <a class="rm-stat text-decoration-none" href="asset_verification_report.php?search_type=pending"><i class="bi bi-hourglass-split"></i><div class="k">Waiting for review</div><div class="v" style="<?= $pending ? 'color:#b42318' : '' ?>"><?= $pending ?></div><div class="n">issues and change requests</div></a>
                    <a class="rm-stat text-decoration-none" href="gps.php?check=untagged"><i class="bi bi-person-x"></i><div class="k">Not tagged</div><div class="v"><?= (int)($org['untagged'] ?? 0) ?></div><div class="n">active assets without a person</div></a>
                <?php else: ?>
                    <div class="rm-stat hl"><i class="bi bi-box-seam"></i><div class="k">Assets with you</div><div class="v"><?= count($mine) ?></div><div class="n">active</div></div>
                    <a class="rm-stat text-decoration-none" href="scan-asset.php"><i class="bi bi-calendar2-check"></i><div class="k">To check</div><div class="v" style="<?= $mineDue ? 'color:#b45309' : '' ?>"><?= $mineDue ?></div><div class="n">not checked in 6 months</div></a>
                <?php endif; ?>
            </div>

            <div class="am-tiles">
                <a class="am-card am-tile" href="scan-asset.php"><span class="ic"><i class="bi bi-qr-code-scan"></i></span><div><b>Check an asset</b><span>Type its name or scan the QR, then confirm it or report an issue</span></div></a>
                <a class="am-card am-tile" href="gps.php"><span class="ic"><i class="bi bi-box-seam"></i></span><div><b><?= $isAdmin ? 'Asset register' : 'My assets' ?></b><span><?= $isAdmin ? 'Add, tag, edit and export every asset' : 'Everything tagged to you, with photos and bills' ?></span></div></a>
                <a class="am-card am-tile" href="asset_verification_report.php"><span class="ic"><i class="bi bi-clipboard-check"></i></span><div><b>Checks report</b><span>Who checked what, issues and review status</span></div></a>
                <?php if ($isAdmin): ?>
                    <a class="am-card am-tile" href="admin_change_requests.php"><span class="ic"><i class="bi bi-check2-square"></i></span><div><b>Review requests<?= $pending ? '<span class="badge">' . $pending . '</span>' : '' ?></b><span>Approve quantity changes and issue reports</span></div></a>
                <?php endif; ?>
                <a class="am-card am-tile" href="gps_history.php"><span class="ic"><i class="bi bi-clock-history"></i></span><div><b>Asset history</b><span>Every change, check and link for one asset</span></div></a>
            </div>

            <div class="am-grid">
                <div class="am-card">
                    <div class="am-h"><b>Assets with you</b><a class="am-sub" href="gps.php">See all →</a></div>
                    <?php if (!$mine): ?>
                        <div class="rm-empty py-4"><i class="bi bi-box"></i>No assets are tagged to you.</div>
                    <?php else: foreach (array_slice($mine, 0, 8) as $a): [$dk, $dt, $tone] = as_due($a['last_ok']); $th = as_thumb($a['asset_photo']); ?>
                        <div class="am-row">
                            <span class="am-ph"><?php if ($th): ?><img src="<?= $h($th) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><i class="bi bi-box"></i><?php endif; ?></span>
                            <div class="flex-grow-1"><div class="fw-semibold"><?= $h($a['itemname']) ?></div><div class="am-sub"><span class="am-mono"><?= $h($a['itemid']) ?></span><?= $a['loc'] ? ' · ' . $h($a['loc']) : '' ?></div></div>
                            <span class="rm-pill <?= $tone ?>"><?= $h($dt) ?></span>
                            <a class="btn btn-light btn-sm" href="scan-asset.php?asset_id=<?= rawurlencode($a['itemid']) ?>">Check</a>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
                <div class="am-card">
                    <div class="am-h"><b>Recent checks</b><a class="am-sub" href="asset_verification_report.php">Report →</a></div>
                    <?php if (!$recent): ?>
                        <div class="rm-empty py-4"><i class="bi bi-clipboard"></i>No checks yet.</div>
                    <?php else: foreach ($recent as $r): [$l, $tone] = as_ver_label($r['verification_status']); ?>
                        <div class="am-row">
                            <div class="flex-grow-1"><div class="fw-semibold"><?= $h(mb_strimwidth((string)$r['itemname'], 0, 40, '…')) ?></div><div class="am-sub"><?= $h(as_date($r['verification_date'])) ?> · <?= $h($r['vname'] ?: '') ?></div></div>
                            <span class="rm-pill <?= $tone ?>"><?= $h($l) ?></span>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </section>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
