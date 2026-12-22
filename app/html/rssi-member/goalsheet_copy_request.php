<?php
/**
 * The appraisee asks for a PDF copy of their goal sheet (button on My Appraisal).
 * HR is told by email (info@rssi.in) and Admin approves on goalsheet_copy_approval.php (also in the Pending tasks bell);
 * on approval the copy is emailed to the appraisee.
 * POST (fetch, header X-Requested-With: fetch): goalsheetid, purpose  ->  JSON {success, message}
 */
ob_start();   // keep PHP notices out of the JSON answer
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
require_once __DIR__ . '/goalsheet_copy_util.php';

$out = function (bool $ok, string $msg, int $code = 200) {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => $ok, 'message' => $msg]);
    exit;
};
if (!isLoggedIn("aid")) $out(false, 'Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') $out(false, 'Invalid request.', 400);
if (!@pg_query($con, "SELECT 1 FROM goalsheet_copy_requests LIMIT 1")) {
    error_log('[goalsheet_copy] table goalsheet_copy_requests is missing: run migrations/goalsheet_copy_requests.sql');
    $out(false, 'Requests for goal sheet copies are not set up yet. Please contact HR.', 503);
}

$id = trim((string)($_POST['goalsheetid'] ?? ''));
$purpose = trim(preg_replace('/\s+/', ' ', (string)($_POST['purpose'] ?? '')));
if (mb_strlen($purpose) > 200) $out(false, 'Please keep the purpose under 200 characters.', 422);

$sheet = $id !== '' ? ipf_load_sheet($con, $id) : null;
if (!$sheet) $out(false, 'Goal sheet not found.', 404);
$block = gc_request_block($con, $sheet, (string)$associatenumber, (string)$filterstatus);
if ($block !== '') $out(false, $block, 409);

$r = @pg_query_params($con, "INSERT INTO goalsheet_copy_requests (goalsheetid, requested_by, purpose) VALUES ($1, $2, $3) RETURNING id",
    [$id, $associatenumber, $purpose === '' ? null : $purpose]);
if (!$r) $out(false, 'Your request could not be saved. Please try again.', 500);
$rid = (int)pg_fetch_result($r, 0, 0);

// Tell HR (info@rssi.in); approval is done in the portal
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
try {
    sendEmail('goalsheet_copy_request_admin', [
        'request_id'     => $rid,
        'goalsheetid'    => $h($id),
        'appraisee_name' => $h($fullname),
        'appraisee_id'   => $h($associatenumber),
        'appraisal'      => $h($sheet['appraisaltype'] . ' ' . str_replace('-', '–', $sheet['appraisalyear'])),
        'purpose'        => $purpose === '' ? '-' : $h($purpose),
        'link'           => 'https://login.rssi.in/rssi-member/goalsheet_copy_approval.php?id=' . $rid,
    ], 'info@rssi.in', false);
} catch (Throwable $e) {
    error_log('[goalsheet_copy] ' . $e->getMessage());
}
$out(true, 'Your request has been sent to HR for approval. Once approved, the PDF copy will be emailed to you.');
