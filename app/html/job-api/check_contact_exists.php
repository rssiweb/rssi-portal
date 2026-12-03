<?php
// job-api/check_contact_exists.php
// Called by: $.getJSON(API_BASE + 'check_contact_exists.php', { contact: val })
// Returns JSON: { success, valid, exists }

require_once __DIR__ . "/../../bootstrap.php";   // provides $con (pg connection), same as the reset page

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// CORS: page is on rssi.in, API is on login.rssi.in (and localhost for testing)
$allowedOrigins = [
    'https://rssi.in',
    'https://www.rssi.in',
    'http://localhost',
    'http://localhost:8082',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}

// 1. Validate input: exactly 10 digits
$contact = preg_replace('/\D/', '', $_GET['contact'] ?? '');

if (!preg_match('/^\d{10}$/', $contact)) {
    echo json_encode(['success' => true, 'valid' => false, 'exists' => false]);
    exit;
}

// 2. Look up in job_seeker_data
$q = pg_query_params(
    $con,
    "SELECT 1 FROM job_seeker_data WHERE contact = $1 LIMIT 1",
    [$contact]
);

if ($q === false) {
    error_log('check_contact_exists: ' . pg_last_error($con));
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error']);
    exit;
}

echo json_encode([
    'success' => true,
    'valid'   => true,
    'exists'  => pg_num_rows($q) > 0,
]);
