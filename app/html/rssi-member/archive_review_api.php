<?php
/**
 * Reviewing uploaded documents (archive_approval.php). Admins only. Rules: doc_archive_util.php.
 *
 *   POST action=decide   ids[]=..., decision=approve|reject, remarks (needed to reject)
 *   POST action=unlock   id   an approved one-time document may be uploaded again (e.g. after a name change)
 *   POST action=relock   id   close it again
 *
 * Approving a one-time document locks it (field_status 'disabled'); nobody has to switch fields off by hand.
 * Every request must send the header  X-Requested-With: fetch
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/doc_archive_util.php";

header('Content-Type: application/json');
header('Cache-Control: no-store');
$out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d); exit; };

if (!isLoggedIn("aid") || empty($associatenumber)) $out(['success' => false, 'message' => 'Please sign in again.'], 401);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch' || $_SERVER['REQUEST_METHOD'] !== 'POST') $out(['success' => false, 'message' => 'Bad request.'], 400);
if (($role ?? '') !== 'Admin') $out(['success' => false, 'message' => 'Only admins can review documents.'], 403);

$me = (string)$associatenumber;
$action = (string)($_POST['action'] ?? '');

if ($action === 'decide') {
    $ids = array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($i) => $i > 0));
    $approve = ($_POST['decision'] ?? '') === 'approve';
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    if (!$ids) $out(['success' => false, 'message' => 'Choose at least one document.']);
    if (!$approve && $remarks === '') $out(['success' => false, 'message' => 'Please write why, so the person knows what to fix.']);
    $many = "'" . implode("','", DA_MANY) . "'";
    // one-time documents lock when approved; repeat documents stay open
    $r = pg_query_params($con, "UPDATE archive SET
            verification_status = $2,
            field_status = CASE WHEN $3 AND file_name NOT IN ($many) THEN 'disabled' ELSE NULL END,
            remarks = NULLIF($4, ''), reviewed_by = $5, reviewed_on = NOW()
        WHERE doc_id = ANY($1::int[]) AND doc_id IN (SELECT a.doc_id FROM archive a WHERE " . da_waiting_sql('a') . ")",
        ['{' . implode(',', $ids) . '}', $approve ? 'Verified' : 'Rejected', $approve ? 't' : 'f', mb_substr($remarks, 0, 1000), $me]);
    if (!$r) { error_log('[archive_review] ' . pg_last_error($con)); $out(['success' => false, 'message' => 'Could not save. Please try again.'], 500); }
    $n = pg_affected_rows($r);
    if ($n === 0) $out(['success' => false, 'message' => 'These documents no longer need a decision. Refresh the page.']);
    $out(['success' => true, 'count' => $n, 'message' => ($approve ? 'Approved ' : 'Rejected ') . $n . ' document' . ($n === 1 ? '' : 's') . '.']);
}

if ($action === 'unlock' || $action === 'relock') {
    $id = (int)($_POST['id'] ?? 0);
    // only the lock changes; who approved it and when stays as it was
    $r = pg_query_params($con, "UPDATE archive SET field_status = $2
        WHERE doc_id = $1 AND verification_status = 'Verified' AND file_name <> ALL($3::text[])",
        [$id, $action === 'unlock' ? 'unlocked' : 'disabled', '{' . implode(',', DA_MANY) . '}']);
    if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Only an approved one-time document can be opened or locked.']);
    $out(['success' => true, 'message' => $action === 'unlock' ? 'They can now upload a new copy.' : 'Locked again.']);
}

$out(['success' => false, 'message' => 'Unknown request.'], 400);
