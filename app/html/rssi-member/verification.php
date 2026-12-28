<?php
/**
 * Public page (no login): checks that a person is, or was, an RSSI associate.
 * Opened from the QR code on an ID card, offer letter, joining letter or experience letter (?get_id=<associate ID>),
 * or by typing the associate ID. Shows only what is needed to match the document.
 */
require_once __DIR__ . "/../../bootstrap.php";

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

// Small limit on look-ups per visitor, so the list of associates cannot be read by trying every ID
function av_allow(int $max, int $windowSec): bool
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ip = trim(explode(',', $ip)[0]);
    $file = sys_get_temp_dir() . '/av_' . hash('sha256', 'assoc-verify|' . $ip) . '.json';
    $now = time();
    $hits = [];
    if (is_file($file)) $hits = array_filter((array)json_decode((string)@file_get_contents($file), true), fn($t) => $t > $now - $windowSec);
    if (count($hits) >= $max) return false;
    $hits[] = $now;
    @file_put_contents($file, json_encode(array_values($hits)), LOCK_EX);
    return true;
}

$id = strtoupper(trim((string)($_GET['get_id'] ?? '')));
$id = preg_replace('/[^A-Z0-9\-_]/', '', $id);
$state = 'form';   // form | ok | none | limited
$m = null;
$letters = [];

