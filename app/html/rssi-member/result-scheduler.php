<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$success_message = "";
$error_message = "";

// Set default date range (last 1 month)
$end_date = date('Y-m-d', strtotime('+1 month'));
$start_date = date('Y-m-d', strtotime('-1 month'));

// Handle date range filter
if (isset($_GET['start_date']) && !empty($_GET['start_date'])) {
    $start_date = $_GET['start_date'];
}
if (isset($_GET['end_date']) && !empty($_GET['end_date'])) {
    $end_date = $_GET['end_date'];
}

// Validate date range
if (strtotime($end_date) < strtotime($start_date)) {
    echo "<script>alert('Error: End date cannot be before start date!');</script>";
    // Reset to default dates
    $end_date = date('Y-m-d');
    $start_date = date('Y-m-d', strtotime('-1 month'));
}

// Location filter for the list below (0 = all locations)
$filter_location = isset($_GET['location']) ? (int)$_GET['location'] : 0;

// Locations (used by the schedule form, edit modal, filter and validation)
$locations = [];
$loc_res = pg_query($con, "SELECT id, name FROM office_locations ORDER BY name");
if ($loc_res) {
    while ($l = pg_fetch_assoc($loc_res)) {
        $locations[(int)$l['id']] = $l['name'];
    }
}

$flash = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action        = $_POST['action'] ?? 'create';
    $record_id     = (int)($_POST['id'] ?? 0);
    $exam_type     = trim($_POST['exam_type'] ?? '');
    $academic_year = trim($_POST['academic_year'] ?? '');
    $publish_date  = $_POST['publish_date'] ?? '';

    // Location: empty / 0 = all locations (stored as NULL)
    $location_id = (int)($_POST['location_id'] ?? 0);
    $location_id = $location_id > 0 ? $location_id : null;

    $fee_check_enabled = isset($_POST['fee_check_enabled']) ? 't' : 'f';
    $fee_check_month   = null;
    $error = '';

    if ($location_id !== null && !isset($locations[$location_id])) {
        $error = 'Please select a valid location.';
    }

    if (!$error && $fee_check_enabled === 't') {
        $m = $_POST['fee_check_month'] ?? '';
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            $error = 'Please select the month up to which fees must be cleared.';
        } else {
            $fee_check_month = $m . '-01';
        }
    }

    if (!$error && ($exam_type === '' || $academic_year === '' || $publish_date === '')) {
        $error = 'All fields are required.';
    }

    if (!$error) {
        // Duplicate check: same exam, year and location (ignore the record being edited)
        $check = pg_query_params(
            $con,
            "SELECT publish_date FROM result_publication_dates
             WHERE exam_type = $1 AND academic_year = $2 AND id <> $3
               AND location_id IS NOT DISTINCT FROM $4::int",
            [$exam_type, $academic_year, $action === 'update' ? $record_id : 0, $location_id]
        );

        if ($check === false) {
            $error = 'Database error while checking existing records!';
        } elseif (pg_num_rows($check) > 0) {
            $existing = pg_fetch_assoc($check);
            $loc_label = $location_id !== null ? $locations[$location_id] : 'All Locations';
            $error = "Result already scheduled!\n\nThe $exam_type exam for $academic_year ($loc_label) is already set for "
                . date('M j, Y g:i A', strtotime($existing['publish_date'])) . ".";
        }
    }

    if (!$error) {
        if ($action === 'update') {
            $ok = pg_query_params(
                $con,
                "UPDATE result_publication_dates
                 SET exam_type = $1, academic_year = $2, publish_date = $3,
                     fee_check_enabled = $4, fee_check_month = $5,
                     location_id = $6,
                     updated_by = $7, updated_at = NOW()
                 WHERE id = $8",
                [
                    $exam_type,
                    $academic_year,
                    $publish_date,
                    $fee_check_enabled,
                    $fee_check_month,
                    $location_id,
                    $associatenumber,
                    $record_id
                ]
            );
            $okMsg = 'Publication entry updated successfully!';
        } else {
            $ok = pg_query_params(
                $con,
                "INSERT INTO result_publication_dates
                 (exam_type, academic_year, publish_date, fee_check_enabled, fee_check_month, location_id, created_by)
                 VALUES ($1, $2, $3, $4, $5, $6, $7)",
                [
                    $exam_type,
                    $academic_year,
                    $publish_date,
                    $fee_check_enabled,
                    $fee_check_month,
                    $location_id,
                    $associatenumber
                ]
            );
            $okMsg = 'Publication date set successfully!';
        }

        if ($ok) {
            echo "<script>alert(" . json_encode($okMsg) . ");
                  window.location.replace(" . json_encode(
                strtok($_SERVER['REQUEST_URI'], '?')
                    . '?start_date=' . urlencode($start_date)
                    . '&end_date=' . urlencode($end_date)
                    . '&location=' . (int)$filter_location
            ) . ");</script>";
            exit;
        }
        $error = 'Error saving publication entry! Please try again.';
    }

    $flash = $error;
}
?>
<?php
// Generate current and last 3 academic years
$years = [];
$currentYear = date("Y");

