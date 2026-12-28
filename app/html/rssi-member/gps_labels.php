<?php
/*
 * QR labels for assets, laid out on A4 sticker sheets.
 * Opened from the asset register (select assets → Print QR labels). Each label's QR opens
 * scan-asset.php for that asset, so a phone camera goes straight to the check page.
 * Layout presets for common sheets, plus every size adjustable; settings are remembered in this browser.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/asset_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = 'as_h';
$isAdmin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;

$ids = array_merge((array)($_POST['selected_assets'] ?? []), array_filter(explode(',', (string)($_GET['ids'] ?? ''))));
$ids = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), $ids), fn($v) => preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v))));
$ids = array_slice($ids, 0, 1000);
$assets = [];
if ($ids) {
    $arr = '{' . implode(',', array_map(fn($v) => '"' . $v . '"', $ids)) . '}';
    $r = pg_query_params($con, "SELECT g.itemid, g.itemname, g.taggedto, ol.name AS loc FROM gps g LEFT JOIN office_locations ol ON ol.id = g.location
                                WHERE g.itemid = ANY($1::text[])" . ($isAdmin ? "" : " AND g.taggedto = $2") . " ORDER BY g.itemname, g.itemid", $isAdmin ? [$arr] : [$arr, $me]);
    foreach (pg_fetch_all($r) ?: [] as $a) $assets[] = ['id' => $a['itemid'], 'name' => $a['itemname'], 'loc' => (string)$a['loc']];
}
$host = (string)($_SERVER['HTTP_HOST'] ?? 'login.rssi.in');
$local = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
$base = ($local ? 'http' : 'https') . '://' . $host . '/rssi-member/scan-asset.php?asset_id=';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>QR labels · <?= count($assets) ?> asset<?= count($assets) === 1 ? '' : 's' ?></title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { --line: #e3e8ef; --sub: #64748b; --brand: #3567d6; }
        body { background: #eef1f6; color: #1f2937; }
        .wrap { display: grid; grid-template-columns: 330px minmax(0, 1fr); min-height: 100vh; }
        .side { background: #fff; border-right: 1px solid var(--line); padding: 18px; overflow-y: auto; max-height: 100vh; position: sticky; top: 0; }
        .side h5 { font-weight: 700; margin: 0; }
        .side .sub { font-size: .8rem; color: var(--sub); }
        .side .sec { border-top: 1px solid var(--line); margin-top: 14px; padding-top: 12px; }
        .side .sec > b { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--sub); display: block; margin-bottom: 8px; }
        .side .form-label { font-size: .76rem; font-weight: 600; margin-bottom: 2px; }
        .side .form-control, .side .form-select { font-size: .85rem; }
        .g2 { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .g3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 8px; }
        .buy { background: #fff8e6; border: 1px solid #f6e0a6; border-radius: 10px; padding: 10px 12px; font-size: .8rem; }
        .warn { font-size: .78rem; color: #b42318; }
        .main { padding: 20px; overflow: auto; }
        .bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 14px; }
        .bar .sub { font-size: .84rem; color: var(--sub); }
        .sheets { display: flex; flex-direction: column; align-items: center; gap: 18px; }
        .zoom { }
        .sheet { width: 210mm; height: 297mm; background: #fff; position: relative; box-shadow: 0 4px 20px rgba(15, 23, 42, .12); overflow: hidden; }
        .lab { position: absolute; box-sizing: border-box; display: flex; align-items: center; overflow: hidden; font-family: Arial, Helvetica, sans-serif; color: #111; }
        .lab.outline { outline: .2mm dashed #9db8f0; outline-offset: -.1mm; }
        .lab.empty { outline-color: #e5e7eb; }
        .lab .qr { flex: none; display: flex; }
        .lab .qr svg { width: 100%; height: 100%; display: block; }
        .lab .tx { min-width: 0; flex: 1; line-height: 1.15; }
        .lab .lg { display: block; object-fit: contain; }
        .lab .nm { font-weight: 700; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; word-break: break-word; }
        .lab .id { font-family: 'Courier New', monospace; font-weight: 700; letter-spacing: .02em; }
        .lab .ft { color: #444; }
        .lab.stack { flex-direction: column; justify-content: center; text-align: center; }
        .lab.stack .tx { flex: none; width: 100%; }
        .empty-state { background: #fff; border-radius: 14px; padding: 40px; text-align: center; max-width: 520px; margin: 60px auto; }
        @media print {
            @page { size: A4 portrait; margin: 0; }
            body { background: #fff; }
            .side, .bar, .noprint { display: none !important; }
            .wrap { display: block; }
            .main { padding: 0; overflow: visible; }
            .zoom { zoom: 1 !important; }
            .sheets { gap: 0; display: block; }
            .sheet { box-shadow: none; page-break-after: always; break-after: page; }
            .sheet:last-child { page-break-after: auto; break-after: auto; }
            .lab.outline { outline: none; }
            .lab.outline.printline { outline: .2mm dashed #bbb; }
        }
        @media (max-width: 900px) { .wrap { grid-template-columns: 1fr; } .side { position: static; max-height: none; } }
    </style>
</head>

<body>
    <div class="wrap">
        <aside class="side">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <h5>QR labels</h5>
                    <div class="sub"><?= count($assets) ?> asset<?= count($assets) === 1 ? '' : 's' ?> selected</div>
                </div>
                <a href="gps.php" class="btn btn-light btn-sm"><i class="bi bi-arrow-left"></i> Back</a>
            </div>

            <div class="sec">
                <b>Sticker sheet</b>
                <select class="form-select form-select-sm" id="preset"></select>
                <div class="sub mt-1" id="presetNote"></div>
                <div class="buy mt-2">
                    <b>Standard sheet we suggest</b><br>
                    A4, 21 labels per sheet (63.5 × 38 mm), e.g. NovaJet 21L, 100 sheets.
                    <a href="https://www.amazon.in/NOVAJET-Labels-Purpose-Adhesive-Sheets/dp/B011BMCT9K" target="_blank" rel="noopener">See it on Amazon</a>.
                    Any “21 labels per A4 sheet, 63.5 × 38.1 mm” pack works with this layout.
                </div>
            </div>

            <div class="sec">
                <b>Layout (mm)</b>
                <div class="g2">
                    <div><label class="form-label">Across (columns)</label><input type="number" class="form-control form-control-sm" data-k="cols" min="1" max="10"></div>
                    <div><label class="form-label">Down (rows)</label><input type="number" class="form-control form-control-sm" data-k="rows" min="1" max="30"></div>
                    <div><label class="form-label">Label width</label><input type="number" class="form-control form-control-sm" data-k="w" step="0.1" min="10"></div>
                    <div><label class="form-label">Label height</label><input type="number" class="form-control form-control-sm" data-k="h" step="0.1" min="10"></div>
                    <div><label class="form-label">Top margin</label><input type="number" class="form-control form-control-sm" data-k="top" step="0.05" min="0"></div>
                    <div><label class="form-label">Left margin</label><input type="number" class="form-control form-control-sm" data-k="left" step="0.05" min="0"></div>
                    <div><label class="form-label">Gap across</label><input type="number" class="form-control form-control-sm" data-k="gx" step="0.1" min="0"></div>
                    <div><label class="form-label">Gap down</label><input type="number" class="form-control form-control-sm" data-k="gy" step="0.1" min="0"></div>
                </div>
                <div class="warn mt-2" id="fitWarn"></div>
            </div>

            <div class="sec">
                <b>On each label</b>
                <div class="g2">
                    <label class="form-check"><input type="checkbox" class="form-check-input" data-k="showName"> Name</label>
                    <label class="form-check"><input type="checkbox" class="form-check-input" data-k="showId"> Asset ID</label>
                    <label class="form-check"><input type="checkbox" class="form-check-input" data-k="showLogo"> RSSI logo</label>
                    <label class="form-check"><input type="checkbox" class="form-check-input" data-k="showLoc"> Location</label>
                </div>
                <div class="g2 mt-2">
                    <div><label class="form-label">Text size (pt)</label><input type="number" class="form-control form-control-sm" data-k="font" step="0.5" min="4" max="16"></div>
                    <div><label class="form-label">Inner padding</label><input type="number" class="form-control form-control-sm" data-k="pad" step="0.5" min="0" max="10"></div>
                </div>
                <div class="mt-2"><label class="form-label">Footer line</label><input type="text" class="form-control form-control-sm" data-k="footer" maxlength="40" placeholder="e.g. Property of RSSI"></div>
            </div>

            <div class="sec">
                <b>Printing</b>
                <div class="g2">
                    <div><label class="form-label">Copies of each</label><input type="number" class="form-control form-control-sm" data-k="copies" min="1" max="20"></div>
                    <div><label class="form-label">Start at label no.</label><input type="number" class="form-control form-control-sm" data-k="start" min="1"><div class="sub">to use a part-used sheet</div></div>
                    <div><label class="form-label">Shift right</label><input type="number" class="form-control form-control-sm" data-k="dx" step="0.5"></div>
                    <div><label class="form-label">Shift down</label><input type="number" class="form-control form-control-sm" data-k="dy" step="0.5"></div>
                </div>
                <div class="sub mt-1">Use Shift if the print lands a little off the stickers (negative moves left / up).</div>
                <label class="form-check mt-2"><input type="checkbox" class="form-check-input" data-k="printLines"> Print label outlines (for a test on plain paper)</label>
                <button type="button" class="btn btn-light btn-sm w-100 mt-2" id="resetBtn">Reset to the preset</button>
            </div>
        </aside>

        <main class="main">
            <?php if (!$assets): ?>
                <div class="empty-state">
                    <i class="bi bi-qr-code" style="font-size:2.5rem;color:#9ca3af"></i>
                    <h5 class="mt-2">No assets selected</h5>
                    <p class="text-muted">In the asset register, tick the assets you want and choose <b>Print QR labels</b>.</p>
                    <a href="gps.php" class="btn btn-primary">Open the asset register</a>
                </div>
            <?php else: ?>
                <div class="bar">
                    <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
                    <span class="sub" id="summary"></span>
                    <span class="ms-auto sub">Preview size</span>
                    <input type="range" id="zoom" min="40" max="120" value="70" style="width:120px">
                </div>
                <div class="sub mb-3 noprint" style="font-size:.8rem">In the print window choose <b>A4</b>, <b>Margins: None</b> and <b>Scale: 100% (Actual size)</b>. Turn off “Headers and footers”.</div>
                <div class="zoom" id="zoomBox"><div class="sheets" id="sheets"></div></div>
            <?php endif; ?>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>
    <script>
        (function() {
            const ASSETS = <?= json_encode($assets, JSON_UNESCAPED_UNICODE) ?>;
            const BASE = <?= json_encode($base) ?>;
            const LOGO = '../img/logo_bg.png';
            // Common A4 sticker sheets (mm). Margins follow the usual Avery-style layouts; adjust if your pack differs.
            const PRESETS = {
                a21: { name: '21 per sheet · 63.5 × 38.1 mm (3 × 7) – standard', cols: 3, rows: 7, w: 63.5, h: 38.1, top: 15.15, left: 7.25, gx: 2.5, gy: 0, font: 7, note: 'NovaJet 21L, Avery L7160 and most “21 labels” packs.' },
                a24: { name: '24 per sheet · 63.5 × 33.9 mm (3 × 8)', cols: 3, rows: 8, w: 63.5, h: 33.9, top: 12.9, left: 7.25, gx: 2.5, gy: 0, font: 6.5, note: 'Avery L7159 and similar.' },
                a12: { name: '12 per sheet · 63.5 × 72 mm (3 × 4) – large', cols: 3, rows: 4, w: 63.5, h: 72, top: 4.5, left: 7.25, gx: 2.5, gy: 0, font: 9, note: 'Big labels for furniture and large items.' },
                a40: { name: '40 per sheet · 45.7 × 25.4 mm (4 × 10)', cols: 4, rows: 10, w: 45.7, h: 25.4, top: 21.5, left: 9.7, gx: 2.6, gy: 0, font: 5.5, note: 'Avery L7654 and similar – small items.' },
                a65: { name: '65 per sheet · 38.1 × 21.2 mm (5 × 13) – tiny', cols: 5, rows: 13, w: 38.1, h: 21.2, top: 10.7, left: 4.65, gx: 2.5, gy: 0, font: 5, note: 'Very small; name is shortened. Good for chargers, mice, small tools.' },
                full: { name: 'Plain A4 (cut by hand) · 4 × 8', cols: 4, rows: 8, w: 48, h: 34, top: 12, left: 9, gx: 0, gy: 0, font: 6.5, note: 'Prints outlines to cut along.', printLines: true },
                custom: { name: 'Custom (my own sizes)' },
            };
            const DEF = { preset: 'a21', showName: true, showId: true, showLogo: true, showLoc: false, footer: 'Scan to check · RSSI', pad: 2, copies: 1, start: 1, dx: 0, dy: 0, printLines: false };
            let S;
            try { S = Object.assign({}, DEF, PRESETS.a21, JSON.parse(localStorage.getItem('rssiQrLabels') || '{}')); } catch (e) { S = Object.assign({}, DEF, PRESETS.a21); }
            const save = () => { try { localStorage.setItem('rssiQrLabels', JSON.stringify(S)); } catch (e) {} };
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            const sel = document.getElementById('preset');
            sel.innerHTML = Object.entries(PRESETS).map(([k, p]) => `<option value="${k}">${esc(p.name)}</option>`).join('');
            const inputs = [...document.querySelectorAll('[data-k]')];
            const fill = () => {
                sel.value = S.preset;
                document.getElementById('presetNote').textContent = (PRESETS[S.preset] || {}).note || '';
                inputs.forEach(i => { const v = S[i.dataset.k]; if (i.type === 'checkbox') i.checked = !!v; else i.value = v ?? ''; });
            };
            const applyPreset = k => {
                const p = PRESETS[k];
                S.preset = k;
                if (p && k !== 'custom') ['cols', 'rows', 'w', 'h', 'top', 'left', 'gx', 'gy', 'font'].forEach(x => S[x] = p[x]);
                if (p && 'printLines' in p) S.printLines = p.printLines; else if (k !== 'custom') S.printLines = false;
            };
            sel.addEventListener('change', () => { applyPreset(sel.value); fill(); save(); draw(); });
            inputs.forEach(i => i.addEventListener('input', () => {
                const k = i.dataset.k;
                S[k] = i.type === 'checkbox' ? i.checked : (i.type === 'number' ? parseFloat(i.value) || 0 : i.value);
                if (['cols', 'rows', 'w', 'h', 'top', 'left', 'gx', 'gy'].includes(k) && S.preset !== 'custom') { S.preset = 'custom'; sel.value = 'custom'; document.getElementById('presetNote').textContent = 'Your own sizes – remembered on this computer.'; }
                save(); draw();
            }));
            document.getElementById('resetBtn').addEventListener('click', () => { const k = S.preset === 'custom' ? 'a21' : S.preset; S = Object.assign({}, DEF, { preset: k }); applyPreset(k); fill(); save(); draw(); });

            const qrSvg = text => {
                if (!window.qrcode) return '';
                const q = qrcode(0, 'M'); q.addData(text); q.make();
                return q.createSvgTag({ cellSize: 2, margin: 2, scalable: true });
            };
            const qrCache = {};
            function label(a) {
                const W = S.w, H = S.h, P = S.pad, f = S.font;
                const stack = H > W * 0.95;                        // tall labels: QR on top, text below
                const qr = stack ? Math.min(W - 2 * P, H * 0.58) : Math.min(H - 2 * P, W * 0.45);
                const svg = qrCache[a.id] || (qrCache[a.id] = qrSvg(BASE + encodeURIComponent(a.id)));
                const small = Math.min(W, H) < 24;
                const lines = small ? 2 : (stack ? 3 : (H >= 30 ? 3 : 2));
                let tx = '';
                if (S.showLogo && !small) tx += `<img class="lg" src="${LOGO}" alt="" style="height:${Math.max(3, f * 0.55)}mm;${stack ? 'margin:0 auto 1mm' : 'margin-bottom:1mm'}">`;
                if (S.showName) tx += `<div class="nm" style="font-size:${f}pt;-webkit-line-clamp:${lines}">${esc(a.name)}</div>`;
                if (S.showId) tx += `<div class="id" style="font-size:${Math.max(4.5, f * 0.95)}pt;margin-top:.6mm">${esc(a.id)}</div>`;
                if (S.showLoc && a.loc && !small) tx += `<div class="ft" style="font-size:${Math.max(4, f * 0.75)}pt;margin-top:.4mm">${esc(a.loc)}</div>`;
                if (S.footer && !small) tx += `<div class="ft" style="font-size:${Math.max(4, f * 0.7)}pt;margin-top:.6mm">${esc(S.footer)}</div>`;
                return `<div class="qr" style="width:${qr}mm;height:${qr}mm">${svg}</div>${tx ? `<div class="tx" style="${stack ? 'margin-top:1mm' : 'margin-left:' + Math.max(1, P * 0.8) + 'mm'}">${tx}</div>` : ''}`;
            }
            function draw() {
                const box = document.getElementById('sheets');
                if (!box) return;
                const per = Math.max(1, S.cols * S.rows);
                const usedW = S.left + S.cols * S.w + (S.cols - 1) * S.gx, usedH = S.top + S.rows * S.h + (S.rows - 1) * S.gy;
                document.getElementById('fitWarn').textContent = usedW > 210.5 || usedH > 297.5 ? `These sizes go past the A4 page (${usedW.toFixed(1)} × ${usedH.toFixed(1)} mm of 210 × 297). Make the labels, gaps or margins smaller.` : '';
                const list = [];
                ASSETS.forEach(a => { for (let i = 0; i < Math.max(1, S.copies | 0); i++) list.push(a); });
                const skip = Math.max(0, (S.start | 0) - 1) % per;
                const slots = skip + list.length, pages = Math.ceil(slots / per);
                const stack = S.h > S.w * 0.95;
                let html = '';
                for (let pg = 0; pg < pages; pg++) {
                    html += '<div class="sheet">';
                    for (let i = 0; i < per; i++) {
                        const n = pg * per + i, r = Math.floor(i / S.cols), c = i % S.cols;
                        const x = S.left + c * (S.w + S.gx) + (S.dx || 0), y = S.top + r * (S.h + S.gy) + (S.dy || 0);
                        const a = n >= skip ? list[n - skip] : null;
                        html += `<div class="lab outline ${S.printLines ? 'printline' : ''} ${a ? '' : 'empty'} ${stack ? 'stack' : ''}" style="left:${x}mm;top:${y}mm;width:${S.w}mm;height:${S.h}mm;padding:${S.pad}mm">${a ? label(a) : ''}</div>`;
                    }
                    html += '</div>';
                }
                box.innerHTML = html;
                document.getElementById('summary').textContent = `${list.length} label${list.length === 1 ? '' : 's'} on ${pages} sheet${pages === 1 ? '' : 's'} · ${per} per sheet${skip ? ' · starting at label ' + (skip + 1) : ''}`;
            }
            const z = document.getElementById('zoom');
            if (z) {
                const setZ = () => { document.getElementById('zoomBox').style.zoom = z.value / 100; };
                z.addEventListener('input', setZ); setZ();
            }
            fill(); draw();
        })();
    </script>
</body>

</html>
