<?php
/**
 * Appraisee accepts or rejects the released IPF (used by appraisee_response.php).
 * Same effect as payment-api.php form-type "ipfsubmission": updates appraisee_response,
 * adds an ipf_history row and sends the "ipfsubmission" email to the appraisee.
 * POST: goalsheetid, decision = accepted | rejected. Header X-Requested-With: fetch
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");

header('Content-Type: application/json');

function ir_out($ok, $message, $code = 200)
{
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message]);
    exit;
}

if (!isLoggedIn("aid")) ir_out(false, 'Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') ir_out(false, 'Invalid request.', 400);

$goalsheetid = trim($_POST['goalsheetid'] ?? '');
$decision    = $_POST['decision'] ?? '';
if (!in_array($decision, ['accepted', 'rejected'], true)) ir_out(false, 'Please choose Accept or Reject.', 400);

require_once __DIR__ . '/ipf_util.php';
$feedback = ipf_discussion_feedback($con, $goalsheetid);   // before BEGIN: a missing table must not abort the transaction

pg_query($con, "BEGIN");
$r = pg_query_params($con, "SELECT * FROM appraisee_response WHERE goalsheetid = $1 FOR UPDATE", [$goalsheetid]);
$sheet = $r ? pg_fetch_assoc($r) : null;

$error = null;
if (!$sheet)                                                     $error = ['Goal sheet not found.', 404];
elseif ($sheet['appraisee_associatenumber'] != $associatenumber) $error = ['Only the appraisee can accept or reject the IPF.', 403];
elseif ($sheet['reviewer_response_complete'] !== 'yes')          $error = ['The IPF has not been released yet.', 409];
elseif ($sheet['ipf_response'] !== null)                         $error = ['You have already responded to this IPF.', 409];
elseif ($sheet['ipf_process_closed_on'] !== null)                $error = ['This goal sheet process is closed.', 409];
elseif ($feedback === null)                                      $error = ['Please share your feedback on the appraisal discussion first.', 409];
if ($error) {
    pg_query($con, "ROLLBACK");
    ir_out(false, $error[0], $error[1]);
}

$now = date('Y-m-d H:i:s');
$ok = pg_query_params($con, "UPDATE appraisee_response SET ipf_response = $1, ipf_response_on = $2, ipf_response_by = $3 WHERE goalsheetid = $4",
        [$decision, $now, $associatenumber, $goalsheetid])
    && pg_query_params($con, "INSERT INTO ipf_history (goalsheetid, ipf_response, ipf_response_on, ipf_response_by, ipf) VALUES ($1, $2, $3, $4, $5)",
        [$goalsheetid, $decision, $now, $associatenumber, ($sheet['ipf'] === '' ? null : $sheet['ipf'])]);
if (!$ok) {
    pg_query($con, "ROLLBACK");
    ir_out(false, 'Could not save your response. Please try again.', 500);
}
pg_query($con, "COMMIT");

// Same confirmation email as before (payment-api.php "ipfsubmission")
$m = pg_query_params($con, "SELECT fullname, email FROM rssimyaccount_members WHERE associatenumber = $1", [$associatenumber]);
$me = $m ? pg_fetch_assoc($m) : null;
if ($me && !empty($me['email'])) {
    try {
        sendEmail("ipfsubmission", [
            "goalsheetid" => $goalsheetid,
            "responseby"  => $associatenumber,
            "name"        => $me['fullname'],
            "status"      => $decision,
            "time"        => $now,
        ], $me['email']);
    } catch (Throwable $e) {
        error_log('ipf_respond email failed: ' . $e->getMessage());
    }
}

ir_out(true, $decision === 'accepted' ? 'Thank you. You have accepted your IPF.' : 'Your response has been recorded. Another round of discussion will be scheduled with the concerned team.');
