<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
?>
<?php
/* =====================================================================
 * BULK UPDATE: change the same field(s) on many exams at once.
 * Only the fields the user filled in are updated; everything else stays as is.
 * ===================================================================== */
function examFlash($type, $msg)
{
    $_SESSION['exam_flash'] = ['type' => $type, 'msg' => $msg];
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['bulk_update'])) {
    // Selected exam ids
    $ids = [];
    foreach ((array)($_POST['exam_ids'] ?? []) as $v) {
        $v = (int)$v;
        if ($v > 0) {
            $ids[$v] = $v;
        }
    }
    $ids = array_values($ids);
    if (!$ids) {
        examFlash('danger', 'No exams were selected.');
    }

    $sets = [];
    $params = [];
    $labels = [];

    // Exam master (must exist and be active)
    $masterId = $_POST['bulk_exam_master_id'] ?? '';
    if ($masterId !== '') {
        $masterId = (int)$masterId;
        $q = pg_query_params($con, "SELECT is_active FROM test_exam_master WHERE id = $1", [$masterId]);
        $r = $q ? pg_fetch_assoc($q) : false;
        if (!$r) {
            examFlash('danger', 'The selected exam master does not exist.');
        }
        if ($r['is_active'] !== 't') {
            examFlash('danger', 'The selected exam master is inactive. Please choose an active one.');
        }
        $params[] = $masterId;
        $sets[] = 'exam_master_id = $' . count($params);
        $labels[] = 'exam master';
    }

    // Status
    $st = $_POST['bulk_status'] ?? '';
    if ($st === 'true' || $st === 'false') {
        $params[] = $st;
        $sets[] = 'is_active = $' . count($params);
        $labels[] = 'status';
    }

    // Yes / No flags (stored the same way as the single-exam form: 'true' / 'false')
    $flagFields = [
        'bulk_show_answer'             => ['show_answer', 'show answers'],
        'bulk_is_restricted'           => ['is_restricted', 'restricted'],
        'bulk_is_paid'                 => ['is_paid', 'paid'],
        'bulk_section_wise'            => ['section_wise', 'section-wise'],
        'bulk_is_certification_course' => ['is_certification_course', 'certification course'],
    ];
    foreach ($flagFields as $post => $info) {
        $v = $_POST[$post] ?? '';
        if ($v === '1' || $v === '0') {
            $params[] = ($v === '1') ? 'true' : 'false';
            $sets[] = $info[0] . ' = $' . count($params);
            $labels[] = $info[1];
        }
    }

    // Duration
    $dur = trim((string)($_POST['bulk_total_duration'] ?? ''));
    if ($dur !== '') {
        $dur = (int)$dur;
        if ($dur < 1) {
            examFlash('danger', 'Total duration must be at least 1 minute.');
        }
        $params[] = $dur;
        $sets[] = 'total_duration = $' . count($params);
        $labels[] = 'duration';
    }

    // Mastery Score % (set numeric 0..100 or explicitly clear to NULL)
    $clearMastery = isset($_POST['bulk_clear_mastery_score']) && $_POST['bulk_clear_mastery_score'] === '1';
    $msRaw = trim((string)($_POST['bulk_mastery_score'] ?? ''));
    $bulkCert = $_POST['bulk_is_certification_course'] ?? '';

    if ($clearMastery && $bulkCert === '1') {
        examFlash('danger', 'Mastery Score (%) is required for Certification Courses and cannot be cleared.');
    }

    if ($clearMastery) {
        if ($bulkCert !== '0') {
            $chk = pg_query_params(
                $con,
                "SELECT COUNT(*) FROM test_exams WHERE id = ANY($1::int[]) AND is_certification_course = TRUE",
                ['{' . implode(',', $ids) . '}']
            );
            if ($chk && (int)pg_fetch_result($chk, 0, 0) > 0) {
                examFlash('danger', 'Cannot clear Mastery Score (%) on selected Certification Course exam(s).');
            }
        }
        $sets[] = 'mastery_score = NULL';
        $labels[] = 'mastery score (cleared)';
    } elseif ($msRaw !== '') {
        if (!is_numeric($msRaw) || (float)$msRaw < 0 || (float)$msRaw > 100) {
            examFlash('danger', 'Mastery Score (%) must be between 0 and 100.');
        }
        $params[] = number_format((float)$msRaw, 2, '.', '');
        $sets[] = 'mastery_score = $' . count($params);
        $labels[] = 'mastery score (%)';
    } elseif ($bulkCert === '1') {
        // Ensure all selected exams already have a mastery_score if enabling certification without setting a score
        $chk = pg_query_params(
            $con,
            "SELECT COUNT(*) FROM test_exams WHERE id = ANY($1::int[]) AND mastery_score IS NULL",
            ['{' . implode(',', $ids) . '}']
        );
        if ($chk && (int)pg_fetch_result($chk, 0, 0) > 0) {
            examFlash('danger', 'Please enter a Mastery Score (%) when marking selected exams as Certification Courses.');
        }
    }

    // Languages (replace); only values that really exist in the question bank are accepted
    $postedLangs = array_filter((array)($_POST['bulk_language'] ?? []), 'strlen');
    if ($postedLangs) {
        $allowed = [];
        $lr = pg_query($con, "SELECT DISTINCT q_language FROM test_questions WHERE q_language IS NOT NULL");
        while ($lr && ($lrow = pg_fetch_assoc($lr))) {
            $allowed[] = $lrow['q_language'];
        }
        $langs = array_values(array_intersect($postedLangs, $allowed));
        if (!$langs) {
            examFlash('danger', 'Invalid language selected.');
        }
        $params[] = implode(',', $langs);
        $sets[] = 'language = $' . count($params);
        $labels[] = 'language';
    }

    if (!$sets) {
        examFlash('warning', 'Nothing to update. Please change at least one field.');
    }

    $params[] = '{' . implode(',', $ids) . '}';
    $sql = "UPDATE test_exams SET " . implode(', ', $sets) . " WHERE id = ANY($" . count($params) . "::int[])";
    $res = pg_query_params($con, $sql, $params);
    if (!$res) {
        examFlash('danger', 'Bulk update failed: ' . pg_last_error($con));
    }
    examFlash('success', pg_affected_rows($res) . ' exam(s) updated (' . implode(', ', $labels) . ').');
}

// Message from the previous action (shown once)
$flash = $_SESSION['exam_flash'] ?? null;
unset($_SESSION['exam_flash']);
?>
<?php
// Fetch exams with their exam master + exam group, and category question counts
$query = "
    SELECT te.id AS exam_id, te.name AS exam_name, te.total_questions, te.total_duration, te.is_active, te.created_at, te.language,
           te.show_answer, te.is_restricted, te.is_paid, te.section_wise, te.mastery_score, te.is_certification_course, te.course_id,
           tem.id AS exam_master_id, tem.exam_name AS master_name,
           teg.id AS group_id, teg.group_name,
           STRING_AGG(tc.name, ', ') AS categories, 
           STRING_AGG(tc.id::text, ', ') AS category_ids, -- Fetch category IDs as a comma-separated string
           STRING_AGG(tec.question_count::text, ', ') AS question_counts -- Fetch question counts as a comma-separated string
    FROM test_exams te
    LEFT JOIN test_exam_master tem ON te.exam_master_id = tem.id
    LEFT JOIN test_exam_groups teg ON tem.group_id = teg.id
    LEFT JOIN test_exam_categories tec ON te.id = tec.exam_id
    LEFT JOIN test_categories tc ON tec.category_id = tc.id
    GROUP BY te.id, tem.id, teg.id
    ORDER BY te.created_at DESC;
