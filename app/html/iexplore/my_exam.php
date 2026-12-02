<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util_iexplore.php");
require_once __DIR__ . "/certificate_config.php";

if (!isLoggedIn("eid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}

validation();
?>
<?php

// Handle filters
$exam_name_filter = $_GET['exam_name'] ?? '';
$start_date = $_GET['start_date'] ?? '';
$end_date = $_GET['end_date'] ?? '';

// Default date range: One month ending with the current date
if (empty($start_date) || empty($end_date)) {
    $end_date = date('Y-m-d');
    $start_date = date('Y-m-d', strtotime('-1 month'));
}

// Build query with filters
$query = "SELECT 
            uexam.id AS attempt_id, 
            exam.id AS exam_id, 
            exam.name AS exam_name, 
            exam.total_questions,
            exam.mastery_score,
            exam.is_certification_course,
            uexam.score,
            s.id AS session_name, 
            s.status AS session_status, 
            TO_CHAR(uexam.created_at, 'DD-MM-YYYY HH24:MI:SS') AS exam_date
          FROM test_user_exams uexam
          JOIN test_exams exam ON uexam.exam_id = exam.id
          JOIN test_user_sessions s ON s.user_exam_id = uexam.id
          WHERE uexam.user_id = $1";

$conditions = [];
$params = [$id];
$paramIndex = 2;

if (!empty($exam_name_filter)) {
    $conditions[] = "exam.name ILIKE $" . $paramIndex++;
    $params[] = '%' . $exam_name_filter . '%';
}

if (!empty($start_date)) {
    $conditions[] = "uexam.created_at >= $" . $paramIndex++;
    $params[] = $start_date;
}

if (!empty($end_date)) {
    // Include the entire end date by adding one day and comparing less than
    $conditions[] = "uexam.created_at < $" . $paramIndex++;
    $params[] = date('Y-m-d', strtotime($end_date . ' +1 day'));
}

if ($conditions) {
    $query .= " AND " . implode(" AND ", $conditions);
}

$query .= " ORDER BY uexam.created_at DESC";

$result = pg_query_params($con, $query, $params);

if (!$result) {
    echo "Error in fetching exam data.";
    exit;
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
    <title>My Exam</title>
    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600&display=swap" rel="stylesheet">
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
    <?php include 'header.php'; ?>
    <main class="container py-5">
        <div class="row g-4">
            <!-- Enhanced Filter Section -->

            <!-- Modern Exam Grid -->
            <div class="container mt-4">
                <!-- <h2>My Exams</h2> -->

                <!-- Filter Form -->
                <form method="get" class="mb-3">
                    <div class="row gx-2">
                        <div class="col-md-3">
                            <input type="text" name="exam_name" class="form-control"
                                placeholder="Search by exam name (partial match)"
                                value="<?= htmlspecialchars($exam_name_filter) ?>">
                            <small class="text-muted">Search by exam name</small>
                        </div>
                        <div class="col-md-3">
                            <input type="date" name="start_date" class="form-control"
                                value="<?= htmlspecialchars($start_date) ?>">
                            <small class="text-muted">Start date (inclusive)</small>
                        </div>
                        <div class="col-md-3">
                            <input type="date" name="end_date" class="form-control"
                                value="<?= htmlspecialchars($end_date) ?>">
                            <small class="text-muted">End date (inclusive)</small>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary">Apply Filters</button>
                        </div>
                    </div>
                </form>

                <!-- Exam Records Table -->
                <div class="table-responsive">
                    <table class="table" id="table-id">
                        <thead>
                            <tr>
                                <th>Session ID</th>
                                <th>Exam ID</th>
                                <th>Exam Name</th>
                                <th>Date Taken</th>
                                <th>Score</th>
                                <th>Analysis</th>
                                <th>Certificate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (pg_num_rows($result) > 0): ?>
                                <?php while ($row = pg_fetch_assoc($result)):
                                    $pct = ($row['session_status'] === 'submitted')
                                        ? certCalculatePercentage($row['score'], $row['total_questions'])
                                        : null;
                                    $isCertCourse = ($row['is_certification_course'] === 't');
                                    $hasMastery = ($row['mastery_score'] !== null && $row['mastery_score'] !== '');
                                    $certEligible = certIsEligible(
                                        $row['session_status'],
                                        $row['is_certification_course'],
                                        $row['mastery_score'],
                                        $row['score'],
                                        $row['total_questions']
                                    );
                                ?>
                                    <tr>
                                        <td><?= htmlspecialchars($row['session_name']) ?></td>
                                        <td><?= htmlspecialchars($row['exam_id']) ?></td>
                                        <td>
                                            <?= htmlspecialchars($row['exam_name']) ?>
                                            <?php if ($isCertCourse): ?>
                                                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1">Certification</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= (new DateTime($row['exam_date']))->format('d/m/Y h:i A') ?></td>
                                        <td>
                                            <?= htmlspecialchars((string)$row['score']) ?>
                                            <?php if ($pct !== null): ?>
                                                <span class="text-muted small">(<?= htmlspecialchars(certFormatPercent($pct)) ?>)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            if ($row['session_status'] === 'submitted') {
                                                echo '<a href="exam_analysis.php?session_name=' . urlencode($row['session_name']) . '" class="btn btn-outline-primary btn-sm">View Analysis</a>';
                                            } else {
                                                echo '<a href="exam.php?exam_id=' . urlencode($row['exam_id']) . '&session_name=' . urlencode($row['session_name']) . '" class="btn btn-outline-primary btn-sm">View/Resume Exam</a>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <?php if ($certEligible): ?>
                                                <a href="certificate.php?session_name=<?= urlencode($row['session_name']) ?>"
                                                    target="_blank"
                                                    class="btn btn-success btn-sm">
                                                    <i class="bi bi-award me-1"></i>Download Certificate
                                                </a>
                                            <?php elseif ($row['session_status'] === 'submitted' && $isCertCourse && $hasMastery): ?>
                                                <span class="badge bg-light text-secondary border">
                                                    Needs <?= htmlspecialchars(certFormatPercent((float)$row['mastery_score'])) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </main>

    <?php include 'footer.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            <?php if (!empty($result)) : ?>
                $('#table-id').DataTable({
                    "order": [],
                    "columnDefs": [{
                        targets: [-1, -2],
                        orderable: false,
                        searchable: false
                    }]
                });
            <?php endif; ?>
        });
    </script>
</body>

</html>