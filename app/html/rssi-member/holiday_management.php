<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/ui_util.php");
include("../../util/ui_calendar.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$is_admin = ($role == 'Admin');

/* =========================================================
   HELPERS
   ========================================================= */
function normalise_date($raw)
{
    $raw = trim($raw);
    if ($raw === '') return null;
    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'm/d/Y', 'Y/m/d'] as $fmt) {
        $d = DateTime::createFromFormat($fmt, $raw);
        if ($d && $d->format($fmt) === $raw) return $d->format('Y-m-d');
    }
    $ts = strtotime($raw);
    return $ts ? date('Y-m-d', $ts) : null;
}

function bool_from_csv($v)
{
    $v = strtolower(trim((string)$v));
    return in_array($v, ['1', 'true', 'yes', 'y', 't'], true);
}

/* =========================================================
   TEMPLATE DOWNLOAD
   ========================================================= */
if (isset($_GET['download_template']) && $_GET['download_template'] === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="holiday_import_template.csv"');

    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF"); // UTF-8 BOM

    // Header row
    fputcsv($out, ['holiday_name', 'holiday_date', 'is_flexi', 'is_public', 'location_id']);

    // Sample rows (clearly marked so users know to replace them)
    fputcsv($out, ['New Year\'s Day',    '2024-01-01', 'FALSE', 'TRUE',  '1']);
    fputcsv($out, ['Republic Day',       '2024-01-26', 'FALSE', 'TRUE',  '1']);
    fputcsv($out, ['Holi',               '2024-03-25', 'FALSE', 'TRUE',  '1']);
    fputcsv($out, ['Diwali',             '2024-11-01', 'FALSE', 'TRUE',  '1']);
    fputcsv($out, ['Optional Holiday',   '2024-12-24', 'TRUE',  'FALSE', '2']);

    fclose($out);
    exit;
}

/* =========================================================
   EXPORT CSV
   ========================================================= */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $loc_filter = isset($_GET['filter_location']) ? (int)$_GET['filter_location'] : 0;
    $year       = isset($_GET['filter_year'])     ? (int)$_GET['filter_year']     : 0;
    $type       = $_GET['filter_type'] ?? '';

    $sql = "SELECT h.id, h.holiday_name, h.holiday_date, h.is_flexi, h.is_public,
                   h.location, ol.name AS location_name
            FROM holidays h
            LEFT JOIN office_locations ol ON ol.id = h.location
            WHERE 1=1";
    $params = [];
    if ($loc_filter > 0) {
        $sql .= " AND h.location = $" . (count($params) + 1);
        $params[] = $loc_filter;
    }
    if ($year > 0) {
        $sql .= " AND EXTRACT(YEAR FROM h.holiday_date) = $" . (count($params) + 1);
        $params[] = $year;
    }
    if ($type === 'flexi')   $sql .= " AND h.is_flexi = true";
    if ($type === 'public')  $sql .= " AND h.is_public = true AND h.is_flexi = false";
    if ($type === 'regular') $sql .= " AND h.is_public = false AND h.is_flexi = false";
    $sql .= " ORDER BY h.holiday_date ASC";

    $res = !empty($params) ? pg_query_params($con, $sql, $params) : pg_query($con, $sql);
    $rows = $res ? pg_fetch_all($res) : [];

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="holidays_' . date('Ymd_His') . '.csv"');

    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");
    fputcsv($out, ['id', 'holiday_name', 'holiday_date', 'is_flexi', 'is_public', 'location_id', 'location_name']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'],
            $r['holiday_name'],
            $r['holiday_date'],
            ($r['is_flexi']  === 't' ? 'TRUE' : 'FALSE'),
            ($r['is_public'] === 't' ? 'TRUE' : 'FALSE'),
            $r['location'],
            $r['location_name'],
        ]);
    }
    fclose($out);
    exit;
}

/* =========================================================
   DELETE
   ========================================================= */
