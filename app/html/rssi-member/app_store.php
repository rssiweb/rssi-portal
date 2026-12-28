<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

$result = pg_query(
    $con,
    "SELECT id, app_name, description, platform, os_support, version, file_size, icon_url,
            download_url, published_on, last_updated, support_until, status
     FROM rssi_apps
     WHERE is_visible = true
     ORDER BY app_name ASC"
);
if (!$result) {
    echo "An error occurred.\n";
    exit;
}

$resultArr = pg_fetch_all($result);

/* ---------- helpers ---------- */

// Status shown to the user. An 'active' app whose support_until date has passed shows as Expired.
function app_effective_status(array $app): string
{
    $status = $app['status'];
    if ($status === 'active' && !empty($app['support_until']) && $app['support_until'] < date('Y-m-d')) {
        return 'expired';
    }
    return $status;
}

// Only allow http(s) links, so a bad value in the database can never become a javascript: link
function app_safe_url($url): string
{
    $url = trim((string) $url);
    return preg_match('#^https?://#i', $url) ? $url : '';
}

function app_date($date): string
{
    return empty($date) ? '-' : date('d M Y', strtotime($date));
}

$statusMeta = [
    'active'     => ['label' => 'Active',     'class' => 'bg-success'],
    'outdated'   => ['label' => 'Outdated',   'class' => 'bg-warning text-dark'],
    'expired'    => ['label' => 'Expired',    'class' => 'bg-danger'],
    'no_support' => ['label' => 'No Support', 'class' => 'bg-secondary'],
];
?>
<?php
include_once("../../util/ui_util.php");
require_once __DIR__ . '/config/menu_config.php';
$apps = $resultArr ?: [];
$pill = ['active' => 'ok', 'outdated' => 'wait', 'expired' => 'bad', 'no_support' => 'muted'];
$label = ['active' => 'Active', 'outdated' => 'Outdated', 'expired' => 'Expired', 'no_support' => 'No support'];
?>
<!doctype html>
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
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <?= ui_css() ?>
    <style>
        .as-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 14px; padding: 16px; }
        .as-app { border: 1px solid var(--rm-line); border-radius: 16px; padding: 16px; display: flex; flex-direction: column; gap: 10px; background: #fff; }
        .as-top { display: flex; gap: 12px; align-items: flex-start; }
        .as-ic { width: 56px; height: 56px; border-radius: 14px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-size: 1.6rem; flex: none; overflow: hidden; }
        .as-ic img { width: 100%; height: 100%; object-fit: cover; }
        .as-name { font-weight: 700; font-size: 1rem; }
        .as-desc { font-size: .86rem; color: #475569; flex: 1; }
        .as-meta { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: .78rem; color: var(--rm-sub); }
        .as-foot { display: flex; gap: 8px; align-items: center; }
        .as-filters button { border: 1px solid var(--rm-line); background: #fff; border-radius: 999px; padding: 5px 12px; font-size: .84rem; font-weight: 600; color: #3c4b6b; }
        .as-filters button.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?= ui_nav('apps', 'app_store.php') ?>
            <div class="ui-card">
                <div class="ui-bar">
                    <div class="as-filters d-flex gap-2" id="pf">
                        <button type="button" class="on" data-p="">All</button>
                        <button type="button" data-p="mobile"><i class="bi bi-phone"></i> Mobile</button>
                        <button type="button" data-p="desktop"><i class="bi bi-laptop"></i> Desktop</button>
                    </div>
                    <div class="input-group input-group-sm ms-auto" style="max-width:260px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Find an app"></div>
                </div>
                <?php if (!$apps): ?>
                    <div class="rm-empty py-5"><i class="bi bi-grid-3x3-gap"></i>No apps are published yet.</div>
                <?php else: ?>
                    <div class="as-grid" id="grid">
                        <?php foreach ($apps as $app): $st = app_effective_status($app); $url = app_safe_url($app['download_url']); $icon = app_safe_url($app['icon_url']); $mob = $app['platform'] === 'mobile'; $usable = in_array($st, ['active', 'outdated'], true); ?>
                            <div class="as-app" data-p="<?= htmlspecialchars($app['platform']) ?>" data-q="<?= htmlspecialchars(strtolower($app['app_name'] . ' ' . $app['description'] . ' ' . $app['os_support'])) ?>">
                                <div class="as-top">
                                    <div class="as-ic"><?php if ($icon): ?><img src="<?= htmlspecialchars($icon) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><i class="bi <?= $mob ? 'bi-phone' : 'bi-laptop' ?>"></i><?php endif; ?></div>
                                    <div class="flex-fill"><div class="as-name"><?= htmlspecialchars($app['app_name']) ?></div>
                                        <div class="ui-sub"><?= $mob ? 'Mobile' : 'Desktop' ?><?= $app['os_support'] ? ' · ' . htmlspecialchars($app['os_support']) : '' ?></div></div>
                                    <span class="rm-pill <?= $pill[$st] ?? 'muted' ?>"><?= $label[$st] ?? htmlspecialchars($st) ?></span>
                                </div>
                                <?php if ($app['description']): ?><div class="as-desc"><?= htmlspecialchars($app['description']) ?></div><?php endif; ?>
                                <div class="as-meta">
                                    <?php if ($app['version']): ?><span><i class="bi bi-tag"></i> v<?= htmlspecialchars(ltrim($app['version'], 'vV')) ?></span><?php endif; ?>
                                    <?php if ($app['file_size']): ?><span><i class="bi bi-hdd"></i> <?= htmlspecialchars($app['file_size']) ?></span><?php endif; ?>
                                    <span><i class="bi bi-calendar3"></i> <?= $app['last_updated'] ? 'Updated ' . app_date($app['last_updated']) : 'Published ' . app_date($app['published_on']) ?></span>
                                    <?php if ($app['support_until']): ?><span><i class="bi bi-shield-check"></i> Support till <?= app_date($app['support_until']) ?></span><?php endif; ?>
                                </div>
                                <div class="as-foot">
                                    <?php if ($url && $usable): ?>
                                        <a class="btn btn-primary btn-sm flex-fill" href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener"><i class="bi bi-download"></i> Download</a>
                                        <?php if ($mob): ?><button type="button" class="btn btn-light btn-sm js-qr" data-url="<?= htmlspecialchars($url) ?>" data-name="<?= htmlspecialchars($app['app_name']) ?>" title="Scan with your phone"><i class="bi bi-qr-code"></i></button><?php endif; ?>
                                    <?php elseif ($url): ?>
                                        <button type="button" class="btn btn-light btn-sm flex-fill" disabled><?= $st === 'expired' ? 'Support has ended' : 'Not supported any more' ?></button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-light btn-sm flex-fill" disabled>Download link coming soon</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="rm-empty py-4" id="noHit" hidden>No app matches.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div class="modal fade" id="qrModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content text-center">
            <div class="modal-header"><h6 class="modal-title" id="qrTitle">Scan to download</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body"><div id="qrBox" class="d-flex justify-content-center"></div><div class="ui-sub mt-2">Open the camera on your phone and point it at the code.</div></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const cards = [...document.querySelectorAll('.as-app')], q = document.getElementById('q');
            let plat = '';
            const apply = () => { const t = q.value.trim().toLowerCase(); let n = 0; cards.forEach(c => { c.hidden = (plat && c.dataset.p !== plat) || (t && !c.dataset.q.includes(t)); n += !c.hidden; }); const nh = document.getElementById('noHit'); if (nh) nh.hidden = n > 0; };
            q.addEventListener('input', apply);
            document.querySelectorAll('#pf button').forEach(b => b.onclick = () => { document.querySelectorAll('#pf button').forEach(x => x.classList.toggle('on', x === b)); plat = b.dataset.p; apply(); });
            document.querySelectorAll('.js-qr').forEach(b => b.onclick = () => {
                const box = document.getElementById('qrBox'); box.innerHTML = '';
                document.getElementById('qrTitle').textContent = b.dataset.name;
                if (window.QRCode) new QRCode(box, { text: b.dataset.url, width: 200, height: 200 }); else box.textContent = b.dataset.url;
                bootstrap.Modal.getOrCreateInstance('#qrModal').show();
            });
        })();
    </script>
</body>

</html>
