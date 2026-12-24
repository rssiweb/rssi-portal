<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only: refuse requests from anyone who is not logged in.
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Your session has ended. Please log in again.', 'message' => 'Your session has ended. Please log in again.']);
    exit;
}

header('Content-Type: application/json');

try {
    $selectedAcademicYear = isset($_GET['academic_year']) ? $_GET['academic_year'] : '';

    if (empty($selectedAcademicYear)) {
        $currentYear = date('Y');
        $currentMonth = date('n');
        $selectedAcademicYear = ($currentMonth >= 4) ? $currentYear . '-' . ($currentYear + 1) : ($currentYear - 1) . '-' . $currentYear;
    }

    if (!preg_match('/^(\d{4})-(\d{4})$/', $selectedAcademicYear, $ym)) {
        throw new Exception('Invalid academic year');
    }
    [, $startYear, $endYear] = $ym;

    $query = "SELECT 
                TO_CHAR(record_date, 'Mon') AS month,
                EXTRACT(MONTH FROM record_date) AS month_num,
                AVG(height_cm) AS avg_height,
                AVG(weight_kg) AS avg_weight
              FROM student_health_records
              WHERE record_date BETWEEN $1 AND $2
              GROUP BY month, month_num
              ORDER BY month_num";

    $result = pg_query_params($con, $query, ["$startYear-04-01", "$endYear-03-31"]);

    $months = [];
    $avg_height = [];
    $avg_weight = [];

    while ($row = pg_fetch_assoc($result)) {
        $months[] = $row['month'];
        $avg_height[] = round($row['avg_height'], 1);
        $avg_weight[] = round($row['avg_weight'], 1);
    }

    echo json_encode([
        'months' => $months,
        'avg_height' => $avg_height,
        'avg_weight' => $avg_weight
    ]);
} catch (Exception $e) {
    echo json_encode([
        'error' => $e->getMessage()
    ]);
}