if (isset($_GET['delete']) && $is_admin) {
    $del_id = (int)$_GET['delete'];
    $r = pg_query_params($con, "DELETE FROM holidays WHERE id = $1", [$del_id]);
    if ($r) {
        $_SESSION['success_message'] = "Holiday #$del_id deleted.";
    } else {
        $_SESSION['error_message'] = "Delete failed: " . pg_last_error($con);
    }
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    parse_str($qs, $qp);
    unset($qp['delete']);
    header("Location: holiday_management.php" . ($qp ? '?' . http_build_query($qp) : ''));
    exit;
}

/* =========================================================
   IMPORT CSV
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'import_csv') {
    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $_SESSION['error_message'] = "Upload failed (no file or error).";
        header("Location: holiday_management.php");
        exit;
    }

    $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
    if (!$fh) {
        $_SESSION['error_message'] = "Could not open uploaded file.";
        header("Location: holiday_management.php");
        exit;
    }

    // Detect & skip header
    $first = fgetcsv($fh);
    $has_header = false;
    if ($first) {
        $joined = strtolower(implode(',', $first));
        if (strpos($joined, 'holiday_name') !== false || strpos($joined, 'holiday_date') !== false) {
            $has_header = true;
        }
    }
    if (!$has_header && $first) {
        rewind($fh); // first row was data
    }

    $inserted = 0;
    $skipped  = 0;
    $errors   = [];

    pg_query($con, "BEGIN");
    try {
        while (($row = fgetcsv($fh)) !== false) {
            // Skip blank lines
            if (count($row) === 1 && trim($row[0]) === '') continue;

            // Accept either 5 or 6 columns (id at start is optional)
            if (count($row) >= 6 && is_numeric(trim($row[0]))) {
                $offset = 1; // has id column
            } else {
                $offset = 0;
            }
            if (count($row) < $offset + 5) {
                $skipped++;
                $errors[] = "Not enough columns: " . implode(',', $row);
                continue;
            }

            $name     = trim($row[$offset + 0] ?? '');
            $dateRaw  = trim($row[$offset + 1] ?? '');
            $isFlexi  = bool_from_csv($row[$offset + 2] ?? '');
            $isPublic = bool_from_csv($row[$offset + 3] ?? '');
            $location = (int)($row[$offset + 4] ?? 0);

            $date = normalise_date($dateRaw);
            if ($name === '' || $date === null || $location <= 0) {
                $errors[] = "Skipped: '$name' / '$dateRaw' / loc=$location";
                $skipped++;
                continue;
            }

            $res = pg_query_params(
                $con,
                "INSERT INTO holidays (holiday_name, holiday_date, is_flexi, is_public, location)
                 VALUES ($1, $2, $3, $4, $5)",
                [$name, $date, $isFlexi ? 'true' : 'false', $isPublic ? 'true' : 'false', $location]
            );
            if ($res) $inserted++;
            else {
                $errors[] = pg_last_error($con);
                $skipped++;
            }
        }
        pg_query($con, "COMMIT");
        $msg = "Imported $inserted row(s).";
        if ($skipped > 0) $msg .= " Skipped $skipped.";
        $_SESSION['success_message'] = $msg;
        if (!empty($errors)) {
            $_SESSION['error_message'] = "Warnings: " . implode(' | ', array_slice($errors, 0, 5));
        }
    } catch (Exception $e) {
        pg_query($con, "ROLLBACK");
        $_SESSION['error_message'] = "Import failed: " . $e->getMessage();
    }
    fclose($fh);
    header("Location: holiday_management.php");
    exit;
}

/* =========================================================
   ADD SINGLE HOLIDAY
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'add_holiday') {
    $name     = trim((string)($_POST['holiday_name'] ?? ''));   // saved with a parameter, so no escaping (it used to double the apostrophes)
    $dateRaw  = $_POST['holiday_date'] ?? '';
    $isFlexi  = isset($_POST['is_flexi'])  ? 'true' : 'false';
    $isPublic = isset($_POST['is_public']) ? 'true' : 'false';
    $location = (int)($_POST['location'] ?? 0);

    $date = normalise_date($dateRaw);

    if ($name === '' || !$date || $location <= 0) {
        $_SESSION['error_message'] = "Please fill all fields correctly.";
    } else {
        $editId = (int)($_POST['id'] ?? 0);
        $res = $editId
            ? pg_query_params($con, "UPDATE holidays SET holiday_name = $1, holiday_date = $2, is_flexi = $3, is_public = $4, location = $5 WHERE id = $6", [$name, $date, $isFlexi, $isPublic, $location, $editId])
            : pg_query_params($con, "INSERT INTO holidays (holiday_name, holiday_date, is_flexi, is_public, location) VALUES ($1, $2, $3, $4, $5)", [$name, $date, $isFlexi, $isPublic, $location]);
        if ($res) {
            $_SESSION['success_message'] = $editId ? "Holiday '$name' saved." : "Holiday '$name' added on " . date('d M Y', strtotime($date)) . ".";
        } else {
            $_SESSION['error_message'] = "Insert failed: " . pg_last_error($con);
        }
    }
    header("Location: holiday_management.php");
    exit;
}

/* =========================================================
   CALENDAR FEED
   ========================================================= */