if ($id !== '') {
    if (!av_allow(60, 3600)) {
        $state = 'limited';
    } else {
        $r = pg_query_params($con, "SELECT associatenumber, fullname, photo, engagement, position, filterstatus, doj, effectivedate
                                    FROM rssimyaccount_members WHERE UPPER(associatenumber) = $1", [$id]);
        $m = $r ? pg_fetch_assoc($r) : null;
        if ($m) {
            $state = 'ok';
            // Letters issued to this associate (latest of each kind)
            $q = pg_query_params($con, "SELECT DISTINCT ON (badge_name) badge_name, issuedon, certificate_no
                                        FROM certificate
                                        WHERE awarded_to_id = $1 AND badge_name IN ('Offer Letter', 'Joining Letter', 'Experience Letter', 'Completion Letter', 'Relieving Letter')
                                        ORDER BY badge_name, issuedon DESC", [$m['associatenumber']]);
            $letters = $q ? (pg_fetch_all($q) ?: []) : [];
            usort($letters, fn($a, $b) => strcmp((string)$a['issuedon'], (string)$b['issuedon']));
        } else {
            $state = 'none';
        }
    }
}

$status = $m['filterstatus'] ?? '';
$tone = $status === 'Active' ? 'ok' : ($status === 'In Progress' ? 'warn' : 'muted');
$statusText = [
    'Active' => ['Currently associated with RSSI', 'bi-patch-check-fill'],
    'In Progress' => ['Joining in progress', 'bi-hourglass-split'],
    'Inactive' => ['No longer associated with RSSI', 'bi-person-dash'],
][$status] ?? [$status !== '' ? $status : 'Status not available', 'bi-info-circle'];
$fmt = fn($d) => $d ? date('d M Y', strtotime($d)) : '';
$photo = !empty($m['photo']) ? $m['photo'] : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Verify an associate · RSSI</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; }
        body { background: #f1f4f9; color: var(--ink); }
        .wrap { max-width: 540px; margin: 0 auto; padding: 28px 14px 40px; }
        .brand { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
        .brand img { height: 40px; }
        .brand .t { font-size: .8rem; color: var(--sub); line-height: 1.3; }
        .box { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 22px; box-shadow: 0 4px 18px rgba(15, 23, 42, .05); }
        .res { display: flex; gap: 12px; align-items: flex-start; border-radius: 12px; padding: 12px 14px; margin-bottom: 18px; }
        .res i { font-size: 1.5rem; line-height: 1; }
        .res .h { font-weight: 700; }
        .res .s { font-size: .85rem; }
        .res.ok { background: #e9f7ee; color: #1e6b3a; }
        .res.warn { background: #fff6dc; color: #7a5600; }
        .res.muted { background: #f1f3f7; color: #4b5563; }
        .res.bad { background: #fdecec; color: #a61b1b; }
        .who { display: flex; gap: 16px; align-items: center; margin-bottom: 16px; }
        .who .ph { width: 84px; height: 84px; border-radius: 14px; object-fit: cover; background: var(--soft); border: 1px solid var(--line); flex: none; display: flex; align-items: center; justify-content: center; color: #9ca3af; font-size: 2rem; }
        .who .n { font-size: 1.15rem; font-weight: 700; line-height: 1.25; }
        .who .id { font-size: .85rem; color: var(--sub); }
        .kv { display: grid; grid-template-columns: 130px minmax(0, 1fr); gap: 8px 12px; font-size: .92rem; }
        .kv .k { color: var(--sub); }
        .kv .v { font-weight: 600; }
        .sec { border-top: 1px solid var(--line); margin-top: 18px; padding-top: 16px; }
        .sec .t { font-weight: 650; margin-bottom: 8px; }
        .doc { display: flex; justify-content: space-between; gap: 10px; font-size: .9rem; padding: 7px 0; border-bottom: 1px dashed var(--line); }
        .doc:last-child { border-bottom: 0; }
        .doc span:last-child { color: var(--sub); white-space: nowrap; }
        .form-control { border-radius: 9px; border-color: #d5dde7; }
        .form-control::placeholder { text-transform: none; }
        .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
        .note { font-size: .78rem; color: var(--sub); margin-top: 16px; text-align: center; }
    </style>
</head>

<body>
    <div class="wrap">
        <div class="brand">
            <img src="../img/logo_bg.png" alt="RSSI">
            <div class="t"><b>Rina Shiksha Sahayak Foundation</b><br>Associate verification</div>
        </div>

        <div class="box">
            <?php if ($state === 'ok'): ?>
                <div class="res <?= $tone ?>"><i class="bi <?= $statusText[1] ?>"></i>
                    <div>
                        <div class="h"><?= $h($statusText[0]) ?></div>
                        <div class="s">This ID belongs to a person registered with RSSI. Check that the name and photo match the document you have.</div>
                    </div>
                </div>
                <div class="who">
                    <?php if ($photo): ?><img class="ph" src="<?= $h($photo) ?>" alt="" referrerpolicy="no-referrer" onerror="this.outerHTML='&lt;div class=&quot;ph&quot;&gt;&lt;i class=&quot;bi bi-person&quot;&gt;&lt;/i&gt;&lt;/div&gt;'"><?php else: ?><div class="ph"><i class="bi bi-person"></i></div><?php endif; ?>
                    <div>
                        <div class="n"><?= $h($m['fullname']) ?></div>
                        <div class="id">Associate ID <?= $h($m['associatenumber']) ?></div>
                    </div>
                </div>
                <div class="kv">
                    <?php if (!empty($m['position'])): ?><span class="k">Role</span><span class="v"><?= $h($m['position']) ?></span><?php endif; ?>
                    <?php if (!empty($m['engagement'])): ?><span class="k">Engagement</span><span class="v"><?= $h($m['engagement']) ?></span><?php endif; ?>
                    <?php if (!empty($m['doj'])): ?><span class="k">Joined</span><span class="v"><?= $h($fmt($m['doj'])) ?></span><?php endif; ?>
                    <?php if ($status === 'Inactive' && !empty($m['effectivedate'])): ?><span class="k">Until</span><span class="v"><?= $h($fmt($m['effectivedate'])) ?></span><?php endif; ?>
                </div>
                <?php if ($letters): ?>
                    <div class="sec">
                        <div class="t">Letters issued by RSSI</div>
                        <?php foreach ($letters as $l): ?>
                            <div class="doc"><span><i class="bi bi-file-earmark-text"></i> <?= $h($l['badge_name']) ?></span><span><?= $h($fmt($l['issuedon'])) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($state === 'none'): ?>
                <div class="res bad"><i class="bi bi-x-octagon-fill"></i>
                    <div>
                        <div class="h">No associate found</div>
                        <div class="s">There is no RSSI associate with the ID <b><?= $h($id) ?></b>. Check the ID on the document, or contact RSSI.</div>
                    </div>
                </div>
            <?php elseif ($state === 'limited'): ?>
                <div class="res warn"><i class="bi bi-hourglass-split"></i>
                    <div><div class="h">Too many checks</div><div class="s">Please try again in an hour.</div></div>
                </div>
            <?php endif; ?>

            <form method="GET" class="<?= $state === 'form' ? '' : 'sec' ?>" autocomplete="off">
                <div class="fw-semibold mb-1"><?= $state === 'form' ? 'Check an associate' : 'Check another associate' ?></div>
                <div class="small text-muted mb-3">Scan the QR code on the ID card or letter, or type the associate ID printed on it.</div>
                <div class="input-group">
                    <input class="form-control text-uppercase" name="get_id" placeholder="Associate ID, e.g. VLKO22052" required maxlength="20" value="<?= $state === 'ok' ? '' : $h($id) ?>">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-shield-check"></i> Verify</button>
                </div>
            </form>
        </div>
        <div class="note">Questions? Contact RSSI at info@rssi.in or 7980168159.</div>
    </div>
</body>

</html>
