<?php
/* Public download of an approved item donation's PDF copy, by its private link (?t=<pdf_token>), as sent to the donor. */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../util/item_donation.php';
date_default_timezone_set('Asia/Kolkata');

$t = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$d = (strlen($t) === 32 && idn_ready($con)) ? idn_by('pdf_token', $con, $t) : null;
if (!$d || $d['status'] !== 'approved') {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><title>Not available</title>'
        . '<div style="font-family:Arial,sans-serif;max-width:480px;margin:60px auto;text-align:center;color:#333">'
        . '<h2>This copy is not available</h2><p>The link is not valid, or the donation is not confirmed yet. You can check the status on '
        . '<a href="https://www.rssi.in/donation-portal?track">rssi.in/donation-portal</a>.</p></div>';
    exit;
}
$n = idn_names($con, [$d['received_by'], $d['approved_by']]);
$pdf = idn_pdf($d, $n[$d['received_by']] ?? '', $n[$d['approved_by']] ?? '');
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="Item donation ' . $d['ref'] . '.pdf"');
header('Cache-Control: private, no-store');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