if (($_GET['action'] ?? '') === 'events') {
    header('Content-Type: application/json');
    $from = normalise_date($_GET['from'] ?? '') ?: date('Y-m-01');
    $to = normalise_date($_GET['to'] ?? '') ?: date('Y-m-t');
    $loc = (int)($_GET['loc'] ?? 0);
    $sql = "SELECT h.id, h.holiday_name, h.holiday_date, h.is_flexi, h.is_public, h.location, ol.name AS location_name
            FROM holidays h LEFT JOIN office_locations ol ON ol.id::text = h.location::text
            WHERE h.holiday_date BETWEEN $1 AND $2" . ($loc ? " AND h.location::text = $3" : '') . " ORDER BY h.holiday_date";
    $r = pg_query_params($con, $sql, $loc ? [$from, $to, (string)$loc] : [$from, $to]);
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) {
        $type = $row['is_flexi'] === 't' ? 'flexi' : ($row['is_public'] === 't' ? 'public' : 'regular');
        $out[] = ['id' => (int)$row['id'], 'date' => $row['holiday_date'], 'time' => '', 'title' => $row['holiday_name'], 'sub' => $row['location_name'] ?: 'All locations',
            'kind' => ['public' => 'bad', 'flexi' => 'wait', 'regular' => 'info'][$type], 'type' => $type,
            'name' => $row['holiday_name'], 'location' => $row['location'], 'is_flexi' => $row['is_flexi'] === 't', 'is_public' => $row['is_public'] === 't'];
    }
    echo json_encode($out);
    exit;
}

/* =========================================================
   PAGE DATA
   ========================================================= */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$view = ($_GET['view'] ?? '') === 'list' ? 'list' : 'calendar';
$filter_location = isset($_GET['filter_location']) ? (int)$_GET['filter_location'] : 0;
$filter_year = isset($_GET['filter_year']) ? (int)$_GET['filter_year'] : (int)date('Y');
$filter_type = in_array($_GET['filter_type'] ?? '', ['flexi', 'public', 'regular'], true) ? $_GET['filter_type'] : '';
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$years = array_map('intval', pg_fetch_all_columns(pg_query($con, "SELECT DISTINCT EXTRACT(YEAR FROM holiday_date)::int FROM holidays ORDER BY 1 DESC")) ?: []);
$years = array_values(array_unique(array_merge($years, [(int)date('Y') + 1, (int)date('Y'), $filter_year])));
rsort($years);

