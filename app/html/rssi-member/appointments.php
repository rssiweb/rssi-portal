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

// Initialize session messages
if (!isset($_SESSION['flash_messages'])) {
    $_SESSION['flash_messages'] = [];
}

// Function to add flash messages
function addFlashMessage($type, $message)
{
    $_SESSION['flash_messages'][] = [
        'type' => $type,
        'message' => $message,
        'timestamp' => time()
    ];
}

// Function to display flash messages
function displayFlashMessages()
{
    if (!empty($_SESSION['flash_messages'])) {
        foreach ($_SESSION['flash_messages'] as $message) {
            $alertClass = 'alert-' . $message['type'];
            echo <<<HTML
                <div class="alert {$alertClass} alert-dismissible fade show mb-4 py-2">
                    {$message['message']}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
HTML;
        }
        // Clear messages after displaying
        $_SESSION['flash_messages'] = [];
    }
}

// Function to calculate academic year based on date (1st April to 31st March)
function getAcademicYear($date)
{
    $year = date('Y', strtotime($date));
    $month = date('m', strtotime($date));
    if ($month >= 4) { // April or later
        return $year . '-' . ($year + 1);
    } else { // January-March
        return ($year - 1) . '-' . $year;
    }
}

// Function to build the base appointments query
function buildAppointmentsQuery($con, $status_filter, $selected_academic_year)
{
    $query_params = [];
    $query_where = [];

    $query = "
    SELECT 
        aa.id AS appointment_id,
        aa.beneficiary_id,
        aa.appointment_for,
        aa.appointment_date,
        aa.appointment_time,
        aa.status,
        aa.remarks,
        aa.created_at AS appointment_created_at,
        aa.updated_at,
        aa.workflow,
        creator.fullname AS created_by_name,
        updater.fullname AS updated_by_name,
        COALESCE(
            (SELECT studentname FROM rssimyprofile_student WHERE student_id = aa.beneficiary_id LIMIT 1),
            (SELECT fullname FROM rssimyaccount_members WHERE associatenumber = aa.beneficiary_id LIMIT 1),
            (SELECT name FROM public_health_records WHERE id::text = aa.beneficiary_id LIMIT 1),
            'Deleted User'
        ) AS beneficiary_name,
        CASE 
            WHEN (SELECT studentname FROM rssimyprofile_student WHERE student_id = aa.beneficiary_id LIMIT 1) IS NOT NULL THEN 'active'
            WHEN (SELECT fullname FROM rssimyaccount_members WHERE associatenumber = aa.beneficiary_id LIMIT 1) IS NOT NULL THEN 'active'
            WHEN (SELECT name FROM public_health_records WHERE id::text = aa.beneficiary_id LIMIT 1) IS NOT NULL THEN 'active'
            ELSE 'deleted'
        END AS beneficiary_status,
        COALESCE(
            (SELECT contact FROM rssimyprofile_student WHERE student_id = aa.beneficiary_id LIMIT 1),
            (SELECT phone FROM rssimyaccount_members WHERE associatenumber = aa.beneficiary_id LIMIT 1),
            (SELECT contact_number FROM public_health_records WHERE id::text = aa.beneficiary_id LIMIT 1),
            'N/A'
        ) AS beneficiary_contact
    FROM appointments aa
    LEFT JOIN rssimyaccount_members creator ON creator.associatenumber = aa.created_by
    LEFT JOIN rssimyaccount_members updater ON updater.associatenumber = aa.updated_by
";

    if ($status_filter !== 'all') {
        $query_where[] = "aa.status = $" . (count($query_params) + 1);
        $query_params[] = $status_filter;
    }

    if ($selected_academic_year !== 'all') {
        list($start_year, $end_year) = explode('-', $selected_academic_year);
        $query_where[] = "(aa.appointment_date >= '$start_year-04-01' AND aa.appointment_date <= '$end_year-03-31')";
    }

    if (!empty($query_where)) {
        $query .= " WHERE " . implode(" AND ", $query_where);
    }

    return [
        'query' => $query,
        'params' => $query_params
    ];
}

// Function to get status badge class
function getStatusBadgeClass($status)
{
    switch ($status) {
        case 'scheduled':
            return 'primary';
        case 'completed':
            return 'success';
        case 'cancelled':
            return 'danger';
        default:
            return 'secondary';
    }
}

