<?php
/*
 * Notices written in the portal: reference number, cleaning of the written text, signatures and the printed layout.
 * Used by rssi-member/notice_compose.php (write, preview, publish), rssi-member/ration_eligibility.php (monthly ration
 * notice) and the public page notice.php?t=<token> (share link + QR verification). Needs migrations/notice_compose.sql.
 * Layout follows the organisation's notice template: letterhead, Ref. No., date, NOTICE, body, signature, By Order, Copy to.
 */

const NT_REF_PREFIX = 'KBS-RSSI';
const NT_ORG = 'Rina Shiksha Sahayak Foundation';
const NT_DEFAULT_COPY = "Notice Board\nAnnouncement Portal";

/** True once the signature sizes / personal seal columns exist (second part of notice_compose.sql). */
function nt_sign_cols_ready($con): bool
{
    $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'notice_signatures' AND column_name = 'seal_image'");
    return $r && pg_num_rows($r) > 0;
}

function nt_ready($con): bool
{
    $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'notice' AND column_name = 'verify_token'");
    $t = @pg_query($con, "SELECT to_regclass('public.notice_signatures') IS NOT NULL");
    return $r && pg_num_rows($r) > 0 && $t && pg_fetch_result($t, 0, 0) === 't';
}

/** KBS-RSSI/2026/12/055 – year / month of the notice date / notice ID. */
function nt_ref(int $id, string $date): string
{
    $ts = strtotime($date) ?: time();
    return sprintf('%s/%s/%s/%03d', NT_REF_PREFIX, date('Y', $ts), date('m', $ts), $id);
}

function nt_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'login.rssi.in'));
    return ($https ? 'https://' : 'http://') . $host;
}

function nt_public_url(string $token): string { return nt_base() . '/notice.php?t=' . rawurlencode($token); }

/** Keep only simple formatting: paragraphs, bold/italic/underline, lists, tables, headings, line breaks, alignment. */
function nt_purify(string $html): string
{
    static $p = null;
    if ($p === null && class_exists('HTMLPurifier')) {
        $cfg = HTMLPurifier_Config::createDefault();
        $cacheDir = sys_get_temp_dir() . '/rssi-htmlpurifier';
        if (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true)) $cfg->set('Cache.SerializerPath', $cacheDir);
        else $cfg->set('Cache.DefinitionImpl', null);
        $cfg->set('HTML.Allowed', 'p[style],div[style],br,b,strong,i,em,u,ul,ol,li,h3,h4,table[class],thead,tbody,tr,th[style|colspan],td[style|colspan],span[style]');
        $cfg->set('CSS.AllowedProperties', 'text-align,font-weight,font-style,text-decoration');
        $p = new HTMLPurifier($cfg);
    }
    if ($p) return $p->purify($html);
    // without HTMLPurifier: allowed tags only, no attributes except a safe text-align
    $html = strip_tags($html, '<p><div><br><b><strong><i><em><u><ul><ol><li><h3><h4><table><thead><tbody><tr><th><td><span>');
    return preg_replace_callback('/<(\w+)([^>]*)>/', function ($m) {
        $keep = preg_match('/text-align:\s*(left|right|center|justify)/i', $m[2], $a) ? ' style="text-align:' . strtolower($a[1]) . '"' : '';
        return '<' . $m[1] . $keep . '>';
    }, $html);
}

/** Plain-text summary of a body (for the notice list and search). */
function nt_excerpt(string $html, int $len = 400): string
{
    $html = preg_replace('~</t[hd]>~i', ' ', $html);
    $t = html_entity_decode(strip_tags(preg_replace('~<(br|p|div|li|tr|h[34]|/p|/div|/li|/tr|/h[34])(\s[^>]*)?/?>~i', "\n", $html)), ENT_QUOTES, 'UTF-8');
    $t = preg_replace('/\x{00A0}/u', ' ', $t);
    $t = trim(preg_replace("/\n{2,}/", "\n", preg_replace('/[ \t]*\n[ \t]*/', "\n", preg_replace('/[ \t]+/', ' ', $t))));
    return mb_strlen($t) > $len ? mb_substr($t, 0, $len - 1) . '…' : $t;
}

function nt_signature($con, string $who): ?array
{
    $r = @pg_query_params($con, "SELECT * FROM notice_signatures WHERE associatenumber = $1", [$who]);
    return $r && pg_num_rows($r) ? pg_fetch_assoc($r) : null;
}

