<?php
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

// Handle AJAX request for record fetching
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['formType']) && $_POST['formType'] === 'ajax_fetch') {
    $offset = $_POST['offset'] ?? 0;
    $limit = $_POST['limit'] ?? 20;

    // Filter parameters
    $status_filter = $_POST['status_filter'] ?? 'active';
    $education_filter = $_POST['education_filter'] ?? '';
    $search_term = $_POST['search_term'] ?? '';
    $search_mode = filter_var($_POST['search_mode'] ?? false, FILTER_VALIDATE_BOOLEAN);

    // Build WHERE clause based on search mode
    $where_conditions = [];
    $params = [];
    $param_count = 0;

    if ($search_mode) {
        // Search mode - only use search term
        if (!empty($search_term)) {
            $param_count++;
            $where_conditions[] = "(js.name ILIKE $" . $param_count . " OR js.contact ILIKE $" . $param_count . " OR js.skills ILIKE $" . $param_count . " OR js.preferences ILIKE $" . $param_count . " OR js.email ILIKE $" . $param_count . ")";
            $params[] = "%$search_term%";
        }
    } else {
        // Filter mode - use status and education filters
        if ($status_filter === 'active') {
            $where_conditions[] = "js.status = 'Active'";
        } elseif ($status_filter === 'inactive') {
            $where_conditions[] = "js.status = 'Inactive'";
        }

        $education_mode = $_POST['education_mode'] ?? 'exact';
        $education_end  = $_POST['education_end'] ?? '';

        if (!empty($education_filter)) {
            if ($education_mode === 'above') {
                // "X and above" - rank of candidate >= rank of selected education
                $param_count++;
                $where_conditions[] = "js.education IN (
                    SELECT id FROM education_levels
                    WHERE rank >= (SELECT rank FROM education_levels WHERE id = $" . $param_count . ")
                )";
                $params[] = $education_filter;
            } elseif ($education_mode === 'range' && !empty($education_end)) {
                // "Between X and Y" - rank of candidate between ranks of X and Y
                $param_count++;
                $where_conditions[] = "js.education IN (
                    SELECT id FROM education_levels
                    WHERE rank BETWEEN
                        (SELECT rank FROM education_levels WHERE id = $" . $param_count . ")
                        AND
                        (SELECT rank FROM education_levels WHERE id = $" . ($param_count + 1) . ")
                )";
                $params[] = $education_filter;
                $params[] = $education_end;
                $param_count++;
            } else {
                // exact match (original behavior)
                $param_count++;
                $where_conditions[] = "js.education = $" . $param_count;
                $params[] = $education_filter;
            }
        }

        // Search term (unchanged)
        if (!empty($search_term)) {
            $param_count++;
            $where_conditions[] = "(js.name ILIKE $" . $param_count . " OR js.contact ILIKE $" . $param_count . " OR js.skills ILIKE $" . $param_count . " OR js.preferences ILIKE $" . $param_count . " OR js.email ILIKE $" . $param_count . ")";
            $params[] = "%$search_term%";
        }
    }

    $where_clause = $where_conditions ? "WHERE " . implode(" AND ", $where_conditions) : "";

    // Get total count for filtered results
    $count_query = "SELECT COUNT(*) FROM job_seeker_data js 
                    LEFT JOIN survey_data s ON js.family_id = s.family_id 
                    $where_clause";
    $count_result = pg_query_params($con, $count_query, $params);
    $total_filtered_records = pg_fetch_result($count_result, 0, 0);

    // Get job seekers data with pagination
    $params[] = $limit;
    $params[] = $offset;

    $query = "SELECT js.*, el.name as education_name, s.parent_name, s.address, s.surveyor_id 
              FROM job_seeker_data js 
              LEFT JOIN education_levels el ON js.education = el.id
              LEFT JOIN survey_data s ON js.family_id = s.family_id 
              $where_clause 
              ORDER BY js.created_at DESC 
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
            "message" => "Error fetching data: " . pg_last_error($con),
        ]);
    }
    exit;
}

// Handle AJAX: generate a password reset link for a candidate (admin action)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['formType']) && $_POST['formType'] === 'generate_reset_link') {
    $id = (int)($_POST['id'] ?? 0);

    $r = pg_query_params($con, "SELECT id, name, contact FROM job_seeker_data WHERE id = $1 LIMIT 1", [$id]);
    $seeker = $r ? pg_fetch_assoc($r) : null;

    if (!$seeker) {
        echo json_encode(["success" => false, "message" => "Candidate not found."]);
        exit;
    }

    $validMinutes = 60;   // link validity
    $raw  = bin2hex(random_bytes(32));
    $hash = password_hash($raw, PASSWORD_DEFAULT);
    $exp  = date('Y-m-d H:i:s', time() + $validMinutes * 60);

    // Invalidate any older unused links so only the newest one works
    pg_query_params($con, "UPDATE candidate_reset_tokens SET used_at = NOW() WHERE seeker_id = $1 AND used_at IS NULL", [$id]);

    $ins = pg_query_params(
        $con,
        "INSERT INTO candidate_reset_tokens (seeker_id, token_hash, expires_at, created_by) VALUES ($1, $2, $3, $4)",
        [$id, $hash, $exp, $associatenumber]
    );

    if (!$ins) {
        echo json_encode(["success" => false, "message" => "Could not create reset link."]);
        exit;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $link = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/job-api/candidate_reset_password.php?token=' . $raw;

    echo json_encode([
        "success"       => true,
        "link"          => $link,
        "name"          => $seeker['name'],
        "contact"       => $seeker['contact'],
        "validMinutes"  => $validMinutes
    ]);
    exit;
}

