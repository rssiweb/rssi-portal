<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

header('Content-Type: application/json');

if (!isLoggedIn("aid")) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// The logged-in user (from the session). The photo is always for this user, whatever the request says.
$currentUser = strtoupper((string)($associatenumber ?? ''));
$action      = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($action, ['upload_raw_photo', 'withdraw_raw_photo'], true) || $currentUser === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

// Security: user can only upload/withdraw their own photo
$requestedFor = strtoupper((string)($_POST['associatenumber'] ?? $currentUser));
if ($requestedFor !== $currentUser) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You can only change your own photo.']);
    exit;
}
$associatenumber = $currentUser;

// ===== Withdraw a pending photo request =====
if ($action === 'withdraw_raw_photo') {
    pg_query($con, 'BEGIN');
    $res = pg_query_params($con, "UPDATE hrms_workflow SET reviewer_status = 'Withdrawn', reviewed_on = NOW(), remarks = 'Withdrawn by the associate'
        WHERE associatenumber = $1 AND fieldname = 'raw_photo' AND reviewer_status = 'Pending'", [$associatenumber]);
    if (!$res || pg_affected_rows($res) === 0) {
        pg_query($con, 'ROLLBACK');
        echo json_encode(['success' => false, 'message' => 'There is no pending photo request to withdraw.']);
        exit;
    }
    // Put the "uploaded photo" back to the last approved one (or nothing)
    $prev = pg_query_params($con, "SELECT submitted_value FROM hrms_workflow WHERE associatenumber = $1 AND fieldname = 'raw_photo' AND reviewer_status = 'Approved'
        ORDER BY reviewed_on DESC NULLS LAST, submission_timestamp DESC LIMIT 1", [$associatenumber]);
    $prevUrl = ($prev && pg_num_rows($prev) > 0) ? pg_fetch_result($prev, 0, 0) : null;
    pg_query_params($con, "UPDATE rssimyaccount_members SET raw_photo = $1 WHERE associatenumber = $2", [$prevUrl, $associatenumber]);
    pg_query($con, 'COMMIT');
    echo json_encode(['success' => true, 'message' => 'Your photo request has been withdrawn.']);
    exit;
}

// ===== Upload a new photo for approval =====
if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'message' => 'No file uploaded or upload error.']);
    exit;
}

$file = $_FILES['photo'];

// Verify actual MIME
$allowedMimes = ['image/jpeg', 'image/jpg', 'image/png'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime  = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

if (!in_array($mime, $allowedMimes, true) || @getimagesize($file['tmp_name']) === false) {
    echo json_encode(['success' => false, 'message' => 'Only JPG and PNG images are allowed.']);
    exit;
}

if ($file['size'] > 2 * 1024 * 1024) {
    echo json_encode(['success' => false, 'message' => 'File exceeds 2 MB limit.']);
    exit;
}

// ===== Check for existing pending request on raw_photo =====
$pendingRes = pg_query_params($con, "SELECT workflow_id FROM hrms_workflow WHERE associatenumber = $1 AND fieldname = 'raw_photo' AND reviewer_status = 'Pending' LIMIT 1", [$associatenumber]);
if ($pendingRes && pg_num_rows($pendingRes) > 0) {
    echo json_encode([
        'success' => false,
        'message' => 'You already have a pending photo change request. Withdraw it first, or wait for approval or rejection.'
    ]);
    exit;
}

try {
    // Upload to Google Drive: uploadeToDrive($_FILES entry, folder ID, base name without extension)
    $baseFileName = $associatenumber . '_raw_' . time();
    $folderId = '1gv6JnDX5QTzlcZV-CekoherLdKeriH-A';
    $driveUrl = uploadeToDrive($file, $folderId, $baseFileName);

    if (empty($driveUrl) || !filter_var($driveUrl, FILTER_VALIDATE_URL)) {
        throw new Exception('Drive upload failed — no valid URL returned.');
    }

    // Save the uploaded photo and the approval request together
    pg_query($con, 'BEGIN');
    $ok = pg_query_params($con, "UPDATE rssimyaccount_members SET raw_photo = $1 WHERE associatenumber = $2", [$driveUrl, $associatenumber])
        && pg_query_params($con, "INSERT INTO hrms_workflow (associatenumber, fieldname, submitted_value, submission_timestamp, reviewer_status)
            VALUES ($1, 'raw_photo', $2, NOW(), 'Pending')", [$associatenumber, $driveUrl]);
    if (!$ok) {
        pg_query($con, 'ROLLBACK');
        throw new Exception('DB update failed: ' . pg_last_error($con));
    }
    pg_query($con, 'COMMIT');

    echo json_encode([
        'success' => true,
        'message' => 'Photo uploaded successfully. Awaiting admin approval.',
        'url'     => $driveUrl
    ]);
} catch (Exception $e) {
    error_log('Profile photo upload error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Upload failed. Please try again.'
    ]);
}