/** Sizes (mm) allowed on the printed notice. */
const NT_SIZES = ['sig' => [10, 35, 16], 'own_seal' => [12, 40, 20], 'seal' => [15, 45, 24]];
function nt_size($v, string $kind): float
{
    [$lo, $hi, $def] = NT_SIZES[$kind];
    return is_numeric($v) ? max($lo, min($hi, round((float)$v, 1))) : $def;
}

/** What is printed in the signature area: the signer's row of notice_signatures + the organisation seal row. */
function nt_sign_block(?array $sig, ?array $org): array
{
    if (!$sig) return ['seal' => $org['image'] ?? '', 'seal_h' => nt_size($org['sig_height'] ?? null, 'seal')];
    return ['name' => $sig['display_name'], 'designation' => $sig['designation'], 'place' => $sig['place_line'], 'image' => $sig['image'],
            'sig_h' => nt_size($sig['sig_height'] ?? null, 'sig'), 'own_seal' => $sig['seal_image'] ?? '', 'own_seal_h' => nt_size($sig['seal_height'] ?? null, 'own_seal'),
            'show_text' => !isset($sig['show_text']) || $sig['show_text'] === 't' || $sig['show_text'] === true,
            'seal' => $org['image'] ?? '', 'seal_h' => nt_size($org['sig_height'] ?? null, 'seal'), 'layout' => 3];
}

/** A signature or seal image coming from the page: a PNG/JPEG/WebP data URL, at most ~400 KB. Returns it, or null. */
function nt_clean_image(string $dataUrl): ?string
{
    if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~', $dataUrl, $m)) return null;
    if (strlen($m[2]) > 560000) return null;
    $bin = base64_decode($m[2], true);
    if ($bin === false) return null;
    $sig = ['png' => "\x89PNG", 'jpeg' => "\xFF\xD8", 'webp' => 'RIFF'][$m[1]];
    return strncmp($bin, $sig, strlen($sig)) === 0 ? $dataUrl : null;
}

/**
 * The notice as one printable A4 page (HTML + its own styles), the same everywhere.
 * $n: ref, date (Y-m-d…), subject (not printed – the body carries the text), body (clean HTML), copy_to (lines),
 *     sign (name, designation, place, image), seal (image or ''), qr_url ('' = no QR, e.g. preview), draft (bool)
 */
function nt_render(array $n): string
{
    $e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    $date = date('F j, Y', strtotime($n['date'] ?? 'now') ?: time());
    $copy = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($n['copy_to'] ?? NT_DEFAULT_COPY)))));
    $s = $n['sign'] ?? [];
    $logo = nt_base() . '/img/logo_bg.png';
    ob_start(); ?>
