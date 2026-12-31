<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/fee_ledger.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

// ---------- On-time day per month (Admin) – migrations/fee_ontime_days.sql ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_ontime') {
    header('Content-Type: application/json');
    if (($role ?? '') !== 'Admin') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Only Admin can change the on-time day.']);
        exit;
    }
    $t = pg_query($con, "SELECT to_regclass('fee_ontime_days') IS NOT NULL");
    if (!$t || pg_fetch_result($t, 0, 0) !== 't') {
        echo json_encode(['ok' => false, 'message' => 'Please run migrations/fee_ontime_days.sql first.']);
        exit;
    }
    pg_query($con, 'BEGIN');
    $ok = true;
    foreach ((array)($_POST['day'] ?? []) as $ym => $v) {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)$ym)) continue;
        $v = trim((string)$v);
        if ($v === '') {
            $ok = $ok && pg_query_params($con, "DELETE FROM fee_ontime_days WHERE ym = $1", [$ym]);
            continue;
        }
        if (!ctype_digit($v) || (int)$v < 1 || (int)$v > 28) {
            pg_query($con, 'ROLLBACK');
            echo json_encode(['ok' => false, 'message' => 'The on-time day must be a number from 1 to 28 (' . date('F Y', strtotime($ym . '-01')) . ').']);
            exit;
        }
        $ok = $ok && pg_query_params($con, "INSERT INTO fee_ontime_days (ym, day, updated_by, updated_at) VALUES ($1, $2, $3, NOW())
                                            ON CONFLICT (ym) DO UPDATE SET day = EXCLUDED.day, updated_by = EXCLUDED.updated_by, updated_at = NOW()",
                                       [$ym, (int)$v, (string)$associatenumber]);
    }
    pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    echo json_encode(['ok' => (bool)$ok, 'message' => $ok ? 'Saved.' : 'Could not save. Please try again.']);
    exit;
}

// ---------- Filters ----------
$asList = function ($v) {
    if (is_array($v)) return array_values(array_filter(array_map('strval', $v), fn($x) => $x !== ''));
    return ($v === null || $v === '') ? [] : [(string)$v];
};
$status = ($_GET['status'] ?? 'Active') === 'Inactive' ? 'Inactive' : 'Active';
$monthYear = $_GET['month_year'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthYear)) $monthYear = date('Y-m');
$category = $asList($_GET['category'] ?? []);
$class = $asList($_GET['class'] ?? []);
$studentIds = $asList($_GET['student_ids'] ?? []);
$location = (string)($_GET['location'] ?? '');

list($year, $monthNumber) = explode('-', $monthYear);
$month = date('F', strtotime("$year-$monthNumber-01"));
$firstDayOfMonth = "$year-$monthNumber-01";
$selYm = "$year-$monthNumber";
// payment habit: last 6 months (default), or 12 = the academic year so far; the export follows it.
// The choice is remembered for this user (cookie, 1 year), so the page opens the same way until they change it.
$habitCookie = 'fc_habit_' . preg_replace('/[^A-Za-z0-9]/', '', (string)$associatenumber);
if (in_array($_GET['habit'] ?? '', ['6', '12'], true)) {
    $habitWin = (int)$_GET['habit'];
    if (($_COOKIE[$habitCookie] ?? '') !== (string)$habitWin && !headers_sent()) setcookie($habitCookie, (string)$habitWin, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
} else {
    $habitWin = ($_COOKIE[$habitCookie] ?? '') === '12' ? 12 : 6;
}
[$hwY, $hwM] = array_map('intval', explode('-', $selYm));
$habitText = $habitWin === 12
    ? 'April ' . ($hwM >= 4 ? $hwY : $hwY - 1) . ' to ' . date('F Y', strtotime($selYm . '-01')) . ' (this academic year)'
    : 'the last 6 months up to ' . date('F Y', strtotime($selYm . '-01'));
$habitLink = function ($n) {
    $qs = $_GET;
    $qs['habit'] = $n;   // always explicit, so choosing 6 is remembered too
    return 'fee_collection.php' . ($qs ? '?' . http_build_query($qs) : '');
};

$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];

$hasFilters = !empty($class) || !empty($studentIds) || !empty($category) || $location !== '';

// ---------- Calculation (shared with the export) ----------
$processedStudents = [];
if ($hasFilters) {
    $students = fl_fetch_students($con, [
        'status' => $status,
        'year' => $year,
        'month' => $monthNumber,
        'category' => $category,
        'class' => $class,
        'student_ids' => $studentIds,
        'location' => $location,
    ]);
    $processedStudents = fl_compute($con, $students, $year, $monthNumber, null, $habitWin);
}
$summary = fl_summary($processedStudents, $selYm);
$manualCarryRows = array_filter($processedStudents, fn($r) => !empty($r['manual_carry_flag']));
$autoCarry = ($firstDayOfMonth >= FL_AUTO_CARRY_FROM);

// Structured categories (concession form)
$categories = pg_fetch_all(pg_query(
    $con,
    "SELECT id, category_name, fee_type FROM fee_categories WHERE is_active = TRUE AND category_type='structured' ORDER BY id"
)) ?: [];

