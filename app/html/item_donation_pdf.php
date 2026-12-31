<?php
/* Public download of an approved item donation's PDF copy, by its private link (?t=<pdf_token>), as sent to the donor.
   ?v=<pdf_token> is the verification page that the QR code on the PDF opens. */
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../util/item_donation.php';
date_default_timezone_set('Asia/Kolkata');

// ?v=<token>: the page the QR code on the PDF opens – confirms the copy is genuine
if (isset($_GET['v'])) {
    $v = preg_replace('/[^a-f0-9]/', '', (string)$_GET['v']);
    $d = (strlen($v) === 32 && idn_ready($con)) ? idn_by('pdf_token', $con, $v) : null;
    $ok = $d && $d['status'] === 'approved';
    $e = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES, 'UTF-8');
    $n = $ok ? idn_names($con, [$d['received_by'], $d['approved_by']]) : [];
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (!$ok) http_response_code(404);
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= $ok ? 'Verified – ' . $e($d['ref']) : 'Not verified' ?> · RSSI</title>
<style>
body { margin: 0; background: #f4f6fa; font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; color: #1f2937; }
.w { max-width: 560px; margin: 32px auto; padding: 0 16px; }
.c { background: #fff; border: 1px solid #e3e8f0; border-radius: 14px; overflow: hidden; }
.top { display: flex; align-items: center; gap: 12px; padding: 16px 18px; border-bottom: 1px solid #eef1f5; }
.top img { height: 34px; }
.badge { margin: 18px 18px 6px; display: flex; gap: 12px; align-items: center; padding: 12px 14px; border-radius: 10px; }
.badge.ok { background: #eef8f1; border: 1px solid #cfe9d8; color: #1e5631; } .badge.bad { background: #fdeeec; border: 1px solid #f3cfc9; color: #8a2a1d; }
.badge b { display: block; font-size: 1.05rem; }
.i { width: 34px; height: 34px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
.ok .i { background: #1e7b3c; color: #fff; } .bad .i { background: #b3261e; color: #fff; }
dl { display: grid; grid-template-columns: 140px 1fr; gap: 8px 12px; margin: 14px 18px 18px; font-size: .92rem; }
dt { color: #6b7280; } dd { margin: 0; font-weight: 600; }
.ft { padding: 12px 18px; background: #fafbfc; border-top: 1px solid #eef1f5; font-size: .8rem; color: #6b7280; }
a { color: #1d4ab0; }
</style></head><body><div class="w"><div class="c">
<div class="top"><img src="<?= $e(IDN_PORTAL) ?>/img/logo_bg.png" alt="RSSI"><div><b><?= $e(IDN_ORG) ?></b><div style="font-size:.8rem;color:#6b7280">Item donation – verification</div></div></div>
<?php if ($ok): ?>
<div class="badge ok"><span class="i">✓</span><div><b>This is a genuine copy</b>Issued by <?= $e(IDN_ORG) ?> for reference <?= $e($d['ref']) ?>.</div></div>
<dl>
<dt>Reference</dt><dd><?= $e($d['ref']) ?></dd>
<dt>Donor</dt><dd><?= $e($d['company'] ? $d['name'] . ' (' . $d['company'] . ')' : $d['name']) ?></dd>
<dt>Items</dt><dd><?= $e(idn_items_text($d['items'])) ?></dd>
<dt>Centre</dt><dd><?= $e(($d['received_branch_name'] ?: $d['branch_name']) ?: '–') ?></dd>
<dt>Received on</dt><dd><?= $e($d['received_on'] ? date('j M Y', strtotime($d['received_on'])) : '–') ?></dd>
<dt>Received by</dt><dd><?= $e($n[$d['received_by']] ?? $d['received_by']) ?></dd>
<dt>Approved</dt><dd><?= $e(($n[$d['approved_by']] ?? $d['approved_by']) . ($d['approved_at'] ? ' on ' . date('j M Y', strtotime($d['approved_at'])) : '')) ?></dd>
</dl>
<div class="ft">Check that these details match the printed copy. Questions: <?= $e(IDN_ORG_CONTACT) ?></div>
<?php else: ?>
<div class="badge bad"><span class="i">!</span><div><b>Not verified</b>We have no confirmed item donation for this code. The copy may be altered, or the donation is not confirmed yet.</div></div>
<div class="ft" style="margin-top:14px">Please contact us: <?= $e(IDN_ORG_CONTACT) ?></div>
<?php endif; ?>
</div></div></body></html><?php
    exit;
}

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
