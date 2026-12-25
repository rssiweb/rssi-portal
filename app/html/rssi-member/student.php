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

// Latest submitted Form 1A / 1B for every student in the list (one query instead of two per student)
if (!empty($resultArr)) {
  $ids = array_column($resultArr, 'student_id');
  $forms = [];
  $fr = pg_query_params($con, "SELECT DISTINCT ON (student_id, document_type) student_id, document_type, file_path, application_number
      FROM student_applications
      WHERE student_id = ANY($1::text[]) AND document_type IN ('Form 1A', 'Form 1B') AND status = 'submitted'
      ORDER BY student_id, document_type, submitted_at DESC", ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"', $ids)) . '}']);
  while ($fr && ($r = pg_fetch_assoc($fr))) $forms[$r['student_id']][$r['document_type']] = $r;
  foreach ($resultArr as &$student) {
    $a1 = $forms[$student['student_id']]['Form 1A'] ?? null;
    $b1 = $forms[$student['student_id']]['Form 1B'] ?? null;
    $student['form_1a_available'] = (bool)$a1;
    $student['form_1a_file_path'] = $a1['file_path'] ?? null;
    $student['form_1a_app_number'] = $a1['application_number'] ?? null;
    $student['form_1b_available'] = (bool)$b1;
    $student['form_1b_file_path'] = $b1['file_path'] ?? null;
    $student['form_1b_app_number'] = $b1['application_number'] ?? null;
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
  $contact = (string)($contact ?? '');
  if ($contact === '') return '';
  return ($role == 'Admin' || $role == 'Offline Manager') ? $contact : "xxxxxx" . substr($contact, 6);
}
?>
<?php
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isManager = ($role == 'Admin' || $role == 'Offline Manager');
$searched = !empty($query);
$locName = '';
foreach ($locations as $loc) if ((string)$loc['id'] === (string)$selected_location) $locName = $loc['name'];
$pct = fn($n) => $totalStudents > 0 ? round($n / $totalStudents * 100) : 0;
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
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
  <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
  <script>
    glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
  </script>
  <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
  <style>
    .sl-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px 18px; margin-bottom: 14px; }
    .sl-filters { display: grid; grid-template-columns: 130px 130px repeat(2, minmax(150px, 1fr)) 160px minmax(180px, 1.2fr) auto; gap: 10px; align-items: start; }
    @media (max-width: 1399px) { .sl-filters { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 767px) { .sl-filters { grid-template-columns: 1fr; } }
    .sl-filters .form-label { font-size: .74rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; text-transform: uppercase; letter-spacing: .03em; }
    .sl-filters .req { color: #dc2626; }
    .sl-filters .btn { margin-top: 21px; white-space: nowrap; }
    .sl-filters [disabled] + .select2-container, .sl-filters select[disabled] { opacity: .55; }
    .select2-container .select2-selection--single, .select2-container--default .select2-selection--multiple { min-height: 31px; border: 1px solid #dee2e6; border-radius: 8px; }
    .select2-container .select2-selection--single { height: 31px; }
    .select2-container--default .select2-selection--single .select2-selection__rendered { line-height: 29px; font-size: .875rem; }
    .select2-container--default .select2-selection--single .select2-selection__arrow { height: 29px; }
    .select2-container--default .select2-selection--multiple .select2-selection__choice { background: var(--rm-brand-soft); border: 0; color: #1d4ab0; border-radius: 6px; font-size: .8rem; }
    .select2-container .select2-search--inline .select2-search__field { margin-top: 4px; font-size: .85rem; }
    .sl-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
    .sl-bar .count { font-weight: 650; }
    .sl-ins { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 14px; }
    @media (max-width: 991px) { .sl-ins { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    .sl-ins .rm-stat .row-i { display: flex; justify-content: space-between; font-size: .84rem; margin-top: 6px; }
    .sl-ins .bar { height: 5px; border-radius: 99px; background: #eef1f5; overflow: hidden; margin-top: 3px; }
    .sl-ins .bar i { display: block; height: 100%; background: #9fb8ef; border-radius: 99px; }
    .sl-t { width: 100%; border-collapse: collapse; font-size: .88rem; }
    .sl-t th { color: var(--rm-sub); font-weight: 600; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
    .sl-t th[data-k] { cursor: pointer; user-select: none; }
    .sl-t th[data-k]:hover { color: var(--rm-ink); }
    .sl-t td { padding: 10px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
    .sl-t tbody tr:hover td { background: #fafbfd; }
    .sl-who { display: flex; gap: 10px; align-items: center; min-width: 200px; }
    .sl-who img, .sl-who .ph { width: 38px; height: 38px; border-radius: 50%; object-fit: cover; flex: none; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .8rem; display: flex; align-items: center; justify-content: center; }
    .sl-who b { font-weight: 600; color: var(--rm-ink); display: block; }
    .sl-forms { display: flex; gap: 4px; flex-wrap: wrap; }
    .sl-form { font-size: .72rem; font-weight: 600; border-radius: 6px; padding: 1px 7px; text-decoration: none; white-space: nowrap; }
    .sl-form.yes { background: var(--rm-ok-soft); color: var(--rm-ok); }
    .sl-form.no { background: #f1f3f4; color: #80868b; }
    .sl-acts { display: flex; gap: 4px; justify-content: flex-end; }
    .sl-icon { width: 32px; height: 31px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
    .sl-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
  </style>
  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
</head>

<body class="rm">
  <?php include 'inactive_session_expire_check.php'; ?>
  <?php include 'includes/header.php'; ?>

  <main id="main" class="main">
    <div class="pagetitle">
      <h1><?php echo getPageTitle(); ?></h1>
      <?php echo generateDynamicBreadcrumb(); ?>
    </div>

    <section class="section">
      <!-- Filters (same field names as before, so export and bookmarks keep working) -->
      <form action="" method="POST" id="searchForm" class="sl-card">
        <input type="hidden" name="form-type" value="search">
        <div class="sl-filters">
          <div>
            <label class="form-label" for="get_module">Module <span class="req">*</span></label>
            <select name="get_module" id="get_module" class="form-select form-select-sm" required>
              <option value="" <?= $module ? '' : 'selected' ?> disabled hidden>Choose…</option>
              <?php foreach (['National', 'State'] as $o): ?><option value="<?= $o ?>" <?= $module === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="form-label" for="get_id">Status <span class="req">*</span></label>
            <select name="get_id" id="get_id" class="form-select form-select-sm" required>
              <option value="" <?= $id ? '' : 'selected' ?> disabled hidden>Choose…</option>
              <?php foreach (['Active', 'Inactive'] as $o): ?><option value="<?= $o ?>" <?= $id === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="form-label" for="get_category">Category</label>
            <select name="get_category[]" id="get_category" class="form-select" multiple>
              <?php foreach ((array)$category as $cat) if ($cat !== '') echo '<option value="' . $h($cat) . '" selected>' . $h($cat) . '</option>'; ?>
            </select>
          </div>
          <div>
            <label class="form-label" for="get_class">Class</label>
            <select name="get_class[]" id="get_class" class="form-select" multiple>
              <?php foreach ((array)$class as $cls) if ($cls !== '') echo '<option value="' . $h($cls) . '" selected>' . $h($cls) . '</option>'; ?>
            </select>
          </div>
          <div>
            <label class="form-label" for="get_location">Location</label>
            <select name="get_location" id="get_location" class="form-select form-select-sm">
              <option value="">All locations</option>
              <?php foreach ($locations as $location): ?>
                <option value="<?= (int)$location['id'] ?>" <?= ((string)$location['id'] === (string)$selected_location) ? 'selected' : '' ?>><?= $h($location['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="form-label" for="get_stid">Student <span id="stid-required" class="req" style="display:none">*</span></label>
            <select class="form-select" id="get_stid" name="get_stid" required>
              <?php if (!empty($stid)): ?><option value="<?= $h($stid) ?>" selected><?= $h($stid) ?></option><?php endif; ?>
            </select>
          </div>
          <div>
            <button type="submit" name="search_by_id" class="btn btn-primary btn-sm"><i class="bi bi-search"></i> Search</button>
          </div>
        </div>
        <label class="form-check-label small d-inline-flex align-items-center gap-2 mt-2" id="filter-checks">
          <input type="checkbox" name="search_by_id_only" id="search_by_id_only" class="form-check-input mt-0" value="1" <?= $searchByIdOnly ? 'checked' : '' ?>>
          Find one student by ID (ignores the other filters, except location)
        </label>
      </form>

      <div class="sl-bar">
        <span class="count"><?= number_format($totalStudents) ?> student<?= $totalStudents === 1 ? '' : 's' ?></span>
        <?php if ($searched): ?>
          <span class="rm-meta"><?= $searchByIdOnly ? 'ID ' . $h($stid) : $h(implode(' · ', array_filter([$module, $id, $category ? implode(', ', $category) : '', $class ? 'Class ' . implode(', ', $class) : '', $locName])))  ?></span>
        <?php endif; ?>
        <div class="ms-auto d-flex gap-2 flex-wrap align-items-center">
          <?php if ($totalStudents): ?>
            <input type="search" id="q" class="form-control form-control-sm" style="width:220px" placeholder="Filter this list…">
            <button type="button" class="btn btn-light btn-sm" id="insBtn"><i class="bi bi-bar-chart"></i> <span>Show insights</span></button>
          <?php endif; ?>
          <?php if ($canExport): ?><button type="button" id="export" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#studentExportModal" title="Export students (choose the fields)"><i class="bi bi-download"></i> Export</button><?php endif; ?>
          <?php if ($isManager): ?><a href="sps.php" class="btn btn-light btn-sm" title="Sync class and plan with active plan"><i class="bi bi-arrow-repeat"></i> Sync with active plan</a><?php endif; ?>
          <?php require_once __DIR__ . '/../../util/student_portal.php';
          if (srl_can_create($con, (string)$associatenumber, $role ?? null, $filterstatus ?? null)): ?><a href="student_password_links.php" class="btn btn-light btn-sm" title="Create a link for a student to set a new password"><i class="bi bi-key"></i> Password links</a><?php endif; ?>
        </div>
      </div>

      <?php if ($totalStudents): ?>
        <div class="sl-ins" id="insights" hidden>
          <div class="rm-stat"><i class="bi bi-people"></i>
            <div class="k">Students</div>
            <div class="v"><?= $totalStudents ?></div>
            <div class="n">Male <?= $maleCount ?> · Female <?= $femaleCount ?> · Other <?= $binaryCount ?></div>
            <div class="bar d-flex mt-2"><i style="width:<?= $pct($maleCount) ?>%;background:#93b4f0;border-radius:0"></i><i style="width:<?= $pct($femaleCount) ?>%;background:#f2a7bf;border-radius:0"></i><i style="width:<?= $pct($binaryCount) ?>%;background:#c4b5fd;border-radius:0"></i></div>
          </div>
          <?php foreach ([['Age', 'bi-cake2', $ageBands, ' yrs'], ['Caste', 'bi-diagram-2', $casteStats, ''], ['Aadhaar', 'bi-person-vcard', $aadharStats, '']] as [$title, $icon, $rows, $sfx]): ?>
            <div class="rm-stat"><i class="bi <?= $icon ?>"></i>
              <div class="k"><?= $title ?></div>
              <?php foreach ($rows as $label => $n): ?>
                <div class="row-i"><span><?= $h($label . $sfx) ?></span><b><?= $n ?></b></div>
                <div class="bar"><i style="width:<?= $pct($n) ?>%"></i></div>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="sl-card">
        <?php if (!$searched): ?>
          <div class="rm-empty"><i class="bi bi-funnel"></i>Choose a module and status, then press Search.</div>
        <?php elseif (!$totalStudents): ?>
          <div class="rm-empty"><i class="bi bi-person-x"></i>No students found<?= $searchByIdOnly ? ' with ID ' . $h($stid) : '' ?>.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="sl-t" id="table-id">
              <thead>
                <tr>
                  <th data-k="name">Student</th>
                  <th data-k="cls">Class · Plan</th>
                  <th data-k="doa">Admitted</th>
                  <th data-k="school">School</th>
                  <th>Contact</th>
                  <th data-k="aadhar">Aadhaar</th>
                  <th>Forms</th>
                  <th data-k="status">Status</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($resultArr as $s):
                  $age = !empty($s['dateofbirth']) ? (new DateTime($s['dateofbirth']))->diff(new DateTime())->y : null;
                  $ini = strtoupper(mb_substr((string)$s['studentname'], 0, 1) . mb_substr((string)strrchr((string)$s['studentname'], ' '), 1, 1));
                  $showForm1B = !($s['category'] == 'LG1' || !empty($s['nameoftheschool']));
                  $emerg = array_filter([$s['emergency_contact_number'] ?? '', $s['alternate_number'] ?? '']);
                  $active = ($s['filterstatus'] ?? '') === 'Active'; ?>
                  <tr data-name="<?= $h(mb_strtolower((string)$s['studentname'])) ?>" data-cls="<?= $h($s['category'] . ' ' . $s['class']) ?>" data-doa="<?= $h($s['doa']) ?>" data-school="<?= $h(mb_strtolower((string)$s['nameoftheschool'])) ?>" data-aadhar="<?= $h($s['aadhar_available'] ?? '') ?>" data-status="<?= $h($s['filterstatus']) ?>">
                    <td>
                      <div class="sl-who">
                        <?php if (!empty($s['photourl'])): ?><img src="<?= $h($s['photourl']) ?>" alt="" loading="lazy" onerror="this.outerHTML='<span class=&quot;ph&quot;><?= $h($ini) ?></span>'"><?php else: ?><span class="ph"><?= $h($ini) ?></span><?php endif; ?>
                        <div><b><?= $h($s['studentname']) ?></b><span class="rm-meta"><?= $h($s['student_id']) ?><?= $s['gender'] ? ' · ' . $h($s['gender']) : '' ?><?= $age !== null ? ' · ' . $age . ' yrs' : '' ?></span></div>
                      </div>
                    </td>
                    <td style="white-space:nowrap"><?= $h($s['class']) ?> · <?= $h($s['category']) ?><div class="rm-meta"><?= $h($s['type_of_admission']) ?: '—' ?></div></td>
                    <td style="white-space:nowrap"><?= !empty($s['doa']) ? $h(date('d M Y', strtotime($s['doa']))) : '—' ?><?php if (!empty($s['effectivefrom'])): ?><div class="rm-meta">Left <?= $h(date('d M Y', strtotime($s['effectivefrom']))) ?></div><?php endif; ?></td>
                    <td><?= $h($s['nameoftheschool']) ?: '<span class="rm-meta">—</span>' ?></td>
                    <td style="white-space:nowrap">
                      <?= $h(formatContact($role, $s['contact'])) ?: '<span class="rm-meta">—</span>' ?>
                      <?php if (!empty($s['emailaddress'])): ?><div class="rm-meta"><?= $h($s['emailaddress']) ?></div><?php endif; ?>
                      <?php if ($emerg): ?><div class="rm-meta" title="Emergency / alternate">Alt: <?= $h(implode(', ', array_map(fn($n) => formatContact($role, $n), $emerg))) ?></div><?php endif; ?>
                    </td>
                    <td><?= ($s['aadhar_available'] ?? '') === 'Yes' ? '<span class="rm-pill ok">Yes</span>' : '<span class="rm-pill muted">' . ($h($s['aadhar_available'] ?? '') ?: 'No') . '</span>' ?></td>
                    <td>
                      <div class="sl-forms">
                        <?php if ($s['form_1a_available']): ?><a class="sl-form yes" href="<?= $h($s['form_1a_file_path']) ?>" target="_blank" rel="noopener" title="<?= $s['form_1a_app_number'] ? 'App #' . $h($s['form_1a_app_number']) : '' ?>">1A ✓</a><?php else: ?><span class="sl-form no">1A</span><?php endif; ?>
                        <?php if ($showForm1B): ?>
                          <?php if ($s['form_1b_available']): ?><a class="sl-form yes" href="<?= $h($s['form_1b_file_path']) ?>" target="_blank" rel="noopener" title="<?= $s['form_1b_app_number'] ? 'App #' . $h($s['form_1b_app_number']) : '' ?>">1B ✓</a><?php else: ?><span class="sl-form no">1B</span><?php endif; ?>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td><span class="rm-pill <?= $active ? 'ok' : 'muted' ?>"><?= $h($s['filterstatus']) ?></span></td>
                    <td>
                      <div class="sl-acts">
                        <a class="sl-icon" href="admission_admin.php?student_id=<?= urlencode($s['student_id']) ?>" title="Open profile"><i class="bi bi-pencil"></i></a>
                        <button type="button" class="sl-icon" title="Subjects and remarks" onclick="showDetails('<?= $h($s['student_id']) ?>')" data-bs-toggle="modal" data-bs-target="#exampleModal"><i class="bi bi-info-lg"></i></button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="rm-empty" id="noneHere" hidden><i class="bi bi-search"></i>No student in this list matches.</div>
        <?php endif; ?>
      </div>

      <div class="modal fade" id="exampleModal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <div class="modal-header">
              <h5 class="modal-title" id="exampleModalLabel">Student details</h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="d-flex align-items-center gap-3 mb-3">
                <img id="profileimage" src="data:," alt="" class="rounded-circle" width="48" height="48" style="object-fit:cover;background:var(--rm-brand-soft)">
                <div><b class="studentname"></b> <span class="rm-meta">(<span class="student_id"></span>)</span><div><span id="status" class="rm-pill"></span></div></div>
              </div>
              <div class="rm-meta mb-1">Subjects</div>
              <p class="nameofthesubjects"></p>
              <div class="rm-meta mb-1">Remarks</div>
              <p class="remarks mb-0" style="white-space:pre-line"></p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
          </div>
        </div>
      </div>
    </section>
  </main>

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
  <script src="../assets_new/js/main.js"></script>
  <script>
    $(function () {
      const ajax = (url) => ({ url, dataType: 'json', delay: 250, data: p => ({ q: p.term || '' }), processResults: d => ({ results: d.results || [] }), cache: true });
      $('#get_stid').select2({ ajax: ajax('fetch_students.php'), minimumInputLength: 2, placeholder: 'Name or ID', allowClear: true, width: '100%' });
      $('#get_category').select2({ ajax: ajax('fetch_category.php'), minimumInputLength: 0, placeholder: 'Any', allowClear: true, width: '100%', multiple: true });
      $('#get_class').select2({ ajax: ajax('fetch_class.php'), minimumInputLength: 0, placeholder: 'Any', allowClear: true, width: '100%', multiple: true });
    });

    // "Find one student by ID" switches which fields count
    document.addEventListener('DOMContentLoaded', function () {
      const form = document.getElementById('searchForm');
      const idOnly = document.getElementById('search_by_id_only');
      const stid = document.getElementById('get_stid');
      function toggleFields() {
        const on = idOnly.checked;
        ['get_module', 'get_id', 'get_category', 'get_class'].forEach(id => document.getElementById(id).disabled = on);
        document.getElementById('get_module').required = !on;
        document.getElementById('get_id').required = !on;
        stid.disabled = !on; stid.required = on;
        document.getElementById('stid-required').style.display = on ? 'inline' : 'none';
        if (window.jQuery) $('#get_category, #get_class, #get_stid').trigger('change.select2');
      }
      toggleFields();
      idOnly.addEventListener('change', toggleFields);
      form.addEventListener('submit', function (e) {
        if (idOnly.checked && !stid.value.trim()) { e.preventDefault(); alert('Please choose a student when searching by ID.'); }
      });
    });

    // Subjects / remarks pop-up
    var data = <?= json_encode(array_map(fn($s) => array_intersect_key($s, array_flip(['student_id', 'studentname', 'nameofthesubjects', 'remarks', 'photourl', 'filterstatus'])), $resultArr ?: []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    function showDetails(id) {
      const d = data.find(x => x.student_id == id);
      if (!d) return;
      const m = document.getElementById('exampleModal');
      m.querySelector('.studentname').textContent = d.studentname || '';
      m.querySelector('.student_id').textContent = d.student_id || '';
      m.querySelector('.nameofthesubjects').textContent = d.nameofthesubjects || '—';
      m.querySelector('.remarks').textContent = d.remarks || '—';
      document.getElementById('profileimage').src = d.photourl || 'data:,';
      const st = document.getElementById('status');
      st.textContent = d.filterstatus || '';
      st.className = 'rm-pill ' + (d.filterstatus === 'Active' ? 'ok' : 'muted');
    }

    // In-page filter, sorting and insights toggle
    (function () {
      const rows = [...document.querySelectorAll('#table-id tbody tr')];
      const q = document.getElementById('q');
      q && q.addEventListener('input', () => {
        const t = q.value.toLowerCase().trim(); let n = 0;
        rows.forEach(r => { const ok = !t || r.textContent.toLowerCase().includes(t); r.hidden = !ok; if (ok) n++; });
        document.getElementById('noneHere').hidden = n > 0;
      });
      const dir = {};
      document.querySelectorAll('#table-id th[data-k]').forEach(th => th.addEventListener('click', () => {
        const k = th.dataset.k; dir[k] = -(dir[k] || -1);
        rows.sort((a, b) => (a.dataset[k] || '').localeCompare(b.dataset[k] || '', undefined, { numeric: true }) * dir[k]);
        const tb = document.querySelector('#table-id tbody'); rows.forEach(r => tb.appendChild(r));
      }));
      const ins = document.getElementById('insights'), btn = document.getElementById('insBtn');
      if (ins && btn) {
        const set = (on) => { ins.hidden = !on; btn.querySelector('span').textContent = on ? 'Hide insights' : 'Show insights'; try { localStorage.setItem('slInsights', on ? '1' : '0'); } catch (e) {} };
        let on = false; try { on = localStorage.getItem('slInsights') === '1'; } catch (e) {}
        set(on);
        btn.addEventListener('click', () => set(ins.hidden));
      }
    })();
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
