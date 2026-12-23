<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
  $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
  header("Location: index.php");
  exit;
}
validation();

// Student export: who can export is set in the Access Panel (student_export.php); which fields, per role, on student_export_settings.php
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . '/student_export_util.php';
$canExport = MenuConfig::canAccessPage('student_export.php') && $filterstatus === 'Active';
$exportFields = $canExport ? sef_allowed($con, (string)$role) : [];
$canExportSettings = MenuConfig::canAccessPage('student_export_settings.php');

// Initialize variables
$module = $_POST['get_module'] ?? null;
$id = $_POST['get_id'] ?? null;
$category = $_POST['get_category'] ?? [];
$class = $_POST['get_class'] ?? [];
$stid = $_POST['get_stid'] ?? null;
$searchByIdOnly = isset($_POST['search_by_id_only']);
$selected_location = isset($_POST['get_location']) ? $_POST['get_location'] : '';

// Ensure category and class are arrays
if (!is_array($category) && !empty($category)) {
  $category = [$category];
} elseif (empty($category)) {
  $category = [];
}

if (!is_array($class) && !empty($class)) {
  $class = [$class];
} elseif (empty($class)) {
  $class = [];
}

// Initialize result array
$resultArr = [];

// Optional: normalize a legacy location NAME → ID (in case old bookmarks send a name)
if (!empty($selected_location) && !is_numeric($selected_location)) {
  $locRow = pg_fetch_assoc(pg_query_params(
    $con,
    "SELECT id FROM office_locations WHERE name = $1 LIMIT 1",
    [$selected_location]
  ));
  if ($locRow) {
    $selected_location = $locRow['id'];
  }
}

// Get locations from office_locations table for dropdown (id + name)
$locations_query = "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name";
$locations_result = pg_query($con, $locations_query);
$locations = [];
while ($row = pg_fetch_assoc($locations_result)) {
  $locations[] = [
    'id'   => $row['id'],
    'name' => $row['name']
  ];
}

// Build the query based on search type
$query = "";
$params = [];

if ($searchByIdOnly) {
  // Search by Student ID only
  if (!empty($stid)) {
    $query = "SELECT * FROM rssimyprofile_student WHERE student_id = $1";
    $params = [$stid];

    // Add location filter if selected (preferredbranch stores the location ID)
    if (!empty($selected_location)) {
      $query .= " AND preferredbranch = $" . (count($params) + 1);
      $params[] = $selected_location;
    }
  }
} else {
  // Normal search (requires module and status)
  if (!empty($module) && !empty($id)) {
    $query = "SELECT * FROM rssimyprofile_student 
                  WHERE filterstatus = $1 AND module = $2";
    $params = [$id, $module];

    $paramCount = 3; // Start counting from 3

    // Add location filter if selected (preferredbranch stores the location ID)
    if (!empty($selected_location)) {
      $query .= " AND preferredbranch = $$paramCount";
      $params[] = $selected_location;
      $paramCount++;
    }

    // Add category filter (supports multiple values)
    if (!empty($category)) {
      if (is_array($category)) {
        $placeholders = [];
        foreach ($category as $catItem) {
          $placeholders[] = "$$paramCount";
          $params[] = $catItem;
          $paramCount++;
        }
        $query .= " AND category IN (" . implode(',', $placeholders) . ")";
      } else {
        $query .= " AND category = $$paramCount";
        $params[] = $category;
        $paramCount++;
      }
    }

    // Add class filter (supports multiple values)
    if (!empty($class)) {
      if (is_array($class)) {
        $placeholders = [];
        foreach ($class as $classItem) {
          $placeholders[] = "$$paramCount";
          $params[] = $classItem;
          $paramCount++;
        }
        $query .= " AND class IN (" . implode(',', $placeholders) . ")";
      } else {
        $query .= " AND class = $$paramCount";
        $params[] = $class;
        $paramCount++;
      }
    }

    $query .= " ORDER BY category ASC, class ASC, studentname ASC";
  }
}

// Execute the query if we have a valid query string
if (!empty($query)) {
  $result = pg_query_params($con, $query, $params);
  $resultArr = $result ? pg_fetch_all($result) : [];
}