// Get current academic year
$current_date = date('Y-m-d');
$current_academic_year = getAcademicYear($current_date);

// Set default filters
$status_filter = $_GET['status'] ?? 'scheduled';
$selected_academic_year = $_GET['academic_year'] ?? $current_academic_year;
if ($selected_academic_year !== 'all' && !preg_match('/^\d{4}-\d{4}$/', $selected_academic_year)) $selected_academic_year = $current_academic_year;
if (!in_array($status_filter, ['all', 'scheduled', 'completed', 'cancelled'], true)) $status_filter = 'scheduled';
if (($_GET['view'] ?? '') === 'calendar') $status_filter = 'all';   // the calendar shows every status

// Generate academic years for dropdown
$years_query = "SELECT DISTINCT 
    CASE 
        WHEN EXTRACT(MONTH FROM appointment_date) >= 4 THEN 
            EXTRACT(YEAR FROM appointment_date) || '-' || (EXTRACT(YEAR FROM appointment_date) + 1)
        ELSE 
            (EXTRACT(YEAR FROM appointment_date) - 1) || '-' || EXTRACT(YEAR FROM appointment_date)
    END AS academic_year
FROM appointments
ORDER BY academic_year DESC";
$years_result = pg_query($con, $years_query);
$academic_years = [];
while ($year_row = pg_fetch_assoc($years_result)) {
    $academic_years[] = $year_row['academic_year'];
}

// Handle appointment status update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_status'])) {
    $appointment_id = $_POST['appointment_id'];
    $status = $_POST['status'];
    $remarks = $_POST['remarks'] ?? '';

    // Get current status and workflow
    $current_data = pg_query_params(
        $con,
        "SELECT status, workflow FROM appointments WHERE id = $1",
        [$appointment_id]
    );
    $current_row = pg_fetch_assoc($current_data);
    $old_status = $current_row['status'];
    $workflow = $current_row['workflow'] ? json_decode($current_row['workflow'], true) : [];

    // Validate inputs
    if (!in_array($status, ['scheduled', 'completed', 'cancelled'])) {
        addFlashMessage('danger', 'Invalid status value');
        header("Location: " . $_SERVER['HTTP_REFERER']);
        exit;
    }

    pg_query($con, "BEGIN");

    try {
        // Add to workflow history
        $workflow_entry = [
            'old_status' => $old_status,
            'new_status' => $status,
            'remarks' => $remarks,
            'changed_by' => $associatenumber,
            'changed_at' => date('Y-m-d H:i:s')
        ];
        $workflow[] = $workflow_entry;
        $workflow_json = json_encode($workflow);

        // Update appointment
        $result = pg_query_params(
            $con,
            "UPDATE appointments 
             SET status = $1, remarks = $2, updated_at = CURRENT_TIMESTAMP, 
                 updated_by = $3, workflow = $4
             WHERE id = $5 RETURNING id",
            [$status, $remarks, $associatenumber, $workflow_json, $appointment_id]
        );

        if (!$result) {
            throw new Exception("Error updating appointment: " . pg_last_error($con));
        }

        if (pg_num_rows($result) == 0) {
            throw new Exception("No appointment found with ID: $appointment_id");
        }

        pg_query($con, "COMMIT");
        addFlashMessage('success', 'Appointment status updated successfully!');
    } catch (Exception $e) {
        pg_query($con, "ROLLBACK");
        addFlashMessage('danger', $e->getMessage());
    }

    header("Location: " . $_SERVER['HTTP_REFERER']);
    exit;
}

