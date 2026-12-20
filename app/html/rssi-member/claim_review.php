<?php
/**
 * Admin review of a reimbursement claim (reimbursementstatus.php > Update Claim Status).
 * Replaces payment-api.php form-type "claimreviewform" for this page: same columns, plus
 *   - Admin only, parameterised queries
 *   - "Claim settled" can be saved without a Closed On date; the claim stays open (pending) until the
 *     date is added later. For a settled claim without the date, only the Closed On date can be saved.
 * POST (fetch, header X-Requested-With: fetch): reimbid, claimstatus, approvedamount, transactionid,
 *   transfereddate, closedon, mediremarks. Returns JSON {success, message}.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

header('Content-Type: application/json');
date_default_timezone_set('Asia/Kolkata');

function cr_out($ok, $message, $code = 200)
{
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

if (!isLoggedIn("aid")) cr_out(false, 'Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') cr_out(false, 'Invalid request.', 400);
if ($role !== 'Admin' || $filterstatus !== 'Active') cr_out(false, 'Only Admin can update claims.', 403);

$reimbid = trim($_POST['reimbid'] ?? '');
$r = pg_query_params($con, "SELECT reimbid, claimstatus, closedon, transfereddate FROM claim WHERE reimbid = $1", [$reimbid]);
$claim = $r ? pg_fetch_assoc($r) : null;
if (!$claim) cr_out(false, 'Claim not found.', 404);

$date = function ($v) {
    $v = trim((string)$v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : false;
};
$now = date('Y-m-d H:i:s');

/* ---- Settled earlier without a Closed On date: only add the date ---- */
if ($claim['claimstatus'] === 'Claim settled') {
    if (!empty($claim['closedon'])) cr_out(false, 'This claim is already settled and closed.', 409);
    $closedon = $date($_POST['closedon'] ?? '');
    if ($closedon === null) cr_out(false, 'Please enter the Closed On date to close this claim.', 422);
    if ($closedon === false) cr_out(false, 'Please enter a valid Closed On date.', 422);
    if (!empty($claim['transfereddate']) && $closedon < substr($claim['transfereddate'], 0, 10)) cr_out(false, 'Closed On cannot be before the transfer date.', 422);
    $ok = pg_query_params($con, "UPDATE claim SET closedon = $1, reviewer_id = $2, reviewer_name = $3, updatedon = $4
        WHERE reimbid = $5 AND claimstatus = 'Claim settled' AND NULLIF(closedon::text, '') IS NULL", [$closedon, $associatenumber, $fullname, $now, $reimbid]);
    if (!$ok || pg_affected_rows($ok) !== 1) cr_out(false, 'Update failed. Please try again.', 500);
    cr_out(true, 'Closed On date saved. The claim is now closed.');
}
if ($claim['claimstatus'] === 'Rejected') cr_out(false, 'This claim has been rejected and cannot be changed.', 409);

$status = $_POST['claimstatus'] ?? '';
if (!in_array($status, ['Approved', 'Claim settled', 'Under review', 'Rejected'], true)) cr_out(false, 'Please select a claim status.', 422);
$remarks = trim((string)($_POST['mediremarks'] ?? ''));

$set = ['reviewer_id = $1', 'reviewer_name = $2', 'updatedon = $3', 'claimstatus = $4', 'mediremarks = $5'];
$params = [$associatenumber, $fullname, $now, $status, $remarks];
$add = function ($col, $val) use (&$set, &$params) {
    $params[] = $val;
    $set[] = "$col = $" . count($params);
};

if ($status === 'Approved' || $status === 'Claim settled') {
    $amount = filter_var($_POST['approvedamount'] ?? '', FILTER_VALIDATE_FLOAT);
    if ($amount === false || $amount < 0) cr_out(false, 'Please enter a valid approved amount.', 422);
    $add('approvedamount', $amount);
}
if ($status === 'Claim settled') {
    $txn = trim((string)($_POST['transactionid'] ?? ''));
    $transfered = $date($_POST['transfereddate'] ?? '');
    $closedon = $date($_POST['closedon'] ?? '');
    if ($txn === '') cr_out(false, 'Please enter the transaction ID.', 422);
    if (!$transfered) cr_out(false, 'Please enter a valid transfer date.', 422);
    if ($closedon === false) cr_out(false, 'Please enter a valid Closed On date, or leave it empty to add it later.', 422);
    if ($closedon !== null && $closedon < $transfered) cr_out(false, 'Closed On cannot be before the transfer date.', 422);
    $add('transactionid', $txn);
    $add('transfereddate', $transfered);
    $add('closedon', $closedon);   // NULL = settled, closes when the date is added later
}

$params[] = $reimbid;
$ok = pg_query_params($con, "UPDATE claim SET " . implode(', ', $set) . " WHERE reimbid = $" . count($params), $params);
if (!$ok || pg_affected_rows($ok) !== 1) {
    error_log('[claim_review] ' . pg_last_error($con));
    cr_out(false, 'Update failed. Please try again.', 500);
}
cr_out(true, $status === 'Claim settled' && $closedon === null
    ? 'Claim settled. Add the Closed On date later to close it.'
    : 'Record has been successfully updated.');