// Function to check form availability for a student (defined once)
function getStudentForms($student_id, $con)
{
  $query1A = "SELECT file_path, application_number, submitted_at 
                FROM student_applications 
                WHERE student_id = $1 
                AND document_type = 'Form 1A' 
                AND status = 'submitted' 
                ORDER BY submitted_at DESC LIMIT 1";
  $result1A = pg_query_params($con, $query1A, array($student_id));
  $form1A = pg_fetch_assoc($result1A);

  $query1B = "SELECT file_path, application_number, submitted_at 
                FROM student_applications 
                WHERE student_id = $1 
                AND document_type = 'Form 1B' 
                AND status = 'submitted' 
                ORDER BY submitted_at DESC LIMIT 1";
  $result1B = pg_query_params($con, $query1B, array($student_id));
  $form1B = pg_fetch_assoc($result1B);

  return [
    'form_1a' => $form1A,
    'form_1b' => $form1B
  ];
}

// Add form status to each student
if (!empty($resultArr)) {
  foreach ($resultArr as &$student) {
    $formStatus = getStudentForms($student['student_id'], $con);
    $student['form_1a_available'] = $formStatus['form_1a'] ? true : false;
    $student['form_1a_file_path'] = $formStatus['form_1a']['file_path'] ?? null;
    $student['form_1a_app_number'] = $formStatus['form_1a']['application_number'] ?? null;
    $student['form_1b_available'] = $formStatus['form_1b'] ? true : false;
    $student['form_1b_file_path'] = $formStatus['form_1b']['file_path'] ?? null;
    $student['form_1b_app_number'] = $formStatus['form_1b']['application_number'] ?? null;
  }
  unset($student);
}

// Calculate dashboard statistics
$totalStudents = count($resultArr);
$maleCount = 0;
$femaleCount = 0;
$binaryCount = 0;

$ageBands = [
  '0-5' => 0,
  '6-10' => 0,
  '11-15' => 0,
  '16-20' => 0,
  '21+' => 0
];

$casteStats = [
  'SC' => 0,
  'ST' => 0,
  'OBC' => 0,
  'General' => 0,
  'Not Declared' => 0
];

$aadharStats = [
  'Available' => 0,
  'Not Available' => 0
];

foreach ($resultArr as $student) {
  $gender = strtolower($student['gender'] ?? '');
  if ($gender === 'male') $maleCount++;
  elseif ($gender === 'female') $femaleCount++;
  else $binaryCount++;

  if (!empty($student['dateofbirth'])) {
    $birthDate = new DateTime($student['dateofbirth']);
    $today = new DateTime();
    $age = $today->diff($birthDate)->y;

    if ($age <= 5) $ageBands['0-5']++;
    elseif ($age <= 10) $ageBands['6-10']++;
    elseif ($age <= 15) $ageBands['11-15']++;
    elseif ($age <= 20) $ageBands['16-20']++;
    else $ageBands['21+']++;
  }

  $caste = $student['caste'] ?? 'Not Declared';
  if (array_key_exists($caste, $casteStats)) {
    $casteStats[$caste]++;
  } else {
    $casteStats['Not Declared']++;
  }

  $aadhar = $student['aadhar_available'] ?? '';
  if (strtolower($aadhar) === 'yes') {
    $aadharStats['Available']++;
  } else {
    $aadharStats['Not Available']++;
  }
}
?>
<?php
function formatContact($role, $contact)
{
  return ($role == 'Admin' || $role == 'Offline Manager') ? $contact : "xxxxxx" . substr($contact, 6);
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
  <script src="https://kit.fontawesome.com/58c4cdb942.js" crossorigin="anonymous"></script>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

  <!-- Template Main CSS File -->
  <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

  <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
  <script>
    glowCookies.start('en', {
      analytics: 'G-S25QWTFJ2S',
      policyLink: 'https://www.rssi.in/disclaimer'
    });
  </script>
  <style>
    @media (max-width:767px) {
      td {
        width: 100%
      }
    }

    td {
      white-space: -o-pre-wrap;
      word-wrap: break-word;
      white-space: pre-wrap;
      white-space: -moz-pre-wrap;
      white-space: -pre-wrap;
    }

    @media (min-width:767px) {
      .left {
        margin-left: 2%;
      }
    }

    @media (max-width:767px) {

      #cw,
      #cw1 {
        width: 100% !important;
      }
    }

    #cw {
      width: 7%;
    }

    #cw1 {
      width: 20%;
    }

    #passwordHelpBlock {
      display: block;
    }

    .input-help {
      vertical-align: top;
      display: inline-block;
    }

    /* Dashboard Styles */
    .dashboard-card {
      border-radius: 10px;
      box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
      margin-bottom: 20px;
      background: white;
      overflow: hidden;
    }

    .dashboard-card-header {
      background-color: #f8f9fa;
      padding: 15px 20px;
      border-bottom: 1px solid #e9ecef;
      font-weight: 600;
    }

    .dashboard-card-body {
      padding: 20px;
    }

    .stat-number {
      font-size: 2rem;
      font-weight: bold;
      color: #3b7ddd;
    }

    .stat-label {
      font-size: 0.9rem;
      color: #6c757d;
    }

    .gender-badge {
      display: inline-block;
      padding: 5px 10px;
      border-radius: 15px;
      margin: 5px;
      font-size: 0.85rem;
    }

    .age-band-item,
    .caste-item,
    .aadhar-item {
      display: flex;
      justify-content: space-between;
      padding: 8px 0;
      border-bottom: 1px solid #f1f1f1;
    }

    .age-band-item:last-child,
    .caste-item:last-child,
    .aadhar-item:last-child {
      border-bottom: none;
    }

    .progress {
      height: 8px;
      margin-top: 5px;
    }
  </style>
  <!-- CSS Library Files -->
  <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
  <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
  <!-- JavaScript Library Files -->
  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
  <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

  <script>
    $(document).ready(function() {
      // Student ID
      $('#get_stid').select2({
        ajax: {
          url: 'fetch_students.php',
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
          },
          cache: true
        },
        minimumInputLength: 2,
        placeholder: 'Select student',
        allowClear: true,
        width: '100%'
      });

      // Category (multi-select, AJAX)
      $('#get_category').select2({
        ajax: {
          url: 'fetch_category.php',
          dataType: 'json',
          delay: 250,
          data: function(params) {
            return {
              q: params.term || ''
            };
          },
          processResults: function(data) {
            return {
              results: data.results || []
            };
          },
          cache: true
        },
        minimumInputLength: 0,
        placeholder: 'Search category(ies)',
        allowClear: true,
        width: '250px',
        multiple: true
      });

      // Class (multi-select, AJAX)
      $('#get_class').select2({
        ajax: {
          url: 'fetch_class.php',
          dataType: 'json',
          delay: 250,
          data: function(params) {
            return {
              q: params.term || ''
            };
          },
          processResults: function(data) {
            return {
              results: data.results || []
            };
          },
          cache: true
        },
        minimumInputLength: 0,
        placeholder: 'Search class(es)',
        allowClear: true,
        width: '250px',
        multiple: true
      });
    });
  </script>
