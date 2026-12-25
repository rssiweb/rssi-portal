<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

header('Content-Type: application/json');
if (!isLoggedIn("aid")) {
    http_response_code(401);
    echo '[]';
    exit;
}

validation();

// Course search for pickers: [{id, text}], up to 10 matches by name or ID
$searchTerm = trim((string) ($_GET['q'] ?? ''));
$like = '%' . addcslashes($searchTerm, '%_\\') . '%';
$result = pg_query_params($con, "SELECT courseid, coursename FROM wbt WHERE coursename ILIKE $1 OR courseid ILIKE $1 ORDER BY coursename LIMIT 10", [$like]);

$data = [];
if ($result) {
    while ($row = pg_fetch_assoc($result)) {
        $data[] = ["id" => $row['courseid'], "text" => $row['courseid'] . ' - ' . $row['coursename']];
    }
}
echo json_encode($data);