for ($i = 0; $i < 4; $i++) {
    $start = $currentYear - $i;
    $end = $start + 1;
    $years[] = "$start-$end";
}
?>

<!doctype html>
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
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>



    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>

</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <?php
        // Year transition reminder (util/year_transition.php), for people who can open the Year Transition page
        require_once __DIR__ . '/../../util/year_transition.php'; require_once __DIR__ . '/config/menu_config.php';
        if (class_exists('MenuConfig') && MenuConfig::canAccessPage(YT_PAGE)) { yt_apply_due($con); echo yt_alert_html($con); }
        ?>

        <section class="section dashboard">
            <div class="row">

                <?php if ($flash): ?>
                    <script>
                        alert(<?= json_encode($flash) ?>);
                    </script>
                <?php endif; ?>

                <!-- Set Publication Date Form -->
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <p class="text-muted mt-3">Schedule when results should become visible to students.</p>

                            <form method="POST" class="row g-3" id="publicationForm">
                                <div class="col-md-3">
                                    <label for="exam_type" class="form-label">Exam Type</label>
                                    <select class="form-select" name="exam_type" required>
                                        <option value="">Select Exam Type</option>
                                        <option value="First Term">First Term</option>
                                        <option value="Half Yearly">Half Yearly</option>
                                        <option value="Annual">Annual</option>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label for="academic_year" class="form-label">Academic Year</label>
                                    <select class="form-select" name="academic_year" required>
                                        <option value="">Select Academic Year</option>
                                        <?php foreach ($years as $year): ?>
                                            <option value="<?= $year ?>"><?= $year ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label for="location_id" class="form-label">Location</label>
                                    <select class="form-select" name="location_id" id="location_id">
                                        <option value="">All Locations</option>
                                        <?php foreach ($locations as $loc_id => $loc_name): ?>
                                            <option value="<?= (int)$loc_id ?>"><?= htmlspecialchars($loc_name) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">Students of this location will see the result.</small>
                                </div>

                                <div class="col-md-3">
                                    <label for="publish_date" class="form-label">Publication Date & Time</label>
                                    <input type="datetime-local" class="form-control" name="publish_date" required>
                                </div>

                                <input type="hidden" name="action" value="create">

                                <div class="col-md-4">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" name="fee_check_enabled" id="fee_check_enabled" checked>
                                        <label class="form-check-label" for="fee_check_enabled">Hold results for students with fee dues</label>
                                    </div>
                                    <label for="fee_check_month" class="form-label">Fees must be cleared up to</label>
                                    <input type="month" class="form-control" name="fee_check_month" id="fee_check_month">
                                    <small class="text-muted">Dues up to and including this month are checked. Later months are ignored.</small>
                                </div>

                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-calendar-check"></i> Schedule Publication
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Date Range Filter -->
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Filter Published Results</h5>
                            <form method="GET" class="row g-3" id="dateFilterForm">
                                <div class="col-md-3">
                                    <label for="start_date" class="form-label">From Date</label>
                                    <input type="date" class="form-control" name="start_date" id="start_date" value="<?= htmlspecialchars($start_date) ?>" required>
                                </div>

                                <div class="col-md-3">
                                    <label for="end_date" class="form-label">To Date</label>
                                    <input type="date" class="form-control" name="end_date" id="end_date" value="<?= htmlspecialchars($end_date) ?>" required>
                                </div>

                                <div class="col-md-3">
                                    <label for="location" class="form-label">Location</label>
                                    <select class="form-select" name="location" id="location">
                                        <option value="0">All Locations</option>
                                        <?php foreach ($locations as $loc_id => $loc_name): ?>
                                            <option value="<?= (int)$loc_id ?>" <?= $loc_id === $filter_location ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($loc_name) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label">&nbsp;</label>
                                    <div>
                                        <button type="submit" class="btn btn-primary">
                                            <i class="bi bi-filter"></i> Apply Filter
                                        </button>
                                        <a href="?" class="btn btn-outline-secondary">
                                            <i class="bi bi-arrow-clockwise"></i> Reset
                                        </a>
                                    </div>
                                </div>
                            </form>
                            <?php if ($filter_location > 0): ?>
                                <small class="text-muted d-block mt-2">
                                    Showing results scheduled for <?= htmlspecialchars($locations[$filter_location] ?? '') ?> and for all locations.
                                </small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Current Publication Dates Table -->
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">
                                Published Results
                            </h5>

                            <div class="table-responsive">
                                <table class="table" id="resultsTable">
                                    <thead>
                                        <tr>
                                            <th>Id</th>
                                            <th>Exam Type</th>
                                            <th>Academic Year</th>
                                            <th>Location</th>
                                            <th>Publication Date</th>
                                            <th>Fee Check</th>
                                            <th>Status</th>
                                            <th>Created By</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $list_params = [$start_date . ' 00:00:00', $end_date . ' 23:59:59'];
                                        $list_where  = "rpd.publish_date BETWEEN $1 AND $2";

                                        // A location filter also shows entries scheduled for all locations
                                        if ($filter_location > 0) {
                                            $list_params[] = $filter_location;
                                            $list_where .= " AND (rpd.location_id = $3 OR rpd.location_id IS NULL)";
                                        }

                                        $list_query = "
                                            SELECT rpd.*, ram.fullname, ol.name AS location_name
                                            FROM result_publication_dates rpd
                                            LEFT JOIN rssimyaccount_members ram
                                                ON rpd.created_by = ram.associatenumber
                                            LEFT JOIN office_locations ol
                                                ON rpd.location_id = ol.id
                                            WHERE $list_where
                                            ORDER BY rpd.publish_date DESC
                                        ";

                                        $list_result = pg_query_params($con, $list_query, $list_params);

                                        if ($list_result && pg_num_rows($list_result) > 0):

                                            while ($row = pg_fetch_assoc($list_result)):

                                                $publish_timestamp = strtotime($row['publish_date']);
                                                $current_timestamp = time();

                                                // Determine status
                                                $status = ($current_timestamp >= $publish_timestamp)
                                                    ? '<span class="badge bg-success">Published</span>'
                                                    : '<span class="badge bg-warning">Scheduled</span>';

                                                // Creator information
                                                $creator_name  = $row['fullname'] ?: 'Unknown User';
                                                $created_date  = date('d/m/Y h:i A', strtotime($row['created_at']));
                                        ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($row['id']) ?></td>
                                                    <td><?= htmlspecialchars($row['exam_type']) ?></td>
                                                    <td><?= htmlspecialchars($row['academic_year']) ?></td>
                                                    <td>
                                                        <?php if ($row['location_id'] !== null && $row['location_id'] !== ''): ?>
                                                            <?= htmlspecialchars($row['location_name'] ?: 'Unknown location') ?>
                                                        <?php else: ?>
                                                            <span class="badge bg-secondary">All Locations</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= date('d/m/Y h:i A', $publish_timestamp) ?></td>
                                                    <?php
                                                    $fee_label = ($row['fee_check_enabled'] === 't')
                                                        ? ($row['fee_check_month']
                                                            ? 'Cleared till ' . date('M Y', strtotime($row['fee_check_month']))
                                                            : 'Current month')
                                                        : 'No fee check';
                                                    $publish_local = date('Y-m-d\TH:i', $publish_timestamp);
                                                    $fee_month_val = $row['fee_check_month'] ? date('Y-m', strtotime($row['fee_check_month'])) : '';
                                                    ?>
                                                    <td><?= $fee_label ?></td>
                                                    <td><?= $status ?></td>
                                                    <td>
                                                        <?= htmlspecialchars($creator_name) ?>
                                                        <div class="text-muted small"><?= $created_date ?></div>
                                                    </td>
                                                    <td>
                                                        <button type="button" class="btn btn-sm btn-outline-primary edit-btn"
                                                            data-id="<?= (int)$row['id'] ?>"
                                                            data-exam="<?= htmlspecialchars($row['exam_type']) ?>"
                                                            data-year="<?= htmlspecialchars($row['academic_year']) ?>"
                                                            data-location="<?= (int)$row['location_id'] ?>"
                                                            data-publish="<?= $publish_local ?>"
                                                            data-fee-enabled="<?= $row['fee_check_enabled'] === 't' ? '1' : '0' ?>"
                                                            data-fee-month="<?= $fee_month_val ?>">
                                                            <i class="bi bi-pencil-square"></i> Edit
                                                        </button>
                                                    </td>
                                                </tr>
                                            <?php
                                            endwhile;

                                        else:
                                            ?>
                                            <tr>
                                                <td colspan="9" class="text-center py-4">
                                                    <i class="bi bi-inbox display-4 text-muted"></i><br>
                                                    No publication dates found for the selected filters.
                                                </td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <div class="modal fade" id="editModal" tabindex="-1">
            <div class="modal-dialog">
                <form method="POST" class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Update Publication Entry</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body row g-3">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" id="edit_id">

                        <div class="col-md-6">
                            <label class="form-label">Exam Type</label>
                            <select class="form-select" name="exam_type" id="edit_exam_type" required>
                                <option value="First Term">First Term</option>
                                <option value="Half Yearly">Half Yearly</option>
                                <option value="Annual">Annual</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Academic Year</label>
                            <select class="form-select" name="academic_year" id="edit_academic_year" required>
                                <?php foreach ($years as $year): ?>
                                    <option value="<?= $year ?>"><?= $year ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Location</label>
                            <select class="form-select" name="location_id" id="edit_location_id">
                                <option value="">All Locations</option>
                                <?php foreach ($locations as $loc_id => $loc_name): ?>
                                    <option value="<?= (int)$loc_id ?>"><?= htmlspecialchars($loc_name) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Publication Date & Time</label>
                            <input type="datetime-local" class="form-control" name="publish_date" id="edit_publish_date" required>
                        </div>
                        <div class="col-12">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="fee_check_enabled" id="edit_fee_enabled">
                                <label class="form-check-label" for="edit_fee_enabled">Hold results for students with fee dues</label>
                            </div>
                            <label class="form-label">Fees must be cleared up to</label>
                            <input type="month" class="form-control" name="fee_check_month" id="edit_fee_month">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>


    <script>
        $(document).ready(function() {
            // Initialize DataTable ONLY if data rows exist
            if ($('#resultsTable tbody tr').length > 0 &&
                !$('#resultsTable tbody tr td').hasClass('text-center')) {

                // Initialize DataTables only if resultArr is not empty
                $('#resultsTable').DataTable({
                    // paging: false,
                    "order": [] // Disable initial sorting
                    // other options...
                });
            }

            // Date validation for filter form
            $('#dateFilterForm').on('submit', function(e) {
                const startDate = new Date($('#start_date').val());
                const endDate = new Date($('#end_date').val());

                if (endDate < startDate) {
                    alert('Error: End date cannot be before start date!');
                    e.preventDefault();
                    return false;
                }
                return true;
            });

            // Prevent form resubmission on page refresh
            if (window.history.replaceState) {
                window.history.replaceState(null, null, window.location.href);
            }

            // Set minimum datetime for publication date to current time
            // const now = new Date();
            // now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
            // document.querySelector('input[name="publish_date"]').min = now.toISOString().slice(0, 16);

            // Toggle month field with the checkbox
            function bindToggle(chk, month) {
                const sync = () => {
                    month.disabled = !chk.checked;
                    if (!chk.checked) month.value = '';
                };
                chk.addEventListener('change', sync);
                sync();
            }
            bindToggle(document.getElementById('fee_check_enabled'), document.getElementById('fee_check_month'));
            bindToggle(document.getElementById('edit_fee_enabled'), document.getElementById('edit_fee_month'));

            // Suggest "month before publication month" when a publish date is picked
            $('input[name="publish_date"]').first().on('change', function() {
                const d = new Date(this.value);
                if (isNaN(d)) return;
                d.setDate(1);
                d.setMonth(d.getMonth() - 1);
                const el = document.getElementById('fee_check_month');
                if (!el.disabled && !el.value) el.value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
            });

            // Open edit modal (delegated, so it works with DataTables paging)
            $(document).on('click', '.edit-btn', function() {
                const b = this.dataset;
                $('#edit_id').val(b.id);
                $('#edit_exam_type').val(b.exam);
                $('#edit_academic_year').val(b.year);
                // data-location is 0 when the entry applies to all locations
                $('#edit_location_id').val(b.location && b.location !== '0' ? b.location : '');
                $('#edit_publish_date').val(b.publish);
                const chk = document.getElementById('edit_fee_enabled');
                chk.checked = b.feeEnabled === '1';
                chk.dispatchEvent(new Event('change'));
                $('#edit_fee_month').val(b.feeMonth);
                new bootstrap.Modal(document.getElementById('editModal')).show();
            });
        });
    </script>

</body>

</html>