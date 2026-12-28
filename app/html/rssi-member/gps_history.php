<?php
/*
 * Asset history: every change, check and link for one asset, newest first.
 * Admin can open any asset; others can open assets tagged to them.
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
$assetid = trim((string)($_GET['assetid'] ?? ''));
$asset = null;
$events = [];
$denied = false;

if ($assetid !== '') {
    $asset = pg_fetch_assoc(pg_query_params($con, "SELECT g.*, t.fullname AS tname, ol.name AS location_name FROM gps g
                                                  LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto
                                                  LEFT JOIN office_locations ol ON ol.id = g.location
                                                  WHERE g.itemid = $1 OR (g.itemname ILIKE $2 AND NOT EXISTS (SELECT 1 FROM gps x WHERE x.itemid = $1))
                                                  ORDER BY (g.itemid = $1) DESC LIMIT 1", [$assetid, $assetid]));
    if ($asset && !$isAdmin && $asset['taggedto'] !== $associatenumber) { $denied = true; $asset = null; }
    if ($asset) {
        $id = $asset['itemid'];
        $locNames = [];
        foreach (pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations")) ?: [] as $l) $locNames[(string)$l['id']] = $l['name'];
        $people = [];
        $who = function ($x) use ($con, &$people) {
            if ($x === null || $x === '' || $x === 'system') return $x === 'system' ? 'System' : '';
            if (!array_key_exists($x, $people)) $people[$x] = (string)@pg_fetch_result(pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$x]), 0, 0);
            return $people[$x] ? $people[$x] . ' (' . $x . ')' : $x;
        };
        foreach (pg_fetch_all(pg_query_params($con, "SELECT update_type, updatedby, date, changes FROM gps_history WHERE itemid = $1", [$id])) ?: [] as $r) {
            $c = json_decode((string)$r['changes'], true) ?: [];
            // friendlier values for people and places
            foreach (['taggedto', 'collectedby'] as $k) if (isset($c[$k]) && is_string($c[$k])) $c[$k] = $who($c[$k]) ?: 'none';
            if (isset($c['tagged_to']) && is_array($c['tagged_to'])) $c['tagged_to'] = ['from' => $who($c['tagged_to']['from'] ?? ''), 'to' => $who($c['tagged_to']['to'] ?? '')];
            if (isset($c['location']) && !is_array($c['location'])) $c['location'] = $locNames[(string)$c['location']] ?? ($c['location'] ?: 'none');
            [$label, $lines] = as_history_text($r['update_type'], $c);
            $events[] = ['t' => $r['date'], 'kind' => $r['update_type'] === 'add_asset' ? 'add' : 'edit', 'label' => $label, 'by' => $who($r['updatedby']), 'lines' => $lines, 'tone' => 'info'];
        }
        foreach (pg_fetch_all(pg_query_params($con, "SELECT * FROM gps_verifications WHERE asset_id = $1", [$id])) ?: [] as $v) {
            [$l, $tone] = as_ver_label($v['verification_status']);
            [$rl, $rt] = as_review_label($v['admin_review_status'], $v['reviewed_by'], $v['verification_status']);
            $lines = array_values(array_filter([
                $v['remarks'] ? 'Note: ' . $v['remarks'] : null,
                $v['issue_description'] ? 'Issue: ' . $v['issue_description'] : null,
                $v['update_reason'] ? 'Reason: ' . $v['update_reason'] : null,
                ($v['new_quantity'] !== null && (int)$v['new_quantity'] !== (int)$v['old_quantity']) ? 'Quantity ' . $v['old_quantity'] . ' → ' . $v['new_quantity'] : null,
                $rl !== 'No review needed' ? 'Review: ' . $rl . ($v['reviewed_by'] && $v['reviewed_by'] !== 'system' ? ' by ' . $who($v['reviewed_by']) : '') . ($v['review_date'] ? ', ' . as_date($v['review_date']) : '') : null,
            ]));
            $events[] = ['t' => $v['verification_date'], 'kind' => 'check', 'label' => 'Checked · ' . $l, 'by' => $who($v['verified_by']), 'lines' => $lines, 'tone' => $tone, 'evidence' => $v['evidence_photo_path']];
        }
        foreach (pg_fetch_all(pg_query_params($con, "SELECT al.*, g.itemname FROM asset_links al LEFT JOIN gps g ON g.itemid = al.linked_asset_itemid WHERE al.asset_itemid = $1", [$id])) ?: [] as $l) {
            if ($l['linked_on']) $events[] = ['t' => $l['linked_on'], 'kind' => 'link', 'label' => 'Linked', 'by' => $who($l['linked_by']), 'lines' => [($l['itemname'] ?: '') . ' (' . $l['linked_asset_itemid'] . ')'], 'tone' => 'muted'];
            if ($l['unlinked_on']) $events[] = ['t' => $l['unlinked_on'], 'kind' => 'link', 'label' => 'Unlinked', 'by' => $who($l['linked_by']), 'lines' => [($l['itemname'] ?: '') . ' (' . $l['linked_asset_itemid'] . ')'], 'tone' => 'muted'];
        }
        usort($events, fn($a, $b) => strcmp((string)$b['t'], (string)$a['t']));
    }
}
$kindFilter = in_array($_GET['kind'] ?? '', ['edit', 'check', 'link'], true) ? $_GET['kind'] : '';
$shown = $kindFilter ? array_values(array_filter($events, fn($e) => $e['kind'] === $kindFilter || ($kindFilter === 'edit' && $e['kind'] === 'add'))) : $events;
$count = fn($k) => count(array_filter($events, fn($e) => $e['kind'] === $k || ($k === 'edit' && $e['kind'] === 'add')));
$icon = ['add' => 'bi-plus-lg', 'edit' => 'bi-pencil', 'check' => 'bi-clipboard-check', 'link' => 'bi-link-45deg'];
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
        .gh-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .gh-find { display: flex; gap: 8px; padding: 12px 14px; }
        .gh-find input { max-width: 380px; }
        .gh-asset { display: flex; gap: 14px; align-items: center; padding: 14px 16px; border-top: 1px solid var(--rm-line); flex-wrap: wrap; }
        .gh-asset .n { font-weight: 700; font-size: 1.05rem; }
        .gh-sub { font-size: .8rem; color: var(--rm-sub); }
        .gh-mono { font-family: ui-monospace, Menlo, monospace; font-size: .8rem; }
        .gh-chips { display: flex; gap: 6px; flex-wrap: wrap; padding: 10px 16px; border-top: 1px solid var(--rm-line); }
        .gh-chip { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 12px; font-size: .8rem; color: #374151; text-decoration: none; }
        .gh-chip.on { background: var(--rm-brand-soft, #eef3fd); border-color: #c9d8f6; color: var(--rm-brand); font-weight: 600; }
        .gh-tl { list-style: none; margin: 0; padding: 16px 18px 6px; }
        .gh-tl li { position: relative; padding: 0 0 18px 42px; }
        .gh-tl li::before { content: ''; position: absolute; left: 15px; top: 30px; bottom: 0; width: 2px; background: #e8ecf2; }
        .gh-tl li:last-child::before { display: none; }
        .gh-tl .ic { position: absolute; left: 0; top: 0; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); }
        .gh-tl .ic.ok { background: #e3f4ea; color: #1e7a46; } .gh-tl .ic.bad { background: #fde8e8; color: #b42318; } .gh-tl .ic.wait { background: #fff4d6; color: #9a6b00; } .gh-tl .ic.muted { background: #f1f3f7; color: #6b7280; }
        .gh-tl .hd { font-weight: 600; }
        .gh-tl .w { font-size: .78rem; color: var(--rm-sub); }
        .gh-tl .ln { font-size: .86rem; color: #374151; }
        .gh-day { font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; color: #9ca3af; font-weight: 700; padding: 0 0 8px 42px; }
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
            <div class="gh-card">
                <form class="gh-find" method="get">
                    <input type="search" class="form-control form-control-sm" name="assetid" placeholder="Asset ID or name" value="<?= $h($assetid) ?>" required>
                    <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i> Show history</button>
                    <a class="btn btn-light btn-sm ms-auto" href="gps.php"><i class="bi bi-box-seam"></i> Asset register</a>
                </form>
                <?php if ($asset): ?>
                    <div class="gh-asset">
                        <div>
                            <div class="n"><?= $h($asset['itemname']) ?> <span class="rm-pill <?= $asset['asset_status'] === 'Active' ? 'ok' : 'muted' ?>"><?= $h($asset['asset_status']) ?></span></div>
                            <div class="gh-sub"><span class="gh-mono"><?= $h($asset['itemid']) ?></span> · <?= $h(as_cat_label($asset['asset_category'])) ?> · <?= $asset['taggedto'] ? 'with ' . $h($asset['tname'] ?: $asset['taggedto']) : 'not tagged' ?><?= $asset['location_name'] ? ' · ' . $h($asset['location_name']) : '' ?></div>
                        </div>
                        <div class="ms-auto d-flex gap-2">
                            <a class="btn btn-light btn-sm" href="scan-asset.php?asset_id=<?= rawurlencode($asset['itemid']) ?>"><i class="bi bi-clipboard-check"></i> Check now</a>
                            <a class="btn btn-light btn-sm" href="gps.php?assetid=<?= rawurlencode($asset['itemid']) ?>&open=<?= rawurlencode($asset['itemid']) ?>"><i class="bi bi-box-arrow-up-right"></i> Open in register</a>
                        </div>
                    </div>
                    <div class="gh-chips">
                        <?php foreach (['' => ['All', count($events)], 'edit' => ['Changes', $count('edit')], 'check' => ['Checks', $count('check')], 'link' => ['Links', $count('link')]] as $k => [$l, $n]): ?>
                            <a class="gh-chip <?= $kindFilter === $k ? 'on' : '' ?>" href="?<?= $h(http_build_query(array_filter(['assetid' => $asset['itemid'], 'kind' => $k]))) ?>"><?= $l ?> <span class="gh-sub"><?= $n ?></span></a>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$shown): ?>
                        <div class="rm-empty py-5"><i class="bi bi-clock-history"></i>Nothing recorded yet.</div>
                    <?php else: ?>
                        <ul class="gh-tl">
                            <?php $lastDay = '';
                            foreach ($shown as $e):
                                $day = $e['t'] ? date('F Y', strtotime($e['t'])) : '';
                                if ($day !== $lastDay): $lastDay = $day; ?><div class="gh-day"><?= $h($day) ?></div><?php endif; ?>
                                <li>
                                    <span class="ic <?= $h($e['kind'] === 'check' ? $e['tone'] : ($e['kind'] === 'link' ? 'muted' : '')) ?>"><i class="bi <?= $icon[$e['kind']] ?>"></i></span>
                                    <div class="hd"><?= $h($e['label']) ?></div>
                                    <div class="w"><?= $h(as_date($e['t'], true)) ?><?= $e['by'] ? ' · ' . $h($e['by']) : '' ?></div>
                                    <?php foreach ($e['lines'] as $ln): ?><div class="ln"><?= $h($ln) ?></div><?php endforeach; ?>
                                    <?php if (!empty($e['evidence'])): ?><a class="w" href="<?= $h($e['evidence']) ?>" target="_blank" rel="noopener"><i class="bi bi-image"></i> Evidence photo</a><?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php elseif ($assetid !== ''): ?>
                    <div class="rm-empty py-5"><i class="bi bi-search"></i><?= $denied ? 'This asset is not tagged to you.' : 'No asset found for “' . $h($assetid) . '”.' ?></div>
                <?php else: ?>
                    <div class="rm-empty py-5"><i class="bi bi-clock-history"></i>Type an asset ID or name to see everything that happened to it.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
