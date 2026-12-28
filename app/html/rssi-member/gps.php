<?php
/*
 * Asset register (GPS)
 *   Admin  : sees and manages every asset – add, edit, tag, link, bulk update, export.
 *   Others : see the assets tagged to them, with photo/bill and the last check.
 * Verification itself happens on scan-asset.php; the report is asset_verification_report.php.
 */
require_once __DIR__ . "/../../bootstrap.php";
include(__DIR__ . "/../image_functions.php");
include("../../util/login_util.php");
include("../../util/drive.php");
require_once __DIR__ . "/../../util/asset_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

$h = 'as_h';
$isAdmin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;
$now = date('Y-m-d H:i:s');
$PHOTO_DIR = '19maeFLJUscJcS6k2xwR6Y-Bg6LtHG7NR';
$BILL_DIR = '1TxjIHmYuvvyqe48eg9q_lnsyt1wDq6os';
$json = function ($d) { header('Content-Type: application/json'); echo json_encode($d); exit; };
$pgArr = fn(array $a) => '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"', $a)) . '}';
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = TRUE ORDER BY name")) ?: [];

// ---------- Add assets (Admin) ----------
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['form-type'] ?? '') === 'addasset')) {
    $itemtype = in_array($_POST['itemtype'] ?? '', ['Purchased', 'Donation'], true) ? $_POST['itemtype'] : '';
    $cat = in_array($_POST['asset_category'] ?? '', ['fixed', 'consumable'], true) ? $_POST['asset_category'] : '';
    $name = trim((string)($_POST['itemname'] ?? ''));
    $qty = max(1, min(200, (int)($_POST['quantity'] ?? 1)));
    $cost = ($_POST['unit_cost'] ?? '') === '' ? null : (float)$_POST['unit_cost'];
    $st = in_array($_POST['asset_status'] ?? '', ['Active', 'Inactive'], true) ? $_POST['asset_status'] : 'Active';
    $pdate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['purchase_date'] ?? '') ? $_POST['purchase_date'] : null;
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    $tag = strtoupper(trim((string)($_POST['taggedto'] ?? '')));
    $loc = ctype_digit((string)($_POST['location'] ?? '')) ? (int)$_POST['location'] : null;
    if ($itemtype === '' || $cat === '' || $name === '') {
        $_SESSION['error_message'] = 'Please give the asset type, category and name.';
        header('Location: gps.php');
        exit;
    }
    $photo = !empty($_FILES['asset_photo']['name']) ? uploadeToDrive($_FILES['asset_photo'], $PHOTO_DIR, 'photo_' . time()) : null;
    $bill = !empty($_FILES['purchase_bill']['name']) ? uploadeToDrive($_FILES['purchase_bill'], $BILL_DIR, 'bill_' . time()) : null;
    $ids = [];
    for ($i = 1; $i <= $qty; $i++) {
        $id = 'A' . str_replace('.', '', sprintf('%.4f', microtime(true) + $i));
        $ok = pg_query_params($con, "INSERT INTO gps (itemid, date, itemtype, itemname, quantity, remarks, collectedby, taggedto, asset_status, asset_category, unit_cost, asset_photo, purchase_bill, purchase_date, location)
                                     VALUES ($1, $2, $3, $4, 1, $5, $6, NULLIF($7, ''), $8, $9, $10, $11, $12, $13, $14)",
            [$id, $now, $itemtype, $name, $remarks, $me, $tag, $st, $cat, $cost, $photo, $bill, $pdate, $loc]);
        if (!$ok) continue;
        $ids[] = $id;
        pg_query_params($con, "INSERT INTO gps_history (itemid, update_type, updatedby, date, changes) VALUES ($1, 'add_asset', $2, $3, $4)",
            [$id, $me, $now, json_encode(['itemtype' => $itemtype, 'itemname' => $name, 'quantity' => 1, 'asset_status' => $st, 'collectedby' => $me, 'taggedto' => $tag ?: null,
                'remarks' => $remarks, 'asset_category' => $cat, 'unit_cost' => $cost, 'asset_photo' => $photo, 'purchase_bill' => $bill, 'purchase_date' => $pdate, 'location' => $loc])]);
    }
    if ($ids) {
        $_SESSION['success_message'] = count($ids) . ' asset' . (count($ids) === 1 ? '' : 's') . ' added: ' . implode(', ', array_slice($ids, 0, 5)) . (count($ids) > 5 ? '…' : '') . '. Print the QR labels from each asset\'s details.';
        header('Location: gps.php?assetid=' . rawurlencode(implode(',', $ids)));
    } else {
        $_SESSION['error_message'] = 'Could not add the asset.';
        header('Location: gps.php');
    }
    exit;
}

// ---------- Edit one asset (Admin) ----------
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'edit')) {
    $id = (string)($_POST['itemid'] ?? '');
    $cur = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM gps WHERE itemid = $1", [$id]));
    if (!$cur) $json(['ok' => false, 'msg' => 'Asset not found.']);
    $new = [
        'itemtype' => in_array($_POST['itemtype'] ?? '', ['Purchased', 'Donation'], true) ? $_POST['itemtype'] : $cur['itemtype'],
        'asset_category' => in_array($_POST['asset_category'] ?? '', ['fixed', 'consumable'], true) ? $_POST['asset_category'] : $cur['asset_category'],
        'itemname' => trim((string)($_POST['itemname'] ?? $cur['itemname'])),
        'quantity' => (string)max(1, (int)($_POST['quantity'] ?? $cur['quantity'])),
        'unit_cost' => ($_POST['unit_cost'] ?? '') === '' ? null : (string)(float)$_POST['unit_cost'],
        'asset_status' => in_array($_POST['asset_status'] ?? '', ['Active', 'Inactive'], true) ? $_POST['asset_status'] : $cur['asset_status'],
        'purchase_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['purchase_date'] ?? '') ? $_POST['purchase_date'] : null,
        'remarks' => trim((string)($_POST['remarks'] ?? '')),
        'collectedby' => strtoupper(trim((string)($_POST['collectedby'] ?? $cur['collectedby']))),
        'taggedto' => strtoupper(trim((string)($_POST['taggedto'] ?? ''))) ?: null,
        'location' => ctype_digit((string)($_POST['location'] ?? '')) ? (string)(int)$_POST['location'] : null,
    ];
    if ($new['itemname'] === '') $json(['ok' => false, 'msg' => 'The name cannot be empty.']);
    $norm = fn($k, $v) => $v === null || $v === '' ? null : ($k === 'unit_cost' ? (string)(float)$v : (string)$v);
    $changes = [];
    foreach ($new as $k => $v) if ($norm($k, $cur[$k] ?? null) !== $norm($k, $v)) $changes[$k] = $v;
    if (!empty($_FILES['asset_photo']['name'])) { $p = uploadeToDrive($_FILES['asset_photo'], $PHOTO_DIR, "photo_path_{$id}_" . time()); if ($p) $changes['asset_photo'] = $p; }
    if (!empty($_FILES['purchase_bill']['name'])) { $p = uploadeToDrive($_FILES['purchase_bill'], $BILL_DIR, "bill_path_{$id}_" . time()); if ($p) $changes['purchase_bill'] = $p; }
    // Links
    $want = array_values(array_unique(array_filter(array_map('strval', json_decode((string)($_POST['linked_assets'] ?? '[]'), true) ?: []), fn($x) => $x !== '' && $x !== $id)));
    $have = array_column(pg_fetch_all(pg_query_params($con, "SELECT linked_asset_itemid FROM asset_links WHERE asset_itemid = $1 AND is_active", [$id])) ?: [], 'linked_asset_itemid');
    $add = array_values(array_diff($want, $have));
    $rem = array_values(array_diff($have, $want));
    if (!$changes && !$add && !$rem) $json(['ok' => false, 'msg' => 'Nothing changed.']);
    pg_query($con, "BEGIN");
    if ($changes) {
        $set = []; $p = [];
        foreach ($changes as $k => $v) { $p[] = $v; $set[] = "$k = $" . count($p); }
        $p[] = $now; $set[] = "lastupdatedon = $" . count($p);
        $p[] = $me; $set[] = "lastupdatedby = $" . count($p);
        $p[] = $id;
        if (!pg_query_params($con, "UPDATE gps SET " . implode(', ', $set) . " WHERE itemid = $" . count($p), $p)) { pg_query($con, "ROLLBACK"); $json(['ok' => false, 'msg' => 'Could not save.']); }
    } else {
        pg_query_params($con, "UPDATE gps SET lastupdatedon = $1, lastupdatedby = $2 WHERE itemid = $3", [$now, $me, $id]);
    }
    if ($rem) pg_query_params($con, "UPDATE asset_links SET is_active = FALSE, unlinked_on = $1, linked_by = $2 WHERE asset_itemid = $3 AND linked_asset_itemid = ANY($4::text[])", [$now, $me, $id, $pgArr($rem)]);
    foreach ($add as $l) {
        $u = pg_query_params($con, "UPDATE asset_links SET is_active = TRUE, unlinked_on = NULL, linked_on = $1, linked_by = $2 WHERE asset_itemid = $3 AND linked_asset_itemid = $4", [$now, $me, $id, $l]);
        if (!$u || pg_affected_rows($u) === 0) pg_query_params($con, "INSERT INTO asset_links (asset_itemid, linked_asset_itemid, linked_by, linked_on) VALUES ($1, $2, $3, $4)", [$id, $l, $me, $now]);
    }
    if ($add || $rem) $changes['asset_links'] = array_filter(['added' => $add, 'removed' => $rem]);
    pg_query_params($con, "INSERT INTO gps_history (itemid, update_type, updatedby, date, changes) VALUES ($1, 'edit', $2, $3, $4)", [$id, $me, $now, json_encode($changes)]);
    pg_query($con, "COMMIT");
    $json(['ok' => true, 'msg' => 'Saved.']);
}

