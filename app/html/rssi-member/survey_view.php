<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/ui_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// Handle AJAX request for record fetching
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['formType'])) {
    if ($_POST['formType'] === 'ajax_fetch') {
        $offset = $_POST['offset'] ?? 0;
        $limit = $_POST['limit'] ?? 20;

        // Filter parameters
        $status_filter = $_POST['status_filter'] ?? 'all';
        $search_term = $_POST['search_term'] ?? '';
        $search_mode = filter_var($_POST['search_mode'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $date_from = $_POST['date_from'] ?? '';
        $date_to = $_POST['date_to'] ?? '';
        $surveyor_filter = $_POST['surveyor_filter'] ?? 'all';
        $remarks_date_from = $_POST['remarks_date_from'] ?? '';
        $remarks_date_to = $_POST['remarks_date_to'] ?? '';

        // Build WHERE clause based on search mode
        $where_conditions = [];
        $params = [];
        $param_count = 0;

        if ($search_mode) {
            // Search mode - only use search term
            if (!empty($search_term)) {
                $param_count++;
                $where_conditions[] = "(sd.student_name ILIKE $" . $param_count . " OR s.contact ILIKE $" . $param_count . " OR s.parent_name ILIKE $" . $param_count . " OR s.family_id ILIKE $" . $param_count . " OR s.address ILIKE $" . $param_count . " OR rm.fullname ILIKE $" . $param_count . ")";
                $params[] = "%$search_term%";
            }
        } else {
            // Filter mode - use all filters
            if ($status_filter !== 'all') {
                if ($status_filter === 'null') {
                    $where_conditions[] = "sd.status IS NULL";
                } else {
                    $param_count++;
                    $where_conditions[] = "sd.status = $" . $param_count;
                    $params[] = $status_filter;
                }
            }

            // Also allow search in filter mode
            if (!empty($search_term)) {
                $param_count++;
                $where_conditions[] = "(sd.student_name ILIKE $" . $param_count . " OR s.contact ILIKE $" . $param_count . " OR s.parent_name ILIKE $" . $param_count . " OR s.family_id ILIKE $" . $param_count . " OR s.address ILIKE $" . $param_count . " OR rm.fullname ILIKE $" . $param_count . ")";
                $params[] = "%$search_term%";
            }

            // Add date range filter (only in filter mode)
            if (!empty($date_from)) {
                $param_count++;
                $where_conditions[] = "DATE(s.timestamp) >= $" . $param_count;
                $params[] = $date_from;
            }

            if (!empty($date_to)) {
                $param_count++;
                $where_conditions[] = "DATE(s.timestamp) <= $" . $param_count;
                $params[] = $date_to;
            }

            // Add surveyor filter (only in filter mode)
            if ($surveyor_filter !== 'all') {
                $param_count++;
                $where_conditions[] = "s.surveyor_id = $" . $param_count;
                $params[] = $surveyor_filter;
            }

            // Add remarks date range filter
            if (!empty($remarks_date_from) || !empty($remarks_date_to)) {
                $remarks_conditions = [];

                // Subquery to check if any remark timestamp falls within the range
                $remarks_subquery = "EXISTS (
                    SELECT 1 FROM json_array_elements(sd.remarks::json) AS remark
                    WHERE ";

                $sub_params = [];
                $sub_count = 0;

                if (!empty($remarks_date_from)) {
                    $sub_count++;
                    $remarks_conditions[] = "(remark->>'timestamp')::timestamp >= $" . ($param_count + $sub_count);
                    $sub_params[] = $remarks_date_from . ' 00:00:00';
                }

                if (!empty($remarks_date_to)) {
                    $sub_count++;
                    $remarks_conditions[] = "(remark->>'timestamp')::timestamp <= $" . ($param_count + $sub_count);
                    $sub_params[] = $remarks_date_to . ' 23:59:59';
                }

                $remarks_subquery .= implode(" AND ", $remarks_conditions);
                $remarks_subquery .= ")";

                $where_conditions[] = $remarks_subquery;

                // Add subquery parameters to main params
                foreach ($sub_params as $sub_param) {
                    $param_count++;
                    $params[] = $sub_param;
                }
            }
        }

        $where_clause = $where_conditions ? "WHERE " . implode(" AND ", $where_conditions) : "";

        // Get total count for filtered results
        $count_query = "SELECT COUNT(*) FROM survey_data s 
                        LEFT JOIN student_data sd ON s.family_id = sd.family_id 
                        LEFT JOIN rssimyaccount_members rm ON s.surveyor_id = rm.associatenumber
                        $where_clause";
        $count_result = pg_query_params($con, $count_query, $params);
        $total_filtered_records = pg_fetch_result($count_result, 0, 0);

        // Get students data with pagination
        $params[] = $limit;
        $params[] = $offset;

        $query = "SELECT s.*, sd.id as student_id, sd.student_name, sd.age, sd.gender, sd.grade, sd.status as student_status, 
                         sd.already_going_school, sd.school_type, sd.already_coaching, sd.coaching_name, sd.remarks,
                         rm.fullname AS surveyor_name
                  FROM survey_data s 
                  LEFT JOIN student_data sd ON s.family_id = sd.family_id 
                  LEFT JOIN rssimyaccount_members rm ON s.surveyor_id = rm.associatenumber
                  $where_clause 
                  ORDER BY s.timestamp DESC 
                  LIMIT $" . ($param_count + 1) . " OFFSET $" . ($param_count + 2);

        $result = pg_query_params($con, $query, $params);

        if ($result) {
            $records = pg_fetch_all($result) ?: [];
            $isLastBatch = !$limit || count($records) < $limit;

            echo json_encode([
                "success" => true,
                "records" => $records,
                "isLastBatch" => $isLastBatch,
                "totalFiltered" => (int)$total_filtered_records,
                "currentOffset" => $offset,
                "currentLimit" => $limit
            ]);
        } else {
            echo json_encode([
                "success" => false,
                "message" => "Error fetching data.",
            ]);
        }
        exit;
    } elseif ($_POST['formType'] === 'get_remarks') {
        // Handle AJAX request to get remarks
        $student_id = $_POST['student_id'];

        $query = "SELECT remarks FROM student_data WHERE id = $1";
        $result = pg_query_params($con, $query, array($student_id));

        if ($result && pg_num_rows($result) > 0) {
            $row = pg_fetch_assoc($result);
            $remarks = $row['remarks'];

            // Parse remarks as JSON or return as is
            $remarks_data = [];
            if (!empty($remarks)) {
                // Try to decode as JSON (new format)
                $decoded_remarks = json_decode($remarks, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_remarks)) {
                    // For each remark, fetch the profile photo of the person who added it
                    foreach ($decoded_remarks as &$remark_item) {
                        if (isset($remark_item['added_by'])) {
                            // Query to get profile photo and fullname from rssimyaccount_members
                            $profile_query = "SELECT fullname, photo FROM rssimyaccount_members WHERE fullname = $1 LIMIT 1";
                            $profile_result = pg_query_params($con, $profile_query, array($remark_item['added_by']));

                            if ($profile_result && pg_num_rows($profile_result) > 0) {
                                $profile_row = pg_fetch_assoc($profile_result);
                                $remark_item['photo'] = $profile_row['photo'];
                                $remark_item['added_by'] = $profile_row['fullname']; // Ensure correct name
                            } else {
                                $remark_item['photo'] = '';
                            }
                        } else {
                            $remark_item['photo'] = '';
                        }
                    }
                    $remarks_data = $decoded_remarks;
                } else {
                    // If not JSON, treat as single remark with current timestamp
                    $current_user_fullname = $_SESSION['fullname'] ?? 'System';

                    // Get profile photo for current user
                    $profile_query = "SELECT photo FROM rssimyaccount_members WHERE fullname = $1 LIMIT 1";
                    $profile_result = pg_query_params($con, $profile_query, array($current_user_fullname));
                    $photo = '';
                    if ($profile_result && pg_num_rows($profile_result) > 0) {
                        $profile_row = pg_fetch_assoc($profile_result);
                        $photo = $profile_row['photo'];
                    }

                    $remarks_data[] = [
                        'remark' => $remarks,
                        'timestamp' => date('Y-m-d H:i:s'),
                        'added_by' => $current_user_fullname,
                        'photo' => $photo
                    ];
                }
            }

            echo json_encode([
                "success" => true,
                "remarks" => $remarks_data
            ]);
        } else {
            echo json_encode([
                "success" => false,
                "message" => "Student not found."
            ]);
        }
        exit;
    } elseif ($_POST['formType'] === 'update_status') {
        // Handle AJAX status update
        $id = $_POST['id'];
        $status = $_POST['status'];
        $new_remark = $_POST['remark'] ?? '';

        // Get current user's fullname
        $current_user_fullname = 'Unknown';
        if (isset($_SESSION['aid'])) {
            $user_query = "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1";
            $user_result = pg_query_params($con, $user_query, array($associatenumber));
            if ($user_result && pg_num_rows($user_result) > 0) {
                $user_row = pg_fetch_assoc($user_result);
                $current_user_fullname = $user_row['fullname'];
            }
        }

        // Get existing remarks
        $get_remarks_query = "SELECT remarks FROM student_data WHERE id = $1";
        $get_remarks_result = pg_query_params($con, $get_remarks_query, array($id));

        $remarks_array = [];
        if ($get_remarks_result && pg_num_rows($get_remarks_result) > 0) {
            $row = pg_fetch_assoc($get_remarks_result);
            $existing_remarks = $row['remarks'];

            if (!empty($existing_remarks)) {
                // Try to decode existing remarks as JSON
                $decoded_remarks = json_decode($existing_remarks, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_remarks)) {
                    $remarks_array = $decoded_remarks;
                } else {
                    // If not JSON, convert existing remark to new format
                    $remarks_array[] = [
                        'remark' => $existing_remarks,
                        'timestamp' => date('Y-m-d H:i:s'),
                        'added_by' => $current_user_fullname
                    ];
                }
            }
        }

        // Add new remark if provided
        if (!empty($new_remark)) {
            $remarks_array[] = [
                'remark' => $new_remark,
                'timestamp' => date('Y-m-d H:i:s'),
                'added_by' => $current_user_fullname
            ];
        }

        // Update database
        $query = "UPDATE student_data SET status = $1, remarks = $2 WHERE id = $3";
        $result = pg_query_params($con, $query, array(
            $status,
            json_encode($remarks_array),
            $id
        ));

        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Status and remarks updated successfully!'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Failed to update status and remarks!'
            ]);
        }
        exit;
    }
}