$sql = "SELECT h.*, ol.name AS location_name FROM holidays h LEFT JOIN office_locations ol ON ol.id::text = h.location::text WHERE EXTRACT(YEAR FROM h.holiday_date) = $1";
$params = [$filter_year];
if ($filter_location > 0) { $params[] = (string)$filter_location; $sql .= " AND h.location::text = $" . count($params); }
if ($filter_type === 'flexi') $sql .= " AND h.is_flexi = true";
if ($filter_type === 'public') $sql .= " AND h.is_public = true AND h.is_flexi = false";
if ($filter_type === 'regular') $sql .= " AND h.is_public = false AND h.is_flexi = false";
$holidays = pg_fetch_all(pg_query_params($con, $sql . " ORDER BY h.holiday_date", $params)) ?: [];
$next = pg_fetch_all(pg_query($con, "SELECT h.holiday_name, h.holiday_date, ol.name AS location_name FROM holidays h LEFT JOIN office_locations ol ON ol.id::text = h.location::text WHERE h.holiday_date >= CURRENT_DATE ORDER BY h.holiday_date LIMIT 5")) ?: [];
$cnt = ['all' => count($holidays), 'public' => 0, 'flexi' => 0, 'regular' => 0];
foreach ($holidays as $x) $cnt[$x['is_flexi'] === 't' ? 'flexi' : ($x['is_public'] === 't' ? 'public' : 'regular')]++;
$ok = $_SESSION['success_message'] ?? null; $bad = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);
$qs = fn($o) => 'holiday_management.php?' . http_build_query(array_filter(array_merge(['view' => $view, 'filter_year' => $filter_year, 'filter_location' => $filter_location ?: null, 'filter_type' => $filter_type ?: null], $o), fn($v) => $v !== null && $v !== ''));
$typeOf = fn($x) => $x['is_flexi'] === 't' ? ['Flexi', 'wait'] : ($x['is_public'] === 't' ? ['Public', 'bad'] : ['Regular', 'info']);
?>
<!doctype html>
<html lang="en">