<div class="nt-page<?= !empty($n['draft']) ? ' draft' : '' ?>">
    <header class="nt-head">
        <div class="org">
            <div class="o1"><?= $e(NT_ORG) ?></div>
            <div>(Comprising RSSI NGO and Kalpana Buds School)</div>
            <div>A Section 8 Non-Profit Organisation under Income Tax Act, Section 12A and 80G Registered</div>
            <div>Reg. office: 1074/801 Jhapetapur, Backside of Municipality, West Medinipur, West Bengal 721301</div>
            <div>Contact: +91 7980168159 / 9717445551 | Email: info@rssi.in | Website: www.rssi.in</div>
        </div>
        <img class="logo" src="<?= $e($logo) ?>" alt="RSSI">
    </header>
    <div class="nt-meta">
        <div>Notice Ref No.: <b><?= $e($n['ref'] ?? '') ?></b></div>
        <div>Date: <?= $e($date) ?></div>
    </div>
    <h1 class="nt-title">NOTICE</h1>
    <div class="nt-body"><?= $n['body'] ?? '' ?></div>
    <?php // closing: By Order first (the foundation issues every notice), then who signs it; organisation seal and Copy to on the right.
          // Used for every composed notice; older snapshots without sizes get the standard sizes.
        $sh = (float)($s['sig_h'] ?? 16); $oh = (float)($s['own_seal_h'] ?? 20); $gh = (float)($s['seal_h'] ?? 24);
        $seal = ($s['seal'] ?? '') !== '' ? $s['seal'] : ($n['seal'] ?? ''); ?>
    <div class="nt-end">
        <div class="l">
            <div class="by">By Order of<br><?= $e(NT_ORG) ?></div>
            <?php if (!empty($s['image'])): ?><img class="sig" src="<?= $e($s['image']) ?>" alt="Signature" style="max-height:<?= $sh ?>mm;max-width:<?= round($sh * 3.2, 1) ?>mm"><?php else: ?><div class="sig-space"></div><?php endif; ?>
            <?php if (!empty($s['own_seal'])): ?><img class="own" src="<?= $e($s['own_seal']) ?>" alt="Seal" style="max-height:<?= $oh ?>mm;max-width:<?= round($oh * 2.6, 1) ?>mm"><?php endif; ?>
            <?php if (!empty($s['designation'])): ?><div class="des"><?= $e($s['designation']) ?></div><?php endif; ?>
            <?php if (!empty($s['name'])): ?><div><?= $e($s['name']) ?></div><?php endif; ?>
            <?php if (!empty($s['place'])): ?><div><?= $e($s['place']) ?></div><?php endif; ?>
        </div>
        <div class="r">
            <?php if ($seal): ?><img class="org" src="<?= $e($seal) ?>" alt="Organisation seal" style="max-height:<?= $gh ?>mm;max-width:<?= $gh ?>mm"><?php endif; ?>
            <?php if ($copy): ?><div class="cc"><b>Copy to:</b><ol><?php foreach ($copy as $c): ?><li><?= $e($c) ?></li><?php endforeach; ?></ol></div><?php endif; ?>
        </div>
    </div>
    <footer class="nt-foot">
        <?php if (!empty($n['qr_url'])): ?>
            <img class="qr" src="https://api.qrserver.com/v1/create-qr-code/?size=160x160&margin=0&data=<?= urlencode($n['qr_url']) ?>" alt="QR code to verify this notice">
            <div>Scan the QR code or open <span class="u"><?= $e(preg_replace('~^https?://~', '', $n['qr_url'])) ?></span> to check that this notice is genuine.<br>This notice was issued through the RSSI portal.</div>
        <?php else: ?>
            <div class="qr-box">QR</div><div>The QR code and reference number are added when the notice is published.</div>
        <?php endif; ?>
    </footer>
</div>
<?php
    return ob_get_clean();
}

