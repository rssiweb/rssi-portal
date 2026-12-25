<?php
require_once __DIR__ . '/includes/sp_core.php';
sp_start('idcard');
$s = $SP['student'];
$ctx = $SP['ctx'];
$verify = srl_base() . 'verification.php?get_id=' . rawurlencode((string)$s['student_id']);
$ay = (int)date('n') >= 4 ? date('Y') . '–' . substr((string)(date('Y') + 1), 2) : (date('Y') - 1) . '–' . date('y');

sp_header('ID card', 'idcard');
?>
<style>
    .idc-wrap { display: flex; gap: 24px; flex-wrap: wrap; align-items: flex-start; }
    .idc { width: 54mm; height: 85.6mm; border-radius: 3mm; background: #fff; box-shadow: 0 6px 24px rgba(15, 23, 42, .15); overflow: hidden; position: relative; font-family: Arial, Helvetica, sans-serif; color: #1f2937; display: flex; flex-direction: column; align-items: center; text-align: center; }
    .idc .top { width: 100%; background: linear-gradient(135deg, #3567d6, #2848a8); color: #fff; padding: 3mm 2mm 9mm; }
    .idc .top img { height: 8mm; background: #fff; border-radius: 1.5mm; padding: .6mm 1.2mm; }
    .idc .top div { font-size: 2.3mm; margin-top: 1mm; letter-spacing: .2mm; }
    .idc .ph { width: 20mm; height: 24mm; border-radius: 2mm; margin-top: -7mm; border: .7mm solid #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .2); background: #eef3fd; overflow: hidden; position: relative; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 6mm; color: #3567d6; }
    .idc .ph img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .idc .nm { font-weight: 700; font-size: 3.4mm; margin: 2mm 2mm 0; line-height: 1.15; }
    .idc .id { font-size: 2.8mm; color: #3567d6; font-weight: 700; margin-top: .6mm; }
    .idc .meta { font-size: 2.3mm; color: #4b5563; margin-top: 1mm; line-height: 1.35; padding: 0 2mm; }
    .idc .qr { margin-top: auto; margin-bottom: 1.5mm; }
    .idc .qr canvas, .idc .qr img { width: 15mm !important; height: 15mm !important; }
    .idc .ft { width: 100%; background: #f1f5fb; font-size: 2mm; color: #6b7280; padding: 1mm; }
    @media print {
        @page { size: auto; margin: 10mm; }
        body { background: #fff !important; }
        .card { border: 0 !important; box-shadow: none !important; }
        .idc { box-shadow: none; border: .2mm solid #cbd5e1; }
        .idc .top { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
<div class="sp-title mb-3 no-print">
    <h1>ID card</h1>
    <p>Print it or save it as a PDF. Anyone can scan the QR code to check that the card is real.</p>
</div>
<div class="card">
    <div class="card-body pt-4 idc-wrap">
        <div class="idc">
            <div class="top"><img src="../img/logo_bg.png" alt="RSSI"><div>STUDENT IDENTITY CARD</div></div>
            <div class="ph"><?php echo sp_e(sp_initials((string)$s['studentname'])); ?><?php
                $photo = (string)($s['photourl'] ?? '');
                if ($photo !== '') {
                    $src = preg_match('~/d/([a-zA-Z0-9_-]+)~', $photo, $m) || preg_match('~[?&]id=([a-zA-Z0-9_-]+)~', $photo, $m) ? '../proxy_image.php?id=' . $m[1] . '&w=300&h=360' : $photo;
                    echo '<img src="' . sp_e($src) . '" alt="" onerror="this.remove()">';
                } ?></div>
            <div class="nm"><?php echo sp_e($s['studentname']); ?></div>
            <div class="id"><?php echo sp_e($s['student_id']); ?></div>
            <div class="meta"><?php echo sp_e(trim($ctx['class'] . ($ctx['category'] ? ' · ' . $ctx['category'] : ''))); ?><br><?php echo sp_e($ctx['branch_name'] ? 'RSSI ' . $ctx['branch_name'] : ''); ?><br>Session <?php echo sp_e($ay); ?></div>
            <div class="qr" id="qr"></div>
            <div class="ft">Rina Shiksha Sahayak Foundation · www.rssi.in</div>
        </div>
        <div class="no-print" style="max-width:360px">
            <?php if ($ctx['status'] !== 'Active'): ?>
                <div class="sp-note warn mb-3"><i class="bi bi-exclamation-circle ic"></i><div><p>Your status is <?php echo sp_e($ctx['status']); ?>. Scanning the card shows this status.</p></div></div>
            <?php endif; ?>
            <button class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print or save as PDF</button>
            <ul class="small text-muted mt-3 ps-3">
                <li>Print on thick paper and cut along the edge, or ask your centre for a printed card.</li>
                <li>No photo on the card? Ask your centre in-charge to add one.</li>
                <li>Report a lost card to your centre.</li>
            </ul>
        </div>
    </div>
</div>
<?php
sp_footer('<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
<script>(function () { try { const q = qrcode(0, "M"); q.addData(' . json_encode($verify) . '); q.make(); document.getElementById("qr").innerHTML = q.createImgTag(3, 0); } catch (e) { document.getElementById("qr").textContent = ""; } })();</script>');
