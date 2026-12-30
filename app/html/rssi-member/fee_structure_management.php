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

// Process form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_fee_structure'])) {
        // Handle multiple fee submissions
        if (isset($_POST['multiple_fees'])) {
            $studentType = pg_escape_string($con, $_POST['student_type']);
            $effectiveFrom = $_POST['effective_from'];
            $locationId = isset($_POST['location_id']) && $_POST['location_id'] !== ''
                ? (int)$_POST['location_id']
                : 'NULL';

            // Get the array of selected classes
            $selectedClasses = $_POST['class']; // This should be an array from your form

            foreach ($selectedClasses as $class) {
                $class = pg_escape_string($con, $class);

                foreach ($_POST['category_id'] as $index => $categoryId) {
                    if (!empty($categoryId) && isset($_POST['amount'][$index]) && !empty($_POST['amount'][$index])) {
                        $amount = $_POST['amount'][$index];
                        $categoryId = (int)$categoryId;

                        // Build location condition for the UPDATE and INSERT
                        $locationCondition = ($locationId === 'NULL')
                            ? "location_id IS NULL"
                            : "location_id = $locationId";
                        $locationValue = ($locationId === 'NULL') ? 'NULL' : $locationId;

                        // End previous effective period for this class and category
                        $endPreviousQuery = "UPDATE fee_structure 
                                            SET effective_until = '$effectiveFrom'::date - INTERVAL '1 day'
                                            WHERE class = '$class' 
                                            AND student_type = '$studentType'
                                            AND category_id = $categoryId
                                            AND $locationCondition
                                            AND (effective_until IS NULL OR effective_until >= '$effectiveFrom')";
                        pg_query($con, $endPreviousQuery);

                        // Insert new fee structure for this class
                        $query = "INSERT INTO fee_structure 
                                 (class, student_type, category_id, amount, effective_from, location_id, created_at)
                                 VALUES ('$class', '$studentType', $categoryId, $amount, '$effectiveFrom', $locationValue, NOW())";
                        pg_query($con, $query);
                    }
                }
            }

            echo "<script>
                    alert('Fee structures added successfully for all selected classes!');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        } else {
            // Original single fee submission
            $class = pg_escape_string($con, $_POST['class']);
            $studentType = pg_escape_string($con, $_POST['student_type']);
            $categoryId = $_POST['category_id'];
            $amount = $_POST['amount'];
            $effectiveFrom = $_POST['effective_from'];
            $locationId = isset($_POST['location_id']) && $_POST['location_id'] !== ''
                ? (int)$_POST['location_id']
                : null;

            $locationCondition = is_null($locationId) ? "location_id IS NULL" : "location_id = $locationId";
            $locationValue = is_null($locationId) ? 'NULL' : $locationId;

            // End previous effective period
            $endPreviousQuery = "UPDATE fee_structure 
                                SET effective_until = '$effectiveFrom'::date - INTERVAL '1 day'
                                WHERE class = '$class' 
                                AND student_type = '$studentType'
                                AND category_id = $categoryId
                                AND $locationCondition
                                AND effective_until IS NULL";
            pg_query($con, $endPreviousQuery);

            // Insert new fee structure
            $query = "INSERT INTO fee_structure 
                     (class, student_type, category_id, amount, effective_from, location_id)
                     VALUES ('$class', '$studentType', $categoryId, $amount, '$effectiveFrom', $locationValue)";
            pg_query($con, $query);

            echo "<script>
                    alert('Fee structure added successfully!');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        }
    } elseif (isset($_POST['deactivate_fee'])) {
        $feeId = $_POST['fee_id'];
        $deactivateDate = $_POST['deactivate_date'];
        $feeType = $_POST['fee_type'] ?? 'standard'; // Default to standard if not specified

        // Validate date
        if (empty($deactivateDate)) {
            echo "<script>
                    alert('Please select a deactivation date');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        }

        // Validate fee ID
        if (!is_numeric($feeId) || $feeId <= 0) {
            echo "<script>
                    alert('Invalid fee ID');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        }

        // Determine which table to update based on fee type
        $tableName = ($feeType === 'student') ? 'student_specific_fees' : 'fee_structure';
        $idField = ($feeType === 'student') ? 'id' : 'id'; // Both tables use 'id' as primary key

        // Begin transaction
        pg_query($con, "BEGIN");

        try {
            // First verify the fee exists and is active
            $checkQuery = "SELECT 1 FROM $tableName 
                          WHERE $idField = $feeId 
                          AND (effective_until IS NULL OR effective_until >= '$deactivateDate')";
            $checkResult = pg_query($con, $checkQuery);

            if (pg_num_rows($checkResult) == 0) {
                throw new Exception("Fee not found or already inactive");
            }

            // Update effective_until date
            $updateQuery = "UPDATE $tableName 
                           SET effective_until = '$deactivateDate'
                           WHERE $idField = $feeId
                           AND (effective_until IS NULL OR effective_until > '$deactivateDate')";

            if (pg_query($con, $updateQuery)) {
                pg_query($con, "COMMIT");

                // Log the deactivation
                $logMessage = ($feeType === 'student')
                    ? "Student-specific fee ID $feeId deactivated effective $deactivateDate"
                    : "Standard fee ID $feeId deactivated effective $deactivateDate";

                // logActivity($con, $logMessage, $_SESSION['aid']);

                echo "<script>
                        alert('Fee deactivated successfully!');
                        window.location.href = 'fee_structure_management.php';
                      </script>";
            } else {
                throw new Exception(pg_last_error($con));
            }
        } catch (Exception $e) {
            pg_query($con, "ROLLBACK");
            echo "<script>
                    alert('Failed to deactivate fee: " . addslashes($e->getMessage()) . "');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
        }
        exit;
    }
    // ADD BULK DEACTIVATION CODE RIGHT HERE - AFTER the individual deactivation block
    elseif (isset($_POST['bulk_deactivate_fees'])) {
        $feeIds = explode(',', $_POST['fee_ids']);
        $deactivateDate = $_POST['deactivate_date'];
        $feeType = $_POST['fee_type'] ?? 'standard';

        // Validate date
        if (empty($deactivateDate)) {
            echo "<script>
                    alert('Please select a deactivation date');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        }

        // Validate fee IDs
        $validFeeIds = array_filter($feeIds, function ($id) {
            return is_numeric($id) && $id > 0;
        });

        if (empty($validFeeIds)) {
            echo "<script>
                    alert('Invalid fee IDs');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
            exit;
        }

        // Determine which table to update based on fee type
        $tableName = ($feeType === 'student') ? 'student_specific_fees' : 'fee_structure';
        $idField = ($feeType === 'student') ? 'id' : 'id';

        // Begin transaction
        pg_query($con, "BEGIN");

        try {
            $successCount = 0;
            $errorIds = [];

            foreach ($validFeeIds as $feeId) {
                // First verify the fee exists and is active
                $checkQuery = "SELECT 1 FROM $tableName 
                              WHERE $idField = $feeId 
                              AND (effective_until IS NULL OR effective_until >= '$deactivateDate')";
                $checkResult = pg_query($con, $checkQuery);

                if (pg_num_rows($checkResult) == 0) {
                    $errorIds[] = $feeId;
                    continue;
                }

                // Update effective_until date
                $updateQuery = "UPDATE $tableName 
                               SET effective_until = '$deactivateDate'
                               WHERE $idField = $feeId
                               AND (effective_until IS NULL OR effective_until > '$deactivateDate')";

                if (pg_query($con, $updateQuery)) {
                    $successCount++;
                } else {
                    $errorIds[] = $feeId;
                }
            }

            if ($successCount > 0) {
                pg_query($con, "COMMIT");

                $message = "Successfully deactivated $successCount fee(s).";
                if (!empty($errorIds)) {
                    $message .= " Failed to deactivate " . count($errorIds) . " fee(s) (IDs: " . implode(', ', $errorIds) . ").";
                }

                echo "<script>
                        alert('$message');
                        window.location.href = 'fee_structure_management.php';
                      </script>";
            } else {
                throw new Exception("Failed to deactivate any fees. Please check if the fees are already inactive.");
            }
        } catch (Exception $e) {
            pg_query($con, "ROLLBACK");
            echo "<script>
                    alert('Failed to bulk deactivate fees: " . addslashes($e->getMessage()) . "');
                    window.location.href = 'fee_structure_management.php';
                  </script>";
        }
        exit;
    }
}

// Get all categories
$categories = pg_fetch_all(pg_query($con, "SELECT * FROM fee_categories WHERE is_active = TRUE AND category_type='structured' ORDER BY id")) ?? [];

// Fetch active plans from database
$plansQuery = "SELECT name, division FROM plans WHERE is_active = true ORDER BY name";
$plansResult = pg_query($con, $plansQuery);

// Initialize arrays
$names = [];
$divisions = [];

if ($plansResult) {
    while ($row = pg_fetch_assoc($plansResult)) {
        // Add to names array if not already present
        if (!in_array($row['name'], $names)) {
            $names[] = $row['name'];
        }

        // Add to divisions array if not already present
        if (!in_array($row['division'], $divisions)) {
            $divisions[] = $row['division'];
        }
    }
}
// Get all classes
$classes = pg_fetch_all(pg_query($con, "SELECT DISTINCT class FROM rssimyprofile_student ORDER BY class")) ?? [];

// Get all student types
$studentTypes = pg_fetch_all(pg_query($con, "SELECT DISTINCT student_type FROM fee_structure ORDER BY student_type")) ?? [];

// Get all active locations
$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = TRUE ORDER BY name")) ?? [];