$collectors = pg_fetch_all(pg_query($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus='Active' ORDER BY fullname")) ?: [];

// Fee sheet lock – a missing record means LOCKED
$isLocked = true;
include_once __DIR__ . "/../../util/fee_lock_util.php";
fl_auto_sync($con);   // a new month opens by itself, finished months lock (once a month)
$lockRow = pg_fetch_assoc(pg_query_params($con, "SELECT is_locked FROM fee_collection_lock WHERE month = $1 AND year = $2", [$month, $year]));
if ($lockRow) $isLocked = ($lockRow['is_locked'] === 't');

// Pre-selected filter labels
$classLabels = [];
foreach ($class as $c) {
    $ci = pg_fetch_assoc(pg_query_params($con, "SELECT class_name, value FROM school_classes WHERE value = $1", [$c]));
    $classLabels[$c] = $ci ? $ci['class_name'] . ' (' . $ci['value'] . ')' : $c;
}
$studentLabels = [];
foreach ($studentIds as $sid) {
    $sr = pg_fetch_assoc(pg_query_params($con, "SELECT student_id, studentname FROM rssimyprofile_student WHERE student_id = $1", [$sid]));
    if ($sr) $studentLabels[$sid] = $sr['studentname'] . ' - ' . $sr['student_id'];
}

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$rs = fn($v) => '₹' . number_format((float)$v, 0);
$rs2 = fn($v) => '₹' . number_format((float)$v, 2);
$concLabel = ['non_billable' => 'Non-billable adjustment', 'rounding_off' => 'Rounding off', 'financial_hardship' => 'Financial hardship',
    'sibling' => 'Sibling', 'staff_child' => 'Staff child', 'special_talent' => 'Special talent / merit', 'early_bird' => 'Promotional / early bird',
    'scholarship' => 'Scholarship', 'referral' => 'Referral / community', 'special_case' => 'Special case', 'other' => 'Other', '' => 'Other'];
$isAdmin = ($role ?? '') === 'Admin';
$ontimeMap = fl_ontime_map($con);
$ontimeDay = max(1, min(28, (int)($ontimeMap[$selYm] ?? FL_ONTIME_DAY)));
[$ayY, $ayM] = array_map('intval', explode('-', $selYm));
$ayFirst = sprintf('%04d-04', $ayM >= 4 ? $ayY : $ayY - 1);
$ontimeHasTable = (function () use ($con) {
    $r = pg_query($con, "SELECT to_regclass('fee_ontime_days') IS NOT NULL");
    return $r && pg_fetch_result($r, 0, 0) === 't';
})();
$bandLabel = ['excellent' => 'Excellent', 'good' => 'Good', 'irregular' => 'Irregular', 'risk' => 'At risk', 'new' => 'New'];
$statusLabel = ['ontime' => 'Paid on time', 'late' => 'Paid late (same month)', 'cleared' => 'Paid in a later month', 'partial' => 'Part paid', 'unpaid' => 'Not paid', 'open' => 'Month running'];
$collectRate = ($summary['month_expected'] + max(0, $summary['total_carry_forward'])) > 0
    ? round(100 * $summary['total_paid'] / ($summary['month_expected'] + max(0, $summary['total_carry_forward'])))
    : null;
$topDue = array_values(array_filter($processedStudents, fn($r) => $r['due_amount'] > 0.5));
usort($topDue, fn($a, $b) => $b['due_amount'] <=> $a['due_amount']);
$topDue = array_slice($topDue, 0, 5);
$filterQs = $_SERVER['QUERY_STRING'] ?? '';
?>
<!DOCTYPE html>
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
        .fc,
        .fc-modal {
            --line: #eceff4;
            --sub: #6b7280;
            --soft: #f6f8fb;
            --blue: #1a73e8;
            --green: #137333;
            --red: #b3261e;
            --amber: #8a5a00;
        }

        .fc-card {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05);
            padding: 18px 20px;
            margin-bottom: 18px;
        }

        .fc-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }

        .fc-monthnav {
            display: flex;
            align-items: center;
            position: relative;
            height: 38px;
            background: #fff;
            border: 1px solid #dee2e6;
            border-radius: 6px;
        }

        .fc-arrow {
            width: 32px;
            height: 100%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #6b7280;
            text-decoration: none;
            font-size: 14px;
            flex: none;
        }

        .fc-arrow:first-child {
            border-right: 1px solid #eef0f3;
            border-radius: 6px 0 0 6px;
        }

        .fc-arrow:nth-of-type(2) {
            border-left: 1px solid #eef0f3;
            border-radius: 0 6px 6px 0;
        }

        .fc-arrow:hover {
            background: #f6f8fb;
            color: var(--blue);
        }

        #mpToggle {
            flex: 1;
            height: 100%;
            padding: 0 8px;
            border: 0;
            background: none;
            font-size: 14px;
            font-weight: 500;
            color: #212529;
            white-space: nowrap;
        }

        #mpToggle:hover,
        #mpToggle.on {
            background: #f6f8fb;
            color: var(--blue);
        }

        .fc-mp {
            display: none;
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            z-index: 50;
            width: 290px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(60, 64, 67, .25), 0 6px 16px rgba(60, 64, 67, .12);
            padding: 12px 14px 8px;
        }

        .fc-mp.on {
            display: block;
        }

        .fc-mp-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }

        .fc-mp-head b {
            font-size: 17px;
            font-weight: 600;
            color: #3c4043;
        }

        .fc-mp button {
            border: 0;
            background: none;
            cursor: pointer;
        }

        .fc-mp-head button {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            color: #3c4043;
            font-size: 16px;
        }

        .fc-mp-head button:hover {
            background: #f1f3f4;
        }

        .fc-mp-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4px 0;
        }

        .fc-mp-grid button {
            height: 40px;
            margin: 0 10px;
            border-radius: 20px;
            font-size: 15px;
            color: #3c4043;
            position: relative;
        }

        .fc-mp-grid button:hover {
            background: #f1f3f4;
        }

        .fc-mp-grid button.today::after {
            content: '';
            position: absolute;
            left: 50%;
            bottom: 4px;
            width: 5px;
            height: 5px;
            margin-left: -2.5px;
            border-radius: 50%;
            background: var(--blue);
        }

        .fc-mp-grid button.cur {
            background: #1a73e8;
            color: #fff;
        }

        .fc-mp-grid button.cur::after {
            background: #fff;
        }

        .fc-mp-grid button.cur:hover {
            background: #1765cc;
        }

        .fc-mp-foot {
            border-top: 1px solid #eceff1;
            margin-top: 10px;
            padding-top: 6px;
            text-align: center;
        }

        .fc-mp-foot button {
            color: var(--blue);
            font-size: 13px;
            font-weight: 500;
            padding: 5px 12px;
            border-radius: 16px;
        }

        .fc-mp-foot button:hover {
            background: #e8f0fe;
        }

        .fc-sub {
            color: var(--sub);
            font-size: 13px;
        }

        .fc-btn {
            border: 0;
            border-radius: 9px;
            padding: 7px 14px;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
            text-decoration: none;
            cursor: pointer;
        }

        .fc-btn.soft {
            background: var(--soft);
            color: #374151;
        }

        .fc-btn.soft:hover {
            background: #eceff4;
            color: #111827;
        }

        .fc-btn.blue {
            background: var(--blue);
            color: #fff;
        }

        .fc-btn.blue:hover {
            background: #1557b0;
        }

        .fc-btn.green {
            background: #e6f4ea;
            color: var(--green);
        }

        .fc-btn.green:hover {
            background: var(--green);
            color: #fff;
        }

        .fc-btn.amber {
            background: #fef7e0;
            color: var(--amber);
        }

        .fc-btn.amber:hover {
            background: #f9e3a3;
        }

        .fc-btn.wa {
            background: #e7f8ee;
            color: #0b7a3e;
        }

        .fc-btn.wa:hover {
            background: #128c4b;
            color: #fff;
        }

        .fc-btn.sm {
            padding: 4px 10px;
            font-size: 12px;
        }

        .fc-btn:disabled {
            opacity: .45;
            cursor: not-allowed;
        }

        .fc-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12px;
            font-weight: 600;
            border-radius: 20px;
            padding: 2px 10px;
            white-space: nowrap;
        }

        .fc-chip.ok {
            background: #e6f4ea;
            color: var(--green);
        }

        .fc-chip.bad {
            background: #fdecea;
            color: var(--red);
        }

        .fc-chip.warn {
            background: #fef7e0;
            color: var(--amber);
        }

        .fc-chip.grey {
            background: #f1f3f4;
            color: #5f6368;
        }

        .fc-chip.blue {
            background: #e8f0fe;
            color: #1a56c4;
        }

        .fc-filters {
            display: grid;
            grid-template-columns: 180px 110px 170px minmax(0, 1fr) minmax(0, 1fr);
            gap: 12px;
            align-items: start;
        }

        .fc-filters>div:last-child {
            padding-top: 22px;
        }

        /* Students get a full-width line of their own, so many chosen names stay readable */
        .fc-filters .fc-f-students { grid-column: 1 / 5; }
        @media (max-width: 1300px) { .fc-filters .fc-f-students { grid-column: 1 / -1; } }

        .fc-filters label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: var(--sub);
            margin-bottom: 4px;
        }

        .fc-filters .form-select,
        .fc-filters .form-control {
            font-size: 14px;
        }

        .fc-filters .select2-container {
            width: 100% !important;
            font-size: 14px;
        }

        .fc-filters .select2-container--default .select2-selection--multiple {
            min-height: 38px;
            padding: 4px 10px;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            align-items: center;
            cursor: text;
            background: #fff;
        }

        .fc-filters .select2-container--default.select2-container--focus .select2-selection--multiple {
            border-color: #86b7fe;
            box-shadow: 0 0 0 .2rem rgba(13, 110, 253, .15);
        }

        .fc-filters .select2-selection--multiple .select2-selection__rendered {
            display: contents !important;
        }

        .fc-filters .select2-selection--multiple .select2-selection__choice {
            display: inline-flex !important;
            align-items: center;
            float: none !important;
            margin: 0 !important;
            background: #e8f0fe !important;
            border: 0 !important;
            color: #1a56c4;
            border-radius: 12px !important;
            padding: 0 8px 0 4px !important;
            font-size: 13px;
            font-weight: 600;
            line-height: 22px;
        }

        .fc-filters .select2-selection--multiple .select2-selection__choice__remove {
            position: static !important;
            order: 0;
            border: 0 !important;
            background: none !important;
            color: #5f8fd6 !important;
            margin: 0 2px 0 0 !important;
            padding: 0 2px !important;
            font-size: 14px;
            line-height: 1;
        }

        .fc-filters .select2-selection--multiple .select2-selection__choice__remove:hover {
            color: #b3261e !important;
        }

        .fc-filters .select2-selection--multiple .select2-selection__choice__display {
            padding: 0 !important;
        }

        .fc-filters .select2-search--inline {
            display: inline-flex !important;
            float: none !important;
            flex: 1 1 30px;
            min-width: 30px;
        }

        .fc-filters .select2-search--inline .select2-search__field {
            margin: 0 !important;
            padding: 0 !important;
            height: 22px !important;
            line-height: 22px;
            font-size: 14px !important;
            font-family: inherit !important;
            color: #212529;
            resize: none;
            overflow: hidden;
            vertical-align: middle;
            width: 100% !important;
        }

        .fc-filters .select2-search--inline .select2-search__field::placeholder {
            color: #6c757d;
            opacity: 1;
        }

        .fc-kpis {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }

        .fc-kpi {
            background: #fff;
            border-radius: 14px;
            padding: 14px 16px;
            box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05);
        }

        .fc-kpi .k {
            font-size: 12px;
            color: var(--sub);
            font-weight: 600;
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .fc-kpi .v {
            font-size: 24px;
            font-weight: 700;
            color: #111827;
            margin-top: 2px;
            line-height: 1.2;
        }

        .fc-kpi .s {
            font-size: 12px;
            color: var(--sub);
            margin-top: 2px;
        }

        .fc-kpi .bar {
            height: 6px;
            border-radius: 4px;
            background: #eef1f5;
            margin-top: 8px;
            overflow: hidden;
        }

        .fc-kpi .bar i {
            display: block;
            height: 100%;
            background: var(--green);
            border-radius: 4px;
        }

        .fc-panels {
            display: grid;
            grid-template-columns: 1fr 1.7fr 1fr;
            gap: 12px;
            margin-bottom: 18px;
        }

        .fc-panels .fc-card {
            margin-bottom: 0;
        }

        .fc-panel-title {
            font-size: 14px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .fc-stack {
            display: flex;
            height: 12px;
            border-radius: 6px;
            overflow: hidden;
            background: #eef1f5;
        }

        .fc-stack i {
            display: block;
            height: 100%;
        }

        .b-excellent,
        .s-ontime {
            background: #34a853;
        }

        .b-good,
        .s-late {
            background: #a8dab5;
        }

        .b-irregular,
        .s-cleared {
            background: #fbbc04;
        }

        .s-partial {
            background: #f6ad55;
        }

        .b-risk,
        .s-unpaid {
            background: #ea4335;
        }

        .b-new,
        .s-open {
            background: #dadce0;
        }

        .fc-legend {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4px 12px;
            margin-top: 10px;
            font-size: 13px;
        }

        .fc-legend span {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .fc-legend em {
            width: 10px;
            height: 10px;
            border-radius: 3px;
            display: inline-block;
        }

        .fc-legend b {
            margin-left: auto;
        }

        .fc-months {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 8px;
            align-items: end;
            height: 120px;
        }

        .fc-month {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            height: 100%;
        }

        .fc-month .col {
            flex: 1;
            width: 26px;
            display: flex;
            flex-direction: column-reverse;
            border-radius: 5px;
            overflow: hidden;
            background: #eef1f5;
        }

        .fc-month .col i {
            display: block;
            width: 100%;
        }

        .fc-month small {
            font-size: 11px;
            color: var(--sub);
        }

        .fc-month b {
            font-size: 11px;
            color: #111827;
        }

        .fc-seg {
            display: inline-flex;
            background: #f1f3f4;
            border-radius: 8px;
            padding: 2px;
        }

        .fc-seg button {
            white-space: nowrap;
            border: 0;
            background: none;
            font-size: 12px;
            font-weight: 600;
            color: #5f6368;
            padding: 3px 10px;
            border-radius: 6px;
        }

        .fc-seg button.on {
            background: #fff;
            color: #1a56c4;
            box-shadow: 0 1px 2px rgba(60, 64, 67, .2);
        }

        .fc-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .fc-list li {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 6px 0;
            border-bottom: 1px solid var(--line);
            font-size: 13px;
            gap: 8px;
        }

        .fc-list li:last-child {
            border-bottom: 0;
        }

        .fc-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }

        .fc-pills {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .fc-pill {
            border: 1px solid var(--line);
            background: #fff;
            border-radius: 20px;
            padding: 4px 12px;
            font-size: 13px;
            font-weight: 600;
            color: #374151;
            cursor: pointer;
        }

        .fc-pill:hover {
            background: var(--soft);
        }

        .fc-pill.on {
            background: #e8f0fe;
            border-color: #c6dafc;
            color: #1a56c4;
        }

        .fc-pill .n {
            color: var(--sub);
            font-weight: 500;
            margin-left: 3px;
        }

        .fc-search {
            width: 240px;
            font-size: 14px;
        }

        .fc-bulk {
            display: none;
            align-items: center;
            gap: 10px;
            background: #e8f0fe;
            border-radius: 10px;
            padding: 8px 12px;
            margin-bottom: 12px;
            font-size: 14px;
            color: #1a56c4;
            font-weight: 600;
        }

        .fc-bulk.on {
            display: flex;
        }

        .fc-tablewrap {
            overflow-x: auto;
            max-height: 70vh;
            overflow-y: auto;
            position: relative;
        }

        .fc-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .fc-table thead th {
            color: var(--sub);
            font-weight: 600;
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: .03em;
            padding: 8px;
            border-bottom: 1px solid var(--line);
            white-space: nowrap;
            background: #fff;
            position: sticky;
            top: 0;
            z-index: 5;
            box-shadow: 0 1px 0 var(--line);
        }

        .fc-table th.num,
        .fc-table td.num {
            text-align: right;
        }

        .fc-table th[data-sort] {
            cursor: pointer;
        }

        .fc-table th[data-sort]::after {
            content: ' ↕';
            color: #c3cfe2;
        }

        .fc-table td {
            padding: 9px 8px;
            border-bottom: 1px solid var(--line);
            vertical-align: middle;
            white-space: nowrap;
        }

        .fc-table tbody tr:hover {
            background: #fafbfd;
        }

        .fc-table tr.sel {
            background: #f3f7fe;
        }

        .fc-table .nm {
            font-weight: 600;
            color: #111827;
        }

        .fc-table .muted {
            color: var(--sub);
            font-size: 12px;
        }

        .fc-table .due {
            font-weight: 700;
            color: var(--red);
        }

        .fc-table .cr {
            font-weight: 700;
            color: var(--green);
        }

        .fc-score {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            border: 0;
            background: transparent;
            padding: 3px 0;
        }

        .fc-habit-dots {
            display: inline-flex;
            align-items: center;
            gap: 3px;
        }

        .fc-habit-dot {
            width: 11px;
            height: 11px;
            display: inline-block;
            border-radius: 3px;
            background: #e5e7eb;
        }

        .fc-habit-dot.ontime {
            background: #8fbd58;
        }

        .fc-habit-dot.late {
            background: #f0a323;
        }

        .fc-habit-dot.unpaid {
            background: #e87979;
        }

        .fc-habit-dot.pending {
            background: #e5e7eb;
        }

        .fc-habit-label {
            display: block;
            margin-top: 5px;
            font-size: 11px;
            color: #64748b;
        }

        .fc-score .num {
            font-weight: 700;
            width: 30px;
            text-align: right;
        }

        .fc-trend {
            font-size: 13px;
        }

        .fc-trend.up {
            color: var(--green);
        }

        .fc-trend.down {
            color: var(--red);
        }

        .fc-trend.flat {
            color: #9aa0a6;
        }

        .fc-empty {
            text-align: center;
            color: var(--sub);
            padding: 40px 10px;
        }

        .fc-empty i {
            font-size: 34px;
            display: block;
            margin-bottom: 8px;
            color: #c3cfe2;
        }

        .fc-note {
            border-radius: 12px;
            padding: 10px 14px;
            font-size: 13px;
            margin-bottom: 14px;
            display: flex;
            gap: 10px;
            align-items: flex-start;
        }

        .fc-note.warn {
            background: #fef7e0;
            color: #6b4a00;
        }

        .fc-note.info {
            background: #e8f0fe;
            color: #1a3f8a;
        }

        .fc-note.lock {
            background: #fdecea;
            color: #8c1d18;
        }

        .fx-sec { font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; font-weight: 700; margin: 14px 0 6px; }
        .fx-sec:first-of-type { margin-top: 0; }
        .fc-modal .modal-content {
            border: 0;
            border-radius: 16px;
        }

        .fc-modal .modal-header {
            border-bottom: 1px solid var(--line);
        }

        .fc-modal .modal-footer {
            border-top: 1px solid var(--line);
        }

        .fc-sumgrid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 14px;
        }

        .fc-sumgrid div {
            background: var(--soft);
            border-radius: 10px;
            padding: 6px 10px;
        }

        .fc-sumgrid small {
            display: block;
            font-size: 11px;
            color: var(--sub);
            font-weight: 600;
        }

        .fc-sumgrid b {
            font-size: 15px;
        }

        .fc-payrow {
            display: grid;
            grid-template-columns: 1.3fr 100px 140px 1.2fr 28px;
            gap: 8px;
            align-items: center;
            padding: 5px 0;
            border-bottom: 1px solid var(--line);
        }

        .fc-payrow .reference-number:disabled {
            visibility: hidden;
        }

        .fc-row-x {
            border: 0;
            background: none;
            color: #9aa0a6;
            width: 28px;
            height: 28px;
            border-radius: 50%;
        }

        .fc-row-x:hover {
            background: #fdecea;
            color: #b3261e;
        }

        .fc-payrow .cat {
            font-weight: 600;
            font-size: 14px;
        }

        .fc-payhead {
            font-size: 12px;
            color: var(--sub);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .03em;
        }

        .fc-other-toggle {
            font-size: 13px;
            font-weight: 600;
            color: var(--blue);
            cursor: pointer;
            background: none;
            border: 0;
            padding: 8px 0;
        }

        .fc-totals {
            display: flex;
            gap: 16px;
            flex-wrap: wrap;
            justify-content: flex-end;
            font-size: 14px;
            margin-top: 10px;
        }

        .fc-selchips {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            max-height: 110px;
            overflow: auto;
        }

        .fc-modal .select2-container--default .select2-selection--multiple {
            min-height: 38px;
            padding: 4px 8px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            align-items: center;
        }

        .fc-modal .select2-selection--multiple .select2-selection__rendered {
            display: contents !important;
        }

        .fc-modal .select2-selection--multiple .select2-selection__choice {
            display: inline-flex !important;
            align-items: center;
            float: none !important;
            margin: 0 !important;
            background: #e8f0fe !important;
            border: 0 !important;
            color: #1a56c4;
            border-radius: 12px !important;
            padding: 0 9px 0 4px !important;
            font-size: 12.5px;
            font-weight: 600;
            line-height: 22px;
        }

        .fc-modal .select2-selection--multiple .select2-selection__choice__remove {
            position: static !important;
            border: 0 !important;
            background: none !important;
            color: #5f8fd6 !important;
            margin: 0 2px 0 0 !important;
            padding: 0 2px !important;
        }

        .fc-modal .select2-selection--multiple .select2-selection__choice__remove:hover {
            color: #b3261e !important;
        }

        .fc-modal .select2-search--inline {
            display: inline-flex !important;
            float: none !important;
            flex: 1 1 60px;
        }

        .fc-modal .select2-search--inline .select2-search__field {
            margin: 0 !important;
            height: 24px !important;
            font-size: 14px !important;
            font-family: inherit !important;
            resize: none;
            width: 100% !important;
        }

        /* Select2 chips – same look as Student Concessions: soft tags with a × on the left, wrapping onto more lines */
        .fc-filters .select2-container--default .select2-selection--multiple,
        .fc-modal .select2-container--default .select2-selection--multiple {
            min-height: 38px;
            padding: 5px 8px;
            border: 1px solid #dfe3ea;
            border-radius: 8px;
            gap: 6px;
            align-items: center;
            align-content: flex-start;
        }
        .fc-filters .select2-container--default.select2-container--focus .select2-selection--multiple,
        .fc-modal .select2-container--default.select2-container--focus .select2-selection--multiple {
            border-color: #9db8f0;
            box-shadow: 0 0 0 .2rem rgba(53, 103, 214, .10);
        }
        .fc-filters .select2-selection--multiple .select2-selection__choice,
        .fc-modal .select2-selection--multiple .select2-selection__choice {
            max-width: 100%;
            background: var(--rm-brand-soft, #eef3fd) !important;
            border: 0 !important;
            border-radius: 6px !important;
            color: #202124;
            padding: 0 9px 0 0 !important;
            font-size: 13.5px;
            font-weight: 400;
            line-height: 26px;
            overflow: hidden;
        }
        .fc-filters .select2-selection--multiple .select2-selection__choice__display,
        .fc-modal .select2-selection--multiple .select2-selection__choice__display {
            padding: 0 !important;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .fc-filters .select2-selection--multiple .select2-selection__choice__remove,
        .fc-modal .select2-selection--multiple .select2-selection__choice__remove {
            align-self: stretch;
            display: inline-flex;
            align-items: center;
            border: 0 !important;
            border-right: 1px solid #d5dbe5 !important;
            border-radius: 6px 0 0 6px !important;
            background: none !important;
            color: #80868b !important;
            margin: 0 7px 0 0 !important;
            padding: 0 7px !important;
            font-size: 15px;
            font-weight: 400;
        }
        .fc-filters .select2-selection--multiple .select2-selection__choice__remove:hover,
        .fc-modal .select2-selection--multiple .select2-selection__choice__remove:hover {
            background: #e1e8f5 !important;
            color: #b3261e !important;
        }
        .fc-filters .select2-search--inline .select2-search__field { height: 26px !important; line-height: 26px; }

        .fc-chip-x {
            border: 0;
            background: none;
            color: inherit;
            padding: 0 0 0 2px;
            font-size: 15px;
            line-height: 1;
            opacity: .7;
        }

        .fc-chip-x:hover {
            opacity: 1;
            color: #b3261e;
        }

        .fc-concone {
            background: var(--soft);
            border-radius: 10px;
            padding: 9px 12px;
            font-size: 14px;
        }

        .fc-fee-click {
            cursor: pointer;
        }

        @media (max-width: 1300px) {
            .fc-filters {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 1100px) {
            .fc-panels {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media (max-width: 1450px) {
            .collect-fee .lbl {
                display: none;
            }
        }

        @media (max-width: 900px) {
            .fc-kpis {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .fc-panels {
                grid-template-columns: 1fr;
            }

            .fc-filters {
                grid-template-columns: 1fr 1fr;
            }

            .fc-sumgrid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .fc-payrow {
                grid-template-columns: 1fr 1fr;
            }
        }

        .fc-paid-click {
            cursor: pointer;
        }
        /* ---- 6 / 12 month switch in the Payment habit heading */
        .fc-hwin { display: inline-flex; margin-left: 6px; background: #f1f4f8; border-radius: 7px; padding: 2px; vertical-align: middle; }
        .fc-hwin a { font-size: 10.5px; font-weight: 700; color: #6b7280; text-decoration: none; padding: 1px 6px; border-radius: 5px; text-transform: none; letter-spacing: 0; }
        .fc-hwin a.on { background: #fff; color: var(--blue); box-shadow: 0 1px 2px rgba(15, 23, 42, .1); }
        .fc-habit-dots.w12 { gap: 2px; }
        .fc-habit-dots.w12 .fc-habit-dot { width: 7px; height: 11px; border-radius: 2px; }
        /* ---- concession split in "This month's fees" */
        .fc-conc { margin-top: 8px; border-top: 1px dashed #e6e9ef; padding-top: 6px; font-size: 12px; color: var(--sub); }
        .fc-conc .ln { display: flex; justify-content: space-between; gap: 8px; padding: 1px 0; }
        .fc-conc .ln.tot { color: #374151; font-weight: 600; }
        .fc-conc .ln.tot b { color: #374151; }
        .fc-conc .ln:not(.tot) span:first-child::before { content: ''; display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: #c3cfe2; margin-right: 6px; vertical-align: 1px; }
        .fc-conc .cats { display: flex; flex-wrap: wrap; gap: 4px; margin: 3px 0 0 12px; }
        .fc-conc .cats span { background: #f3f5f8; border-radius: 6px; padding: 0 6px; font-size: 11px; color: #4b5563; }
        .fc-info { border: 0; background: none; padding: 0 2px; color: #9aa4b2; line-height: 1; margin-left: auto; }
        .fc-info:hover { color: var(--blue); }
        /* ---- breakdown statements */
        .fc-bk { font-size: 14px; }
        .fc-bk .bk-sec { font-size: 11.5px; font-weight: 700; color: #6b7280; text-transform: uppercase; letter-spacing: .05em; margin: 14px 0 4px; }
        .fc-bk .bk-sec:first-child { margin-top: 0; }
        .fc-bk .bk-sec .text-none { text-transform: none; letter-spacing: 0; }
        .fc-bk .bk-line { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; padding: 7px 0; border-bottom: 1px solid #f1f3f6; }
        .fc-bk .bk-line .l { color: #1f2937; }
        .fc-bk .bk-line .n { font-size: 12px; color: #8a94a3; margin-top: 1px; }
        .fc-bk .bk-line .a { font-variant-numeric: tabular-nums; white-space: nowrap; color: #1f2937; }
        .fc-bk .bk-line.sub { border-bottom: 0; padding-top: 6px; }
        .fc-bk .bk-line.sub .l, .fc-bk .bk-line.sub .a { font-weight: 600; color: #374151; }
        .fc-bk .minus { color: #1e6b3a; }
        .fc-bk .bk-calc { margin-top: 12px; background: #f7f9fc; border-radius: 10px; padding: 8px 12px; font-size: 13px; color: #4b5563; }
        .fc-bk .bk-calc div { display: flex; justify-content: space-between; padding: 2px 0; font-variant-numeric: tabular-nums; }
        .fc-bk .bk-total { display: flex; justify-content: space-between; align-items: center; margin-top: 12px; padding: 11px 14px; border-radius: 12px; background: #eef3fd; color: #1d4ab0; font-weight: 700; font-size: 15px; font-variant-numeric: tabular-nums; }
        .fc-bk .bk-total.due { background: #fdecea; color: #a61b1b; }
        .fc-bk .bk-total.clear { background: #e8f5ec; color: #1e6b3a; }
        .fc-bk .bk-sum { font-size: 12px; color: #8a94a3; text-align: right; margin-top: 6px; }
        /* ---- payment habit window */
        .fc-hb-top { display: flex; align-items: center; gap: 16px; padding: 12px 14px; background: #f7f9fc; border-radius: 12px; margin-bottom: 12px; }
        .fc-hb-score { font-size: 34px; font-weight: 700; color: #111827; line-height: 1; }
        .fc-hb-score small { font-size: 14px; color: #8a94a3; font-weight: 600; margin-left: 2px; }
        .fc-hb-band { font-weight: 700; font-size: 15px; }
        .fc-hb-band.hb-excellent, .fc-hb-band.hb-good { color: #1e6b3a; }
        .fc-hb-band.hb-irregular { color: #8a5a00; }
        .fc-hb-band.hb-risk { color: #a61b1b; }
        .fc-hb-band.hb-new { color: #6b7280; }
        /* ---- collection health window */
        .fc-hm-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
        .fc-hm-stats > div { background: #f7f9fc; border-radius: 12px; padding: 10px 14px; }
        .fc-hm-stats .k { font-size: 12px; color: #6b7280; font-weight: 600; }
        .fc-hm-stats .v { font-size: 24px; font-weight: 700; color: #111827; }
        .fc-hm-stats .v small { font-size: 12px; color: #8a94a3; margin-left: 2px; }
        .fc-hm-how h6 { font-size: 13px; font-weight: 700; }
        .fc-hm-how ol { font-size: 13.5px; color: #374151; padding-left: 18px; margin-bottom: 8px; }
        .fc-hm-how li { margin-bottom: 4px; }
        .fc-hm-bands { display: flex; flex-wrap: wrap; gap: 6px; font-size: 12px; font-weight: 600; }
        .fc-hm-bands span { border-radius: 20px; padding: 2px 10px; }
        .fc-hm-bands .ok { background: #e6f4ea; color: #137333; } .fc-hm-bands .warn { background: #fef7e0; color: #8a5a00; } .fc-hm-bands .bad { background: #fdecea; color: #b3261e; }
        .fc-ot-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 14px; }
        .fc-ot-grid label { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 13.5px; padding: 4px 8px; border-radius: 8px; }
        .fc-ot-grid label.cur { background: #eef3fd; font-weight: 600; }
        .fc-ot-grid input { width: 76px; text-align: right; }
        @media (max-width: 576px) { .fc-hm-stats, .fc-ot-grid { grid-template-columns: minmax(0, 1fr); } }
            .fc-skel { border-radius: 6px; background: linear-gradient(90deg, #eef0f3 25%, #f7f8fa 50%, #eef0f3 75%); background-size: 200% 100%; animation: fcsk 1.2s ease-in-out infinite; margin-bottom: 7px; }
        .fc-skel-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; }
        .fc-skel-card { border: 1px solid #eceef1; border-radius: 8px; padding: 8px; }
        @media (max-width: 760px) { .fc-skel-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @keyframes fcsk { 0% { background-position: 200% 0; } 100% { background-position: -200% 0; } }
        #feeTable tbody tr.fc-row-busy { opacity: .45; transition: opacity .2s; }
        #feeTable tbody tr.fc-row-flash > td { animation: fcflash 1.6s ease-out; }
        @keyframes fcflash { 0% { background: #e8f0fe; } 100% { background: transparent; } }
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

        <section class="section fc">
            <?php
            $monthLink = function ($delta) use ($selYm) {
                $q = $_GET;
                $q['month_year'] = fl_add_months($selYm, $delta);
                return 'fee_collection.php?' . http_build_query($q);
            };
            ?>
            <div class="fc-head">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <?php if ($isLocked): ?>
                        <span class="fc-chip bad"><i class="bi bi-lock-fill"></i> <?= $h($month) ?> <?= $h($year) ?> · locked</span>
                    <?php else: ?>
                        <span class="fc-chip ok"><i class="bi bi-unlock-fill"></i> <?= $h($month) ?> <?= $h($year) ?> · open for collection</span>
                    <?php endif; ?>
                    <span class="fc-sub">On time = paid by the <?= fl_ordinal($ontimeDay) ?></span>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if ($processedStudents): ?><button type="button" class="fc-btn soft" id="toggleInsights" aria-expanded="false"><i class="bi bi-bar-chart-line"></i> <span>Show insights</span></button><?php endif; ?>
                    <button type="button" class="fc-btn amber" id="openConcession"><i class="bi bi-percent"></i> Add concession</button>
                    <button type="button" class="fc-btn soft" id="exportReport" <?= $hasFilters ? '' : 'disabled' ?>><i class="bi bi-file-earmark-spreadsheet"></i> Export</button>
                </div>
            </div>

            <!-- Filters -->
            <div class="fc-card">
                <form method="get" id="filterForm" class="fc-filters">
                    <?php if ($habitWin === 12): ?><input type="hidden" name="habit" value="12"><?php endif; ?>
                    <div>
                        <label>Month</label>
                        <div class="fc-monthnav">
                            <a href="<?= $h($monthLink(-1)) ?>" class="fc-arrow" title="Previous month"><i class="bi bi-chevron-left"></i></a>
                            <button type="button" id="mpToggle" title="Pick a month"><?= $h($month) ?> <?= $h($year) ?></button>
                            <a href="<?= $h($monthLink(1)) ?>" class="fc-arrow" title="Next month"><i class="bi bi-chevron-right"></i></a>
                            <div class="fc-mp" id="monthPicker">
                                <div class="fc-mp-head">
                                    <button type="button" data-y="-1" title="Previous year"><i class="bi bi-chevron-left"></i></button>
                                    <b id="mpYear"><?= (int)$year ?></b>
                                    <button type="button" data-y="1" title="Next year"><i class="bi bi-chevron-right"></i></button>
                                </div>
                                <div class="fc-mp-grid" id="mpGrid"></div>
                                <div class="fc-mp-foot"><button type="button" id="mpThis">This month</button></div>
                            </div>
                        </div>
                    </div>
                    <div>
                        <label for="fStatus">Status</label>
                        <select name="status" id="fStatus" class="form-select">
                            <option value="Active" <?= $status === 'Active' ? 'selected' : '' ?>>Active</option>
                            <option value="Inactive" <?= $status === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div>
                        <label for="fLocation">Location</label>
                        <select name="location" id="fLocation" class="form-select">
                            <option value="">All locations</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= $h($loc['id']) ?>" <?= $location === (string)$loc['id'] ? 'selected' : '' ?>><?= $h($loc['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <input type="hidden" name="month_year" value="<?= $h($monthYear) ?>">
                    <div>
                        <label for="categorySelect">Category</label>
                        <select name="category[]" class="form-select" multiple id="categorySelect">
                            <?php foreach ($category as $c): ?><option value="<?= $h($c) ?>" selected><?= $h($c) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="classSelect">Class</label>
                        <select name="class[]" class="form-select" multiple id="classSelect">
                            <?php foreach ($classLabels as $v => $lbl): ?><option value="<?= $h($v) ?>" selected><?= $h($lbl) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="fc-f-students">
                        <label for="student-select">Students</label>
                        <select name="student_ids[]" id="student-select" class="form-select" multiple>
                            <?php foreach ($studentLabels as $v => $lbl): ?><option value="<?= $h($v) ?>" selected><?= $h($lbl) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="fc-btn blue"><i class="bi bi-search"></i> Show</button>
                        <a href="fee_collection.php" class="fc-btn soft" title="Clear filters">Reset</a>
                    </div>
                </form>
            </div>

            <?php if (!$hasFilters): ?>
                <div class="fc-card fc-empty">
                    <i class="bi bi-funnel"></i>
                    Choose a class, category, location or student and press <b>Show</b> to see fees for <?= $h($month) ?> <?= $h($year) ?>.
                </div>
            <?php elseif (!$processedStudents): ?>
                <div class="fc-card fc-empty">
                    <i class="bi bi-search"></i>
                    No students match these filters.
                </div>
            <?php else: ?>

                <?php if ($isLocked): ?>
                    <div class="fc-note lock"><i class="bi bi-lock-fill"></i>
                        <div>Fee collection is locked for <?= $h($month) ?> <?= $h($year) ?>. Please contact administration to unlock. You can still view dues and add concessions.</div>
                    </div>
                <?php endif; ?>
                <?php if ($autoCarry): ?>
                    <div class="fc-note info"><i class="bi bi-arrow-repeat"></i>
                        <div>Unpaid balances now carry across the academic year automatically (March dues show in April). Do not add "carry forward" amounts by hand any more.</div>
                    </div>
                <?php endif; ?>
                <?php if ($manualCarryRows): ?>
                    <div class="fc-note warn"><i class="bi bi-exclamation-triangle-fill"></i>
                        <div><b><?= count($manualCarryRows) ?> student(s)</b> have a hand-added "carry forward" fee from April 2027 or later
                            (<?= $h(implode(', ', array_slice(array_column($manualCarryRows, 'student_id'), 0, 8))) ?><?= count($manualCarryRows) > 8 ? '…' : '' ?>).
                            Carry-forward is automatic now, so this amount is counted twice. Please end that entry in Fee Structure → student-specific fees.</div>
                    </div>
                <?php endif; ?>

                <!-- KPIs -->
                <div class="fc-kpis">
                    <div class="fc-kpi">
                        <div class="k"><i class="bi bi-receipt"></i> This month's fees</div>
                        <div class="v"><?= $rs($summary['month_expected']) ?></div>
                        <div class="s"><?= $summary['total_students'] ?> students<?= $summary['total_concession'] > 0 ? '' : ' · no concession' ?></div>
                        <?php if ($summary['total_concession'] > 0):
                            $concOther = $summary['total_concession'] - $summary['conc_nb']; ?>
                            <div class="fc-conc">
                                <div class="ln tot"><span>Concession</span><b><?= $rs($summary['total_concession']) ?></b></div>
                                <?php if ($summary['conc_nb'] > 0): ?><div class="ln"><span title="Adjustments that are not a real discount (for example fee waived for a month the child did not attend)">Non-billable</span><span><?= $rs($summary['conc_nb']) ?></span></div><?php endif; ?>
                                <?php if ($concOther > 0.5): ?>
                                    <div class="ln"><span>Other concessions</span><span><?= $rs($concOther) ?></span></div>
                                    <div class="cats"><?php foreach ($summary['conc_cats'] as $ck => $cv): ?><span><?= $h($concLabel[$ck] ?? ucwords(str_replace('_', ' ', $ck))) ?> <?= $rs($cv) ?></span><?php endforeach; ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="fc-kpi">
                        <div class="k"><i class="bi bi-cash-coin"></i> Collected</div>
                        <div class="v"><?= $rs($summary['total_paid']) ?></div>
                        <div class="s"><?= $collectRate !== null ? $collectRate . '% of fees + arrears' : '–' ?></div>
                        <div class="bar"><i style="width:<?= max(0, min(100, (int)$collectRate)) ?>%"></i></div>
                    </div>
                    <div class="fc-kpi">
                        <div class="k"><i class="bi bi-hourglass-split"></i> Still due</div>
                        <div class="v" style="color:var(--red)"><?= $rs($summary['outstanding']) ?></div>
                        <div class="s"><?= $summary['due_count'] ?> students owe · <?= $summary['clear_count'] ?> clear<?= $summary['credit'] < 0 ? ' · advance ' . $rs(-$summary['credit']) : '' ?></div>
                    </div>
                    <div class="fc-kpi">
                        <div class="k"><i class="bi bi-arrow-return-right"></i> Brought forward</div>
                        <div class="v"><?= $rs($summary['total_carry_forward']) ?></div>
                        <div class="s">Unpaid from earlier months</div>
                    </div>
                    <?php
                    // Collection health: how this group pays, for planning follow-up
                    $avg = $summary['avg_score'];
                    $health = $avg === null ? ['grey', 'No history'] : ($avg >= 70 ? ['ok', 'Healthy'] : ($avg >= 50 ? ['warn', 'Needs attention'] : ['bad', 'Critical']));
                    $billed = array_sum($summary['month_status']);
                    $onT = $summary['month_status']['ontime'];
                    $cur = $prev = null;
                    foreach ($summary['year']['cur'] as $i => $v) {
                        if ($v && $v['ym'] === $selYm) {
                            $cur = $v;
                            $prev = $i > 0 ? $summary['year']['cur'][$i - 1] : ($summary['year']['prev'][11] ?? null);
                        }
                    }
                    $delta = ($cur && $prev) ? $cur['ontime'] - $prev['ontime'] : null;
                    // follow-up = still owes money AND usually pays late (Irregular / At risk)
                    $riskN = count(array_filter($processedStudents, fn($r) => $r['due_amount'] > 0.5 && empty($r['no_active_plan']) && in_array($r['score']['band'], ['risk', 'irregular'], true)));
                    ?>
                    <div class="fc-kpi">
                        <div class="k"><i class="bi bi-heart-pulse"></i> Collection health
                            <button type="button" class="fc-info" data-bs-toggle="modal" data-bs-target="#healthModal" title="How this score works, and how it has gone this year" aria-label="About collection health"><i class="bi bi-info-circle"></i></button>
                        </div>
                        <div class="v d-flex align-items-center gap-2"><span><?= $avg ?? '–' ?><small class="fc-sub"> / 100</small></span><span class="fc-chip <?= $health[0] ?>" style="font-size:11px"><?= $health[1] ?></span></div>
                        <div class="s" title="Students who paid this month in full by the <?= fl_ordinal($ontimeDay) ?>"><b><?= $onT ?>/<?= $billed ?></b> paid on time
                            <?php if ($delta !== null): ?>
                                · <span class="<?= $delta >= 0 ? 'text-success' : 'text-danger' ?>" title="Share paid on time, compared with <?= $h(date('F', strtotime($prev['ym'] . '-01'))) ?>"><?= $delta >= 0 ? '▲' : '▼' ?><?= abs($delta) ?>% vs <?= $h(date('M', strtotime($prev['ym'] . '-01'))) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($riskN): ?><div class="s"><a href="#" id="kpiFollow" class="text-decoration-none"><?= $riskN ?> students need follow-up →</a></div><?php endif; ?>
                        <div class="s">On time = paid by the <b><?= fl_ordinal($ontimeDay) ?></b><?= isset($ontimeMap[$selYm]) ? '' : ' (default)' ?>
                            <?php if ($isAdmin): ?> · <a href="#" data-bs-toggle="modal" data-bs-target="#ontimeModal" class="text-decoration-none">Change</a><?php endif; ?></div>
                    </div>
                </div>

                <!-- Insights (hidden until asked for) -->
                <div class="fc-panels" id="insights" style="display:none">
                    <div class="fc-card">
                        <div class="fc-panel-title">Payment consistency <button type="button" class="fc-btn soft sm" data-bs-toggle="modal" data-bs-target="#scoreInfoModal"><i class="bi bi-info-circle"></i> How it works</button></div>
                        <?php $bt = max(1, array_sum($summary['bands'])); ?>
                        <div class="fc-stack">
                            <?php foreach (['excellent', 'good', 'irregular', 'risk', 'new'] as $b): if ($summary['bands'][$b]): ?>
                                    <i class="b-<?= $b ?>" style="width:<?= 100 * $summary['bands'][$b] / $bt ?>%" title="<?= $bandLabel[$b] ?>: <?= $summary['bands'][$b] ?>"></i>
                            <?php endif;
                            endforeach; ?>
                        </div>
                        <div class="fc-legend" style="grid-template-columns:1fr">
                            <?php foreach (['excellent' => '85–100', 'good' => '65–84', 'irregular' => '40–64', 'risk' => 'below 40', 'new' => 'no history'] as $b => $rng): ?>
                                <span class="fc-pill-band" data-band="<?= $b ?>" style="cursor:pointer" title="Show only these students"><em class="b-<?= $b ?>"></em><?= $bandLabel[$b] ?> <small class="fc-sub"><?= $rng ?></small><b><?= $summary['bands'][$b] ?></b></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="fc-card">
                        <div class="fc-panel-title">
                            <span>Year at a glance <div class="fc-sub" style="font-weight:500"><?= $h($summary['year']['cur_label']) ?> vs <?= $h($summary['year']['prev_label']) ?> · admission + monthly fee only</div></span>
                            <span class="fc-seg" id="yearMetric">
                                <button type="button" class="on" data-m="ontime" title="Share of students who paid that month's admission + monthly fee in full by its on-time day">On time</button>
                                <button type="button" data-m="inmonth" title="Share of students who paid that month's admission + monthly fee in full within the same month">Within month</button>
                                <button type="button" data-m="collected" title="Admission + monthly fee payments recorded for the month, as % of that month's fee plus arrears from earlier months – the same as the Collected card for that month">Collected</button>
                            </span>
                        </div>
                        <div class="d-flex justify-content-end" style="margin:-4px 0 6px">
                            <span class="fc-seg" id="yearUnit" style="display:none">
                                <button type="button" class="on" data-u="pct" title="Show as a percentage of what was due">%</button>
                                <button type="button" data-u="amt" title="Show the amount collected">₹</button>
                            </span>
                        </div>
                        <div style="position:relative;height:190px"><canvas id="yearChart"></canvas></div>
                    </div>
                    <div class="fc-card">
                        <div class="fc-panel-title">Highest dues</div>
                        <?php if (!$topDue): ?>
                            <div class="fc-sub">No outstanding dues for the selected students.</div>
                        <?php else: ?>
                            <ul class="fc-list">
                                <?php foreach ($topDue as $t): ?>
                                    <li>
                                        <span><span class="nm"><?= $h($t['studentname']) ?></span><br><span class="fc-sub"><?= $h($t['student_id']) ?> · score <?= $t['score']['score'] ?? '–' ?></span></span>
                                        <span class="d-flex align-items-center gap-2"><b style="color:var(--red)"><?= $rs($t['due_amount']) ?></b>
                                            <button type="button" class="fc-btn wa sm send-whatsapp" title="Send reminder" data-student-name="<?= $h($t['studentname']) ?>" data-contact="<?= $h($t['contact']) ?>" data-due-amount="<?= $h($t['due_amount']) ?>"><i class="bi bi-whatsapp"></i></button></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Student list -->
                <div class="fc-card">
                    <?php
                    $cnt = ['all' => count($processedStudents), 'due' => 0, 'clear' => 0, 'credit' => 0, 'risk' => 0, 'noplan' => 0, 'conc' => 0];
                    foreach ($processedStudents as $r) {
                        if (!empty($r['no_active_plan'])) $cnt['noplan']++;
                        elseif ($r['due_amount'] > 0.5) $cnt['due']++;
                        else $cnt['clear']++;
                        if ($r['due_amount'] < -0.5) $cnt['credit']++;
                        if ($r['due_amount'] > 0.5 && empty($r['no_active_plan']) && in_array($r['score']['band'], ['risk', 'irregular'], true)) $cnt['risk']++;
                        // count only real (non-non_billable) concession
                        if (($r['concession_amount'] ?? 0) - ($r['concession_non_billable'] ?? 0) > 0.5) $cnt['conc']++;
                    }
                    ?>
                    <div class="fc-toolbar">
                        <div class="fc-pills" id="quickFilter">
                            <button type="button" class="fc-pill on" data-q="all">All<span class="n"><?= $cnt['all'] ?></span></button>
                            <button type="button" class="fc-pill" data-q="due">Has due<span class="n"><?= $cnt['due'] ?></span></button>
                            <button type="button" class="fc-pill" data-q="clear">Paid up<span class="n"><?= $cnt['clear'] ?></span></button>
                            <button type="button" class="fc-pill" data-q="credit">Advance<span class="n"><?= $cnt['credit'] ?></span></button>
                            <button type="button" class="fc-pill" data-q="risk" title="Still owe money this month and usually pay late (score below 65)">Needs follow-up<span class="n"><?= $cnt['risk'] ?></span></button>
                            <?php if ($cnt['noplan']): ?><button type="button" class="fc-pill" data-q="noplan">No plan<span class="n"><?= $cnt['noplan'] ?></span></button><?php endif; ?>
                            <button type="button" class="fc-pill" data-q="conc">Concessions<span class="n"><?= $cnt['conc'] ?></span></button>
                        </div>
                        <input type="search" class="form-control fc-search" id="tableSearch" placeholder="Search name, ID or phone">
                    </div>

                    <div class="fc-bulk" id="bulkBar">
                        <span><span id="bulkCount">0</span> selected</span>
                        <button type="button" class="fc-btn amber sm" id="bulkConcession"><i class="bi bi-percent"></i> Concession for selected</button>
                        <button type="button" class="fc-btn soft sm" id="bulkClear">Clear selection</button>
                    </div>

                    <div class="fc-tablewrap">
                        <table class="fc-table" id="feeTable">
                            <thead>
                                <tr>
                                    <th style="width:28px"><input type="checkbox" class="form-check-input" id="selAll" title="Select all shown"></th>
                                    <th data-sort="name">Student</th>
                                    <th data-sort="cls">Class / plan</th>
                                    <th class="num" data-sort="fee">Fee</th>
                                    <th class="num" data-sort="carry">Brought fwd</th>
                                    <th class="num" data-sort="pay">Payable</th>
                                    <th class="num" data-sort="paid">Paid</th>
                                    <th class="num" data-sort="due">Due</th>
                                    <th data-sort="score">Payment habit
                                        <span class="fc-hwin" title="6m: the last 6 months. 12m: this academic year, from April to the month shown. The export uses the same."><a href="<?= $h($habitLink(6)) ?>" class="<?= $habitWin === 6 ? 'on' : '' ?>">6m</a><a href="<?= $h($habitLink(12)) ?>" class="<?= $habitWin === 12 ? 'on' : '' ?>">12m</a></span>
                                    </th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($processedStudents as $s):
                                    $noPlan = !empty($s['no_active_plan']);
                                    $monthFee = $s['total_fee'] + $s['student_specific_fees'];
                                    $payable = $s['net_fee'] - $s['concession_amount'];
                                    $other = $s['paid_amount'] - $s['core_paid_amount'];
                                    $sc = $s['score'];
                                    $q = $noPlan ? 'noplan' : ($s['due_amount'] > 0.5 ? 'due' : 'clear');
                                    if ($s['due_amount'] < -0.5) $q .= ' credit';
                                    if (!$noPlan && $s['due_amount'] > 0.5 && in_array($sc['band'], ['risk', 'irregular'], true)) $q .= ' risk';
                                    if (($s['concession_amount'] ?? 0) - ($s['concession_non_billable'] ?? 0) > 0.5) $q .= ' conc';
                                    // What makes up this month's fee, its concessions and what was paid (for the two breakdown windows)
                                    $feeLines = [];
                                    if (!$noPlan) {
                                        if ($s['admission_fee'] > 0) $feeLines[] = ['label' => 'Admission fee', 'amount' => (float)$s['admission_fee'], 'note' => 'Charged each April and in the admission month'];
                                        $feeLines[] = ['label' => 'Monthly fee', 'amount' => (float)$s['monthly_fee'], 'note' => $s['plan_class'] . ' · ' . $s['plan_type']];
                                        if ($s['miscellaneous'] != 0) $feeLines[] = ['label' => 'Other fee in the structure', 'amount' => (float)$s['miscellaneous'], 'note' => ''];
                                        foreach ($s['student_specific_details'] as $dd) $feeLines[] = ['label' => $dd['category'], 'amount' => (float)$dd['amount'], 'note' => trim('Student-specific' . (!empty($dd['remarks']) ? ' · ' . $dd['remarks'] : ''))];
                                    }
                                    $concLines = array_map(fn($ci) => ['label' => $concLabel[$ci['cat']] ?? ucwords(str_replace('_', ' ', $ci['cat'])), 'amount' => $ci['amount'], 'nb' => $ci['cat'] === 'non_billable',
                                        'note' => trim(date('d M Y', strtotime($ci['from'])) . ' → ' . ($ci['until'] ? date('d M Y', strtotime($ci['until'])) : 'ongoing') . ($ci['reason'] !== '' ? ' · ' . $ci['reason'] : ''))], $s['concession_items'] ?? []);
                                    $feeJson = $h(json_encode(['fee' => $feeLines, 'conc' => $concLines, 'carry' => (float)$s['carry_forward'], 'payable' => $noPlan ? 0 : (float)$payable], JSON_UNESCAPED_UNICODE));
                                    $paidJson = $h(json_encode(['items' => array_map(fn($pi) => ['label' => $pi['category'], 'amount' => $pi['amount'], 'date' => date('d M Y', strtotime($pi['date'])), 'mode' => ucfirst($pi['mode']), 'core' => $pi['core']], $s['pay_items'] ?? []),
                                        'payable' => $noPlan ? 0 : (float)$payable, 'due' => (float)$s['due_amount']], JSON_UNESCAPED_UNICODE));
                                ?>
                                    <tr data-q="<?= $q ?>" data-band="<?= $h($sc['band']) ?>" data-id="<?= $h($s['student_id']) ?>"
                                        data-search="<?= $h(strtolower($s['studentname'] . ' ' . $s['student_id'] . ' ' . $s['contact'])) ?>"
                                        data-name="<?= $h(strtolower($s['studentname'])) ?>" data-cls="<?= $h($s['class']) ?>" data-fee="<?= (float)$monthFee ?>"
                                        data-conc="<?= (float)$s['concession_amount'] ?>" data-carry="<?= (float)$s['carry_forward'] ?>" data-pay="<?= (float)$payable ?>"
                                        data-paid="<?= (float)$s['core_paid_amount'] ?>" data-due="<?= (float)$s['due_amount'] ?>" data-score="<?= $sc['score'] ?? -1 ?>">
                                        <td><input type="checkbox" class="form-check-input row-sel" value="<?= $h($s['student_id']) ?>" data-label="<?= $h($s['studentname'] . ' (' . $s['student_id'] . ')') ?>"></td>
                                        <td>
                                            <div class="nm"><?= $h($s['studentname']) ?></div>
                                            <div class="muted"><?= $h($s['student_id']) ?> · <a href="tel:<?= $h($s['contact']) ?>" class="muted"><?= $h($s['contact']) ?></a></div>
                                            <div class="muted">DOA <?= $h(date('d M Y', strtotime($s['doa_raw']))) ?></div>
                                        </td>
                                        <td>
                                            <?php if ($noPlan): ?>
                                                <span class="fc-chip grey" title="No class/plan tagged for this month">No active plan</span>
                                                <div class="muted">Class <?= $h($s['class']) ?></div>
                                            <?php else: ?>
                                                <div><?= $h($s['plan_class']) ?> · <?= $h($s['plan_type']) ?></div>
                                                <div class="muted"><?= $s['location_name'] !== null ? $h($s['location_name']) : 'No location' ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num fc-fee-click"
                                            data-breakdown="<?= $feeJson ?>"
                                            data-carry="<?= (float)$s['carry_forward'] ?>"
                                            data-student-name="<?= $h($s['studentname']) ?>"
                                            data-student-id="<?= $h($s['student_id']) ?>"
                                            data-class="<?= $h($noPlan ? $s['class'] : $s['plan_class']) ?>"
                                            data-plan="<?= $h($noPlan ? '' : $s['plan_type']) ?>"
                                            data-location="<?= $h($noPlan ? '' : ($s['location_name'] ?? '')) ?>"
                                            title="Click here to see the fee breakdown">
                                            <span class="fc-fee-value"><?= $noPlan ? $rs(0) : $rs($monthFee) ?></span>
                                            <?php if ($s['admission_fee'] > 0 || $s['student_specific_fees'] != 0 || $s['miscellaneous'] != 0): ?>
                                                <i class="bi bi-list-ul text-muted small" title="Click to see the fee breakdown"></i>
                                            <?php endif; ?>
                                            <?php if ($s['concession_amount'] > 0): ?>
                                                <div class="muted" title="Concession">−<?= $rs($s['concession_amount']) ?> conc.</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num"><?= abs($s['carry_forward']) < 0.5 ? $rs(0) : ($s['carry_forward'] < 0 ? '<span class="cr" title="Paid in advance">' . $rs(-$s['carry_forward']) . ' Cr</span>' : $rs($s['carry_forward'])) ?></td>
                                        <td class="num"><?= $noPlan ? $rs(0) : ($payable < -0.5 ? '<span class="cr">' . $rs(-$payable) . ' Cr</span>' : $rs($payable)) ?></td>
                                        <td class="num fc-paid-click" title="Click here to see the paid breakdown"
                                            data-breakdown="<?= $paidJson ?>"
                                            data-student-name="<?= $h($s['studentname']) ?>"
                                            data-student-id="<?= $h($s['student_id']) ?>">
                                            <?= $s['core_paid_amount'] > 0 ? $rs($s['core_paid_amount']) : $rs(0) ?>
                                            <?php if (abs($other) > 0.001): ?>
                                                <div class="muted" title="Other charges paid this month (exam, uniform, etc.)">+<?= $rs($other) ?> other</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num">
                                            <?php if ($s['due_amount'] > 0.5): ?><span class="due"><?= $rs($s['due_amount']) ?></span>
                                            <?php elseif ($s['due_amount'] < -0.5): ?><span class="cr"><?= $rs(-$s['due_amount']) ?> Cr</span>
                                            <?php else: ?><span class="fc-chip ok"><i class="bi bi-check2"></i> Paid</span><?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            // The chosen window (6 or 12 months), ending at the selected month – the same months the score uses
                                            $habitMonths = array_slice(($sc['months'] ?? []), -$habitWin);
                                            $habitJson = htmlspecialchars(json_encode(array_map(function ($mo) use ($statusLabel) {
                                                $status = $mo['status'] ?? 'open';
                                                $tone = in_array($status, ['ontime'], true) ? 'ontime' : (in_array($status, ['late', 'cleared'], true) ? 'late' : (in_array($status, ['unpaid', 'partial'], true) ? 'unpaid' : 'pending'));
                                                // when it was paid, so the whole picture is in one place
                                                $dt = fn($x) => $x ? date('d M', strtotime($x)) : '';
                                                $rsH = fn($v) => '₹' . number_format((float)$v, 0);
                                                $c = $mo['cleared_on'] ?? null; $lp = $mo['last_paid'] ?? null;
                                                $detail = match ($status) {
                                                    'ontime', 'late' => $c ? 'paid on ' . $dt($c) : '',
                                                    'cleared' => $c ? 'paid in ' . date('M Y', strtotime($c)) . ' (' . $dt($c) . ')' : '',
                                                    'partial' => $rsH($mo['paid']) . ' of ' . $rsH($mo['fee']) . ($lp ? ' · last paid ' . date('d M Y', strtotime($lp)) : ''),
                                                    'unpaid' => $rsH($mo['fee']) . ' not paid',
                                                    default => ($mo['paid'] ?? 0) > 0 ? $rsH($mo['paid']) . ' of ' . $rsH($mo['fee']) . ' paid so far' . ($lp ? ' (' . $dt($lp) . ')' : '') : '',
                                                };
                                                return ['month' => date('M Y', strtotime($mo['ym'] . '-01')), 'status' => $statusLabel[$status] ?? 'Not yet due', 'detail' => $detail, 'tone' => $tone, 'points' => $mo['pts']];
                                            }, $habitMonths), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                            $habitName = $sc['score'] === null ? 'New' : $bandLabel[$sc['band']];
                                            $curMo = null;
                                            foreach ($sc['months'] ?? [] as $mo) if ($mo['ym'] === $selYm) $curMo = $mo;
                                            ?>
                                            <button type="button" class="fc-score payment-habit" data-student-name="<?= $h($s['studentname']) ?>" data-habit="<?= $habitJson ?>" data-band="<?= $h($habitName) ?>" data-bandkey="<?= $h($sc['band']) ?>" data-scorev="<?= $h($sc['score'] ?? '') ?>" data-trend="<?= $h($sc['trend'] ?? 'flat') ?>"
                                                data-cur="<?= $h($curMo ? ($statusLabel[$curMo['status']] ?? '') . ($curMo['pts'] !== null ? ' · ' . $curMo['pts'] . ' points' : '') : 'Not billed this month') ?>" title="Click to view the six-month payment pattern">
                                                <span>
                                                    <span class="fc-habit-dots <?= $habitWin === 12 ? 'w12' : '' ?>">
                                                        <?php foreach ($habitMonths as $mo):
                                                            $st = $mo['status'] ?? 'open';
                                                            $tone = $st === 'ontime' ? 'ontime' : (in_array($st, ['late', 'cleared'], true) ? 'late' : (in_array($st, ['unpaid', 'partial'], true) ? 'unpaid' : 'pending'));
                                                        ?>
                                                            <i class="fc-habit-dot <?= $tone ?>" title="<?= $h($statusLabel[$st] ?? 'Not yet due') ?>"></i>
                                                        <?php endforeach; ?>
                                                    </span>
                                                    <span class="fc-habit-label"><?= $h($habitName) ?></span>
                                                </span>
                                            </button>
                                        </td>
                                        <td>
                                            <div class="d-flex gap-1 justify-content-end">
                                                <button type="button" class="fc-btn green sm collect-fee"
                                                    data-student-id="<?= $h($s['student_id']) ?>" data-student-name="<?= $h($s['studentname']) ?>"
                                                    data-student-class="<?= $h($s['class']) ?>" data-due-amount="<?= $h($s['due_amount']) ?>"
                                                    data-fee="<?= $h($monthFee) ?>" data-conc="<?= $h($s['concession_amount']) ?>" data-carry="<?= $h($s['carry_forward']) ?>" data-paid="<?= $h($s['core_paid_amount']) ?>"
                                                    <?= $isLocked ? 'disabled title="Fee collection is locked for this month"' : 'title="Collect fee"' ?>>
                                                    <i class="bi bi-cash-coin"></i>
                                                </button>
                                                <div class="dropdown">
                                                    <button class="fc-btn soft sm" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="More"><i class="bi bi-three-dots-vertical"></i></button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li><button class="dropdown-item view-history" data-student-id="<?= $h($s['student_id']) ?>" data-student-name="<?= $h($s['studentname']) ?>"><i class="bi bi-receipt me-1"></i> Payment history</button></li>
                                                        <li><button class="dropdown-item single-concession" data-student-id="<?= $h($s['student_id']) ?>" data-label="<?= $h($s['studentname'] . ' (' . $s['student_id'] . ')') ?>"><i class="bi bi-percent me-1"></i> Add concession</button></li>
                                                        <li><button class="dropdown-item send-whatsapp" data-student-name="<?= $h($s['studentname']) ?>" data-contact="<?= $h($s['contact']) ?>" data-due-amount="<?= $h($s['due_amount']) ?>" <?= $s['due_amount'] <= 0 ? 'disabled title="No fee due"' : '' ?>><i class="bi bi-whatsapp me-1"></i> Send reminder</button></li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr style="font-weight:700">
                                    <td></td>
                                    <td colspan="2">Total (<?= $summary['total_students'] ?>)</td>
                                    <td class="num"><?= $rs($summary['total_fee'] + array_sum(array_column($processedStudents, 'student_specific_fees'))) ?><div class="muted">−<?= $rs($summary['total_concession']) ?> conc.</div>
                                    </td>
                                    <td class="num"><?= $rs($summary['total_carry_forward']) ?></td>
                                    <td class="num"><?= $rs($summary['total_net_fee'] - $summary['total_concession']) ?></td>
                                    <td class="num"><?= $rs($summary['total_paid']) ?></td>
                                    <td class="num"><?= $rs($summary['total_due']) ?></td>
                                    <td colspan="2"></td>
                                </tr>
                            </tfoot>
                        </table>
                        <div class="fc-empty d-none" id="noRows"><i class="bi bi-search"></i>No students match.</div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/text-refiner.js?v=1.2.0"></script>

    <!-- Score explanation -->
    <!-- Export: what to download (export_monthly_fees.php) -->
    <div class="modal fade fc-modal" id="exportModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="export_monthly_fees.php?<?= $h($filterQs) ?>" target="_blank" id="exportForm">
                <div class="modal-header">
                    <h5 class="modal-title">Export</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" style="font-size:14px">
                    <input type="hidden" name="fx" value="1"><input type="hidden" name="ids" id="fxIds"><input type="hidden" name="view_label" id="fxLabel">
                    <div class="fx-sec">Students</div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="rows" id="fxScreen" value="screen" checked><label class="form-check-label" for="fxScreen">As on screen – <b id="fxScreenN"></b> <span class="text-muted small" id="fxScreenWhat"></span></label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="rows" id="fxAll" value="all"><label class="form-check-label" for="fxAll">All <?= count($processedStudents ?? []) ?> students</label></div>
                    <div class="fx-sec">What</div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="layout" id="fxReport" value="report" checked><label class="form-check-label" for="fxReport">Fee report</label></div>
                    <div class="ms-4 mb-2" id="fxCols">
                        <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="fxDet" value="details" checked><label class="form-check-label" for="fxDet">Class, plan, contact, DOA, location</label></div>
                        <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="fxFee" value="fees" checked><label class="form-check-label" for="fxFee">Fee breakdown</label></div>
                        <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="fxPay" value="payment" checked><label class="form-check-label" for="fxPay">Paid and due</label></div>
                        <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="cols[]" id="fxHab" value="habit"><label class="form-check-label" for="fxHab">Payment habit and year score</label></div>
                    </div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="layout" id="fxFollow" value="followup"><label class="form-check-label" for="fxFollow">Follow-up list <span class="text-muted small">– only students who still owe: due, months not paid, last payment, why, and a blank Notes column for calls</span></label></div>
                    <div class="fx-sec">Format</div>
                    <div class="d-flex gap-3">
                        <div class="form-check"><input class="form-check-input" type="radio" name="format" id="fxCsv" value="csv" checked><label class="form-check-label" for="fxCsv">CSV <span class="text-muted small">(Excel)</span></label></div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="format" id="fxPdf" value="pdf"><label class="form-check-label" for="fxPdf">PDF <span class="text-muted small">(to print)</span></label></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="bi bi-download"></i> Download</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade fc-modal" id="scoreInfoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">How the score works</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" style="font-size:14px">
                    <p>Each student gets a score from 0 to 100 for <?= $h($habitText) ?>. Payments are matched to the oldest unpaid month first, then every month gets points:</p>
                    <ul class="fc-list mb-3">
                        <li><span><em class="s-ontime" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Paid in full by the month's on-time day (<?= fl_ordinal($ontimeDay) ?> this month)</span><b>100</b></li>
                        <li><span><em class="s-late" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Paid in full later in the same month</span><b>70</b></li>
                        <li><span><em class="s-cleared" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Paid in full in a later month</span><b>40</b></li>
                        <li><span><em class="s-partial" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Only part paid so far</span><b>up to 30</b></li>
                        <li><span><em class="s-unpaid" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Nothing paid</span><b>0</b></li>
                    </ul>
                    <p class="mb-1">The score is the average. A month that is still running and not yet paid is not counted. The arrow compares the last 3 months with the 3 before them.</p>
                    <p class="mb-0 fc-sub">85+ Excellent · 65–84 Good · 40–64 Irregular · below 40 At risk. Hover a score to see each month.</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Six-month Payment Habit Details -->
    <div class="modal fade fc-modal" id="habitModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Payment habit</h5>
                        <div class="fc-sub" id="habitStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="fc-hb-top">
                        <div class="fc-hb-score"><span id="habitScore">–</span><small>/ 100</small></div>
                        <div>
                            <div class="fc-hb-band" id="habitBand"></div>
                            <div class="fc-sub" id="habitTrend"></div>
                            <div class="fc-sub" id="habitCur"></div>
                        </div>
                    </div>
                    <div class="fc-sub mb-2"><?= $h(ucfirst($habitText)) ?>. The score is the average of the points below.</div>
                    <div id="habitDetails" class="fc-bk"></div>
                    <div class="d-flex flex-wrap gap-3 fc-sub mt-3">
                        <span><i class="fc-habit-dot ontime"></i> On time</span>
                        <span><i class="fc-habit-dot late"></i> Late</span>
                        <span><i class="fc-habit-dot unpaid"></i> Unpaid or part paid</span>
                        <span><i class="fc-habit-dot pending"></i> Not yet due</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Fee Breakdown Modal -->
    <div class="modal fade fc-modal" id="feeBreakdownModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Fee for <?= $h($month . ' ' . $year) ?></h5>
                        <div class="fc-sub" id="feeBreakdownStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="feeBreakdownDetails"></div>
            </div>
        </div>
    </div>

    <!-- Paid Breakdown Modal -->
    <div class="modal fade fc-modal" id="paidBreakdownModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Paid for <?= $h($month . ' ' . $year) ?></h5>
                        <div class="fc-sub" id="paidBreakdownStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="paidBreakdownDetails"></div>
            </div>
        </div>
    </div>

    <!-- Collection health: what it means and how it has gone -->
    <div class="modal fade fc-modal" id="healthModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Collection health</h5>
                        <div class="fc-sub">For the students in this view · <?= $h($summary['year']['cur_label'] ?? '') ?> compared with <?= $h($summary['year']['prev_label'] ?? '') ?></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php
                    $hcur = array_values(array_filter($summary['health']['cur'] ?? [], fn($v) => $v !== null));
                    $hprev = array_values(array_filter($summary['health']['prev'] ?? [], fn($v) => $v !== null));
                    $havg = fn($a) => $a ? (int)round(array_sum($a) / count($a)) : null;
                    ?>
                    <div class="fc-hm-stats">
                        <div><div class="k">Now</div><div class="v"><?= $avg ?? '–' ?><small>/100</small></div><div class="fc-sub"><?= $h($health[1] ?? '') ?></div></div>
                        <div><div class="k">This year so far</div><div class="v"><?= $havg($hcur) ?? '–' ?><small>/100</small></div><div class="fc-sub">Average of the months below</div></div>
                        <div><div class="k">Last year</div><div class="v"><?= $havg($hprev) ?? '–' ?><small>/100</small></div><div class="fc-sub">Same students, <?= $h($summary['year']['prev_label'] ?? '') ?></div></div>
                    </div>
                    <div style="position:relative;height:240px" class="my-3"><canvas id="healthChart" aria-label="Collection health by month, this year and last year" role="img"></canvas></div>
                    <div class="fc-hm-how">
                        <h6>How the score is worked out</h6>
                        <ol>
                            <li>Every student gets a payment habit score from 0 to 100 for <?= $h($habitWin === 12 ? 'the academic year so far (from April)' : 'the last 6 months') ?>: paid in full by the month's on-time day = 100, later in the same month = 70, in a later month = 40, part paid = up to 30, not paid = 0. A month that is still running and unpaid is not counted.</li>
                            <li>Collection health is the <b>average of those scores</b> for the students on this page.</li>
                            <li>The graph shows that average at the end of each month, judged with the payments that had come in by then, so a month does not change later.</li>
                        </ol>
                        <div class="fc-hm-bands"><span class="ok">70–100 Healthy</span><span class="warn">50–69 Needs attention</span><span class="bad">below 50 Critical</span></div>
                        <p class="fc-sub mb-0 mt-2">For the person responsible for fee collection, this can be used as a KRA: keep the score in the Healthy band and above last year's line. Choose a centre or class in the filters to see one group.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
        <!-- On-time day per month (Admin) -->
        <div class="modal fade fc-modal" id="ontimeModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="ontimeForm">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title">On-time payment day</h5>
                            <div class="fc-sub">A fee paid in full by this day counts as on time. Leave a month empty to use the <?= fl_ordinal(FL_ONTIME_DAY) ?>.</div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <?php if (!$ontimeHasTable): ?><div class="alert alert-warning py-2 small">Run <code>migrations/fee_ontime_days.sql</code> first to save days.</div><?php endif; ?>
                        <div class="fc-ot-grid">
                            <?php for ($i = 0; $i < 12; $i++): $ym = fl_add_months($ayFirst, $i); ?>
                                <label class="<?= $ym === $selYm ? 'cur' : '' ?>"><span><?= $h(date('F Y', strtotime($ym . '-01'))) ?></span>
                                    <input type="number" class="form-control form-control-sm" name="day[<?= $h($ym) ?>]" min="1" max="28" step="1" placeholder="<?= FL_ONTIME_DAY ?>" value="<?= isset($ontimeMap[$ym]) ? (int)$ontimeMap[$ym] : '' ?>"></label>
                            <?php endfor; ?>
                        </div>
                        <div class="fc-sub mt-2">Changing a day changes the payment habit scores for that month for every student.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="fc-btn soft" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="fc-btn blue"><i class="bi bi-check2"></i> Save</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Payment History Modal -->
    <div class="modal fade fc-modal" id="historyModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-receipt"></i> Payment history <span id="historyStudentName" class="d-none"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="historyContent"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Concession Modal (one student or many) -->
    <div class="modal fade fc-modal" id="concessionModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-percent"></i> Add concession</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="concessionForm" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-semibold mb-1" id="concWhoLabel">Student</label>
                            <!-- one student, already chosen -->
                            <div class="fc-concone d-none" id="concOne"></div>
                            <!-- several students, already chosen in the list -->
                            <div class="d-none" id="concMany">
                                <div class="fc-selchips" id="concChips"></div>
                                <div class="fc-sub mt-1">Each student gets the same concession, saved as their own entry. Remove anyone with ×.</div>
                            </div>
                            <!-- nobody chosen yet: pick one -->
                            <div class="d-none" id="concPickWrap">
                                <select class="form-select" id="concPick" multiple>
                                    <?php foreach ($processedStudents as $s): ?>
                                        <option value="<?= $h($s['student_id']) ?>"><?= $h($s['studentname'] . ' (' . $s['student_id'] . ') · ' . $s['class']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="fc-sub mt-1">Pick one student, or several to give each the same concession.</div>
                            </div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="concessionCategory" class="form-label fw-semibold">Type</label>
                                <div class="d-flex gap-2">
                                    <select class="form-select" id="concessionCategory" name="concession_category" required>
                                        <option value="">Select type</option>
                                        <option value="non_billable">Non-Billable Adjustment</option>
                                        <option value="rounding_off">Rounding Off Adjustment</option>
                                        <option value="financial_hardship">Financial Hardship / Economic Background</option>
                                        <option value="sibling">Sibling Concession</option>
                                        <option value="staff_child">Staff Child Concession</option>
                                        <option value="special_talent">Special Talent / Merit-Based</option>
                                        <option value="early_bird">Promotional / Early Bird Offer</option>
                                        <option value="scholarship">Scholarship-Based</option>
                                        <option value="referral">Referral / Community Support</option>
                                        <option value="special_case">Special Cases / Discretionary</option>
                                    </select>
                                    <button type="button" class="fc-btn soft" data-bs-toggle="modal" data-bs-target="#concessionInfoModal" title="What each type means"><i class="bi bi-info-circle"></i></button>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label for="concessionFromMonth" class="form-label fw-semibold">From month</label>
                                <input type="month" class="form-control" id="concessionFromMonth" required>
                                <input type="hidden" name="effective_from" id="effectiveFrom">
                            </div>
                            <div class="col-md-3">
                                <label for="concessionUntilMonth" class="form-label fw-semibold">Until month</label>
                                <input type="month" class="form-control" id="concessionUntilMonth">
                                <input type="hidden" name="effective_until" id="effectiveUntil">
                                <div class="fc-sub">Leave empty = no end</div>
                            </div>
                            <div class="col-12 d-none" id="concPastHint">
                                <div class="fc-sub" style="background:#eef3fd;border-radius:8px;padding:6px 10px;color:#1d4ab0"><i class="bi bi-info-circle"></i> To waive unpaid dues, choose the months being waived (they can be in the past) and enter that month's amount, for example April–June at ₹700 a month. Don't add it as one large amount in a later month.</div>
                            </div>
                            <div class="col-md-7">
                                <label for="concessionReason" class="form-label fw-semibold">Reason</label>
                                <textarea class="form-control" id="concessionReason" name="reason" rows="2" required></textarea>
                            </div>
                            <div class="col-md-5">
                                <label for="supportingDocument" class="form-label fw-semibold">Supporting document <span class="fc-sub" id="docReq"></span></label>
                                <input type="file" class="form-control" id="supportingDocument" name="supporting_document">
                            </div>
                        </div>
                        <label class="form-label fw-semibold">Amount per month</label>
                        <div class="row g-2">
                            <?php foreach ($categories as $c): ?>
                                <div class="col-md-4">
                                    <div class="input-group">
                                        <span class="input-group-text" style="min-width:120px"><?= $h($c['category_name']) ?></span>
                                        <input type="hidden" name="category_ids[]" value="<?= $h($c['id']) ?>">
                                        <input type="number" class="form-control text-end concession-amount" name="concession_amounts[]" min="0" step="0.01" value="0">
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="fc-sub mt-2" id="concTotal"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="fc-btn soft" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="fc-btn blue"><i class="bi bi-check2"></i> <span id="concSaveLabel">Save concession</span></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Concession types -->
    <div class="modal fade fc-modal" id="concessionInfoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Concession types</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <ol>
                        <li><strong>Non-Billable Adjustment:</strong> Amount deducted from the total payable fee due to reasons like system alignment, late admission, or other administrative factors.</li>
                        <li><strong>Rounding Off Adjustment:</strong> Small fee reductions for rounding convenience (e.g., ₹4510 becomes ₹4500).</li>
                        <li><strong>Financial Hardship / Economic Background:</strong> Support for students from economically weaker backgrounds. May require documentation.</li>
                        <li><strong>Sibling Concession:</strong> Discount for families with multiple children enrolled. Typically applies to the 2nd or 3rd child.</li>
                        <li><strong>Staff Child Concession:</strong> Reduced fees for children of school staff or teachers.</li>
                        <li><strong>Special Talent / Merit-Based:</strong> Given for academic or extracurricular excellence (e.g., scoring 90%+ or excelling in sports).</li>
                        <li><strong>Promotional / Early Bird Offer:</strong> Time-limited discount for early enrollments or during specific campaigns.</li>
                        <li><strong>Scholarship-Based:</strong> Based on internal tests or government scholarship eligibility. Requires verification.</li>
                        <li><strong>Referral / Community Support:</strong> Offered when a student joins due to a parent referral or NGO/community initiative.</li>
                        <li><strong>Special Cases / Discretionary:</strong> Unique cases like parent death, medical emergencies, orphan students, etc. Requires approval.</li>
                    </ol>
                </div>
                <div class="modal-footer">
                    <button class="fc-btn blue" data-bs-target="#concessionModal" data-bs-toggle="modal">Back to concession form</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Payment Modal -->
    <div class="modal fade fc-modal" id="paymentModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-cash"></i> Collect fee · <span id="paymentStudentName"></span> <small class="fc-sub" id="paymentStudentClass"></small></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" id="paymentForm">
                    <input type="hidden" name="submit_payment" value="1">
                    <input type="hidden" id="paymentStudentId" name="student_id">
                    <input type="hidden" name="month" value="<?= $h($month) ?>">
                    <input type="hidden" name="year" value="<?= $h($year) ?>">
                    <div class="modal-body">
                        <div class="fc-sumgrid">
                            <div><small>This month</small><b id="pmFee"></b></div>
                            <div><small>Concession</small><b id="pmConc"></b></div>
                            <div><small>Brought forward</small><b id="pmCarry"></b></div>
                            <div><small>Paid already</small><b id="pmPaid"></b></div>
                            <div style="background:#fdecea"><small>Due now</small><b id="paymentDueAmount"></b></div>
                        </div>

                        <div id="feeLoading" class="text-center py-4 d-none">
                            <div class="spinner-border text-primary" role="status"></div>
                        </div>
                        <div id="feeError" class="text-center text-danger py-3 d-none">Could not load fee details. Please try again.</div>
                        <div class="fee-table-container d-none">
                            <div class="fc-payrow fc-payhead"><span>Fee</span><span>Method</span><span>Amount</span><span>Reference (online)</span><span></span></div>
                            <div id="feeMain"></div>
                            <div id="feeOther"></div>
                            <button type="button" class="fc-other-toggle" id="addOther"><i class="bi bi-plus-lg"></i> Add other charge</button>
                            <div class="fc-totals">
                                <span>Cash <b id="totalCashAmount">₹0.00</b></span>
                                <span>Online <b id="totalOnlineAmount">₹0.00</b></span>
                                <span>Total <b id="totalPayNow">₹0.00</b></span>
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-4">
                                <label for="paymentDate" class="form-label fw-semibold">Payment date</label>
                                <input type="date" class="form-control" id="paymentDate" name="payment_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label for="collectorId" class="form-label fw-semibold">Collected by</label>
                                <?php if ($role === 'Admin'): ?>
                                    <select class="form-select" id="collectorId" name="collected_by" required>
                                        <?php foreach ($collectors as $col): ?>
                                            <option value="<?= $h($col['associatenumber']) ?>" <?= $col['associatenumber'] == $associatenumber ? 'selected' : '' ?>><?= $h($col['fullname']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="text" class="form-control" value="<?= $h($fullname ?? $associatenumber) ?>" disabled>
                                    <input type="hidden" name="collected_by" value="<?= $h($associatenumber) ?>">
                                <?php endif; ?>
                            </div>
                            <div class="col-md-4">
                                <label for="paymentNotes" class="form-label fw-semibold">Notes</label>
                                <textarea class="form-control" id="paymentNotes" name="notes" rows="1"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="fc-btn soft" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="fc-btn blue"><i class="bi bi-check2"></i> Save payment</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        const FC = {
            month: <?= json_encode($month) ?>,
            year: <?= json_encode($year) ?>,
            coreCats: ['Admission Fee', 'Monthly Fee']
        };
        const inr = (v, d = 2) => '₹' + Number(Math.abs(v) || 0).toLocaleString('en-IN', {
            minimumFractionDigits: d,
            maximumFractionDigits: d
        });
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        } [c]));

        // Keep the current filters when posting, so we come back to the same list
        function appendFilters(fd) {
            const p = new URLSearchParams(window.location.search);
            p.forEach((v, k) => fd.append(k, v));
            if (!p.has('status')) fd.append('status', 'Active');
            if (!p.has('month_year')) fd.append('month_year', FC.year + '-' + <?= json_encode($monthNumber) ?>);
            return fd;
        }

        $(function() {
            // ---------- Filters ----------
            const s2 = (sel, url, ph, extra = {}) => $(sel).select2(Object.assign({
                ajax: {
                    url,
                    dataType: 'json',
                    delay: 250,
                    data: p => ({
                        q: p.term
                    }),
                    processResults: d => ({
                        results: d.results
                    }),
                    cache: true
                },
                placeholder: ph,
                minimumInputLength: 0,
                width: '100%'
            }, extra));
            s2('#classSelect', 'fetch_class.php', 'All');
            s2('#categorySelect', 'fetch_category.php', 'All');

            function initStudentSelect(status) {
                $('#student-select').select2({
                    ajax: {
                        url: 'fetch_students.php',
                        dataType: 'json',
                        delay: 250,
                        data: p => ({
                            q: p.term,
                            status
                        }),
                        processResults: d => ({
                            results: d.results
                        }),
                        cache: true
                    },
                    minimumInputLength: 2,
                    placeholder: 'ID or name',
                    width: '100%'
                });
            }
            initStudentSelect($('#fStatus').val());
            $('#fStatus').on('change', function() {
                $('#student-select').select2('destroy').empty();
                initStudentSelect(this.value);
            });
            $('#filterForm').on('submit', function(e) {
                const any = ($('#classSelect').val() || []).length || ($('#student-select').val() || []).length ||
                    ($('#categorySelect').val() || []).length || $('#fLocation').val();
                if (!any) {
                    e.preventDefault();
                    alert('Please choose at least a class, category, location or student.');
                }
            });

            // ---------- Month picker ----------
            const selYm = <?= json_encode($selYm) ?>,
                todayYm = <?= json_encode(date('Y-m')) ?>;
            let mpYear = parseInt(selYm.slice(0, 4), 10);
            const mNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

            function goMonth(ym) {
                const p = new URLSearchParams(window.location.search);
                p.set('month_year', ym);
                window.location.href = 'fee_collection.php?' + p.toString();
            }

            function drawMp() {
                $('#mpYear').text(mpYear);
                $('#mpGrid').html(mNames.map((n, i) => {
                    const ym = mpYear + '-' + String(i + 1).padStart(2, '0');
                    return `<button type="button" data-ym="${ym}" class="${ym === selYm ? 'cur' : ''} ${ym === todayYm ? 'today' : ''}">${n}</button>`;
                }).join(''));
            }
            $('#mpToggle').on('click', function(e) {
                e.stopPropagation();
                mpYear = parseInt(selYm.slice(0, 4), 10);
                drawMp();
                $('#monthPicker').toggleClass('on');
                $(this).toggleClass('on', $('#monthPicker').hasClass('on'));
            });
            $('#monthPicker').on('click', e => e.stopPropagation());
            $('#monthPicker').on('click', '[data-y]', function() {
                mpYear += parseInt(this.dataset.y, 10);
                drawMp();
            });
            $('#mpGrid').on('click', 'button', function() {
                goMonth(this.dataset.ym);
            });
            $('#mpThis').on('click', () => goMonth(todayYm));
            $(document).on('click', () => {
                $('#monthPicker').removeClass('on');
                $('#mpToggle').removeClass('on');
            });
            $(document).on('keydown', e => {
                if (e.key === 'Escape') $('#monthPicker').removeClass('on');
            });

            // ---------- Year chart ----------
            const YEAR = <?= json_encode($summary['year'] ?? null) ?>;
            let chartMade = false;

            function makeYearChart() {
                if (chartMade || !YEAR || !window.Chart || !document.getElementById('yearChart')) return;
                chartMade = true;
                const metricText = {
                    ontime: 'paid on time',
                    inmonth: 'paid within month',
                    collected: 'of fee collected'
                };
                let metric = 'ontime';
                let unit = 'pct';    // pct | amt (amount only for Collected)
                const amt = () => metric === 'collected' && unit === 'amt';
                const pick = arr => arr.map(v => v ? (amt() ? v.paid : v[metric]) : null);
                const inr = n => '₹' + Math.round(n).toLocaleString('en-IN');
                const short = n => n >= 100000 ? '₹' + (n / 100000).toFixed(n % 100000 ? 1 : 0) + 'L' : (n >= 1000 ? '₹' + (n / 1000).toFixed(n % 1000 ? 1 : 0) + 'k' : '₹' + n);
                const chart = new Chart(document.getElementById('yearChart'), {
                    type: 'line',
                    data: {
                        labels: YEAR.labels,
                        datasets: [{
                            label: YEAR.cur_label,
                            data: pick(YEAR.cur),
                            borderColor: '#1a73e8',
                            backgroundColor: 'rgba(26,115,232,.08)',
                            fill: true,
                            tension: .35,
                            borderWidth: 2.5,
                            pointRadius: 3,
                            pointBackgroundColor: '#1a73e8',
                            spanGaps: false
                        }, {
                            label: YEAR.prev_label,
                            data: pick(YEAR.prev),
                            borderColor: '#9aa0a6',
                            borderDash: [5, 4],
                            tension: .35,
                            borderWidth: 2,
                            pointRadius: 2,
                            pointBackgroundColor: '#9aa0a6',
                            fill: false
                        }]
                    },
                    options: {
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        scales: {
                            y: {
                                min: 0,
                                suggestedMax: 100,
                                ticks: {
                                    callback: v => amt() ? short(v) : v + '%',
                                    stepSize: 25,
                                    maxTicksLimit: 6,
                                    color: '#80868b',
                                    font: {
                                        size: 11
                                    }
                                },
                                grid: {
                                    color: '#f1f3f4'
                                },
                                border: {
                                    display: false
                                }
                            },
                            x: {
                                ticks: {
                                    color: '#80868b',
                                    font: {
                                        size: 11
                                    }
                                },
                                grid: {
                                    display: false
                                }
                            }
                        },
                        plugins: {
                            legend: {
                                position: 'bottom',
                                labels: {
                                    boxWidth: 18,
                                    boxHeight: 2,
                                    color: '#3c4043',
                                    font: {
                                        size: 12
                                    }
                                }
                            },
                            tooltip: {
                                callbacks: {
                                    label: c => {
                                        const v = (c.datasetIndex ? YEAR.prev : YEAR.cur)[c.dataIndex];
                                        if (!v) return null;
                                        if (amt()) return ` ${c.dataset.label}: ${inr(v.paid)} collected of ${inr(v.due)} due (${v.collected ?? 0}%)`;
                                        const extra = metric === 'collected' ? ` (₹${v.paid.toLocaleString('en-IN')} of ₹${v.due.toLocaleString('en-IN')}: fee ₹${v.fee.toLocaleString('en-IN')} + arrears ₹${v.arrears.toLocaleString('en-IN')})` :
                                            ` (${metric === 'ontime' ? v.ontime_n : v.inmonth_n} of ${v.billed} students)`;
                                        return ` ${c.dataset.label}: ${c.parsed.y}% ${metricText[metric]}${extra}`;
                                    }
                                }
                            }
                        }
                    }
                });
                $('#yearMetric').on('click', 'button', function() {
                    $('#yearMetric button').removeClass('on');
                    $(this).addClass('on');
                    metric = this.dataset.m;
                    $('#yearUnit').toggle(metric === 'collected');
                    redraw();
                });
                $('#yearUnit').on('click', 'button', function() {
                    $('#yearUnit button').removeClass('on');
                    $(this).addClass('on');
                    unit = this.dataset.u;
                    redraw();
                });
                function redraw() {
                    chart.data.datasets[0].data = pick(YEAR.cur);
                    chart.data.datasets[1].data = pick(YEAR.prev);
                    chart.options.scales.y.suggestedMax = amt() ? undefined : 100;
                    chart.options.scales.y.ticks.stepSize = amt() ? undefined : 25;
                    chart.update();
                }
            }

            function setInsights(open) {
                $('#insights').css('display', open ? '' : 'none');
                $('#toggleInsights').attr('aria-expanded', open).toggleClass('blue', open).toggleClass('soft', !open)
                    .find('span').text(open ? 'Hide insights' : 'Show insights');
                if (open) makeYearChart();
                try {
                    localStorage.setItem('fcInsights', open ? '1' : '0');
                } catch (e) {}
            }
            $('#toggleInsights').on('click', function() {
                setInsights($('#insights').css('display') === 'none');
            });
            try {
                if (localStorage.getItem('fcInsights') === '1') setInsights(true);
            } catch (e) {}

            $('#kpiFollow').on('click', function(e) {
                e.preventDefault();
                $('#quickFilter .fc-pill[data-q="risk"]').trigger('click');
                document.getElementById('feeTable').scrollIntoView({
                    behavior: 'smooth'
                });
            });

            // ---------- Table: quick filters, search, sort, select ----------
            const $rows = $('#feeTable tbody tr');
            let quick = 'all',
                band = null;

            function applyFilter() {
                const term = ($('#tableSearch').val() || '').toLowerCase().trim();
                let shown = 0;
                $rows.each(function() {
                    const q = (this.dataset.q || '').split(' ');
                    const ok = (quick === 'all' || q.includes(quick)) && (!band || this.dataset.band === band) &&
                        (!term || this.dataset.search.includes(term));
                    this.style.display = ok ? '' : 'none';
                    if (ok) shown++;
                });
                $('#noRows').toggleClass('d-none', shown > 0);
                syncSel();
            }
            $('#quickFilter').on('click', '.fc-pill', function() {
                $('#quickFilter .fc-pill').removeClass('on');
                $(this).addClass('on');
                quick = this.dataset.q;
                band = null;
                applyFilter();
            });
            $('.fc-pill-band').on('click', function() {
                band = band === this.dataset.band ? null : this.dataset.band;
                $('#quickFilter .fc-pill').removeClass('on');
                $('#quickFilter .fc-pill[data-q="all"]').addClass('on');
                quick = 'all';
                applyFilter();
                document.getElementById('feeTable').scrollIntoView({
                    behavior: 'smooth'
                });
            });
            $('#tableSearch').on('input', applyFilter);

            let sortKey = null,
                sortDir = 1;
            $('#feeTable th[data-sort]').on('click', function(e) {
                if (e.target.closest('.fc-hwin')) return;   // the 6m / 12m switch is a link, not a sort
                const k = this.dataset.sort;
                sortDir = sortKey === k ? -sortDir : (['name', 'cls'].includes(k) ? 1 : -1);
                sortKey = k;
                const arr = $rows.get().sort((a, b) => {
                    const x = a.dataset[k],
                        y = b.dataset[k];
                    if (k === 'score') {
                        // by the payment habit score (hidden from the table); students with no history always last
                        const sx = parseFloat(x), sy = parseFloat(y);
                        if ((sx < 0) !== (sy < 0)) return sx < 0 ? 1 : -1;
                        return ((sx - sy) * sortDir) || a.dataset.name.localeCompare(b.dataset.name);
                    }
                    const nx = parseFloat(x),
                        ny = parseFloat(y);
                    return ((isNaN(nx) || isNaN(ny) ? x.localeCompare(y) : nx - ny) * sortDir) || a.dataset.name.localeCompare(b.dataset.name);
                });
                $('#feeTable tbody').append(arr);
            });

            function selected() {
                return $('.row-sel:checked').map(function() {
                    return {
                        id: this.value,
                        label: this.dataset.label
                    };
                }).get();
            }

            function syncSel() {
                const n = $('.row-sel:checked').length;
                $('#bulkCount').text(n);
                $('#bulkBar').toggleClass('on', n > 0);
                $('.row-sel').each(function() {
                    $(this).closest('tr').toggleClass('sel', this.checked);
                });
                const vis = $('#feeTable tbody tr:visible .row-sel');
                $('#selAll').prop('checked', vis.length > 0 && vis.filter(':checked').length === vis.length);
            }
            $(document).on('change', '.row-sel', syncSel);
            $('#selAll').on('change', function() {
                $('#feeTable tbody tr:visible .row-sel').prop('checked', this.checked);
                syncSel();
            });
            $('#bulkClear').on('click', function() {
                $('.row-sel').prop('checked', false);
                syncSel();
            });

            // ---------- Fee and paid breakdown (a small statement: lines, subtotal, total) ----------
            const money = v => (v < 0 ? '−' : '') + inr(v, Math.abs(v) % 1 ? 2 : 0);
            const bkHead = el => {
                const parts = [el.dataset.studentName + ' (' + el.dataset.studentId + ')'];
                if (el.dataset.class) parts.push(el.dataset.plan ? el.dataset.class + ' · ' + el.dataset.plan : el.dataset.class);
                if (el.dataset.location) parts.push(el.dataset.location);
                return parts.join(' · ');
            };
            const line = (label, amt, note = '', cls = '') => `<div class="bk-line ${cls}"><div><div class="l">${esc(label)}</div>${note ? `<div class="n">${esc(note)}</div>` : ''}</div><div class="a">${amt}</div></div>`;
            $(document).on('click', '.fc-fee-click', function() {
                let d = {};
                try { d = JSON.parse(this.dataset.breakdown || '{}'); } catch (e) {}
                const fee = d.fee || [], conc = d.conc || [], carry = +d.carry || 0;
                const feeTotal = fee.reduce((t, x) => t + (+x.amount || 0), 0), concTotal = conc.reduce((t, x) => t + (+x.amount || 0), 0);
                const payable = feeTotal - concTotal + carry;
                let html = '<div class="fc-bk">';
                html += '<div class="bk-sec">This month\'s fee</div>';
                html += fee.length ? fee.map(x => line(x.label, money(x.amount), x.note)).join('') : '<div class="fc-sub py-2">No fee for this month (no plan tagged).</div>';
                html += line('Fee for the month', money(feeTotal), '', 'sub');
                if (conc.length) {
                    html += '<div class="bk-sec">Concession</div>';
                    html += conc.map(x => line(x.label + (x.nb ? ' (non-billable)' : ''), '<span class="minus">− ' + inr(x.amount, 0) + '</span>', x.note)).join('');
                    html += line('After concession', money(feeTotal - concTotal), '', 'sub');
                }
                if (Math.abs(carry) > 0.5) html += line(carry > 0 ? 'Brought forward (unpaid earlier)' : 'Advance from earlier months', carry > 0 ? '+ ' + inr(carry, 0) : '<span class="minus">− ' + inr(-carry, 0) + '</span>');
                html += `<div class="bk-total"><span>Payable this month</span><span>${payable < -0.5 ? inr(-payable, 0) + ' Cr' : inr(payable, 0)}</span></div>`;
                html += `<div class="bk-sum">${inr(feeTotal, 0)} fee${concTotal ? ' − ' + inr(concTotal, 0) + ' concession' : ''}${Math.abs(carry) > 0.5 ? (carry > 0 ? ' + ' : ' − ') + inr(Math.abs(carry), 0) + (carry > 0 ? ' brought forward' : ' advance') : ''} = <b>${payable < -0.5 ? inr(-payable, 0) + ' Cr' : inr(payable, 0)}</b></div>`;
                html += '</div>';
                $('#feeBreakdownStudentName').text(bkHead(this));
                $('#feeBreakdownDetails').html(html);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('feeBreakdownModal')).show();
            });
            $(document).on('click', '.fc-paid-click', function() {
                let d = {};
                try { d = JSON.parse(this.dataset.breakdown || '{}'); } catch (e) {}
                const items = d.items || [], core = items.filter(x => x.core), other = items.filter(x => !x.core);
                const coreTotal = core.reduce((t, x) => t + (+x.amount || 0), 0), otherTotal = other.reduce((t, x) => t + (+x.amount || 0), 0);
                const due = +d.due || 0, payable = +d.payable || 0;
                const row = x => line(x.label, inr(x.amount, 0), [x.date, x.mode].filter(Boolean).join(' · '));
                let html = '<div class="fc-bk">';
                html += '<div class="bk-sec">Towards the fee</div>';
                html += core.length ? core.map(row).join('') : '<div class="fc-sub py-2">Nothing paid towards this month\'s fee yet.</div>';
                html += line('Paid towards the fee', inr(coreTotal, 0), '', 'sub');
                if (other.length) {
                    html += '<div class="bk-sec">Other charges <span class="fc-sub fw-normal text-none">(not part of the fee due)</span></div>';
                    html += other.map(row).join('');
                    html += line('Other charges paid', inr(otherTotal, 0), '', 'sub');
                }
                html += `<div class="bk-calc">
                    <div><span>Payable this month</span><span>${payable < -0.5 ? inr(-payable, 0) + ' Cr' : inr(payable, 0)}</span></div>
                    <div><span>Paid towards the fee</span><span class="minus">− ${inr(coreTotal, 0)}</span></div>
                </div>`;
                html += `<div class="bk-total ${due > 0.5 ? 'due' : 'clear'}"><span>${due > 0.5 ? 'Still due' : (due < -0.5 ? 'Paid in advance' : 'Fully paid')}</span><span>${due < -0.5 ? inr(-due, 0) + ' Cr' : inr(Math.max(0, due), 0)}</span></div>`;
                html += '</div>';
                $('#paidBreakdownStudentName').text(this.dataset.studentName + ' (' + this.dataset.studentId + ')');
                $('#paidBreakdownDetails').html(html);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('paidBreakdownModal')).show();
            });

            // ---------- Concession (single or bulk) ----------
            const $pick = $('#concPick').select2({
                dropdownParent: $('#concessionModal'),
                placeholder: 'Search students by name or ID',
                width: '100%'
            });
            const concModal = new bootstrap.Modal(document.getElementById('concessionModal'));
            let concIds = [],
                concPickMode = false;
            const studentInfo = id => {
                const tr = document.querySelector(`#feeTable tbody tr[data-id="${CSS.escape(id)}"]`);
                const cb = tr && tr.querySelector('.row-sel');
                return {
                    label: cb ? cb.dataset.label : id,
                    cls: tr ? tr.dataset.cls : ''
                };
            };

            function drawConcWho() {
                const n = concIds.length;
                $('#concOne, #concMany, #concPickWrap').addClass('d-none');
                if (concPickMode) {
                    const k = ($pick.val() || []).length;
                    $('#concWhoLabel').text(k > 1 ? `Students (${k})` : 'Students');
                    $('#concPickWrap').removeClass('d-none');
                } else if (n === 1) {
                    const i = studentInfo(concIds[0]);
                    $('#concWhoLabel').text('Student');
                    $('#concOne').html(`<i class="bi bi-person"></i> <b>${esc(i.label)}</b>${i.cls ? ' <span class="fc-sub">· Class ' + esc(i.cls) + '</span>' : ''}`).removeClass('d-none');
                } else {
                    $('#concWhoLabel').text(`Students (${n})`);
                    $('#concChips').html(concIds.map(id => `<span class="fc-chip blue">${esc(studentInfo(id).label)} <button type="button" class="fc-chip-x" data-id="${esc(id)}" title="Remove">&times;</button></span>`).join(''));
                    $('#concMany').removeClass('d-none');
                }
                concSummary();
            }

            function openConcession(ids) {
                const loaded = $('#feeTable tbody tr').map(function() {
                    return this.dataset.id;
                }).get();
                if (loaded.length === 1) ids = loaded;
                if (ids.length === 1) {
                    concIds = ids.slice();
                    concPickMode = false;
                } else {
                    concIds = [];
                    concPickMode = true;
                    $pick.val(ids).trigger('change');
                }
                drawConcWho();
                concModal.show();
            }
            $('#openConcession').on('click', () => openConcession(selected().map(s => s.id)));
            $('#bulkConcession').on('click', () => openConcession(selected().map(s => s.id)));
            $(document).on('click', '.single-concession', function() {
                openConcession([this.dataset.studentId]);
            });
            $(document).on('click', '.fc-chip-x', function() {
                concIds = concIds.filter(x => x !== this.dataset.id);
                if (!concIds.length) concPickMode = true;
                drawConcWho();
            });
            const concTargets = () => concPickMode ? ($pick.val() || []) : concIds;

            function concSummary() {
                const n = concTargets().length;
                let per = 0;
                $('.concession-amount').each(function() {
                    per += parseFloat(this.value) || 0;
                });
                $('#concSaveLabel').text(n > 1 ? 'Save for ' + n + ' students' : 'Save concession');
                $('#concTotal').text(per > 0 ? inr(per) + ' per month' + (n > 1 ? ' for each of ' + n + ' students' : '') : '');
            }
            $pick.on('change', function() {
                if (concPickMode) {
                    const k = ($pick.val() || []).length;
                    $('#concWhoLabel').text(k > 1 ? `Students (${k})` : 'Students');
                }
                concSummary();
            });
            $(document).on('input', '.concession-amount', concSummary);

            $('#concessionCategory').on('change', function() {
                const need = this.value === 'financial_hardship';
                $('#supportingDocument').prop('required', need);
                $('#docReq').text(need ? '(required)' : '(optional)');
            }).trigger('change');

            const now = new Date();
            const curMonth = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
            // Concessions start this month or later. A Non-billable adjustment may cover past months, to waive their dues.
            const syncConcMin = () => {
                const nb = $('#concessionCategory').val() === 'non_billable';
                $('#concessionFromMonth, #concessionUntilMonth').attr('min', nb ? <?= json_encode(substr(FL_LEDGER_START, 0, 7)) ?> : curMonth);
                $('#concPastHint').toggleClass('d-none', !nb);
            };
            $('#concessionCategory').on('change', syncConcMin);
            syncConcMin();
            $('#concessionFromMonth').on('change', function() {
                $('#effectiveFrom').val(this.value ? this.value + '-01' : '');
            });
            $('#concessionUntilMonth').on('change', function() {
                if (!this.value) return $('#effectiveUntil').val('');
                const [y, m] = this.value.split('-');
                $('#effectiveUntil').val(`${y}-${m}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`);
            });

            $('#concessionForm').on('submit', function(e) {
                e.preventDefault();
                const ids = concTargets();
                if (!ids.length) return alert('Please choose at least one student.');
                let per = 0;
                $('.concession-amount').each(function() {
                    per += parseFloat(this.value) || 0;
                });
                if (per <= 0) return alert('Please enter a concession amount.');
                const fu = $('#concessionUntilMonth').val(),
                    ff = $('#concessionFromMonth').val();
                if (fu && ff && fu < ff) return alert('"Until" month is before "From" month.');
                if ($('#concessionCategory').val() === 'financial_hardship' && !$('#supportingDocument')[0].files.length) {
                    return alert('Supporting document is required for Financial Hardship concessions.');
                }
                if (ids.length > 1 && !confirm(`Give ${inr(per)} per month concession to ${ids.length} students?`)) return;
                const fd = new FormData(this);
                ids.forEach(id => fd.append('concession_students[]', id));
                appendFilters(fd);
                const $b = $(this).find('button[type=submit]'),
                    old = $b.html();
                $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
                $.ajax({
                    url: 'process_concession.php',
                    type: 'POST',
                    data: fd,
                    processData: false,
                    contentType: false,
                    dataType: 'json'
                }).done(r => {
                    if (r.success) window.location.href = r.redirect;
                    else {
                        alert(r.message);
                        $b.prop('disabled', false).html(old);
                    }
                }).fail(x => {
                    const j = x.responseJSON || {};
                    // more than the month's fee: explain, and save only if they confirm
                    if (j.need_confirm && confirm(j.message + '\n\nPress OK to save it anyway, or Cancel to change it.')) {
                        fd.set('force', '1');
                        $.ajax({ url: 'process_concession.php', type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
                            .done(r => { if (r.success) window.location.href = r.redirect; else { alert(r.message); $b.prop('disabled', false).html(old); } })
                            .fail(y => { alert('Request failed: ' + (y.responseJSON?.message || y.statusText || 'Unknown error')); $b.prop('disabled', false).html(old); });
                        return;
                    }
                    if (!j.need_confirm) alert('Request failed: ' + (j.message || x.statusText || 'Unknown error'));
                    $b.prop('disabled', false).html(old);
                });
            });

            // ---------- Collect fee ----------
            let currentDue = 0;
            const payModal = new bootstrap.Modal(document.getElementById('paymentModal'));

            let otherCats = [];

            function rowFields(id) {
                return `<select class="form-select form-select-sm payment-method" name="payment_methods[${id}]">
                        <option value="cash">Cash</option><option value="online">Online</option>
                    </select>
                    <div class="input-group input-group-sm"><span class="input-group-text">₹</span>
                        <input type="number" class="form-control text-end pay-now" name="payment_amounts[${id}]" value="" placeholder="0" min="0" step="0.01"></div>
                    <input type="text" class="form-control form-control-sm reference-number" name="reference_numbers[${id}]" placeholder="Reference no." disabled>`;
            }

            function payRow(c) {
                return `<div class="fc-payrow fee-category-row" data-category-id="${c.id}" data-name="${esc(c.name)}">
                    <span class="cat">${esc(c.name)}</span>${rowFields(c.id)}<span></span></div>`;
            }

            function freeOtherCats(exceptId) {
                const used = $('#feeOther .fee-category-row').map(function() {
                    return String(this.dataset.categoryId);
                }).get();
                return otherCats.filter(c => String(c.id) === String(exceptId) || !used.includes(String(c.id)));
            }

            function addOtherRow() {
                const free = freeOtherCats(null);
                if (!free.length) return;
                const c = free[0];
                const opts = free.map(o => `<option value="${o.id}">${esc(o.name)}</option>`).join('');
                const $r = $(`<div class="fc-payrow fee-category-row other" data-category-id="${c.id}" data-name="${esc(c.name)}">
                    <select class="form-select form-select-sm other-cat">${opts}</select>${rowFields(c.id)}
                    <button type="button" class="fc-row-x" title="Remove"><i class="bi bi-x-lg"></i></button></div>`);
                $('#feeOther').append($r);
                refreshOther();
                $r.find('.pay-now').trigger('focus');
            }

            function refreshOther() {
                $('#feeOther .fee-category-row').each(function() {
                    const cur = this.dataset.categoryId;
                    const $sel = $(this).find('.other-cat');
                    $sel.html(freeOtherCats(cur).map(o => `<option value="${o.id}">${esc(o.name)}</option>`).join('')).val(cur);
                });
                $('#addOther').toggle(freeOtherCats(null).length > 0 && otherCats.length > 0);
                totals();
            }
            $(document).on('change', '.other-cat', function() {
                const $r = $(this).closest('.fee-category-row'),
                    id = this.value;
                $r.attr('data-category-id', id)[0].dataset.categoryId = id;
                $r.attr('data-name', $(this).find(':selected').text());
                $r.find('.payment-method').attr('name', `payment_methods[${id}]`);
                $r.find('.pay-now').attr('name', `payment_amounts[${id}]`);
                $r.find('.reference-number').attr('name', `reference_numbers[${id}]`);
                refreshOther();
            });
            $(document).on('click', '.fc-row-x', function() {
                $(this).closest('.fee-category-row').remove();
                refreshOther();
            });
            $('#addOther').on('click', addOtherRow);

            function totals() {
                let t = 0,
                    cash = 0,
                    online = 0;
                $('.fee-category-row').each(function() {
                    const a = parseFloat($(this).find('.pay-now').val()) || 0;
                    t += a;
                    if ($(this).find('.payment-method').val() === 'online') online += a;
                    else cash += a;
                });
                $('#totalPayNow').text(inr(t));
                $('#totalCashAmount').text(inr(cash));
                $('#totalOnlineAmount').text(inr(online));
            }

            $(document).on('click', '.collect-fee', function() {
                const d = this.dataset;
                currentDue = parseFloat(d.dueAmount) || 0;
                $('#paymentStudentId').val(d.studentId);
                $('#paymentStudentName').text(d.studentName);
                $('#paymentStudentClass').text('· ' + d.studentClass + ' · ' + d.studentId);
                $('#pmFee').text(inr(d.fee, 0));
                $('#pmConc').text(parseFloat(d.conc) > 0 ? '−' + inr(d.conc, 0) : '–');
                $('#pmCarry').text(parseFloat(d.carry) < 0 ? inr(d.carry, 0) + ' Cr' : inr(d.carry, 0));
                $('#pmPaid').text(inr(d.paid, 0));
                $('#paymentDueAmount').text(inr(currentDue) + (currentDue < 0 ? ' Cr' : '')).css('color', currentDue > 0 ? 'var(--red)' : 'var(--green)');
                $('#paymentNotes').val('');
                $('#feeMain, #feeOther').empty();
                otherCats = [];
                $('.fee-table-container').addClass('d-none');
                $('#feeError').addClass('d-none');
                $('#feeLoading').removeClass('d-none');
                totals();
                payModal.show();
                $.getJSON('get_fee_breakdown.php', {
                    student_id: d.studentId,
                    month: FC.month,
                    year: FC.year
                }).done(r => {
                    (r.categories || []).forEach(c => {
                        if (FC.coreCats.includes(c.name)) $('#feeMain').append(payRow(c));
                        else otherCats.push(c);
                    });
                    if (currentDue > 0) {
                        $('#feeMain .fee-category-row[data-name="Monthly Fee"] .pay-now').val(currentDue.toFixed(2));
                    }
                    $('#addOther').toggle(otherCats.length > 0);
                    $('.fee-table-container').removeClass('d-none');
                    totals();
                }).fail(() => $('#feeError').removeClass('d-none')).always(() => $('#feeLoading').addClass('d-none'));
            });
            $(document).on('input change', '.pay-now, .payment-method', totals);
            $(document).on('change', '.payment-method', function() {
                const on = this.value === 'online';
                $(this).closest('.fee-category-row').find('.reference-number').prop({
                    disabled: !on,
                    required: on
                });
            });

            $('#paymentForm').on('submit', function(e) {
                e.preventDefault();
                let total = 0,
                    missingRef = false;
                $('.fee-category-row').each(function() {
                    const a = parseFloat($(this).find('.pay-now').val()) || 0;
                    total += a;
                    if (a > 0 && $(this).find('.payment-method').val() === 'online' && !$(this).find('.reference-number').val().trim()) missingRef = true;
                });
                if (total <= 0) return alert('Please enter at least one amount.');
                if (missingRef) return alert('Please enter the reference number for online payments.');
                const fd = new FormData(this);
                $('.fee-category-row').each(function() {
                    if (!(parseFloat($(this).find('.pay-now').val()) > 0)) {
                        const id = this.dataset.categoryId;
                        ['payment_methods', 'payment_amounts', 'reference_numbers'].forEach(k => fd.delete(`${k}[${id}]`));
                    }
                });
                appendFilters(fd);
                const $b = $(this).find('button[type=submit]'),
                    old = $b.html();
                $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving…');
                $.ajax({
                    url: 'process_payment.php',
                    type: 'POST',
                    data: new URLSearchParams(fd).toString(),
                    dataType: 'json'
                }).done(r => {
                    if (r.success) window.location.href = r.redirect;
                    else {
                        alert(r.message);
                        $b.prop('disabled', false).html(old);
                    }
                }).fail(x => {
                    alert('Request failed: ' + (x.responseJSON?.message || x.statusText || 'Unknown error'));
                    $b.prop('disabled', false).html(old);
                });
            });

            // ---------- Six-month payment habit details ----------
            $(document).on('click', '.payment-habit', function() {
                let months = [];
                try { months = JSON.parse(this.dataset.habit || '[]'); } catch (e) {}
                const score = this.dataset.scorev, band = this.dataset.bandkey || 'new';
                $('#habitStudentName').text(this.dataset.studentName || '');
                $('#habitScore').text(score === '' ? '–' : score);
                $('#habitBand').text(this.dataset.band || 'New').attr('class', 'fc-hb-band hb-' + band);
                $('#habitTrend').text({ up: 'Getting better than the 3 months before', down: 'Slipping compared with the 3 months before', flat: '' }[this.dataset.trend] || '');
                $('#habitCur').text(<?= json_encode($month . ' ' . $year . ': ') ?> + (this.dataset.cur || ''));
                const rows = months.slice().reverse().map(m => {
                    const toneLabel = m.tone === 'ontime' ? 'On time' : (m.tone === 'late' ? 'Late' : (m.tone === 'unpaid' ? 'Unpaid' : 'Not yet due'));
                    const pts = m.points === null || m.points === undefined ? '<span class="fc-sub">not counted</span>' : `<b>${esc(m.points)}</b>`;
                    return `<div class="bk-line"><div><div class="l"><i class="fc-habit-dot ${esc(m.tone)} me-2"></i>${esc(m.month)}</div><div class="n">${esc(m.status || toneLabel)}${m.detail ? ' · ' + esc(m.detail) : ''}</div></div><div class="a">${pts}</div></div>`;
                }).join('');
                $('#habitDetails').html(rows || '<div class="fc-sub py-3">No payment pattern is available yet.</div>');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('habitModal')).show();
            });

            // ---------- Collection health chart ----------
            const HEALTH = <?= json_encode(['labels' => $summary['year']['labels'] ?? [], 'cur' => $summary['health']['cur'] ?? [], 'prev' => $summary['health']['prev'] ?? [],
                                             'cur_label' => $summary['year']['cur_label'] ?? '', 'prev_label' => $summary['year']['prev_label'] ?? '',
                                             'cur_n' => $summary['health']['cur_n'] ?? [], 'prev_n' => $summary['health']['prev_n'] ?? []]) ?>;
            let healthChart = null;
            document.getElementById('healthModal').addEventListener('shown.bs.modal', () => {
                if (healthChart || !window.Chart) return;
                healthChart = new Chart(document.getElementById('healthChart'), {
                    type: 'line',
                    data: {
                        labels: HEALTH.labels,
                        datasets: [
                            { label: HEALTH.cur_label, data: HEALTH.cur, borderColor: '#3567d6', backgroundColor: 'rgba(53,103,214,.08)', fill: true, tension: .35, borderWidth: 2.5, pointRadius: 3, pointBackgroundColor: '#3567d6' },
                            { label: HEALTH.prev_label, data: HEALTH.prev, borderColor: '#9aa0a6', borderDash: [5, 4], tension: .35, borderWidth: 2, pointRadius: 2, pointBackgroundColor: '#9aa0a6', fill: false },
                            { label: 'Healthy (70)', data: HEALTH.labels.map(() => 70), borderColor: 'rgba(30,107,58,.35)', borderWidth: 1, pointRadius: 0, borderDash: [2, 3], fill: false }
                        ]
                    },
                    options: {
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { labels: { boxWidth: 12, font: { size: 11 } } },
                            tooltip: { callbacks: { label: c => c.dataset.label + ': ' + (c.raw === null ? '–' : c.raw + '/100') + (c.datasetIndex < 2 ? ' (' + ((c.datasetIndex === 0 ? HEALTH.cur_n : HEALTH.prev_n)[c.dataIndex] || 0) + ' students)' : '') } }
                        },
                        scales: {
                            y: { min: 0, max: 100, ticks: { stepSize: 25, color: '#80868b', font: { size: 11 } }, grid: { color: '#f1f3f4' }, border: { display: false } },
                            x: { ticks: { color: '#80868b', font: { size: 11 } }, grid: { display: false } }
                        }
                    }
                });
            });

            // ---------- On-time day (Admin) ----------
            $('#ontimeForm').on('submit', function(e) {
                e.preventDefault();
                const $b = $(this).find('button[type=submit]'), old = $b.html();
                $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Saving');
                const fd = new FormData(this);
                fd.append('action', 'save_ontime');
                fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(j => {
                    if (!j.ok) throw new Error(j.message || 'Could not save.');
                    location.reload();
                }).catch(err => { alert(err.message); $b.prop('disabled', false).html(old); });
            });

            // ---------- History ----------
            $(document).on('click', '.view-history', function() {
                $('#historyStudentName').text(this.dataset.studentName || this.dataset.studentId);
                // light placeholder in the shape of the page while it loads (better than a big spinner on a slow connection)
                const sk = (w, h) => `<div class="fc-skel" style="width:${w};height:${h || 12}px"></div>`;
                $('#historyContent').html(`<div class="fc-skel-wrap" aria-busy="true" aria-label="Loading">
                    <div class="d-flex justify-content-between mb-3"><div style="width:40%">${sk('60%', 16)}${sk('85%')}</div><div class="d-flex gap-2">${sk('110px', 44)}${sk('110px', 44)}</div></div>
                    <div class="d-flex gap-2 mb-3">${sk('110px', 28)}${sk('100px', 28)}${sk('110px', 28)}${sk('120px', 28)}</div>
                    <div class="fc-skel-grid">${Array(12).fill(`<div class="fc-skel-card">${sk('40%', 10)}${sk('90%')}${sk('70%')}${sk('80%')}</div>`).join('')}</div>
                    <div class="fc-sub mt-2 d-none" id="historySlow"><i class="bi bi-wifi-1"></i> Slow connection – still loading…</div></div>`);
                const slowT = setTimeout(() => $('#historySlow').removeClass('d-none'), 6000);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('historyModal')).show();
                $.get('get_payment_history.php', {
                    student_id: this.dataset.studentId,
                    month_year: <?= json_encode($monthYear) ?>
                }).done(html => $('#historyContent').html(html)).fail((x, s, err) => $('#historyContent').html('<div class="alert alert-danger">Could not load history: ' + esc(err || 'connection problem') + '</div>'))
                  .always(() => clearTimeout(slowT));
            });

            // ---------- Refresh a student's row after a change in Payment history (away months, concessions …) ----------
            // The row, its fee breakdown and its payment habit are fetched again from this page, without reloading it.
            window.FC_ROW_REFRESH = true;
            const changedRows = new Set();
            document.addEventListener('fee:student-changed', e => { if (e.detail && e.detail.id) changedRows.add(String(e.detail.id)); });
            document.getElementById('historyModal').addEventListener('hidden.bs.modal', () => {
                if (!changedRows.size) return;
                const ids = [...changedRows]; changedRows.clear();
                const rows = ids.map(id => document.querySelector(`#feeTable tbody tr[data-id="${CSS.escape(id)}"]`)).filter(Boolean);
                rows.forEach(r => r.classList.add('fc-row-busy'));
                fetch(location.href, { credentials: 'same-origin' }).then(r => r.text()).then(html => {
                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    rows.forEach(old => {
                        const fresh = doc.querySelector(`#feeTable tbody tr[data-id="${CSS.escape(old.dataset.id)}"]`);
                        if (!fresh) { old.classList.remove('fc-row-busy'); return; }
                        fresh.className = old.className; fresh.classList.remove('fc-row-busy');   // keep the filter / search state
                        if (old.getAttribute('style')) fresh.setAttribute('style', old.getAttribute('style'));
                        const chk = old.querySelector('.row-sel'), nchk = fresh.querySelector('.row-sel');
                        if (chk && nchk) nchk.checked = chk.checked;
                        old.replaceWith(fresh);
                        fresh.classList.add('fc-row-flash'); setTimeout(() => fresh.classList.remove('fc-row-flash'), 1600);
                    });
                }).catch(() => { rows.forEach(r => r.classList.remove('fc-row-busy')); location.reload(); });
            });

            // ---------- Export ----------
            // opens a window to choose rows, columns and format; "as on screen" sends the rows shown, in the order shown
            const fxModal = new bootstrap.Modal(document.getElementById('exportModal'));
            const fxShown = () => $('#feeTable tbody tr').filter(function() { return this.style.display !== 'none'; }).get();
            const fxSync = () => $('#fxCols input').prop('disabled', !$('#fxReport').is(':checked'));
            $('#exportReport').on('click', function() {
                const v = fxShown(), pill = $('#quickFilter .fc-pill.on');
                const term = ($('#tableSearch').val() || '').trim();
                const what = [pill.length && pill.data('q') !== 'all' ? pill.contents().first().text().trim() : '', band ? 'habit: ' + band : '', term ? 'search "' + term + '"' : ''].filter(Boolean).join(', ');
                $('#fxScreenN').text(v.length + ' student' + (v.length === 1 ? '' : 's'));
                $('#fxScreenWhat').text(what ? '(' + what + ')' : '');
                $('#fxLabel').val(what);
                if (['due', 'risk'].includes(pill.data('q'))) $('#fxFollow').prop('checked', true);
                fxSync();
                fxModal.show();
            });
            $('[name=layout]').on('change', fxSync);
            $('#exportForm').on('submit', function(e) {
                if ($('#fxReport').is(':checked') && !$('#fxCols input:checked').length) { e.preventDefault(); alert('Please choose at least one set of columns.'); return; }
                $('#fxIds').val(JSON.stringify(fxShown().map(r => r.dataset.id)));
                setTimeout(() => fxModal.hide(), 300);
            });
        });

        // ---------- WhatsApp reminder ----------
        $(document).on('click', '.send-whatsapp', function() {
            const studentName = this.dataset.studentName;
            let phone = String(this.dataset.contact || '').replace(/\D/g, '');
            const dueAmount = parseFloat(this.dataset.dueAmount);
            if (!(dueAmount > 0)) return;
            if (phone.length === 11 && phone.startsWith('0')) phone = phone.slice(1);
            if (phone.length === 10) phone = '91' + phone;
            const now = new Date();
            const hMonths = ['जनवरी', 'फरवरी', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुलाई', 'अगस्त', 'सितंबर', 'अक्टूबर', 'नवंबर', 'दिसंबर'];
            const hindiDate = `${now.getDate()} ${hMonths[now.getMonth()]}, ${now.getFullYear()}`;
            const formattedAmount = Math.abs(dueAmount).toFixed(2);
            let msg = `प्रिय ${studentName} के अभिभावक,\n\n`;
            msg += `आज (${hindiDate}) तक ${FC.month}-${FC.year} माह के लिए ₹${formattedAmount} शुल्क देय है।\nकृपया यथाशीघ्र शुल्क जमा करने का कष्ट करें।\n\nधन्यवाद,\nविद्यालय प्रबंधन`;
            window.open(`https://wa.me/${phone}?text=${encodeURIComponent(msg)}`, '_blank');
        });
    </script>
</body>

</html>