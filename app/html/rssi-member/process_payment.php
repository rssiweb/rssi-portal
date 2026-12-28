<?php
require_once __DIR__ . "/../../bootstrap.php";

// Member portal only: refuse requests from anyone who is not logged in.
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Your session has ended. Please log in again.', 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");

// Set JSON header for all responses
header('Content-Type: application/json');

// Validate request method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// Function to clean and unique array parameters
function cleanArrayParam($param)
{
    if (is_array($param)) {
        // Remove empty values and get unique values
        return array_unique(array_filter($param, function ($value) {
            return $value !== '' && $value !== null;
        }));
    }
    return $param;
}

// Get and validate all required parameters - with proper array handling
$redirectParams = [
    'status' => $_REQUEST['status'] ?? 'Active',
    'location' => $_REQUEST['location'] ?? '',
    'month_year' => $_REQUEST['month_year'] ?? date('Y-m'), // e.g., 2025-02
    'search_term' => $_REQUEST['search_term'] ?? ''
];

// Handle category parameter (can be array or string)
if (isset($_REQUEST['category'])) {
    $redirectParams['category'] = is_array($_REQUEST['category'])
        ? cleanArrayParam($_REQUEST['category'])
        : [$_REQUEST['category']];
} else {
    $redirectParams['category'] = [];
}

// Handle class parameter (can be array or string)
if (isset($_REQUEST['class'])) {
    $redirectParams['class'] = is_array($_REQUEST['class'])
        ? cleanArrayParam($_REQUEST['class'])
        : [$_REQUEST['class']];
} else {
    $redirectParams['class'] = [];
}

// Handle student_ids parameter - ensure unique values
if (isset($_REQUEST['student_ids'])) {
    $redirectParams['student_ids'] = is_array($_REQUEST['student_ids'])
        ? cleanArrayParam($_REQUEST['student_ids'])
        : [$_REQUEST['student_ids']];
} else {
    $redirectParams['student_ids'] = [];
}

// Improved function to build redirect URL with proper parameter handling
function buildRedirectUrl($params)
{
    $queryParts = [];

    foreach ($params as $key => $value) {
        if (is_array($value)) {
            // Handle array parameters (like student_ids[])
            foreach (array_unique($value) as $item) {
                if ($item !== '' && $item !== null) {
                    $queryParts[] = urlencode($key . '[]') . '=' . urlencode($item);
                }
            }
        } elseif ($value !== '' && $value !== null) {
            $queryParts[] = urlencode($key) . '=' . urlencode($value);
        }
    }

    return 'fee_collection.php?' . implode('&', $queryParts);
}

// Sanitize inputs
// Values go to the database as query parameters, so they are used as typed
$studentId = (string)($_POST['student_id'] ?? '');
$month = (string)($_POST['month'] ?? '');
$year = (string)($_POST['year'] ?? '');
$paymentDate = !empty($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
$collectedBy = (string)($_POST['collected_by'] ?? '');
$notes = !empty($_POST['notes']) ? trim((string)$_POST['notes']) : null;
// Only an Admin may record a payment in someone else's name
if (($role ?? '') !== 'Admin' || $collectedBy === '') {
    $collectedBy = (string)$associatenumber;
}

$paymentAmounts = $_POST['payment_amounts'] ?? [];
$paymentMethods = $_POST['payment_methods'] ?? [];
$referenceNumbers = $_POST['reference_numbers'] ?? [];

// Validate payment date
if (!DateTime::createFromFormat('Y-m-d', $paymentDate)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid payment date format (YYYY-MM-DD required)',
        'redirect' => 'fee_collection.php?' . http_build_query($redirectParams)
    ]);
    exit;
}

// Validate at least one payment amount > 0
if ($paymentDate > date('Y-m-d')) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Payment date cannot be in the future',
        'redirect' => buildRedirectUrl($redirectParams)
    ]);
    exit;
}

// The month must be open for collection (no record = locked)
include_once __DIR__ . "/../../util/fee_lock_util.php";
fl_auto_sync($con);   // a new month opens by itself, finished months lock (once a month)
$lockRow = pg_fetch_assoc(pg_query_params($con, "SELECT is_locked FROM fee_collection_lock WHERE month = $1 AND year = $2", [$month, $year]));
if (!$lockRow || $lockRow['is_locked'] === 't') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => "Fee collection is locked for $month $year",
        'redirect' => buildRedirectUrl($redirectParams)
    ]);
    exit;
}

$hasPayment = false;
foreach ($paymentAmounts as $amount) {
    if ((float)$amount > 0) {
        $hasPayment = true;
        break;
    }
}
if (!$hasPayment) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'At least one payment amount must be greater than 0',
        'redirect' => 'fee_collection.php?' . http_build_query($redirectParams)
    ]);
    exit;
}

// Validate online payments have reference numbers
foreach ($paymentMethods as $categoryId => $method) {
    $amount = (float)($paymentAmounts[$categoryId] ?? 0);
    if ($method === 'online' && $amount > 0 && empty($referenceNumbers[$categoryId])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Reference number is required for online payments',
            'redirect' => 'fee_collection.php?' . http_build_query($redirectParams)
        ]);
        exit;
    }
}

// Start transaction
if (!pg_query($con, "BEGIN")) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to start database transaction',
        'redirect' => 'fee_collection.php?' . http_build_query($redirectParams)
    ]);
    exit;
}

try {

    // Prepare payment insert statement
    $insertQuery = "INSERT INTO fee_payments 
               (student_id, academic_year, month, category_id, amount, 
                payment_type, transaction_id, 
                collected_by, collection_date, notes)
               VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)";
    $stmt = pg_prepare($con, "insert_payment", $insertQuery);
    if (!$stmt) {
        throw new Exception("Failed to prepare payment insert statement");
    }

    // Process each category payment
    $processedPayments = 0;
    foreach ($paymentAmounts as $categoryId => $amount) {
        $amount = (float)$amount;
        if ($amount <= 0) continue;

        $method = $paymentMethods[$categoryId] ?? 'cash';
        $refNo = ($method === 'online') ? ($referenceNumbers[$categoryId] ?? '') : null;

        $params = [
            $studentId,
            $year,
            $month,
            $categoryId,
            $amount,
            $method,
            $refNo,
            $collectedBy,
            $paymentDate,
            $notes
        ];

        $result = pg_execute($con, "insert_payment", $params);
        if (!$result) {
            throw new Exception("Failed to record payment for category $categoryId: " . pg_last_error($con));
        }
        $processedPayments++;
    }

    if ($processedPayments === 0) {
        throw new Exception("No valid payment amounts provided");
    }

    if (!pg_query($con, "COMMIT")) {
        throw new Exception("Failed to commit transaction");
    }

    // Store success message in session
    $_SESSION['success_message'] = "Payment recorded successfully";

    // Return success response
    echo json_encode([
        'success' => true,
        'message' => 'Payment processed successfully',
        'redirect' => buildRedirectUrl($redirectParams)
    ]);
} catch (Exception $e) {
    pg_query($con, "ROLLBACK");
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error processing payment: ' . $e->getMessage(),
        'redirect' => buildRedirectUrl($redirectParams)
    ]);
}