";
$result = pg_query($con, $query);

if (!$result) {
    die("Error in query: " . pg_last_error($con));
}

// Fetch categories for the dropdown in the add/edit form
$categoriesQuery = "SELECT id, name FROM test_categories WHERE is_active=true ORDER BY name";
$categoriesResult = pg_query($con, $categoriesQuery);

if (!$categoriesResult) {
    die("Error in categories query: " . pg_last_error($con));
}

// Same categories as a plain array (used by the table filter)
$categoryList = [];
$catListResult = pg_query($con, $categoriesQuery);
while ($catListResult && ($c = pg_fetch_assoc($catListResult))) {
    $categoryList[] = ['id' => (int)$c['id'], 'name' => $c['name']];
}

// Languages as a plain array (used by the table filter and bulk update)
$languageList = [];
$langListResult = pg_query($con, "SELECT DISTINCT q_language FROM test_questions WHERE q_language IS NOT NULL ORDER BY q_language");
while ($langListResult && ($l = pg_fetch_assoc($langListResult))) {
    $languageList[] = $l['q_language'];
}

// Fetch exam groups (Civil Services, Banking, SSC ...) for the Group dropdown
$groupsResult = pg_query($con, "SELECT id, group_name, is_active FROM test_exam_groups ORDER BY group_name");
if (!$groupsResult) {
    die("Error in exam groups query: " . pg_last_error($con));
}
$examGroups = [];
while ($g = pg_fetch_assoc($groupsResult)) {
    $examGroups[] = [
        'id'        => (int)$g['id'],
        'name'      => $g['group_name'],
        'is_active' => ($g['is_active'] === 't'),
    ];
}

// Fetch exam masters (UPSC CSE, SBI PO, SSC CGL ...) for the dependent Exam Master dropdown
$mastersResult = pg_query($con, "SELECT id, group_id, exam_name, is_active FROM test_exam_master ORDER BY exam_name");
if (!$mastersResult) {
    die("Error in exam master query: " . pg_last_error($con));
}
$examMasters = [];
while ($m = pg_fetch_assoc($mastersResult)) {
    $examMasters[] = [
        'id'        => (int)$m['id'],
        'group_id'  => (int)$m['group_id'],
        'name'      => $m['exam_name'],
        'is_active' => ($m['is_active'] === 't'),
    ];
}

