<?php
/**
 * Visit verification at the centre desk (visitor.php > Verify visit).
 * The desk sends a one-time code to the visitor's registered email; the visitor reads it out and the
 * desk enters it. A correct code marks the visit "Visited", which proves the visitor was at the centre.
 *
 * POST (fetch, header X-Requested-With: fetch)
 *   action=send   visitid          -> emails a new 6-digit OTP (valid 15 minutes, resend after 60 s)
 *   action=verify visitid, otp     -> checks the OTP (5 tries per OTP) and marks the visit Visited
 * Columns: see migrations/visitor_otp.sql
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");

header('Content-Type: application/json');
date_default_timezone_set('Asia/Kolkata');

const VOTP_VALID_MIN = 15;
const VOTP_RESEND_SEC = 60;
const VOTP_MAX_TRIES = 5;

function vo_out($ok, $message, $code = 200, array $extra = [])
{
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $message] + $extra);
    exit;
}

if (!isLoggedIn("aid")) vo_out(false, 'Your session has expired. Please log in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') vo_out(false, 'Invalid request.', 400);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

// Same access as the Visitor page
require_once __DIR__ . '/config/menu_config.php';
if (!MenuConfig::canAccessPage('visitor.php')) vo_out(false, "You don't have access to visitor verification.", 403);
if (($filterstatus ?? '') !== 'Active') vo_out(false, 'Only active members can verify visits.', 403);

$action  = $_POST['action'] ?? '';
$visitid = trim($_POST['visitid'] ?? '');

$r = pg_query_params($con, "SELECT vd.visitid, vd.visitstatus, vd.visitstartdatetime, vd.visitenddate,
        vd.visit_otp_hash, vd.visit_otp_sent_on, vd.visit_otp_attempts,
        EXTRACT(EPOCH FROM (NOW() - vd.visit_otp_sent_on))::int AS otp_age,
        ud.fullname, ud.email
    FROM visitor_visitdata vd JOIN visitor_userdata ud ON ud.tel = vd.tel
    WHERE vd.visitid = $1 LIMIT 1", [$visitid]);
if (!$r) {
    error_log('[visit_otp] ' . pg_last_error($con));
    vo_out(false, 'Visit verification is not set up yet. Please contact the admin.', 500);
}
$v = pg_fetch_assoc($r);
if (!$v) vo_out(false, 'Visit not found.', 404);
if ($v['visitstatus'] === 'Visited') vo_out(false, 'This visit is already marked as visited.', 409);
if ($v['visitstatus'] !== 'Approved') vo_out(false, 'Only approved visits can be verified.', 409);
$todayD = date('Y-m-d');
if (substr($v['visitstartdatetime'], 0, 10) > $todayD) vo_out(false, 'This visit starts on ' . date('d/m/Y', strtotime($v['visitstartdatetime'])) . '. It can be verified from that day.', 409);
if ($v['visitenddate'] < $todayD) vo_out(false, 'This visit pass has expired.', 409);
if (empty($v['email'])) vo_out(false, 'The visitor has no email address registered, so an OTP cannot be sent.', 409);

/* ---------------- send ---------------- */
if ($action === 'send') {
    if ($v['visit_otp_sent_on'] !== null && (int)$v['otp_age'] < VOTP_RESEND_SEC) {
        $wait = VOTP_RESEND_SEC - (int)$v['otp_age'];
        vo_out(false, "An OTP was just sent. You can resend it in {$wait} seconds.", 429, ['wait' => $wait]);
    }
    $otp = (string)random_int(100000, 999999);
    $ok = pg_query_params($con, "UPDATE visitor_visitdata SET visit_otp_hash = $1, visit_otp_sent_on = NOW(), visit_otp_sent_by = $2, visit_otp_attempts = 0
        WHERE visitid = $3 AND visitstatus = 'Approved'", [password_hash($otp, PASSWORD_DEFAULT), $associatenumber, $visitid]);
    if (!$ok || pg_affected_rows($ok) !== 1) vo_out(false, 'Could not create the OTP. Please try again.', 500);
    try {
        sendEmail("visit_otp", [
            "receiver" => $v['fullname'],
            "visitid"  => $v['visitid'],
            "otp"      => $otp,
            "minutes"  => VOTP_VALID_MIN,
        ], $v['email'], false);
    } catch (Throwable $e) {
        error_log('[visit_otp] email failed: ' . $e->getMessage());
        pg_query_params($con, "UPDATE visitor_visitdata SET visit_otp_hash = NULL, visit_otp_sent_on = NULL WHERE visitid = $1", [$visitid]);
        vo_out(false, 'Could not send the email. Please try again.', 502);
    }
    $masked = preg_replace('/^(.{2})[^@]*(@.*)$/', '$1•••$2', $v['email']);
    vo_out(true, "OTP sent to {$masked}. It is valid for " . VOTP_VALID_MIN . " minutes. Ask the visitor to read it out.", 200, ['wait' => VOTP_RESEND_SEC]);
}

/* ---------------- verify ---------------- */
if ($action === 'verify') {
    $otp = preg_replace('/\D/', '', (string)($_POST['otp'] ?? ''));
    if (strlen($otp) !== 6) vo_out(false, 'Please enter the 6-digit OTP.', 422);
    if ($v['visit_otp_hash'] === null) vo_out(false, 'Please send an OTP to the visitor first.', 409);
    if ((int)$v['otp_age'] > VOTP_VALID_MIN * 60) vo_out(false, 'This OTP has expired. Please send a new one.', 410, ['locked' => true]);
    if ((int)$v['visit_otp_attempts'] >= VOTP_MAX_TRIES) vo_out(false, 'Too many wrong attempts. Please send a new OTP.', 429, ['locked' => true]);

    if (!password_verify($otp, $v['visit_otp_hash'])) {
        pg_query_params($con, "UPDATE visitor_visitdata SET visit_otp_attempts = COALESCE(visit_otp_attempts, 0) + 1 WHERE visitid = $1", [$visitid]);
        $left = VOTP_MAX_TRIES - (int)$v['visit_otp_attempts'] - 1;
        vo_out(false, $left > 0 ? "Incorrect OTP. {$left} attempt(s) left." : 'Incorrect OTP. Too many wrong attempts, please send a new OTP.', 422, ['locked' => $left <= 0]);
    }

    $ok = pg_query_params($con, "UPDATE visitor_visitdata SET visitstatus = 'Visited', visitstatusupdatedby = $1, visitstatusupdatedon = NOW(),
            visit_verified_by = $1, visit_verified_on = NOW(), visit_otp_hash = NULL
        WHERE visitid = $2 AND visitstatus = 'Approved' AND visit_otp_hash = $3", [$associatenumber, $visitid, $v['visit_otp_hash']]);
    if (!$ok || pg_affected_rows($ok) !== 1) vo_out(false, 'Could not mark the visit. Please try again.', 409);
    vo_out(true, 'Visit verified. ' . $v['fullname'] . ' is marked as visited.');
}

vo_out(false, 'Unknown action.', 400);
