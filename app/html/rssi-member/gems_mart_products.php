<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");
include_once(__DIR__ . "/../image_functions.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Gems Mart products (admins): add, edit, set price and photo, mark sold out, hide or show.
 * Table `products` (id, name, price, image_url, sold_out, is_active), shown in gems-mart.php.
 * Products are never deleted, because past orders point to them: hide them instead.
 * Photos are uploaded to the same Drive folder as post photos and shown through processImageUrl().
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
const GMP_FOLDER = '1UXkDUMIVcr_XxNKimhFQTNuhlu_ek_AE';
const GMP_MAX_MB = 5;
const GMP_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    header('Content-Type: application/json');
    $out = function (array $d, int $c = 200) { http_response_code($c); echo json_encode($d); exit; };
    if (!$isAdmin) $out(['success' => false, 'message' => 'Only admins can change products.'], 403);
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $name = trim((string)($_POST['name'] ?? ''));
        $price = (int)($_POST['price'] ?? 0);
        $url = trim((string)($_POST['image_url'] ?? ''));
        if ($name === '') $out(['success' => false, 'message' => 'Please give the product a name.']);
        if ($price < 1) $out(['success' => false, 'message' => 'Please set the price in gems (1 or more).']);
        if ($url !== '' && !preg_match('~^https?://~i', $url)) $out(['success' => false, 'message' => 'The photo link must start with http:// or https://']);
        $f = $_FILES['photo'] ?? null;
        if ($f && !empty($f['name'])) {
            if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) $out(['success' => false, 'message' => 'The photo could not be read. Please choose it again.']);
            if ($f['size'] > GMP_MAX_MB * 1048576) $out(['success' => false, 'message' => 'The photo is larger than ' . GMP_MAX_MB . ' MB.']);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!isset(GMP_TYPES[$mime])) $out(['success' => false, 'message' => 'Please use a JPG, PNG or WebP photo.']);
            $fname = 'gems_mart_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $name) . '_' . time();
            $link = uploadeToDrive(['name' => $fname . '.' . GMP_TYPES[$mime], 'type' => $mime, 'tmp_name' => $f['tmp_name']], GMP_FOLDER, $fname);
            if (!$link) $out(['success' => false, 'message' => 'Could not upload the photo to Drive. Please try again.']);
            $url = $link;
        }
        if ($id > 0) {
            $r = pg_query_params($con, "UPDATE products SET name = $2, price = $3, image_url = NULLIF($4, '') WHERE id = $1", [$id, mb_substr($name, 0, 200), $price, $url]);
            if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Could not save. Refresh the page and try again.'], 500);
            $out(['success' => true, 'id' => $id, 'message' => '“' . $name . '” saved.']);
        }
        $r = pg_query_params($con, "INSERT INTO products (name, price, image_url, sold_out, is_active) VALUES ($1, $2, NULLIF($3, ''), FALSE, TRUE) RETURNING id", [mb_substr($name, 0, 200), $price, $url]);
        if (!$r) { error_log('[gems_mart_products] ' . pg_last_error($con)); $out(['success' => false, 'message' => 'Could not add the product. Please try again.'], 500); }
        $out(['success' => true, 'id' => (int)pg_fetch_result($r, 0, 0), 'message' => '“' . $name . '” added and shown in Gems Mart.']);
    }
    if ($action === 'flag') {
        $field = ['sold_out' => 'sold_out', 'is_active' => 'is_active'][$_POST['field'] ?? ''] ?? null;
        if (!$field || $id < 1) $out(['success' => false, 'message' => 'Unknown change.'], 400);
        $on = ($_POST['value'] ?? '') === '1';
        $r = pg_query_params($con, "UPDATE products SET $field = $2 WHERE id = $1", [$id, $on ? 't' : 'f']);
        if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Could not save. Refresh the page and try again.'], 500);
        $msg = $field === 'sold_out' ? ($on ? 'Marked sold out.' : 'Back on sale.') : ($on ? 'Shown in Gems Mart.' : 'Hidden from Gems Mart.');
        $out(['success' => true, 'message' => $msg]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
}

$rows = [];
if ($isAdmin) {
    $r = pg_query($con, "SELECT p.id, p.name, p.price, p.image_url, p.sold_out, p.is_active,
                                COALESCE(SUM(oi.quantity) FILTER (WHERE oi.status IS NULL OR oi.status <> 'Refunded'), 0) AS ordered,
                                COUNT(oi.id) FILTER (WHERE oi.status IS NULL OR oi.status = 'Pending') AS waiting
                         FROM products p LEFT JOIN order_items oi ON oi.product_id = p.id
                         GROUP BY p.id, p.name, p.price, p.image_url, p.sold_out, p.is_active ORDER BY p.is_active DESC, p.name");
    while ($r && ($p = pg_fetch_assoc($r))) $rows[] = $p;
}
$live = count(array_filter($rows, fn($p) => $p['is_active'] === 't' && $p['sold_out'] !== 't'));
$sold = count(array_filter($rows, fn($p) => $p['is_active'] === 't' && $p['sold_out'] === 't'));
$hidden = count(array_filter($rows, fn($p) => $p['is_active'] !== 't'));
$waiting = array_sum(array_map(fn($p) => (int)$p['waiting'], $rows));
$img = fn($u) => $u ? (function_exists('processImageUrl') ? processImageUrl($u) : $u) : '';
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .gp { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; --gem: #7c3aed; }
        .gp-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); }
        .gp-top { padding: 16px 18px; display: flex; flex-wrap: wrap; gap: 12px 16px; align-items: center; margin-bottom: 16px; }
        .gp-stat { background: var(--soft); border-radius: 12px; padding: 8px 14px; font-size: 13px; color: var(--sub); }
        .gp-stat b { display: block; font-size: 19px; color: var(--ink); line-height: 1.2; }
        .gp-stat.warn b { color: #b06000; }
        .gp-top .sp { flex: 1; }
        .gp-find { position: relative; min-width: 220px; }
        .gp-find i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .gp-find input { width: 100%; border: 1px solid #dde3ea; border-radius: 10px; padding: 8px 10px 8px 32px; font-size: 14px; background: var(--soft); }
        .gp-add { border-radius: 10px; font-weight: 600; background: var(--gem); border-color: var(--gem); }
        .gp-add:hover { background: #6d28d9; border-color: #6d28d9; }
        .gp-list { display: flex; flex-direction: column; gap: 10px; }
        .gp-row { display: grid; grid-template-columns: 64px minmax(0, 1fr) auto auto auto; gap: 14px; align-items: center; padding: 10px 14px; }
        .gp-row.off { background: #fafbfc; }
        .gp-row.off .gp-thumb { filter: grayscale(1); opacity: .6; }
        .gp-thumb { width: 64px; height: 64px; border-radius: 12px; background: var(--soft); display: grid; place-items: center; overflow: hidden; }
        .gp-thumb img { width: 100%; height: 100%; object-fit: cover; }
        .gp-thumb i { font-size: 26px; color: #cdbdf5; }
        .gp-name { font-weight: 600; color: var(--ink); }
        .gp-meta { font-size: 12.5px; color: var(--sub); display: flex; gap: 4px 12px; flex-wrap: wrap; margin-top: 2px; }
        .gp-price { font-weight: 700; color: var(--gem); white-space: nowrap; }
        .gp-flags { display: flex; flex-direction: column; gap: 4px; font-size: 13px; }
        .gp-flags .form-check { margin: 0; min-height: 0; }
        .gp-chip { font-size: 11px; font-weight: 700; border-radius: 20px; padding: 1px 8px; }
        .gp-chip.sold { background: #fdecea; color: #b3261e; } .gp-chip.hid { background: #eceff1; color: #5f6368; } .gp-chip.wait { background: #fff4d6; color: #8a5a00; }
        .gp-edit { border: 0; border-radius: 9px; padding: 6px 12px; font-weight: 600; font-size: 13.5px; background: var(--soft); color: #374151; }
        .gp-edit:hover { background: #eef2f8; }
        .gp-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .gp-empty i { font-size: 36px; color: #cdbdf5; display: block; margin-bottom: 6px; }
        .gp-drop { border: 2px dashed #d7cdf5; border-radius: 14px; display: grid; grid-template-columns: 96px 1fr; gap: 14px; align-items: center; padding: 12px; cursor: pointer; }
        .gp-drop:hover, .gp-drop.over { background: #faf7ff; border-color: #a78bfa; }
        .gp-drop .pv { width: 96px; height: 96px; border-radius: 12px; background: var(--soft); display: grid; place-items: center; overflow: hidden; }
        .gp-drop .pv img { width: 100%; height: 100%; object-fit: cover; }
        .gp-drop .pv i { font-size: 30px; color: #cdbdf5; }
        .gp-drop .t { font-size: 14px; color: var(--sub); }
        .gp-drop .t b { color: var(--ink); }
        .gp-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 768px) {
            .gp-row { grid-template-columns: 56px minmax(0, 1fr) auto; }
            .gp-thumb { width: 56px; height: 56px; }
            .gp-flags { grid-column: 2 / 3; flex-direction: row; gap: 14px; }
            .gp-row .gp-edit { grid-column: 3; grid-row: 1 / span 2; }
            .gp-top .sp { display: none; }
            .gp-find { flex: 1 1 100%; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>
    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section gp">
            <?php if (!$isAdmin): ?>
                <div class="gp-card gp-empty"><i class="bi bi-shield-lock"></i>Only admins can manage Gems Mart products. <a href="gems-mart.php">Go to Gems Mart</a></div>
            <?php else: ?>
                <div class="gp-card gp-top">
                    <div class="gp-stat"><b><?php echo $live; ?></b>on sale</div>
                    <div class="gp-stat"><b><?php echo $sold; ?></b>sold out</div>
                    <div class="gp-stat"><b><?php echo $hidden; ?></b>hidden</div>
                    <a class="gp-stat text-decoration-none <?php echo $waiting ? 'warn' : ''; ?>" href="my-orders.php"><b><?php echo $waiting; ?></b>items to deliver <i class="bi bi-arrow-right"></i></a>
                    <div class="sp"></div>
                    <div class="gp-find"><i class="bi bi-search"></i><input type="search" id="gpFind" placeholder="Find a product" aria-label="Find a product"></div>
                    <a class="btn btn-light" href="gems-mart.php" style="border-radius:10px"><i class="bi bi-eye me-1"></i> View shop</a>
                    <button type="button" class="btn btn-primary gp-add" id="gpAddBtn"><i class="bi bi-plus-lg me-1"></i> Add product</button>
                </div>

                <div class="gp-list" id="gpList">
                    <?php if (!$rows): ?>
                        <div class="gp-card gp-empty"><i class="bi bi-gift"></i>No products yet. Add the first one.</div>
                    <?php endif; ?>
                    <?php foreach ($rows as $p): $on = $p['is_active'] === 't'; $so = $p['sold_out'] === 't'; ?>
                        <div class="gp-card gp-row <?php echo $on ? '' : 'off'; ?>" id="p-<?php echo (int)$p['id']; ?>" data-id="<?php echo (int)$p['id']; ?>" data-name="<?php echo $h($p['name']); ?>" data-price="<?php echo (int)$p['price']; ?>" data-url="<?php echo $h($p['image_url']); ?>" data-img="<?php echo $h($img($p['image_url'])); ?>">
                            <div class="gp-thumb"><?php if ($p['image_url']): ?><img src="<?php echo $h($img($p['image_url'])); ?>" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-gift'}))"><?php else: ?><i class="bi bi-gift"></i><?php endif; ?></div>
                            <div style="min-width:0">
                                <div class="gp-name"><?php echo $h($p['name']); ?></div>
                                <div class="gp-meta"><span>#<?php echo (int)$p['id']; ?></span><span><?php echo (int)$p['ordered']; ?> ordered</span>
                                    <?php if ((int)$p['waiting']): ?><span class="gp-chip wait"><?php echo (int)$p['waiting']; ?> to deliver</span><?php endif; ?>
                                    <?php if (!$on): ?><span class="gp-chip hid">Hidden</span><?php elseif ($so): ?><span class="gp-chip sold">Sold out</span><?php endif; ?></div>
                            </div>
                            <div class="gp-price"><i class="bi bi-gem"></i> <?php echo number_format((int)$p['price']); ?></div>
                            <div class="gp-flags">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="s<?php echo (int)$p['id']; ?>" data-field="is_active" <?php echo $on ? 'checked' : ''; ?>><label class="form-check-label" for="s<?php echo (int)$p['id']; ?>">Shown</label></div>
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="o<?php echo (int)$p['id']; ?>" data-field="sold_out" <?php echo $so ? 'checked' : ''; ?>><label class="form-check-label" for="o<?php echo (int)$p['id']; ?>">Sold out</label></div>
                            </div>
                            <button type="button" class="gp-edit" data-edit><i class="bi bi-pencil me-1"></i>Edit</button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="text-muted mt-3" style="font-size:13px"><i class="bi bi-info-circle me-1"></i>Products can't be deleted because past orders refer to them. Switch off <b>Shown</b> to remove one from the shop.</p>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <div class="modal fade" id="gpForm" tabindex="-1" aria-labelledby="gpFormTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="gpFormEl" style="border-radius:16px" novalidate>
                    <div class="modal-header"><h5 class="modal-title" id="gpFormTitle">Add product</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="">
                        <div class="mb-3"><label class="form-label fw-semibold" for="gpName">Name</label><input class="form-control" id="gpName" name="name" maxlength="200" placeholder="e.g. RSSI water bottle"></div>
                        <div class="mb-3"><label class="form-label fw-semibold" for="gpPrice">Price in gems</label>
                            <div class="input-group"><span class="input-group-text"><i class="bi bi-gem" style="color:#7c3aed"></i></span><input class="form-control" id="gpPrice" name="price" type="number" min="1" step="1" placeholder="e.g. 500"></div></div>
                        <div class="mb-2"><div class="form-label fw-semibold">Photo</div>
                            <label class="gp-drop" id="gpDrop"><input type="file" name="photo" id="gpFile" accept="image/jpeg,image/png,image/webp" hidden>
                                <span class="pv" id="gpPv"><i class="bi bi-image"></i></span>
                                <span class="t" id="gpDropText"><b>Drop a photo here or choose one</b><br>JPG, PNG or WebP, up to <?php echo GMP_MAX_MB; ?> MB. A square photo looks best.</span></label></div>
                        <details class="mb-1" id="gpUrlBox"><summary style="font-size:13.5px;color:#4b5563;cursor:pointer">Or paste a photo link</summary>
                            <input class="form-control mt-2" id="gpUrl" name="image_url" placeholder="https://drive.google.com/file/d/…/view"></details>
                        <div class="alert alert-danger py-2 mt-3 mb-0" id="gpErr" hidden></div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary gp-add" id="gpSave">Add product</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($isAdmin): ?>
        <script>
            (function() {
                const $id = (s) => document.getElementById(s);
                const toast = (m) => { const t = document.createElement('div'); t.className = 'gp-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 2600); };
                try { const m = sessionStorage.getItem('gpToast'); if (m) { sessionStorage.removeItem('gpToast'); toast(m); } const f = sessionStorage.getItem('gpFocus'); if (f) { sessionStorage.removeItem('gpFocus'); const el = $id('p-' + f); if (el) { el.scrollIntoView({ block: 'center' }); el.style.boxShadow = '0 0 0 3px #a78bfa'; setTimeout(() => el.style.boxShadow = '', 2400); } } } catch (e) { }
                const post = async (fd) => {
                    const r = await fetch('gems_mart_products.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } });
                    let d = {}; try { d = await r.json(); } catch (e) { }
                    if (!d.success) throw new Error(d.message || 'Could not save. Please try again.');
                    return d;
                };
                // switches save straight away
                $id('gpList').addEventListener('change', async (e) => {
                    const sw = e.target.closest('[data-field]'); if (!sw) return;
                    const row = sw.closest('.gp-row'), fd = new FormData();
                    fd.append('action', 'flag'); fd.append('id', row.dataset.id); fd.append('field', sw.dataset.field); fd.append('value', sw.checked ? '1' : '0');
                    sw.disabled = true;
                    try { const d = await post(fd); toast(d.message); if (sw.dataset.field === 'is_active') row.classList.toggle('off', !sw.checked); }
                    catch (err) { sw.checked = !sw.checked; alert(err.message); }
                    sw.disabled = false;
                });
                $id('gpFind').addEventListener('input', (e) => {
                    const q = e.target.value.toLowerCase().trim();
                    document.querySelectorAll('.gp-row').forEach(r => r.hidden = q && !r.dataset.name.toLowerCase().includes(q));
                });
                // add / edit
                const form = $id('gpFormEl'), modal = new bootstrap.Modal('#gpForm'), file = $id('gpFile'), drop = $id('gpDrop');
                const preview = (src) => { $id('gpPv').innerHTML = src ? `<img src="${src}" alt="">` : '<i class="bi bi-image"></i>'; };
                function open(row) {
                    form.reset(); $id('gpErr').hidden = true;
                    form.id.value = row ? row.dataset.id : '';
                    $id('gpFormTitle').textContent = row ? 'Edit product' : 'Add product';
                    $id('gpSave').textContent = row ? 'Save changes' : 'Add product';
                    if (row) { form.name.value = row.dataset.name; form.price.value = row.dataset.price; form.image_url.value = row.dataset.url; }
                    $id('gpUrlBox').open = !!(row && row.dataset.url && !/drive\.google\.com/.test(row.dataset.url));
                    preview(row ? row.dataset.img : '');
                    $id('gpDropText').innerHTML = row && row.dataset.url ? '<b>Drop a new photo to replace it</b><br>Or leave it as it is.' : '<b>Drop a photo here or choose one</b><br>JPG, PNG or WebP, up to <?php echo GMP_MAX_MB; ?> MB. A square photo looks best.';
                    modal.show(); setTimeout(() => $id('gpName').focus(), 300);
                }
                $id('gpAddBtn').addEventListener('click', () => open(null));
                $id('gpList').addEventListener('click', (e) => { if (e.target.closest('[data-edit]')) open(e.target.closest('.gp-row')); });
                const pick = () => { const f = file.files[0]; if (!f) return; preview(URL.createObjectURL(f)); $id('gpDropText').innerHTML = `<b>${f.name.replace(/[<>&]/g, '')}</b><br>${(f.size / 1048576).toFixed(1)} MB · click to change`; };
                file.addEventListener('change', pick);
                ['dragover', 'dragenter'].forEach(ev => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
                ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, () => drop.classList.remove('over')));
                drop.addEventListener('drop', (e) => { e.preventDefault(); if (e.dataTransfer.files.length) { file.files = e.dataTransfer.files; pick(); } });
                $id('gpUrl').addEventListener('input', (e) => { if (!file.files.length) preview(/^https?:\/\//.test(e.target.value) && !/drive\.google\.com/.test(e.target.value) ? e.target.value : ''); });
                form.addEventListener('input', () => $id('gpErr').hidden = true);
                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    const err = (m) => { $id('gpErr').textContent = m; $id('gpErr').hidden = false; };
                    if (!form.name.value.trim()) { err('Please give the product a name.'); return; }
                    if (!(parseInt(form.price.value) >= 1)) { err('Please set the price in gems (1 or more).'); return; }
                    const f = file.files[0];
                    if (f && f.size > <?php echo GMP_MAX_MB; ?> * 1048576) { err('The photo is larger than <?php echo GMP_MAX_MB; ?> MB.'); return; }
                    $id('gpSave').disabled = true; $id('gpSave').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + (f ? 'Uploading photo…' : 'Saving…');
                    try {
                        const d = await post(new FormData(form));
                        try { sessionStorage.setItem('gpToast', d.message); sessionStorage.setItem('gpFocus', d.id); } catch (er) { }
                        location.reload();
                    } catch (ex) { err(ex.message); $id('gpSave').disabled = false; $id('gpSave').textContent = form.id.value ? 'Save changes' : 'Add product'; }
                });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
