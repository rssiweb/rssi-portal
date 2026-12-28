<?php
/*
 * Student Application Upload – teachers upload students' application forms (Form 1A, 1B, Retention, Other).
 *   Rows are saved as drafts when a file is chosen; "Submit" gives each one an application number (DB trigger).
 *   After submit the page stamps "Application No." at the top of each file (first page of a PDF / top of a photo)
 *   in the browser and uploads that copy in place of the original (action stamp_file), so the number is on the file.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $response = ['success' => false, 'message' => ''];

    if ($_POST['action'] === 'save_draft_row') {
        // Save draft row when user adds a row or selects document type
        $student_id = $_POST['student_id'];
        $student_name = $_POST['student_name'];
        $document_type = $_POST['document_type'] ?? '';
        $custom_document_name = $_POST['custom_document_name'] ?? '';

        // Get teacher info
        $teacher_id = $associatenumber;

        // Fetch teacher's fullname from rssimyaccount_members using associatenumber
        if (!empty($teacher_id)) {
            $user_query = "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1";
            $user_result = pg_query_params($con, $user_query, array($teacher_id));
            if ($user_result && pg_num_rows($user_result) > 0) {
                $user_row = pg_fetch_assoc($user_result);
                $teacher_name = $user_row['fullname'];
            }
        }

        // Check if row already exists
        $application_id = $_POST['application_id'] ?? null;

        if ($application_id) {
            // Update existing draft
            $query = "UPDATE student_applications SET 
                      document_type = $1, 
                      custom_document_name = $2,
                      student_id = COALESCE(NULLIF($5, ''), student_id),
                      student_name = COALESCE(NULLIF($6, ''), student_name),
                      updated_at = CURRENT_TIMESTAMP
                      WHERE id = $3 AND status = 'draft' AND uploaded_by = $4
                      RETURNING id";

            $result = pg_query_params($con, $query, array($document_type, $custom_document_name, $application_id, $associatenumber, (string)$student_id, (string)$student_name));
        } else {
            // Insert new draft application record
            $query = "INSERT INTO student_applications 
                      (student_id, student_name, document_type, custom_document_name, 
                       status, uploaded_by) 
                      VALUES ($1, $2, $3, $4, 'draft', $5) 
                      RETURNING id";

            $result = pg_query_params($con, $query, array(
                $student_id,
                $student_name,
                $document_type,
                $custom_document_name,
                $teacher_id
            ));
        }

        if ($result && pg_num_rows($result) > 0) {
            $row = pg_fetch_assoc($result);
            $response['success'] = true;
            $response['application_id'] = $row['id'];
            $response['message'] = 'Draft saved successfully';
        } else {
            $response['message'] = 'Failed to save draft';
        }

        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'upload_file') {
        // Upload file to Google Drive and update application
        $application_id = $_POST['application_id'];

        if (isset($_FILES['application_file']) && $_FILES['application_file']['error'] === UPLOAD_ERR_OK) {
            $uploadedFile = $_FILES['application_file'];

            // First check if document type is selected
            $check_query = "SELECT document_type FROM student_applications WHERE id = $1";
            $check_result = pg_query_params($con, $check_query, array($application_id));
            $app_check = pg_fetch_assoc($check_result);

            if (!$app_check['document_type']) {
                $response['message'] = 'Please select document type first';
                echo json_encode($response);
                exit;
            }

            // Get application details for filename
            $query = "SELECT id, student_id, student_name FROM student_applications WHERE id = $1";
            $result = pg_query_params($con, $query, array($application_id));

            if ($result && pg_num_rows($result) > 0) {
                $app_data = pg_fetch_assoc($result);
                $filename = "application_" . $app_data['id'] . "_" . $app_data['student_id'];
                $parent = '1ZbKO3uttwNPAzjlWtvZNeqAhWxWjOXOq'; // Your Google Drive folder ID

                try {
                    $drive_link = uploadeToDrive($uploadedFile, $parent, $filename);

                    // Update application record with file info
                    $update_query = "UPDATE student_applications SET 
                                    file_path = $1, 
                                    original_filename = $2, 
                                    file_size = $3, 
                                    mime_type = $4,
                                    updated_at = CURRENT_TIMESTAMP
                                    WHERE id = $5";

                    $update_result = pg_query_params($con, $update_query, array(
                        $drive_link,
                        $uploadedFile['name'],
                        $uploadedFile['size'],
                        $uploadedFile['type'],
                        $application_id
                    ));

                    if ($update_result) {
                        $response['success'] = true;
                        $response['drive_link'] = $drive_link;
                        $response['message'] = 'File uploaded successfully';
                    } else {
                        $response['message'] = 'Failed to update database';
                    }
                } catch (Exception $e) {
                    $response['message'] = 'Failed to upload to Drive: ' . $e->getMessage();
                }
            } else {
                $response['message'] = 'Application not found';
            }
        } else {
            $response['message'] = 'No file uploaded or upload error';
        }

        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'delete_row') {
        // Delete draft application row
        $application_id = $_POST['application_id'];

        $query = "DELETE FROM student_applications WHERE id = $1 AND status = 'draft' AND uploaded_by = $2";
        $result = pg_query_params($con, $query, array($application_id, $associatenumber));

        if ($result && pg_affected_rows($result) > 0) {
            $response['success'] = true;
            $response['message'] = 'Application row deleted successfully';
        } else {
            $response['message'] = 'Failed to delete row or row already submitted';
        }

        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'submit_all') {
        // Submit all draft applications for the current session
        $application_ids = json_decode($_POST['application_ids'], true);

        if (empty($application_ids)) {
            $response['message'] = 'No applications to submit';
            echo json_encode($response);
            exit;
        }

        // Start transaction
        pg_query($con, "BEGIN");

        try {
            $submitted_count = 0;
            $submitted_numbers = [];
            $submitted_rows = [];

            foreach ($application_ids as $app_id) {
                // Check if file is uploaded
                $check_query = "SELECT file_path, document_type FROM student_applications WHERE id = $1 AND status = 'draft'";
                $check_result = pg_query_params($con, $check_query, array($app_id));
                $app_data = pg_fetch_assoc($check_result);

                if (!$app_data['file_path']) {
                    throw new Exception("Application ID $app_id has no file uploaded");
                }

                if (!$app_data['document_type']) {
                    throw new Exception("Application ID $app_id has no document type selected");
                }

                // Submit the application (trigger will generate application number)
                $update_query = "UPDATE student_applications SET 
                                status = 'submitted', 
                                submitted_at = CURRENT_TIMESTAMP,
                                updated_at = CURRENT_TIMESTAMP
                                WHERE id = $1 AND status = 'draft'
                                RETURNING id, application_number, student_id, student_name, document_type, custom_document_name";

                $update_result = pg_query_params($con, $update_query, array($app_id));

                if ($update_result && pg_num_rows($update_result) > 0) {
                    $updated = pg_fetch_assoc($update_result);
                    $submitted_count++;
                    $submitted_numbers[] = $updated['application_number'];
                    $submitted_rows[] = ['id' => (int)$updated['id'], 'number' => $updated['application_number'], 'student_id' => $updated['student_id'], 'student' => $updated['student_name'],
                        'doc' => $updated['document_type'] === 'Other' && $updated['custom_document_name'] ? $updated['custom_document_name'] : $updated['document_type']];
                }
            }

            pg_query($con, "COMMIT");

            $response['success'] = true;
            $response['message'] = $submitted_count . ' applications submitted successfully';
            $response['application_numbers'] = $submitted_numbers;
            $response['rows'] = $submitted_rows;
        } catch (Exception $e) {
            pg_query($con, "ROLLBACK");
            $response['message'] = 'Failed to submit: ' . $e->getMessage();
        }

        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'fetch_submitted') {

        $search_type = $_POST['search_type'] ?? 'student';
        $student_id = $_POST['student_id'] ?? '';
        $application_number = $_POST['application_number'] ?? '';
        $date_from = $_POST['date_from'] ?? '';
        $date_to = $_POST['date_to'] ?? '';
        $offset = (int)($_POST['offset'] ?? 0);
        $limit = (int)($_POST['limit'] ?? 20);

        $where_conditions = ["sa.status = 'submitted'"];
        $params = [];
        $param_count = 0;

        if ($search_type === 'application' && !empty($application_number)) {

            $param_count++;
            $where_conditions[] = "sa.application_number ILIKE $" . $param_count;
            $params[] = "%{$application_number}%";
        } else {

            if (!empty($student_id)) {
                $param_count++;
                $where_conditions[] = "sa.student_id ILIKE $" . $param_count;
                $params[] = "%{$student_id}%";
            }

            if (!empty($date_from)) {
                $param_count++;
                $where_conditions[] = "DATE(sa.submitted_at) >= $" . $param_count;
                $params[] = $date_from;
            }

            if (!empty($date_to)) {
                $param_count++;
                $where_conditions[] = "DATE(sa.submitted_at) <= $" . $param_count;
                $params[] = $date_to;
            }
        }

        $where_clause = "WHERE " . implode(" AND ", $where_conditions);

        // Count latest records only
        $count_query = "
        SELECT COUNT(*)
        FROM (
            SELECT DISTINCT ON (sa.student_id, sa.document_type)
                   sa.id
            FROM student_applications sa
            $where_clause
            ORDER BY
                sa.student_id,
                sa.document_type,
                sa.submitted_at DESC,
                sa.id DESC
        ) latest_records
    ";

        $count_result = pg_query_params($con, $count_query, $params);
        $total_records = pg_fetch_result($count_result, 0, 0);

        // Pagination
        $params[] = $limit;
        $params[] = $offset;

        $query = "
        SELECT *
        FROM (
            SELECT DISTINCT ON (sa.student_id, sa.document_type)
                   sa.*,
                   rm.fullname AS uploaded_by_name
            FROM student_applications sa
            LEFT JOIN rssimyaccount_members rm
                   ON rm.associatenumber = sa.uploaded_by
            $where_clause
            ORDER BY
                sa.student_id,
                sa.document_type,
                sa.submitted_at DESC,
                sa.id DESC
        ) latest_docs
        ORDER BY latest_docs.submitted_at DESC
        LIMIT $" . ($param_count + 1) . "
        OFFSET $" . ($param_count + 2);

        $result = pg_query_params($con, $query, $params);

        $applications = [];
        if ($result) {
            while ($row = pg_fetch_assoc($result)) {
                $applications[] = $row;
            }
        }

        $response['success'] = true;
        $response['applications'] = $applications;
        $response['total'] = (int)$total_records;
        $response['offset'] = $offset;

        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'stamp_file') {
        // Replace the file of a submitted application with the copy that has the application number printed on it
        $application_id = (int)($_POST['application_id'] ?? 0);
        $r = pg_query_params($con, "SELECT id, student_id, application_number FROM student_applications WHERE id = $1 AND status = 'submitted' AND COALESCE(application_number, '') <> ''", [$application_id]);
        $app = $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
        if (!$app) $response['message'] = 'Application not found or not submitted yet';
        elseif (!isset($_FILES['application_file']) || $_FILES['application_file']['error'] !== UPLOAD_ERR_OK) $response['message'] = 'No file uploaded or upload error';
        else {
            $f = $_FILES['application_file'];
            try {
                $link = uploadeToDrive($f, '1ZbKO3uttwNPAzjlWtvZNeqAhWxWjOXOq', 'application_' . $app['id'] . '_' . $app['student_id'] . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $app['application_number']));
                $ok = pg_query_params($con, "UPDATE student_applications SET file_path = $1, file_size = $2, mime_type = $3, updated_at = CURRENT_TIMESTAMP WHERE id = $4",
                    [$link, $f['size'], $f['type'], $app['id']]);
                $response = $ok ? ['success' => true, 'drive_link' => $link, 'message' => 'Number added to the file'] : ['success' => false, 'message' => 'Failed to update database'];
            } catch (Exception $e) {
                $response['message'] = 'Failed to upload to Drive: ' . $e->getMessage();
            }
        }
        echo json_encode($response);
        exit;
    } elseif ($_POST['action'] === 'reupload_file') {
        // Reupload file for existing submitted application
        $application_id = $_POST['application_id'];
        $reupload_reason = trim((string)($_POST['reupload_reason'] ?? ''));

        if (isset($_FILES['application_file']) && $_FILES['application_file']['error'] === UPLOAD_ERR_OK) {
            $uploadedFile = $_FILES['application_file'];

            // Get application details
            $query = "SELECT id, student_id, student_name, application_number FROM student_applications WHERE id = $1 AND status = 'submitted'";
            $result = pg_query_params($con, $query, array($application_id));

            if ($result && pg_num_rows($result) > 0) {
                $app_data = pg_fetch_assoc($result);
                $filename = "application_" . $app_data['id'] . "_" . $app_data['student_id'] . "_reupload";
                $parent = '1ZbKO3uttwNPAzjlWtvZNeqAhWxWjOXOq'; // Your Google Drive folder ID

                try {
                    // Upload new file to Drive
                    $drive_link = uploadeToDrive($uploadedFile, $parent, $filename);

                    // Update application record with new file info and track reupload
                    $update_query = "UPDATE student_applications SET 
                                    file_path = $1, 
                                    original_filename = $2, 
                                    file_size = $3, 
                                    mime_type = $4,
                                    reuploaded_at = CURRENT_TIMESTAMP,
                                    reupload_reason = $5,
                                    reupload_count = COALESCE(reupload_count, 0) + 1,
                                    updated_at = CURRENT_TIMESTAMP
                                    WHERE id = $6";

                    $update_result = pg_query_params($con, $update_query, array(
                        $drive_link,
                        $uploadedFile['name'],
                        $uploadedFile['size'],
                        $uploadedFile['type'],
                        $reupload_reason,
                        $application_id
                    ));

                    if ($update_result) {
                        $response['success'] = true;
                        $response['drive_link'] = $drive_link;
                        $response['message'] = 'File reuploaded successfully';
                    } else {
                        $response['message'] = 'Failed to update database';
                    }
                } catch (Exception $e) {
                    $response['message'] = 'Failed to upload to Drive: ' . $e->getMessage();
                }
            } else {
                $response['message'] = 'Application not found or not in submitted status';
            }
        } else {
            $response['message'] = 'No file uploaded or upload error';
        }

        echo json_encode($response);
        exit;
    }
}

// Academic year (April to March) for the default date range of the Submitted tab
$ayStart = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$default_date_from = $ayStart . '-04-01';
$default_date_to = ($ayStart + 1) . '-03-31';
$DOC_TYPES = ['Form 1A', 'Form 1B', 'Retention Form', 'Other'];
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .sa-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .sa-tabs { display: flex; gap: 4px; padding: 10px 14px 0; border-bottom: 1px solid var(--rm-line); }
        .sa-tab { padding: 8px 12px; font-weight: 600; font-size: .9rem; color: var(--rm-sub); border: 0; background: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
        .sa-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .sa-sub { font-size: .78rem; color: var(--rm-sub); }
        .sa-help { display: flex; gap: 18px; flex-wrap: wrap; padding: 12px 16px; background: var(--rm-soft, #f6f8fb); border-radius: 12px; font-size: .84rem; margin-bottom: 14px; }
        .sa-help span b { display: inline-flex; width: 20px; height: 20px; border-radius: 50%; background: var(--rm-brand); color: #fff; align-items: center; justify-content: center; font-size: .72rem; margin-right: 6px; }
        .sa-student { border: 1px solid var(--rm-line); border-radius: 14px; padding: 14px; margin-bottom: 14px; background: #fff; }
        .sa-student-h { display: flex; gap: 10px; align-items: center; margin-bottom: 12px; }
        .sa-student-h .no { width: 28px; height: 28px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .sa-row { display: grid; grid-template-columns: 210px minmax(0, 1fr) auto; gap: 10px; align-items: center; border: 1px dashed #cfd8e6; border-radius: 12px; padding: 10px; margin-bottom: 8px; background: #fcfdff; }
        .sa-row.done { border-style: solid; border-color: #b7e2c4; background: #f6fcf8; }
        .sa-row.bad { border-color: #f0b4b4; background: #fff8f8; }
        @media (max-width: 760px) { .sa-row { grid-template-columns: 1fr; } }
        .sa-drop { border: 1px dashed #b9c8ee; border-radius: 10px; padding: 9px 12px; cursor: pointer; display: flex; align-items: center; gap: 10px; color: #3c4b6b; font-size: .86rem; background: #fff; }
        .sa-drop:hover, .sa-drop.over { background: #f3f7ff; border-color: var(--rm-brand); }
        .sa-file { display: flex; align-items: center; gap: 10px; font-size: .86rem; min-width: 0; }
        .sa-file .nm { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sa-bar { position: sticky; bottom: 12px; z-index: 30; display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin-top: 10px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); }
        .sa-num { font-family: ui-monospace, Menlo, Consolas, monospace; font-weight: 700; font-size: 1rem; color: var(--rm-brand); letter-spacing: .02em; }
        table.sa-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.sa-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 12px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.sa-t td { padding: 10px 12px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        .sa-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .sa-filters .form-label { font-size: .74rem; font-weight: 600; margin-bottom: 2px; color: var(--rm-sub); }
        .sa-step { display: flex; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--rm-line); font-size: .88rem; }
        .sa-step:last-child { border-bottom: 0; }
        .spin { display: inline-block; animation: sp 1s linear infinite; }
        @keyframes sp { to { transform: rotate(360deg); } }
        #printArea { display: none; }
        @media print {
            body > *:not(#printArea) { display: none !important; }
            body { background: #fff !important; margin: 0 !important; padding: 0 !important; }
            #printArea { display: block !important; font-family: Arial, sans-serif; color: #111; }
            @page { size: A4; margin: 14mm; }
        }
        #printArea .hd { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #1f3b73; padding-bottom: 8px; margin-bottom: 14px; }
        #printArea table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        #printArea th, #printArea td { border: 1px solid #cfd6e2; padding: 8px 10px; text-align: left; }
        #printArea th { background: #f3f6fb; }
        #printArea td.n { font-size: 16px; font-weight: 700; letter-spacing: 1px; font-family: 'Courier New', monospace; }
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
            <div id="alertBox"></div>
            <div class="sa-card">
                <div class="sa-tabs">
                    <button type="button" class="sa-tab on" data-tab="upload"><i class="bi bi-cloud-upload"></i> Upload</button>
                    <button type="button" class="sa-tab" data-tab="submitted"><i class="bi bi-archive"></i> Submitted</button>
                </div>

                <!-- Upload -->
                <div class="p-3" id="pane-upload">
                    <div class="sa-help">
                        <span><b>1</b>Choose the student</span>
                        <span><b>2</b>Pick the document type and add the file</span>
                        <span><b>3</b>Submit – each file gets an application number, printed at the top of the file</span>
                        <span><b>4</b>Write the same number on the paper form (use <i>Print numbers</i>)</span>
                    </div>
                    <div id="studentsContainer"></div>
                    <button type="button" class="btn btn-light" id="addStudentBtn"><i class="bi bi-person-plus"></i> Add another student</button>
                    <div class="sa-bar" id="submitBar">
                        <span id="readyText">Add files to submit</span>
                        <button type="button" class="btn btn-success btn-sm" id="submitAllBtn"><i class="bi bi-check2-circle"></i> Submit all</button>
                    </div>
                </div>

                <!-- Submitted -->
                <div id="pane-submitted" hidden>
                    <div class="sa-filters">
                        <div style="min-width:260px"><label class="form-label">Student</label><select class="form-select form-select-sm" id="fStudent"><option value=""></option></select></div>
                        <div><label class="form-label">or application number</label><input type="search" class="form-control form-control-sm" id="fNumber" placeholder="e.g. SA2512…"></div>
                        <div><label class="form-label">Submitted from</label><input type="date" class="form-control form-control-sm" id="fFrom" value="<?= $default_date_from ?>"></div>
                        <div><label class="form-label">to</label><input type="date" class="form-control form-control-sm" id="fTo" value="<?= $default_date_to ?>"></div>
                        <button type="button" class="btn btn-primary btn-sm" id="fApply"><i class="bi bi-search"></i> Show</button>
                        <button type="button" class="btn btn-light btn-sm ms-auto" id="printList"><i class="bi bi-printer"></i> Print numbers</button>
                    </div>
                    <div class="table-responsive">
                        <table class="sa-t"><thead><tr><th>Application no.</th><th>Student</th><th>Document</th><th>Uploaded by</th><th>Submitted</th><th></th></tr></thead><tbody id="subRows"></tbody></table>
                    </div>
                    <div class="p-3 text-center" id="subFoot"></div>
                </div>
            </div>
        </section>
    </main>

    <!-- Submit progress / result -->
    <div class="modal fade" id="doneModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="doneTitle">Submitting…</h5></div>
                <div class="modal-body">
                    <div class="sa-sub mb-2" id="doneNote">Please keep this page open. Each file gets its application number printed at the top.</div>
                    <div id="doneList"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" id="donePrint" disabled><i class="bi bi-printer"></i> Print numbers</button><button type="button" class="btn btn-primary" id="doneClose" disabled>Done</button></div>
            </div>
        </div>
    </div>

    <!-- Reupload -->
    <div class="modal fade" id="reuploadModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Upload again</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="alert alert-light py-2 small mb-3"><b id="ruNum"></b> · <span id="ruStudent"></span></div>
                    <input type="hidden" id="ruId">
                    <label class="form-label small fw-semibold" for="ruReason">Why upload again? *</label>
                    <textarea class="form-control mb-3" id="ruReason" rows="2" placeholder="e.g. First file was not clear"></textarea>
                    <label class="form-label small fw-semibold" for="ruFile">New file *</label>
                    <input type="file" class="form-control" id="ruFile" accept=".pdf,.jpg,.jpeg,.png">
                    <div class="sa-sub mt-1">PDF, JPG or PNG, up to 10 MB. The application number is printed at the top of the new file too.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="ruGo"><i class="bi bi-cloud-upload"></i> Upload</button></div>
            </div>
        </div>
    </div>

    <div id="printArea"></div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const DOCS = <?= json_encode($DOC_TYPES) ?>;
            const MAX = 10 * 1024 * 1024;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const size = b => b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
            const post = (data, file) => {
                const fd = new FormData();
                Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
                if (file) fd.append('application_file', file, file.name);
                return fetch('student_application_upload.php', { method: 'POST', body: fd }).then(r => r.json());
            };
            const alertMsg = (m, t = 'success') => {
                const box = document.getElementById('alertBox');
                box.innerHTML = `<div class="alert alert-${t} alert-dismissible fade show">${esc(m)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`;
                if (t !== 'danger') setTimeout(() => box.innerHTML = '', 5000);
            };

            // ---------- Print the application number on the file ----------
            const ascii = s => String(s || '').normalize('NFKD').replace(/[^\x20-\x7E]/g, '').trim();
            async function stamp(file, number, student, doc) {
                const type = (file.type || '').toLowerCase(), name = file.name || 'file';
                if (type === 'application/pdf' || /\.pdf$/i.test(name)) {
                    const { PDFDocument, StandardFonts, rgb, degrees } = PDFLib;
                    const pdf = await PDFDocument.load(await file.arrayBuffer(), { ignoreEncryption: true });
                    const page = pdf.getPage(0), bold = await pdf.embedFont(StandardFonts.HelveticaBold), reg = await pdf.embedFont(StandardFonts.Helvetica);
                    const mb = page.getMediaBox(), rot = (page.getRotation().angle || 0) % 360, band = 34;
                    let x0 = mb.x, top;
                    if (rot === 0) {   // make the first page a little taller and print the number in the new strip, so nothing on the page is covered
                        page.setMediaBox(mb.x, mb.y, mb.width, mb.height + band);
                        try { const cb = page.getCropBox(); page.setCropBox(cb.x, cb.y, cb.width, cb.height + band); } catch (e) {}
                        top = mb.y + mb.height + band;
                    } else top = mb.y + mb.height;   // rotated page: print over the top edge
                    page.drawRectangle({ x: x0, y: top - band, width: mb.width, height: band, color: rgb(0.93, 0.95, 0.99) });
                    page.drawLine({ start: { x: x0, y: top - band }, end: { x: x0 + mb.width, y: top - band }, thickness: 0.8, color: rgb(0.21, 0.4, 0.84) });
                    page.drawText('Application No: ' + ascii(number), { x: x0 + 14, y: top - 22, size: 13, font: bold, color: rgb(0.08, 0.2, 0.5) });
                    const info = ascii([student, doc].filter(Boolean).join(' - '));
                    if (info) { const w = reg.widthOfTextAtSize(info, 9); page.drawText(info, { x: Math.max(x0 + 230, x0 + mb.width - w - 14), y: top - 21, size: 9, font: reg, color: rgb(0.3, 0.33, 0.4) }); }
                    const bytes = await pdf.save();
                    return new File([bytes], name, { type: 'application/pdf' });
                }
                if (/^image\/(jpe?g|png)$/.test(type) || /\.(jpe?g|png)$/i.test(name)) {
                    const url = URL.createObjectURL(file);
                    try {
                        const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = no; i.src = url; });
                        const w = img.naturalWidth, hgt = img.naturalHeight, band = Math.max(56, Math.round(w * 0.06));
                        const c = document.createElement('canvas'); c.width = w; c.height = hgt + band;
                        const g = c.getContext('2d');
                        g.fillStyle = '#eef3fd'; g.fillRect(0, 0, w, band);
                        g.fillStyle = '#3567d6'; g.fillRect(0, band - Math.max(2, band * 0.04), w, Math.max(2, band * 0.04));
                        g.drawImage(img, 0, band);
                        g.fillStyle = '#14337f'; g.font = `bold ${Math.round(band * 0.42)}px Arial, sans-serif`; g.textBaseline = 'middle';
                        g.fillText('Application No: ' + number, Math.round(band * 0.3), band / 2);
                        const info = [student, doc].filter(Boolean).join(' – ');
                        if (info) { g.fillStyle = '#4b5563'; g.font = `${Math.round(band * 0.26)}px Arial, sans-serif`; g.textAlign = 'right'; g.fillText(info, w - Math.round(band * 0.3), band / 2); }
                        const png = /png$/i.test(type) || /\.png$/i.test(name);
                        const blob = await new Promise(ok => c.toBlob(ok, png ? 'image/png' : 'image/jpeg', 0.9));
                        return new File([blob], name, { type: png ? 'image/png' : 'image/jpeg' });
                    } finally { URL.revokeObjectURL(url); }
                }
                return null;   // other file types are kept as they are
            }

            // ---------- Upload tab ----------
            const files = {};   // rowId -> File (kept so it can be stamped after Submit)
            let sCount = 0;
            const cont = document.getElementById('studentsContainer');
            function addStudent() {
                sCount++;
                const id = 's' + Date.now() + sCount;
                cont.insertAdjacentHTML('beforeend', `<div class="sa-student" id="${id}">
                    <div class="sa-student-h"><span class="no">${cont.children.length + 1}</span>
                        <div class="flex-grow-1" style="max-width:460px"><select class="form-select stu" data-sec="${id}"><option value=""></option></select></div>
                        <button type="button" class="btn btn-sm btn-light ms-auto js-rmstu" title="Remove this student"><i class="bi bi-x-lg"></i></button></div>
                    <div class="rows"></div>
                    <button type="button" class="btn btn-sm btn-light js-addrow"><i class="bi bi-plus-lg"></i> Add another file</button></div>`);
                const sec = document.getElementById(id);
                $(sec.querySelector('.stu')).select2({
                    ajax: { url: 'fetch_students.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results }), cache: true },
                    placeholder: 'Search the student by name or ID', allowClear: true, theme: 'bootstrap-5', width: '100%'
                }).on('change', function () {
                    const d = $(this).select2('data')[0];
                    sec.dataset.sid = this.value || ''; sec.dataset.sname = d && this.value ? d.text.split(' - ')[0] : '';
                    sec.querySelectorAll('.sa-row').forEach(r => r.dataset.app && post({ action: 'save_draft_row', application_id: r.dataset.app, student_id: sec.dataset.sid, student_name: sec.dataset.sname, document_type: r.querySelector('.doc').value, custom_document_name: r.querySelector('.cname').value }));
                    sync();
                });
                addRow(sec);
                renumber();
            }
            function addRow(sec) {
                const rid = 'r' + Date.now() + Math.random().toString(36).slice(2, 7);
                sec.querySelector('.rows').insertAdjacentHTML('beforeend', `<div class="sa-row" id="${rid}">
                    <div><select class="form-select form-select-sm doc"><option value="">Document type</option>${DOCS.map(d => `<option>${esc(d)}</option>`).join('')}</select>
                        <input type="text" class="form-control form-control-sm mt-1 cname" placeholder="Name of the document" maxlength="120" hidden></div>
                    <div class="slot"><label class="sa-drop mb-0"><i class="bi bi-cloud-arrow-up fs-5"></i><span><b>Choose file</b> or drop it here<br><span class="sa-sub">PDF, JPG or PNG · up to 10 MB</span></span><input type="file" accept=".pdf,.jpg,.jpeg,.png" hidden></label></div>
                    <button type="button" class="btn btn-sm btn-light js-rmrow" title="Remove this file"><i class="bi bi-trash"></i></button></div>`);
                const row = document.getElementById(rid);
                const doc = row.querySelector('.doc'), cname = row.querySelector('.cname');
                doc.onchange = () => { cname.hidden = doc.value !== 'Other'; cname.required = doc.value === 'Other'; row.classList.remove('bad'); saveMeta(row); sync(); };
                cname.onchange = () => saveMeta(row);
                bindDrop(row);
            }
            const saveMeta = row => { const sec = row.closest('.sa-student'); if (row.dataset.app) post({ action: 'save_draft_row', application_id: row.dataset.app, student_id: sec.dataset.sid, student_name: sec.dataset.sname, document_type: row.querySelector('.doc').value, custom_document_name: row.querySelector('.cname').value }); };
            function bindDrop(row) {
                const lab = row.querySelector('.sa-drop'); if (!lab) return;
                const inp = lab.querySelector('input');
                inp.onchange = () => inp.files[0] && take(row, inp.files[0]);
                lab.addEventListener('dragover', e => { e.preventDefault(); lab.classList.add('over'); });
                lab.addEventListener('dragleave', () => lab.classList.remove('over'));
                lab.addEventListener('drop', e => { e.preventDefault(); lab.classList.remove('over'); e.dataTransfer.files[0] && take(row, e.dataTransfer.files[0]); });
            }
            async function take(row, file) {
                const sec = row.closest('.sa-student'), doc = row.querySelector('.doc'), cname = row.querySelector('.cname');
                if (!sec.dataset.sid) { alertMsg('Please choose the student first.', 'warning'); return reset(row); }
                if (!doc.value) { row.classList.add('bad'); alertMsg('Please choose the document type first.', 'warning'); return reset(row); }
                if (doc.value === 'Other' && !cname.value.trim()) { alertMsg('Please type the name of the document.', 'warning'); cname.focus(); return reset(row); }
                if (!/\.(pdf|jpe?g|png)$/i.test(file.name)) { alertMsg('Only PDF, JPG or PNG files can be uploaded.', 'warning'); return reset(row); }
                if (file.size > MAX) { alertMsg('This file is larger than 10 MB.', 'warning'); return reset(row); }
                const slot = row.querySelector('.slot');
                slot.innerHTML = `<div class="sa-file"><i class="bi bi-arrow-repeat spin"></i> Uploading ${esc(file.name)}…</div>`;
                try {
                    let app = row.dataset.app;
                    if (!app) {
                        const d = await post({ action: 'save_draft_row', student_id: sec.dataset.sid, student_name: sec.dataset.sname, document_type: doc.value, custom_document_name: cname.value });
                        if (!d.success) throw new Error(d.message || 'Could not save');
                        app = row.dataset.app = d.application_id;
                    }
                    const u = await post({ action: 'upload_file', application_id: app }, file);
                    if (!u.success) throw new Error(u.message || 'Upload failed');
                    files[row.id] = file;
                    row.classList.add('done');
                    slot.innerHTML = `<div class="sa-file"><i class="bi bi-check-circle-fill text-success"></i><span class="nm">${esc(file.name)}</span><span class="sa-sub">${size(file.size)}</span><a href="${esc(u.drive_link)}" target="_blank" class="small">View</a><button type="button" class="btn btn-link btn-sm p-0 js-change">Change</button></div>`;
                    slot.querySelector('.js-change').onclick = () => reset(row);
                } catch (e) {
                    alertMsg('Upload failed: ' + e.message, 'danger');
                    reset(row);
                }
                sync();
            }
            function reset(row) {
                row.classList.remove('done'); delete files[row.id];
                row.querySelector('.slot').innerHTML = `<label class="sa-drop mb-0"><i class="bi bi-cloud-arrow-up fs-5"></i><span><b>Choose file</b> or drop it here<br><span class="sa-sub">PDF, JPG or PNG · up to 10 MB</span></span><input type="file" accept=".pdf,.jpg,.jpeg,.png" hidden></label>`;
                bindDrop(row); sync();
            }
            const renumber = () => [...cont.children].forEach((s, i) => s.querySelector('.no').textContent = i + 1);
            function sync() {
                const ready = [...cont.querySelectorAll('.sa-row.done')].length, all = cont.querySelectorAll('.sa-row').length;
                document.getElementById('readyText').textContent = ready ? `${ready} file${ready === 1 ? '' : 's'} ready to submit` + (all > ready ? ` · ${all - ready} without a file` : '') : 'Add files to submit';
                document.getElementById('submitAllBtn').disabled = !ready;
            }
            cont.addEventListener('click', e => {
                const sec = e.target.closest('.sa-student'); if (!sec) return;
                if (e.target.closest('.js-addrow')) addRow(sec);
                else if (e.target.closest('.js-rmrow')) {
                    const row = e.target.closest('.sa-row');
                    if (row.dataset.app && !confirm('Remove this file?')) return;
                    if (row.dataset.app) post({ action: 'delete_row', application_id: row.dataset.app });
                    delete files[row.id]; row.remove();
                    if (!sec.querySelector('.sa-row')) addRow(sec);
                    sync();
                } else if (e.target.closest('.js-rmstu')) {
                    if (sec.querySelector('.sa-row.done') && !confirm('Remove this student and their files?')) return;
                    sec.querySelectorAll('.sa-row').forEach(r => { if (r.dataset.app) post({ action: 'delete_row', application_id: r.dataset.app }); delete files[r.id]; });
                    sec.remove(); if (!cont.children.length) addStudent(); renumber(); sync();
                }
            });
            document.getElementById('addStudentBtn').onclick = addStudent;
            addStudent();

            // ---------- Submit, then print the numbers on the files ----------
            const doneModal = new bootstrap.Modal(document.getElementById('doneModal'));
            let lastDone = [];
            document.getElementById('submitAllBtn').onclick = async () => {
                const rows = [...cont.querySelectorAll('.sa-row')];
                const empty = rows.filter(r => !r.classList.contains('done') && (r.querySelector('.doc').value || r.dataset.app));
                if (empty.length) { empty.forEach(r => r.classList.add('bad')); alertMsg('Some rows have no file. Add the file or remove the row.', 'warning'); return; }
                const ready = rows.filter(r => r.classList.contains('done'));
                if (!ready.length) return;
                if (!confirm(`Submit ${ready.length} file${ready.length === 1 ? '' : 's'}? Each gets an application number.`)) return;
                const byApp = {}; ready.forEach(r => byApp[r.dataset.app] = r);
                document.getElementById('doneTitle').textContent = 'Submitting…';
                document.getElementById('doneList').innerHTML = '<div class="sa-sub"><i class="bi bi-arrow-repeat spin"></i> Getting application numbers…</div>';
                ['donePrint', 'doneClose'].forEach(id => document.getElementById(id).disabled = true);
                doneModal.show();
                const res = await post({ action: 'submit_all', application_ids: JSON.stringify(Object.keys(byApp)) }).catch(() => ({ success: false, message: 'Network error' }));
                if (!res.success) { document.getElementById('doneList').innerHTML = `<div class="alert alert-danger mb-0">${esc(res.message || 'Could not submit')}</div>`; document.getElementById('doneClose').disabled = false; return; }
                lastDone = res.rows || [];
                document.getElementById('doneTitle').textContent = `Submitted ${lastDone.length} file${lastDone.length === 1 ? '' : 's'}`;
                document.getElementById('doneList').innerHTML = lastDone.map(d => `<div class="sa-step" id="st${d.id}"><span><span class="sa-num">${esc(d.number)}</span><br><span class="sa-sub">${esc(d.student)} · ${esc(d.doc)}</span></span><span class="st sa-sub"><i class="bi bi-arrow-repeat spin"></i> Printing the number on the file…</span></div>`).join('');
                for (const d of lastDone) {
                    const st = document.querySelector(`#st${d.id} .st`), row = byApp[d.id], f = row && files[row.id];
                    try {
                        const out = f ? await stamp(f, d.number, d.student, d.doc) : null;
                        if (!out) { st.innerHTML = '<span class="text-muted"><i class="bi bi-dash-circle"></i> Saved (number not printed on this file type)</span>'; continue; }
                        const u = await post({ action: 'stamp_file', application_id: d.id }, out);
                        if (!u.success) throw new Error(u.message);
                        st.innerHTML = `<span class="text-success"><i class="bi bi-check-circle-fill"></i> Number printed on the file</span> · <a href="${esc(u.drive_link)}" target="_blank">View</a>`;
                    } catch (e) {
                        st.innerHTML = `<span class="text-warning"><i class="bi bi-exclamation-triangle"></i> Saved, but the number could not be printed on the file${e && e.message ? ' (' + esc(e.message) + ')' : ''}. Write it on the form.</span>`;
                    }
                }
                document.getElementById('doneNote').textContent = 'Write each number on its paper form. Print the list to keep with the forms.';
                ['donePrint', 'doneClose'].forEach(id => document.getElementById(id).disabled = false);
            };
            document.getElementById('donePrint').onclick = () => printNumbers(lastDone.map(d => ({ number: d.number, student: d.student, sid: d.student_id, doc: d.doc })), 'Submitted just now');
            document.getElementById('doneClose').onclick = () => { doneModal.hide(); cont.innerHTML = ''; Object.keys(files).forEach(k => delete files[k]); addStudent(); sync(); alertMsg('Submitted. You can find them in the Submitted tab.'); loadSubmitted(true); };

            function printNumbers(list, label) {
                if (!list.length) { alertMsg('Nothing to print.', 'warning'); return; }
                document.getElementById('printArea').innerHTML = `<div class="hd"><img src="../img/logo_bg.png" alt="RSSI" style="height:50px"><div style="text-align:right"><div style="font-size:17px;font-weight:700">Student application numbers</div><div style="font-size:11px;color:#555">${esc(label)} · printed ${new Date().toLocaleString('en-GB')}</div></div></div>
                    <table><thead><tr><th style="width:32px">#</th><th>Student</th><th>Document</th><th>Application no.</th><th style="width:110px">Written on form</th></tr></thead><tbody>
                    ${list.map((d, i) => `<tr><td>${i + 1}</td><td>${esc(d.student)}${d.sid ? '<br><span style="color:#666;font-size:11px">' + esc(d.sid) + '</span>' : ''}</td><td>${esc(d.doc)}</td><td class="n">${esc(d.number)}</td><td></td></tr>`).join('')}</tbody></table>`;
                setTimeout(() => window.print(), 50);
            }

            // ---------- Submitted tab ----------
            document.querySelectorAll('.sa-tab').forEach(b => b.onclick = () => {
                document.querySelectorAll('.sa-tab').forEach(x => x.classList.toggle('on', x === b));
                document.getElementById('pane-upload').hidden = b.dataset.tab !== 'upload';
                document.getElementById('pane-submitted').hidden = b.dataset.tab !== 'submitted';
                const u = new URL(location.href); u.searchParams.set('tab', b.dataset.tab); history.replaceState(null, '', u);
            });
            if (new URLSearchParams(location.search).get('tab') === 'submitted') document.querySelector('.sa-tab[data-tab=submitted]').click();
            $('#fStudent').select2({
                ajax: { url: 'fetch_students.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results }), cache: true },
                placeholder: 'All students', allowClear: true, theme: 'bootstrap-5', width: '100%'
            });
            let offset = 0, total = 0, loaded = [];
            const docName = a => a.document_type === 'Other' && a.custom_document_name ? a.custom_document_name : a.document_type;
            function loadSubmitted(fresh) {
                if (fresh) { offset = 0; loaded = []; document.getElementById('subRows').innerHTML = ''; }
                const num = document.getElementById('fNumber').value.trim();
                const foot = document.getElementById('subFoot'); foot.innerHTML = '<span class="sa-sub"><i class="bi bi-arrow-repeat spin"></i> Loading…</span>';
                post({ action: 'fetch_submitted', search_type: num ? 'application' : 'student', application_number: num, student_id: $('#fStudent').val() || '', date_from: document.getElementById('fFrom').value, date_to: document.getElementById('fTo').value, offset, limit: 30 }).then(d => {
                    const list = d.applications || []; total = d.total || 0; offset += list.length; loaded = loaded.concat(list);
                    document.getElementById('subRows').insertAdjacentHTML('beforeend', list.map(a => `<tr>
                        <td><span class="sa-num">${esc(a.application_number)}</span></td>
                        <td><b>${esc(a.student_name)}</b><div class="sa-sub">${esc(a.student_id)}</div></td>
                        <td>${esc(docName(a))}${a.reupload_count > 0 ? `<div class="sa-sub">uploaded again ${a.reupload_count}×${a.reupload_reason ? ' · ' + esc(a.reupload_reason) : ''}</div>` : ''}</td>
                        <td>${esc(a.uploaded_by_name || a.uploaded_by || '')}</td>
                        <td style="white-space:nowrap">${a.submitted_at ? new Date(a.submitted_at.replace(' ', 'T')).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : ''}</td>
                        <td class="text-end" style="white-space:nowrap">${a.file_path ? `<a class="btn btn-sm btn-light" href="${esc(a.file_path)}" target="_blank"><i class="bi bi-eye"></i> View</a>` : ''}
                            <button type="button" class="btn btn-sm btn-light js-ru" data-id="${a.id}" data-num="${esc(a.application_number)}" data-stu="${esc(a.student_name)}" data-doc="${esc(docName(a))}"><i class="bi bi-arrow-repeat"></i> Upload again</button></td></tr>`).join(''));
                    foot.innerHTML = !total ? '<div class="rm-empty py-4"><i class="bi bi-inbox"></i>No submitted applications for these filters.</div>'
                        : `<span class="sa-sub">${offset} of ${total}</span>` + (offset < total ? ' <button type="button" class="btn btn-sm btn-light ms-2" id="more">Show more</button>' : '');
                    document.getElementById('more')?.addEventListener('click', () => loadSubmitted(false));
                }).catch(() => foot.innerHTML = '<span class="text-danger">Could not load the list.</span>');
            }
            document.getElementById('fApply').onclick = () => loadSubmitted(true);
            document.getElementById('fNumber').addEventListener('keydown', e => { if (e.key === 'Enter') loadSubmitted(true); });
            document.getElementById('printList').onclick = () => printNumbers(loaded.map(a => ({ number: a.application_number, student: a.student_name, sid: a.student_id, doc: docName(a) })), `${loaded.length} of ${total} shown`);
            loadSubmitted(true);

            // ---------- Upload again ----------
            const ruModal = new bootstrap.Modal(document.getElementById('reuploadModal'));
            let ru = null;
            document.getElementById('subRows').addEventListener('click', e => {
                const b = e.target.closest('.js-ru'); if (!b) return;
                ru = { ...b.dataset };
                document.getElementById('ruNum').textContent = ru.num; document.getElementById('ruStudent').textContent = ru.stu + ' · ' + ru.doc;
                document.getElementById('ruReason').value = ''; document.getElementById('ruFile').value = '';
                ruModal.show();
            });
            document.getElementById('ruGo').onclick = async () => {
                const reason = document.getElementById('ruReason').value.trim(), f = document.getElementById('ruFile').files[0];
                if (!reason) { alert('Please say why it is uploaded again.'); return; }
                if (!f) { alert('Please choose the new file.'); return; }
                if (!/\.(pdf|jpe?g|png)$/i.test(f.name) || f.size > MAX) { alert('Please choose a PDF, JPG or PNG up to 10 MB.'); return; }
                const b = document.getElementById('ruGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading…';
                let out = f;
                try { out = (await stamp(f, ru.num, ru.stu, ru.doc)) || f; } catch (e) { out = f; }
                const d = await post({ action: 'reupload_file', application_id: ru.id, reupload_reason: reason }, out).catch(() => ({ success: false, message: 'Network error' }));
                b.disabled = false; b.innerHTML = '<i class="bi bi-cloud-upload"></i> Upload';
                if (d.success) { ruModal.hide(); alertMsg('Uploaded again' + (out !== f ? ', with the number printed on it.' : '.')); loadSubmitted(true); }
                else alert('Upload failed: ' + (d.message || ''));
            };
        })();
    </script>
</body>

</html>
