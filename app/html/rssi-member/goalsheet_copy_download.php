<?php
/**
 * Download a goal sheet PDF copy (people with access to goalsheet_copy_approval.php, Admin by default).
 *   ?id=<request id>       the approved copy that was emailed
 *   ?preview=<request id>  a preview of the copy for a pending request (nothing is saved)
 *   ?sheet=<goalsheetid>   a copy of any goal sheet, made now (no request or approval; nothing is saved or emailed)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
require_once __DIR__ . '/config/menu_config.php';
require_once __DIR__ . '/goalsheet_copy_util.php';

$deny = function (string $msg, int $code = 403) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Goal sheet copy</title><div style="font-family:Arial,sans-serif;max-width:560px;margin:60px auto;padding:20px 24px;border:1px solid #f1c0c0;background:#fff6f6;border-radius:10px;color:#842029">'
        . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '<div style="margin-top:12px"><a href="javascript:history.back()">Go back</a></div></div>';
    exit;
};
if (!MenuConfig::canAccessPage('goalsheet_copy_approval.php')) $deny("You don't have access to goal sheet copies.");

if (isset($_GET['sheet'])) {
    $sheet = ipf_load_sheet($con, (string)$_GET['sheet']);
    if (!$sheet) $deny('Goal sheet not found.', 404);
    $pdf = gc_build_pdf($con, $sheet, [], (string)$fullname);
    $name = gc_pdf_name($sheet);
    $disp = 'attachment';
} elseif (isset($_GET['preview'])) {
    $r = pg_query_params($con, "SELECT * FROM goalsheet_copy_requests WHERE id = $1", [(int)$_GET['preview']]);
    $req = $r ? pg_fetch_assoc($r) : null;
    $sheet = $req ? ipf_load_sheet($con, $req['goalsheetid']) : null;
    if (!$req || !$sheet) $deny('Request not found.', 404);
    $pdf = gc_build_pdf($con, $sheet, $req, (string)$fullname . ' (preview)');
    $name = 'PREVIEW_' . gc_pdf_name($sheet);
    $disp = 'inline';
} else {
    $r = pg_query_params($con, "SELECT pdf, pdf_name FROM goalsheet_copy_requests WHERE id = $1 AND status = 'Approved' AND pdf IS NOT NULL", [(int)($_GET['id'] ?? 0)]);
    $row = $r ? pg_fetch_assoc($r) : null;
    if (!$row) $deny('This copy was not found.', 404);
    $pdf = pg_unescape_bytea($row['pdf']);
    $name = $row['pdf_name'] ?: 'Goal_Sheet.pdf';
    $disp = 'attachment';
}
header('Content-Type: application/pdf');
header('Content-Disposition: ' . $disp . '; filename="' . str_replace('"', '', $name) . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
