<?php
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../util/notice_util.php';

/*
 * Public page of a notice written in the portal (share link and QR code): notice.php?t=<verification code>.
 * Shows that the notice was issued by RSSI (ref. number, date, issuer) and the notice itself, ready to print or save as PDF.
 * The code is random, so a changed or made-up link shows "not a valid notice".
 */
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$t = trim((string)($_GET['t'] ?? ''));
$row = null;
if (preg_match('/^[a-f0-9]{16,64}$/', $t) && nt_ready($con)) {
    $r = pg_query_params($con, "SELECT n.noticeid, n.refnumber, n.date, n.subject, n.category, n.content_html, n.copy_to, n.sign_snapshot, n.verify_token,
            m.fullname AS issuer FROM notice n LEFT JOIN rssimyaccount_members m ON m.associatenumber = n.issuedby
        WHERE n.verify_token = $1 AND n.composed LIMIT 1", [$t]);
    $row = $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
    if (!$row) {   // deleted by an Admin (migrations/notice_delete.sql): say so instead of "not valid"
        $d = @pg_query_params($con, "SELECT refnumber, subject, issued_on, deleted_at FROM notice_deleted WHERE verify_token = $1 LIMIT 1", [$t]);
        $gone = $d && pg_num_rows($d) ? pg_fetch_assoc($d) : null;
    }
}
$gone = $gone ?? null;
$sign = $row ? (json_decode((string)$row['sign_snapshot'], true) ?: []) : [];
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $row ? $e('Notice ' . $row['refnumber']) : 'Notice not found' ?> · Rina Shiksha Sahayak Foundation</title>
    <link href="img/favicon.ico" rel="icon">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <?= nt_styles() ?>
    <style>
        body { margin: 0; background: #eef1f5; font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1f2937; }
        .nv-top { max-width: 210mm; margin: 18px auto 14px; padding: 0 10px; box-sizing: border-box; }
        .nv-card { background: #fff; border-radius: 12px; padding: 14px 18px; display: flex; gap: 14px; align-items: center; flex-wrap: wrap; box-shadow: 0 1px 3px rgba(15,23,42,.08); }
        .nv-card .ic { width: 38px; height: 38px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 1.2rem; flex: none; }
        .nv-ok .ic { background: #e9f5ee; color: #18794e; }
        .nv-bad .ic { background: #fdeeec; color: #b3261e; }
        .nv-card h1 { font-size: 1.02rem; margin: 0; }
        .nv-card p { margin: 2px 0 0; font-size: .86rem; color: #4b5563; }
        .nv-card .act { margin-left: auto; display: flex; gap: 8px; }
        .nv-btn { border: 1px solid #d5dbe5; background: #fff; border-radius: 9px; padding: 7px 12px; font-size: .86rem; cursor: pointer; color: #1f2937; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .nv-btn.primary { background: #1a56c4; border-color: #1a56c4; color: #fff; }
        .nv-wrap { overflow-x: auto; padding: 0 0 30px; }
        @media (max-width: 820px) { .nv-wrap .nt-page { transform-origin: top left; } }
    </style>
</head>

<body>
    <?php if (!$row && $gone): ?>
        <div class="nv-top">
            <div class="nv-card nv-bad"><span class="ic"><i class="bi bi-slash-circle"></i></span>
                <div><h1>This notice has been withdrawn</h1><p>Ref. <b><?= $e($gone['refnumber']) ?></b><?= $gone['issued_on'] ? ' · issued ' . $e(date('j F Y', strtotime($gone['issued_on']))) : '' ?> · withdrawn on <?= $e(date('j F Y', strtotime($gone['deleted_at']))) ?>.<br>
                    It was issued by Rina Shiksha Sahayak Foundation but is no longer in force. For questions, contact info@rssi.in.</p></div></div>
        </div>
    <?php elseif (!$row): ?>
        <div class="nv-top">
            <div class="nv-card nv-bad"><span class="ic"><i class="bi bi-x-lg"></i></span>
                <div><h1>Not a valid notice</h1><p>This link or QR code does not match any notice issued by Rina Shiksha Sahayak Foundation. Please check the link, or contact info@rssi.in.</p></div></div>
        </div>
    <?php else: ?>
        <div class="nv-top nt-noprint">
            <div class="nv-card nv-ok"><span class="ic"><i class="bi bi-patch-check"></i></span>
                <div><h1>Genuine notice issued by Rina Shiksha Sahayak Foundation</h1>
                    <p>Ref. <b><?= $e($row['refnumber']) ?></b> · <?= $e(date('j F Y', strtotime($row['date']))) ?> · <?= $e($row['subject']) ?><br>
                        Issued by <?= $e(trim(($sign['name'] ?? $row['issuer'] ?? '') . (!empty($sign['designation']) ? ', ' . $sign['designation'] : ''))) ?></p></div>
                <div class="act">
                    <button type="button" class="nv-btn" id="nvShare"><i class="bi bi-share"></i> Share</button>
                    <button type="button" class="nv-btn primary" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save PDF</button>
                </div>
            </div>
        </div>
        <div class="nv-wrap"><?= nt_render(nt_render_row($row)) ?></div>
        <script>
            document.getElementById('nvShare').addEventListener('click', function() {
                const url = location.href, title = document.title;
                if (navigator.share) navigator.share({ title, url }).catch(() => {});
                else if (navigator.clipboard) navigator.clipboard.writeText(url).then(() => { this.innerHTML = '<i class="bi bi-check2"></i> Link copied'; });
                else prompt('Copy this link:', url);
            });
            // phones: shrink the A4 page to fit the screen
            (function fit() {
                const p = document.querySelector('.nv-wrap .nt-page'); if (!p) return;
                const w = document.querySelector('.nv-wrap').clientWidth, pw = p.offsetWidth;
                p.style.transform = w < pw ? 'scale(' + (w / pw) + ')' : '';
                p.parentElement.style.height = w < pw ? (p.offsetHeight * w / pw + 30) + 'px' : '';
                window.addEventListener('resize', fit, { once: true });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
