<?php
/*
 * Asset checks report: every check, change request and issue report, with the Admin review state.
 * Admin sees all; others see checks they made and checks on assets tagged to them.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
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

$asset_id = trim((string)($_GET['asset_id'] ?? ''));
$type = in_array($_GET['search_type'] ?? '', ['verified', 'pending', 'discrepancies', 'updates', 'rejected'], true) ? $_GET['search_type'] : 'all';
$date_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_from'] ?? '') ? $_GET['date_from'] : '';
$date_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date_to'] ?? '') ? $_GET['date_to'] : '';
$by = strtoupper(trim((string)($_GET['by'] ?? '')));

$base = [];
$p = [];
$add = function ($sql, ...$vals) use (&$base, &$p) { foreach ($vals as $v) { $p[] = $v; $i = strpos($sql, '?'); if ($i !== false) $sql = substr_replace($sql, '$' . count($p), $i, 1); } $base[] = $sql; };
if (!$isAdmin) $add("(v.verified_by = ? OR g.taggedto = ?)", $me, $me);
if ($asset_id !== '') $add("(v.asset_id ILIKE ? OR g.itemname ILIKE ? OR vu.fullname ILIKE ?)", "%$asset_id%", "%$asset_id%", "%$asset_id%");
if ($date_from) $add("v.verification_date >= ?::date", $date_from);
if ($date_to) $add("v.verification_date < ?::date + 1", $date_to);
if ($by !== '') $add("v.verified_by = ?", $by);
$typeSql = [
    'verified' => "v.verification_status IN ('verified', 'file_uploaded')",
    'pending' => "v.admin_review_status = 'pending'",
    'discrepancies' => "v.verification_status LIKE 'discrepancy_%'",
    'updates' => "v.verification_status = 'pending_update'",
    'rejected' => "v.admin_review_status = 'rejected'",
];
$from = "FROM gps_verifications v JOIN gps g ON g.itemid = v.asset_id
         LEFT JOIN rssimyaccount_members vu ON vu.associatenumber = v.verified_by
         LEFT JOIN rssimyaccount_members ru ON ru.associatenumber = v.reviewed_by
         LEFT JOIN rssimyaccount_members tu ON tu.associatenumber = g.taggedto";
$w = $base;
if ($type !== 'all') $w[] = $typeSql[$type];
$res = pg_query_params($con, "SELECT v.*, g.itemname, g.asset_status, g.taggedto, tu.fullname AS tname, vu.fullname AS vname, ru.fullname AS rname
                              $from" . ($w ? " WHERE " . implode(" AND ", $w) : "") . " ORDER BY v.verification_date DESC LIMIT 300", $p);
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

$sb = $base ? " WHERE " . implode(" AND ", $base) : "";
$stats = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) AS total,
        COUNT(*) FILTER (WHERE v.verification_status IN ('verified', 'file_uploaded')) AS verified,
        COUNT(*) FILTER (WHERE v.admin_review_status = 'pending') AS pending,
        COUNT(*) FILTER (WHERE v.admin_review_status = 'pending' AND v.verification_status LIKE 'discrepancy_%') AS pending_issues,
        COUNT(*) FILTER (WHERE v.admin_review_status = 'pending' AND v.verification_status = 'pending_update') AS pending_updates,
        COUNT(*) FILTER (WHERE v.verification_status LIKE 'discrepancy_%') AS issues,
        COUNT(*) FILTER (WHERE v.verification_status = 'pending_update') AS updates,
        COUNT(*) FILTER (WHERE v.admin_review_status = 'rejected') AS rejected,
        COUNT(DISTINCT v.verified_by) AS people
    $from $sb", $p)) ?: [];
// Coverage: active assets checked in the last 6 months
$cov = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) AS active,
        COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM gps_verifications v WHERE v.asset_id = g.itemid AND v.verification_date >= NOW() - INTERVAL '" . AS_VERIFY_DAYS . " days'
                                       AND (v.verification_status IN ('verified', 'file_uploaded') OR v.admin_review_status = 'approved'))) AS checked
    FROM gps g WHERE g.asset_status = 'Active'" . ($isAdmin ? "" : " AND g.taggedto = $1"), $isAdmin ? [] : [$me])) ?: ['active' => 0, 'checked' => 0];
$covPct = (int)$cov['active'] ? round(100 * (int)$cov['checked'] / (int)$cov['active']) : null;

$keep = fn(array $o) => 'asset_verification_report.php?' . http_build_query(array_filter(array_merge(['asset_id' => $asset_id, 'search_type' => $type === 'all' ? '' : $type, 'date_from' => $date_from, 'date_to' => $date_to, 'by' => $by], $o), fn($v) => $v !== '' && $v !== null));
$filtered = $asset_id !== '' || $date_from || $date_to || $by !== '';
$exact = $asset_id !== '' ? pg_fetch_assoc(pg_query_params($con, "SELECT g.itemid, g.itemname, g.asset_status, t.fullname AS tname, g.taggedto FROM gps g LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto WHERE UPPER(g.itemid) = UPPER($1)", [$asset_id])) : null;
if ($exact && !$isAdmin && $exact['taggedto'] !== $me) $exact = null;
?>
<!doctype html>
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
        .vr-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .vr-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .vr-bar { padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .vr-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .vr-filters .form-control { width: auto; }
        .vr-filters .q { min-width: 260px; flex: 1 1 260px; max-width: 420px; }
        .vr-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .vr-chip { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 12px; font-size: .8rem; color: #374151; text-decoration: none; background: #fff; }
        .vr-chip.on { background: var(--rm-brand-soft, #eef3fd); border-color: #c9d8f6; color: var(--rm-brand); font-weight: 600; }
        .vr-chip .n { color: var(--rm-sub); margin-left: 3px; }
        table.vr-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.vr-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.vr-t td { padding: 10px; border-bottom: 1px solid var(--rm-line); vertical-align: top; }
        .vr-name { font-weight: 600; color: var(--rm-ink, #1f2937); }
        .vr-sub { font-size: .76rem; color: var(--rm-sub); }
        .vr-mono { font-family: ui-monospace, Menlo, monospace; font-size: .76rem; }
        .vr-note { max-width: 320px; color: #374151; }
        .vr-ic { border: 1px solid var(--rm-line); background: #fff; border-radius: 8px; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; color: #4b5563; }
        .vr-ic:hover { color: var(--rm-brand); background: var(--rm-soft, #f6f8fb); }
        .vr-cov { height: 6px; background: #f1f3f7; border-radius: 4px; overflow: hidden; margin-top: 6px; }
        .vr-cov i { display: block; height: 100%; background: #2e9b5f; }
        .vr-asset { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); background: #fafcff; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="vr-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="gps.php" class="btn btn-light btn-sm"><i class="bi bi-box-seam"></i> Asset register</a>
                <?php if ($isAdmin && (int)($stats['pending'] ?? 0)): ?><a href="admin_change_requests.php" class="btn btn-warning btn-sm"><i class="bi bi-check2-square"></i> Review <?= (int)$stats['pending'] ?> waiting</a><?php endif; ?>
                <a href="scan-asset.php" class="btn btn-primary btn-sm"><i class="bi bi-qr-code-scan"></i> Check an asset</a>
            </div>
        </div>

        <section class="section">
            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-shield-check"></i>
                    <div class="k">Checked in the last 6 months</div>
                    <div class="v"><?= $covPct === null ? '–' : $covPct . '%' ?></div>
                    <div class="n"><?= (int)$cov['checked'] ?> of <?= (int)$cov['active'] ?> active assets<?= $isAdmin ? '' : ' with you' ?></div>
                    <?php if ($covPct !== null): ?><div class="vr-cov"><i style="width:<?= $covPct ?>%"></i></div><?php endif; ?>
                </div>
                <div class="rm-stat"><i class="bi bi-clipboard-check"></i>
                    <div class="k">Checks<?= $filtered ? ' (filtered)' : '' ?></div>
                    <div class="v"><?= (int)($stats['total'] ?? 0) ?></div>
                    <div class="n"><?= (int)($stats['verified'] ?? 0) ?> all correct · by <?= (int)($stats['people'] ?? 0) ?> people</div>
                </div>
                <a class="rm-stat text-decoration-none" href="<?= $h($keep(['search_type' => 'pending'])) ?>"><i class="bi bi-hourglass-split"></i>
                    <div class="k">Waiting for review</div>
                    <div class="v" style="<?= !empty($stats['pending']) ? 'color:#b45309' : '' ?>"><?= (int)($stats['pending'] ?? 0) ?></div>
                    <div class="n"><?= (int)($stats['pending_issues'] ?? 0) ?> issues · <?= (int)($stats['pending_updates'] ?? 0) ?> change requests</div>
                </a>
                <a class="rm-stat text-decoration-none" href="<?= $h($keep(['search_type' => 'discrepancies'])) ?>"><i class="bi bi-exclamation-triangle"></i>
                    <div class="k">Issues reported</div>
                    <div class="v"><?= (int)($stats['issues'] ?? 0) ?></div>
                    <div class="n"><?= (int)($stats['rejected'] ?? 0) ?> reports rejected</div>
                </a>
            </div>

            <div class="vr-card">
                <div class="vr-bar">
                    <form method="get" class="vr-filters">
                        <input type="search" name="asset_id" class="form-control form-control-sm q" placeholder="Asset ID, asset name or who checked" value="<?= $h($asset_id) ?>">
                        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= $h($date_from) ?>" title="From">
                        <input type="date" name="date_to" class="form-control form-control-sm" value="<?= $h($date_to) ?>" title="To">
                        <?php if ($type !== 'all'): ?><input type="hidden" name="search_type" value="<?= $h($type) ?>"><?php endif; ?>
                        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i> Search</button>
                        <?php if ($filtered || $type !== 'all'): ?><a class="btn btn-light btn-sm" href="asset_verification_report.php">Reset</a><?php endif; ?>
                    </form>
                    <div class="vr-chips">
                        <?php foreach (['all' => ['All', $stats['total'] ?? 0], 'verified' => ['All correct', $stats['verified'] ?? 0], 'pending' => ['Waiting for review', $stats['pending'] ?? 0], 'updates' => ['Change requests', $stats['updates'] ?? 0], 'discrepancies' => ['Issues', $stats['issues'] ?? 0], 'rejected' => ['Rejected', $stats['rejected'] ?? 0]] as $k => [$l, $n]): ?>
                            <a class="vr-chip <?= $type === $k ? 'on' : '' ?>" href="<?= $h($keep(['search_type' => $k === 'all' ? '' : $k])) ?>"><?= $l ?><span class="n"><?= (int)$n ?></span></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if ($exact): ?>
                    <div class="vr-asset">
                        <div><div class="vr-name"><?= $h($exact['itemname']) ?> <span class="rm-pill <?= $exact['asset_status'] === 'Active' ? 'ok' : 'muted' ?>"><?= $h($exact['asset_status']) ?></span></div>
                            <div class="vr-sub"><span class="vr-mono"><?= $h($exact['itemid']) ?></span> · <?= $exact['taggedto'] ? 'with ' . $h($exact['tname'] ?: $exact['taggedto']) : 'not tagged' ?></div></div>
                        <div class="ms-auto d-flex gap-2"><a class="btn btn-light btn-sm" href="gps_history.php?assetid=<?= rawurlencode($exact['itemid']) ?>"><i class="bi bi-clock-history"></i> Full history</a><a class="btn btn-light btn-sm" href="scan-asset.php?asset_id=<?= rawurlencode($exact['itemid']) ?>"><i class="bi bi-clipboard-check"></i> Check now</a></div>
                    </div>
                <?php endif; ?>
                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-inbox"></i>No checks found. <a href="scan-asset.php">Check an asset</a></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="vr-t">
                            <thead>
                                <tr><th>Asset</th><th>Check</th><th>Details</th><th>By</th><th>Review</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    [$l, $tone] = as_ver_label($r['verification_status']);
                                    [$rl, $rt] = as_review_label($r['admin_review_status'], $r['reviewed_by'], $r['verification_status']);
                                    $note = array_filter([
                                        $r['issue_description'], $r['update_reason'], $r['remarks'],
                                        ($r['new_quantity'] !== null && (int)$r['new_quantity'] !== (int)$r['old_quantity']) ? 'Quantity ' . $r['old_quantity'] . ' → ' . $r['new_quantity'] : null,
                                    ]); ?>
                                    <tr>
                                        <td>
                                            <a class="vr-name text-decoration-none" href="<?= $h($keep(['asset_id' => $r['asset_id']])) ?>"><?= $h(mb_strimwidth((string)$r['itemname'], 0, 46, '…')) ?></a>
                                            <div class="vr-sub"><span class="vr-mono"><?= $h($r['asset_id']) ?></span><?= $r['taggedto'] ? ' · with ' . $h($r['tname'] ?: $r['taggedto']) : '' ?></div>
                                        </td>
                                        <td><span class="rm-pill <?= $tone ?>"><?= $h($l) ?></span><div class="vr-sub mt-1"><?= $h(as_date($r['verification_date'], true)) ?></div></td>
                                        <td><div class="vr-note"><?= $note ? $h(mb_strimwidth(implode(' · ', $note), 0, 140, '…')) : '<span class="vr-sub">–</span>' ?></div><?= $r['evidence_photo_path'] ? '<a class="vr-sub" target="_blank" rel="noopener" href="' . $h($r['evidence_photo_path']) . '"><i class="bi bi-image"></i> Photo</a>' : '' ?></td>
                                        <td><div><?= $h($r['vname'] ?: $r['verified_by']) ?></div><div class="vr-sub"><?= $h($r['verified_by']) ?></div></td>
                                        <td><span class="rm-pill <?= $rt ?>"><?= $h($rl) ?></span><?php if ($r['reviewed_by'] && $r['reviewed_by'] !== 'system'): ?><div class="vr-sub mt-1">by <?= $h($r['rname'] ?: $r['reviewed_by']) ?><?= $r['review_date'] ? ', ' . $h(as_date($r['review_date'])) : '' ?></div><?php endif; ?></td>
                                        <td class="text-end" style="white-space:nowrap">
                                            <?php if ($isAdmin && $r['admin_review_status'] === 'pending'): ?><a class="btn btn-warning btn-sm" href="admin_change_requests.php">Review</a><?php endif; ?>
                                            <a class="vr-ic" href="get_request_details.php?id=<?= (int)$r['id'] ?>" title="Details"><i class="bi bi-eye"></i></a>
                                            <a class="vr-ic" href="gps_history.php?assetid=<?= rawurlencode($r['asset_id']) ?>" title="Asset history"><i class="bi bi-clock-history"></i></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($rows) >= 300): ?><div class="vr-sub p-2">Showing the latest 300. Use the dates or search to narrow down.</div><?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