// ---------- Details for one asset (JSON) ----------
if (($_GET['ajax'] ?? '') === 'detail') {
    $id = (string)($_GET['id'] ?? '');
    $a = pg_fetch_assoc(pg_query_params($con, "SELECT g.*, ol.name AS location_name, t.fullname AS tname, t.phone AS tphone, t.email AS temail, i.fullname AS iname,
                                              u.fullname AS uname
                                              FROM gps g LEFT JOIN office_locations ol ON ol.id = g.location
                                              LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto
                                              LEFT JOIN rssimyaccount_members i ON i.associatenumber = g.collectedby
                                              LEFT JOIN rssimyaccount_members u ON u.associatenumber = g.lastupdatedby
                                              WHERE g.itemid = $1", [$id]));
    if (!$a || (!$isAdmin && $a['taggedto'] !== $me)) $json(['ok' => false]);
    $links = pg_fetch_all(pg_query_params($con, "SELECT g.itemid, g.itemname, g.asset_status, m.fullname AS tname FROM asset_links al JOIN gps g ON g.itemid = al.linked_asset_itemid
                                                LEFT JOIN rssimyaccount_members m ON m.associatenumber = g.taggedto WHERE al.asset_itemid = $1 AND al.is_active ORDER BY g.itemname", [$id])) ?: [];
    $vers = pg_fetch_all(pg_query_params($con, "SELECT v.*, m.fullname AS vname FROM gps_verifications v LEFT JOIN rssimyaccount_members m ON m.associatenumber = v.verified_by
                                               WHERE v.asset_id = $1 ORDER BY v.verification_date DESC LIMIT 6", [$id])) ?: [];
    $hist = pg_fetch_all(pg_query_params($con, "SELECT h.update_type, h.updatedby, h.date, h.changes, m.fullname AS uname FROM gps_history h LEFT JOIN rssimyaccount_members m ON m.associatenumber = h.updatedby
                                               WHERE h.itemid = $1 ORDER BY h.date DESC LIMIT 6", [$id])) ?: [];
    $lastOk = pg_fetch_result(pg_query_params($con, "SELECT MAX(verification_date) FROM gps_verifications WHERE asset_id = $1 AND (verification_status IN ('verified', 'file_uploaded') OR admin_review_status = 'approved')", [$id]), 0, 0);
    [$dk, $dt, $dtone] = as_due($lastOk);
    $json(['ok' => true, 'a' => [
        'id' => $a['itemid'], 'name' => $a['itemname'], 'type' => $a['itemtype'], 'cat' => $a['asset_category'], 'cat_label' => as_cat_label($a['asset_category']),
        'qty' => (int)$a['quantity'], 'cost' => $a['unit_cost'], 'cost_label' => as_money($a['unit_cost']), 'status' => $a['asset_status'],
        'pdate' => $a['purchase_date'], 'pdate_label' => as_date($a['purchase_date']), 'remarks' => html_entity_decode((string)$a['remarks'], ENT_QUOTES, 'UTF-8'),
        'tag' => $a['taggedto'], 'tname' => $a['tname'], 'tphone' => $isAdmin ? $a['tphone'] : null, 'temail' => $isAdmin ? $a['temail'] : null,
        'by' => $a['collectedby'], 'iname' => $a['iname'], 'loc' => $a['location'], 'loc_name' => $a['location_name'],
        'photo' => $a['asset_photo'], 'photo_thumb' => as_thumb($a['asset_photo']), 'bill' => $a['purchase_bill'], 'bill_thumb' => as_thumb($a['purchase_bill']), 'bill_pdf' => as_is_pdf($a['purchase_bill']),
        'added' => as_date($a['date']), 'updated' => $a['lastupdatedon'] ? as_date($a['lastupdatedon'], true) . ($a['uname'] ? ' by ' . $a['uname'] : '') : null,
        'due' => $dt, 'due_tone' => $dtone,
    ],
        'links' => array_map(fn($l) => ['id' => $l['itemid'], 'name' => $l['itemname'], 'status' => $l['asset_status'], 'tname' => $l['tname']], $links),
        'vers' => array_map(function ($v) { [$l, $t] = as_ver_label($v['verification_status']); [$rl, $rt] = as_review_label($v['admin_review_status'], $v['reviewed_by'], $v['verification_status']);
            return ['on' => as_date($v['verification_date'], true), 'by' => $v['vname'] ?: $v['verified_by'], 'label' => $l, 'tone' => $t, 'review' => $rl, 'rtone' => $rt,
                'note' => trim(implode(' · ', array_filter([$v['remarks'], $v['issue_description'], $v['update_reason'], ((int)$v['new_quantity'] !== (int)$v['old_quantity'] && $v['new_quantity'] !== null) ? 'Quantity ' . $v['old_quantity'] . ' → ' . $v['new_quantity'] : null])))]; }, $vers),
        'hist' => array_map(function ($x) { [$l, $lines] = as_history_text($x['update_type'], $x['changes']); return ['on' => as_date($x['date'], true), 'by' => $x['uname'] ?: $x['updatedby'], 'label' => $l, 'lines' => array_slice($lines, 0, 6)]; }, $hist),
    ]);
}

// ---------- Assets to link (Admin type-ahead) ----------
if ($isAdmin && ($_GET['ajax'] ?? '') === 'assets') {
    $q = trim((string)($_GET['q'] ?? ''));
    $r = pg_query_params($con, "SELECT itemid, itemname FROM gps WHERE asset_status = 'Active' AND itemid <> $2 AND ($1 = '' OR itemid ILIKE $1 || '%' OR itemname ILIKE '%' || $1 || '%') ORDER BY itemname LIMIT 30", [$q, (string)($_GET['exclude'] ?? '')]);
    $json(array_map(fn($x) => ['id' => $x['itemid'], 'text' => $x['itemname'] . ' (' . $x['itemid'] . ')'], pg_fetch_all($r) ?: []));
}

// ---------- Filters ----------
$assetid = trim((string)($_GET['assetid'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$item_type = in_array($_GET['item_type'] ?? '', ['Purchased', 'Donation'], true) ? $_GET['item_type'] : '';
$assetcategory = in_array($_GET['assetcategory'] ?? '', ['fixed', 'consumable'], true) ? $_GET['assetcategory'] : '';
$assetstatus = in_array($_GET['assetstatus'] ?? '', ['Active', 'Inactive', 'any'], true) ? $_GET['assetstatus'] : ($isAdmin ? 'Active' : 'any');
$taggedto = strtoupper(trim((string)($_GET['taggedto'] ?? '')));
$loc = ctype_digit((string)($_GET['location'] ?? '')) ? (int)$_GET['location'] : null;
$check = in_array($_GET['check'] ?? '', ['never', 'due', 'issue', 'untagged'], true) ? $_GET['check'] : '';

$w = [];
$p = [];
$add = function ($sql, ...$vals) use (&$w, &$p) { foreach ($vals as $v) { $p[] = $v; $i = strpos($sql, '?'); if ($i !== false) $sql = substr_replace($sql, '$' . count($p), $i, 1); } $w[] = $sql; };
if (!$isAdmin) $add("g.taggedto = ?", $me);
if ($assetid !== '') {
    $ids = array_values(array_filter(array_map('trim', explode(',', $assetid))));
    if (count($ids) > 1) $add("g.itemid = ANY(?::text[])", $pgArr($ids));
    else $add("(g.itemid = ? OR g.itemname ILIKE ?)", $ids[0], '%' . $ids[0] . '%');
} else {
    if ($q !== '') $add("(g.itemid ILIKE ? OR g.itemname ILIKE ? OR g.taggedto ILIKE ? OR t.fullname ILIKE ? OR g.remarks ILIKE ?)", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
    if ($item_type) $add("g.itemtype = ?", $item_type);
    if ($assetcategory) $add("g.asset_category = ?", $assetcategory);
    if ($assetstatus !== 'any') $add("g.asset_status = ?", $assetstatus);
    if ($isAdmin && $taggedto !== '') $add("g.taggedto = ?", $taggedto);
    if ($loc) $add("g.location = ?", $loc);
    if ($check === 'never') $w[] = "lv.last_ok IS NULL";
    if ($check === 'due') $w[] = "(lv.last_ok IS NULL OR lv.last_ok < NOW() - INTERVAL '" . AS_VERIFY_DAYS . " days')";
    if ($check === 'issue') $w[] = "pv.open_n > 0";
    if ($check === 'untagged') $w[] = "(g.taggedto IS NULL OR g.taggedto = '')";
}
$from = "FROM gps g
         LEFT JOIN office_locations ol ON ol.id = g.location
         LEFT JOIN rssimyaccount_members t ON t.associatenumber = g.taggedto
         LEFT JOIN rssimyaccount_members i ON i.associatenumber = g.collectedby
         LEFT JOIN (SELECT asset_id, MAX(verification_date) FILTER (WHERE verification_status IN ('verified', 'file_uploaded') OR admin_review_status = 'approved') AS last_ok,
                           MAX(verification_date) AS last_any
                    FROM gps_verifications GROUP BY asset_id) lv ON lv.asset_id = g.itemid
         LEFT JOIN (SELECT asset_id, COUNT(*) AS open_n FROM gps_verifications WHERE admin_review_status = 'pending' GROUP BY asset_id) pv ON pv.asset_id = g.itemid
         LEFT JOIN (SELECT asset_itemid, COUNT(*) AS n FROM asset_links WHERE is_active GROUP BY asset_itemid) lk ON lk.asset_itemid = g.itemid";
$where = $w ? " WHERE " . implode(" AND ", $w) : "";
$LIMIT = 400;

// ---------- CSV ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['export'])) {
    $r = pg_query_params($con, "SELECT g.*, ol.name AS location_name, t.fullname AS tname, i.fullname AS iname, lv.last_ok, pv.open_n $from $where ORDER BY g.itemname, g.itemid", $p);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="assets_' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Asset ID', 'Name', 'Quantity', 'Type', 'Category', 'Status', 'Unit cost', 'Purchase date', 'Location', 'Tagged to ID', 'Tagged to', 'Issued by', 'Last checked', 'Open reviews', 'Photo', 'Bill', 'Remarks', 'Added on']);
    foreach (pg_fetch_all($r) ?: [] as $a) {
        fputcsv($o, [$a['itemid'], $a['itemname'], $a['quantity'], $a['itemtype'], as_cat_label($a['asset_category']), $a['asset_status'], $a['unit_cost'], $a['purchase_date'], $a['location_name'],
            $a['taggedto'], $a['tname'], $a['iname'] ?: $a['collectedby'], $a['last_ok'] ? date('d-m-Y', strtotime($a['last_ok'])) : 'Never', (int)$a['open_n'], $a['asset_photo'], $a['purchase_bill'],
            html_entity_decode((string)$a['remarks'], ENT_QUOTES, 'UTF-8'), $a['date'] ? date('d-m-Y', strtotime($a['date'])) : '']);
    }
    fclose($o);
    exit;
}

$res = pg_query_params($con, "SELECT g.*, ol.name AS location_name, t.fullname AS tname, t.phone AS tphone, t.email AS temail, i.fullname AS iname, lv.last_ok, lv.last_any,
                                     COALESCE(pv.open_n, 0) AS open_n, COALESCE(lk.n, 0) AS link_n
                              $from $where ORDER BY g.itemname ASC, g.purchase_date DESC NULLS LAST LIMIT " . ($LIMIT + 1), $p);
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

$more = count($rows) > $LIMIT;
if ($more) array_pop($rows);

// Cards
$sp = $isAdmin ? [] : [$me];
$sw = $isAdmin ? "" : " AND g.taggedto = $1";
$stats = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE g.asset_status = 'Active') AS active,
        COALESCE(SUM(CASE WHEN TRIM(g.unit_cost::text) ~ '^[0-9]+(\.[0-9]+)?$' THEN TRIM(g.unit_cost::text)::numeric ELSE 0 END
            * CASE WHEN TRIM(g.quantity::text) ~ '^[0-9]+$' THEN TRIM(g.quantity::text)::numeric ELSE 1 END) FILTER (WHERE g.asset_status = 'Active'), 0) AS value,
        COUNT(*) FILTER (WHERE g.asset_status = 'Active' AND (g.taggedto IS NULL OR g.taggedto = '')) AS untagged,
        COUNT(*) FILTER (WHERE g.asset_status = 'Active' AND (lv.last_ok IS NULL OR lv.last_ok < NOW() - INTERVAL '" . AS_VERIFY_DAYS . " days')) AS due,
        COUNT(*) FILTER (WHERE g.asset_status = 'Active' AND lv.last_ok IS NULL) AS never,
        COUNT(*) FILTER (WHERE pv.open_n > 0) AS issues,
        COUNT(*) AS total
    FROM gps g
    LEFT JOIN (SELECT asset_id, MAX(verification_date) FILTER (WHERE verification_status IN ('verified', 'file_uploaded') OR admin_review_status = 'approved') AS last_ok FROM gps_verifications GROUP BY asset_id) lv ON lv.asset_id = g.itemid
    LEFT JOIN (SELECT asset_id, COUNT(*) AS open_n FROM gps_verifications WHERE admin_review_status = 'pending' GROUP BY asset_id) pv ON pv.asset_id = g.itemid
    WHERE TRUE $sw", $sp)) ?: [];

$success_message = $_SESSION['success_message'] ?? null;
$error_message = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);
$filtered = $assetid !== '' || $q !== '' || $item_type || $assetcategory || ($isAdmin ? $assetstatus !== 'Active' : $assetstatus !== 'any') || $taggedto !== '' || $loc || $check;
$keep = fn(array $over) => 'gps.php?' . http_build_query(array_filter(array_merge(array_intersect_key($_GET, array_flip(['q', 'item_type', 'assetcategory', 'assetstatus', 'taggedto', 'location', 'check'])), $over), fn($v) => $v !== '' && $v !== null));
$tagName = '';
if ($taggedto !== '') $tagName = (string)@pg_fetch_result(pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$taggedto]), 0, 0);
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .as-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .as-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .as-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .as-bar { padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .as-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .as-filters .form-select, .as-filters .form-control { width: auto; }
        .as-filters .q { min-width: 260px; flex: 1 1 260px; max-width: 420px; }
        .as-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .as-chip { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 12px; font-size: .8rem; color: #374151; text-decoration: none; background: #fff; }
        .as-chip:hover { color: var(--rm-brand); }
        .as-chip.on { background: var(--rm-brand-soft, #eef3fd); border-color: #c9d8f6; color: var(--rm-brand); font-weight: 600; }
        .as-chip .n { color: var(--rm-sub); margin-left: 3px; }
        table.as-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.as-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.as-t td { padding: 10px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        table.as-t tr.arow:hover td { background: #fafcff; cursor: pointer; }
        table.as-t tr.sel td { background: #f3f7ff; }
        .as-item { display: flex; gap: 10px; align-items: center; min-width: 230px; }
        .as-ph { width: 40px; height: 40px; border-radius: 9px; background: var(--rm-soft, #f6f8fb); border: 1px solid var(--rm-line); flex: none; display: flex; align-items: center; justify-content: center; color: #9ca3af; overflow: hidden; }
        .as-ph img { width: 100%; height: 100%; object-fit: cover; }
        .as-name { font-weight: 600; color: var(--rm-ink, #1f2937); line-height: 1.25; }
        .as-sub { font-size: .76rem; color: var(--rm-sub); }
        .as-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .76rem; }
        .as-tag { display: inline-flex; align-items: center; gap: 4px; font-size: .74rem; border-radius: 6px; padding: 0 6px; background: #f1f3f7; color: #4b5563; }
        .as-ic { border: 1px solid var(--rm-line); background: #fff; border-radius: 8px; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; color: #4b5563; }
        .as-ic:hover { color: var(--rm-brand); background: var(--rm-soft, #f6f8fb); }
        .as-bulk { position: sticky; bottom: 12px; z-index: 30; display: none; gap: 10px; align-items: center; flex-wrap: wrap; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin-top: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); }
        .as-bulk.on { display: flex; }
        .as-bulk .form-select, .as-bulk .form-control { width: auto; }
        .as-bulk .select2-container { min-width: 230px; }
        .select2-container .select2-selection--single, .select2-container .select2-selection--multiple { min-height: 31px; border: 1px solid #dfe3ea; border-radius: 8px; }
        .select2-container .select2-selection--single .select2-selection__rendered { line-height: 29px; font-size: .86rem; }
        .select2-container--default .select2-selection--multiple .select2-selection__choice { background: var(--rm-brand-soft, #eef3fd); border: 0; border-radius: 6px; font-size: .8rem; }

        .dm-head { display: flex; gap: 14px; align-items: flex-start; }
        .dm-ph { width: 96px; height: 96px; border-radius: 14px; background: var(--rm-soft, #f6f8fb); border: 1px solid var(--rm-line); flex: none; display: flex; align-items: center; justify-content: center; color: #9ca3af; font-size: 2rem; overflow: hidden; cursor: zoom-in; }
        .dm-ph img { width: 100%; height: 100%; object-fit: cover; }
        .dm-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line); margin: 14px 0 12px; }
        .dm-tab { border: 0; background: none; padding: 7px 12px; font-weight: 600; font-size: .86rem; color: var(--rm-sub); border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .dm-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .dm-pane { display: none; }
        .dm-pane.on { display: block; }
        .kv { display: grid; grid-template-columns: 130px minmax(0, 1fr); gap: 6px 12px; font-size: .88rem; }
        .kv .k { color: var(--rm-sub); }
        .tl { list-style: none; padding: 0; margin: 0; }
        .tl li { position: relative; padding: 0 0 12px 18px; border-left: 2px solid #e8ecf2; margin-left: 6px; font-size: .86rem; }
        .tl li:last-child { border-left-color: transparent; }
        .tl li::before { content: ''; position: absolute; left: -6px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: #fff; border: 2px solid var(--rm-brand); }
        .tl .w { font-size: .76rem; color: var(--rm-sub); }
        .dm-box { background: var(--rm-soft, #f6f8fb); border-radius: 10px; padding: 10px 12px; margin-top: 12px; }
        .dm-box h6 { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin-bottom: 6px; }
        .ef .form-label { font-size: .78rem; font-weight: 600; margin-bottom: 3px; }
        #qrBox canvas, #qrBox img { width: 130px; height: 130px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="as-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="as-actions">
                <a href="scan-asset.php" class="btn btn-light btn-sm"><i class="bi bi-qr-code-scan"></i> Check an asset</a>
                <?php if ($isAdmin): ?>
                    <a href="asset_verification_report.php" class="btn btn-light btn-sm"><i class="bi bi-clipboard-check"></i> Checks report</a>
                    <form method="post" action="<?= $h($keep(['assetid' => $assetid])) ?>" class="d-inline"><button class="btn btn-light btn-sm" name="export" value="1"><i class="bi bi-download"></i> CSV</button></form>
                    <button class="btn btn-primary btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#addModal"><i class="bi bi-plus-lg"></i> Add asset</button>
                <?php endif; ?>
            </div>
        </div>

        <section class="section">
            <?php if ($success_message): ?><div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check2-circle"></i> <?= $h($success_message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($error_message): ?><div class="alert alert-danger alert-dismissible fade show"><?= $h($error_message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-box-seam"></i>
                    <div class="k"><?= $isAdmin ? 'Active assets' : 'Assets with you' ?></div>
                    <div class="v"><?= (int)($stats['active'] ?? 0) ?></div>
                    <div class="n"><?= $isAdmin ? as_money($stats['value'] ?? 0) . ' purchase value' : ((int)($stats['total'] ?? 0) - (int)($stats['active'] ?? 0)) . ' inactive' ?></div>
                </div>
                <a class="rm-stat text-decoration-none" href="<?= $h($keep(['check' => 'due', 'assetstatus' => 'Active'])) ?>"><i class="bi bi-calendar2-check"></i>
                    <div class="k">Check due</div>
                    <div class="v" style="<?= !empty($stats['due']) ? 'color:#b45309' : '' ?>"><?= (int)($stats['due'] ?? 0) ?></div>
                    <div class="n"><?= (int)($stats['never'] ?? 0) ?> never checked · every <?= AS_VERIFY_DAYS / 30 ?> months</div>
                </a>
                <a class="rm-stat text-decoration-none" href="<?= $h($keep(['check' => 'issue', 'assetstatus' => 'any'])) ?>"><i class="bi bi-exclamation-triangle"></i>
                    <div class="k">Open reports</div>
                    <div class="v" style="<?= !empty($stats['issues']) ? 'color:#b42318' : '' ?>"><?= (int)($stats['issues'] ?? 0) ?></div>
                    <div class="n">issues or changes waiting for review</div>
                </a>
                <?php if ($isAdmin): ?>
                    <a class="rm-stat text-decoration-none" href="<?= $h($keep(['check' => 'untagged', 'assetstatus' => 'Active'])) ?>"><i class="bi bi-person-x"></i>
                        <div class="k">Not tagged</div>
                        <div class="v"><?= (int)($stats['untagged'] ?? 0) ?></div>
                        <div class="n">active assets without a person</div>
                    </a>
                <?php else: ?>
                    <a class="rm-stat text-decoration-none" href="scan-asset.php"><i class="bi bi-qr-code-scan"></i>
                        <div class="k">Check your assets</div>
                        <div class="v" style="font-size:1rem;margin-top:6px">Open checker →</div>
                        <div class="n">confirm, report an issue or add a photo</div>
                    </a>
                <?php endif; ?>
            </div>

            <div class="as-card">
                <div class="as-bar">
                    <form method="get" class="as-filters" id="filterForm">
                        <input type="search" name="q" class="form-control form-control-sm q" placeholder="<?= $isAdmin ? 'Asset ID, name, person or remark' : 'Search your assets' ?>" value="<?= $h($assetid !== '' ? $assetid : $q) ?>" autocomplete="off">
                        <?php if ($isAdmin): ?>
                            <select name="taggedto" id="tagFilter" class="form-select form-select-sm" style="min-width:200px">
                                <option value="">Anyone</option>
                                <?php if ($taggedto !== ''): ?><option value="<?= $h($taggedto) ?>" selected><?= $h(($tagName ?: $taggedto) . ' - ' . $taggedto) ?></option><?php endif; ?>
                            </select>
                            <select name="location" class="form-select form-select-sm">
                                <option value="">All locations</option>
                                <?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $loc === (int)$l['id'] ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?>
                            </select>
                            <select name="item_type" class="form-select form-select-sm">
                                <option value="">Purchased & donated</option>
                                <option <?= $item_type === 'Purchased' ? 'selected' : '' ?>>Purchased</option>
                                <option <?= $item_type === 'Donation' ? 'selected' : '' ?>>Donation</option>
                            </select>
                            <select name="assetcategory" class="form-select form-select-sm">
                                <option value="">Fixed & consumable</option>
                                <option value="fixed" <?= $assetcategory === 'fixed' ? 'selected' : '' ?>>Fixed assets</option>
                                <option value="consumable" <?= $assetcategory === 'consumable' ? 'selected' : '' ?>>Consumables</option>
                            </select>
                        <?php endif; ?>
                        <select name="assetstatus" class="form-select form-select-sm">
                            <option value="Active" <?= $assetstatus === 'Active' ? 'selected' : '' ?>>Active</option>
                            <option value="Inactive" <?= $assetstatus === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                            <option value="any" <?= $assetstatus === 'any' ? 'selected' : '' ?>>Any status</option>
                        </select>
                        <?php if ($check): ?><input type="hidden" name="check" value="<?= $h($check) ?>"><?php endif; ?>
                        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i> Search</button>
                        <?php if ($filtered): ?><a href="gps.php" class="btn btn-light btn-sm">Reset</a><?php endif; ?>
                    </form>
                    <div class="as-chips">
                        <?php foreach (['' => 'All', 'due' => 'Check due', 'never' => 'Never checked', 'issue' => 'Open reports'] + ($isAdmin ? ['untagged' => 'Not tagged'] : []) as $k => $v): ?>
                            <a class="as-chip <?= $check === $k ? 'on' : '' ?>" href="<?= $h($keep(['check' => $k])) ?>"><?= $v ?></a>
                        <?php endforeach; ?>
                        <span class="as-sub ms-auto align-self-center"><?= count($rows) ?><?= $more ? '+' : '' ?> asset<?= count($rows) === 1 ? '' : 's' ?></span>
                    </div>
                </div>

                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-box"></i><?= $isAdmin ? 'No assets match.' : ($filtered ? 'None of your assets match.' : 'No assets are tagged to you.') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="as-t" id="assetTable">
                            <thead>
                                <tr>
                                    <?php if ($isAdmin): ?><th style="width:30px"><input type="checkbox" class="form-check-input" id="selAll"></th><?php endif; ?>
                                    <th>Asset</th>
                                    <th>With</th>
                                    <th>Where</th>
                                    <?php if ($isAdmin): ?><th class="text-end">Value</th><?php endif; ?>
                                    <th>Last check</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $a):
                                    [$dk, $dt, $dtone] = as_due($a['last_ok']);
                                    $thumb = as_thumb($a['asset_photo']); ?>
                                    <tr class="arow" data-id="<?= $h($a['itemid']) ?>">
                                        <?php if ($isAdmin): ?><td><input type="checkbox" class="form-check-input pick" value="<?= $h($a['itemid']) ?>"></td><?php endif; ?>
                                        <td>
                                            <div class="as-item">
                                                <span class="as-ph"><?php if ($thumb): ?><img src="<?= $h($thumb) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><i class="bi bi-box"></i><?php endif; ?></span>
                                                <div>
                                                    <div class="as-name"><?= $h($a['itemname']) ?><?= (int)$a['quantity'] > 1 ? ' <span class="as-sub">× ' . (int)$a['quantity'] . '</span>' : '' ?></div>
                                                    <div class="as-sub"><span class="as-mono"><?= $h($a['itemid']) ?></span> · <?= $h(as_cat_label($a['asset_category'])) ?><?= $a['itemtype'] === 'Donation' ? ' · donated' : '' ?>
                                                        <?php if ((int)$a['link_n']): ?><span class="as-tag ms-1"><i class="bi bi-link-45deg"></i><?= (int)$a['link_n'] ?></span><?php endif; ?>
                                                        <?php if (!$a['asset_photo']): ?><span class="as-tag ms-1" title="No photo"><i class="bi bi-image"></i> no photo</span><?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?php if ($a['taggedto']): ?><div><?= $h($a['tname'] ?: $a['taggedto']) ?></div><div class="as-sub"><?= $h($a['taggedto']) ?></div><?php else: ?><span class="as-sub">Not tagged</span><?php endif; ?></td>
                                        <td><?= $a['location_name'] ? $h($a['location_name']) : '<span class="as-sub">—</span>' ?></td>
                                        <?php if ($isAdmin): ?><td class="text-end"><?= $a['unit_cost'] !== null ? $h(as_money($a['unit_cost'])) : '<span class="as-sub">—</span>' ?><?= $a['purchase_date'] ? '<div class="as-sub">' . date('M Y', strtotime($a['purchase_date'])) . '</div>' : '' ?></td><?php endif; ?>
                                        <td><span class="rm-pill <?= $dtone ?>"><?= $h($dt) ?></span><?= (int)$a['open_n'] ? '<div class="as-sub mt-1" style="color:#b42318"><i class="bi bi-exclamation-circle"></i> ' . (int)$a['open_n'] . ' open report' . ((int)$a['open_n'] === 1 ? '' : 's') . '</div>' : '' ?></td>
                                        <td><span class="rm-pill <?= $a['asset_status'] === 'Active' ? 'ok' : 'muted' ?>"><?= $h($a['asset_status']) ?></span></td>
                                        <td class="text-end" style="white-space:nowrap">
                                            <a class="as-ic" href="scan-asset.php?asset_id=<?= rawurlencode($a['itemid']) ?>" title="Check this asset"><i class="bi bi-clipboard-check"></i></a>
                                            <button type="button" class="as-ic js-open" title="Details"><i class="bi bi-chevron-right"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($more): ?><div class="as-sub p-2">Showing the first <?= $LIMIT ?>. Search or filter to narrow down.</div><?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($isAdmin): ?>
                <form class="as-bulk" id="bulkBar" method="post" action="gps_bulk_update.php">
                    <span><b id="bulkN">0</b> selected</span>
                    <div id="bulkIds"></div>
                    <label class="form-check m-0 d-flex align-items-center gap-1"><input type="checkbox" class="form-check-input" name="update_tagged_to" id="bTagOn"> Tag to</label>
                    <select name="tagged_to" id="bTag" style="width:230px" disabled></select>
                    <label class="form-check m-0 d-flex align-items-center gap-1"><input type="checkbox" class="form-check-input" name="update_status" id="bStOn"> Status</label>
                    <select name="status" id="bSt" class="form-select form-select-sm" disabled><option>Active</option><option>Inactive</option></select>
                    <input name="remarks" class="form-control form-control-sm" placeholder="Remark (optional)" style="min-width:180px">
                    <button class="btn btn-primary btn-sm" type="submit" id="bulkApply">Apply</button>
                    <button class="btn btn-light btn-sm" type="submit" formaction="gps_labels.php" formtarget="_blank" id="bulkLabels"><i class="bi bi-qr-code"></i> Print QR labels</button>
                    <button class="btn btn-link btn-sm text-white" type="button" id="bulkClear">Clear</button>
                </form>
            <?php endif; ?>
        </section>
    </main>

    <!-- Asset details -->
    <div class="modal fade" id="assetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="dmTitle">Asset</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="dmBody"></div>
            </div>
        </div>
    </div>

    <!-- File viewer -->
    <div class="modal fade" id="fileModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="fmTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body p-0 text-center" id="fmBody" style="min-height:300px"></div>
                <div class="modal-footer"><a href="#" id="fmOpen" class="btn btn-light" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open original</a></div>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
        <!-- Add asset -->
        <div class="modal fade" id="addModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <form method="post" enctype="multipart/form-data" autocomplete="off" id="addForm">
                        <input type="hidden" name="form-type" value="addasset">
                        <div class="modal-header"><h5 class="modal-title">Add asset</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body ef">
                            <div class="row g-2">
                                <div class="col-md-8"><label class="form-label">Name *</label><input name="itemname" class="form-control" required placeholder="e.g. Dell Latitude 5420 laptop"></div>
                                <div class="col-md-4"><label class="form-label">How many? *</label><input type="number" name="quantity" class="form-control" min="1" max="200" value="1" required><div class="as-sub">Each piece gets its own asset ID and QR</div></div>
                                <div class="col-md-4"><label class="form-label">Type *</label>
                                    <div class="d-flex gap-2"><input type="radio" class="btn-check" name="itemtype" id="atP" value="Purchased" checked><label class="btn btn-outline-primary btn-sm" for="atP">Purchased</label><input type="radio" class="btn-check" name="itemtype" id="atD" value="Donation"><label class="btn btn-outline-primary btn-sm" for="atD">Donation</label></div></div>
                                <div class="col-md-4"><label class="form-label">Category *</label>
                                    <div class="d-flex gap-2"><input type="radio" class="btn-check" name="asset_category" id="acF" value="fixed" checked><label class="btn btn-outline-primary btn-sm" for="acF">Fixed</label><input type="radio" class="btn-check" name="asset_category" id="acC" value="consumable"><label class="btn btn-outline-primary btn-sm" for="acC">Consumable</label></div></div>
                                <div class="col-md-4"><label class="form-label">Status</label><select name="asset_status" class="form-select"><option>Active</option><option>Inactive</option></select></div>
                                <div class="col-md-4"><label class="form-label">Unit cost</label><div class="input-group"><span class="input-group-text">₹</span><input type="number" name="unit_cost" class="form-control" min="0" step="0.01" placeholder="0"></div></div>
                                <div class="col-md-4"><label class="form-label">Purchase / receipt date</label><input type="date" name="purchase_date" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></div>
                                <div class="col-md-4"><label class="form-label">Location</label><select name="location" class="form-select"><option value="">—</option><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>"><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                                <div class="col-md-6"><label class="form-label">Tag to (optional)</label><select name="taggedto" id="addTag" style="width:100%"></select></div>
                                <div class="col-md-6"><label class="form-label">Remarks</label><input name="remarks" class="form-control"></div>
                                <div class="col-md-6"><label class="form-label">Photo</label><input type="file" name="asset_photo" class="form-control" accept="image/*" onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this)"></div>
                                <div class="col-md-6"><label class="form-label">Bill / invoice</label><input type="file" name="purchase_bill" class="form-control" accept=".pdf,image/*"></div>
                            </div>
                        </div>
                        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="addGo"><i class="bi bi-plus-lg"></i> Add</button></div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/image-compressor-100kb.js"></script>
    <script>
        (function() {
            const ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
            const LOCS = <?= json_encode(array_map(fn($l) => ['id' => (string)$l['id'], 'name' => $l['name']], $locations)) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const pill = (t, c) => `<span class="rm-pill ${c}">${esc(t)}</span>`;
            const person = (sel, parent, width) => $(sel).select2({
                width: width || '100%', allowClear: true, placeholder: 'Search a person', dropdownParent: parent ? $(parent) : $(document.body), minimumInputLength: 2,
                ajax: { url: 'fetch_associates.php?isActive=true', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results }), cache: true }
            });
            if (ADMIN) {
                person('#tagFilter', null, '220px').on('change', function() { this.form.submit(); });
                person('#addTag', '#addModal');
                person('#bTag', '#bulkBar', '230px');
                document.getElementById('addForm').addEventListener('submit', () => { const b = document.getElementById('addGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Adding…'; });
            }

            // ---------- Selection / bulk ----------
            const table = document.getElementById('assetTable');
            const bar = document.getElementById('bulkBar');
            const picks = () => table ? [...table.querySelectorAll('.pick')] : [];
            const sync = () => {
                const on = picks().filter(b => b.checked);
                if (!bar) return;
                document.getElementById('bulkN').textContent = on.length;
                bar.classList.toggle('on', on.length > 0);
                document.getElementById('bulkIds').innerHTML = on.map(b => `<input type="hidden" name="selected_assets[]" value="${esc(b.value)}">`).join('');
                picks().forEach(b => b.closest('tr').classList.toggle('sel', b.checked));
                const all = document.getElementById('selAll');
                if (all) { all.checked = on.length && on.length === picks().length; all.indeterminate = on.length > 0 && on.length < picks().length; }
            };
            if (bar) {
                document.getElementById('selAll')?.addEventListener('change', e => { picks().forEach(b => b.checked = e.target.checked); sync(); });
                document.getElementById('bulkClear').addEventListener('click', () => { picks().forEach(b => b.checked = false); sync(); });
                document.getElementById('bTagOn').addEventListener('change', e => $('#bTag').prop('disabled', !e.target.checked));
                document.getElementById('bStOn').addEventListener('change', e => document.getElementById('bSt').disabled = !e.target.checked);
                bar.addEventListener('submit', e => {
                    if (e.submitter && e.submitter.id === 'bulkLabels') return;      // labels open in a new tab, nothing is changed
                    if (!document.getElementById('bTagOn').checked && !document.getElementById('bStOn').checked && !bar.remarks.value.trim()) { e.preventDefault(); alert('Choose what to change: tag to, status or a remark.'); return; }
                    if (!confirm('Update the selected assets? The people they are tagged to get an email.')) e.preventDefault();
                });
            }
            if (table) table.addEventListener('click', e => {
                const tr = e.target.closest('tr.arow'); if (!tr) return;
                if (e.target.classList.contains('pick')) { sync(); return; }
                if (e.target.closest('a')) return;
                open(tr.dataset.id);
            });

            // ---------- Files ----------
            const fileModal = new bootstrap.Modal(document.getElementById('fileModal'));
            window.showFile = (url, thumb, title, pdf) => {
                document.getElementById('fmTitle').textContent = title;
                document.getElementById('fmOpen').href = url;
                document.getElementById('fmBody').innerHTML = pdf ? `<iframe src="${esc(url.replace('/view', '/preview'))}" style="width:100%;height:75vh;border:0"></iframe>`
                    : `<img src="${esc(thumb || url)}" class="img-fluid" style="max-height:75vh" alt="" onerror="this.outerHTML='<div class=&quot;p-5 text-muted&quot;>Could not show the file here – use Open original.</div>'">`;
                fileModal.show();
            };

            // ---------- Asset details ----------
            const modal = new bootstrap.Modal(document.getElementById('assetModal'));
            let cur = null;
            function open(id) {
                document.getElementById('dmTitle').textContent = id;
                document.getElementById('dmBody').innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span></div>';
                modal.show();
                fetch('gps.php?ajax=detail&id=' + encodeURIComponent(id)).then(r => r.json()).then(d => {
                    if (!d.ok) { document.getElementById('dmBody').innerHTML = '<div class="alert alert-warning mb-0">This asset could not be opened.</div>'; return; }
                    cur = d; render(d);
                }).catch(() => document.getElementById('dmBody').innerHTML = '<div class="alert alert-danger mb-0">Could not load the asset.</div>');
            }
            function render(d, tab) {
                const a = d.a;
                document.getElementById('dmTitle').innerHTML = esc(a.name) + ' ' + pill(a.status, a.status === 'Active' ? 'ok' : 'muted');
                const ph = a.photo ? `<div class="dm-ph" onclick="showFile('${esc(a.photo)}','${esc(a.photo_thumb)}','${esc(a.name)}',false)"><img src="${esc(a.photo_thumb)}" alt="" onerror="this.remove()"></div>` : '<div class="dm-ph" style="cursor:default"><i class="bi bi-image"></i></div>';
                const wa = ADMIN && a.tphone ? `https://api.whatsapp.com/send?phone=91${encodeURIComponent(a.tphone)}&text=${encodeURIComponent(`Dear ${a.tname},\n\nAsset ${a.name} (${a.id}) is tagged to you. Please keep it safe and check it at ${location.origin}/rssi-member/scan-asset.php?asset_id=${a.id}\n\n– RSSI`)}` : null;
                let html = `<div class="dm-head">${ph}<div class="flex-grow-1">
                    <div class="as-mono">${esc(a.id)}</div>
                    <div class="as-sub mb-1">${esc(a.cat_label)} · ${esc(a.type || '')}${a.qty > 1 ? ' · quantity ' + a.qty : ''}</div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">${pill(a.due, a.due_tone)}</div>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <a class="btn btn-light btn-sm" href="scan-asset.php?asset_id=${encodeURIComponent(a.id)}"><i class="bi bi-clipboard-check"></i> Check now</a>
                        ${a.bill ? `<button class="btn btn-light btn-sm" onclick="showFile('${esc(a.bill)}','${esc(a.bill_thumb)}','Bill – ${esc(a.name)}',${a.bill_pdf})"><i class="bi bi-receipt"></i> Bill</button>` : ''}
                        <button class="btn btn-light btn-sm" id="qrBtn"><i class="bi bi-qr-code"></i> QR label</button>
                        ${wa ? `<a class="btn btn-light btn-sm" target="_blank" rel="noopener" href="${wa}"><i class="bi bi-whatsapp"></i></a>` : ''}
                        ${ADMIN && a.temail ? `<button class="btn btn-light btn-sm" id="mailBtn" title="Email ${esc(a.tname)}"><i class="bi bi-envelope"></i></button>` : ''}
                        <a class="btn btn-light btn-sm" href="gps_history.php?assetid=${encodeURIComponent(a.id)}"><i class="bi bi-clock-history"></i> Full history</a>
                    </div></div></div>
                    <div id="qrBox" class="dm-box text-center" style="display:none"></div>
                    <div class="dm-tabs"><button class="dm-tab on" data-t="ov">Overview</button><button class="dm-tab" data-t="ck">Checks (${d.vers.length})</button><button class="dm-tab" data-t="hi">Changes</button>${ADMIN ? '<button class="dm-tab" data-t="ed"><i class="bi bi-pencil"></i> Edit</button>' : ''}</div>`;
                const kv = rows => '<div class="kv">' + rows.filter(r => r[1]).map(r => `<span class="k">${r[0]}</span><span>${r[1]}</span>`).join('') + '</div>';
                html += `<div class="dm-pane on" data-p="ov">` + kv([
                    ['Tagged to', a.tag ? `${esc(a.tname || a.tag)} <span class="as-sub">${esc(a.tag)}</span>` : '<span class="as-sub">Not tagged</span>'], ['Location', esc(a.loc_name || '—')],
                    ['Issued by', esc(a.iname || a.by || '')], ['Unit cost', ADMIN ? esc(a.cost_label) : ''], ['Purchase date', esc(a.pdate_label)], ['Remarks', esc(a.remarks).replace(/\n/g, '<br>')],
                    ['Added', esc(a.added)], ['Last change', esc(a.updated || '')]]) +
                    (d.links.length ? '<div class="dm-box"><h6>Linked assets</h6>' + d.links.map(l => `<div class="d-flex justify-content-between py-1"><a href="#" data-go="${esc(l.id)}">${esc(l.name)} <span class="as-mono as-sub">${esc(l.id)}</span></a><span class="as-sub">${esc(l.tname || '')} ${pill(l.status, l.status === 'Active' ? 'ok' : 'muted')}</span></div>`).join('') + '</div>' : '') + '</div>';
                html += `<div class="dm-pane" data-p="ck">` + (d.vers.length ? '<ul class="tl">' + d.vers.map(v => `<li><div>${pill(v.label, v.tone)} <span class="w">${esc(v.on)} · ${esc(v.by)}</span></div>${v.note ? `<div class="mt-1">${esc(v.note)}</div>` : ''}<div class="w mt-1">${esc(v.review)}</div></li>`).join('') + '</ul>' : '<div class="rm-empty py-4"><i class="bi bi-clipboard"></i>Never checked.</div>') + '</div>';
                html += `<div class="dm-pane" data-p="hi">` + (d.hist.length ? '<ul class="tl">' + d.hist.map(x => `<li><div><b>${esc(x.label)}</b> <span class="w">${esc(x.on)} · ${esc(x.by)}</span></div>${x.lines.map(l => `<div class="w" style="color:#374151">${esc(l)}</div>`).join('')}</li>`).join('') + '</ul>' : '<div class="as-sub">No changes recorded.</div>') + '</div>';
                if (ADMIN) {
                    const o = (v, opts) => opts.map(x => `<option value="${esc(x[0])}" ${String(v) === String(x[0]) ? 'selected' : ''}>${esc(x[1])}</option>`).join('');
                    html += `<div class="dm-pane ef" data-p="ed"><form id="editForm" enctype="multipart/form-data"><input type="hidden" name="action" value="edit"><input type="hidden" name="itemid" value="${esc(a.id)}">
                        <div class="row g-2">
                        <div class="col-md-8"><label class="form-label">Name</label><input name="itemname" class="form-control form-control-sm" value="${esc(a.name)}" required></div>
                        <div class="col-md-4"><label class="form-label">Quantity</label><input type="number" min="1" name="quantity" class="form-control form-control-sm" value="${a.qty}"></div>
                        <div class="col-md-4"><label class="form-label">Type</label><select name="itemtype" class="form-select form-select-sm">${o(a.type, [['Purchased', 'Purchased'], ['Donation', 'Donation']])}</select></div>
                        <div class="col-md-4"><label class="form-label">Category</label><select name="asset_category" class="form-select form-select-sm">${o(a.cat, [['fixed', 'Fixed asset'], ['consumable', 'Consumable']])}</select></div>
                        <div class="col-md-4"><label class="form-label">Status</label><select name="asset_status" class="form-select form-select-sm">${o(a.status, [['Active', 'Active'], ['Inactive', 'Inactive']])}</select></div>
                        <div class="col-md-4"><label class="form-label">Unit cost</label><input type="number" step="0.01" min="0" name="unit_cost" class="form-control form-control-sm" value="${esc(a.cost ?? '')}"></div>
                        <div class="col-md-4"><label class="form-label">Purchase date</label><input type="date" name="purchase_date" class="form-control form-control-sm" value="${esc(a.pdate || '')}"></div>
                        <div class="col-md-4"><label class="form-label">Location</label><select name="location" class="form-select form-select-sm"><option value="">—</option>${o(a.loc, LOCS.map(l => [l.id, l.name]))}</select></div>
                        <div class="col-md-6"><label class="form-label">Tagged to</label><select name="taggedto" id="eTag">${a.tag ? `<option value="${esc(a.tag)}" selected>${esc((a.tname || a.tag) + ' - ' + a.tag)}</option>` : ''}</select></div>
                        <div class="col-md-6"><label class="form-label">Issued by</label><select name="collectedby" id="eBy">${a.by ? `<option value="${esc(a.by)}" selected>${esc((a.iname || a.by) + ' - ' + a.by)}</option>` : ''}</select></div>
                        <div class="col-12"><label class="form-label">Linked assets</label><select id="eLinks" multiple>${d.links.map(l => `<option value="${esc(l.id)}" selected>${esc(l.name + ' (' + l.id + ')')}</option>`).join('')}</select></div>
                        <div class="col-12"><label class="form-label">Remarks</label><textarea name="remarks" rows="2" class="form-control form-control-sm">${esc(a.remarks)}</textarea></div>
                        <div class="col-md-6"><label class="form-label">${a.photo ? 'Replace photo' : 'Add photo'}</label><input type="file" name="asset_photo" class="form-control form-control-sm" accept="image/*" onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this)"></div>
                        <div class="col-md-6"><label class="form-label">${a.bill ? 'Replace bill' : 'Add bill'}</label><input type="file" name="purchase_bill" class="form-control form-control-sm" accept=".pdf,image/*"></div>
                        </div><div class="d-flex justify-content-end gap-2 mt-3"><span class="as-sub align-self-center" id="eMsg"></span><button class="btn btn-primary btn-sm" type="submit" id="eGo">Save changes</button></div></form></div>`;
                }
                document.getElementById('dmBody').innerHTML = html;
                const body = document.getElementById('dmBody');
                body.querySelectorAll('.dm-tab').forEach(t => t.onclick = () => { body.querySelectorAll('.dm-tab').forEach(x => x.classList.toggle('on', x === t)); body.querySelectorAll('.dm-pane').forEach(p => p.classList.toggle('on', p.dataset.p === t.dataset.t)); });
                body.querySelectorAll('[data-go]').forEach(x => x.onclick = e => { e.preventDefault(); open(x.dataset.go); });
                document.getElementById('qrBtn').onclick = () => {
                    const box = document.getElementById('qrBox');
                    if (box.style.display === 'block') { box.style.display = 'none'; return; }
                    box.style.display = 'block';
                    box.innerHTML = `<div id="printLabel" style="display:inline-block;padding:8px 14px;border:1px dashed #cbd5e1;border-radius:10px;background:#fff"><div id="qrCode" style="display:inline-block"></div><div style="font-weight:700;font-size:13px;margin-top:4px">${esc(a.name)}</div><div class="as-mono">${esc(a.id)}</div><div style="font-size:11px;color:#64748b">RSSI · scan to check</div></div><div class="mt-2"><a class="btn btn-light btn-sm" target="_blank" href="gps_labels.php?ids=${encodeURIComponent(a.id)}"><i class="bi bi-printer"></i> Print label</a></div>`;
                    if (window.qrcode) { const q = qrcode(0, 'M'); q.addData(location.origin + '/rssi-member/scan-asset.php?asset_id=' + encodeURIComponent(a.id)); q.make(); document.getElementById('qrCode').innerHTML = q.createSvgTag({ cellSize: 4, margin: 2 }); }
                };
                const mb = document.getElementById('mailBtn');
                if (mb) mb.onclick = () => {
                    const f = new FormData();
                    f.append('template', 'gps');
                    Object.entries({ itemname: a.name, itemid: a.id, quantity: a.qty, taggedto: a.tag, tfullname: a.tname, collectedby: a.by, ifullname: a.iname }).forEach(([k, v]) => f.append(`data[${k}]`, v ?? ''));
                    f.append('email', a.temail);
                    mb.disabled = true;
                    fetch('mailer.php', { method: 'POST', body: f }).then(() => { mb.innerHTML = '<i class="bi bi-check2"></i> Sent'; }).catch(() => { mb.disabled = false; alert('Could not send the email.'); });
                };
                if (ADMIN) {
                    person('#eTag', '#assetModal'); person('#eBy', '#assetModal');
                    $('#eLinks').select2({ width: '100%', dropdownParent: $('#assetModal'), placeholder: 'Search assets to link', minimumInputLength: 1,
                        ajax: { url: 'gps.php', dataType: 'json', delay: 250, data: p => ({ ajax: 'assets', q: p.term, exclude: a.id }), processResults: d => ({ results: d }) } });
                    document.getElementById('editForm').addEventListener('submit', e => {
                        e.preventDefault();
                        const f = new FormData(e.target);
                        f.append('linked_assets', JSON.stringify($('#eLinks').val() || []));
                        const b = document.getElementById('eGo'); b.disabled = true; b.textContent = 'Saving…';
                        fetch('gps.php', { method: 'POST', body: f }).then(r => r.json()).then(x => {
                            b.disabled = false; b.textContent = 'Save changes';
                            document.getElementById('eMsg').textContent = x.msg || '';
                            if (x.ok) { fetch('gps.php?ajax=detail&id=' + encodeURIComponent(a.id)).then(r => r.json()).then(d2 => { cur = d2; render(d2); }); needReload = true; }
                        }).catch(() => { b.disabled = false; b.textContent = 'Save changes'; alert('Could not save.'); });
                    });
                }
            }
            let needReload = false;
            document.getElementById('assetModal').addEventListener('hidden.bs.modal', () => { if (needReload) location.reload(); });
            const want = new URLSearchParams(location.search).get('open');
            if (want) open(want);
        })();
    </script>
</body>

</html>