// Get total records count for initial load (without filters)
$count_query = "SELECT COUNT(*) FROM survey_data";
$count_result = pg_query($con, $count_query);
$total_records = pg_fetch_result($count_result, 0, 0);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>

    <!-- Add daterangepicker CSS -->
    <link rel="stylesheet" type="text/css" href="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.css" />
    <!-- Include Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <!-- jQuery Library -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

    <!-- Add moment.js and daterangepicker JS -->
    <script src="https://cdn.jsdelivr.net/momentjs/latest/moment.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/daterangepicker/daterangepicker.min.js"></script>

    <!-- Include Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

    <style>
        .student-details {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
        }

        .detail-row {
            margin-bottom: 8px;
            padding-bottom: 8px;
            border-bottom: 1px solid #e9ecef;
        }

        .detail-label {
            font-weight: 600;
            color: #495057;
        }

        .detail-value {
            color: #212529;
        }

        /* Loader styling */
        #progressLoader .loader {
            border: 8px solid #f3f3f3;
            border-top: 8px solid #3498db;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            animation: spin 2s linear infinite;
        }

        @keyframes spin {
            0% {
                transform: rotate(0deg);
            }

            100% {
                transform: rotate(360deg);
            }
        }

        .table-responsive {
            max-height: 600px;
            overflow-y: auto;
        }

        .form-control:disabled {
            background-color: #e9ecef;
            opacity: 0.6;
        }

        .form-check-input:checked {
            background-color: #0d6efd;
            border-color: #0d6efd;
        }

        #recordsInfo {
            font-weight: 600;
            color: #495057;
        }

        .short-address {
            display: inline;
        }

        .full-address {
            display: none;
        }

        .status-badge {
            font-size: 0.875em;
            padding: 0.35em 0.65em;
        }

        .no-student-data {
            color: #6c757d;
            font-style: italic;
        }

        .filter-row {
            margin-bottom: 15px;
        }

        .date-range-picker {
            position: relative;
        }

        .daterangepicker {
            font-family: inherit;
        }

        /* Remarks Styles */
        .remarks-history {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
        }

        .remark-item {
            background-color: white;
            padding: 10px;
            border-radius: 3px;
            border-left: 4px solid #0d6efd;
            margin-bottom: 10px;
        }

        .remarks-list {
            max-height: 200px;
            overflow-y: auto;
        }

        .remark-content p {
            margin-bottom: 5px;
            word-wrap: break-word;
        }

        .filter-section {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
        }

        .filter-title {
            font-size: 0.9rem;
            font-weight: 600;
            color: #495057;
            margin-bottom: 10px;
        }

        tr.table-success {
            background-color: #d1e7dd !important;
            transition: background-color 0.5s ease;
        }
    </style>
    <style>
        /* Facebook-style comments */
        .fb-comment-item {
            transition: background-color 0.2s ease;
        }

        .fb-comment-item:hover {
            background-color: #f8f9fa;
        }

        .fb-comment-avatar {
            flex-shrink: 0;
        }

        .fb-avatar-img {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            object-fit: cover;
        }

        .fb-avatar-initials {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            font-size: 16px;
            text-transform: uppercase;
        }

        .fb-comment-header {
            display: flex;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 4px;
        }

        .fb-comment-author {
            font-weight: 600;
            color: #1a1a1a;
            font-size: 14px;
        }

        .fb-comment-time {
            font-size: 12px;
            color: #65676b;
        }

        .fb-comment-text {
            font-size: 14px;
            color: #1a1a1a;
            line-height: 1.4;
            word-wrap: break-word;
        }

        /* Different avatar background colors for variety */
        .fb-avatar-initials[data-color="0"] {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        }

        .fb-avatar-initials[data-color="1"] {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        }

        .fb-avatar-initials[data-color="2"] {
            background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        }

        .fb-avatar-initials[data-color="3"] {
            background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
        }

        .fb-avatar-initials[data-color="4"] {
            background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
        }

        .fb-avatar-initials[data-color="5"] {
            background: linear-gradient(135deg, #a18cd1 0%, #fbc2eb 100%);
        }

        /* Like button and actions (optional) */
        .fb-comment-actions {
            margin-top: 4px;
        }

        .fb-comment-action-btn {
            background: none;
            border: none;
            color: #65676b;
            font-size: 12px;
            padding: 4px 8px;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.2s;
        }

        .fb-comment-action-btn:hover {
            background-color: #f0f2f5;
            color: #1a1a1a;
        }
        /* redesign */
        .rm .filter-section { background: #f6f8fb; border: 1px solid var(--rm-line); border-radius: 12px; }
        .rm .filter-title { font-weight: 700; color: #334155; }
        .rm .form-label { font-size: .78rem; font-weight: 600; color: var(--rm-sub); }
        .rm #studentsTable thead th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); background: #fafbfc; white-space: nowrap; }
        .sv-stages { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
        .sv-stage { border: 1px solid var(--rm-line); background: #fff; border-radius: 12px; padding: 8px 12px; text-align: left; min-width: 130px; }
        .sv-stage .k { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; }
        .sv-stage .v { font-size: 1.25rem; font-weight: 700; }
        .sv-stage.on { border-color: var(--rm-brand); box-shadow: 0 0 0 3px var(--rm-brand-soft); }
        .sv-more { cursor: pointer; user-select: none; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section">
            <?= ui_nav('survey', 'survey_view.php') ?>
            <?php
            $svCounts = [];
            $svR = @pg_query($con, "SELECT COALESCE(status, 'null') AS st, COUNT(*) AS n FROM student_data GROUP BY 1");
            if ($svR) while ($svRow = pg_fetch_assoc($svR)) $svCounts[$svRow['st']] = (int)$svRow['n'];
            $svGroups = [
                ['all', 'All students', array_sum($svCounts)],
                ['null', 'No status yet', $svCounts['null'] ?? 0],
                ['Follow-up Pending', 'Follow-up pending', $svCounts['Follow-up Pending'] ?? 0],
                ['Interested - Decision Pending', 'Interested', $svCounts['Interested - Decision Pending'] ?? 0],
                ['Enrollment Completed', 'Enrolled', $svCounts['Enrollment Completed'] ?? 0],
                ['Not Interested', 'Not interested', $svCounts['Not Interested'] ?? 0],
                ['Not Reachable', 'Not reachable', $svCounts['Not Reachable'] ?? 0],
            ];
            ?>
            <div class="sv-stages" id="svStages">
                <?php foreach ($svGroups as [$val, $label, $n]): ?>
                    <button type="button" class="sv-stage<?= $val === 'all' ? ' on' : '' ?>" data-v="<?= htmlspecialchars($val) ?>"><div class="k"><?= htmlspecialchars($label) ?></div><div class="v"><?= $n ?></div></button>
                <?php endforeach; ?>
            </div>
            <div class="row">
                <div class="col-12">
                    <div class="ui-card">
                        <div class="ui-pad">
                            <!-- Success/Error Messages -->
                            <div id="alertContainer"></div>

                            <!-- Add progress loader HTML -->
                            <div id="pageOverlay" style="display:none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.5); z-index: 9999;">
                                <div id="progressLoader" style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);">
                                    <p>Loading, please wait...</p>
                                    <div class="loader"></div>
                                </div>
                            </div>

                            <!-- Filters -->
                            <div class="filter-section">
                                <div class="filter-title">Main Filters</div>
                                <form id="filterForm" class="mb-3" onsubmit="handleFormSubmit(event)">
                                    <div class="row filter-row">
                                        <div class="col-md-3">
                                            <label for="status" class="form-label">Status</label>
                                            <select class="form-select" id="status" name="status">
                                                <option value="all" selected>All Status</option>
                                                <!-- Inquiry Stage -->
                                                <option value="Came for Inquiry">Came for Inquiry</option>
                                                <option value="Telephonic Inquiry">Telephonic Inquiry</option>
                                                <!-- Follow-up Stage -->
                                                <option value="Follow-up Pending">Follow-up Pending</option>
                                                <option value="Follow-up Done">Follow-up Done</option>
                                                <!-- Interest Stage -->
                                                <option value="Interested - Decision Pending">Interested - Decision Pending</option>
                                                <!-- Enrollment Stage -->
                                                <option value="Enrollment Initiated">Enrollment Initiated</option>
                                                <option value="Enrollment Completed">Enrollment Completed</option>
                                                <!-- Non-conversion Stage -->
                                                <option value="No Show">No Show</option>
                                                <option value="Not Interested">Not Interested</option>
                                                <option value="Not Reachable">Not Reachable</option>
                                                <!-- Null Status Option -->
                                                <option value="null">No Status (Not Set)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label for="surveyor_filter" class="form-label">Surveyor</label>
                                            <select class="form-select" id="surveyor_filter" name="surveyor_filter">
                                                <option value="all" selected>All Surveyors</option>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label for="date_range" class="form-label">Survey Date Range</label>
                                            <input type="text" class="form-control" id="date_range" name="date_range" placeholder="Select survey date range">
                                        </div>
                                    </div>
                                    <div class="row filter-row">
                                        <div class="col-md-8">
                                            <label for="search" class="form-label">Search</label>
                                            <input type="text" class="form-control" id="search" name="search" placeholder="Search by name, contact, parent name, family ID, address, surveyor...">
                                        </div>
                                        <div class="col-md-4 d-flex align-items-end mt-3 mt-md-0">
                                            <button type="button" id="applyFilters" class="btn btn-primary me-2">Apply Filters</button>
                                            <button type="button" id="resetFilters" class="btn btn-outline-secondary">Reset</button>
                                        </div>
                                    </div>
                                    <div class="row mt-1 mb-1">
                                        <div class="col-md-12">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="toggleSearchMode">
                                                <label class="form-check-label" for="toggleSearchMode">Enable Search Mode (ignores status filter)</label>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>

                            <!-- Remarks Date Range Filter -->
                            <div class="sv-more ui-sub mb-2" data-bs-toggle="collapse" data-bs-target="#svRemarksBox"><i class="bi bi-sliders"></i> More filters: when a remark was added</div>
                            <div class="filter-section collapse" id="svRemarksBox">
                                <div class="filter-title">Filter by Remarks Date (When action was taken)</div>
                                <div class="row">
                                    <div class="col-md-3">
                                        <label for="remarks_date_from" class="form-label">From Date</label>
                                        <input type="date" class="form-control" id="remarks_date_from" name="remarks_date_from">
                                    </div>
                                    <div class="col-md-3">
                                        <label for="remarks_date_to" class="form-label">To Date</label>
                                        <input type="date" class="form-control" id="remarks_date_to" name="remarks_date_to">
                                    </div>
                                    <div class="col-md-6 d-flex align-items-end">
                                        <button type="button" id="applyRemarksFilter" class="btn btn-primary me-2">Apply Remarks Filter</button>
                                        <button type="button" id="clearRemarksFilter" class="btn btn-outline-secondary">Clear</button>
                                    </div>
                                </div>
                                <div class="row mt-2">
                                    <div class="col-12">
                                        <small class="text-muted">This filter shows records where any remark was added within the selected date range.</small>
                                    </div>
                                </div>
                            </div>

                            <div class="row mb-3">
                                <div class="col-md-6">
                                    <label for="recordsPerLoad" class="form-label me-2">Records Per Load:</label>
                                    <select id="recordsPerLoad" class="form-select d-inline-block" style="width: auto;">
                                        <option value="20" selected>20</option>
                                        <option value="50">50</option>
                                        <option value="100">100</option>
                                        <option value="200">200</option>
                                    </select>
                                </div>
                                <div class="col-md-6 text-end">
                                    <button class="btn btn-success" onclick="exportToExcel()" id="exportBtn">
                                        <i class="bi bi-file-earmark-excel"></i>
                                        <span class="export-text">Export to Excel</span>
                                        <span class="export-loading" style="display: none;">
                                            <span class="spinner-border spinner-border-sm" role="status"></span>
                                            Exporting...
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- Students Table -->
                            <div class="table-responsive">
                                <table id="studentsTable" class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>SL</th>
                                            <th>Family ID</th>
                                            <th>Student Name</th>
                                            <th>Age</th>
                                            <th>Gender</th>
                                            <th>Grade</th>
                                            <th>Parent Name</th>
                                            <th>Contact</th>
                                            <th>Address</th>
                                            <th>CSA</th>
                                            <th>JSA</th>
                                            <th>Surveyor Name</th>
                                            <th>Timestamp</th>
                                            <th>Status</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="data-tbody">
                                        <!-- Data will be loaded here dynamically -->
                                    </tbody>
                                </table>
                            </div>

                            <div class="text-center mt-3">
                                <button id="loadMoreBtn" class="btn btn-primary">Load More</button>
                                <div id="loadingIndicator" class="mt-2" style="display: none;">
                                    <div class="spinner-border spinner-border-sm" role="status">
                                        <span class="visually-hidden">Loading...</span>
                                    </div>
                                    <span class="ms-2">Loading more records...</span>
                                </div>
                            </div>

                            <div class="row mt-3">
                                <div class="col-md-12 text-center">
                                    <p id="recordsInfo">Loading records...</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>
    <script>
        // Stage chips: pick a status and run the filters
        document.querySelectorAll('#svStages .sv-stage').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('#svStages .sv-stage').forEach(x => x.classList.toggle('on', x === b));
            const sel = document.getElementById('status');
            if (sel) { sel.value = b.dataset.v; sel.dispatchEvent(new Event('change', { bubbles: true })); }
            const tm = document.getElementById('toggleSearchMode'); if (tm && tm.checked) tm.click();
            const ap = document.getElementById('applyFilters'); if (ap) ap.click();
        }));
    </script>

    <!-- Update Status Modal -->
    <div class="modal fade" id="updateStatusModal" tabindex="-1" aria-labelledby="updateStatusModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="updateStatusModalLabel">Update Status & Remarks</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="updateStatusForm">
                    <input type="hidden" name="formType" value="update_status">
                    <input type="hidden" name="id" id="updateStatusStudentId">

                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="statusSelect" class="form-label">Status</label>
                                    <select class="form-select" id="statusSelect" name="status" required>
                                        <option value="">Select Status</option>
                                        <!-- Inquiry Stage -->
                                        <option value="Came for Inquiry">Came for Inquiry</option>
                                        <option value="Telephonic Inquiry">Telephonic Inquiry</option>
                                        <!-- Follow-up Stage -->
                                        <option value="Follow-up Pending">Follow-up Pending</option>
                                        <!-- <option value="Follow-up Done">Follow-up Done</option> -->
                                        <!-- Interest Stage -->
                                        <option value="Interested - Decision Pending">Interested - Decision Pending</option>
                                        <!-- Enrollment Stage -->
                                        <!-- <option value="Enrollment Initiated">Enrollment Initiated</option> -->
                                        <option value="Enrollment Completed">Enrollment Completed</option>
                                        <!-- Non-conversion Stage -->
                                        <!-- <option value="No Show">No Show</option> -->
                                        <option value="Not Interested">Not Interested</option>
                                        <option value="Not Reachable">Not Reachable</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="currentStatus" class="form-label">Current Status</label>
                                    <input type="text" class="form-control" id="currentStatus" readonly>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="remarkText" class="form-label">Add New Remark</label>
                            <textarea class="form-control" id="remarkText" name="remark" rows="3" placeholder="Enter your remarks here..." required></textarea>
                            <div class="form-text">This remark will be added to the remarks history with timestamp.</div>
                        </div>

                        <!-- Remarks History Section -->
                        <div class="remarks-history mt-4">
                            <h6 class="mb-3">Remarks History</h6>
                            <div id="remarksContainer" style="max-height: 200px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 5px; padding: 10px;">
                                <div id="remarksList" class="remarks-list">
                                    <!-- Remarks will be loaded here dynamically -->
                                    <div class="text-muted text-center">Loading remarks...</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary" id="updateStatusSubmitBtn">
                            <span class="submit-text">Update Status & Remarks</span>
                            <span class="loading-spinner" style="display: none;">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                                Updating...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Details Modal -->
    <div class="modal fade" id="viewDetailsModal" tabindex="-1" aria-labelledby="viewDetailsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewDetailsModalLabel">Survey Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="student-details">
                        <h6 class="mb-3">Survey Information</h6>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="detail-row">
                                    <span class="detail-label">Student Name:</span>
                                    <span class="detail-value" id="viewStudentName"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Age:</span>
                                    <span class="detail-value" id="viewAge"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Gender:</span>
                                    <span class="detail-value" id="viewGender"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Grade:</span>
                                    <span class="detail-value" id="viewGrade"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Family ID:</span>
                                    <span class="detail-value" id="viewFamilyId"></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="detail-row">
                                    <span class="detail-label">Parent Name:</span>
                                    <span class="detail-value" id="viewParentName"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Contact:</span>
                                    <span class="detail-value" id="viewContact"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Status:</span>
                                    <span class="detail-value" id="viewStatus"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Earning Source:</span>
                                    <span class="detail-value" id="viewEarningSource"></span>
                                </div>
                            </div>
                        </div>
                        <div class="row mt-2">
                            <div class="col-12">
                                <div class="detail-row">
                                    <span class="detail-label">Address:</span>
                                    <span class="detail-value" id="viewAddress"></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Remarks History Section in View Modal -->
                    <div class="remarks-history mt-4">
                        <h6 class="mb-3">Remarks History</h6>
                        <div id="viewRemarksContainer" style="max-height: 200px; overflow-y: auto; border: 1px solid #e9ecef; border-radius: 5px; padding: 10px;">
                            <div id="viewRemarksList" class="remarks-list">
                                <!-- Remarks will be loaded here dynamically -->
                                <div class="text-muted text-center">Loading remarks...</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#updateStatusModal" id="updateStatusFromViewBtn" style="display: none;">
                        Update Status
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- JavaScript Libraries -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        let offset = 0;
        let isLastBatch = false;
        let currentFilters = {
            status_filter: 'all',
            search_term: '',
            date_from: '',
            date_to: '',
            surveyor_filter: 'all',
            remarks_date_from: '',
            remarks_date_to: ''
        };
        let totalFilteredRecords = 0;
        let currentOffset = 0;
        let currentLimit = 20;
        let currentDateRange = '';

        // Toggle search mode functionality
        $(document).ready(function() {
            const toggleSearch = $('#toggleSearchMode');
            const statusField = $('#status');
            const surveyorField = $('#surveyor_filter');
            const dateRangeField = $('#date_range');
            const searchField = $('#search');
            const applyFiltersBtn = $('#applyFilters');
            const resetFiltersBtn = $('#resetFilters');
            const remarksDateFrom = $('#remarks_date_from');
            const remarksDateTo = $('#remarks_date_to');
            const applyRemarksFilter = $('#applyRemarksFilter');
            const clearRemarksFilter = $('#clearRemarksFilter');

            // Initialize date range picker for survey dates
            $('#date_range').daterangepicker({
                autoUpdateInput: false,
                locale: {
                    cancelLabel: 'Clear',
                    format: 'YYYY-MM-DD'
                }
            });

            // Handle survey date range selection
            $('#date_range').on('apply.daterangepicker', function(ev, picker) {
                $(this).val(picker.startDate.format('YYYY-MM-DD') + ' to ' + picker.endDate.format('YYYY-MM-DD'));
                currentDateRange = $(this).val();

                // Update current filters with parsed dates
                currentFilters.date_from = picker.startDate.format('YYYY-MM-DD');
                currentFilters.date_to = picker.endDate.format('YYYY-MM-DD');
            });

            // Handle survey date range clear
            $('#date_range').on('cancel.daterangepicker', function(ev, picker) {
                $(this).val('');
                currentDateRange = '';
                currentFilters.date_from = '';
                currentFilters.date_to = '';
            });

            // Apply remarks filter
            applyRemarksFilter.click(function() {
                currentFilters.remarks_date_from = remarksDateFrom.val();
                currentFilters.remarks_date_to = remarksDateTo.val();

                if (!currentFilters.remarks_date_from && !currentFilters.remarks_date_to) {
                    showAlert('Please select at least one date for remarks filter', 'warning');
                    return;
                }

                applyFilters();
            });

            // Clear remarks filter
            clearRemarksFilter.click(function() {
                remarksDateFrom.val('');
                remarksDateTo.val('');
                currentFilters.remarks_date_from = '';
                currentFilters.remarks_date_to = '';
                applyFilters();
            });

            // Read URL parameters first
            readURLParameters();

            function toggleSearchMode(preserveFilters = false) {
                if (toggleSearch.is(':checked')) {
                    // Search mode enabled
                    if (!preserveFilters) {
                        statusField.val('all');
                        $('#surveyor_filter').empty();
                        $('#surveyor_filter').append('<option value="all" selected>All Surveyors</option>');
                        $('#surveyor_filter').val('all').trigger('change');
                        dateRangeField.val('');

                        currentFilters = {
                            status_filter: 'all',
                            search_term: currentFilters.search_term,
                            date_from: '',
                            date_to: '',
                            surveyor_filter: 'all',
                            remarks_date_from: currentFilters.remarks_date_from,
                            remarks_date_to: currentFilters.remarks_date_to
                        };
                        currentDateRange = '';
                    }

                    statusField.prop('disabled', true);
                    surveyorField.prop('disabled', true);
                    dateRangeField.prop('disabled', true);
                    searchField.prop('disabled', false);
                    applyFiltersBtn.text('Search');
                } else {
                    // Search mode disabled
                    if (!preserveFilters) {
                        searchField.val('');

                        currentFilters = {
                            status_filter: 'all',
                            search_term: '',
                            date_from: '',
                            date_to: '',
                            surveyor_filter: 'all',
                            remarks_date_from: currentFilters.remarks_date_from,
                            remarks_date_to: currentFilters.remarks_date_to
                        };
                        currentDateRange = '';
                    }

                    statusField.prop('disabled', false);
                    surveyorField.prop('disabled', false);
                    dateRangeField.prop('disabled', false);
                    searchField.prop('disabled', true);
                    applyFiltersBtn.text('Apply Filters');
                }

                if (!preserveFilters) {
                    updateURLParameters();
                }
            }

            function readURLParameters() {
                const urlParams = new URLSearchParams(window.location.search);

                if (urlParams.has('status')) {
                    $('#status').val(urlParams.get('status'));
                    currentFilters.status_filter = urlParams.get('status');
                }

                if (urlParams.has('surveyor')) {
                    $('#surveyor_filter').val(urlParams.get('surveyor'));
                    currentFilters.surveyor_filter = urlParams.get('surveyor');
                }

                if (urlParams.has('date_range')) {
                    const dateRange = urlParams.get('date_range');
                    $('#date_range').val(dateRange);
                    currentDateRange = dateRange;

                    const dates = dateRange.split(' to ');
                    if (dates.length === 2) {
                        currentFilters.date_from = dates[0];
                        currentFilters.date_to = dates[1];
                    }
                } else {
                    if (urlParams.has('date_from') && urlParams.has('date_to')) {
                        const dateFrom = urlParams.get('date_from');
                        const dateTo = urlParams.get('date_to');
                        const dateRange = dateFrom + ' to ' + dateTo;
                        $('#date_range').val(dateRange);
                        currentDateRange = dateRange;
                        currentFilters.date_from = dateFrom;
                        currentFilters.date_to = dateTo;
                    }
                }

                if (urlParams.has('search')) {
                    $('#search').val(urlParams.get('search'));
                    currentFilters.search_term = urlParams.get('search');
                }

                // Read remarks date filters
                if (urlParams.has('remarks_date_from')) {
                    $('#remarks_date_from').val(urlParams.get('remarks_date_from'));
                    currentFilters.remarks_date_from = urlParams.get('remarks_date_from');
                }

                if (urlParams.has('remarks_date_to')) {
                    $('#remarks_date_to').val(urlParams.get('remarks_date_to'));
                    currentFilters.remarks_date_to = urlParams.get('remarks_date_to');
                }

                if (urlParams.has('search_mode')) {
                    const searchMode = urlParams.get('search_mode') === '1';
                    $('#toggleSearchMode').prop('checked', searchMode);
                    toggleSearchMode(true);
                }
            }

            // Handle browser back/forward buttons
            window.addEventListener('popstate', function() {
                readURLParameters();
                applyFilters();
            });

            // Initial state setup
            $('#toggleSearchMode').prop('checked', false);
            toggleSearchMode(true);

            // On checkbox change - only update UI, don't apply filters automatically
            toggleSearch.change(function() {
                toggleSearchMode();
            });

            // Handle Enter key in search field
            searchField.keypress(function(event) {
                if (event.which === 13) {
                    event.preventDefault();
                    applyFilters();
                }
            });

            // Handle form submit
            $('#filterForm').on('submit', function(event) {
                event.preventDefault();
                applyFilters();
                return false;
            });

            // Handle reset filters
            resetFiltersBtn.click(function() {
                // Reset all filters
                currentFilters = {
                    status_filter: 'all',
                    search_term: '',
                    date_from: '',
                    date_to: '',
                    surveyor_filter: 'all',
                    remarks_date_from: '',
                    remarks_date_to: ''
                };
                currentDateRange = '';

                // Reset UI elements
                $('#status').val('all');
                $('#date_range').val('');
                $('#search').val('');
                $('#remarks_date_from').val('');
                $('#remarks_date_to').val('');
                $('#toggleSearchMode').prop('checked', false);

                // Reset Select2
                $('#surveyor_filter').val('all').trigger('change');

                // Update UI state
                toggleSearchMode();

                // Update URL
                updateURLParameters();

                // Apply reset filters
                applyFilters();
            });

            // Handle Select2 clear event
            $('#surveyor_filter').on('select2:clear', function() {
                $(this).val('all').trigger('change');
            });

            // Handle change event for Select2
            $('#surveyor_filter').on('change', function() {
                const currentValue = $(this).val();
                if (!currentValue || currentValue === '' || (Array.isArray(currentValue) && currentValue.length === 0)) {
                    $(this).val('all').trigger('change');
                }
            });

            // Initial load
            fetchRecords();

            // Load more button
            $("#loadMoreBtn").click(() => {
                fetchRecords();
            });

            // Apply filters button
            $("#applyFilters").click(applyFilters);

            // Records per load change
            $("#recordsPerLoad").change(() => {
                fetchRecords(true);
            });
        });

        const fetchRecords = async (reset = false) => {
            if (reset) {
                offset = 0;
                currentOffset = 0;
                isLastBatch = false;
                $('#data-tbody').empty();
                $('#loadMoreBtn').show();
            }

            if (isLastBatch && !reset) return;

            const limit = parseInt($('#recordsPerLoad').val());
            currentLimit = limit;
            $('#loadingIndicator').show();
            $('#loadMoreBtn').prop('disabled', true);

            try {
                const response = await $.post("", {
                    formType: 'ajax_fetch',
                    offset: offset,
                    limit: limit,
                    status_filter: currentFilters.status_filter,
                    search_term: currentFilters.search_term,
                    date_from: currentFilters.date_from,
                    date_to: currentFilters.date_to,
                    surveyor_filter: currentFilters.surveyor_filter,
                    search_mode: $('#toggleSearchMode').is(':checked'),
                    remarks_date_from: currentFilters.remarks_date_from,
                    remarks_date_to: currentFilters.remarks_date_to
                });

                const data = JSON.parse(response);

                if (data.success) {
                    const tbody = $("#data-tbody");
                    const records = data.records;

                    // Update global variables with response data
                    totalFilteredRecords = data.totalFiltered || 0;
                    currentOffset = data.currentOffset || 0;

                    if (records.length > 0) {
                        records.forEach((record, index) => {
                            const hasStudentData = record.student_name !== null && record.student_name !== '';
                            const statusClass = getStatusClass(record.student_status);
                            const displayStatus = record.student_status || '';

                            const row = `
                        <tr data-student-id="${record.student_id || ''}" 
                            data-student-name="${escapeHtml(record.student_name || '')}" 
                            data-age="${escapeHtml(record.age || '')}" 
                            data-gender="${escapeHtml(record.gender || '')}" 
                            data-grade="${escapeHtml(record.grade || '')}" 
                            data-parent-name="${escapeHtml(record.parent_name || '')}"
                            data-contact="${escapeHtml(record.contact || '')}"
                            data-address="${escapeHtml(record.address || '')}"
                            data-family-id="${escapeHtml(record.family_id || '')}"
                            data-earning-source="${escapeHtml(record.earning_source === "other" ? record.other_earning_source_input : record.earning_source || '')}"
                            data-status="${escapeHtml(record.student_status || '')}">
                            <td>${offset + index + 1}</td>
                            <td>${escapeHtml(record.family_id || 'N/A')}</td>
                            <td class="${!hasStudentData ? 'no-student-data' : ''}">${hasStudentData ? escapeHtml(record.student_name) : 'No Student Data'}</td>
                            <td>${hasStudentData ? escapeHtml(record.age) : ''}</td>
                            <td>${hasStudentData ? escapeHtml(record.gender) : ''}</td>
                            <td>${hasStudentData ? escapeHtml(record.grade) : ''}</td>
                            <td>${escapeHtml(record.parent_name || 'N/A')}</td>
                            <td>${record.contact ? `<a href="tel:${record.contact}">${escapeHtml(record.contact)}</a>` : 'N/A'}</td>
                            <td>${record.address ? (record.address.length > 30 ? record.address.substring(0, 30) + "..." : record.address) : 'N/A'}</td>
                            <td>${(()=>{try{const v=record.services_needed; if(!v) return ''; const arr=Array.isArray(v)?v:(typeof v==='string'&&v.trim().startsWith('[')?JSON.parse(v):v); return Array.isArray(arr)&&arr.length? escapeHtml(arr.join(', ')) : (typeof arr==='string'? escapeHtml(arr): ''); }catch(e){return ''}})()}</td>
                            <td>${escapeHtml(record.need_job_assistance || 'N/A')}</td>
                            <td>${escapeHtml(record.surveyor_name || 'N/A')}</td>
                            <td>${escapeHtml(record.timestamp || 'N/A')}</td>
                            <td>${escapeHtml(displayStatus)}</td>
                            <td>
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-link text-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="padding: 0.15rem 0.5rem;">
                                        <i class="bi bi-three-dots-vertical"></i>
                                    </button>
                                    <ul class="dropdown-menu action-dropdown">
                                        <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#viewDetailsModal" onclick="loadStudentDetails(this)">
                                            <i class="bi bi-eye me-2"></i>View Details
                                        </a></li>
                                        ${hasStudentData ? 
                                            `<li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#updateStatusModal" onclick="setStudentId(${record.student_id}, '${escapeHtml(record.student_status || '')}')">
                                                <i class="bi bi-pencil me-2"></i>Update Status
                                            </a></li>` : 
                                            ''}
                                    </ul>
                                </div>
                            </td>
                        </tr>
                    `;
                            tbody.append(row);
                        });

                        offset += records.length;
                        currentOffset = offset;
                        isLastBatch = data.isLastBatch;

                        if (isLastBatch) {
                            $('#loadMoreBtn').hide();
                        }

                        // Update records info
                        updateRecordsInfo();
                    } else if (reset) {
                        tbody.html('<tr><td colspan="15" class="text-center">No records found</td></tr>');
                        $('#loadMoreBtn').hide();
                        updateRecordsInfo();
                    }
                } else {
                    alert(data.message || "Failed to load records.");
                }
            } catch (error) {
                console.error("Error fetching records:", error);
                alert("Error loading records. Please try again.");
            } finally {
                $('#loadingIndicator').hide();
                $('#loadMoreBtn').prop('disabled', false);
            }
        };

        function getStatusClass(status) {
            if (!status || status === 'No Student Data') return 'bg-secondary';
            switch (status) {
                case 'No Show':
                case 'Not Interested':
                case 'Not Reachable':
                    return 'bg-warning';
                case 'Enrollment Completed':
                    return 'bg-success';
                case 'Enrollment Initiated':
                case 'Interested - Decision Pending':
                    return 'bg-info';
                case 'Follow-up Pending':
                    return 'bg-danger';
                case 'Follow-up Done':
                case 'Came for Inquiry':
                case 'Telephonic Inquiry':
                    return 'bg-primary';
                default:
                    return 'bg-secondary';
            }
        }

        function escapeHtml(text) {
            if (!text) return '';
            const map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return text.replace(/[&<>"']/g, m => map[m]);
        }

        function updateRecordsInfo() {
            const showingCount = Math.min(currentOffset, totalFilteredRecords);
            const totalCount = totalFilteredRecords;

            let infoText = '';
            if (totalCount === 0) {
                infoText = '0 of 0 records showing';
            } else {
                infoText = `<strong>${showingCount}</strong> of <strong>${totalCount}</strong> records showing`;

                if (showingCount < totalCount && !isLastBatch) {
                    infoText += ` <span class="text-muted">(${totalCount - showingCount} more available)</span>`;
                } else if (isLastBatch) {
                    infoText += ' <span class="text-success">(all records loaded)</span>';
                }
            }

            $('#recordsInfo').html(infoText);
        }

        function applyFilters() {
            const searchMode = $('#toggleSearchMode').is(':checked');

            // Parse date range if it exists
            let dateFrom = currentFilters.date_from;
            let dateTo = currentFilters.date_to;

            if (currentDateRange && (!dateFrom || !dateTo)) {
                const dates = currentDateRange.split(' to ');
                if (dates.length === 2) {
                    dateFrom = dates[0];
                    dateTo = dates[1];
                }
            }

            // Get surveyor filter value
            let surveyorFilterValue = $('#surveyor_filter').val();
            if (!surveyorFilterValue || surveyorFilterValue === '' || surveyorFilterValue.length === 0) {
                surveyorFilterValue = 'all';
                $('#surveyor_filter').val('all').trigger('change');
            }

            // Preserve remarks date filters
            const remarksDateFrom = currentFilters.remarks_date_from;
            const remarksDateTo = currentFilters.remarks_date_to;

            currentFilters = {
                status_filter: searchMode ? 'all' : $('#status').val(),
                search_term: $('#search').val(),
                date_from: searchMode ? '' : dateFrom,
                date_to: searchMode ? '' : dateTo,
                surveyor_filter: searchMode ? 'all' : surveyorFilterValue,
                remarks_date_from: remarksDateFrom,
                remarks_date_to: remarksDateTo
            };

            // Reset the offset and total when filters change
            offset = 0;
            currentOffset = 0;
            totalFilteredRecords = 0;

            // Update URL parameters
            updateURLParameters();

            fetchRecords(true);
        }

        function updateURLParameters() {
            const params = new URLSearchParams();

            const surveyorValue = currentFilters.surveyor_filter === 'all' ? 'all' : currentFilters.surveyor_filter;

            params.set('status', currentFilters.status_filter);
            params.set('search', currentFilters.search_term);
            params.set('date_from', currentFilters.date_from);
            params.set('date_to', currentFilters.date_to);
            params.set('date_range', currentDateRange);
            params.set('surveyor', surveyorValue);
            params.set('search_mode', $('#toggleSearchMode').is(':checked') ? '1' : '0');

            // Add remarks date filters to URL
            if (currentFilters.remarks_date_from) {
                params.set('remarks_date_from', currentFilters.remarks_date_from);
            }
            if (currentFilters.remarks_date_to) {
                params.set('remarks_date_to', currentFilters.remarks_date_to);
            }

            const newUrl = window.location.pathname + '?' + params.toString();
            window.history.pushState({}, '', newUrl);
        }

        function setStudentId(id, currentStatus) {
            document.getElementById('updateStatusStudentId').value = id;
            document.getElementById('statusSelect').value = currentStatus;
            document.getElementById('currentStatus').value = currentStatus;
            document.getElementById('remarkText').value = '';

            // Load remarks for this student
            loadRemarks(id, 'remarksList');
        }

        function loadStudentDetails(element) {
            const row = $(element).closest('tr');
            const hasStudentData = row.find('td:nth-child(3)').hasClass('no-student-data') ? false : true;
            const studentId = row.data('student-id');

            document.getElementById('viewStudentName').textContent = hasStudentData ? row.data('student-name') : 'No Student Data';
            document.getElementById('viewAge').textContent = hasStudentData ? row.data('age') : 'N/A';
            document.getElementById('viewGender').textContent = hasStudentData ? row.data('gender') : 'N/A';
            document.getElementById('viewGrade').textContent = hasStudentData ? row.data('grade') : 'N/A';
            document.getElementById('viewParentName').textContent = row.data('parent-name') || 'N/A';
            document.getElementById('viewContact').textContent = row.data('contact') || 'N/A';
            document.getElementById('viewAddress').textContent = row.data('address') || 'N/A';
            document.getElementById('viewFamilyId').textContent = row.data('family-id') || 'N/A';
            document.getElementById('viewEarningSource').textContent = row.data('earning-source') || 'N/A';

            const status = row.data('status') || '';
            const statusElement = document.getElementById('viewStatus');
            statusElement.textContent = status || 'Not Set';
            statusElement.className = 'badge status-badge ' + getStatusClass(status);

            if (hasStudentData && studentId) {
                loadRemarks(studentId, 'viewRemarksList');
            } else {
                $('#viewRemarksList').html('<div class="text-muted text-center">No remarks available</div>');
            }

            const updateStatusBtn = document.getElementById('updateStatusFromViewBtn');
            if (hasStudentData && row.data('student-id')) {
                updateStatusBtn.style.display = 'inline-block';
                updateStatusBtn.onclick = function() {
                    setStudentId(row.data('student-id'), status);
                    $('#viewDetailsModal').modal('hide');
                    $('#updateStatusModal').modal('show');
                };
            } else {
                updateStatusBtn.style.display = 'none';
            }
        }

        // Update the loadRemarks function to include profile photo URL
        function loadRemarks(studentId, containerId) {
            const container = $('#' + containerId);
            container.html('<div class="text-muted text-center">Loading remarks...</div>');

            $.post("", {
                formType: 'get_remarks',
                student_id: studentId
            }, function(response) {
                const data = JSON.parse(response);

                if (data.success) {
                    const remarks = data.remarks;

                    if (remarks && remarks.length > 0) {
                        let remarksHtml = '';

                        remarks.sort((a, b) => new Date(b.timestamp) - new Date(a.timestamp));

                        remarks.forEach((remarkObj, index) => {
                            const formattedDate = new Date(remarkObj.timestamp).toLocaleString('en-GB', {
                                day: '2-digit',
                                month: '2-digit',
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit',
                                hour12: true
                            });
                            const addedBy = remarkObj.added_by || 'Unknown';
                            const profilePhoto = remarkObj.photo || '';
                            const userInitials = getInitials(addedBy);

                            remarksHtml += `
                        <div class="fb-comment-item ${index < remarks.length - 1 ? 'border-bottom' : ''}" style="display: flex; gap: 12px; margin-bottom: 16px; padding-bottom: 12px;">
                            <div class="fb-comment-avatar">
                                ${profilePhoto ? 
                                    `<img src="${escapeHtml(profilePhoto)}" alt="${escapeHtml(addedBy)}" class="fb-avatar-img" onerror="this.onerror=null; this.src=''; this.parentElement.innerHTML = '<div class=\\'fb-avatar-initials\\'>${userInitials}</div>'">` : 
                                    `<div class="fb-avatar-initials">${userInitials}</div>`
                                }
                            </div>
                            <div class="fb-comment-content" style="flex: 1;">
                                <div class="fb-comment-header">
                                    <strong class="fb-comment-author">${escapeHtml(addedBy)}</strong>
                                    <span class="fb-comment-time">${formattedDate}</span>
                                </div>
                                <div class="fb-comment-text">
                                    <p class="mb-1">${escapeHtml(remarkObj.remark)}</p>
                                </div>
                            </div>
                        </div>
                    `;
                        });

                        container.html(remarksHtml);
                    } else {
                        container.html('<div class="text-muted text-center">No remarks yet</div>');
                    }
                } else {
                    container.html('<div class="text-danger text-center">Failed to load remarks</div>');
                }
            }).fail(function() {
                container.html('<div class="text-danger text-center">Error loading remarks</div>');
            });
        }

        // Helper function to get initials from name
        function getInitials(name) {
            if (!name) return '?';
            const nameParts = name.trim().split(' ');
            if (nameParts.length === 1) return nameParts[0].charAt(0).toUpperCase();
            return (nameParts[0].charAt(0) + nameParts[nameParts.length - 1].charAt(0)).toUpperCase();
        }

        // Handle AJAX form submission for status update
        $(document).ready(function() {
            $('#updateStatusForm').on('submit', function(e) {
                e.preventDefault();

                const submitBtn = $('#updateStatusSubmitBtn');
                const submitText = submitBtn.find('.submit-text');
                const loadingSpinner = submitBtn.find('.loading-spinner');

                submitText.hide();
                loadingSpinner.show();
                submitBtn.prop('disabled', true);

                const formData = $(this).serialize();
                const studentId = $('#updateStatusStudentId').val();
                const newStatus = $('#statusSelect').val();
                const newRemark = $('#remarkText').val();

                $.ajax({
                    url: '',
                    type: 'POST',
                    data: formData,
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            $('#updateStatusModal').modal('hide');
                            showAlert(response.message, 'success');

                            // Update only the specific row that was modified
                            updateSpecificRow(studentId, newStatus, newRemark);
                        } else {
                            showAlert(response.message, 'danger');
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('Error:', error);
                        showAlert('Error updating status. Please try again.', 'danger');
                    },
                    complete: function() {
                        submitText.show();
                        loadingSpinner.hide();
                        submitBtn.prop('disabled', false);
                    }
                });
            });
        });

        // Function to update only the specific row that was modified
        function updateSpecificRow(studentId, newStatus, newRemark) {
            // Find the row with this student ID
            const row = $(`tr[data-student-id="${studentId}"]`);

            if (row.length) {
                // Update the status cell
                const statusCell = row.find('td:nth-child(14)');
                statusCell.text(newStatus);

                // Update the data-status attribute
                row.attr('data-status', newStatus);

                // Optionally, show a small indicator that the row was updated
                row.addClass('table-success');
                setTimeout(() => {
                    row.removeClass('table-success');
                }, 2000);

                // Update the count of records shown (optional - you might want to keep it as is)
                // No need to reload the entire table or reset pagination
            } else {
                // If row not found in current view, just refresh the current page
                // This handles cases where the updated record might have moved out of current view
                // due to status change affecting filters
                const currentOffset = offset;
                fetchRecords(true);
                offset = currentOffset; // Restore the offset
            }
        }

        function showAlert(message, type) {
            const alertHtml = `
                <div class="alert alert-${type} alert-dismissible fade show" role="alert">
                    ${message}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            `;
            $('#alertContainer').html(alertHtml);

            // Auto dismiss after 5 seconds
            setTimeout(() => {
                $('.alert').alert('close');
            }, 5000);
        }

        function exportToExcel() {
            const exportBtn = document.getElementById('exportBtn');
            const exportText = exportBtn.querySelector('.export-text');
            const exportLoading = exportBtn.querySelector('.export-loading');

            exportText.style.display = 'none';
            exportLoading.style.display = 'inline';
            exportBtn.disabled = true;

            const params = new URLSearchParams();
            params.append('status', currentFilters.status_filter);
            params.append('search', currentFilters.search_term);
            params.append('date_from', currentFilters.date_from);
            params.append('date_to', currentFilters.date_to);
            params.append('date_range', currentDateRange);
            params.append('surveyor', currentFilters.surveyor_filter);
            params.append('search_mode', $('#toggleSearchMode').is(':checked') ? '1' : '0');

            if (currentFilters.remarks_date_from) {
                params.append('remarks_date_from', currentFilters.remarks_date_from);
            }
            if (currentFilters.remarks_date_to) {
                params.append('remarks_date_to', currentFilters.remarks_date_to);
            }

            window.location.href = 'export_students.php?' + params.toString();

            setTimeout(() => {
                exportText.style.display = 'inline';
                exportLoading.style.display = 'none';
                exportBtn.disabled = false;
            }, 5000);
        }

        // Reset modal state when closed
        $('#updateStatusModal').on('hidden.bs.modal', function() {
            const submitBtn = $('#updateStatusSubmitBtn');
            submitBtn.find('.submit-text').show();
            submitBtn.find('.loading-spinner').hide();
            submitBtn.prop('disabled', false);
        });
    </script>
    <script>
        $(document).ready(function() {
            // Initialize Select2 for associate numbers
            $('#surveyor_filter').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return {
                            q: params.term
                        };
                    },
                    processResults: function(data) {
                        return {
                            results: data.results
                        };
                    },
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Select associate(s)',
                allowClear: true,
            }).on('select2:clear', function() {
                $(this).val('all').trigger('change');
            });

            // Force set the value after a short delay
            setTimeout(function() {
                const urlParams = new URLSearchParams(window.location.search);
                const surveyorValue = urlParams.get('surveyor');

                if (surveyorValue && surveyorValue !== 'all') {
                    $('#surveyor_filter').val(surveyorValue).trigger('change');

                    // If still not showing, manually create option
                    if ($('#surveyor_filter').val() !== surveyorValue) {
                        const displayText = surveyorValue;
                        const option = new Option(displayText, surveyorValue, true, true);
                        $('#surveyor_filter').append(option).trigger('change');
                    }
                } else {
                    $('#surveyor_filter').val('all').trigger('change');
                }
            }, 500);
        });
    </script>
</body>

</html>