<?php
/**
 * Feedforward – JSON endpoint
 * GET feedforward_api.php?goalsheetid=XXXX
 *
 * Returns the APPRAISEE's metrics for the goal sheet's effective
 * date range. Access: appraisee, immediate manager, manager,
 * reviewer of that goal sheet, or Admin.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/feedforward_data.php";

header('Content-Type: application/json');

function ff_fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}

if (!isLoggedIn("aid")) ff_fail(401, 'Your session has expired. Please log in again.');

$goalsheetid = trim($_GET['goalsheetid'] ?? '');
if ($goalsheetid === '') ff_fail(400, 'Goal sheet ID is required.');

$res = pg_query_params($con, "
    SELECT ar.goalsheetid, ar.appraisee_associatenumber, ar.manager1_associatenumber,
           ar.manager_associatenumber, ar.reviewer_associatenumber,
           ar.effective_start_date, ar.effective_end_date,
           ar.appraisaltype, ar.appraisalyear, m.fullname
    FROM appraisee_response ar
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = ar.appraisee_associatenumber
    WHERE ar.goalsheetid = $1", [$goalsheetid]);
$gs = $res ? pg_fetch_assoc($res) : null;
if (!$gs) ff_fail(404, 'We could not find any records matching this Goal sheet ID.');

// Authorisation
$allowed = ($role === 'Admin') || in_array($associatenumber, array_filter([
    $gs['appraisee_associatenumber'],
    $gs['manager1_associatenumber'],
    $gs['manager_associatenumber'],
    $gs['reviewer_associatenumber'],
]), true);
if (!$allowed) ff_fail(403, "You don't have access to this goal sheet.");

if (empty($gs['effective_start_date']) || empty($gs['effective_end_date'])) {
    ff_fail(422, 'The appraisal period (effective start/end date) is not set for this goal sheet.');
}

$start = date('Y-m-d', strtotime($gs['effective_start_date']));
$end   = date('Y-m-d', strtotime($gs['effective_end_date']));

echo json_encode([
    'success'   => true,
    'appraisee' => ['id' => $gs['appraisee_associatenumber'], 'name' => $gs['fullname']],
    'period'    => [
        'start' => $start,
        'end'   => $end,
        'label' => date('d/m/Y', strtotime($start)) . ' - ' . date('d/m/Y', strtotime($end))
                   . ' (' . trim($gs['appraisaltype'] . ' ' . $gs['appraisalyear']) . ')',
        'as_of' => min($end, date('Y-m-d')),
    ],
    'generated_at' => date('d/m/Y h:i A'),
    'categories'   => getFeedforwardData($con, $gs['appraisee_associatenumber'], $start, $end),
]);