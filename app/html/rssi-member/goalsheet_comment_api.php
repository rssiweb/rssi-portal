<?php
/**
 * Goal sheet comments API (continuous feedback)
 * POST action = list | add | edit | delete, goalsheetid, [slot, text, id]
 * Comments live in appraisee_response_N as JSON (see goalsheet_thread.php). No table changes.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/goalsheet_thread.php";

header('Content-Type: application/json');

function gc_out($ok, $extra = [], $code = 200)
{
    http_response_code($code);
    echo json_encode(array_merge(['success' => $ok], $extra));
    exit;
}

if (!isLoggedIn("aid")) gc_out(false, ['message' => 'Your session has expired. Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') {
    gc_out(false, ['message' => 'Invalid request.'], 400);
}

$action      = $_POST['action'] ?? '';
$goalsheetid = trim($_POST['goalsheetid'] ?? '');
$slot        = (int)($_POST['slot'] ?? 0);

$r = pg_query_params($con, "SELECT * FROM appraisee_response WHERE goalsheetid = $1", [$goalsheetid]);
$sheet = $r ? pg_fetch_assoc($r) : null;
if (!$sheet) gc_out(false, ['message' => 'Goal sheet not found.'], 404);

$viewer = gt_viewer_role($sheet, $associatenumber, $role);
if (!$viewer) gc_out(false, ['message' => "You don't have access to this goal sheet."], 403);

/* ---------- list: all visible threads (used for the 60-second refresh) ---------- */
if ($action === 'list') {
    $data = gt_page_data($con, $sheet, $viewer, $associatenumber);
    gc_out(true, ['slots' => (object)$data['slots'], 'canComment' => $data['canComment']]);
}

if (!in_array($action, ['add', 'edit', 'delete'], true)) gc_out(false, ['message' => 'Unknown action.'], 400);
if ($slot < 1 || $slot > 20 || !gt_slot_used($sheet, $slot)) gc_out(false, ['message' => 'This goal does not exist.'], 400);

$text = trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? '')));
if ($action !== 'delete') {
    if ($text === '') gc_out(false, ['message' => 'A comment cannot be empty.'], 400);
    if (mb_strlen($text) > GT_MAX_LEN) gc_out(false, ['message' => 'A comment can be at most ' . GT_MAX_LEN . ' characters.'], 400);
}

/* ---------- write: lock the row so two people posting at once cannot overwrite each other ---------- */
pg_query($con, 'BEGIN');
$r = pg_query_params($con, "SELECT * FROM appraisee_response WHERE goalsheetid = $1 FOR UPDATE", [$goalsheetid]);
$sheet = $r ? pg_fetch_assoc($r) : null;
if (!$sheet || !gt_can_comment($sheet, $viewer)) {
    pg_query($con, 'ROLLBACK');
    gc_out(false, ['message' => 'Comments are closed for you on this goal sheet (it has been submitted or the IPF has been released).'], 403);
}

// Start from the stored thread; an old plain-text goal is converted into the new format now (old text kept as dated comments)
$thread = gt_parse($sheet["appraisee_response_$slot"]);
if ($thread === null) {
    $thread = gt_comments($sheet, $slot);   // keeps the 'legacy' / 'legacy_remark' flags, so old manager remarks stay hidden from the appraisee until the IPF
}

$now = date('c');
if ($action === 'add') {
    $thread[] = ['id' => bin2hex(random_bytes(6)), 'by' => $associatenumber, 'r' => $viewer, 'at' => $now, 'ed' => null, 't' => $text];
} else {
    $id = (string)($_POST['id'] ?? '');
    $idx = null;
    foreach ($thread as $k => $c) if ($c['id'] === $id) { $idx = $k; break; }
    $err = null;
    if ($idx === null)                                                  $err = 'This comment no longer exists.';
    elseif ($thread[$idx]['by'] !== $associatenumber || !empty($thread[$idx]['legacy'])) $err = 'You can only change your own comments.';
    elseif (time() - strtotime($thread[$idx]['at']) >= GT_EDIT_WINDOW)  $err = 'The 5-minute window to change this comment has passed.';
    if ($err) {
        pg_query($con, 'ROLLBACK');
        gc_out(false, ['message' => $err], 403);
    }
    if ($action === 'edit') {
        $thread[$idx]['t']  = $text;
        $thread[$idx]['ed'] = $now;
    } else {
        array_splice($thread, $idx, 1);
    }
}

$u = pg_query_params($con, "UPDATE appraisee_response SET appraisee_response_$slot = $1 WHERE goalsheetid = $2", [gt_encode($thread), $goalsheetid]);
if (!$u || pg_affected_rows($u) !== 1) {
    pg_query($con, 'ROLLBACK');
    error_log('[goalsheet_comment_api] ' . pg_last_error($con));
    gc_out(false, ['message' => 'The comment could not be saved. Please try again.'], 500);
}
pg_query($con, 'COMMIT');

// Return the refreshed thread for this goal, filtered for the viewer
$sheet["appraisee_response_$slot"] = gt_encode($thread);
$visible = gt_visible($sheet, gt_comments($sheet, $slot), $viewer, $associatenumber);
$names = gt_names($con, array_merge([$associatenumber], array_column($visible, 'by')));
gc_out(true, ['comments' => gt_client_comments($visible, $names, $associatenumber, true)]);
