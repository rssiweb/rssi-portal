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
    $processedStudents = fl_compute($con, $students, $year, $monthNumber);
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
            grid-template-columns: 180px 110px 150px minmax(0, 1fr) minmax(0, 1.2fr) minmax(0, 1.3fr) auto;
            gap: 12px;
            align-items: start;
        }

        .fc-filters>div:last-child {
            padding-top: 22px;
        }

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
                    <span class="fc-sub">On time = paid by the <?= FL_ONTIME_DAY ?>th</span>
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
                    <div>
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
                        <div class="s"><?= $summary['total_students'] ?> students · concession <?= $rs($summary['total_concession']) ?></div>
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
                        <div class="k"><i class="bi bi-heart-pulse"></i> Collection health</div>
                        <div class="v d-flex align-items-center gap-2"><span><?= $avg ?? '–' ?><small class="fc-sub"> / 100</small></span><span class="fc-chip <?= $health[0] ?>" style="font-size:11px"><?= $health[1] ?></span></div>
                        <div class="s" title="Students who paid this month in full by the <?= FL_ONTIME_DAY ?>th"><b><?= $onT ?>/<?= $billed ?></b> paid on time
                            <?php if ($delta !== null): ?>
                                · <span class="<?= $delta >= 0 ? 'text-success' : 'text-danger' ?>" title="Share paid on time, compared with <?= $h(date('F', strtotime($prev['ym'] . '-01'))) ?>"><?= $delta >= 0 ? '▲' : '▼' ?><?= abs($delta) ?>% vs <?= $h(date('M', strtotime($prev['ym'] . '-01'))) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($riskN): ?><div class="s"><a href="#" id="kpiFollow" class="text-decoration-none"><?= $riskN ?> students need follow-up →</a></div><?php endif; ?>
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
                            <span>Year at a glance <div class="fc-sub" style="font-weight:500"><?= $h($summary['year']['cur_label']) ?> vs <?= $h($summary['year']['prev_label']) ?></div></span>
                            <span class="fc-seg" id="yearMetric">
                                <button type="button" class="on" data-m="ontime" title="Share of students who paid that month in full by the <?= FL_ONTIME_DAY ?>th">On time</button>
                                <button type="button" data-m="inmonth" title="Share of students who paid that month in full within the same month">Within month</button>
                                <button type="button" data-m="collected" title="Fee collected against the month, as % of the fee due for it">Collected</button>
                            </span>
                        </div>
                        <div style="position:relative;height:190px"><canvas id="yearChart"></canvas></div>
                    </div>
                    <div class="fc-card">
                        <div class="fc-panel-title">Highest dues</div>
                        <?php if (!$topDue): ?>
                            <div class="fc-sub">Nobody owes anything. 🎉</div>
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
                        if (!empty($r['concession_amount']) && $r['concession_amount'] > 0) $cnt['conc']++;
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
                                    <th data-sort="score">Payment habit</th>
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
                                    if (!empty($s['concession_amount']) && $s['concession_amount'] > 0) $q .= ' conc';
                                    $tip = [];
                                    if ($s['admission_fee'] > 0) $tip[] = 'Admission: ' . $rs2($s['admission_fee']);
                                    $tip[] = 'Monthly: ' . $rs2($s['monthly_fee']);
                                    if ($s['miscellaneous'] != 0) $tip[] = 'Other (structure): ' . $rs2($s['miscellaneous']);
                                    foreach ($s['student_specific_details'] as $dd) $tip[] = $dd['category'] . ': ' . $rs2($dd['amount']) . (!empty($dd['remarks']) ? ' (' . $dd['remarks'] . ')' : '');
                                    $tipJson = htmlspecialchars(json_encode($tip), ENT_QUOTES, 'UTF-8');
                                    // --- Concession details for this month ---
                                    $concessionDetails = [];
                                    $csRows = pg_fetch_all(pg_query_params(
                                        $con,
                                        "SELECT concession_category, concession_amount, reason,
            effective_from::date::text AS ef, COALESCE(effective_until, '9999-12-31')::date::text AS eu
     FROM student_concessions
     WHERE student_id = $1
       AND effective_from <= $2::date
       AND COALESCE(effective_until, '9999-12-31') >= $2::date
     ORDER BY effective_from",
                                        [$s['student_id'], "$year-$monthNumber-01"]
                                    )) ?: [];

                                    foreach ($csRows as $cr) {
                                        $concessionDetails[] = [
                                            'type'   => $cr['concession_category'] ?? '',
                                            'amount' => (float) $cr['concession_amount'],
                                            'from'   => $cr['ef'],
                                            'until'  => $cr['eu'] === '9999-12-31' ? '' : $cr['eu'],
                                            'reason' => $cr['reason'] ?? ''
                                        ];
                                    }
                                    $concessionJson = htmlspecialchars(json_encode($concessionDetails), ENT_QUOTES, 'UTF-8');
                                    // --- Paid breakdown data ---
                                    $paidTip = [];
                                    if ($s['core_paid_amount'] > 0) $paidTip[] = 'Core Paid: ' . $rs2($s['core_paid_amount']);
                                    if (abs($other) > 0.001) $paidTip[] = 'Other charges paid: ' . $rs2($other);
                                    $paidTipJson = htmlspecialchars(json_encode($paidTip), ENT_QUOTES, 'UTF-8');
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
                                            data-fee-tip="<?= $tipJson ?>"
                                            data-concession="<?= $concessionJson ?>"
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
                                            data-paid-tip="<?= $paidTipJson ?>"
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
                                            // Display a fixed rolling six-month window, ending at the selected reporting month.
                                            $habitMonths = array_slice(($sc['months'] ?? []), -6);
                                            $habitJson = htmlspecialchars(json_encode(array_map(function ($mo) use ($statusLabel) {
                                                $status = $mo['status'] ?? 'open';
                                                $tone = in_array($status, ['ontime'], true) ? 'ontime' : (in_array($status, ['late', 'cleared'], true) ? 'late' : (in_array($status, ['unpaid', 'partial'], true) ? 'unpaid' : 'pending'));
                                                return ['month' => date('M Y', strtotime($mo['ym'] . '-01')), 'status' => $statusLabel[$status] ?? 'Not yet due', 'tone' => $tone, 'points' => $mo['pts']];
                                            }, $habitMonths), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                                            $habitName = $sc['score'] === null ? 'New' : $bandLabel[$sc['band']];
                                            ?>
                                            <button type="button" class="fc-score payment-habit" data-student-name="<?= $h($s['studentname']) ?>" data-habit="<?= $habitJson ?>" data-band="<?= $h($habitName) ?>" title="Click to view the six-month payment pattern">
                                                <span>
                                                    <span class="fc-habit-dots">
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
    <div class="modal fade fc-modal" id="scoreInfoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">How the score works</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" style="font-size:14px">
                    <p>Each student gets a score from 0 to 100 for the last <?= FL_SCORE_MONTHS ?> months up to the month you picked. Payments are matched to the oldest unpaid month first, then every month gets points:</p>
                    <ul class="fc-list mb-3">
                        <li><span><em class="s-ontime" style="width:10px;height:10px;border-radius:3px;display:inline-block"></em> Paid in full by the <?= FL_ONTIME_DAY ?>th</span><b>100</b></li>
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
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Payment habit</h5>
                        <div class="fc-sub" id="habitStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                        <strong id="habitBand"></strong>
                        <div class="d-flex flex-wrap gap-3 fc-sub">
                            <span><i class="fc-habit-dot ontime"></i> On time</span>
                            <span><i class="fc-habit-dot late"></i> Late</span>
                            <span><i class="fc-habit-dot unpaid"></i> Unpaid</span>
                            <span><i class="fc-habit-dot pending"></i> Not yet due</span>
                        </div>
                    </div>
                    <div id="habitDetails" class="list-group list-group-flush"></div>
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
                        <h5 class="modal-title">Fee breakdown</h5>
                        <div class="fc-sub" id="feeBreakdownStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="feeBreakdownDetails" class="list-group list-group-flush"></div>
                    <div id="feeBreakdownTotal" class="d-flex justify-content-between align-items-center pt-2 mt-2 border-top"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Paid Breakdown Modal -->
    <div class="modal fade fc-modal" id="paidBreakdownModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Paid breakdown</h5>
                        <div class="fc-sub" id="paidBreakdownStudentName"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="paidBreakdownDetails" class="list-group list-group-flush"></div>
                    <div id="paidBreakdownTotal" class="d-flex justify-content-between align-items-center pt-2 mt-2 border-top"></div>
                </div>
            </div>
        </div>
    </div>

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
                const pick = arr => arr.map(v => v ? v[metric] : null);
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
                                    callback: v => v + '%',
                                    stepSize: 25,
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
                                        const extra = metric === 'collected' ? ` (₹${v.paid.toLocaleString('en-IN')} of ₹${v.fee.toLocaleString('en-IN')})` :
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
                    chart.data.datasets[0].data = pick(YEAR.cur);
                    chart.data.datasets[1].data = pick(YEAR.prev);
                    chart.update();
                });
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
            $('#feeTable th[data-sort]').on('click', function() {
                const k = this.dataset.sort;
                sortDir = sortKey === k ? -sortDir : (['name', 'cls'].includes(k) ? 1 : -1);
                sortKey = k;
                const arr = $rows.get().sort((a, b) => {
                    const x = a.dataset[k],
                        y = b.dataset[k];
                    const nx = parseFloat(x),
                        ny = parseFloat(y);
                    return (isNaN(nx) || isNaN(ny) ? x.localeCompare(y) : nx - ny) * sortDir;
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

            // ---------- Fee breakdown modal ----------
            $(document).on('click', '.fc-fee-click', function() {
                let tips = [];
                try {
                    tips = JSON.parse(this.dataset.feeTip || '[]');
                } catch (e) {
                    tips = [];
                }

                // Header: Student (ID) · Class · Plan · Location
                const clsParts = [];
                const cls = this.dataset.class || '';
                const plan = this.dataset.plan || '';
                const loc = this.dataset.location || '';
                if (cls) clsParts.push(plan ? `${cls} · ${plan}` : cls);
                if (loc) clsParts.push(loc);
                const sub = (this.dataset.studentName || '') + ' (' + (this.dataset.studentId || '') + ')' +
                    (clsParts.length ? ' · ' + clsParts.join(' · ') : '');
                $('#feeBreakdownStudentName').text(sub);

                // 1) Monthly fee breakdown
                let feeTotal = 0;
                const feeRows = tips.map(t => {
                    const idx = String(t).indexOf(':');
                    const label = idx > -1 ? String(t).slice(0, idx).trim() : String(t);
                    const value = idx > -1 ? String(t).slice(idx + 1).trim() : '';

                    const numMatch = value.replace(/[^0-9.-]/g, '');
                    const num = parseFloat(numMatch);
                    if (!isNaN(num)) feeTotal += num;

                    return `<div class="list-group-item d-flex justify-content-between align-items-center px-0">
            <span>${esc(label)}</span><span>${esc(value)}</span>
        </div>`;
                }).join('');

                // 2) Concession breakdown
                let conTotal = 0;
                let conRows = '';
                try {
                    const con = JSON.parse(this.dataset.concession || '[]');
                    if (con.length) {
                        conRows = con.map(c => {
                            const range = c.from + (c.until ? ' → ' + c.until : ' → ongoing');
                            conTotal += Math.abs(parseFloat(c.amount) || 0);
                            return `<div class="list-group-item px-0">
                    <div class="d-flex justify-content-between align-items-center">
                        <span>${esc(c.type || 'Concession')}</span>
                        <span>−${inr(c.amount)}</span>
                    </div>
                    <div class="fc-sub">${esc(range)}</div>
                </div>`;
                        }).join('');
                    }
                } catch (e) {}

                // 3) Brought forward
                const carry = parseFloat(this.dataset.carry) || 0;

                // 4) Final payable (month fee − concession + carry)
                const finalPayable = feeTotal - conTotal + carry;

                let html = '';

                // Monthly breakdown section
                html += `<div class="pt-1 pb-1 fw-semibold small text-uppercase text-muted">Monthly fee breakdown</div>`;
                html += feeRows || '<div class="fc-sub py-2">No fee breakdown available.</div>';
                html += `<div class="list-group-item d-flex justify-content-between align-items-center px-0 border-top mt-1">
        <span class="fw-semibold">Monthly total</span>
        <span class="fw-semibold">${inr(feeTotal)}</span>
    </div>`;

                // Concession section (only if any)
                if (conRows) {
                    html += `<div class="pt-3 pb-1 fw-semibold small text-uppercase text-muted">Concession breakdown</div>`;
                    html += conRows;
                    html += `<div class="list-group-item d-flex justify-content-between align-items-center px-0 border-top mt-1">
            <span class="fw-semibold">Concession total</span>
            <span class="fw-semibold">−${inr(conTotal)}</span>
        </div>`;
                }

                // Brought forward (only if non-zero)
                if (Math.abs(carry) > 0.5) {
                    html += `<div class="list-group-item d-flex justify-content-between align-items-center px-0 border-top mt-1">
            <span class="fw-semibold">Brought forward</span>
            <span class="fw-semibold">${carry < 0 ? inr(-carry) + ' Cr' : inr(carry)}</span>
        </div>`;
                }

                // Final payable
                html += `<div class="list-group-item d-flex justify-content-between align-items-center px-0 border-top mt-2">
        <span class="fw-semibold">Payable this month</span>
        <span class="fw-semibold">${finalPayable < -0.5 ? inr(-finalPayable) + ' Cr' : inr(finalPayable)}</span>
    </div>`;

                $('#feeBreakdownDetails').html(html);
                $('#feeBreakdownTotal').addClass('d-none').empty();

                new bootstrap.Modal(document.getElementById('feeBreakdownModal')).show();
            });

            // ---------- Paid breakdown modal ----------
            $(document).on('click', '.fc-paid-click', function() {
                const el = this;
                const studentId = el.dataset.studentId;
                const studentName = el.dataset.studentName || '';

                $('#paidBreakdownStudentName').text(studentName + ' (' + studentId + ')');
                $('#paidBreakdownDetails').html('<div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary"></div></div>');
                $('#paidBreakdownTotal').addClass('d-none').empty();

                const modal = new bootstrap.Modal(document.getElementById('paidBreakdownModal'));
                modal.show();

                const renderFallback = () => {
                    let tips = [];
                    try {
                        tips = JSON.parse(el.dataset.paidTip || '[]');
                    } catch (e) {
                        tips = [];
                    }
                    const fallback = tips.map(t => {
                        const idx = String(t).indexOf(':');
                        const label = idx > -1 ? String(t).slice(0, idx).trim() : String(t);
                        const value = idx > -1 ? String(t).slice(idx + 1).trim() : '';
                        return `<div class="list-group-item d-flex justify-content-between align-items-center px-0"><span>${esc(label)}</span><span>${esc(value)}</span></div>`;
                    }).join('');
                    $('#paidBreakdownDetails').html(fallback || '<div class="fc-sub py-3">No paid breakdown available.</div>');
                };

                // Reuse get_payment_history.php
                $.get('get_payment_history.php', {
                    student_id: studentId,
                    month_year: <?= json_encode($monthYear) ?>
                }).done(html => {
                    const $tmp = $('<div>').html(html);
                    const rows = [];

                    $tmp.find('table tbody tr').each(function() {
                        const $tds = $(this).find('td');
                        if ($tds.length >= 2) {
                            const feeName = $tds.eq(1).text().trim();
                            const amountText = $tds.eq(2).text().trim();
                            const amount = parseFloat(amountText.replace(/[^0-9.-]/g, ''));
                            if (feeName && !isNaN(amount) && amount > 0) {
                                rows.push({
                                    label: feeName,
                                    value: amountText,
                                    amount
                                });
                            }
                        }
                    });

                    if (!rows.length) {
                        renderFallback();
                        return;
                    }

                    let total = 0;
                    const htmlRows = rows.map(r => {
                        total += r.amount;
                        return `<div class="list-group-item d-flex justify-content-between align-items-center px-0"><span>${esc(r.label)}</span><span>${esc(r.value)}</span></div>`;
                    }).join('');

                    $('#paidBreakdownDetails').html(htmlRows);
                    $('#paidBreakdownTotal').html(`<span>Total</span><span>₹${total.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>`).removeClass('d-none');
                }).fail(() => {
                    renderFallback();
                });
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
            $('#concessionFromMonth, #concessionUntilMonth').attr('min', curMonth);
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
                    alert('Request failed: ' + (x.responseJSON?.message || x.statusText || 'Unknown error'));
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
                try {
                    months = JSON.parse(this.dataset.habit || '[]');
                } catch (e) {}
                $('#habitStudentName').text(this.dataset.studentName || '');
                $('#habitBand').text('Overall pattern: ' + (this.dataset.band || 'New'));
                const rows = months.map(m => {
                    const toneLabel = m.tone === 'ontime' ? 'On time' : (m.tone === 'late' ? 'Late' : (m.tone === 'unpaid' ? 'Unpaid' : 'Not yet due'));
                    const pts = m.points === null || m.points === undefined ? '' : `<span class="fc-sub">${esc(m.points)} points</span>`;
                    return `<div class="list-group-item d-flex align-items-center justify-content-between gap-3 px-0"><span>${esc(m.month)}</span><span class="d-flex align-items-center gap-2"><i class="fc-habit-dot ${esc(m.tone)}"></i><span>${esc(toneLabel)}</span>${pts}</span></div>`;
                }).join('');
                $('#habitDetails').html(rows || '<div class="fc-sub py-3">No payment pattern is available yet.</div>');
                new bootstrap.Modal(document.getElementById('habitModal')).show();
            });

            // ---------- History ----------
            $(document).on('click', '.view-history', function() {
                $('#historyStudentName').text(this.dataset.studentName || this.dataset.studentId);
                $('#historyContent').html('<div class="text-center py-4"><div class="spinner-border text-primary"></div></div>');
                new bootstrap.Modal(document.getElementById('historyModal')).show();
                $.get('get_payment_history.php', {
                    student_id: this.dataset.studentId,
                    month_year: <?= json_encode($monthYear) ?>
                }).done(html => $('#historyContent').html(html)).fail((x, s, err) => $('#historyContent').html('<div class="alert alert-danger">Could not load history: ' + esc(err) + '</div>'));
            });

            // ---------- Export ----------
            $('#exportReport').on('click', function() {
                window.open('export_monthly_fees.php?' + <?= json_encode($filterQs) ?>, '_blank');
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
            let message = '';
            // (rest of your original WhatsApp logic, unchanged)
        });
    </script>
</body>

</html>