/** Styles for nt_render(); $screen adds the grey desk around the page. */
function nt_styles(bool $screen = true): string
{
    return '<style>
    .nt-page { width: 210mm; min-height: 296mm; margin: 0 auto; background: #fff; color: #111; padding: 14mm 18mm 14mm; box-sizing: border-box; position: relative;
               font-family: "Times New Roman", Times, "Noto Serif Devanagari", "Nirmala UI", "Mangal", serif; font-size: 12.5pt; line-height: 1.5; display: flex; flex-direction: column; }
    .nt-page.draft::before { content: "PREVIEW"; position: absolute; top: 40%; left: 0; right: 0; text-align: center; font-size: 90pt; color: rgba(0,0,0,.05); transform: rotate(-28deg); pointer-events: none; font-family: Arial, sans-serif; font-weight: 700; }
    .nt-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; border-bottom: 1.5px solid #9aa3af; padding-bottom: 8px; }
    .nt-head .org { font-size: 8.6pt; line-height: 1.45; color: #555; }
    .nt-head .org .o1 { font-size: 10pt; color: #333; }
    .nt-head .logo { height: 17mm; width: auto; }
    .nt-meta { margin-top: 9mm; line-height: 1.7; }
    .nt-title { text-align: center; font-size: 13pt; font-weight: 700; margin: 7mm 0 4mm; letter-spacing: .02em; font-family: inherit; }
    .nt-body { flex: 1 0 auto; }
    .nt-body p { margin: 0 0 3mm; }
    .nt-body ul, .nt-body ol { margin: 0 0 3mm; padding-left: 7mm; }
    .nt-body h3, .nt-body h4 { font-size: 12.5pt; font-weight: 700; margin: 3mm 0 2mm; font-family: inherit; }
    .nt-body table { border-collapse: collapse; margin: 2mm 0 4mm; font-family: Arial, "Noto Sans Devanagari", sans-serif; font-size: 10.5pt; width: auto; min-width: 70%; }
    .nt-body th, .nt-body td { border: 1px solid #333; padding: 2px 8px; vertical-align: top; }
    .nt-body th { font-weight: 700; text-align: center; }
    .nt-end { display: flex; justify-content: space-between; align-items: flex-end; gap: 10mm; margin-top: 6mm; font-size: 11.5pt; line-height: 1.3; break-inside: avoid; }
    .nt-end .l { flex: 1; min-width: 0; }
    .nt-end .l .sig, .nt-end .l .own { display: block; margin-bottom: 1mm; }
    .nt-end .sig-space { height: 14mm; }
    .nt-end .des { font-weight: 700; }
    .nt-end .by { margin-bottom: 2mm; }
    .nt-end .r { width: 62mm; flex: none; display: flex; flex-direction: column; align-items: flex-start; gap: 4mm; }
    .nt-end .r .org { align-self: center; opacity: .92; }
    .nt-end .cc { font-size: 10.5pt; } .nt-end .cc ol { margin: 1mm 0 0; padding-left: 6mm; }
    .nt-foot { display: flex; gap: 10px; align-items: center; margin-top: 8mm; padding-top: 3mm; border-top: 1px solid #d1d5db; font-size: 8.5pt; color: #555; font-family: Arial, sans-serif; break-inside: avoid; }
    .nt-foot .qr { width: 20mm; height: 20mm; flex: none; }
    .nt-foot .qr-box { width: 20mm; height: 20mm; flex: none; border: 1px dashed #9aa3af; display: flex; align-items: center; justify-content: center; color: #9aa3af; }
    .nt-foot .u { word-break: break-all; }
    @page { size: A4; margin: 0; }
    @media print { html, body { margin: 0 !important; padding: 0 !important; } .nt-page { margin: 0; box-shadow: none !important; transform: none !important; } .nv-wrap { padding: 0 !important; height: auto !important; overflow: visible !important; } .nt-noprint { display: none !important; } body { background: #fff !important; } }
    ' . ($screen ? '@media screen { .nt-page { box-shadow: 0 2px 18px rgba(15,23,42,.12); } }' : '') . '
    </style>';
}

/** The published notice row ready for nt_render(). */
function nt_render_row(array $row, ?string $seal = null): array
{
    $sign = json_decode((string)($row['sign_snapshot'] ?? ''), true) ?: [];
    return ['ref' => $row['refnumber'], 'date' => $row['date'], 'body' => $row['content_html'] ?? '', 'copy_to' => $row['copy_to'] ?? NT_DEFAULT_COPY,
            'sign' => $sign, 'seal' => $sign['seal'] ?? ($seal ?? ''), 'qr_url' => $row['verify_token'] ? nt_public_url($row['verify_token']) : ''];
}

/**
 * Publish a written notice: saves it, gives it the next notice ID, its reference number and a random verification code.
 * $by is the issuer's associate number; the signature as it is now is kept with the notice.
 * Returns ['id', 'ref', 'url'] or ['error' => message].
 */
function nt_publish($con, string $by, string $category, string $subject, string $bodyHtml, string $copyTo, ?string $date = null): array
{
    $sig = nt_signature($con, $by);
    if (!$sig) return ['error' => 'Add your signature first (Signature, on the Write notice page).'];
    $seal = nt_signature($con, '__seal__');
    $body = nt_purify($bodyHtml);
    if (trim(strip_tags($body)) === '') return ['error' => 'The notice is empty.'];
    $date = $date ?: date('Y-m-d H:i:s');
    $snap = json_encode(nt_sign_block($sig, $seal) + ['by' => $by], JSON_UNESCAPED_UNICODE);
    $token = bin2hex(random_bytes(12));
    pg_query($con, 'BEGIN');
    $r = @pg_query_params($con, "INSERT INTO notice (refnumber, date, subject, issuedby, category, noticebody, composed, content_html, copy_to, sign_snapshot, verify_token)
        VALUES ('', $1, $2, $3, $4, $5, true, $6, $7, $8::jsonb, $9) RETURNING noticeid", [$date, $subject, $by, $category, htmlspecialchars(nt_excerpt($body), ENT_QUOTES, 'UTF-8'), $body, $copyTo, $snap, $token]);
    if (!$r || !pg_num_rows($r)) { $err = pg_last_error($con); pg_query($con, 'ROLLBACK'); error_log('[notice] ' . $err); return ['error' => 'Could not save the notice.']; }
    $id = (int)pg_fetch_result($r, 0, 0);
    $ref = nt_ref($id, $date);
    $url = nt_public_url($token);
    if (!@pg_query_params($con, "UPDATE notice SET refnumber = $1, url = $2 WHERE noticeid = $3", [$ref, $url, $id])) { pg_query($con, 'ROLLBACK'); return ['error' => 'Could not save the notice.']; }
    pg_query($con, 'COMMIT');
    return ['id' => $id, 'ref' => $ref, 'url' => $url];
}