// Get filter parameters as arrays, trimmed of spaces
$filterClass = isset($_GET['filter_class']) && is_array($_GET['filter_class'])
    ? array_map('trim', $_GET['filter_class'])
    : [];

$filterStudentType = isset($_GET['filter_student_type']) && is_array($_GET['filter_student_type'])
    ? array_map('trim', $_GET['filter_student_type'])
    : [];

$filterCategory = isset($_GET['filter_category']) && is_array($_GET['filter_category'])
    ? array_map('intval', $_GET['filter_category'])
    : [];

$filterDivision = isset($_GET['filter_division']) && is_array($_GET['filter_division'])
    ? array_map('trim', $_GET['filter_division'])
    : [];

$filterLocation = isset($_GET['filter_location']) && is_array($_GET['filter_location'])
    ? array_map('intval', $_GET['filter_location'])
    : [];

$filterStatus = isset($_GET['filter_status']) ? trim($_GET['filter_status']) : '';

// Build WHERE clause
$whereClause = "WHERE 1=1";

// Filter by class
if (!empty($filterClass)) {
    $escaped = array_map(function ($val) use ($con) {
        return "'" . pg_escape_string($con, $val) . "'";
    }, $filterClass);
    $whereClause .= " AND fs.class IN (" . implode(",", $escaped) . ")";
}

// Filter by student type
if (!empty($filterStudentType)) {
    $escaped = array_map(function ($val) use ($con) {
        return "'" . pg_escape_string($con, $val) . "'";
    }, $filterStudentType);
    $whereClause .= " AND fs.student_type IN (" . implode(",", $escaped) . ")";
}

// Filter by category ID
if (!empty($filterCategory)) {
    $escaped = array_map('intval', $filterCategory);
    $whereClause .= " AND fs.category_id IN (" . implode(",", $escaped) . ")";
}

// Filter by division (through the plans table)
if (!empty($filterDivision)) {
    $escaped = array_map(function ($val) use ($con) {
        return "'" . pg_escape_string($con, $val) . "'";
    }, $filterDivision);
    $whereClause .= " AND fs.student_type IN (
        SELECT name FROM plans WHERE division IN (" . implode(",", $escaped) . ")
    )";
}

// Filter by location
if (!empty($filterLocation)) {
    $escaped = array_map('intval', $filterLocation);
    $whereClause .= " AND fs.location_id IN (" . implode(",", $escaped) . ")";
}

// Filter by status
if ($filterStatus === 'active') {
    $whereClause .= " AND (fs.effective_until IS NULL OR fs.effective_until >= CURRENT_DATE)";
} elseif ($filterStatus === 'inactive') {
    $whereClause .= " AND fs.effective_until < CURRENT_DATE";
}

if (
    empty($filterClass) && empty($filterStudentType) && empty($filterCategory)
    && empty($filterDivision) && empty($filterStatus) && empty($filterLocation)
) {
    $whereClause = "WHERE false";
}

$feeStructureQuery = "SELECT fs.*, fc.category_name, fc.fee_type, ol.name AS location_name
    FROM fee_structure fs
    JOIN fee_categories fc ON fs.category_id = fc.id
    JOIN plans p ON fs.student_type = p.name
    LEFT JOIN office_locations ol ON fs.location_id = ol.id
    $whereClause
    ORDER BY fs.class, fs.student_type, fc.category_name, ol.name, fs.effective_from DESC";

// Execute the query
$result = pg_query($con, $feeStructureQuery);
$feeStructure = $result ? pg_fetch_all($result) : [];

?>
<?php
// Get the current filter status from GET parameters
$filterStatus_sp = isset($_GET['filter_status_sp']) ? $_GET['filter_status_sp'] : '';

// Prepare the status condition only if a filter is selected
$statusCondition = '';
if (!empty($filterStatus_sp)) {
    if ($filterStatus_sp === 'active') {
        $statusCondition = " (ssf.effective_until IS NULL OR ssf.effective_until >= CURRENT_DATE) ";
    } elseif ($filterStatus_sp === 'inactive') {
        $statusCondition = " (ssf.effective_until IS NOT NULL AND ssf.effective_until < CURRENT_DATE) ";
    }
}