</head>

<body>
  <?php include 'inactive_session_expire_check.php'; ?>
  <?php include 'includes/header.php'; ?>

  <main id="main" class="main">

    <div class="pagetitle">
      <h1><?php echo getPageTitle(); ?></h1>
      <?php echo generateDynamicBreadcrumb(); ?>
    </div><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row">

        <!-- Reports -->
        <div class="col-12">
          <div class="card">

            <div class="card-body">
              <br>
              <div class="row">
                <div class="row">
                  <div class="col" style="display:inline-block; width:50%;">
                    Record count:&nbsp;<?php echo count($resultArr); ?>
                  </div>

                  <?php if ($canExport || $role === 'Admin' || $role === 'Offline Manager') { ?>
                    <div class="col" style="display:inline-block; width:47%; text-align:right;">

                      <?php if ($canExport) { ?>
                        <button type="button" id="export" title="Export students (choose the fields)" data-bs-toggle="modal" data-bs-target="#studentExportModal"
                          style="background:none;border:none;padding:0;outline:none;">
                          <i class="bi bi-file-earmark-excel" style="font-size:large;"></i>
                        </button>
                      <?php } ?>

                    <?php if ($role === 'Admin' || $role === 'Offline Manager') { ?>
                      <span style="margin: 0 6px;">|</span>

                      <a href="sps.php" title="Sync class and plan with active plan">
                        Sync Profile with Active Plan
                      </a>
                    <?php } ?>

                    </div>
                  <?php } ?>
                </div>

                <div class="accordion mt-3 mb-3" id="accordionExample">
                  <div class="accordion-item">
                    <h2 class="accordion-header" id="headingOne">
                      <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#collapseOne" aria-expanded="false" aria-controls="collapseOne">
                        Student Insights
                      </button>
                    </h2>
                    <div id="collapseOne" class="accordion-collapse collapse" aria-labelledby="headingOne" data-bs-parent="#accordionExample">
                      <div class="accordion-body">
                        <div class="col-12">
                          <div class="row">
                            <div class="col-md-6 col-lg-3">
                              <div class="dashboard-card">
                                <div class="dashboard-card-header">
                                  Student Overview
                                </div>
                                <div class="dashboard-card-body text-center">
                                  <div class="stat-number"><?php echo $totalStudents; ?></div>
                                  <div class="stat-label">Total Students</div>
                                  <div class="mt-3">
                                    <span class="gender-badge text-bg-primary">M: <?php echo $maleCount; ?></span>
                                    <span class="gender-badge text-bg-danger">F: <?php echo $femaleCount; ?></span>
                                    <span class="gender-badge text-bg-secondary">Other: <?php echo $binaryCount; ?></span>
                                  </div>
                                </div>
                              </div>
                            </div>

                            <div class="col-md-6 col-lg-3">
                              <div class="dashboard-card">
                                <div class="dashboard-card-header">
                                  Age Distribution
                                </div>
                                <div class="dashboard-card-body">
                                  <?php foreach ($ageBands as $band => $count):
                                    $percentage = $totalStudents > 0 ? round(($count / $totalStudents) * 100) : 0;
                                  ?>
                                    <div class="age-band-item">
                                      <span><?php echo $band; ?> yrs</span>
                                      <span><?php echo $count; ?></span>
                                    </div>
                                    <div class="progress">
                                      <div class="progress-bar" role="progressbar" style="width: <?php echo $percentage; ?>%"
                                        aria-valuenow="<?php echo $percentage; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                  <?php endforeach; ?>
                                </div>
                              </div>
                            </div>

                            <div class="col-md-6 col-lg-3">
                              <div class="dashboard-card">
                                <div class="dashboard-card-header">
                                  Caste Distribution
                                </div>
                                <div class="dashboard-card-body">
                                  <?php foreach ($casteStats as $caste => $count):
                                    $percentage = $totalStudents > 0 ? round(($count / $totalStudents) * 100) : 0;
                                  ?>
                                    <div class="caste-item">
                                      <span><?php echo $caste; ?></span>
                                      <span><?php echo $count; ?></span>
                                    </div>
                                    <div class="progress">
                                      <div class="progress-bar bg-success" role="progressbar" style="width: <?php echo $percentage; ?>%"
                                        aria-valuenow="<?php echo $percentage; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                  <?php endforeach; ?>
                                </div>
                              </div>
                            </div>

                            <div class="col-md-6 col-lg-3">
                              <div class="dashboard-card">
                                <div class="dashboard-card-header">
                                  Aadhar Status
                                </div>
                                <div class="dashboard-card-body">
                                  <?php foreach ($aadharStats as $status => $count):
                                    $percentage = $totalStudents > 0 ? round(($count / $totalStudents) * 100) : 0;
                                  ?>
                                    <div class="aadhar-item">
                                      <span><?php echo $status; ?></span>
                                      <span><?php echo $count; ?></span>
                                    </div>
                                    <div class="progress">
                                      <div class="progress-bar bg-info" role="progressbar" style="width: <?php echo $percentage; ?>%"
                                        aria-valuenow="<?php echo $percentage; ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                  <?php endforeach; ?>
                                </div>
                              </div>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <form action="" method="POST" id="searchForm">
                <div class="form-group d-flex flex-wrap align-items-end gap-3">
                  <input type="hidden" name="form-type" value="search">

                  <!-- Module -->
                  <div class="d-flex flex-column" style="width: max-content;">
                    <select name="get_module" id="get_module" class="form-select" required>
                      <?php if ($module == null) { ?>
                        <option value="" disabled selected hidden>Select Module</option>
                      <?php } else { ?>
                        <option value="<?php echo $module ?>" hidden selected><?php echo $module ?></option>
                      <?php } ?>
                      <option value="National">National</option>
                      <option value="State">State</option>
                    </select>
                    <small class="form-text text-muted">Module<span style="color:red">*</span></small>
                  </div>

                  <!-- Status -->
                  <div class="d-flex flex-column" style="width: max-content;">
                    <select name="get_id" id="get_id" class="form-select" required>
                      <?php if ($id == null) { ?>
                        <option value="" disabled selected hidden>Select Status</option>
                      <?php } else { ?>
                        <option value="<?php echo $id ?>" hidden selected><?php echo $id ?></option>
                      <?php } ?>
                      <option value="Active">Active</option>
                      <option value="Inactive">Inactive</option>
                    </select>
                    <small class="form-text text-muted">Status<span style="color:red">*</span></small>
                  </div>

                  <!-- Category (multi-select, AJAX-loaded) -->
                  <div class="d-flex flex-column" style="width: max-content;">
                    <select name="get_category[]" id="get_category" class="form-select" multiple>
                      <?php
                      foreach ((array)$category as $cat) {
                        if ($cat === '') continue;
                        echo '<option value="' . htmlspecialchars($cat) . '" selected>' . htmlspecialchars($cat) . '</option>';
                      }
                      ?>
                    </select>
                    <small class="form-text text-muted">Category</small>
                  </div>

                  <!-- Class (multi-select, AJAX-loaded) -->
                  <div class="d-flex flex-column" style="width: max-content;">
                    <select name="get_class[]" id="get_class" class="form-select" multiple>
                      <?php
                      foreach ((array)$class as $cls) {
                        if ($cls === '') continue;
                        echo '<option value="' . htmlspecialchars($cls) . '" selected>' . htmlspecialchars($cls) . '</option>';
                      }
                      ?>
                    </select>
                    <small class="form-text text-muted">Class</small>
                  </div>

                  <!-- Location Filter (value = ID, label = name) -->
                  <div class="d-flex flex-column" style="width: max-content;">
                    <select name="get_location" id="get_location" class="form-select">
                      <option value="">All Locations</option>
                      <?php foreach ($locations as $location): ?>
                        <option value="<?= (int)$location['id'] ?>" <?= ((int)$location['id'] === (int)$selected_location) ? 'selected' : '' ?>>
                          <?= htmlspecialchars($location['name']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <small class="form-text text-muted">Location</small>
                  </div>

                  <!-- Student ID -->
                  <div class="col-md-3 col-lg-2">
                    <div class="form-group">
                      <select class="form-select" id="get_stid" name="get_stid" required>
                        <?php if (!empty($stid)): ?>
                          <option value="<?= $stid ?>" selected><?= $stid ?></option>
                        <?php endif; ?>
                      </select>
                      <small class="form-text text-muted">Student ID<span id="stid-required" style="color:red; display:none">*</span></small>
                    </div>
                  </div>

                  <div class="d-flex flex-column">
                    <button type="submit" name="search_by_id" class="btn btn-success btn-sm" style="outline: none;">
                      <i class="bi bi-search"></i>&nbsp;Search
                    </button>
                  </div>
                </div>

                <div id="filter-checks" class="mt-2">
                  <input type="checkbox" name="search_by_id_only" id="search_by_id_only" class="form-check-input" value="1"
                    <?= isset($_POST['search_by_id_only']) ? 'checked' : '' ?> />
                  <label for="search_by_id_only" style="font-weight: 400;">Search by Student ID only</label>
                </div>
              </form>

              <div class="table-responsive mt-3">
                <table class="table" id="table-id">
                  <thead>
                    <tr>
                      <th id="cw">Photo</th>
                      <th>Student ID</th>
                      <th>Student Name</th>
                      <th>Gender</th>
                      <th>Age</th>
                      <th>DOA</th>
                      <th>DOT</th>
                      <th>Aadhar</th>
                      <th>Class</th>
                      <th>School</th>
                      <th>Contact</th>
                      <th>Status</th>
                      <th>Plan</th>
                      <th>Form 1A</th>
                      <th>Form 1B</th>
                      <th></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (sizeof($resultArr) > 0) :
                      foreach ($resultArr as $array) :
                        $contact = formatContact($role, $array['contact']);
                    ?>
                        <tr>
                          <td><img src="<?php echo (($array['photourl'] !== null && $array['photourl'] !== '') ? $array['photourl'] : 'https://res.cloudinary.com/hs4stt5kg/image/upload/v1609410219/faculties/blank.jpg'); ?>" width="50"></td>
                          <td style="white-space: unset;"><?php echo $array['student_id']; ?></td>
                          <td style="white-space: unset;"><?php echo $array['studentname']; ?></td>
                          <td style="white-space: unset;"><?php echo $array['gender']; ?></td>
                          <td style="white-space: unset;"><?php echo (new DateTime($array['dateofbirth']))->diff(new DateTime())->y ?></td>
                          <td style="white-space: unset;"><?php echo date('d/m/Y', strtotime($array['doa'])); ?></td>
                          <td style="white-space: unset;"><?php echo (empty($array['effectivefrom']) ? NULL : date('d/m/Y', strtotime($array['effectivefrom']))); ?></td>
                          <td style="white-space: unset;"><?php echo $array['aadhar_available']; ?></td>
                          <td style="white-space: unset;"><?php echo $array['class'] . '/' . $array['category']; ?></td>
                          <td style="white-space: unset;"><?php echo $array['nameoftheschool']; ?></td>
                          <td style="white-space: unset;">
                            <?php echo $contact . (isset($array['emailaddress']) ? '<br>' . $array['emailaddress'] : ''); ?><br>
                            <?php
                            echo $array['emergency_contact_number'];
                            if (!empty($array['alternate_number'])) {
                              echo ", " . $array['alternate_number'];
                            }
                            ?>
                          </td>
                          <td style="white-space: unset"><?php echo $array['filterstatus']; ?></td>
                          <td style="white-space: unset"><?php echo $array['type_of_admission']; ?></td>
                          <td style="white-space: unset;">
                            <?php if ($array['form_1a_available']): ?>
                              <a href="<?= htmlspecialchars($array['form_1a_file_path']) ?>" target="_blank">
                                Yes
                              </a>
                              <?php if ($array['form_1a_app_number']): ?>
                                <br><small class="text-muted">App #: <?= htmlspecialchars($array['form_1a_app_number']) ?></small>
                              <?php endif; ?>
                            <?php else: ?>
                              <span class="text-muted">No</span>
                            <?php endif; ?>
                          </td>
                          <td style="white-space: unset;">
                            <?php
                            $showForm1B = !($array['category'] == 'LG1' || !empty($array['nameoftheschool']));
                            if ($showForm1B):
                            ?>
                              <?php if ($array['form_1b_available']): ?>
                                <a href="<?= htmlspecialchars($array['form_1b_file_path']) ?>" target="_blank">
                                  Yes
                                </a>
                                <?php if ($array['form_1b_app_number']): ?>
                                  <br><small class="text-muted">App #: <?= htmlspecialchars($array['form_1b_app_number']) ?></small>
                                <?php endif; ?>
                              <?php else: ?>
                                <span class="text-muted">No</span>
                              <?php endif; ?>
                            <?php else: ?>
                              <!-- N/A -->
                            <?php endif; ?>
                          </td>
                          <td style="white-space: unset"><a href="admission_admin.php?student_id=<?php echo $array['student_id']; ?> ">Edit Profile</a>&nbsp;|&nbsp;
                            <a href="javascript:void(0)"
                              onclick="showDetails('<?php echo $array['student_id']; ?>')"
                              data-bs-toggle="modal"
                              data-bs-target="#exampleModal">misc.</a>
                          </td>
                        </tr>
                      <?php
                      endforeach;
                    elseif ($module == "" && $stid == "") :
                      ?>
                      <tr>
                        <td colspan="17">Please select a Module and Status from the dropdown menus to view the results.</td>
                      </tr>
                    <?php
                    elseif (sizeof($resultArr) == 0 && $stid == "") :
                    ?>
                      <?php
                      $filters = array();

                      if (!empty($module)) {
                        $filters[] = trim($module);
                      }
                      if (!empty($id)) {
                        $filters[] = trim($id);
                      }
                      if (!empty($category)) {
                        $filters[] = is_array($category) ? trim(implode(', ', $category)) : trim($category);
                      }
                      if (!empty($class)) {
                        $filters[] = is_array($class) ? trim(implode(', ', $class)) : trim($class);
                      }
                      if (!empty($selected_location)) {
                        // Resolve location id to name for the message
                        $locName = '';
                        foreach ($locations as $loc) {
                          if ((int)$loc['id'] === (int)$selected_location) {
                            $locName = $loc['name'];
                            break;
                          }
                        }
                        $filters[] = $locName !== '' ? trim($locName) : trim($selected_location);
                      }

                      $filterMessage = '';
                      if (!empty($filters)) {
                        $last = array_pop($filters);
                        if (!empty($filters)) {
                          $filterMessage = implode(', ', $filters) . ' and ' . $last;
                        } else {
                          $filterMessage = $last;
                        }
                      }
                      ?>

                      <tr>
                        <td colspan="17">No record found for <?php echo $filterMessage; ?></td>
                      </tr>

                    <?php
                    elseif (sizeof($resultArr) == 0 && $stid != "") :
                    ?>
                      <tr>
                        <td colspan="17">No record found for <?php echo $stid; ?></td>
                      </tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>

              <!-- Modal -->
              <div class="modal fade" id="exampleModal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                  <div class="modal-content">
                    <div class="modal-header">
                      <h1 class="modal-title fs-5" id="exampleModalLabel">Student Details</h1>
                      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                      <div class="d-flex align-items-center">
                        <img id="profileimage" src="#" class="rounded-circle me-2" width="50" height="50" />
                        <div>
                          <b><span class="studentname"></span>&nbsp;(<span class="student_id"></span>)</b>
                          <span id="status" class="badge"></span>
                        </div>
                      </div>
                      <br>
                      <p>Subject: <span class="nameofthesubjects"></span></p>
                      <p>Remarks: <span class="remarks"></span></p>
                    </div>
                    <div class="modal-footer">
                      <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </main><!-- End #main -->

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

  <!-- Vendor JS Files -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

  <!-- Template Main JS File -->
  <script src="../assets_new/js/main.js"></script>

  <script>
    document.addEventListener('DOMContentLoaded', function() {
      const searchForm = document.getElementById('searchForm');
      const idOnlyCheckbox = document.getElementById('search_by_id_only');
      const stidField = document.getElementById('get_stid');
      const stidRequired = document.getElementById('stid-required');

      function toggleFields() {
        const idOnly = idOnlyCheckbox.checked;

        document.getElementById("get_module").disabled = idOnly;
        document.getElementById("get_id").disabled = idOnly;
        document.getElementById("get_category").disabled = idOnly;
        document.getElementById("get_class").disabled = idOnly;
        document.getElementById("get_location").disabled = idOnly;
        stidField.disabled = !idOnly;
        stidRequired.style.display = idOnly ? 'inline' : 'none';

        document.getElementById("get_module").required = !idOnly;
        document.getElementById("get_id").required = !idOnly;
        stidField.required = idOnly;
      }

      toggleFields();
      idOnlyCheckbox.addEventListener('change', toggleFields);

      searchForm.addEventListener('submit', function(e) {
        if (idOnlyCheckbox.checked && !stidField.value.trim()) {
          e.preventDefault();
          alert('Please enter a Student ID when searching by ID');
          stidField.focus();
        }
      });
    });
  </script>
  <script>
    var data = <?php echo json_encode($resultArr) ?>;

    function showDetails(id) {
      var mydata = data.find(item => item["student_id"] == id);
      if (!mydata) return;

      var modal = document.getElementById("exampleModal");

      modal.querySelector(".studentname").textContent = mydata["studentname"];
      modal.querySelector(".student_id").textContent = mydata["student_id"];
      modal.querySelector(".nameofthesubjects").textContent = mydata["nameofthesubjects"];
      modal.querySelector(".remarks").textContent = mydata["remarks"];

      var profileimage = document.getElementById("profileimage");
      profileimage.src = mydata["photourl"] || "#";

      var status = document.getElementById("status");
      status.textContent = mydata["filterstatus"];
      status.className = "badge " + (mydata["filterstatus"] === "Active" ? "bg-success" : "bg-danger");
    }
  </script>
  <script>
    $(document).ready(function() {
      <?php if (!empty($resultArr)) : ?>
        $('#table-id').DataTable({
          paging: false,
          columnDefs: [{
            orderable: false,
            targets: [0, 15]
          }]
        });
      <?php endif; ?>
    });
  </script>
  <?php if ($canExport) {
    $expGroups = [];
    foreach ($exportFields as $k => $f) $expGroups[$f['group']][$k] = $f;
  ?>
    <!-- Student export: pick the fields (student_export.php) -->
    <div class="modal fade" id="studentExportModal" tabindex="-1" aria-labelledby="studentExportTitle" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="POST" action="student_export.php" target="_blank" class="modal-content" id="studentExportForm">
          <div class="modal-header">
            <div>
              <h5 class="modal-title" id="studentExportTitle">Export students</h5>
              <div class="small text-muted"><?= count($resultArr ?: []) ?> student(s) from the current search &middot; CSV file</div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <input type="hidden" name="get_module" value="<?= htmlspecialchars($module ?? '') ?>">
            <input type="hidden" name="get_id" value="<?= htmlspecialchars($id ?? '') ?>">
            <input type="hidden" name="get_category" value="<?= is_array($category) ? htmlspecialchars(implode(',', $category)) : htmlspecialchars($category ?? '') ?>">
            <input type="hidden" name="get_class" value="<?= is_array($class) ? htmlspecialchars(implode(',', $class)) : htmlspecialchars($class ?? '') ?>">
            <input type="hidden" name="get_stid" value="<?= htmlspecialchars($stid ?? '') ?>">
            <input type="hidden" name="search_by_id_only" value="<?= $searchByIdOnly ? '1' : '0' ?>">
            <input type="hidden" name="get_location" value="<?= htmlspecialchars($selected_location ?? '') ?>">

            <?php if (!$exportFields) { ?>
              <div class="alert alert-warning mb-0">No export fields are set up for your role (<?= htmlspecialchars($role) ?>). Please contact the Admin.</div>
            <?php } elseif (empty($resultArr)) { ?>
              <div class="alert alert-info mb-0">Search for students first. The export uses the same filters as the list.</div>
            <?php } else { ?>
              <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                <span class="small">Choose the fields to include:</span>
                <a href="#" class="small" data-exp-all="1">Select all</a>
                <a href="#" class="small" data-exp-all="0">Clear all</a>
                <span class="small text-muted ms-auto" id="expCount"></span>
              </div>
              <div class="row g-3">
                <?php foreach ($expGroups as $g => $list) { ?>
                  <div class="col-md-6">
                    <div class="border rounded p-2 h-100">
                      <div class="d-flex justify-content-between align-items-center mb-1">
                        <strong class="small text-uppercase" style="letter-spacing:.05em"><?= htmlspecialchars($g) ?></strong>
                        <a href="#" class="small exp-group" data-group="<?= htmlspecialchars($g) ?>">all / none</a>
                      </div>
                      <?php foreach ($list as $k => $f) { ?>
                        <div class="form-check">
                          <input class="form-check-input exp-field" type="checkbox" name="fields[]" value="<?= htmlspecialchars($k) ?>" id="exp_<?= htmlspecialchars($k) ?>" data-group="<?= htmlspecialchars($g) ?>">
                          <label class="form-check-label small" for="exp_<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($f['label']) ?>
                            <?php if ($f['masked']) { ?><span class="badge bg-light text-dark border" title="Only the last 4 characters are exported">masked</span><?php } ?>
                          </label>
                        </div>
                      <?php } ?>
                    </div>
                  </div>
                <?php } ?>
              </div>
              <div class="alert alert-danger small mt-3 mb-0 d-none" id="expErr">Please select at least one field.</div>
            <?php } ?>
          </div>
          <div class="modal-footer">
            <?php if ($canExportSettings) { ?><a href="student_export_settings.php" class="btn btn-link me-auto"><i class="bi bi-gear"></i> Manage export fields</a><?php } ?>
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary" id="expSubmit" <?= ($exportFields && !empty($resultArr)) ? '' : 'disabled' ?>><i class="bi bi-download"></i> Download CSV</button>
          </div>
        </form>
      </div>
    </div>
    <script>
      (function() {
        const form = document.getElementById('studentExportForm');
        if (!form) return;
        const key = 'studentExportFields_<?= preg_replace('/[^A-Za-z0-9]/', '', (string)$role) ?>';
        const boxes = () => Array.from(form.querySelectorAll('.exp-field'));
        const count = () => {
          const n = boxes().filter(b => b.checked).length, c = document.getElementById('expCount');
          if (c) c.textContent = n + ' of ' + boxes().length + ' fields selected';
        };
        // last selection on this browser, otherwise everything except the photo URL
        let saved = null;
        try { saved = JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) {}
        boxes().forEach(b => b.checked = Array.isArray(saved) ? saved.includes(b.value) : b.value !== 'photourl');
        count();
        form.addEventListener('change', count);
        form.addEventListener('click', e => {
          const all = e.target.closest('[data-exp-all]'), grp = e.target.closest('.exp-group');
          if (all) { e.preventDefault(); boxes().forEach(b => b.checked = all.dataset.expAll === '1'); count(); }
          if (grp) {
            e.preventDefault();
            const list = boxes().filter(b => b.dataset.group === grp.dataset.group);
            const on = !list.every(b => b.checked);
            list.forEach(b => b.checked = on);
            count();
          }
        });
        form.addEventListener('submit', e => {
          const picked = boxes().filter(b => b.checked).map(b => b.value);
          if (!picked.length) { e.preventDefault(); document.getElementById('expErr').classList.remove('d-none'); return; }
          document.getElementById('expErr').classList.add('d-none');
          try { localStorage.setItem(key, JSON.stringify(picked)); } catch (e2) {}
          setTimeout(() => bootstrap.Modal.getOrCreateInstance(document.getElementById('studentExportModal')).hide(), 300);
        });
      })();
    </script>
  <?php } ?>
</body>

</html>