// Fetch distinct languages for the language dropdown
$languageQuery = "SELECT DISTINCT q_language FROM test_questions";
$languageResult = pg_query($con, $languageQuery);
?>
<?php
// Handle the delete operation
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_exam'])) {
    $examId = $_POST['exam_id'];

    // Update the table name to test_exams (as per your schema)
    $deleteQuery = "DELETE FROM test_exams WHERE id = $1";  // Correct table name is test_exams
    if ($stmt = pg_prepare($con, "delete_exam", $deleteQuery)) {
        $result = pg_execute($con, "delete_exam", [$examId]);
        if ($result) {
            $message = 'Exam deleted successfully!';
        } else {
            $message = 'Error deleting exam!';
        }
        echo "<script>alert('$message'); if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
        window.location.reload();</script>";  // Reload the page to reflect changes
    }
}
?>
<?php
// Check if the form was submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['delete_exam'])) {
    // Sanitize and validate input data
    $id = isset($_POST['id']) ? intval($_POST['id']) : null;
    $name = pg_escape_string($con, $_POST['name']);
    @$courseId = pg_escape_string($con, $_POST['courseId']);
    $total_questions = intval($_POST['total_questions']);
    $total_duration = intval($_POST['total_duration']);
    $categories = $_POST['categories']; // Array of category IDs
    $question_counts = $_POST['question_count']; // Array of question counts for each category
    $status = ($_POST['status'] === 'true') ? true : false; // Convert to boolean

    // Exam master (UPSC CSE, SBI PO ...) this test belongs to
    $examMasterId = isset($_POST['exam_master_id']) ? intval($_POST['exam_master_id']) : 0;

    $masterQuery = pg_query_params($con, "SELECT is_active FROM test_exam_master WHERE id = $1", [$examMasterId]);
    $masterRow = $masterQuery ? pg_fetch_assoc($masterQuery) : false;
    if (!$examMasterId || !$masterRow) {
        die("Please select a valid exam master.");
    }
    // An inactive master is allowed only if this exam already uses it (so old exams can still be edited)
    if ($masterRow['is_active'] !== 't') {
        $allowed = false;
        if ($id) {
            $curQuery = pg_query_params($con, "SELECT exam_master_id FROM test_exams WHERE id = $1", [$id]);
            $current = $curQuery ? pg_fetch_result($curQuery, 0, 0) : null;
            $allowed = ($current !== null && intval($current) === $examMasterId);
        }
        if (!$allowed) {
            die("The selected exam master is inactive. Please choose an active one.");
        }
    }

    // Handle multi-select language (convert array to comma-separated string)
    $languages = isset($_POST['language']) ? $_POST['language'] : []; // Array of selected languages
    $languageString = pg_escape_string($con, implode(',', $languages)); // Convert array to string

    // Handle checkboxes: Set to false if not present in $_POST
    $show_answer = isset($_POST['show_answer']) && $_POST['show_answer'] == '1' ? 'true' : 'false';
    $is_restricted = isset($_POST['is_restricted']) && $_POST['is_restricted'] == '1' ? 'true' : 'false';
    $is_paid = isset($_POST['is_paid']) && $_POST['is_paid'] == '1' ? 'true' : 'false';
    $section_wise = isset($_POST['section_wise']) && $_POST['section_wise'] == '1' ? 'true' : 'false';
    $is_certification_course = isset($_POST['is_certification_course']) && $_POST['is_certification_course'] == '1' ? 'true' : 'false';

    // Handle mastery_score % (NUMERIC(5,2) 0..100, required when is_certification_course is true)
    $masteryRaw = trim((string)($_POST['mastery_score'] ?? ''));
    if ($masteryRaw === '') {
        if ($is_certification_course === 'true') {
            die("Mastery Score (%) is required when Certification Course is enabled.");
        }
        $mastery_score = null;
    } else {
        if (!is_numeric($masteryRaw) || (float)$masteryRaw < 0 || (float)$masteryRaw > 100) {
            die("Mastery Score (%) must be a valid percentage between 0 and 100.");
        }
        $mastery_score = number_format((float)$masteryRaw, 2, '.', '');
    }

    if ($id) {
        // Update existing exam
        $updateExamQuery = "
            UPDATE test_exams
            SET 
                name = $1, 
                total_questions = $2, 
                total_duration = $3, 
                is_active = $4, 
                language = $5, 
                show_answer = $6, 
                is_restricted = $7, 
                is_paid = $8,
                course_id = $10,
                exam_master_id = $11,
                section_wise = $12,
                mastery_score = $13,
                is_certification_course = $14,
                created_at = CURRENT_TIMESTAMP
            WHERE id = $9
        ";

        $updateExamResult = pg_query_params($con, $updateExamQuery, [
            $name,
            $total_questions,
            $total_duration,
            $status,
            $languageString, // Store multi-select languages as a string
            $show_answer,
            $is_restricted,
            $is_paid,
            $id,
            $courseId,
            $examMasterId,
            $section_wise,
            $mastery_score,
            $is_certification_course
        ]);

        if (!$updateExamResult) {
            die("Error updating exam: " . pg_last_error($con));
        }

        // Clear existing categories
        $deleteCategoriesQuery = "DELETE FROM test_exam_categories WHERE exam_id = $1";
        pg_query_params($con, $deleteCategoriesQuery, [$id]);
    } else {
        // Insert new exam
        $insertExamQuery = "
            INSERT INTO test_exams (
                name, 
                total_questions, 
                total_duration, 
                is_active, 
                language, 
                show_answer, 
                is_restricted, 
                is_paid, 
                created_at,
                course_id,
                exam_master_id,
                section_wise,
                mastery_score,
                is_certification_course
            )
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, CURRENT_TIMESTAMP, $9, $10, $11, $12, $13)
            RETURNING id
        ";

        $insertExamResult = pg_query_params($con, $insertExamQuery, [
            $name,
            $total_questions,
            $total_duration,
            $status,
            $languageString, // Store multi-select languages as a string
            $show_answer,
            $is_restricted,
            $is_paid,
            $courseId,
            $examMasterId,
            $section_wise,
            $mastery_score,
            $is_certification_course
        ]);

        if (!$insertExamResult) {
            die("Error inserting exam: " . pg_last_error($con));
        }

        $row = pg_fetch_assoc($insertExamResult);
        $id = $row['id'];
    }

    // Insert categories with question counts
    foreach ($categories as $category_id) {
        $question_count = isset($question_counts[$category_id]) ? intval($question_counts[$category_id]) : 0;
        $insertCategoryQuery = "INSERT INTO test_exam_categories (exam_id, category_id, question_count) VALUES ($1, $2, $3)";
        pg_query_params($con, $insertCategoryQuery, [$id, $category_id, $question_count]);
    }

    // Show success message
    echo "<script>
        alert('Exam updated successfully.');
        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
        window.location.reload();
    </script>";
}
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
    <style>
        .form-switch .form-check-input {
            width: 3em;
            /* Adjust width */
            height: 1.5em;
            /* Adjust height */
            margin-left: 10px;
            /* Add some spacing */
        }

        /* Custom CSS for better alignment */
        .form-check.form-switch {
            display: flex;
            align-items: center;
        }

        .form-check-input {
            margin-right: 0.5rem;
            /* Adjust spacing between switch and label */
        }

        /* Filter bar */
        .filter-bar .form-label {
            font-size: .8rem;
            margin-bottom: .15rem;
            color: #6c757d;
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
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <!-- Reports -->
                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <br>
                            <div class="container my-5">
                                <!-- <h1 class="mb-4">Exam Management</h1> -->

                                <?php if ($flash) : ?>
                                    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show" role="alert">
                                        <?= htmlspecialchars($flash['msg']) ?>
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                <?php endif; ?>

                                <!-- Filters -->
                                <div class="card card-body bg-light mb-3 filter-bar">
                                    <div class="row g-2">
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fGroup">Exam Group</label>
                                            <select id="fGroup" class="form-select form-select-sm"></select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fMaster">Exam Master</label>
                                            <select id="fMaster" class="form-select form-select-sm"></select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fCategory">Category</label>
                                            <select id="fCategory" class="form-select form-select-sm"></select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fLanguage">Language</label>
                                            <select id="fLanguage" class="form-select form-select-sm"></select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fStatus">Status</label>
                                            <select id="fStatus" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Active</option>
                                                <option value="false">Inactive</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fPaid">Paid</label>
                                            <select id="fPaid" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Paid</option>
                                                <option value="false">Free</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fRestricted">Restricted</label>
                                            <select id="fRestricted" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Yes</option>
                                                <option value="false">No</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fShowAnswer">Show answers</label>
                                            <select id="fShowAnswer" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Yes</option>
                                                <option value="false">No</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fSectionWise">Section-wise</label>
                                            <select id="fSectionWise" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Yes</option>
                                                <option value="false">No</option>
                                            </select>
                                        </div>
                                        <div class="col-6 col-md-3">
                                            <label class="form-label" for="fCertification">Certification Course</label>
                                            <select id="fCertification" class="form-select form-select-sm">
                                                <option value="">All</option>
                                                <option value="true">Yes</option>
                                                <option value="false">No</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="text-end mt-2">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="clearFiltersBtn">Clear filters</button>
                                    </div>
                                </div>

                                <!-- Toolbar: selection / bulk update / export / add -->
                                <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
                                    <div class="d-flex flex-wrap gap-2 align-items-center">
                                        <span class="badge bg-secondary" id="selectedBadge">0 selected</span>
                                        <button type="button" class="btn btn-outline-primary btn-sm" id="bulkUpdateBtn" disabled>
                                            <i class="bi bi-pencil-square"></i> Bulk Update
                                        </button>
                                        <button type="button" class="btn btn-link btn-sm" id="clearSelectionBtn" style="display:none;">Clear selection</button>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <div class="dropdown">
                                            <button class="btn btn-outline-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                <i class="bi bi-download"></i> Export
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end">
                                                <li><a class="dropdown-item" href="#" id="exportFilteredBtn">CSV - all rows matching filters</a></li>
                                                <li><a class="dropdown-item" href="#" id="exportSelectedBtn">CSV - selected rows only</a></li>
                                            </ul>
                                        </div>
                                        <!-- Add New Exam Button -->
                                        <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#examModal" id="addExamBtn">Add New Exam</button>
                                    </div>
                                </div>

                                <!-- Exam Table -->
                                <div class="table-responsive">
                                    <table class="table" id="table-id">
                                        <thead>
                                            <tr>
                                                <th><input type="checkbox" class="form-check-input" id="selectAll" title="Select all rows matching the filters"></th>
                                                <th>ID</th>
                                                <th>Course ID</th>
                                                <th>Group</th>
                                                <th>Exam Master</th>
                                                <th>Name</th>
                                                <th>Total Questions</th>
                                                <th>Categories</th>
                                                <th>Total Duration (min)</th>
                                                <th>Status</th>
                                                <th>language</th>
                                                <th>Show Ans.</th>
                                                <th>Res.</th>
                                                <th>Paid</th>
                                                <th>Section-wise</th>
                                                <th>Mastery Score (%)</th>
                                                <th>Certification</th>
                                                <th>Created At</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php while ($row = pg_fetch_assoc($result)):
                                                $msDisplay = ($row['mastery_score'] !== null && $row['mastery_score'] !== '')
                                                    ? rtrim(rtrim(number_format((float)$row['mastery_score'], 2, '.', ''), '0'), '.')
                                                    : '';
                                            ?>
                                                <tr data-group-id="<?= htmlspecialchars($row['group_id'] ?? '') ?>"
                                                    data-master-id="<?= htmlspecialchars($row['exam_master_id'] ?? '') ?>"
                                                    data-category-ids="<?= htmlspecialchars($row['category_ids'] ?? '') ?>"
                                                    data-languages="<?= htmlspecialchars($row['language'] ?? '') ?>"
                                                    data-status="<?= $row['is_active'] === 't' ? 'true' : 'false' ?>"
                                                    data-paid="<?= $row['is_paid'] === 't' ? 'true' : 'false' ?>"
                                                    data-restricted="<?= $row['is_restricted'] === 't' ? 'true' : 'false' ?>"
                                                    data-show-answer-flag="<?= $row['show_answer'] === 't' ? 'true' : 'false' ?>"
                                                    data-section-wise="<?= $row['section_wise'] === 't' ? 'true' : 'false' ?>"
                                                    data-certification="<?= $row['is_certification_course'] === 't' ? 'true' : 'false' ?>">
                                                    <td><input type="checkbox" class="form-check-input row-check" value="<?= $row['exam_id'] ?>"></td>
                                                    <td><?= $row['exam_id'] ?></td>
                                                    <td><?= $row['course_id'] ?></td>
                                                    <td><?= $row['group_name'] ? htmlspecialchars($row['group_name']) : '<span class="text-muted">-</span>' ?></td>
                                                    <td><?= $row['master_name'] ? htmlspecialchars($row['master_name']) : '<span class="text-muted">-</span>' ?></td>
                                                    <td><?= $row['exam_name'] ?></td>
                                                    <td><?= $row['total_questions'] ?></td>
                                                    <td><?= $row['categories'] ?></td>
                                                    <td><?= $row['total_duration'] ?></td>
                                                    <td><?= $row['is_active'] === 't' ? 'Active' : 'Inactive' ?></td>
                                                    <td><?= $row['language'] ?></td>
                                                    <td><?= $row['show_answer'] ?></td>
                                                    <td><?= $row['is_restricted'] ?></td>
                                                    <td><?= $row['is_paid'] ?></td>
                                                    <td><?= $row['section_wise'] === 't' ? 'Yes' : 'No' ?></td>
                                                    <td><?= $msDisplay !== '' ? htmlspecialchars($msDisplay) . '%' : '<span class="text-muted">-</span>' ?></td>
                                                    <td><?= $row['is_certification_course'] === 't' ? 'Yes' : 'No' ?></td>
                                                    <td><?= date("d/m/Y h:i A", strtotime($row['created_at'])) ?></td>
                                                    <td>
                                                        <button class="btn btn-warning btn-sm me-2 edit-exam"
                                                            data-id="<?= $row['exam_id'] ?>"
                                                            data-name="<?= htmlspecialchars($row['exam_name']) ?>"
                                                            data-course_id="<?= $row['course_id'] ?>"
                                                            data-group-id="<?= htmlspecialchars($row['group_id'] ?? '') ?>"
                                                            data-exam-master-id="<?= htmlspecialchars($row['exam_master_id'] ?? '') ?>"
                                                            data-total-questions="<?= $row['total_questions'] ?>"
                                                            data-total-duration="<?= $row['total_duration'] ?>"
                                                            data-categories="<?= htmlspecialchars($row['category_ids'] ?? '') ?>"
                                                            data-question-counts="<?= htmlspecialchars($row['question_counts'] ?? '') ?>"
                                                            data-status="<?= $row['is_active'] === 't' ? 'true' : 'false' ?>"
                                                            data-language="<?= htmlspecialchars($row['language'] ?? '') ?>"
                                                            data-show-answer="<?= $row['show_answer'] === 't' ? 'true' : 'false' ?>"
                                                            data-is-restricted="<?= $row['is_restricted'] === 't' ? 'true' : 'false' ?>"
                                                            data-is-paid="<?= $row['is_paid'] === 't' ? 'true' : 'false' ?>"
                                                            data-section-wise="<?= $row['section_wise'] === 't' ? 'true' : 'false' ?>"
                                                            data-mastery-score="<?= htmlspecialchars($msDisplay) ?>"
                                                            data-is-certification-course="<?= $row['is_certification_course'] === 't' ? 'true' : 'false' ?>">
                                                            Edit
                                                        </button>

                                                        <!-- Delete Form -->
                                                        <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this exam?')">
                                                            <input type="hidden" name="exam_id" value="<?= $row['exam_id'] ?>">
                                                            <button type="submit" name="delete_exam" class="btn btn-danger btn-sm">Delete</button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endwhile; ?>
                                        </tbody>
                                    </table>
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

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <!-- Table: filters, selection, export, bulk update -->
    <script>
        $(document).ready(function() {
            const GROUPS = <?php echo json_encode($examGroups, JSON_UNESCAPED_UNICODE); ?>;
            const MASTERS = <?php echo json_encode($examMasters, JSON_UNESCAPED_UNICODE); ?>;
            const CATEGORIES = <?php echo json_encode($categoryList, JSON_UNESCAPED_UNICODE); ?>;
            const LANGUAGES = <?php echo json_encode($languageList, JSON_UNESCAPED_UNICODE); ?>;

            const selected = new Set(); // ids of ticked exams (always a subset of the filtered rows)

            function addOpt(select, value, text) {
                const o = document.createElement('option');
                o.value = value;
                o.textContent = text;
                select.appendChild(o);
            }

            function cellText(html) {
                const d = document.createElement('div');
                d.innerHTML = html == null ? '' : String(html);
                return d.textContent.trim();
            }

            // ---------- DataTable ----------
            // (rows keep their dataset values, so filters match on ids, not on displayed text)
            $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                if (settings.nTable.id !== 'table-id') return true;
                const tr = settings.aoData[dataIndex].nTr;
                if (!tr) return true;
                const ds = tr.dataset;

                const g = $('#fGroup').val();
                if (g === '__none__') {
                    if (ds.groupId !== '') return false;
                } else if (g && ds.groupId !== g) return false;

                const m = $('#fMaster').val();
                if (m === '__none__') {
                    if (ds.masterId !== '') return false;
                } else if (m && ds.masterId !== m) return false;

                const c = $('#fCategory').val();
                if (c && !ds.categoryIds.split(',').map(s => s.trim()).includes(c)) return false;

                const l = $('#fLanguage').val();
                if (l && !ds.languages.split(',').map(s => s.trim()).includes(l)) return false;

                const st = $('#fStatus').val();
                if (st && ds.status !== st) return false;
                const pd = $('#fPaid').val();
                if (pd && ds.paid !== pd) return false;
                const rs = $('#fRestricted').val();
                if (rs && ds.restricted !== rs) return false;
                const sa = $('#fShowAnswer').val();
                if (sa && ds.showAnswerFlag !== sa) return false;
                const sw = $('#fSectionWise').val();
                if (sw && ds.sectionWise !== sw) return false;
                const ct = $('#fCertification').val();
                if (ct && ds.certification !== ct) return false;

                return true;
            });

            const table = $('#table-id').DataTable({
                "order": [], // Disable initial sorting
                "pageLength": 25,
                "columnDefs": [{
                    targets: [0, -1], // checkbox + actions columns
                    orderable: false,
                    searchable: false
                }]
            });

            // ---------- Filter dropdowns ----------
            function buildGroupFilter() {
                const s = document.getElementById('fGroup');
                s.innerHTML = '';
                addOpt(s, '', 'All groups');
                GROUPS.forEach(g => addOpt(s, g.id, g.name + (g.is_active ? '' : ' (inactive)')));
                addOpt(s, '__none__', 'Not assigned');
            }

            function buildMasterFilter() {
                const s = document.getElementById('fMaster');
                const g = document.getElementById('fGroup').value;
                s.innerHTML = '';
                addOpt(s, '', 'All exam masters');
                const groupName = id => (GROUPS.find(x => x.id === id) || {}).name || '';
                if (g === '__none__') {
                    // nothing to pick; "Not assigned" below
                } else if (g) {
                    MASTERS.filter(m => String(m.group_id) === g)
                        .forEach(m => addOpt(s, m.id, m.name + (m.is_active ? '' : ' (inactive)')));
                } else {
                    MASTERS.forEach(m => addOpt(s, m.id, m.name + ' (' + groupName(m.group_id) + ')' + (m.is_active ? '' : ' - inactive')));
                }
                addOpt(s, '__none__', 'Not assigned');
            }

            function buildOtherFilters() {
                const c = document.getElementById('fCategory');
                addOpt(c, '', 'All categories');
                CATEGORIES.forEach(x => addOpt(c, x.id, x.name));
                const l = document.getElementById('fLanguage');
                addOpt(l, '', 'All languages');
                LANGUAGES.forEach(x => addOpt(l, x, x));
            }

            buildGroupFilter();
            buildMasterFilter();
            buildOtherFilters();

            $('#fGroup').on('change', function() {
                buildMasterFilter();
                table.draw();
            });
            $('#fMaster, #fCategory, #fLanguage, #fStatus, #fPaid, #fRestricted, #fShowAnswer, #fSectionWise, #fCertification').on('change', function() {
                table.draw();
            });
            $('#clearFiltersBtn').on('click', function() {
                $('#fGroup, #fMaster, #fCategory, #fLanguage, #fStatus, #fPaid, #fRestricted, #fShowAnswer, #fSectionWise, #fCertification').val('');
                buildMasterFilter();
                table.search('').draw();
            });

            // ---------- Selection ----------
            function filteredIds() {
                return table.rows({
                    search: 'applied'
                }).data().toArray().map(r => cellText(r[1]));
            }

            function pruneSelection() {
                const ok = new Set(filteredIds());
                Array.from(selected).forEach(id => {
                    if (!ok.has(id)) selected.delete(id);
                });
            }

            function syncChecks() {
                $('#table-id tbody .row-check').each(function() {
                    this.checked = selected.has(this.value);
                });
                const total = filteredIds().length;
                const all = document.getElementById('selectAll');
                all.checked = total > 0 && selected.size === total;
                all.indeterminate = selected.size > 0 && selected.size < total;

                document.getElementById('selectedBadge').textContent = selected.size + ' selected';
                document.getElementById('selectedBadge').className = 'badge ' + (selected.size ? 'bg-primary' : 'bg-secondary');
                document.getElementById('bulkUpdateBtn').disabled = selected.size === 0;
                document.getElementById('clearSelectionBtn').style.display = selected.size ? 'inline-block' : 'none';
                document.getElementById('exportSelectedBtn').classList.toggle('disabled', selected.size === 0);
            }

            // After every filter/search/page change: keep only still-visible selections
            table.on('draw', function() {
                pruneSelection();
                syncChecks();
            });

            $('#table-id tbody').on('change', '.row-check', function() {
                if (this.checked) selected.add(this.value);
                else selected.delete(this.value);
                syncChecks();
            });

            document.getElementById('selectAll').addEventListener('change', function() {
                const ids = filteredIds();
                if (this.checked) ids.forEach(id => selected.add(id));
                else ids.forEach(id => selected.delete(id));
                syncChecks();
            });

            document.getElementById('clearSelectionBtn').addEventListener('click', function() {
                selected.clear();
                syncChecks();
            });

            syncChecks();

            // ---------- Export (CSV, opens in Excel) ----------
            function csvCell(v) {
                v = String(v == null ? '' : v).trim();
                if (v === '-') v = ''; // empty group / master
                if (/^[=+@]/.test(v) || /^-\D/.test(v)) v = "'" + v; // avoid spreadsheet formula injection
                return '"' + v.replace(/"/g, '""') + '"';
            }

            function exportCsv(onlySelected) {
                const headers = $('#table-id thead th').map(function() {
                    return $(this).text().trim();
                }).get().slice(1, -1); // drop checkbox + actions columns

                let rows = table.rows({
                    search: 'applied',
                    order: 'applied'
                }).data().toArray();
                if (onlySelected) rows = rows.filter(r => selected.has(cellText(r[1])));

                if (!rows.length) {
                    alert(onlySelected ? 'No rows are selected.' : 'There are no rows to export.');
                    return;
                }

                const lines = [headers.map(csvCell).join(',')];
                rows.forEach(r => lines.push(r.slice(1, -1).map(c => csvCell(cellText(c))).join(',')));

                const blob = new Blob(['\uFEFF' + lines.join('\r\n')], {
                    type: 'text/csv;charset=utf-8;'
                });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'exams_' + new Date().toISOString().slice(0, 10) + '.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                URL.revokeObjectURL(url);
            }

            document.getElementById('exportFilteredBtn').addEventListener('click', function(e) {
                e.preventDefault();
                exportCsv(false);
            });
            document.getElementById('exportSelectedBtn').addEventListener('click', function(e) {
                e.preventDefault();
                if (!selected.size) return;
                exportCsv(true);
            });

            // ---------- Bulk update ----------
            const bulkModalEl = document.getElementById('bulkModal');
            const bulkForm = document.getElementById('bulkForm');
            const bulkGroup = document.getElementById('bulkGroup');
            const bulkMaster = document.getElementById('bulkMaster');
            const bulkMasteryInput = document.getElementById('bulkMasteryScore');
            const bulkClearMastery = document.getElementById('bulkClearMastery');

            bulkClearMastery.addEventListener('change', function() {
                bulkMasteryInput.disabled = this.checked;
                if (this.checked) bulkMasteryInput.value = '';
            });

            function buildBulkGroups() {
                bulkGroup.innerHTML = '';
                addOpt(bulkGroup, '', '- No change -');
                GROUPS.filter(g => g.is_active).forEach(g => addOpt(bulkGroup, g.id, g.name));
            }

            function buildBulkMasters() {
                bulkMaster.innerHTML = '';
                addOpt(bulkMaster, '', '- No change -');
                if (!bulkGroup.value) return;
                MASTERS.filter(m => m.is_active && String(m.group_id) === bulkGroup.value)
                    .forEach(m => addOpt(bulkMaster, m.id, m.name));
            }
            bulkGroup.addEventListener('change', buildBulkMasters);

            document.getElementById('bulkUpdateBtn').addEventListener('click', function() {
                if (!selected.size) return;
                bulkForm.reset();
                bulkMasteryInput.disabled = false;
                buildBulkGroups();
                buildBulkMasters();
                document.getElementById('bulkSubmitBtn').disabled = false;
                document.getElementById('bulkSubmitBtn').textContent = 'Apply to selected exams';

                document.getElementById('bulkCount').textContent = selected.size;
                const list = document.getElementById('bulkList');
                list.innerHTML = '';
                table.rows().data().toArray().forEach(r => {
                    const id = cellText(r[1]);
                    if (selected.has(id)) {
                        const li = document.createElement('li');
                        li.textContent = '#' + id + ' - ' + cellText(r[5]);
                        list.appendChild(li);
                    }
                });
                bootstrap.Modal.getOrCreateInstance(bulkModalEl).show();
            });

            bulkForm.addEventListener('submit', function(e) {
                const changes = [];
                const pick = (id, label) => {
                    const el = document.getElementById(id);
                    if (el.value !== '') changes.push(label + ': ' + el.options[el.selectedIndex].text);
                };
                pick('bulkMaster', 'Exam master');
                pick('bulkStatus', 'Status');
                pick('bulkShowAnswer', 'Show answers');
                pick('bulkRestricted', 'Restricted');
                pick('bulkPaid', 'Paid');
                pick('bulkSectionWise', 'Section-wise');
                pick('bulkCertification', 'Certification course');
                const dur = document.getElementById('bulkDuration').value.trim();
                if (dur !== '') changes.push('Duration: ' + dur + ' min');
                if (bulkClearMastery.checked) {
                    if (document.getElementById('bulkCertification').value === '1') {
                        e.preventDefault();
                        alert('Mastery Score (%) is required for Certification Courses and cannot be cleared.');
                        return;
                    }
                    changes.push('Mastery Score (%): Clear (NULL)');
                } else {
                    const ms = bulkMasteryInput.value.trim();
                    if (ms !== '') {
                        const msNum = Number(ms);
                        if (Number.isNaN(msNum) || msNum < 0 || msNum > 100) {
                            e.preventDefault();
                            alert('Mastery Score (%) must be between 0 and 100.');
                            return;
                        }
                        changes.push('Mastery Score (%): ' + ms + '%');
                    }
                }
                const langs = Array.from(document.getElementById('bulkLanguage').selectedOptions).map(o => o.value);
                if (langs.length) changes.push('Language: ' + langs.join(', '));

                if (!changes.length) {
                    e.preventDefault();
                    alert('Please change at least one field.');
                    return;
                }
                if (!confirm('Update ' + selected.size + ' exam(s)?\n\n' + changes.join('\n') + '\n\nAll other fields stay as they are.')) {
                    e.preventDefault();
                    return;
                }

                // Add the selected ids to the form
                const box = document.getElementById('bulkIdInputs');
                box.innerHTML = '';
                selected.forEach(id => {
                    const i = document.createElement('input');
                    i.type = 'hidden';
                    i.name = 'exam_ids[]';
                    i.value = id;
                    box.appendChild(i);
                });
                document.getElementById('bulkSubmitBtn').disabled = true;
                document.getElementById('bulkSubmitBtn').textContent = 'Updating...';
            });
        });
    </script>

    <!-- Add/Edit Exam Modal -->
    <div class="modal fade show" id="examModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="examModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="examModalLabel">Add/Edit Exam</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <form id="examForm" action="#" method="POST">
                    <div class="modal-body">
                        <!-- Toggle Switch Button -->
                        <div class="d-flex justify-content-end align-items-center mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="editToggle">
                                <label class="form-check-label" for="editToggle">Edit Mode</label>
                            </div>
                        </div>
                        <input type="hidden" name="id" id="examId">

                        <!-- Exam Group (only used to filter the Exam Master list, not saved) -->
                        <div class="mb-3">
                            <label for="examGroup" class="form-label">Exam Group</label>
                            <select class="form-select" id="examGroup" required>
                                <option value="">Select a group</option>
                            </select>
                            <div class="form-text">For example: Civil Services, Banking, SSC, IT, AI.</div>
                        </div>

                        <!-- Exam Master (saved as exam_master_id) -->
                        <div class="mb-3">
                            <label for="examMaster" class="form-label">Exam Master</label>
                            <select class="form-select" id="examMaster" name="exam_master_id" required>
                                <option value="">Select a group first</option>
                            </select>
                            <div class="form-text">For example: UPSC CSE, SBI PO, SSC CGL, TCS NQT.</div>
                        </div>

                        <!-- Exam Name -->
                        <div class="mb-3">
                            <label for="examName" class="form-label">Exam Name</label>
                            <input type="text" class="form-control" id="examName" name="name" required>
                        </div>

                        <!-- Course ID (initially disabled and not required) -->
                        <div class="mb-3">
                            <label for="courseId" class="form-label">Course ID</label>
                            <input type="text" class="form-control" id="courseId" name="courseId">
                            <div class="form-text">
                                Enter the Course/WBT ID to link it with iExplore Learner.
                            </div>
                        </div>

                        <!-- Total Questions -->
                        <div class="mb-3">
                            <label for="totalQuestions" class="form-label">Total Questions</label>
                            <input type="number" class="form-control" id="totalQuestions" name="total_questions" required>
                        </div>

                        <!-- Total Duration -->
                        <div class="mb-3">
                            <label for="totalDuration" class="form-label">Total Duration (minutes)</label>
                            <input type="number" class="form-control" id="totalDuration" name="total_duration" required>
                        </div>

                        <!-- Mastery Score (%) -->
                        <div class="mb-3">
                            <label for="masteryScore" class="form-label">Mastery Score (%) <span id="masteryRequiredStar" class="text-danger d-none">*</span></label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="100" class="form-control" id="masteryScore" name="mastery_score" placeholder="e.g. 75 (optional unless Certification Course)">
                                <span class="input-group-text">%</span>
                            </div>
                            <div class="form-text" id="masteryScoreHelp">Minimum percentage required to pass (optional unless Certification Course is checked).</div>
                        </div>

                        <!-- Categories -->
                        <div class="mb-3">
                            <label for="categories" class="form-label">Categories</label>
                            <select class="form-select" id="categories" name="categories[]" multiple required>
                                <?php while ($cat = pg_fetch_assoc($categoriesResult)): ?>
                                    <option value="<?= $cat['id'] ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <!-- Informational Block for Category-wise Question Counts -->
                        <div id="infoBlock" class="mb-3">
                            <h6>Question count by category</h6>
                            <ul id="infoList"></ul>
                        </div>

                        <!-- Question Count per Category -->
                        <div id="questionCountContainer" class="mb-3">
                            <!-- Dynamically generated question count inputs will go here -->
                        </div>

                        <!-- Status -->
                        <div class="mb-3">
                            <label for="status" class="form-label">Status</label>
                            <select class="form-select" id="status" name="status" required>
                                <option value="true">Active</option>
                                <option value="false">Inactive</option>
                            </select>
                        </div>

                        <!-- Language (Multi-Select Dropdown) -->
                        <div class="mb-3">
                            <label for="language" class="form-label">Language</label>
                            <select class="form-select" id="language" name="language[]" multiple required>
                                <?php
                                $languageQuery = "SELECT DISTINCT q_language FROM test_questions";
                                $languageResult = pg_query($con, $languageQuery);
                                while ($lang = pg_fetch_assoc($languageResult)) {
                                    echo '<option value="' . htmlspecialchars($lang['q_language']) . '">' . htmlspecialchars($lang['q_language']) . '</option>';
                                }
                                ?>
                            </select>
                        </div>

                        <!-- Show Answer (Boolean) -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="showAnswer" name="show_answer" value='1'>
                            <label class="form-check-label" for="showAnswer">Show Answers After Exam</label>
                        </div>

                        <!-- Is Restricted (Boolean) -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="isRestricted" name="is_restricted" value='1'>
                            <label class="form-check-label" for="isRestricted">Restrict Exam Access</label>
                        </div>

                        <!-- Is Paid (Boolean) -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="isPaid" name="is_paid" value='1'>
                            <label class="form-check-label" for="isPaid">Paid Exam</label>
                        </div>

                        <!-- Section-wise (Boolean) -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="sectionWise" name="section_wise" value='1'>
                            <label class="form-check-label" for="sectionWise">Section-wise Exam</label>
                        </div>

                        <!-- Is Certification Course (Boolean) -->
                        <div class="mb-3 form-check">
                            <input type="checkbox" class="form-check-input" id="isCertificationCourse" name="is_certification_course" value='1'>
                            <label class="form-check-label" for="isCertificationCourse">Certification Course</label>
                        </div>
                    </div>

                    <!-- Modal Footer -->
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bulk Update Modal -->
    <div class="modal fade" id="bulkModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="bulkModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <form id="bulkForm" method="POST" action="#">
                    <input type="hidden" name="bulk_update" value="1">
                    <div id="bulkIdInputs"></div>

                    <div class="modal-header">
                        <h5 class="modal-title" id="bulkModalLabel">Bulk Update</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body">
                        <div class="alert alert-info">
                            Updating <strong id="bulkCount">0</strong> exam(s). Only the fields you change below are updated;
                            everything else stays as it is.
                        </div>
                        <details class="mb-3">
                            <summary>Show selected exams</summary>
                            <ul id="bulkList" class="small mb-0 mt-2" style="max-height:140px; overflow:auto;"></ul>
                        </details>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="bulkGroup" class="form-label">Exam Group</label>
                                <select id="bulkGroup" class="form-select"></select>
                                <div class="form-text">Pick a group to choose its exam master.</div>
                            </div>
                            <div class="col-md-6">
                                <label for="bulkMaster" class="form-label">Exam Master</label>
                                <select id="bulkMaster" name="bulk_exam_master_id" class="form-select"></select>
                            </div>

                            <div class="col-md-6">
                                <label for="bulkStatus" class="form-label">Status</label>
                                <select id="bulkStatus" name="bulk_status" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="true">Active</option>
                                    <option value="false">Inactive</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="bulkDuration" class="form-label">Total Duration (minutes)</label>
                                <input type="number" min="1" id="bulkDuration" name="bulk_total_duration" class="form-control" placeholder="Leave blank for no change">
                            </div>

                            <div class="col-md-4">
                                <label for="bulkShowAnswer" class="form-label">Show Answers After Exam</label>
                                <select id="bulkShowAnswer" name="bulk_show_answer" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="1">Yes</option>
                                    <option value="0">No</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="bulkRestricted" class="form-label">Restrict Exam Access</label>
                                <select id="bulkRestricted" name="bulk_is_restricted" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="1">Yes</option>
                                    <option value="0">No</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="bulkPaid" class="form-label">Paid Exam</label>
                                <select id="bulkPaid" name="bulk_is_paid" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="1">Yes</option>
                                    <option value="0">No</option>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label for="bulkSectionWise" class="form-label">Section-wise Exam</label>
                                <select id="bulkSectionWise" name="bulk_section_wise" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="1">Yes</option>
                                    <option value="0">No</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="bulkCertification" class="form-label">Certification Course</label>
                                <select id="bulkCertification" name="bulk_is_certification_course" class="form-select">
                                    <option value="">- No change -</option>
                                    <option value="1">Yes</option>
                                    <option value="0">No</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="bulkMasteryScore" class="form-label">Mastery Score (%)</label>
                                <div class="input-group">
                                    <input type="number" step="0.01" min="0" max="100" id="bulkMasteryScore" name="bulk_mastery_score" class="form-control" placeholder="0 - 100">
                                    <span class="input-group-text">%</span>
                                </div>
                                <div class="form-check mt-1">
                                    <input class="form-check-input" type="checkbox" id="bulkClearMastery" name="bulk_clear_mastery_score" value="1">
                                    <label class="form-check-label small" for="bulkClearMastery">Clear mastery score (NULL)</label>
                                </div>
                            </div>

                            <div class="col-12">
                                <label for="bulkLanguage" class="form-label">Language</label>
                                <select id="bulkLanguage" name="bulk_language[]" class="form-select" multiple>
                                    <?php foreach ($languageList as $lang) : ?>
                                        <option value="<?= htmlspecialchars($lang) ?>"><?= htmlspecialchars($lang) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Leave empty for no change. If you select languages, they replace the existing ones on every selected exam.</div>
                            </div>
                        </div>
                        <p class="text-muted small mt-3 mb-0">
                            Name, Course ID, categories and question counts are not part of bulk update. Edit those one exam at a time.
                        </p>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="bulkSubmitBtn">Apply to selected exams</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const examModal = new bootstrap.Modal(document.getElementById('examModal'));
            const addExamBtn = document.getElementById('addExamBtn');
            const categoriesSelect = document.getElementById('categories');
            const questionCountContainer = document.getElementById('questionCountContainer');
            const infoBlock = document.getElementById('infoBlock');
            const infoList = document.getElementById('infoList');
            const masteryScoreInput = document.getElementById('masteryScore');
            const certCourseCheckbox = document.getElementById('isCertificationCourse');
            const masteryRequiredStar = document.getElementById('masteryRequiredStar');
            const masteryScoreHelp = document.getElementById('masteryScoreHelp');

            function syncMasteryRequirement() {
                const isCert = certCourseCheckbox.checked;
                masteryScoreInput.required = isCert;
                masteryRequiredStar.classList.toggle('d-none', !isCert);
                masteryScoreHelp.textContent = isCert ?
                    'Required for Certification Courses: enter the minimum percentage (0 - 100%) needed to earn the certificate.' :
                    'Minimum percentage (0 - 100%) required to pass (optional unless Certification Course is checked).';
            }

            certCourseCheckbox.addEventListener('change', syncMasteryRequirement);

            // ----- Exam group -> exam master (dependent dropdowns) -----
            const examGroups = <?php echo json_encode($examGroups, JSON_UNESCAPED_UNICODE); ?>;
            const examMasters = <?php echo json_encode($examMasters, JSON_UNESCAPED_UNICODE); ?>;
            const groupSelect = document.getElementById('examGroup');
            const masterSelect = document.getElementById('examMaster');

            function addOption(select, value, text) {
                const opt = document.createElement('option');
                opt.value = value;
                opt.textContent = text;
                select.appendChild(opt);
            }

            // Show active groups (plus the currently selected one, even if it was deactivated)
            function populateGroups(selectedGroupId) {
                groupSelect.innerHTML = '';
                addOption(groupSelect, '', 'Select a group');
                examGroups.forEach(g => {
                    if (g.is_active || String(g.id) === String(selectedGroupId)) {
                        addOption(groupSelect, g.id, g.name + (g.is_active ? '' : ' (inactive)'));
                    }
                });
                groupSelect.value = selectedGroupId ? String(selectedGroupId) : '';
            }

            // Show active masters of the chosen group (plus the currently selected one)
            function populateMasters(groupId, selectedMasterId) {
                masterSelect.innerHTML = '';
                if (!groupId) {
                    addOption(masterSelect, '', 'Select a group first');
                    return;
                }
                addOption(masterSelect, '', 'Select an exam master');
                examMasters
                    .filter(m => String(m.group_id) === String(groupId))
                    .forEach(m => {
                        if (m.is_active || String(m.id) === String(selectedMasterId)) {
                            addOption(masterSelect, m.id, m.name + (m.is_active ? '' : ' (inactive)'));
                        }
                    });
                masterSelect.value = selectedMasterId ? String(selectedMasterId) : '';
            }

            groupSelect.addEventListener('change', function() {
                populateMasters(this.value, '');
            });

            // Function to generate question count inputs
            function generateQuestionCountInputs(questionCounts = {}) {
                questionCountContainer.innerHTML = ''; // Clear existing inputs
                const selectedCategories = Array.from(categoriesSelect.selectedOptions).map(option => option.value);

                selectedCategories.forEach(categoryId => {
                    const categoryName = categoriesSelect.querySelector(`option[value="${categoryId}"]`).textContent;
                    const count = questionCounts[categoryId] || 0; // Use the provided count or default to 0

                    const inputGroup = document.createElement('div');
                    inputGroup.className = 'mb-3';

                    const label = document.createElement('label');
                    label.className = 'form-label';
                    label.textContent = `Number of Questions for ${categoryName}`;
                    inputGroup.appendChild(label);

                    const input = document.createElement('input');
                    input.type = 'number';
                    input.className = 'form-control';
                    input.name = `question_count[${categoryId}]`;
                    input.required = true;
                    input.min = 0;
                    input.value = count;
                    inputGroup.appendChild(input);

                    questionCountContainer.appendChild(inputGroup);
                });
            }

            // Function to populate informational block
            function populateInfoBlock(questionCounts = {}) {
                infoList.innerHTML = ''; // Clear existing info
                for (const [categoryId, count] of Object.entries(questionCounts)) {
                    const categoryName = categoriesSelect.querySelector(`option[value="${categoryId}"]`).textContent;
                    const listItem = document.createElement('li');
                    listItem.textContent = `${categoryName}: ${count} questions`;
                    infoList.appendChild(listItem);
                }
            }

            // Handle Add Exam Button Click
            addExamBtn.addEventListener("click", function() {
                // Reset form fields
                document.getElementById('examForm').reset(); // Reset all input fields
                document.getElementById('examId').value = ''; // Ensure exam ID is empty

                // Reset group / master dropdowns
                populateGroups('');
                populateMasters('', '');

                // Reset category and language selections
                categoriesSelect.querySelectorAll('option').forEach(option => option.selected = false);
                document.getElementById('language').querySelectorAll('option').forEach(option => option.selected = false);

                // Clear question count inputs and info block
                questionCountContainer.innerHTML = '';
                infoList.innerHTML = '';
                syncMasteryRequirement();

                // Open modal
                examModal.show();
            });

            // Handle Category Selection Change
            categoriesSelect.addEventListener('change', function() {
                generateQuestionCountInputs();
            });

            // Handle Edit Exam Button Click
            document.querySelectorAll('.edit-exam').forEach(button => {
                button.addEventListener('click', function() {
                    const examId = this.dataset.id;
                    const examName = this.dataset.name;
                    const courseId = this.dataset.course_id;
                    const groupId = this.dataset.groupId || '';
                    const examMasterId = this.dataset.examMasterId || '';
                    const totalQuestions = this.dataset.totalQuestions;
                    const totalDuration = this.dataset.totalDuration;
                    const status = this.dataset.status;
                    const showAnswer = this.dataset.showAnswer === 'true';
                    const isRestricted = this.dataset.isRestricted === 'true';
                    const isPaid = this.dataset.isPaid === 'true';
                    const sectionWise = this.dataset.sectionWise === 'true';
                    const masteryScore = this.dataset.masteryScore || '';
                    const isCertificationCourse = this.dataset.isCertificationCourse === 'true';

                    // Get selected categories and question counts
                    const selectedCategories = this.dataset.categories.split(',').map(category => category.trim());
                    const questionCounts = this.dataset.questionCounts.split(',').reduce((acc, count, index) => {
                        acc[selectedCategories[index]] = count.trim();
                        return acc;
                    }, {});
                    const selectedLanguages = this.dataset.language ? this.dataset.language.split(',').map(lang => lang.trim()) : [];

                    document.getElementById('examId').value = examId;
                    document.getElementById('examName').value = examName;
                    document.getElementById('courseId').value = courseId;
                    document.getElementById('totalQuestions').value = totalQuestions;
                    document.getElementById('totalDuration').value = totalDuration;
                    document.getElementById('masteryScore').value = masteryScore;
                    document.getElementById('status').value = status === 'true' ? 'true' : 'false';

                    // Set group + exam master selections
                    populateGroups(groupId);
                    populateMasters(groupId, examMasterId);

                    // Set language selections
                    const languageSelect = document.getElementById('language');
                    for (let option of languageSelect.options) {
                        option.selected = selectedLanguages.includes(option.value.trim());
                    }

                    // Set checkboxes
                    document.getElementById('showAnswer').checked = showAnswer;
                    document.getElementById('isRestricted').checked = isRestricted;
                    document.getElementById('isPaid').checked = isPaid;
                    document.getElementById('sectionWise').checked = sectionWise;
                    document.getElementById('isCertificationCourse').checked = isCertificationCourse;
                    syncMasteryRequirement();

                    // Set category selections
                    for (let option of categoriesSelect.options) {
                        option.selected = selectedCategories.includes(option.value.trim());
                    }

                    // Generate question count inputs for selected categories with existing data
                    generateQuestionCountInputs(questionCounts);

                    // Populate informational block with existing data
                    populateInfoBlock(questionCounts);

                    // Show modal
                    examModal.show();
                });
            });

            // Validate total questions and mastery score % before form submission
            document.getElementById('examForm').addEventListener('submit', function(event) {
                const totalQuestions = parseInt(document.getElementById('totalQuestions').value, 10);
                const questionCounts = Array.from(document.querySelectorAll('input[name^="question_count"]'))
                    .map(input => parseInt(input.value, 10))
                    .reduce((sum, count) => sum + count, 0);

                if (questionCounts !== totalQuestions) {
                    event.preventDefault();
                    alert('The total number of questions does not match the sum of questions per category.');
                    return;
                }

                const msRaw = masteryScoreInput.value.trim();
                if (certCourseCheckbox.checked && msRaw === '') {
                    event.preventDefault();
                    alert('Mastery Score (%) is required for Certification Courses.');
                    return;
                }
                if (msRaw !== '') {
                    const msNum = Number(msRaw);
                    if (Number.isNaN(msNum) || msNum < 0 || msNum > 100) {
                        event.preventDefault();
                        alert('Mastery Score (%) must be between 0 and 100.');
                    }
                }
            });

            // Initial state of the dropdowns
            populateGroups('');
            populateMasters('', '');
            syncMasteryRequirement();
        });
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const editToggle = document.getElementById('editToggle');
            const examForm = document.getElementById('examForm');
            const formElements = examForm.querySelectorAll('input, select, textarea, button');
            const questionCountContainer = document.getElementById('questionCountContainer');

            // Function to enable/disable form elements
            function toggleFormEditable(isEditable) {
                formElements.forEach(element => {
                    if (element !== editToggle) { // Exclude the toggle switch itself
                        element.disabled = !isEditable;
                    }
                });

                // Handle dynamically generated inputs inside questionCountContainer
                const dynamicInputs = questionCountContainer.querySelectorAll('input, select, textarea');
                dynamicInputs.forEach(input => {
                    input.disabled = !isEditable;
                });
            }

            // Initial state: form is disabled
            toggleFormEditable(false);

            // Add event listener to the toggle switch
            editToggle.addEventListener('change', function() {
                toggleFormEditable(this.checked);
            });

            // Observer to watch for changes in the questionCountContainer
            const observer = new MutationObserver(function(mutationsList) {
                mutationsList.forEach(mutation => {
                    if (mutation.type === 'childList') {
                        // If new inputs are added, disable/enable them based on the toggle state
                        const dynamicInputs = questionCountContainer.querySelectorAll('input, select, textarea');
                        dynamicInputs.forEach(input => {
                            input.disabled = !editToggle.checked;
                        });
                    }
                });
            });

            // Start observing the questionCountContainer for changes
            observer.observe(questionCountContainer, {
                childList: true,
                subtree: true
            });
        });
    </script>
</body>

</html>