// Handle actions
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'update_status':
                $id = $_POST['id'];
                $status = $_POST['status'];
                $query = "UPDATE job_seeker_data SET status = $1, updated_at = CURRENT_TIMESTAMP WHERE id = $2";
                $result = pg_query_params($con, $query, array($status, $id));
                if ($result) {
                    $_SESSION['success_message'] = "Status updated successfully!";
                } else {
                    $_SESSION['error_message'] = "Failed to update status!";
                }
                break;

            case 'add_remark':
                $id = $_POST['id'];
                $remark = pg_escape_string($con, $_POST['remark']);
                $timestamp = date('Y-m-d H:i:s');
                $formatted_remark = "[$timestamp] " . $remark . "\n";

                $query = "UPDATE job_seeker_data 
                        SET remarks = COALESCE(remarks, '') || $1::text,
                            updated_at = CURRENT_TIMESTAMP 
                        WHERE id = $2";
                $result = pg_query_params($con, $query, array($formatted_remark, $id));
                if ($result) {
                    $_SESSION['success_message'] = "Remark added successfully!";
                } else {
                    $_SESSION['error_message'] = "Failed to add remark!";
                }
                break;

            case 'update_job_seeker':
                $id = $_POST['id'];
                $name = pg_escape_string($con, $_POST['name']);
                $dob = $_POST['dob'];
                $email = pg_escape_string($con, $_POST['email'] ?? '');
                $contact = pg_escape_string($con, $_POST['contact']);
                $education = $_POST['education'];
                $skills = pg_escape_string($con, $_POST['skills']);
                $preferences = pg_escape_string($con, $_POST['preferences']);
                $address = pg_escape_string($con, $_POST['address'] ?? '');

                $query = "UPDATE job_seeker_data SET 
                         name = $1, 
                         dob = $2,
                         email = $3, 
                         contact = $4, 
                         education = $5, 
                         skills = $6, 
                         preferences = $7,
                         address1 = $8, 
                         updated_at = CURRENT_TIMESTAMP 
                         WHERE id = $9";

                $result = pg_query_params($con, $query, array(
                    $name,
                    $dob,
                    $email,
                    $contact,
                    $education,
                    $skills,
                    $preferences,
                    $address,
                    $id
                ));

                if ($result) {
                    $_SESSION['success_message'] = "Job seeker details updated successfully!";
                } else {
                    $_SESSION['error_message'] = "Failed to update job seeker details!";
                }
                break;

            case 'add_job_seeker':
                $name = pg_escape_string($con, $_POST['name']);
                $dob = $_POST['dob'];
                $email = pg_escape_string($con, $_POST['email'] ?? '');
                $contact = pg_escape_string($con, $_POST['contact']);
                $education = $_POST['education'];
                $skills = pg_escape_string($con, $_POST['skills']);
                $preferences = pg_escape_string($con, $_POST['preferences']);
                $address = pg_escape_string($con, $_POST['address'] ?? '');

                $query = "INSERT INTO job_seeker_data (
                    name, dob, email, contact, education, skills, preferences, 
                    address1, created_by, status, created_at
                ) VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, 'Active', CURRENT_TIMESTAMP)";

                $result = pg_query_params($con, $query, array(
                    $name,
                    $dob,
                    $email,
                    $contact,
                    $education,
                    $skills,
                    $preferences,
                    $address,
                    $associatenumber
                ));

                if ($result) {
                    $_SESSION['success_message'] = "Job seeker added successfully!";
                } else {
                    $_SESSION['error_message'] = "Failed to add job seeker!";
                }
                break;
        }
    }
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// Get total records count for initial load (without filters)
$count_query = "SELECT COUNT(*) FROM job_seeker_data WHERE status = 'Active'";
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
    <link href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css" rel="stylesheet">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <style>
        .remarks-content {
            max-height: 300px;
            overflow-y: auto;
            white-space: pre-wrap;
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            border: 1px solid #dee2e6;
        }

        .job-seeker-details {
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

        .has-remarks .dropdown-toggle {
            color: #0d6efd;
            font-weight: bold;
        }

        #recordsInfo {
            font-weight: 600;
            color: #495057;
        }

        .invalid-feedback {
            display: none;
            color: #dc3545;
            font-size: 0.875em;
        }

        .is-invalid {
            border-color: #dc3545 !important;
        }

        .is-valid {
            border-color: #198754 !important;
        }

        .text-danger {
            color: #dc3545 !important;
        }

        .text-warning {
            color: #ffc107 !important;
        }

        .text-success {
            color: #198754 !important;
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

        <section class="section">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body mt-3">
                            <!-- Success/Error Messages -->
                            <?php if (isset($_SESSION['success_message'])): ?>
                                <div class="alert alert-success alert-dismissible fade show" role="alert">
                                    <?php echo $_SESSION['success_message']; ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                                <?php unset($_SESSION['success_message']); ?>
                            <?php endif; ?>

                            <?php if (isset($_SESSION['error_message'])): ?>
                                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                    <?php echo $_SESSION['error_message']; ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                                <?php unset($_SESSION['error_message']); ?>
                            <?php endif; ?>

                            <!-- Progress loader -->
                            <div id="pageOverlay" style="display:none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.5); z-index: 9999;">
                                <div id="progressLoader" style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);">
                                    <p>Loading, please wait...</p>
                                    <div class="loader"></div>
                                </div>
                            </div>

                            <!-- Filters -->
                            <div class="row mb-3">
                                <div class="col-md-12">
                                    <form id="filterForm" class="mb-3 d-inline-block" onsubmit="handleFormSubmit(event)">
                                        <div class="d-inline-block">
                                            <label for="status" class="form-label d-block">Status</label>
                                            <select class="form-select d-inline-block" id="status" name="status">
                                                <option value="all">All</option>
                                                <option value="active" selected>Active</option>
                                                <option value="inactive">Inactive</option>
                                            </select>
                                        </div>
                                        <div class="d-inline-block">
                                            <label for="education" class="form-label d-block">Education</label>
                                            <select class="form-select d-inline-block" id="education" name="education">
                                                <option value="">All Education</option>
                                            </select>
                                        </div>
                                        <div class="d-inline-block">
                                            <label for="educationMode" class="form-label d-block">Education Match</label>
                                            <select class="form-select d-inline-block" id="educationMode" name="education_mode">
                                                <option value="exact">Exact</option>
                                                <option value="above">This and above</option>
                                                <option value="range">Between (use range below)</option>
                                            </select>
                                        </div>
                                        <div id="rangeEndWrapper" style="display:none;">
                                            <label for="educationEnd" class="form-label d-block">And Up To</label>
                                            <select class="form-select d-inline-block" id="educationEnd" name="education_end">
                                                <option value="">Select</option>
                                            </select>
                                        </div>
                                        <div class="d-inline-block">
                                            <label for="search" class="form-label d-block">Search</label>
                                            <input type="text" class="form-control d-inline-block" style="width:300px;" id="search" name="search" placeholder="Search by name, contact, skills, email...">
                                        </div>
                                        <div class="d-inline-block mt-3 mt-md-0 ms-md-3 ms-0 align-bottom">
                                            <button type="button" id="applyFilters" class="btn btn-primary d-inline-block">Apply Filters</button>
                                        </div>
                                        <div class="row mt-3 mb-3">
                                            <div class="col-md-12">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" id="toggleSearchMode">
                                                    <label class="form-check-label" for="toggleSearchMode">Enable Search Mode</label>
                                                </div>
                                            </div>
                                        </div>
                                    </form>
                                    <div class="col-md-12 mb-2">
                                        <button type="button" class="btn btn-outline-info btn-sm" data-bs-toggle="modal" data-bs-target="#filterGuideModal">
                                            <i class="bi bi-question-circle"></i> How do filters work?
                                        </button>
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
                                    <button class="btn btn-primary me-2" data-bs-toggle="modal" data-bs-target="#newApplicationModal">
                                        <i class="bi bi-person-plus"></i> New Application
                                    </button>
                                    <button class="btn btn-success" onclick="exportToExcel()" id="exportBtn">
                                        <i class="bi bi-file-earmark-excel"></i> <span class="export-text">Export to Excel</span>
                                        <span class="export-loading" style="display: none;">
                                            <span class="spinner-border spinner-border-sm" role="status"></span>
                                            Exporting...
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <!-- Job Seekers Table -->
                            <div class="table-responsive">
                                <table id="jobSeekersTable" class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Id</th>
                                            <th>Name</th>
                                            <th>Age</th>
                                            <th>Email</th>
                                            <th>Contact</th>
                                            <th>Education</th>
                                            <th>Skills</th>
                                            <th>Preferences</th>
                                            <th>Address</th>
                                            <th>Surveyor ID</th>
                                            <th>Status</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="data-tbody"></tbody>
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

    <!-- Add Remark Modal -->
    <div class="modal fade" id="addRemarkModal" tabindex="-1" aria-labelledby="addRemarkModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addRemarkModalLabel">Add Remark</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="addRemarkForm" onsubmit="handleAddRemarkSubmit(event)">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add_remark">
                        <input type="hidden" name="id" id="addRemarkJobSeekerId">
                        <div class="mb-3">
                            <label for="remark" class="form-label">Remark</label>
                            <textarea class="form-control" id="remark" name="remark" rows="4" required placeholder="Enter your remark here..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary" id="addRemarkSubmitBtn">
                            <span class="submit-text">Save Remark</span>
                            <span class="loading-spinner" style="display: none;">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                                Saving...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Remarks Modal -->
    <div class="modal fade" id="viewRemarksModal" tabindex="-1" aria-labelledby="viewRemarksModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewRemarksModalLabel">Job Seeker Details & Remarks</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="job-seeker-details">
                        <h6 class="mb-3">Job Seeker Information</h6>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="detail-row">
                                    <span class="detail-label">Name:</span>
                                    <span class="detail-value" id="viewName"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Date of Birth:</span>
                                    <span class="detail-value" id="viewDob"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Age:</span>
                                    <span class="detail-value" id="viewAge"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Email:</span>
                                    <span class="detail-value" id="viewEmail"></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="detail-row">
                                    <span class="detail-label">Contact:</span>
                                    <span class="detail-value" id="viewContact"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Education:</span>
                                    <span class="detail-value" id="viewEducation"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Skills:</span>
                                    <span class="detail-value" id="viewSkills"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Status:</span>
                                    <span class="detail-value" id="viewStatus"></span>
                                </div>
                            </div>
                        </div>
                        <div class="row mt-2">
                            <div class="col-md-12">
                                <div class="detail-row">
                                    <span class="detail-label">Preferences:</span>
                                    <span class="detail-value" id="viewPreferences"></span>
                                </div>
                                <div class="detail-row">
                                    <span class="detail-label">Address:</span>
                                    <span class="detail-value" id="viewAddress"></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4">
                        <h6 class="mb-3">Remarks History</h6>
                        <div class="remarks-content" id="viewRemarksContent"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" onclick="addNewRemark()">
                        <i class="bi bi-plus-circle"></i> Add New Remark
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Modal -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editModalLabel">Edit Job Seeker Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="editForm" onsubmit="handleEditSubmit(event)">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="update_job_seeker">
                        <input type="hidden" name="id" id="editJobSeekerId">

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="editName" class="form-label">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="editName" name="name" required>
                            </div>

                            <div class="col-md-3 mb-3">
                                <label for="editDob" class="form-label">Date of Birth <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="editDob" name="dob" required onchange="calculateEditAge()">
                                <small class="form-text text-muted">Age: <span id="editCalculatedAge">--</span> years</small>
                                <div class="invalid-feedback" id="editDobError"></div>
                            </div>

                            <div class="col-md-3 mb-3">
                                <label for="editEmail" class="form-label">Email</label>
                                <input type="email" class="form-control" id="editEmail" name="email">
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="editContact" class="form-label">Contact <span class="text-danger">*</span></label>
                                <input type="tel" class="form-control" id="editContact" name="contact" pattern="[0-9]{10}" required>
                                <div class="invalid-feedback">Please enter a valid 10-digit contact number</div>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="editEducation" class="form-label">Education <span class="text-danger">*</span></label>
                                <select class="form-select" id="editEducation" name="education" required>
                                    <option value="" selected disabled>Select qualification</option>
                                </select>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="editSkills" class="form-label">Skills/Experience</label>
                                <input type="text" class="form-control" id="editSkills" name="skills" placeholder="e.g., Computer skills, driving, etc.">
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="editPreferences" class="form-label">Job Preferences</label>
                                <input type="text" class="form-control" id="editPreferences" name="preferences" placeholder="e.g., Full-time, part-time, specific industry">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="editAddress" class="form-label">Address</label>
                            <textarea class="form-control" id="editAddress" name="address" rows="3" placeholder="Enter full address"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary" id="editSubmitBtn">
                            <span class="submit-text">Save Changes</span>
                            <span class="loading-spinner" style="display: none;">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                                Saving...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- New Application Modal -->
    <div class="modal fade" id="newApplicationModal" tabindex="-1" aria-labelledby="newApplicationModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="newApplicationModalLabel">Add New Job Seeker</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="newApplicationForm" onsubmit="handleNewApplicationSubmit(event)">
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add_job_seeker">

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="newName" class="form-label">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="newName" name="name" required>
                            </div>

                            <div class="col-md-3 mb-3">
                                <label for="newDob" class="form-label">Date of Birth <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="newDob" name="dob" required onchange="calculateNewAge()">
                                <small class="form-text text-muted">Age: <span id="newCalculatedAge">--</span> years</small>
                                <div class="invalid-feedback" id="newDobError"></div>
                            </div>

                            <div class="col-md-3 mb-3">
                                <label for="newEmail" class="form-label">Email</label>
                                <input type="email" class="form-control" id="newEmail" name="email">
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="newContact" class="form-label">Contact <span class="text-danger">*</span></label>
                                <input type="tel" class="form-control" id="newContact" name="contact" pattern="[0-9]{10}" required>
                                <div class="invalid-feedback">Please enter a valid 10-digit contact number</div>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="newEducation" class="form-label">Education <span class="text-danger">*</span></label>
                                <select class="form-select" id="newEducation" name="education" required>
                                    <option value="" selected disabled>Select qualification</option>
                                </select>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="newSkills" class="form-label">Skills/Experience</label>
                                <input type="text" class="form-control" id="newSkills" name="skills" placeholder="e.g., Computer skills, driving, etc.">
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="newPreferences" class="form-label">Job Preferences</label>
                                <input type="text" class="form-control" id="newPreferences" name="preferences" placeholder="e.g., Full-time, part-time, specific industry">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="newAddress" class="form-label">Address</label>
                            <textarea class="form-control" id="newAddress" name="address" rows="3" placeholder="Enter full address"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary" id="newApplicationSubmitBtn">
                            <span class="submit-text">Add Job Seeker</span>
                            <span class="loading-spinner" style="display: none;">
                                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                                Adding...
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ===== Filter User Guide Modal ===== -->
    <div class="modal fade" id="filterGuideModal" tabindex="-1" aria-labelledby="filterGuideModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title" id="filterGuideModalLabel">
                        <i class="bi bi-funnel"></i> How to Use the Job Seeker Filters
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-light border">
                        <strong>Quick idea:</strong> Filters narrow down the list of job seekers.
                        Use <em>Status</em> to pick active/inactive, <em>Education</em> to match a
                        qualification level, and <em>Search</em> to find someone by name, phone,
                        skills, or email.
                    </div>

                    <div class="accordion" id="filterGuideAccordion">
                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#guideStatus">
                                    <i class="bi bi-toggle-on me-2"></i> Status Filter
                                </button>
                            </h2>
                            <div id="guideStatus" class="accordion-collapse collapse show" data-bs-parent="#filterGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0">
                                        <li><strong>Active</strong> &ndash; job seekers currently available (default).</li>
                                        <li><strong>Inactive</strong> &ndash; job seekers you've marked unavailable.</li>
                                        <li><strong>All</strong> &ndash; both active and inactive.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#guideEducation">
                                    <i class="bi bi-mortarboard me-2"></i> Education Match Modes
                                </button>
                            </h2>
                            <div id="guideEducation" class="accordion-collapse collapse" data-bs-parent="#filterGuideAccordion">
                                <div class="accordion-body">
                                    <p>The <strong>Education</strong> dropdown works together with the
                                        <strong>Education Match</strong> dropdown. Three modes are available:
                                    </p>
                                    <table class="table table-sm table-bordered">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width:30%">Mode</th>
                                                <th>What it returns</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td><span class="badge bg-secondary">Exact</span></td>
                                                <td>Only candidates with <em>exactly</em> that qualification.
                                                    <br><small class="text-muted">Example: Graduate → Graduate only. Post-Graduate is excluded.</small>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td><span class="badge bg-success">This and above</span></td>
                                                <td>Candidates with that qualification <em>or higher</em>.
                                                    <br><small class="text-muted">Example: 12th Pass → 12th, ITI, Diploma, Graduate, PG.</small>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td><span class="badge bg-primary">Between</span></td>
                                                <td>Candidates within a band. Pick the lower bound in <strong>Education</strong>
                                                    and the upper bound in <strong>And Up To</strong>.
                                                    <br><small class="text-muted">Example: 10th → Graduate returns 10th, 12th, ITI, Diploma, Graduate.</small>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <div class="alert alert-warning mb-0">
                                        <i class="bi bi-exclamation-triangle"></i>
                                        If you select <strong>Between</strong> but forget the <strong>And Up To</strong>
                                        value, it falls back to <strong>Exact</strong>. Always pick both ends.
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#guideSearch">
                                    <i class="bi bi-search me-2"></i> Search Mode vs Filter Mode
                                </button>
                            </h2>
                            <div id="guideSearch" class="accordion-collapse collapse" data-bs-parent="#filterGuideAccordion">
                                <div class="accordion-body">
                                    <table class="table table-sm table-bordered mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Mode</th>
                                                <th>Behaviour</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td><strong>Filter Mode</strong> (default)</td>
                                                <td>Status and Education filters apply. The Search box narrows results <em>within</em> those filters.</td>
                                            </tr>
                                            <tr>
                                                <td><strong>Search Mode</strong> (checkbox on)</td>
                                                <td>Status and Education are disabled. Search runs across <em>all</em> records regardless of status or education.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#guideExamples">
                                    <i class="bi bi-lightbulb me-2"></i> Worked Examples
                                </button>
                            </h2>
                            <div id="guideExamples" class="accordion-collapse collapse" data-bs-parent="#filterGuideAccordion">
                                <div class="accordion-body">
                                    <p class="mb-2"><strong>Graduates only (data-entry role)</strong></p>
                                    <ol class="small mb-3">
                                        <li>Status = Active</li>
                                        <li>Education = Graduate, Match = Exact</li>
                                        <li>Click <em>Apply Filters</em></li>
                                    </ol>
                                    <p class="mb-2"><strong>12th or higher (field role)</strong></p>
                                    <ol class="small mb-3">
                                        <li>Status = Active</li>
                                        <li>Education = 12th Pass, Match = This and above</li>
                                        <li>Click <em>Apply Filters</em></li>
                                    </ol>
                                    <p class="mb-2"><strong>Between 10th and Graduate (helper role)</strong></p>
                                    <ol class="small mb-3">
                                        <li>Status = Active</li>
                                        <li>Education = 10th Pass, Match = Between, And Up To = Graduate</li>
                                        <li>Click <em>Apply Filters</em></li>
                                    </ol>
                                    <p class="mb-2"><strong>Find one person by phone</strong></p>
                                    <ol class="small mb-0">
                                        <li>Tick <em>Enable Search Mode</em></li>
                                        <li>Type the number in Search</li>
                                        <li>Click <em>Search</em></li>
                                    </ol>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#guideTips">
                                    <i class="bi bi-info-circle me-2"></i> Things That Might Confuse You
                                </button>
                            </h2>
                            <div id="guideTips" class="accordion-collapse collapse" data-bs-parent="#filterGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0 small">
                                        <li>Filters are stored in the page URL &ndash; copying the URL shares the same filtered view.</li>
                                        <li>Changing <strong>Records Per Load</strong> reloads the list from the top; it doesn't just resize the view.</li>
                                        <li><strong>Load More</strong> fetches the next page of the <em>same</em> filtered result, not new records.</li>
                                        <li><strong>Export to Excel</strong> uses the current filter values, not the on-screen paged view.</li>
                                        <li>Talent-pool registrations appear here like normal records; you can spot them in SQL via <code>created_by = 'talent_pool'</code>.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <!-- Reset Link Modal -->
    <div class="modal fade" id="resetLinkModal" tabindex="-1" aria-labelledby="resetLinkModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="resetLinkModalLabel"><i class="bi bi-key"></i> Password Reset Link</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2">Reset link for <strong id="resetLinkName"></strong>
                        (<span id="resetLinkContact"></span>)</p>
                    <div class="input-group mb-2">
                        <input type="text" class="form-control" id="resetLinkInput" readonly>
                        <button class="btn btn-outline-secondary" type="button" id="copyResetLinkBtn" onclick="copyResetLink()">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </div>
                    <small class="text-muted">Valid for <span id="resetLinkValidity"></span> minutes and works once.
                        Generating a new link cancels older ones.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <a href="#" target="_blank" rel="noopener" class="btn btn-success" id="resetLinkWhatsapp">
                        <i class="bi bi-whatsapp"></i> Send via WhatsApp
                    </a>
                </div>
            </div>
        </div>
    </div>
    <!-- ===== /Filter User Guide Modal ===== -->

    <!-- JavaScript Libraries -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        const API_BASE = window.location.hostname === 'localhost' ?
            'http://localhost:8082/job-api/' :
            'https://login.rssi.in/job-api/';

        let offset = 0;
        let isLastBatch = false;
        let currentFilters = {
            status_filter: 'active',
            education_filter: '',
            education_mode: 'exact',
            education_end: '',
            search_term: ''
        };
        let totalFilteredRecords = 0;
        let currentOffset = 0;
        let currentLimit = 20;

        // ------------------------------------------------------------
        // Toggle helper — owns the "And Up To" visibility logic.
        // Defined at top level so both the ready() block and the
        // standalone change handler can call it.
        // ------------------------------------------------------------
        function toggleRangeEndVisibility() {
            const mode = $('#educationMode').val();
            if (mode === 'range') {
                $('#rangeEndWrapper').css('display', 'inline-block');
            } else {
                $('#rangeEndWrapper').css('display', 'none');
                $('#educationEnd').val('');
            }
        }

        $(document).ready(function() {
            const toggleSearch = $('#toggleSearchMode');
            const statusField = $('#status');
            const educationField = $('#education');
            const searchField = $('#search');
            const applyFiltersBtn = $('#applyFilters');

            // ------------------------------------------------------------
            // Search Mode toggle — disables/hides education filters when on
            // ------------------------------------------------------------
            function toggleSearchMode() {
                const on = toggleSearch.is(':checked');

                statusField.prop('disabled', on);
                educationField.prop('disabled', on);
                $('#educationMode').prop('disabled', on);
                $('#educationEnd').prop('disabled', on);
                searchField.prop('disabled', !on);

                applyFiltersBtn.text(on ? 'Search' : 'Apply Filters');

                if (on) {
                    // Search mode enabled — clear and hide education filters
                    currentFilters.status_filter = 'all';
                    currentFilters.education_filter = '';
                    currentFilters.education_mode = 'exact';
                    currentFilters.education_end = '';
                    statusField.val('all');
                    educationField.val('');
                    $('#educationMode').val('exact');
                    $('#educationEnd').val('');
                    $('#rangeEndWrapper').hide();
                } else {
                    // Filter mode — reset to active only and clear search
                    statusField.val('active');
                    currentFilters.status_filter = 'active';
                    currentFilters.education_filter = '';
                    currentFilters.search_term = '';
                    educationField.val('');
                    searchField.val('');
                    // Respect whatever Match mode is selected
                    toggleRangeEndVisibility();
                }

                updateURLParameters();
            }

            // Bootstrap the page:
            // 1) Load dropdown options (also restores from URL)
            // 2) Read URL params into currentFilters
            // 3) Sync "And Up To" visibility to the restored mode
            // 4) Fetch first page
            loadEducationFilterDropdown();
            readURLParameters();
            toggleRangeEndVisibility();
            fetchRecords();

            // Checkbox change → toggle mode + re-fetch
            toggleSearch.change(function() {
                toggleSearchMode();
                applyFilters();
            });

            // Enter key inside Search field → apply filters
            searchField.keypress(function(event) {
                if (event.which === 13) {
                    event.preventDefault();
                    applyFilters();
                }
            });

            // Form submit → apply filters (covers Enter in any field)
            $('#filterForm').on('submit', function(event) {
                event.preventDefault();
                applyFilters();
                return false;
            });

            // Load more
            $("#loadMoreBtn").click(() => {
                fetchRecords();
            });

            // Apply filters button
            $("#applyFilters").click(applyFilters);

            // Records per load change
            $("#recordsPerLoad").change(() => {
                fetchRecords(true);
            });

            // Initialize dropdowns
            var dropdownElementList = [].slice.call(document.querySelectorAll('.dropdown-toggle'));
            dropdownElementList.map(function(dropdownToggleEl) {
                return new bootstrap.Dropdown(dropdownToggleEl);
            });

            // Load education levels when "New Application" modal opens
            const newApplicationModal = document.getElementById('newApplicationModal');
            newApplicationModal.addEventListener('shown.bs.modal', function() {
                loadEducationDropdown('newEducation');
            });
        });

        // Standalone change handler for Match mode — routes through helper
        $('#educationMode').on('change', function() {
            toggleRangeEndVisibility();
        });

        // Back/forward navigation — re-read URL and re-fetch
        window.addEventListener('popstate', function() {
            readURLParameters();
            toggleRangeEndVisibility();
            applyFilters();
        });

        // ------------------------------------------------------------
        // Data fetching
        // ------------------------------------------------------------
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
                    education_filter: currentFilters.education_filter,
                    education_mode: currentFilters.education_mode || 'exact',
                    education_end: currentFilters.education_end || '',
                    search_term: currentFilters.search_term,
                    search_mode: $('#toggleSearchMode').is(':checked')
                });

                const data = JSON.parse(response);

                if (data.success) {
                    const tbody = $("#data-tbody");
                    const records = data.records;

                    totalFilteredRecords = data.totalFiltered || 0;
                    currentOffset = data.currentOffset || 0;

                    if (records.length > 0) {
                        records.forEach((record) => {
                            const hasRemarks = record.remarks && record.remarks.trim() !== '';
                            const rowClass = hasRemarks ? 'has-remarks' : '';

                            let age = '--';
                            if (record.dob) {
                                const dob = new Date(record.dob);
                                const today = new Date();
                                age = today.getFullYear() - dob.getFullYear();
                                const monthDiff = today.getMonth() - dob.getMonth();
                                if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dob.getDate())) {
                                    age--;
                                }
                            }

                            const row = `
                            <tr data-job-seeker-id="${record.id}" 
                                data-name="${escapeHtml(record.name)}"
                                data-dob="${escapeHtml(record.dob || '')}" 
                                data-email="${escapeHtml(record.email || '')}"
                                data-contact="${escapeHtml(record.contact)}" 
                                data-education="${escapeHtml(record.education)}" 
                                data-education-name="${escapeHtml(record.education_name || '')}"
                                data-skills="${escapeHtml(record.skills || '')}" 
                                data-preferences="${escapeHtml(record.preferences || '')}"
                                data-parent-name="${escapeHtml(record.parent_name || '')}"
                                data-address="${escapeHtml(record.address || record.address1 || '')}"
                                data-surveyor-id="${escapeHtml(record.surveyor_id || record.created_by)}"
                                data-remarks="${escapeHtml(record.remarks || '')}"
                                data-created-at="${escapeHtml(record.created_at || '')}"
                                data-updated-at="${escapeHtml(record.updated_at || '')}"
                                class="${rowClass}">
                                <td>${escapeHtml(record.id)}</td>
                                <td>${escapeHtml(record.name)}</td>
                                <td>${age}</td>
                                <td>${escapeHtml(record.email || 'N/A')}</td>
                                <td>${escapeHtml(record.contact)}</td>
                                <td>${escapeHtml(record.education_name || 'N/A')}</td>
                                <td>${escapeHtml(record.skills || 'N/A')}</td>
                                <td>${escapeHtml(record.preferences || 'N/A')}</td>
                                <td>${escapeHtml(record.address || record.address1 || 'N/A')}</td>
                                <td>${escapeHtml(record.surveyor_id || record.created_by)}</td>
                                <td>${escapeHtml(record.status)}</td>
                                <td>
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-link text-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="padding: 0.15rem 0.5rem;">
                                            <i class="bi bi-three-dots-vertical"></i>
                                        </button>
                                        <ul class="dropdown-menu action-dropdown">
                                            ${hasRemarks ? 
                                                `<li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#viewRemarksModal" onclick="loadRemarksData(${record.id})"><i class="bi bi-eye me-2"></i>View Remarks</a></li>` : 
                                                ''}
                                            <li><a class="dropdown-item" href="#" onclick="updateStatus(${record.id}, '${record.status === 'Active' ? 'Inactive' : 'Active'}')">
                                                <i class="bi ${record.status === 'Active' ? 'bi-pause-fill' : 'bi-play-fill'} me-2"></i>
                                                ${record.status === 'Active' ? 'Mark Inactive' : 'Mark Active'}
                                            </a></li>
                                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#editModal" onclick="loadJobSeekerDataDirect(${record.id})">
                                                <i class="bi bi-pencil me-2"></i>Edit Data
                                            </a></li>
                                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#addRemarkModal" onclick="setJobSeekerId(${record.id})">
                                                <i class="bi bi-chat-left-text me-2"></i>Add Remark
                                            </a></li>
                                            <li><a class="dropdown-item" href="#" onclick="generateResetLink(${record.id}); return false;">
    <i class="bi bi-key me-2"></i>Generate Reset Link
</a></li>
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

                        updateRecordsInfo();
                    } else if (reset) {
                        tbody.html('<tr><td colspan="13" class="text-center">No records found</td></tr>');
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

        function escapeHtml(text) {
            const map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return text ? String(text).replace(/[&<>"']/g, m => map[m]) : '';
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

        // ------------------------------------------------------------
        // Filters
        // ------------------------------------------------------------
        function applyFilters() {
            const mode = $('#educationMode').val();

            // Guard: Between needs an upper bound
            if (mode === 'range' && !$('#educationEnd').val()) {
                alert('Please select the "And Up To" education level, or switch Match mode away from "Between".');
                $('#educationEnd').focus();
                return;
            }

            currentFilters = {
                status_filter: $('#status').val(),
                education_filter: $('#education').val(),
                education_mode: mode,
                education_end: $('#educationEnd').val() || '',
                search_term: $('#search').val()
            };

            offset = 0;
            currentOffset = 0;
            totalFilteredRecords = 0;

            updateURLParameters();
            fetchRecords(true);
        }

        function updateURLParameters() {
            const params = new URLSearchParams();
            params.set('status', currentFilters.status_filter);
            params.set('education', currentFilters.education_filter);
            params.set('education_mode', currentFilters.education_mode || 'exact');
            params.set('education_end', currentFilters.education_end || '');
            params.set('search', currentFilters.search_term);
            params.set('search_mode', $('#toggleSearchMode').is(':checked') ? '1' : '0');
            window.history.pushState({}, '', window.location.pathname + '?' + params.toString());
        }

        function readURLParameters() {
            const urlParams = new URLSearchParams(window.location.search);

            // Status
            if (urlParams.has('status')) {
                $('#status').val(urlParams.get('status'));
                currentFilters.status_filter = urlParams.get('status');
            }

            // Education (lower bound)
            if (urlParams.has('education')) {
                $('#education').val(urlParams.get('education'));
                currentFilters.education_filter = urlParams.get('education');
            }

            // Education match mode
            if (urlParams.has('education_mode')) {
                $('#educationMode').val(urlParams.get('education_mode'));
                currentFilters.education_mode = urlParams.get('education_mode');
            } else {
                currentFilters.education_mode = 'exact';
            }

            // Education (upper bound)
            if (urlParams.has('education_end')) {
                $('#educationEnd').val(urlParams.get('education_end'));
                currentFilters.education_end = urlParams.get('education_end');
            } else {
                currentFilters.education_end = '';
            }

            // Search term — only if search mode is on
            const searchMode = urlParams.has('search_mode') ? urlParams.get('search_mode') === '1' : false;
            if (urlParams.has('search') && searchMode) {
                $('#search').val(urlParams.get('search'));
                currentFilters.search_term = urlParams.get('search');
            } else {
                $('#search').val('');
                currentFilters.search_term = '';
            }

            // Search mode checkbox
            if (urlParams.has('search_mode')) {
                $('#toggleSearchMode').prop('checked', searchMode);
                if (searchMode) {
                    $('#toggleSearchMode').trigger('change');
                }
            }
        }

        function loadEducationFilterDropdown() {
            const educationFilter = document.getElementById('education');
            const educationEnd = document.getElementById('educationEnd');

            $.ajax({
                url: API_BASE + 'get_education_levels.php',
                type: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response.success && response.data && response.data.length > 0) {
                        let options = '<option value="">All Education</option>';
                        let endOptions = '<option value="">Select</option>';
                        response.data.forEach(education => {
                            options += `<option value="${education.id}">${education.name}</option>`;
                            endOptions += `<option value="${education.id}">${education.name}</option>`;
                        });
                        educationFilter.innerHTML = options;
                        if (educationEnd) educationEnd.innerHTML = endOptions;

                        // Restore selections from URL
                        const urlParams = new URLSearchParams(window.location.search);
                        if (urlParams.has('education')) {
                            educationFilter.value = urlParams.get('education');
                            currentFilters.education_filter = urlParams.get('education');
                        }
                        if (urlParams.has('education_end') && educationEnd) {
                            educationEnd.value = urlParams.get('education_end');
                            currentFilters.education_end = urlParams.get('education_end');
                        }

                        // Sync visibility to the (possibly restored) mode
                        toggleRangeEndVisibility();
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Failed to load education levels for filter:', error);
                }
            });
        }

        function loadEducationDropdown(dropdownId, selectedValue = '') {
            const dropdown = document.getElementById(dropdownId);
            dropdown.innerHTML = '<option value="" selected disabled>Loading education levels...</option>';

            $.ajax({
                url: API_BASE + 'get_education_levels.php',
                type: 'GET',
                dataType: 'json',
                success: function(response) {
                    if (response.success && response.data && response.data.length > 0) {
                        dropdown.innerHTML = '<option value="" selected disabled>Select qualification</option>';
                        response.data.forEach(education => {
                            const option = document.createElement('option');
                            option.value = education.id;
                            option.textContent = education.name;
                            if (selectedValue == education.id) {
                                option.selected = true;
                            }
                            dropdown.appendChild(option);
                        });
                    } else {
                        dropdown.innerHTML = '<option value="" selected disabled>No education levels available</option>';
                    }
                },
                error: function(xhr, status, error) {
                    dropdown.innerHTML = '<option value="" selected disabled>Error loading education levels</option>';
                    console.error('AJAX error:', error);
                }
            });
        }

        // ------------------------------------------------------------
        // Row actions
        // ------------------------------------------------------------
        function updateStatus(id, status) {
            if (confirm('Are you sure you want to change the status to ' + status + '?')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';

                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = 'update_status';

                const idInput = document.createElement('input');
                idInput.type = 'hidden';
                idInput.name = 'id';
                idInput.value = id;

                const statusInput = document.createElement('input');
                statusInput.type = 'hidden';
                statusInput.name = 'status';
                statusInput.value = status;

                form.appendChild(actionInput);
                form.appendChild(idInput);
                form.appendChild(statusInput);

                document.body.appendChild(form);
                form.submit();
            }
        }

        function setJobSeekerId(id) {
            document.getElementById('addRemarkJobSeekerId').value = id;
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
            params.append('education', currentFilters.education_filter);
            params.append('education_mode', currentFilters.education_mode || 'exact');
            params.append('education_end', currentFilters.education_end || '');
            params.append('search', currentFilters.search_term);

            window.location.href = 'export_job_seekers.php?' + params.toString();

            setTimeout(() => {
                exportText.style.display = 'inline';
                exportLoading.style.display = 'none';
                exportBtn.disabled = false;
            }, 5000);
        }

        function loadJobSeekerDataDirect(id) {
            const row = document.querySelector(`tr[data-job-seeker-id="${id}"]`);
            if (row) {
                document.getElementById('editJobSeekerId').value = id;
                document.getElementById('editName').value = row.dataset.name;
                document.getElementById('editDob').value = row.dataset.dob;
                document.getElementById('editEmail').value = row.dataset.email || '';
                document.getElementById('editContact').value = row.dataset.contact;
                document.getElementById('editSkills').value = row.dataset.skills || '';
                document.getElementById('editPreferences').value = row.dataset.preferences || '';
                document.getElementById('editAddress').value = row.dataset.address || '';

                calculateEditAge();
                loadEducationDropdown('editEducation', row.dataset.education);
            } else {
                alert('Error: Could not find job seeker data');
            }
        }

        function loadRemarksData(id) {
            const row = document.querySelector(`tr[data-job-seeker-id="${id}"]`);
            if (row) {
                document.getElementById('viewName').textContent = row.dataset.name;
                document.getElementById('viewDob').textContent = row.dataset.dob || 'N/A';
                document.getElementById('viewEmail').textContent = row.dataset.email || 'N/A';
                document.getElementById('viewContact').textContent = row.dataset.contact;
                document.getElementById('viewEducation').textContent = row.dataset.educationName || row.dataset.education || 'N/A';
                document.getElementById('viewSkills').textContent = row.dataset.skills || 'N/A';
                document.getElementById('viewPreferences').textContent = row.dataset.preferences || 'N/A';
                document.getElementById('viewAddress').textContent = row.dataset.address || 'N/A';

                if (row.dataset.dob) {
                    const dob = new Date(row.dataset.dob);
                    const today = new Date();
                    let age = today.getFullYear() - dob.getFullYear();
                    const monthDiff = today.getMonth() - dob.getMonth();
                    if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dob.getDate())) {
                        age--;
                    }
                    document.getElementById('viewAge').textContent = age + ' years';
                } else {
                    document.getElementById('viewAge').textContent = 'N/A';
                }

                const statusCell = row.cells[10];
                const status = statusCell ? statusCell.textContent : 'N/A';
                const statusElement = document.getElementById('viewStatus');
                statusElement.textContent = status;
                statusElement.className = 'badge ' + (status === 'Active' ? 'bg-success' : 'bg-secondary');

                const remarksContent = document.getElementById('viewRemarksContent');
                if (row.dataset.remarks && row.dataset.remarks.trim() !== '') {
                    remarksContent.textContent = row.dataset.remarks;
                    remarksContent.style.display = 'block';
                } else {
                    remarksContent.textContent = 'No remarks available.';
                    remarksContent.style.color = '#6c757d';
                    remarksContent.style.fontStyle = 'italic';
                }

                document.getElementById('addRemarkJobSeekerId').value = id;
            }
        }

        function addNewRemark() {
            const viewModal = bootstrap.Modal.getInstance(document.getElementById('viewRemarksModal'));
            const addModal = new bootstrap.Modal(document.getElementById('addRemarkModal'));

            viewModal.hide();
            setTimeout(() => {
                addModal.show();
            }, 500);
        }

        // ------------------------------------------------------------
        // Age calculations
        // ------------------------------------------------------------
        function calculateEditAge() {
            const dobInput = document.getElementById('editDob');
            const ageSpan = document.getElementById('editCalculatedAge');
            const errorSpan = document.getElementById('editDobError');

            if (dobInput.value) {
                const dob = new Date(dobInput.value);
                const today = new Date();

                if (isNaN(dob.getTime())) {
                    ageSpan.innerHTML = `<span class="text-danger">Invalid date</span>`;
                    errorSpan.textContent = 'Please enter a valid date';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                }
                if (dob > today) {
                    ageSpan.innerHTML = `<span class="text-danger">Future date not allowed</span>`;
                    errorSpan.textContent = 'Date cannot be in the future';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                }

                let age = today.getFullYear() - dob.getFullYear();
                const monthDiff = today.getMonth() - dob.getMonth();
                if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dob.getDate())) {
                    age--;
                }

                if (age < 18) {
                    ageSpan.innerHTML = `<span class="text-danger">${age} (Minimum 18 required)</span>`;
                    errorSpan.textContent = 'Age must be at least 18 years';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                } else if (age > 65) {
                    ageSpan.innerHTML = `<span class="text-warning">${age} (Maximum 65)</span>`;
                    errorSpan.textContent = 'Age cannot be more than 65 years';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                } else {
                    ageSpan.textContent = age;
                    errorSpan.style.display = 'none';
                    dobInput.classList.remove('is-invalid');
                    return true;
                }
            } else {
                ageSpan.textContent = '--';
                errorSpan.style.display = 'none';
                dobInput.classList.remove('is-invalid');
                return false;
            }
        }

        function calculateNewAge() {
            const dobInput = document.getElementById('newDob');
            const ageSpan = document.getElementById('newCalculatedAge');
            const errorSpan = document.getElementById('newDobError');

            if (dobInput.value) {
                const dob = new Date(dobInput.value);
                const today = new Date();

                if (isNaN(dob.getTime())) {
                    ageSpan.innerHTML = `<span class="text-danger">Invalid date</span>`;
                    errorSpan.textContent = 'Please enter a valid date';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                }
                if (dob > today) {
                    ageSpan.innerHTML = `<span class="text-danger">Future date not allowed</span>`;
                    errorSpan.textContent = 'Date cannot be in the future';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                }

                let age = today.getFullYear() - dob.getFullYear();
                const monthDiff = today.getMonth() - dob.getMonth();
                if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dob.getDate())) {
                    age--;
                }

                if (age < 18) {
                    ageSpan.innerHTML = `<span class="text-danger">${age} (Minimum 18 required)</span>`;
                    errorSpan.textContent = 'Age must be at least 18 years';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                } else if (age > 65) {
                    ageSpan.innerHTML = `<span class="text-warning">${age} (Maximum 65)</span>`;
                    errorSpan.textContent = 'Age cannot be more than 65 years';
                    errorSpan.style.display = 'block';
                    dobInput.classList.add('is-invalid');
                    return false;
                } else {
                    ageSpan.textContent = age;
                    errorSpan.style.display = 'none';
                    dobInput.classList.remove('is-invalid');
                    return true;
                }
            } else {
                ageSpan.textContent = '--';
                errorSpan.style.display = 'none';
                dobInput.classList.remove('is-invalid');
                return false;
            }
        }

        // ------------------------------------------------------------
        // Form submissions
        // ------------------------------------------------------------
        function handleEditSubmit(event) {
            event.preventDefault();

            const dobValid = calculateEditAge();
            if (!dobValid) {
                alert('Please fix the Date of Birth error before submitting');
                return false;
            }

            const contact = document.getElementById('editContact').value;
            if (!/^\d{10}$/.test(contact)) {
                document.getElementById('editContact').classList.add('is-invalid');
                alert('Contact number must be exactly 10 digits');
                return false;
            } else {
                document.getElementById('editContact').classList.remove('is-invalid');
            }

            const education = document.getElementById('editEducation').value;
            if (!education) {
                alert('Please select educational qualification');
                return false;
            }

            const submitBtn = document.getElementById('editSubmitBtn');
            const submitText = submitBtn.querySelector('.submit-text');
            const loadingSpinner = submitBtn.querySelector('.loading-spinner');

            submitText.style.display = 'none';
            loadingSpinner.style.display = 'inline';
            submitBtn.disabled = true;

            const formData = new FormData(event.target);
            fetch('', {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    if (response.redirected) {
                        window.location.href = response.url;
                    } else {
                        return response.text();
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    submitText.style.display = 'inline';
                    loadingSpinner.style.display = 'none';
                    submitBtn.disabled = false;
                    alert('Error submitting form. Please try again.');
                });

            return false;
        }

        function handleAddRemarkSubmit(event) {
            event.preventDefault();
            const submitBtn = document.getElementById('addRemarkSubmitBtn');
            const submitText = submitBtn.querySelector('.submit-text');
            const loadingSpinner = submitBtn.querySelector('.loading-spinner');

            submitText.style.display = 'none';
            loadingSpinner.style.display = 'inline';
            submitBtn.disabled = true;

            const formData = new FormData(event.target);
            fetch('', {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    if (response.redirected) {
                        window.location.href = response.url;
                    } else {
                        return response.text();
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    submitText.style.display = 'inline';
                    loadingSpinner.style.display = 'none';
                    submitBtn.disabled = false;
                    alert('Error submitting remark. Please try again.');
                });

            return false;
        }

        function handleNewApplicationSubmit(event) {
            event.preventDefault();

            const dobValid = calculateNewAge();
            if (!dobValid) {
                alert('Please fix the Date of Birth error before submitting');
                return false;
            }

            const contact = document.getElementById('newContact').value;
            if (!/^\d{10}$/.test(contact)) {
                document.getElementById('newContact').classList.add('is-invalid');
                alert('Contact number must be exactly 10 digits');
                return false;
            } else {
                document.getElementById('newContact').classList.remove('is-invalid');
            }

            const education = document.getElementById('newEducation').value;
            if (!education) {
                alert('Please select educational qualification');
                return false;
            }

            const submitBtn = document.getElementById('newApplicationSubmitBtn');
            const submitText = submitBtn.querySelector('.submit-text');
            const loadingSpinner = submitBtn.querySelector('.loading-spinner');

            submitText.style.display = 'none';
            loadingSpinner.style.display = 'inline';
            submitBtn.disabled = true;

            const formData = new FormData(event.target);
            fetch('', {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    if (response.redirected) {
                        window.location.href = response.url;
                    } else {
                        return response.text();
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    submitText.style.display = 'inline';
                    loadingSpinner.style.display = 'none';
                    submitBtn.disabled = false;
                    alert('Error submitting form. Please try again.');
                });

            return false;
        }

        // ------------------------------------------------------------
        // Modal reset handlers
        // ------------------------------------------------------------
        document.addEventListener('DOMContentLoaded', function() {
            const editModal = document.getElementById('editModal');
            editModal.addEventListener('hidden.bs.modal', function() {
                const submitBtn = document.getElementById('editSubmitBtn');
                submitBtn.querySelector('.submit-text').style.display = 'inline';
                submitBtn.querySelector('.loading-spinner').style.display = 'none';
                submitBtn.disabled = false;

                document.getElementById('editDobError').style.display = 'none';
                document.getElementById('editDob').classList.remove('is-invalid');
                document.getElementById('editContact').classList.remove('is-invalid');
            });

            const addRemarkModal = document.getElementById('addRemarkModal');
            addRemarkModal.addEventListener('hidden.bs.modal', function() {
                const submitBtn = document.getElementById('addRemarkSubmitBtn');
                submitBtn.querySelector('.submit-text').style.display = 'inline';
                submitBtn.querySelector('.loading-spinner').style.display = 'none';
                submitBtn.disabled = false;
                document.getElementById('remark').value = '';
            });

            const newApplicationModal = document.getElementById('newApplicationModal');
            newApplicationModal.addEventListener('hidden.bs.modal', function() {
                const submitBtn = document.getElementById('newApplicationSubmitBtn');
                submitBtn.querySelector('.submit-text').style.display = 'inline';
                submitBtn.querySelector('.loading-spinner').style.display = 'none';
                submitBtn.disabled = false;

                document.getElementById('newApplicationForm').reset();
                document.getElementById('newCalculatedAge').textContent = '--';
                document.getElementById('newDobError').style.display = 'none';
                document.getElementById('newDob').classList.remove('is-invalid');
                document.getElementById('newContact').classList.remove('is-invalid');
            });
        });

        function generateResetLink(id) {
            const row = document.querySelector(`tr[data-job-seeker-id="${id}"]`);
            if (!row) {
                alert('Error: Could not find job seeker data');
                return;
            }

            if (!confirm(`Generate a password reset link for ${row.dataset.name}?`)) return;

            $('#pageOverlay').show();

            $.ajax({
                url: '',
                type: 'POST',
                dataType: 'json',
                data: {
                    formType: 'generate_reset_link',
                    id: id
                }
            }).done(function(res) {
                if (!res.success) {
                    alert(res.message || 'Failed to generate link.');
                    return;
                }

                $('#resetLinkName').text(res.name);
                $('#resetLinkContact').text(res.contact);
                $('#resetLinkInput').val(res.link);
                $('#resetLinkValidity').text(res.validMinutes);

                // WhatsApp message (10-digit Indian numbers get the 91 prefix)
                let phone = String(res.contact || '').replace(/\D/g, '');
                if (phone.length === 10) phone = '91' + phone;

                const msg = `Hello ${res.name},\n\nUse this link to set a new password for your RSSI Talent Pool account:\n${res.link}\n\nThe link is valid for ${res.validMinutes} minutes and can be used only once.\n\nRegards,\nRSSI NGO`;
                $('#resetLinkWhatsapp').attr('href', `https://wa.me/${phone}?text=${encodeURIComponent(msg)}`);

                $('#copyResetLinkBtn').html('<i class="bi bi-clipboard"></i> Copy');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('resetLinkModal')).show();
            }).fail(function() {
                alert('Network error. Please try again.');
            }).always(function() {
                $('#pageOverlay').hide();
            });
        }

        function copyResetLink() {
            const input = document.getElementById('resetLinkInput');
            const btn = document.getElementById('copyResetLinkBtn');

            const done = () => {
                btn.innerHTML = '<i class="bi bi-check2"></i> Copied';
            };

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(input.value).then(done);
            } else {
                input.select();
                document.execCommand('copy');
                done();
            }
        }
    </script>
</body>

</html>