<head>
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
    <?= ui_css() ?>
    <?= ui_cal_css() ?>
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
            <?= ui_nav('schedule', 'holiday_management.php') ?>
            <?php if ($ok): ?><div class="alert alert-success alert-dismissible fade show"><?= $h($ok) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($bad): ?><div class="alert alert-warning alert-dismissible fade show"><?= $h($bad) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="<?= $h($qs(['view' => 'calendar'])) ?>" class="<?= $view === 'calendar' ? 'on' : '' ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                    <a href="<?= $h($qs(['view' => 'list'])) ?>" class="<?= $view === 'list' ? 'on' : '' ?>"><i class="bi bi-list-ul"></i> List<span class="cnt"><?= $cnt['all'] ?></span></a>
                    <span class="ms-auto d-flex align-items-center gap-2 py-2">
                        <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#impModal"><i class="bi bi-upload"></i> Import CSV</button>
                        <a class="btn btn-sm btn-light" href="<?= $h($qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i> Export</a>
                        <button type="button" class="btn btn-sm btn-primary js-add"><i class="bi bi-plus-lg"></i> Add holiday</button>
                    </span>
                </div>

                <?php if ($view === 'calendar'): ?>
                    <?php
                    $side = '<div class="side-box"><h6>Location</h6><select class="form-select form-select-sm" id="calLoc"><option value="">All locations</option>'
                        . implode('', array_map(fn($l) => '<option value="' . (int)$l['id'] . '">' . $h($l['name']) . '</option>', $locations)) . '</select></div>'
                        . '<div class="side-box"><h6>Coming up</h6>' . ($next ? implode('', array_map(fn($n) => '<div class="stat"><span>' . $h($n['holiday_name']) . '<div class="ui-sub">' . $h($n['location_name'] ?: 'All locations') . '</div></span><b>' . $h(date('d M', strtotime($n['holiday_date']))) . '</b></div>', $next)) : '<div class="ui-sub">No holidays coming up.</div>') . '</div>';
                    echo ui_cal_html(['add' => 'Add holiday', 'side' => $side, 'legend' => [['bad', 'Public holiday'], ['wait', 'Flexi holiday'], ['info', 'Regular holiday']], 'hint' => 'Click a holiday to change it. Click an empty day to add one.']);
                    ?>
                <?php else: ?>
                    <form method="get" class="ui-bar">
                        <input type="hidden" name="view" value="list">
                        <div><label class="form-label">Year</label><select name="filter_year" class="form-select form-select-sm" onchange="this.form.submit()"><?php foreach ($years as $y): ?><option <?= $y === $filter_year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label">Location</label><select name="filter_location" class="form-select form-select-sm" onchange="this.form.submit()"><option value="0">All</option><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)$l['id'] === $filter_location ? 'selected' : '' ?>><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label">Type</label><select name="filter_type" class="form-select form-select-sm" onchange="this.form.submit()"><option value="">All (<?= $cnt['all'] ?>)</option><option value="public" <?= $filter_type === 'public' ? 'selected' : '' ?>>Public</option><option value="flexi" <?= $filter_type === 'flexi' ? 'selected' : '' ?>>Flexi</option><option value="regular" <?= $filter_type === 'regular' ? 'selected' : '' ?>>Regular</option></select></div>
                        <div class="input-group input-group-sm ms-auto" style="max-width:240px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Find a holiday"></div>
                    </form>
                    <?php if (!$holidays): ?><div class="rm-empty py-5"><i class="bi bi-balloon"></i>No holidays for these filters.</div><?php else: ?>
                        <div class="table-responsive"><table class="ui-t" id="tbl">
                            <thead><tr><th>Date</th><th>Holiday</th><th>Location</th><th>Type</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($holidays as $x): [$tl, $tc] = $typeOf($x); $past = $x['holiday_date'] < date('Y-m-d'); ?>
                                    <tr data-q="<?= $h(strtolower($x['holiday_name'] . ' ' . $x['location_name'])) ?>" style="<?= $past ? 'opacity:.6' : '' ?>">
                                        <td style="white-space:nowrap"><b><?= date('d M Y', strtotime($x['holiday_date'])) ?></b><div class="ui-sub"><?= date('l', strtotime($x['holiday_date'])) ?></div></td>
                                        <td><?= $h($x['holiday_name']) ?></td>
                                        <td><?= $h($x['location_name'] ?: 'All locations') ?></td>
                                        <td><span class="rm-pill <?= $tc ?>"><?= $tl ?></span></td>
                                        <td class="text-end" style="white-space:nowrap">
                                            <button type="button" class="btn btn-sm btn-light js-edit" data-x="<?= $h(json_encode(['id' => (int)$x['id'], 'name' => $x['holiday_name'], 'date' => $x['holiday_date'], 'location' => $x['location'], 'is_flexi' => $x['is_flexi'] === 't', 'is_public' => $x['is_public'] === 't'])) ?>" title="Edit"><i class="bi bi-pencil"></i></button>
                                            <?php if ($is_admin): ?><a class="btn btn-sm btn-light text-danger" href="<?= $h($qs(['delete' => (int)$x['id']])) ?>" onclick="return confirm('Delete <?= $h(addslashes($x['holiday_name'])) ?>?')" title="Delete"><i class="bi bi-trash"></i></a><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                        <div class="rm-empty py-4" id="noHit" hidden>Nothing matches.</div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div class="modal fade" id="hModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" autocomplete="off">
                <input type="hidden" name="form-type" value="add_holiday"><input type="hidden" name="id" id="hId">
                <div class="modal-header"><h5 class="modal-title" id="hTitle">Add holiday</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-semibold" for="hName">Holiday name *</label><input name="holiday_name" id="hName" class="form-control" required maxlength="120" placeholder="e.g. Holi"></div>
                    <div class="row g-2 mb-2">
                        <div class="col-6"><label class="form-label small fw-semibold" for="hDate">Date *</label><input type="date" name="holiday_date" id="hDate" class="form-control" required></div>
                        <div class="col-6"><label class="form-label small fw-semibold" for="hLoc">Location *</label><select name="location" id="hLoc" class="form-select" required><option value="">Choose</option><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>"><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                    </div>
                    <label class="form-label small fw-semibold">Type</label>
                    <div class="d-flex gap-3">
                        <label class="form-check"><input class="form-check-input" type="checkbox" name="is_public" id="hPub"> Public holiday</label>
                        <label class="form-check"><input class="form-check-input" type="checkbox" name="is_flexi" id="hFlexi"> Flexi (optional)</label>
                    </div>
                    <div class="ui-sub">Leave both unticked for a regular centre holiday.</div>
                </div>
                <div class="modal-footer">
                    <?php if ($is_admin): ?><a class="btn btn-outline-danger me-auto" id="hDel" hidden>Delete</a><?php endif; ?>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="hSave">Save</button>
                </div>
            </form>
        </div>
    </div>
    <div class="modal fade" id="impModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" enctype="multipart/form-data" class="modal-content">
                <input type="hidden" name="form-type" value="import_csv">
                <div class="modal-header"><h5 class="modal-title">Import holidays from CSV</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <ol class="small ps-3">
                        <li>Download the <a href="holiday_management.php?download_template=1">template</a>.</li>
                        <li>Columns: <code>holiday_name, holiday_date, is_flexi, is_public, location_id</code>. Location IDs: <?= $h(implode(', ', array_map(fn($l) => $l['id'] . ' = ' . $l['name'], $locations))) ?>.</li>
                        <li>Upload it here. Rows without a name, date or location are skipped.</li>
                    </ol>
                    <input type="file" name="csv_file" accept=".csv" class="form-control" required>
                    <div class="mt-3" id="impPrev"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Import</button></div>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?= ui_cal_js() ?>
    <script>
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const modal = new bootstrap.Modal('#hModal');
        function openH(x, date) {
            document.getElementById('hTitle').textContent = x ? 'Edit holiday' : 'Add holiday';
            document.getElementById('hId').value = x ? x.id : '';
            document.getElementById('hName').value = x ? x.name : '';
            document.getElementById('hDate').value = x ? x.date : (date || '');
            document.getElementById('hLoc').value = x ? (x.location || '') : (document.getElementById('calLoc') ? document.getElementById('calLoc').value : '');
            document.getElementById('hPub').checked = x ? x.is_public : false;
            document.getElementById('hFlexi').checked = x ? x.is_flexi : false;
            const del = document.getElementById('hDel'); if (del) { del.hidden = !x; if (x) { del.href = 'holiday_management.php?delete=' + x.id + '&view=<?= $h($view) ?>'; del.onclick = () => confirm('Delete ' + x.name + '?'); } }
            modal.show(); setTimeout(() => document.getElementById('hName').focus(), 300);
        }
        document.querySelectorAll('.js-add').forEach(b => b.onclick = () => openH(null));
        document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => openH(JSON.parse(b.dataset.x)));
        // CSV preview of the first rows before importing
        document.querySelector('#impModal input[type=file]').addEventListener('change', e => {
            const f = e.target.files[0], box = document.getElementById('impPrev'); box.innerHTML = '';
            if (!f) return;
            f.text().then(t => {
                const rows = t.replace(/^\uFEFF/, '').split(/\r?\n/).filter(Boolean).map(l => l.split(','));
                box.innerHTML = `<div class="ui-sub mb-1">${rows.length} line(s) in the file. First rows:</div><div class="table-responsive"><table class="ui-t">${rows.slice(0, 6).map((r, i) => `<tr>${r.map(c => `<${i ? 'td' : 'th'}>${esc(c.replace(/^"|"$/g, ''))}</${i ? 'td' : 'th'}>`).join('')}</tr>`).join('')}</table></div>`;
            });
        });
        (function () {
            const q = document.getElementById('q'); if (!q) return;
            const rows = [...document.querySelectorAll('#tbl tbody tr')];
            q.addEventListener('input', () => { const t = q.value.trim().toLowerCase(); let n = 0; rows.forEach(r => { r.hidden = !!t && !r.dataset.q.includes(t); n += !r.hidden; }); document.getElementById('noHit').hidden = n > 0; });
        })();
        <?php if ($view === 'calendar'): ?>
        UICal.init({
            load: (from, to) => fetch('holiday_management.php?action=events&from=' + from + '&to=' + to + '&loc=' + (document.getElementById('calLoc').value || '')).then(r => r.json()),
            onEvent: e => openH({ id: e.id, name: e.name, date: e.date, location: e.location, is_flexi: e.is_flexi, is_public: e.is_public }),
            onDay: d => openH(null, d),
            onAdd: () => openH(null),
            summary: ev => { const c = t => ev.filter(e => e.type === t).length; return `<div class="stat"><span>Public</span><b>${c('public')}</b></div><div class="stat"><span>Flexi</span><b>${c('flexi')}</b></div><div class="stat"><span>Regular</span><b>${c('regular')}</b></div>`; }
        });
        document.getElementById('calLoc').onchange = () => UICal.reload();
        <?php endif; ?>
    </script>
</body>

</html>