// Handle export
if (isset($_GET['export'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="appointments_' . date('Ymd') . '.csv"');

    $out = fopen('php://output', 'w');

    // Header row
    fputcsv($out, [
        'Appointment ID',
        'Beneficiary Name',
        'Beneficiary ID',
        'Appointment For',
        'Date',
        'Time',
        'Contact',
        'Status',
        'Remarks',
        'Created By',
        'Created On',
        'Updated By',
        'Updated On',
        'Workflow History'
    ]);

    // Build and execute export query
    $query_builder = buildAppointmentsQuery($con, $status_filter, $selected_academic_year);
    $export_query = $query_builder['query'] . " ORDER BY aa.appointment_date DESC, aa.appointment_time DESC";
    $export_result = pg_query_params($con, $export_query, $query_builder['params']);

    while ($row = pg_fetch_assoc($export_result)) {
        $workflow_history = '';
        if ($row['workflow']) {
            $workflow = json_decode($row['workflow'], true);
            foreach ($workflow as $entry) {
                $workflow_history .= "[" . date('d M Y H:i', strtotime($entry['changed_at'])) . "] ";
                $workflow_history .= "Status changed from " . $entry['old_status'] . " to " . $entry['new_status'];
                $workflow_history .= " by " . $entry['changed_by'];
                if (!empty($entry['remarks'])) {
                    $workflow_history .= " (Remarks: " . $entry['remarks'] . ")";
                }
                $workflow_history .= "\n";
            }
        }

        fputcsv($out, [
            $row['appointment_id'],
            $row['beneficiary_name'],
            $row['beneficiary_id'],
            $row['appointment_for'],
            $row['appointment_date'],
            $row['appointment_time'],
            $row['beneficiary_contact'],
            $row['status'],
            $row['remarks'],
            $row['created_by_name'],
            $row['appointment_created_at'],
            $row['updated_by_name'],
            $row['updated_at'],
            $workflow_history
        ]);
    }

    fclose($out);
    exit;
}

// Get statistics and counts
$count_query = "SELECT COUNT(*) AS total FROM appointments aa";
$stats_query = "SELECT status, COUNT(*) as count FROM appointments aa";
$count_where = $stats_where = [];

if ($selected_academic_year !== 'all') {
    list($start_year, $end_year) = explode('-', $selected_academic_year);
    $date_condition = "(aa.appointment_date >= '$start_year-04-01' AND aa.appointment_date <= '$end_year-03-31')";
    $count_where[] = $date_condition;
    $stats_where[] = $date_condition;
}

if (!empty($count_where)) {
    $count_query .= " WHERE " . implode(" AND ", $count_where);
    $stats_query .= " WHERE " . implode(" AND ", $stats_where);
}

$count_result = pg_query($con, $count_query);
$total_appointments = pg_fetch_result($count_result, 0, 'total');

$stats_query .= " GROUP BY status";
$stats_result = pg_query($con, $stats_query);
$stats = ['scheduled' => 0, 'completed' => 0, 'cancelled' => 0];
while ($stat_row = pg_fetch_assoc($stats_result)) {
    $stats[$stat_row['status']] = $stat_row['count'];
}

// Build and execute main query
$query_builder = buildAppointmentsQuery($con, $status_filter, $selected_academic_year);
$query = $query_builder['query'] . " ORDER BY aa.appointment_date asc, aa.created_at asc";

$result = pg_query_params($con, $query, $query_builder['params']);

// ---------- Calendar feed (all statuses, the dates asked for) ----------
if (($_GET['action'] ?? '') === 'events') {
    header('Content-Type: application/json');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-t');
    $qb = buildAppointmentsQuery($con, 'all', 'all');
    $r = pg_query_params($con, $qb['query'] . " WHERE aa.appointment_date BETWEEN $1 AND $2 ORDER BY aa.appointment_date, aa.appointment_time", [$from, $to]);
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) {
        $st = $row['status'] ?: 'scheduled';
        $out[] = ['id' => (int)$row['appointment_id'], 'date' => $row['appointment_date'], 'time' => $row['appointment_time'] ? date('H:i', strtotime($row['appointment_time'])) : '',
            'title' => $row['beneficiary_name'], 'sub' => $row['appointment_for'], 'status' => $st,
            'kind' => ['scheduled' => 'info', 'completed' => 'ok', 'cancelled' => 'bad'][$st] ?? 'muted'];
    }
    echo json_encode($out);
    exit;
}
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$view = ($_GET['view'] ?? '') === 'calendar' ? 'calendar' : 'list';
$rows = [];
$ids = [];
while ($row = pg_fetch_assoc($result)) {
    $row['wf'] = $row['workflow'] ? (json_decode($row['workflow'], true) ?: []) : [];
    foreach ($row['wf'] as $w) if (!empty($w['changed_by'])) $ids[$w['changed_by']] = true;
    $rows[] = $row;
}
$names = [];
if ($ids) {
    $nr = pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1)", ['{' . implode(',', array_map(fn($i) => '"' . str_replace('"', '', $i) . '"', array_keys($ids))) . '}']);
    while ($nr && ($n = pg_fetch_assoc($nr))) $names[$n['associatenumber']] = $n['fullname'];
}
$client = [];
foreach ($rows as $row) {
    $phone = preg_replace('/[^0-9]/', '', (string)$row['beneficiary_contact']);
    $when = date('d/m/Y \क\ो h:i A', strtotime($row['appointment_date'] . ' ' . $row['appointment_time']));
    $msg = "प्रिय {$row['beneficiary_name']},\n\n"
        . "आपकी \"{$row['appointment_for']}\" की अपॉइंटमेंट {$when} बजे निर्धारित की गई है। कृपया समय पर उपस्थित हों और नीचे दिए गए दस्तावेज़ साथ लेकर आएं:\n\n"
        . "- आधार कार्ड\n"
        . "- आधार से लिंक किया गया मोबाइल फोन\n\n"
        . "यह संदेश RSSI NGO की ओर से है।\nधन्यवाद।\n\nयह एक स्वचालित संदेश है।";
    $client[(int)$row['appointment_id']] = [
        'id' => (int)$row['appointment_id'], 'name' => $row['beneficiary_name'], 'bid' => $row['beneficiary_id'], 'for' => $row['appointment_for'],
        'when' => date('d M Y, h:i A', strtotime($row['appointment_date'] . ' ' . $row['appointment_time'])), 'status' => $row['status'] ?: 'scheduled', 'remarks' => $row['remarks'],
        'wa' => ($role === 'Admin' && strlen($phone) >= 10) ? 'https://wa.me/91' . substr($phone, -10) . '?text=' . urlencode($msg) : '',
        'history' => array_map(fn($w) => ['from' => $w['old_status'] ?? '', 'to' => $w['new_status'] ?? '', 'by' => $names[$w['changed_by'] ?? ''] ?? ($w['changed_by'] ?? ''), 'at' => !empty($w['changed_at']) ? date('d M Y, h:i A', strtotime($w['changed_at'])) : '', 'remarks' => $w['remarks'] ?? ''], array_reverse($row['wf'])),
    ];
}
$pill = ['scheduled' => 'info', 'completed' => 'ok', 'cancelled' => 'bad'];
$link = fn($o) => 'appointments.php?' . http_build_query(array_merge(['status' => $status_filter, 'academic_year' => $selected_academic_year, 'view' => $view], $o));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <?= ui_css() ?>
    <?= ui_cal_css() ?>
    <style>
        .ap-hist { border-left: 2px solid var(--rm-line); margin-left: 6px; padding-left: 14px; }
        .ap-hist .it { position: relative; padding-bottom: 12px; }
        .ap-hist .it::before { content: ''; position: absolute; left: -20px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: var(--rm-brand); }
        .ap-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .ap-chips a { padding: 5px 12px; border-radius: 999px; border: 1px solid var(--rm-line); text-decoration: none; color: #3c4b6b; font-size: .84rem; font-weight: 600; background: #fff; }
        .ap-chips a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
        .ap-date { width: 52px; text-align: center; border-radius: 10px; background: #f6f8fb; padding: 4px 0; flex: none; }
        .ap-date .d { font-size: 1.2rem; font-weight: 700; line-height: 1.1; }
        .ap-date .m { font-size: .68rem; text-transform: uppercase; color: var(--rm-sub); }
        .ap-date.today { background: var(--rm-brand-soft); color: var(--rm-brand); }
        tr.past td { opacity: .75; }
        .service-checkbox + label { cursor: pointer; }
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
            <?= ui_nav('survey', 'appointments.php') ?>
            <?php displayFlashMessages(); ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat"><div class="k">All appointments</div><div class="v"><?= (int)$total_appointments ?></div><div class="n"><?= $h($selected_academic_year === 'all' ? 'all years' : $selected_academic_year) ?></div></div>
                <a class="rm-stat text-decoration-none <?= $status_filter === 'scheduled' ? 'hl' : '' ?>" href="<?= $h($link(['status' => 'scheduled'])) ?>"><div class="k">Scheduled</div><div class="v"><?= (int)$stats['scheduled'] ?></div><div class="n">still to come</div></a>
                <a class="rm-stat text-decoration-none <?= $status_filter === 'completed' ? 'hl' : '' ?>" href="<?= $h($link(['status' => 'completed'])) ?>"><div class="k">Completed</div><div class="v"><?= (int)$stats['completed'] ?></div><div class="n">service given</div></a>
                <a class="rm-stat text-decoration-none <?= $status_filter === 'cancelled' ? 'hl' : '' ?>" href="<?= $h($link(['status' => 'cancelled'])) ?>"><div class="k">Cancelled</div><div class="v"><?= (int)$stats['cancelled'] ?></div><div class="n">did not happen</div></a>
            </div>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="<?= $h($link(['view' => 'list'])) ?>" class="<?= $view === 'list' ? 'on' : '' ?>"><i class="bi bi-list-ul"></i> List</a>
                    <a href="<?= $h($link(['view' => 'calendar'])) ?>" class="<?= $view === 'calendar' ? 'on' : '' ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                    <span class="ms-auto d-flex align-items-center gap-2 py-2">
                        <a href="<?= $h($link(['export' => 1])) ?>" class="btn btn-sm btn-light"><i class="bi bi-download"></i> Download CSV</a>
                        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createAppointmentModal"><i class="bi bi-plus-lg"></i> New appointment</button>
                    </span>
                </div>

                <?php if ($view === 'calendar'): ?>
                    <?= ui_cal_html(['add' => 'New appointment', 'legend' => [['info', 'Scheduled'], ['ok', 'Completed'], ['bad', 'Cancelled']], 'hint' => 'Click an appointment to update it. Click an empty day to book on that day.']) ?>
                <?php else: ?>
                    <form method="get" class="ui-bar">
                        <input type="hidden" name="view" value="list">
                        <div class="ap-chips">
                            <?php foreach (['scheduled' => 'Scheduled', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'all' => 'All'] as $k => $t): ?>
                                <a href="<?= $h($link(['status' => $k])) ?>" class="<?= $status_filter === $k ? 'on' : '' ?>"><?= $t ?></a>
                            <?php endforeach; ?>
                        </div>
                        <input type="hidden" name="status" value="<?= $h($status_filter) ?>">
                        <select name="academic_year" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Academic year">
                            <option value="all" <?= $selected_academic_year === 'all' ? 'selected' : '' ?>>All years</option>
                            <?php foreach (array_unique(array_merge([$current_academic_year], $academic_years)) as $y): ?><option <?= $selected_academic_year === $y ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?>
                        </select>
                        <div class="input-group input-group-sm ms-auto" style="max-width:280px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Name, ID, purpose, phone"></div>
                    </form>
                    <?php if (!$rows): ?>
                        <div class="rm-empty py-5"><i class="bi bi-calendar-event"></i>No appointments for these filters.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="ui-t" id="tbl">
                                <thead><tr><th>When</th><th>Beneficiary</th><th>Purpose</th><th>Contact</th><th>Status</th><th>Booked by</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($rows as $r): $st = $r['status'] ?: 'scheduled'; $isToday = $r['appointment_date'] === date('Y-m-d'); $past = $r['appointment_date'] < date('Y-m-d'); ?>
                                        <tr class="<?= $past && $st === 'scheduled' ? '' : ($past ? 'past' : '') ?>" data-q="<?= $h(strtolower($r['beneficiary_name'] . ' ' . $r['beneficiary_id'] . ' ' . $r['appointment_for'] . ' ' . $r['beneficiary_contact'] . ' ' . $r['appointment_id'])) ?>">
                                            <td><div class="d-flex gap-2 align-items-center"><div class="ap-date <?= $isToday ? 'today' : '' ?>"><div class="d"><?= date('d', strtotime($r['appointment_date'])) ?></div><div class="m"><?= date('M', strtotime($r['appointment_date'])) ?></div></div>
                                                <div><b><?= $r['appointment_time'] ? date('h:i A', strtotime($r['appointment_time'])) : '' ?></b><div class="ui-sub"><?= $isToday ? 'Today' : date('D, Y', strtotime($r['appointment_date'])) ?><?= $past && $st === 'scheduled' ? ' · <span class="text-danger">date passed</span>' : '' ?></div></div></div></td>
                                            <td><?= $r['beneficiary_status'] === 'deleted' ? '<span class="text-muted fst-italic"><i class="bi bi-person-x"></i> ' . $h($r['beneficiary_name']) . '</span>' : '<b>' . $h($r['beneficiary_name']) . '</b>' ?><div class="ui-sub"><?= $h($r['beneficiary_id']) ?> · #<?= (int)$r['appointment_id'] ?></div></td>
                                            <td><?= $h($r['appointment_for']) ?><?= $r['remarks'] ? '<div class="ui-sub">“' . $h(mb_strimwidth((string)$r['remarks'], 0, 60, '…')) . '”</div>' : '' ?></td>
                                            <td><?= $r['beneficiary_contact'] && $r['beneficiary_contact'] !== 'N/A' ? '<a href="tel:' . $h(preg_replace('/[^0-9+]/', '', $r['beneficiary_contact'])) . '">' . $h($r['beneficiary_contact']) . '</a>' : '<span class="ui-sub">–</span>' ?></td>
                                            <td><span class="rm-pill <?= $pill[$st] ?? 'muted' ?>"><?= $h(ucfirst($st)) ?></span></td>
                                            <td class="ui-sub"><?= $h($r['created_by_name']) ?><br><?= $r['appointment_created_at'] ? date('d M Y', strtotime($r['appointment_created_at'])) : '' ?></td>
                                            <td class="text-end" style="white-space:nowrap">
                                                <button type="button" class="btn btn-sm btn-light js-upd" data-id="<?= (int)$r['appointment_id'] ?>" title="Update status"><i class="bi bi-pencil"></i></button>
                                                <?php if ($r['wf']): ?><button type="button" class="btn btn-sm btn-light js-hist" data-id="<?= (int)$r['appointment_id'] ?>" title="History"><i class="bi bi-clock-history"></i></button><?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="rm-empty py-4" id="noHit" hidden>Nothing matches your search.</div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <!-- Update status (one shared form) -->
    <div class="modal fade" id="updModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <input type="hidden" name="appointment_id" id="uId">
                <div class="modal-header"><div><h5 class="modal-title mb-0" id="uName">Appointment</h5><div class="ui-sub" id="uWhen"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="ui-sub mb-2" id="uFor"></div>
                    <a href="#" target="_blank" rel="noopener" class="btn btn-sm btn-light mb-3" id="uWa" hidden><i class="bi bi-whatsapp text-success"></i> Send WhatsApp reminder</a>
                    <label class="form-label small fw-semibold">Status</label>
                    <div class="d-flex gap-2 flex-wrap mb-3" id="uSt">
                        <input type="radio" class="btn-check" name="status" id="us1" value="scheduled" required><label class="btn btn-sm btn-outline-primary" for="us1">Scheduled</label>
                        <input type="radio" class="btn-check" name="status" id="us2" value="completed"><label class="btn btn-sm btn-outline-success" for="us2"><i class="bi bi-check2"></i> Completed</label>
                        <input type="radio" class="btn-check" name="status" id="us3" value="cancelled"><label class="btn btn-sm btn-outline-danger" for="us3"><i class="bi bi-x-lg"></i> Cancelled</label>
                    </div>
                    <label class="form-label small fw-semibold" for="uRemarks">Remarks</label>
                    <textarea class="form-control" name="remarks" id="uRemarks" rows="3"></textarea>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" name="update_status" class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>
    <div class="modal fade" id="histModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="hTitle">History</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body"><div class="ap-hist" id="hBody"></div></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?= ui_cal_js() ?>
    <script>
        const APPTS = <?= json_encode($client, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const escH = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        function openUpd(a) {
            document.getElementById('uId').value = a.id;
            document.getElementById('uName').textContent = a.name + ' · #' + a.id;
            document.getElementById('uWhen').textContent = a.when;
            document.getElementById('uFor').textContent = a.for || '';
            const wa = document.getElementById('uWa'); wa.hidden = !a.wa; wa.href = a.wa || '#';
            document.querySelectorAll('#uSt input').forEach(i => i.checked = i.value === a.status);
            document.getElementById('uRemarks').value = a.remarks || '';
            bootstrap.Modal.getOrCreateInstance('#updModal').show();
        }
        document.querySelectorAll('.js-upd').forEach(b => b.onclick = () => openUpd(APPTS[b.dataset.id]));
        document.querySelectorAll('.js-hist').forEach(b => b.onclick = () => {
            const a = APPTS[b.dataset.id];
            document.getElementById('hTitle').textContent = 'History · #' + a.id;
            document.getElementById('hBody').innerHTML = a.history.map(x => `<div class="it"><div class="d-flex justify-content-between"><b>${escH(x.from || '–')} → ${escH(x.to)}</b><span class="ui-sub">${escH(x.at)}</span></div><div class="ui-sub">by ${escH(x.by)}</div>${x.remarks ? `<div class="small mt-1 p-2 rounded" style="background:#f6f8fb">${escH(x.remarks)}</div>` : ''}</div>`).join('') || '<div class="ui-sub">No history.</div>';
            bootstrap.Modal.getOrCreateInstance('#histModal').show();
        });
        (function () {
            const q = document.getElementById('q'); if (!q) return;
            const rows = [...document.querySelectorAll('#tbl tbody tr')];
            q.addEventListener('input', () => { const t = q.value.trim().toLowerCase(); let n = 0; rows.forEach(r => { r.hidden = !!t && !r.dataset.q.includes(t); n += !r.hidden; }); document.getElementById('noHit').hidden = n > 0; });
        })();
        <?php if ($view === 'calendar'): ?>
        const openCreate = d => { if (d) { const el = document.getElementById('appointmentDate'); if (el) el.value = d; } bootstrap.Modal.getOrCreateInstance('#createAppointmentModal').show(); };
        UICal.init({
            load: (from, to) => fetch('appointments.php?action=events&from=' + from + '&to=' + to).then(r => r.json()),
            onEvent: e => {
                const a = APPTS[e.id];
                if (a) return openUpd(a);
                location.href = 'appointments.php?' + new URLSearchParams({ status: e.status, academic_year: 'all', view: 'list' });
            },
            onDay: d => { if (d >= new Date().toISOString().slice(0, 10)) openCreate(d); },
            onAdd: () => openCreate(),
            summary: ev => { const c = s => ev.filter(e => e.status === s).length; return `<div class="stat"><span>Scheduled</span><b>${c('scheduled')}</b></div><div class="stat"><span>Completed</span><b>${c('completed')}</b></div><div class="stat"><span>Cancelled</span><b>${c('cancelled')}</b></div>`; }
        });
        <?php endif; ?>
    </script>

    <!-- Modal -->
    <div class="modal fade" id="createAppointmentModal" tabindex="-1" aria-labelledby="createAppointmentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="createAppointmentModalLabel">Create New Appointment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="quickAppointmentForm" method="POST" action="process_appointment.php">
                    <div class="modal-body">
                        <div class="row g-3">
                            <!-- Beneficiary Selection -->
                            <div class="col-md-12">
                                <label for="beneficiarySelect" class="form-label">Search and Select Beneficiary</label>
                                <select id="beneficiarySelect" name="beneficiary_id" class="form-select js-data-ajax" required>
                                    <!-- Beneficiary will be loaded via AJAX -->
                                </select>
                                <div class="form-text text-muted">
                                    First-time user? <a href="register_beneficiary.php" target="_blank">Register here</a>
                                </div>
                                <div class="invalid-feedback">Please select a beneficiary.</div>
                            </div>

                            <!-- Services Needed Section -->
                            <div class="col-md-12">
                                <label class="form-label">Which services do you need assistance with? (Select all that apply)</label>
                                <div class="form-check">
                                    <input class="form-check-input service-checkbox" type="checkbox" id="serviceAadhar" name="servicesNeeded[]" value="Aadhar Card">
                                    <label class="form-check-label" for="serviceAadhar">Aadhar Card</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input service-checkbox" type="checkbox" id="servicePAN" name="servicesNeeded[]" value="PAN Card">
                                    <label class="form-check-label" for="servicePAN">PAN Card</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input service-checkbox" type="checkbox" id="serviceShram" name="servicesNeeded[]" value="Shram Card">
                                    <label class="form-check-label" for="serviceShram">Shram Card</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input service-checkbox" type="checkbox" id="serviceABHA" name="servicesNeeded[]" value="ABHA Card">
                                    <label class="form-check-label" for="serviceABHA">ABHA Card</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input service-checkbox" type="checkbox" id="serviceOther" name="servicesNeeded[]" value="Other">
                                    <label class="form-check-label" for="serviceOther">Other (please specify)</label>
                                    <input type="text" class="form-control mt-2" id="otherService" name="otherService" style="display: none;">
                                </div>
                                <input type="hidden" id="appointmentFor" name="appointment_for">
                            </div>

                            <!-- Appointment Details -->
                            <div class="col-md-6">
                                <label for="appointmentDate" class="form-label">Date</label>
                                <input type="date" class="form-control" id="appointmentDate" name="appointment_date" required>
                                <div class="invalid-feedback">Please select a date.</div>
                            </div>

                            <div class="col-md-6">
                                <label for="appointmentTime" class="form-label">Time</label>
                                <input type="time" class="form-control" id="appointmentTime" name="appointment_time" required>
                                <div class="invalid-feedback">Please select a time.</div>
                            </div>

                            <div class="col-12">
                                <label for="appointmentRemarks" class="form-label">Remarks</label>
                                <textarea class="form-control" id="appointmentRemarks" name="remarks" rows="2"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <!-- Add ID to target it in JS -->
                        <button type="submit" class="btn btn-primary" id="submitAppointmentBtn">
                            <span class="spinner-border spinner-border-sm me-2 d-none" role="status" aria-hidden="true" id="submitSpinner"></span>
                            <span id="submitBtnText">Create Appointment</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        $(document).ready(function() {
            // Initialize Select2 for beneficiary search
            $('#beneficiarySelect').select2({
                dropdownParent: $('#createAppointmentModal'),
                ajax: {
                    url: 'search_beneficiaries.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return {
                            q: params.term
                        };
                    },
                    processResults: function(data) {
                        return {
                            results: data.results || []
                        };
                    }
                },
                minimumInputLength: 2,
                placeholder: 'Search by name, ID, or contact',
                allowClear: false,
                closeOnSelect: true,
                width: '100%'
            });

            // Show/hide other service text input
            $('#serviceOther').change(function() {
                if ($(this).is(':checked')) {
                    $('#otherService').show();
                } else {
                    $('#otherService').hide().val('');
                }
            });

            // Update appointment_for hidden field when checkboxes change
            $('.service-checkbox').change(function() {
                updateAppointmentForField();
            });

            // Function to update the appointment_for field
            function updateAppointmentForField() {
                const selectedServices = [];
                $('.service-checkbox:checked').each(function() {
                    if ($(this).val() === 'Other' && $('#otherService').val()) {
                        selectedServices.push($('#otherService').val());
                    } else if ($(this).val() !== 'Other') {
                        selectedServices.push($(this).val());
                    }
                });
                $('#appointmentFor').val(selectedServices.join(', '));
            }

            // Also update when other service text changes
            $('#otherService').on('input', function() {
                updateAppointmentForField();
            });

            // Form validation
            $('#quickAppointmentForm').on('submit', function(e) {
                // Check if at least one service is selected
                if ($('.service-checkbox:checked').length === 0) {
                    e.preventDefault();
                    alert('Please select at least one service');
                    return false;
                }

                if (this.checkValidity() === false) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            });

            // Set default date to today
            $('#appointmentDate').val(new Date().toISOString().split('T')[0]);

            // Set default time to next hour
            const now = new Date();
            const nextHour = new Date(now.getTime() + 60 * 60 * 1000);
            $('#appointmentTime').val(nextHour.toTimeString().substring(0, 5));
        });
    </script>
    <script>
        $('#quickAppointmentForm').on('submit', function(e) {
            e.preventDefault();

            const form = this;

            if (form.checkValidity() === false) {
                e.stopPropagation();
                return;
            }

            // Disable button and show spinner
            const $btn = $('#submitAppointmentBtn');
            $btn.prop('disabled', true);
            $('#submitSpinner').removeClass('d-none');
            $('#submitBtnText').text('Submitting...');

            $.ajax({
                url: 'process_appointment.php',
                type: 'POST',
                data: $(form).serialize(),
                dataType: 'json',
                success: function(response) {
                    // Re-enable and reset button
                    $btn.prop('disabled', false);
                    $('#submitSpinner').addClass('d-none');
                    $('#submitBtnText').text('Create Appointment');

                    if (response.success) {
                        alert(response.message);
                        $('#createAppointmentModal').modal('hide');
                        location.reload();
                    } else {
                        alert('Error: ' + response.message);
                    }
                },
                error: function(xhr, status, error) {
                    $btn.prop('disabled', false);
                    $('#submitSpinner').addClass('d-none');
                    $('#submitBtnText').text('Create Appointment');
                    alert('An error occurred: ' + (xhr.responseText || error));
                }
            });
        });
    </script>


</body>

</html>