// Query data only if a valid filter is selected
$studentFees = [];
if (!empty($statusCondition)) {
    $studentFeesQuery = "SELECT ssf.*, 
        s.studentname, s.class,
        fc.category_name, fc.fee_type
        FROM student_specific_fees ssf
        JOIN rssimyprofile_student s ON ssf.student_id = s.student_id
        JOIN fee_categories fc ON ssf.category_id = fc.id
        WHERE $statusCondition
        ORDER BY ssf.id DESC";

    $result = pg_query($con, $studentFeesQuery);
    $studentFees = $result ? pg_fetch_all($result) : [];
}
$fsStats = ['std' => 0, 'plans' => 0, 'stu' => 0, 'classes' => 0];
$fsR = @pg_query($con, "SELECT
    (SELECT COUNT(*) FROM fee_structure WHERE effective_until IS NULL OR effective_until >= CURRENT_DATE) AS std,
    (SELECT COUNT(DISTINCT student_type) FROM fee_structure WHERE effective_until IS NULL OR effective_until >= CURRENT_DATE) AS plans,
    (SELECT COUNT(DISTINCT class) FROM fee_structure WHERE effective_until IS NULL OR effective_until >= CURRENT_DATE) AS classes,
    (SELECT COUNT(*) FROM student_specific_fees WHERE effective_until IS NULL OR effective_until >= CURRENT_DATE) AS stu");
if ($fsR && ($fsRow = pg_fetch_assoc($fsR))) $fsStats = array_map('intval', $fsRow);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- In your head section -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        /* fee type capsules – soft colours, like the portal's other pills */
        .fee-type-badge { display: inline-block; font-size: .72rem; font-weight: 600; padding: 2px 9px; border-radius: 20px; background: #f1f3f6; color: #4b5563; }
        .fee-type-badge.one-time { background: #f1ecff; color: #6a4bd1; }
        .fee-type-badge.recurring { background: #e9f5ee; color: #18794e; }
        .fee-type-badge.on-demand { background: #fff4e5; color: #a65b06; }

        .btn-deactivate {
            min-width: 100px;
        }

        .deactivated {
            color: #dc3545;
            font-weight: bold;
        }

        .active-fee {
            background-color: #f8f9fa;
        }

        .inactive-fee {
            background-color: #fff;
            opacity: 0.8;
        }

        .card-header {
            font-weight: 600;
        }

        .form-section {
            margin-bottom: 20px;
            padding: 15px;
            border-radius: 5px;
            background-color: #f8f9fa;
        }

        .form-section h5 {
            margin-bottom: 15px;
            color: #495057;
        }

        .fee-row {
            margin-bottom: 10px;
            padding: 10px;
            border-radius: 5px;
            background-color: #fff;
            border: 1px solid #dee2e6;
        }

        .nav-tabs .nav-link.active {
            font-weight: 600;
            border-bottom: 2px solid #0d6efd;
        }

        .tab-content {
            padding: 20px 0;
        }

        .table th {
            font-weight: 600;
            color: #495057;
        }

        .table td {
            vertical-align: middle;
        }

        .badge { font-weight: 600; }

        .bootstrap-select .dropdown-menu {
            max-height: 300px;
            overflow-y: auto;
        }

        .filter-section {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .filter-btn {
            margin-top: 32px;
        }

        .reset-btn {
            margin-top: 32px;
        }

        /* Add row selection styles */
        .table tbody tr {
            cursor: pointer;
            transition: background-color 0.15s ease-in-out;
        }

        .table tbody tr:hover {
            background-color: #f8f9fa !important;
        }

        .table tbody tr.selected {
            background-color: #e3f2fd !important;
            border-left: 3px solid #0d6efd;
        }

        /* Ensure checkboxes are properly aligned */
        .table .form-check-input {
            cursor: pointer;
            margin: 0;
        }

        /* Disable row selection for inactive fees */
        .table tbody tr.inactive-fee {
            cursor: default;
        }

        /* CSV Import Styles */
        .csv-template-info {
            background-color: #e7f3ff;
            border-left: 4px solid #0d6efd;
        }

        .csv-upload-area {
            border: 2px dashed #dee2e6;
            border-radius: 5px;
            padding: 30px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
        }

        .csv-upload-area:hover {
            border-color: #0d6efd;
            background-color: #f8f9fa;
        }

        .csv-upload-area.dragover {
            border-color: #198754;
            background-color: #e8f5e9;
        }

        .csv-preview-table th {
            background-color: #f8f9fa;
            font-weight: 600;
            white-space: nowrap;
        }

        .import-summary {
            background-color: #f8f9fa;
            border-radius: 5px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .import-success {
            background-color: #d1e7dd;
            border-left: 4px solid #198754;
        }

        .import-error {
            background-color: #f8d7da;
            border-left: 4px solid #dc3545;
        }

        .import-warning {
            background-color: #fff3cd;
            border-left: 4px solid #ffc107;
        }

        /* Template download button */
        .btn-template {
            background-color: #20c997;
            border-color: #20c997;
            color: white;
        }

        .btn-template:hover {
            background-color: #199d76;
            border-color: #199d76;
            color: white;
        }

        /* redesign */
        .rm #feeTab { border-bottom: 1px solid var(--rm-line); gap: 4px; }
        .rm #feeTab .nav-link { border: 0; border-bottom: 2px solid transparent; color: var(--rm-sub); font-weight: 600; padding: 10px 12px; background: none; }
        .rm #feeTab .nav-link.active { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .fs-addbtn { width: 100%; display: flex; align-items: center; gap: 10px; background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; padding: 10px 14px; text-align: left; margin-bottom: 10px; }
        .fs-addbtn .bi-chevron-down { transition: transform .2s; } .fs-addbtn:not(.collapsed) .bi-chevron-down { transform: rotate(180deg); }
        .fs-plus { width: 28px; height: 28px; border-radius: 50%; background: var(--rm-brand); color: #fff; display: inline-flex; align-items: center; justify-content: center; }
        .fs-addbox { border: 1px solid var(--rm-line); border-radius: 12px; padding: 14px; margin-bottom: 16px; background: #fbfcfe; }
        .rm .form-section, .rm .filter-section { background: #f6f8fb; border-radius: 12px; }
        .rm .fee-row { border-color: var(--rm-line); border-radius: 10px; }
        .rm .form-label { font-size: .78rem; font-weight: 600; color: var(--rm-sub); }
        .fs-csv { border: 1px dashed #b9c8ee; border-radius: 12px; overflow: hidden; }
        .fs-csvh { padding: 10px 14px; font-weight: 700; background: var(--rm-brand-soft); color: var(--rm-brand); }
        .rm .table thead th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); background: #fafbfc; }
        .rm .filter-btn, .rm .reset-btn { margin-top: 0; }
        /* filter card */
        .fs-filter { background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 16px 14px; }
        .fs-fhead { display: flex; align-items: baseline; gap: 10px; margin-bottom: 8px; } .fs-fhead b { font-size: .95rem; color: #1f2937; }
        .fs-fgrid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px 12px; align-items: end; }
        .fs-fgrid > div { min-width: 0; }
        .fs-fgrid .fs-fbtn { display: flex; gap: 8px; justify-content: flex-end; grid-column: span 4; }
        @media (max-width: 1199px) { .fs-fgrid { grid-template-columns: repeat(3, minmax(0, 1fr)); } .fs-fgrid .fs-fbtn { grid-column: span 2; } }
        @media (max-width: 767px) { .fs-fgrid { grid-template-columns: 1fr 1fr; } .fs-fgrid .fs-fbtn { grid-column: 1 / -1; } }
        @media (max-width: 480px) { .fs-fgrid { grid-template-columns: 1fr; } }
        .fs-seg { display: inline-flex; background: #f1f4f8; border-radius: 9px; padding: 3px; width: 100%; }
        .fs-seg label { flex: 1; text-align: center; margin: 0; padding: 5px 8px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #4b5563; cursor: pointer; }
        .fs-seg input { display: none; }
        .fs-seg label:has(input:checked) { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        /* multi-select pickers (Select2) in the portal style */
        .rm .select2-container--bootstrap-5 .select2-selection { border-radius: 9px; border-color: var(--rm-line); min-height: 38px; font-size: .9rem; }
        .rm .select2-container--bootstrap-5.select2-container--focus .select2-selection { border-color: #9ab8f0; box-shadow: 0 0 0 3px rgba(53, 103, 214, .10); }
        .rm .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { background: var(--rm-brand-soft); border: 1px solid #cfdcf8; color: #1d4ab0; border-radius: 20px; font-size: .8rem; padding: 1px 8px; }
        .rm .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__choice__remove { filter: hue-rotate(200deg); }
        .rm .select2-container--bootstrap-5 .select2-dropdown { border-color: var(--rm-line); border-radius: 10px; box-shadow: 0 8px 24px rgba(15, 23, 42, .12); }
        .rm .select2-container--bootstrap-5 .select2-results__option--highlighted { background: var(--rm-brand-soft) !important; color: #1d4ab0 !important; }
        .rm .select2-container--bootstrap-5 .select2-results__option--selected { background: #f1f4f8; color: #1f2937; }
        .fs-filter .select2-container--bootstrap-5 .select2-selection--multiple { display: flex; flex-wrap: wrap; align-items: center; padding: 3px 34px 3px 8px; }
        .fs-filter .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered { display: inline-flex !important; flex-wrap: wrap; gap: 3px; margin: 0; padding: 0; }
        .fs-filter .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { margin: 0; }
        .fs-filter .select2-container--bootstrap-5 .select2-selection--multiple .select2-search { flex: 1 1 50px; display: inline-block; }
        .fs-filter .select2-container--bootstrap-5 .select2-selection--multiple .select2-search .select2-search__field { margin: 0; height: 24px; width: 100% !important; }
    </style>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <!-- Include Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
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
            <?= ui_nav('fees', 'fee_structure_management.php') ?>
            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><div class="k">Class fees in use</div><div class="v"><?= $fsStats['std'] ?></div><div class="n">across <?= $fsStats['classes'] ?> classes</div></div>
                <div class="rm-stat"><div class="k">Plans with fees</div><div class="v"><?= $fsStats['plans'] ?></div><div class="n">active today</div></div>
                <div class="rm-stat"><div class="k">Student-specific fees</div><div class="v"><?= $fsStats['stu'] ?></div><div class="n">active today</div></div>
            </div>
            <div class="row">
                <div class="col-12">
                    <div>
                        <div>
                            <div>
                                <div class="ui-card">
                                    <div class="ui-pad pt-2">
                                        <ul class="nav nav-tabs mb-4" id="feeTab" role="tablist">
                                            <li class="nav-item" role="presentation">
                                                <button class="nav-link active" id="multiple-tab" data-bs-toggle="tab" data-bs-target="#multiple" type="button" role="tab"><i class="bi bi-people"></i> Class fees</button>
                                            </li>
                                            <li class="nav-item" role="presentation">
                                                <button class="nav-link" id="student-specific-tab" data-bs-toggle="tab" data-bs-target="#student-specific" type="button" role="tab"><i class="bi bi-person"></i> Student-specific fees</button>
                                            </li>
                                        </ul>

                                        <div class="tab-content" id="feeTabContent">

                                            <!-- Multiple Fees Tab -->
                                            <div class="tab-pane fade show active" id="multiple" role="tabpanel">
                                                <button type="button" class="fs-addbtn<?= isset($_GET['filter_class']) || isset($_GET['filter_status']) ? ' collapsed' : '' ?>" data-bs-toggle="collapse" data-bs-target="#addClassFees"><span class="fs-plus"><i class="bi bi-plus-lg"></i></span><b>Add fees for classes</b><span class="ui-sub ms-auto">one plan and location, many classes at once</span><i class="bi bi-chevron-down"></i></button>
                                                <div class="collapse<?= isset($_GET['filter_class']) || isset($_GET['filter_status']) ? '' : ' show' ?>" id="addClassFees"><div class="fs-addbox">
                                                <form method="post">
                                                    <input type="hidden" name="multiple_fees" value="1">
                                                    <div class="row mb-3">
                                                        <div class="col-md-3">
                                                            <label for="class" class="form-label">Class (Select multiple if needed)</label>
                                                            <select name="class[]" id="class" class="form-select select2" multiple required>
                                                                <?php foreach ($classes as $class): ?>
                                                                    <option value="<?= htmlspecialchars($class['class']) ?>">
                                                                        <?= htmlspecialchars($class['class']) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <label for="student_type" class="form-label">Plan</label>
                                                            <select name="student_type" id="student_type" class="form-select" required>
                                                                <option value="">--Select Plan--</option>
                                                                <?php
                                                                // Reset the result pointer and loop again
                                                                pg_result_seek($plansResult, 0);

                                                                while ($plan = pg_fetch_assoc($plansResult)) {
                                                                    $selected = (isset($array['student_type']) && $array['student_type'] == $plan['name']) ? 'selected' : '';
                                                                    echo '<option value="' . htmlspecialchars($plan['name']) . '" ' . $selected . '>' . htmlspecialchars($plan['name'] . '-' . $plan['division']) . '</option>';
                                                                }
                                                                ?>
                                                            </select>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label for="location_id" class="form-label">Location</label>
                                                            <select name="location_id" id="location_id" class="form-select" required>
                                                                <option value="">--Select Location--</option>
                                                                <?php foreach ($locations as $loc): ?>
                                                                    <option value="<?= (int)$loc['id'] ?>"><?= htmlspecialchars($loc['name']) ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                        <!-- First Effective From (change type to month) -->
                                                        <div class="col-md-3">
                                                            <label for="effective_from_month1" class="form-label">Effective From</label>
                                                            <input type="month" id="effective_from_month1" class="form-control month-first-day" required>
                                                            <input type="hidden" name="effective_from" id="effective_from1" value="<?= date('Y-m-01') ?>">
                                                        </div>
                                                    </div>

                                                    <div class="form-section">
                                                        <h5><i class="fas fa-list me-2"></i>Fee Categories</h5>

                                                        <?php foreach (array_chunk($categories, 3) as $categoryGroup): ?>
                                                            <div class="row">
                                                                <?php foreach ($categoryGroup as $category): ?>
                                                                    <div class="col-md-4 mb-3">
                                                                        <div class="fee-row">
                                                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                                                <span class="fw-medium"><?= $category['category_name'] ?></span>
                                                                                <span class="fee-type-badge <?= strtolower(str_replace(' ', '-', $category['fee_type'])) ?>">
                                                                                    <?= $category['fee_type'] ?>
                                                                                </span>
                                                                            </div>
                                                                            <div class="input-group">
                                                                                <span class="input-group-text">₹</span>
                                                                                <input type="hidden" name="category_id[]" value="<?= $category['id'] ?>">
                                                                                <input type="number" name="amount[]" class="form-control" placeholder="0.00" step="0.01" min="0">
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>

                                                    <div class="gap-2">
                                                        <button type="submit" name="add_fee_structure" class="btn btn-primary">
                                                            <i class="fas fa-save me-1"></i> Save All Fees
                                                        </button>
                                                    </div>
                                                </form>
                                                </div></div>
                                                <!-- Filter Section -->
                                                <?php $fActive = count($filterClass) + count($filterStudentType) + count($filterLocation) + count($filterDivision) + count($filterCategory) + ($filterStatus !== '' && $filterStatus !== null ? 1 : 0); ?>
                                                <form method="get" action="" class="fs-filter mb-4" id="fsFilter">
                                                    <div class="fs-fhead">
                                                        <b><i class="bi bi-funnel me-1"></i> Find fees</b>
                                                        <span class="ui-sub"><?= $fActive ? $fActive . ' filter' . ($fActive === 1 ? '' : 's') . ' on' : 'Choose one or more filters' ?></span>
                                                    </div>
                                                    <div class="fs-fgrid">
                                                        <div><label for="filter_class" class="form-label">Class</label>
                                                            <select name="filter_class[]" id="filter_class" class="form-select fs-multi" multiple data-placeholder="All classes">
                                                                <?php foreach ($classes as $class): ?><option value="<?= htmlspecialchars($class['class']) ?>" <?= in_array((string)$class['class'], array_map('strval', $filterClass), true) ? 'selected' : '' ?>><?= htmlspecialchars($class['class']) ?></option><?php endforeach; ?>
                                                            </select></div>
                                                        <div><label for="filter_student_type" class="form-label">Plan</label>
                                                            <select name="filter_student_type[]" id="filter_student_type" class="form-select fs-multi" multiple data-placeholder="All plans">
                                                                <?php foreach ($names as $name): ?><option value="<?= htmlspecialchars($name) ?>" <?= in_array((string)$name, array_map('strval', $filterStudentType), true) ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option><?php endforeach; ?>
                                                            </select></div>
                                                        <div><label for="filter_location" class="form-label">Location</label>
                                                            <select name="filter_location[]" id="filter_location" class="form-select fs-multi" multiple data-placeholder="All locations">
                                                                <?php foreach ($locations as $loc): ?><option value="<?= (int)$loc['id'] ?>" <?= in_array((int)$loc['id'], array_map('intval', $filterLocation), true) ? 'selected' : '' ?>><?= htmlspecialchars($loc['name']) ?></option><?php endforeach; ?>
                                                            </select></div>
                                                        <div><label for="filter_division" class="form-label">Division</label>
                                                            <select name="filter_division[]" id="filter_division" class="form-select fs-multi" multiple data-placeholder="All divisions">
                                                                <?php foreach ($divisions as $division): ?><option value="<?= htmlspecialchars($division) ?>" <?= in_array((string)$division, array_map('strval', $filterDivision), true) ? 'selected' : '' ?>><?= htmlspecialchars($division) ?></option><?php endforeach; ?>
                                                            </select></div>
                                                        <div><label for="filter_category" class="form-label">Fee type</label>
                                                            <select name="filter_category[]" id="filter_category" class="form-select fs-multi" multiple data-placeholder="All fee types">
                                                                <?php foreach ($categories as $category): ?><option value="<?= $category['id'] ?>" <?= in_array((int)$category['id'], array_map('intval', $filterCategory), true) ? 'selected' : '' ?>><?= htmlspecialchars($category['category_name']) ?></option><?php endforeach; ?>
                                                            </select></div>
                                                        <div><label class="form-label d-block">Status</label>
                                                            <div class="fs-seg" role="radiogroup" aria-label="Status">
                                                                <?php foreach (['' => 'All', 'active' => 'Active', 'inactive' => 'Inactive'] as $v => $l): ?><label><input type="radio" name="filter_status" value="<?= $v ?>" <?= (string)($filterStatus ?? '') === (string)$v ? 'checked' : '' ?>><?= $l ?></label><?php endforeach; ?>
                                                            </div></div>
                                                        <input type="hidden" name="tab" value="<?= isset($_GET['tab']) ? htmlspecialchars($_GET['tab']) : 'multiple' ?>">
                                                        <div class="fs-fbtn">
                                                            <button type="submit" class="btn btn-primary" id="fsGo"><i class="bi bi-search me-1"></i>Show fees</button>
                                                            <?php if ($fActive): ?><a href="fee_structure_management.php" class="btn btn-light">Clear</a><?php endif; ?>
                                                        </div>
                                                    </div>
                                                </form>

                                                <!-- Standard Fee Structure Table -->
                                                <div class="mb-4">
                                                    <h5 class="mb-3"><i class="fas fa-list-alt me-2"></i>Standard Fee Structure</h5>
                                                    <!-- Bulk Actions for Standard Fees -->
                                                    <div class="bulk-actions mb-3" id="standardBulkActions" style="display: none;">
                                                        <div class="d-flex align-items-center gap-2 p-3 bg-light rounded">
                                                            <span class="fw-medium" id="selectedStandardCount">0 fees selected</span>
                                                            <select class="form-select form-select-sm" style="width: auto;" id="standardBulkAction">
                                                                <option value="">Choose action...</option>
                                                                <option value="deactivate">Deactivate Selected</option>
                                                            </select>
                                                            <button class="btn btn-sm btn-danger" id="applyStandardBulkAction">
                                                                <i class="fas fa-play me-1"></i> Apply
                                                            </button>
                                                            <button class="btn btn-sm btn-secondary" id="cancelStandardSelection">
                                                                <i class="fas fa-times me-1"></i> Cancel
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div class="table-responsive">
                                                        <table class="table table-hover ui-t" id="feeTable">
                                                            <thead class="table-light">
                                                                <tr>
                                                                    <th>
                                                                        <input type="checkbox" id="selectAllStandard" class="form-check-input">
                                                                    </th>
                                                                    <th>Class</th>
                                                                    <th>Plan</th>
                                                                    <th>Location</th>
                                                                    <th>Fee Type</th>
                                                                    <th>Amount</th>
                                                                    <th>Effective From</th>
                                                                    <th>Effective Until</th>
                                                                    <th>Status</th>
                                                                    <th>Actions</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php if (empty($feeStructure)): ?>
                                                                    <tr>
                                                                        <td colspan="10" class="text-center">
                                                                            <?php if (
                                                                                empty($filterClass) && empty($filterStudentType) && empty($filterCategory)
                                                                                && empty($filterDivision) && empty($filterStatus) && empty($filterLocation)
                                                                            ): ?>
                                                                                <div class="rm-empty py-4"><i class="bi bi-funnel d-block mb-1" style="font-size:1.6rem"></i>Choose a class, plan, location or fee type above and press <b>Show fees</b>.</div>
                                                                            <?php else: ?>
                                                                                <div class="rm-empty py-4">No fees match these filters.</div>
                                                                            <?php endif; ?>
                                                                        </td>
                                                                    </tr>
                                                                <?php else: ?>
                                                                    <?php foreach ($feeStructure as $fee):
                                                                        $isActive = empty($fee['effective_until']) || $fee['effective_until'] >= date('Y-m-d');
                                                                        $rowClass = $isActive ? 'active-fee' : 'inactive-fee';
                                                                    ?>
                                                                        <tr>
                                                                            <td>
                                                                                <?php if ($isActive): ?>
                                                                                    <input type="checkbox" class="form-check-input fee-checkbox" data-fee-id="<?= $fee['id'] ?>" data-fee-type="standard">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                            <td><?= $fee['class'] ?></td>
                                                                            <td><?= $fee['student_type'] ?></td>
                                                                            <td><?= htmlspecialchars($fee['location_name'] ?? 'All') ?></td>
                                                                            <td><?= htmlspecialchars($fee['category_name']) ?><?php if (!empty($fee['fee_type'])): ?> <span class="fee-type-badge <?= strtolower(str_replace(' ', '-', $fee['fee_type'])) ?>"><?= htmlspecialchars($fee['fee_type']) ?></span><?php endif; ?></td>
                                                                            <td>₹<?= number_format($fee['amount'], 2) ?></td>
                                                                            <td><?= date('d-M-Y', strtotime($fee['effective_from'])) ?></td>
                                                                            <td>
                                                                                <?= !empty($fee['effective_until']) ? date('d-M-Y', strtotime($fee['effective_until'])) : 'N/A' ?>
                                                                            </td>
                                                                            <td>
                                                                                <?php if ($isActive): ?>
                                                                                    <span class="rm-pill ok">Active</span>
                                                                                <?php else: ?>
                                                                                    <span class="rm-pill muted">Inactive</span>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                            <td>
                                                                                <div class="dropdown">
                                                                                    <button class="btn btn-sm btn-link text-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="padding: 0.15rem 0.5rem;" id="dropdownMenuButton<?= $fee['id'] ?>">
                                                                                        <i class="fas fa-ellipsis-v"></i>
                                                                                    </button>
                                                                                    <ul class="dropdown-menu" aria-labelledby="dropdownMenuButton<?= $fee['id'] ?>">
                                                                                        <?php if ($isActive): ?>
                                                                                            <li>
                                                                                                <button class="dropdown-item btn-deactivate" data-fee-id="<?= $fee['id'] ?>">
                                                                                                    <i class="fas fa-ban me-1"></i> Deactivate
                                                                                                </button>
                                                                                            </li>
                                                                                        <?php else: ?>
                                                                                            <li>
                                                                                                <span class="dropdown-item text-muted">No actions available</span>
                                                                                            </li>
                                                                                        <?php endif; ?>
                                                                                    </ul>
                                                                                </div>
                                                                            </td>
                                                                        </tr>
                                                                    <?php endforeach; ?>
                                                                <?php endif; ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Student Specific Fees Tab -->
                                            <div class="tab-pane fade" id="student-specific" role="tabpanel">
                                                <button type="button" class="fs-addbtn" data-bs-toggle="collapse" data-bs-target="#addStudentFees"><span class="fs-plus"><i class="bi bi-plus-lg"></i></span><b>Add fees for students</b><span class="ui-sub ms-auto">pick students, or import a CSV</span><i class="bi bi-chevron-down"></i></button>
                                                <div class="collapse<?= ($_GET['filter_status_sp'] ?? '') !== '' ? '' : ' show' ?>" id="addStudentFees"><div class="fs-addbox">
                                                <form method="post" action="assign_student_fees.php">
                                                    <div class="row mb-3">
                                                        <div class="col-md-6">
                                                            <label class="form-label">Students (select multiple)</label>
                                                            <select name="student_ids[]" id="spf_id" class="form-select" multiple="multiple" required>
                                                                <!-- Options will be loaded via AJAX -->
                                                            </select>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label">Fee Type</label>
                                                            <select name="category_id" class="form-select" required>
                                                                <option value="">Select Type</option>
                                                                <?php foreach ($categories as $cat): ?>
                                                                    <option value="<?= $cat['id'] ?>"><?= $cat['category_name'] ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label">Amount (₹)</label>
                                                            <input type="number" name="amount" class="form-control"
                                                                step="0.01" required>
                                                        </div>
                                                    </div>
                                                    <div class="row mb-3">
                                                        <!-- Second Effective From (change type to month) -->
                                                        <div class="col-md-4">
                                                            <label for="effective_from_month2" class="form-label">Effective From</label>
                                                            <input type="month" id="effective_from_month2" class="form-control month-first-day" required>
                                                            <input type="hidden" name="effective_from" id="effective_from2" value="<?= date('Y-m-01') ?>">
                                                        </div>

                                                        <!-- Effective Until (change type to month) -->
                                                        <div class="col-md-4">
                                                            <label for="effective_until_month" class="form-label">Effective Until (optional)</label>
                                                            <input type="month" id="effective_until_month" class="form-control month-last-day">
                                                            <input type="hidden" name="effective_until" id="effective_until">
                                                        </div>

                                                        <div class="col-md-4">
                                                            <label for="remarks" class="form-label">Remarks</label>
                                                            <textarea
                                                                name="remarks"
                                                                id="remarks"
                                                                class="form-control"
                                                                rows="3"
                                                                placeholder="Enter remarks (if any)"></textarea>
                                                        </div>
                                                        <div class="col-md-4 d-flex align-items-end">
                                                            <button type="submit" name="assign_fee" class="btn btn-primary">
                                                                <i class="fas fa-save me-1"></i> Assign Fee
                                                            </button>
                                                        </div>
                                                    </div>
                                                </form>
                                                <!-- Add this after the Assign Fee form in the Student Specific tab -->
                                                <div class="fs-csv mt-3">
                                                    <div class="fs-csvh">
                                                        <i class="fas fa-file-import me-2"></i> Bulk Import via CSV
                                                    </div>
                                                    <div class="card-body">
                                                        <div class="alert alert-info">
                                                            <!-- <i class="fas fa-info-circle me-2"></i> -->
                                                            <strong>Instructions:</strong>
                                                            1. Download the template CSV file.<br>
                                                            2. Fill in the data (remove sample rows).<br>
                                                            3. Upload the CSV file here.
                                                            <a href="download_csv_template.php" class="btn btn-light btn-sm ms-2">
                                                                <i class="fas fa-download me-1"></i> Download Template
                                                            </a>
                                                        </div>

                                                        <form method="post" action="process_csv_import.php" enctype="multipart/form-data" id="csvImportForm">
                                                            <div class="row mb-3">
                                                                <div class="col-md-6">
                                                                    <label for="csv_file" class="form-label">Select CSV File</label>
                                                                    <input type="file" class="form-control" id="csv_file" name="csv_file" accept=".csv" required>
                                                                    <div class="form-text">Only CSV files are allowed. Max size: 10MB</div>
                                                                </div>
                                                                <div class="col-md-6">
                                                                    <label class="form-label">Action</label>
                                                                    <div class="form-check">
                                                                        <input class="form-check-input" type="radio" name="import_action" id="previewOnly" value="preview" checked>
                                                                        <label class="form-check-label" for="previewOnly">
                                                                            Preview Only (Don't Import)
                                                                        </label>
                                                                    </div>
                                                                    <div class="form-check">
                                                                        <input class="form-check-input" type="radio" name="import_action" id="importData" value="import">
                                                                        <label class="form-check-label" for="importData">
                                                                            Import Data
                                                                        </label>
                                                                    </div>
                                                                </div>
                                                            </div>

                                                            <div class="row">
                                                                <div class="col-md-6">
                                                                    <label for="effective_from_csv" class="form-label">Default Effective From (if not specified in CSV)</label>
                                                                    <input type="date" class="form-control" id="effective_from_csv" name="effective_from_csv"
                                                                        value="<?= date('Y-m-01') ?>" required>
                                                                </div>
                                                                <div class="col-md-6 d-flex align-items-end">
                                                                    <button type="submit" class="btn btn-primary" name="import_csv">
                                                                        <i class="fas fa-upload me-1"></i> Upload & Process CSV
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        </form>

                                                        <!-- Preview Table (will be populated via AJAX) -->
                                                        <div id="csvPreview" class="mt-4" style="display: none;">
                                                            <h5><i class="fas fa-eye me-2"></i>CSV Preview</h5>
                                                            <div class="table-responsive">
                                                                <table class="table table-sm table-bordered" id="previewTable">
                                                                    <thead class="table-light">
                                                                        <tr>
                                                                            <th>Student ID</th>
                                                                            <th>Student Name</th>
                                                                            <th>Class</th>
                                                                            <th>Category</th>
                                                                            <th>Amount</th>
                                                                            <th>Effective From</th>
                                                                            <th>Effective Until</th>
                                                                            <th>Remarks</th>
                                                                            <th>Status</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody id="previewBody">
                                                                        <!-- Preview rows will be inserted here -->
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                            <div class="d-flex justify-content-between align-items-center mt-3">
                                                                <div id="previewSummary"></div>
                                                                <button type="button" class="btn btn-success" id="confirmImport" style="display: none;">
                                                                    <i class="fas fa-check me-1"></i> Confirm Import
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                </div></div>
                                                <!-- Student Specific Fees Table -->
                                                <div>
                                                    <h5 class="mb-3"><i class="fas fa-user-graduate me-2"></i>Student Specific Fees</h5>

                                                    <!-- Bulk Actions for Student Fees -->
                                                    <div class="bulk-actions mb-3" id="studentBulkActions" style="display: none;">
                                                        <div class="d-flex align-items-center gap-2 p-3 bg-light rounded">
                                                            <span class="fw-medium" id="selectedStudentCount">0 fees selected</span>
                                                            <select class="form-select form-select-sm" style="width: auto;" id="studentBulkAction">
                                                                <option value="">Choose action...</option>
                                                                <option value="deactivate">Deactivate Selected</option>
                                                            </select>
                                                            <button class="btn btn-sm btn-danger" id="applyStudentBulkAction">
                                                                <i class="fas fa-play me-1"></i> Apply
                                                            </button>
                                                            <button class="btn btn-sm btn-secondary" id="cancelStudentSelection">
                                                                <i class="fas fa-times me-1"></i> Cancel
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <!-- Filter Form -->
                                                    <form method="get" class="mb-3">
                                                        <!-- Add this to both filter forms (standard and student-specific) -->
                                                        <input type="hidden" name="tab" value="<?= isset($_GET['tab']) ? htmlspecialchars($_GET['tab']) : 'multiple' ?>">
                                                        <div class="row g-2 align-items-center">
                                                            <div class="col-auto">
                                                                <label for="filter_status_sp" class="form-label">Status</label>
                                                                <select name="filter_status_sp" id="filter_status_sp" class="form-select">
                                                                    <option value="">-- Select Status --</option>
                                                                    <option value="active" <?= ($filterStatus_sp === 'active') ? 'selected' : '' ?>>Active</option>
                                                                    <option value="inactive" <?= ($filterStatus_sp === 'inactive') ? 'selected' : '' ?>>Inactive</option>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-3 align-self-end">
                                                                <button type="submit" class="btn btn-primary">Filter</button>
                                                            </div>
                                                        </div>
                                                    </form>
                                                    <div class="table-responsive">
                                                        <table class="table table-hover">
                                                            <thead class="table-light">
                                                                <tr>
                                                                    <th>
                                                                        <input type="checkbox" id="selectAllStudent" class="form-check-input">
                                                                    </th>
                                                                    <th>Student</th>
                                                                    <th>Class</th>
                                                                    <th>Category</th>
                                                                    <th>Type</th>
                                                                    <th>Amount</th>
                                                                    <th>Effective From</th>
                                                                    <th>Effective Until</th>
                                                                    <th>Status</th>
                                                                    <th>Remakrs</th>
                                                                    <th>Actions</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php if (empty($filterStatus_sp)): ?>
                                                                    <tr>
                                                                        <td colspan="9" class="text-center text-muted">
                                                                            Please select a status filter to view the student specific fees.
                                                                        </td>
                                                                    </tr>
                                                                <?php else: ?>
                                                                    <?php if (count($studentFees) > 0): ?>
                                                                        <?php foreach ($studentFees as $fee):
                                                                            $isActive = empty($fee['effective_until']) || $fee['effective_until'] >= date('Y-m-d');
                                                                        ?>
                                                                            <tr>
                                                                                <td>
                                                                                    <?php if ($isActive): ?>
                                                                                        <input type="checkbox" class="form-check-input fee-checkbox" data-fee-id="<?= $fee['id'] ?>" data-fee-type="student">
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                                <td><?= htmlspecialchars($fee['studentname']) ?></td>
                                                                                <td><?= htmlspecialchars($fee['class']) ?></td>
                                                                                <td><?= htmlspecialchars($fee['category_name']) ?></td>
                                                                                <td>
                                                                                    <span class="fee-type-badge <?= strtolower(str_replace(' ', '-', $fee['fee_type'])) ?>">
                                                                                        <?= htmlspecialchars($fee['fee_type']) ?>
                                                                                    </span>
                                                                                </td>
                                                                                <td>₹<?= number_format($fee['amount'], 2) ?></td>
                                                                                <td><?= date('d-M-Y', strtotime($fee['effective_from'])) ?></td>
                                                                                <td>
                                                                                    <?= !empty($fee['effective_until']) ? date('d-M-Y', strtotime($fee['effective_until'])) : 'N/A' ?>
                                                                                </td>
                                                                                <td>
                                                                                    <?php if ($isActive): ?>
                                                                                        <span class="rm-pill ok">Active</span>
                                                                                    <?php else: ?>
                                                                                        <span class="rm-pill muted">Inactive</span>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                                <td>
                                                                                    <?= htmlspecialchars($fee['remarks'] ?? 'No remarks') ?>
                                                                                </td>
                                                                                <td>
                                                                                    <?php if ($isActive): ?>
                                                                                        <button class="btn btn-sm btn-outline-danger btn-deactivate-student"
                                                                                            data-fee-id="<?= $fee['id'] ?>"
                                                                                            data-fee-type="student">
                                                                                            <i class="fas fa-ban me-1"></i> Deactivate
                                                                                        </button>
                                                                                    <?php else: ?>
                                                                                        <span class="text-muted">No actions</span>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                        <?php endforeach; ?>
                                                                    <?php else: ?>
                                                                        <tr>
                                                                            <td colspan="9" class="text-center text-muted">No student specific fees found for the selected filter.</td>
                                                                        </tr>
                                                                    <?php endif; ?>
                                                                <?php endif; ?> <!-- THIS WAS MISSING -->
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div><!-- End Reports -->
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <!-- Deactivation Modal -->
    <div class="modal fade" id="deactivateModal" tabindex="-1" aria-labelledby="deactivateModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title" id="deactivateModalLabel">
                        <i class="fas fa-exclamation-triangle me-2"></i>Deactivate Fee Structure
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="">
                    <input type="hidden" name="deactivate_fee" value="1">
                    <input type="hidden" id="deactivateFeeId" name="fee_id">
                    <input type="hidden" id="deactivateFeeType" name="fee_type" value="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="deactivate_date" class="form-label">Deactivation Date:</label>
                            <input type="date" class="form-control" id="deactivate_date" name="deactivate_date"
                                min="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="alert alert-warning mb-0">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-exclamation-triangle fs-4 me-3"></i>
                                <div>
                                    <h6 class="alert-heading mb-1">Warning</h6>
                                    <p class="mb-0">This will prevent this fee from being automatically applied to students after the selected date.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times me-1"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-check me-1"></i> Confirm Deactivation
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- Bulk Deactivation Modal -->
    <div class="modal fade" id="bulkDeactivateModal" tabindex="-1" aria-labelledby="bulkDeactivateModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title" id="bulkDeactivateModalLabel">
                        <i class="fas fa-exclamation-triangle me-2"></i>Bulk Deactivate Fees
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="" id="bulkDeactivateForm">
                    <input type="hidden" name="bulk_deactivate_fees" value="1">
                    <input type="hidden" id="bulkFeeIds" name="fee_ids">
                    <input type="hidden" id="bulkFeeType" name="fee_type" value="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="bulk_deactivate_date" class="form-label">Deactivation Date:</label>
                            <input type="date" class="form-control" id="bulk_deactivate_date" name="deactivate_date"
                                min="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="alert alert-warning mb-0">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-exclamation-triangle fs-4 me-3"></i>
                                <div>
                                    <h6 class="alert-heading mb-1">Warning</h6>
                                    <p class="mb-0" id="bulkDeactivateMessage">This will deactivate the selected fees.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times me-1"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-check me-1"></i> Confirm Bulk Deactivation
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Required JavaScript Libraries -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>


    <script>
        $(document).ready(function() {
            // $('#location_id, #filter_location').select2({
            //     width: '100%',
            //     placeholder: 'Select Location',
            //     allowClear: true,
            //     theme: 'bootstrap-5'
            // });
            // Initialize Select2
            function initializeSelect2() {
                $('#spf_id').select2({
                    ajax: {
                        url: 'fetch_students.php?isActive=true',
                        dataType: 'json',
                        delay: 250,
                        data: params => ({
                            q: params.term
                        }),
                        processResults: data => ({
                            results: data.results
                        }),
                        cache: true
                    },
                    placeholder: 'Search by name or ID',
                    width: '100%',
                    minimumInputLength: 2,
                    multiple: true,
                    theme: 'bootstrap-5'
                });
            }

            // On tab show
            $('#student-specific-tab').on('shown.bs.tab', function() {
                initializeSelect2();
            });

            // If tab is already active on page load
            if ($('#student-specific-tab').hasClass('active')) {
                initializeSelect2();
            }

            // Handle individual deactivation
            $(document).on('click', '.btn-deactivate, .btn-deactivate-student', function() {
                const feeId = $(this).data('fee-id');
                const isStudentFee = $(this).data('fee-type') === 'student';

                $('#deactivateFeeId').val(feeId);
                $('#deactivateFeeType').val(isStudentFee ? 'student' : 'standard');
                $('#deactivate_date').val(new Date().toISOString().split('T')[0]);

                const deactivateModal = new bootstrap.Modal(document.getElementById('deactivateModal'));
                deactivateModal.show();
            });

            // Row selection functionality
            function setupRowSelection(tableType) {
                const tableContainer = $(`#${tableType.toLowerCase()}BulkActions`).closest('.mb-4').find('.table-responsive');
                const table = tableContainer.find('table');
                const checkboxes = $(`.fee-checkbox[data-fee-type="${tableType.toLowerCase()}"]`);

                console.log(`Setting up row selection for ${tableType}, found ${checkboxes.length} checkboxes`);

                // Remove any existing click handlers to prevent duplicates
                table.find('tbody tr').off('click.rowSelection');

                // Handle row click
                table.find('tbody tr').on('click.rowSelection', function(e) {
                    // Don't trigger if clicking on the checkbox itself or actions dropdown
                    if ($(e.target).is('input[type="checkbox"]') ||
                        $(e.target).closest('.dropdown, .btn-deactivate, .btn-deactivate-student, .dropdown-toggle, .dropdown-menu').length) {
                        return;
                    }

                    const checkbox = $(this).find('.fee-checkbox');
                    const isActive = !$(this).hasClass('inactive-fee');

                    console.log('Row clicked, checkbox found:', checkbox.length, 'isActive:', isActive);

                    // Only allow selection for active fees
                    if (checkbox.length > 0 && isActive) {
                        const isChecked = checkbox.prop('checked');
                        checkbox.prop('checked', !isChecked).trigger('change');
                        console.log('Checkbox toggled to:', !isChecked);
                    }
                });

                // Remove any existing change handlers to prevent duplicates
                checkboxes.off('change.rowSelection');

                // Handle checkbox change to update row styling
                checkboxes.on('change.rowSelection', function() {
                    const row = $(this).closest('tr');
                    if ($(this).is(':checked')) {
                        row.addClass('selected');
                    } else {
                        row.removeClass('selected');
                    }

                    console.log('Checkbox changed, row selected:', $(this).is(':checked'));

                    // Update bulk actions
                    updateBulkActions(tableType);
                });

                // Initialize selected state for existing checkboxes
                checkboxes.each(function() {
                    const row = $(this).closest('tr');
                    if ($(this).is(':checked')) {
                        row.addClass('selected');
                    } else {
                        row.removeClass('selected');
                    }
                });
            }

            // Bulk Selection Functionality
            window.setupBulkActions = setupBulkActions;   // also used by the table's redraw callback (another script block)
            function setupBulkActions(tableType) {
                const selectAll = $(`#selectAll${tableType}`);
                const checkboxes = $(`.fee-checkbox[data-fee-type="${tableType.toLowerCase()}"]`);
                const bulkActions = $(`#${tableType.toLowerCase()}BulkActions`);
                const selectedCount = $(`#selected${tableType}Count`);
                const applyBtn = $(`#apply${tableType}BulkAction`);
                const cancelBtn = $(`#cancel${tableType}Selection`);

                console.log(`Setting up bulk actions for ${tableType}, found ${checkboxes.length} checkboxes`);

                // Select All functionality
                selectAll.off('change.bulkActions').on('change.bulkActions', function() {
                    const isChecked = $(this).is(':checked');
                    checkboxes.prop('checked', isChecked).trigger('change');
                    updateBulkActions(tableType);
                });

                // Individual checkbox change
                checkboxes.off('change.bulkActions').on('change.bulkActions', function() {
                    updateBulkActions(tableType);
                });

                // Cancel selection
                cancelBtn.off('click').on('click', function() {
                    checkboxes.prop('checked', false).trigger('change');
                    selectAll.prop('checked', false);
                    bulkActions.hide();
                });

                // Apply bulk action
                applyBtn.off('click').on('click', function() {
                    const selectedIds = checkboxes.filter(':checked').map(function() {
                        return $(this).data('fee-id');
                    }).get();

                    if (selectedIds.length === 0) {
                        alert('Please select at least one fee to deactivate.');
                        return;
                    }

                    const bulkAction = $(`#${tableType.toLowerCase()}BulkAction`).val();
                    if (bulkAction === 'deactivate') {
                        $('#bulkFeeIds').val(selectedIds.join(','));
                        $('#bulkFeeType').val(tableType.toLowerCase());
                        $('#bulk_deactivate_date').val(new Date().toISOString().split('T')[0]);
                        $('#bulkDeactivateMessage').text(`This will deactivate ${selectedIds.length} selected ${tableType.toLowerCase()} fees.`);

                        const bulkModal = new bootstrap.Modal(document.getElementById('bulkDeactivateModal'));
                        bulkModal.show();
                    }
                });

                // Initialize row selection for this table type
                setupRowSelection(tableType);

                // Initial update
                updateBulkActions(tableType);
            }

            function updateBulkActions(tableType) {
                const checkboxes = $(`.fee-checkbox[data-fee-type="${tableType.toLowerCase()}"]`);
                const selectedCount = checkboxes.filter(':checked').length;
                const bulkActions = $(`#${tableType.toLowerCase()}BulkActions`);
                const countElement = $(`#selected${tableType}Count`);

                if (selectedCount > 0) {
                    countElement.text(`${selectedCount} ${tableType.toLowerCase()} fee(s) selected`);
                    bulkActions.show();
                } else {
                    bulkActions.hide();
                }

                // Update select all checkbox
                const totalActive = checkboxes.length;
                $(`#selectAll${tableType}`).prop('checked', selectedCount === totalActive && totalActive > 0);

                console.log(`Updated bulk actions for ${tableType}: ${selectedCount} selected out of ${totalActive}`);
            }

            // Initialize bulk actions and row selection for both tables with delay to ensure DOM is ready
            setTimeout(() => {
                setupBulkActions('Standard');
                setupBulkActions('Student');
            }, 100);

            // Month input handling
            const currentMonth = new Date().toISOString().slice(0, 7);
            $('.month-first-day').each(function() {
                $(this).val(currentMonth);
                updateDateFromMonthInput(this, true);
            }).on('change', function() {
                updateDateFromMonthInput(this, true);
            });

            $('.month-last-day').each(function() {
                updateDateFromMonthInput(this, false);
            }).on('change', function() {
                updateDateFromMonthInput(this, false);
            });

            function updateDateFromMonthInput(monthInput, isFirstDay) {
                if (!monthInput.value) return;

                const [year, month] = monthInput.value.split('-');
                let dateStr;

                if (isFirstDay) {
                    // First day of selected month (YYYY-MM-01)
                    dateStr = `${year}-${month.padStart(2, '0')}-01`;
                } else {
                    // Last day of selected month - calculate without timezone issues
                    const lastDay = new Date(year, month, 0).getDate();
                    dateStr = `${year}-${month.padStart(2, '0')}-${lastDay.toString().padStart(2, '0')}`;
                }

                const hiddenInput = monthInput.nextElementSibling;
                if (hiddenInput && hiddenInput.tagName === 'INPUT' && hiddenInput.type === 'hidden') {
                    hiddenInput.value = dateStr; // Direct string, no timezone conversion
                    console.log(`Setting ${hiddenInput.id} to: ${dateStr}`); // Debug
                }
            }

            // Tab URL handling
            function getQueryParam(name) {
                const urlParams = new URLSearchParams(window.location.search);
                return urlParams.get(name);
            }

            function activateTabFromQuery() {
                const tabName = getQueryParam('tab');
                if (tabName) {
                    const tabTrigger = document.querySelector(`[data-bs-target="#${tabName}"]`);
                    if (tabTrigger) {
                        const tab = new bootstrap.Tab(tabTrigger);
                        tab.show();

                        // Reinitialize bulk actions when tab is shown
                        setTimeout(() => {
                            if (tabName === 'multiple') {
                                setupBulkActions('Standard');
                            } else if (tabName === 'student-specific') {
                                setupBulkActions('Student');
                            }
                        }, 300);
                    }
                }
            }

            // Update URL with tab parameter when a tab is clicked
            $('#feeTab').on('click', '.nav-link', function(e) {
                const target = $(this).data('bs-target');
                if (target) {
                    const tabName = target.replace('#', '');
                    const urlParams = new URLSearchParams(window.location.search);
                    urlParams.set('tab', tabName);
                    const newUrl = window.location.pathname + '?' + urlParams.toString();
                    history.replaceState(null, null, newUrl);

                    // Reinitialize bulk actions when tab changes
                    setTimeout(() => {
                        if (tabName === 'multiple') {
                            setupBulkActions('Standard');
                        } else if (tabName === 'student-specific') {
                            setupBulkActions('Student');
                        }
                    }, 300);
                }
            });

            // Add tab parameter to filter forms
            $('form[method="get"]').on('submit', function() {
                const activeTab = $('.nav-link.active');
                if (activeTab.length) {
                    const target = activeTab.data('bs-target');
                    if (target) {
                        const tabName = target.replace('#', '');
                        let tabInput = $(this).find('input[name="tab"]');
                        if (tabInput.length === 0) {
                            $(this).append('<input type="hidden" name="tab" value="' + tabName + '">');
                        } else {
                            tabInput.val(tabName);
                        }
                    }
                }
            });

            // Activate correct tab on page load
            activateTabFromQuery();

            // Handle back/forward navigation
            $(window).on('popstate', function() {
                activateTabFromQuery();
            });

            // Prevent alert from auto-closing
            $('.alert').alert('dispose');
        });
    </script>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Set current month as default for all Effective From fields
            const currentMonth = new Date().toISOString().slice(0, 7);

            // Initialize all Effective From fields (month selection, 1st day as value)
            document.querySelectorAll('.month-first-day').forEach(monthInput => {
                monthInput.value = currentMonth;
                updateDateFromMonthInput(monthInput, true);
                monthInput.addEventListener('change', function() {
                    updateDateFromMonthInput(this, true);
                });
            });

            // Initialize Effective Until field (month selection, last day as value)
            const untilInput = document.querySelector('.month-last-day');
            if (untilInput) {
                updateDateFromMonthInput(untilInput, false);
                untilInput.addEventListener('change', function() {
                    updateDateFromMonthInput(this, false);
                });
            }

            function updateDateFromMonthInput(monthInput, isFirstDay) {
                if (!monthInput.value) return;

                const [year, month] = monthInput.value.split('-');
                let dateStr;

                if (isFirstDay) {
                    // First day of selected month (YYYY-MM-01)
                    dateStr = `${year}-${month.padStart(2, '0')}-01`;
                } else {
                    // Last day of selected month - calculate without timezone issues
                    const lastDay = new Date(year, month, 0).getDate();
                    dateStr = `${year}-${month.padStart(2, '0')}-${lastDay.toString().padStart(2, '0')}`;
                }

                const hiddenInput = monthInput.nextElementSibling;
                if (hiddenInput && hiddenInput.tagName === 'INPUT' && hiddenInput.type === 'hidden') {
                    hiddenInput.value = dateStr; // Direct string, no timezone conversion
                    console.log(`Setting ${hiddenInput.id} to: ${dateStr}`); // Debug
                }
            }
        });
    </script>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const feeTab = document.getElementById('feeTab');

            // Function to get query parameter by name
            function getQueryParam(name) {
                const urlParams = new URLSearchParams(window.location.search);
                return urlParams.get(name);
            }

            // Function to set query parameter
            function setQueryParam(name, value) {
                const urlParams = new URLSearchParams(window.location.search);
                urlParams.set(name, value);
                const newUrl = window.location.pathname + '?' + urlParams.toString();
                history.pushState(null, null, newUrl);
            }

            // Function to activate tab based on query parameter
            function activateTabFromQuery() {
                const tabName = getQueryParam('tab');
                if (tabName) {
                    const tabTrigger = document.querySelector(`[data-bs-target="#${tabName}"]`);
                    if (tabTrigger) {
                        const tab = new bootstrap.Tab(tabTrigger);
                        tab.show();
                    }
                }
            }

            // Update query parameter when a tab is clicked
            feeTab.addEventListener('click', function(e) {
                if (e.target.classList.contains('nav-link')) {
                    const target = e.target.getAttribute('data-bs-target');
                    if (target) {
                        const tabName = target.replace('#', '');
                        setQueryParam('tab', tabName);
                    }
                }
            });

            // Activate correct tab on page load
            activateTabFromQuery();

            // Also handle back/forward navigation
            window.addEventListener('popstate', function() {
                activateTabFromQuery();
            });
        });
    </script>

    <script>
        $(document).ready(function() {
            // Check if resultArr is empty
            <?php if (!empty($feeStructure)) : ?>
                // Initialize DataTables only if resultArr is not empty
                $('#feeTable').DataTable({
                    // paging: false,
                    "order": [], // Disable initial sorting
                    "drawCallback": function(settings) {
                        // Re-initialize row selection after DataTables redraws
                        console.log('DataTables redraw completed, reinitializing row selection');
                        setTimeout(() => {
                            setupBulkActions('Standard');
                        }, 100);
                    },
                    "initComplete": function(settings, json) {
                        console.log('DataTables initialization completed');
                        setTimeout(() => {
                            setupBulkActions('Standard');
                        }, 200);
                    }
                    // other options...
                });
            <?php endif; ?>
        });
    </script>

    <!-- Initialize Select2 -->
    <script>
        $(document).ready(function() {
            $('#class').select2({
                width: '100%',
                placeholder: 'Select options',
                allowClear: true,
                theme: 'bootstrap-5'
            });
            // filter pickers: type to search, pick several, chips show what is chosen
            $('.fs-multi').each(function() {
                $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: this.dataset.placeholder, allowClear: true, closeOnSelect: false });
            });
            $('#fsFilter').on('submit', function() { $('#fsGo').prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Loading…'); });
        });
    </script>

    <script>
        // Add this script to your page
        document.addEventListener('DOMContentLoaded', function() {
            // Function to get query parameter by name
            function getQueryParam(name) {
                const urlParams = new URLSearchParams(window.location.search);
                return urlParams.get(name);
            }

            // Function to activate tab based on query parameter
            function activateTabFromQuery() {
                const tabName = getQueryParam('tab');
                if (tabName) {
                    const tabTrigger = document.querySelector(`[data-bs-target="#${tabName}"]`);
                    if (tabTrigger) {
                        const tab = new bootstrap.Tab(tabTrigger);
                        tab.show();
                    }
                }
            }

            // Update URL with tab parameter when a tab is clicked
            const feeTab = document.getElementById('feeTab');
            if (feeTab) {
                feeTab.addEventListener('click', function(e) {
                    if (e.target.classList.contains('nav-link')) {
                        const target = e.target.getAttribute('data-bs-target');
                        if (target) {
                            const tabName = target.replace('#', '');
                            const urlParams = new URLSearchParams(window.location.search);
                            urlParams.set('tab', tabName);
                            const newUrl = window.location.pathname + '?' + urlParams.toString();
                            history.replaceState(null, null, newUrl);
                        }
                    }
                });
            }

            // Activate correct tab on page load
            activateTabFromQuery();

            // Also add tab parameter to filter forms to preserve it when submitting
            const filterForms = document.querySelectorAll('form[method="get"]');
            filterForms.forEach(form => {
                form.addEventListener('submit', function() {
                    const activeTab = document.querySelector('.nav-link.active');
                    if (activeTab) {
                        const target = activeTab.getAttribute('data-bs-target');
                        if (target) {
                            const tabName = target.replace('#', '');

                            // Check if there's already a tab input
                            let tabInput = form.querySelector('input[name="tab"]');
                            if (!tabInput) {
                                tabInput = document.createElement('input');
                                tabInput.type = 'hidden';
                                tabInput.name = 'tab';
                                form.appendChild(tabInput);
                            }
                            tabInput.value = tabName;
                        }
                    }
                });
            });

            // On page load, if there's a tab parameter but no active tab, activate it
            const urlTab = getQueryParam('tab');
            if (urlTab && !document.querySelector('.nav-link.active')) {
                activateTabFromQuery();
            }
        });
    </script>
    <script>
        // CSV Import Functionality
        $(document).ready(function() {
            // CSV Import form submission
            // CSV Import form submission
            $('#csvImportForm').on('submit', function(e) {
                e.preventDefault();

                const form = $(this);
                const formData = new FormData(this);

                // Store formData globally so it can be reused for confirm import
                window.csvFormData = formData;

                // Show loading state
                const submitBtn = form.find('button[type="submit"]');
                const originalText = submitBtn.html();
                submitBtn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-1"></i> Processing...');

                $.ajax({
                    url: 'process_csv_import.php',
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    dataType: 'json',
                    success: function(response) {
                        submitBtn.prop('disabled', false).html(originalText);

                        if (response.success) {
                            displayCSVPreview(response.data, response.summary);

                            if (response.message) {
                                // Show message in a better way
                                const alertDiv = $('<div class="alert alert-info alert-dismissible fade show" role="alert">' +
                                    '<i class="fas fa-info-circle me-2"></i>' + response.message +
                                    '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
                                    '</div>');
                                $('#csvPreview').before(alertDiv);
                            }

                            // Show errors if any
                            if (response.errors && response.errors.length > 0) {
                                const errorDiv = $('<div class="alert alert-danger alert-dismissible fade show" role="alert">' +
                                    '<h5><i class="fas fa-exclamation-triangle me-2"></i>Validation Errors</h5>' +
                                    '<ul class="mb-0">' +
                                    response.errors.slice(0, 5).map(error => '<li>' + error + '</li>').join('') +
                                    '</ul>' +
                                    '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
                                    '</div>');
                                $('#csvPreview').before(errorDiv);
                            }

                            if (form.find('input[name="import_action"]:checked').val() === 'preview') {
                                $('#confirmImport').show().off('click').on('click', function() {
                                    if (confirm(`About to import ${response.summary.valid_rows} records. Continue?`)) {
                                        // Disable the button and show spinner
                                        const confirmBtn = $(this);
                                        const originalText = confirmBtn.html();
                                        confirmBtn.prop('disabled', true)
                                            .html('<i class="fas fa-spinner fa-spin me-1"></i> Inserting...');

                                        // Create new form data for import (reuse the stored one)
                                        const importFormData = window.csvFormData || new FormData(form[0]);
                                        importFormData.set('import_action', 'import');

                                        // Submit for actual import
                                        $.ajax({
                                            url: 'process_csv_import.php',
                                            type: 'POST',
                                            data: importFormData,
                                            processData: false,
                                            contentType: false,
                                            dataType: 'json',
                                            success: function(importResponse) {
                                                if (importResponse.success) {
                                                    // Show success message
                                                    const successDiv = $('<div class="alert alert-success alert-dismissible fade show" role="alert">' +
                                                        '<i class="fas fa-check-circle me-2"></i>' + importResponse.message +
                                                        '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>' +
                                                        '</div>');
                                                    $('#csvPreview').before(successDiv);

                                                    // Update preview with imported results
                                                    displayCSVPreview(importResponse.data, importResponse.summary);

                                                    // Hide the confirm button since import is complete
                                                    confirmBtn.hide();

                                                    // Show message that page will reload
                                                    const reloadMsg = $('<div class="alert alert-info alert-dismissible fade show mt-2" role="alert">' +
                                                        '<i class="fas fa-info-circle me-2"></i>Page will reload in 3 seconds to show updated data.' +
                                                        '</div>');
                                                    $('#csvPreview').before(reloadMsg);

                                                    // Reload page after 3 seconds to show updated data
                                                    setTimeout(() => {
                                                        window.location.reload();
                                                    }, 3000);
                                                } else {
                                                    // Re-enable button and show error
                                                    confirmBtn.prop('disabled', false).html(originalText);
                                                    alert('Error: ' + importResponse.message);
                                                }
                                            },
                                            error: function(xhr, status, error) {
                                                // Re-enable button on error
                                                confirmBtn.prop('disabled', false).html(originalText);
                                                alert('Import failed: ' + error);
                                            }
                                        });
                                    }
                                });
                            } else {
                                // Show success message for direct import
                                setTimeout(() => {
                                    window.location.reload();
                                }, 1500);
                            }
                        } else {
                            alert('Error: ' + response.message);
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('AJAX error:', status, error);
                        submitBtn.prop('disabled', false).html(originalText);
                        alert('An error occurred: ' + error);
                    }
                });
            });

            function displayCSVPreview(data, summary) {
                console.log('Displaying preview:', data, summary); // Debug log

                const previewBody = $('#previewBody');
                previewBody.empty();

                data.forEach(record => {
                    const rowClass = record.is_valid ? '' : 'table-danger';
                    const statusClass = record.status === 'Error' ? 'rm-pill bad' :
                        record.status === 'Imported' ? 'rm-pill ok' :
                        record.status === 'Pending' ? 'rm-pill wait' : 'rm-pill muted';

                    const row = `
                <tr class="${rowClass}">
                    <td>${escapeHtml(record.student_id)}</td>
                    <td>${escapeHtml(record.student_name || 'N/A')}</td>
                    <td>${escapeHtml(record.class || 'N/A')}</td>
                    <td>${escapeHtml(record.category_name)}</td>
                    <td>₹${parseFloat(record.amount || 0).toFixed(2)}</td>
                    <td>${escapeHtml(record.effective_from)}</td>
                    <td>${escapeHtml(record.effective_until || 'N/A')}</td>
                    <td>${escapeHtml(record.remarks || 'N/A')}</td>
                    <td><span class="${statusClass}">${escapeHtml(record.status)}</span></td>
                </tr>
            `;
                    previewBody.append(row);
                });

                // Update summary
                const summaryHtml = `
            <div class="alert alert-light">
                <strong>Summary:</strong><br>
                Total Rows: ${summary.total_rows}<br>
                Valid Rows: <span class="text-success">${summary.valid_rows}</span><br>
                Errors: <span class="text-danger">${summary.error_rows}</span>
            </div>
        `;
                $('#previewSummary').html(summaryHtml);

                // Show preview section
                $('#csvPreview').show();
            }

            function escapeHtml(text) {
                if (text === null || text === undefined) return '';
                const map = {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#039;'
                };
                return text.toString().replace(/[&<>"']/g, function(m) {
                    return map[m];
                });
            }

            // File input validation
            $('#csv_file').on('change', function() {
                const file = this.files[0];
                if (file) {
                    // Check file extension
                    const fileName = file.name.toLowerCase();
                    if (!fileName.endsWith('.csv')) {
                        alert('Please select a CSV file');
                        $(this).val('');
                    }

                    // Check file size
                    const maxSize = 10 * 1024 * 1024; // 10MB
                    if (file.size > maxSize) {
                        alert('File size exceeds 10MB limit');
                        $(this).val('');
                    }
                }
            });
        });
    </script>
</body>

</html>