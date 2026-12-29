<?php
require_once __DIR__ . "/../../bootstrap.php";

// Fresh numbers for the home page's "Team today" card (util/team_today.php), so the ⟳ button can update it without reloading the page.
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (empty($_SESSION['aid'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Your session has ended. Please log in again.']);
    exit;
}
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/team_today.php";

if (!tt_can_see($role ?? null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Only admins and centre managers see the team card.']);
    exit;
}
$isAdmin = (($role ?? '') === 'Admin');
$r = @pg_query_params($con, "SELECT depb FROM rssimyaccount_members WHERE associatenumber = $1", [(string)$associatenumber]);
$myDepb = trim((string)(($r ? pg_fetch_result($r, 0, 0) : '') ?? ''));
$d = tt_data($con, $isAdmin, $myDepb, true);
echo json_encode(['ok' => !$d['failed'], 'html' => tt_card_inner($d), 'asof' => $d['asof']]);
