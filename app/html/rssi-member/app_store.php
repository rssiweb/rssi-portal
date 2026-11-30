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

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        @media (min-width:767px) {
            .left {
                margin-left: 2%;
            }
        }

        .app-icon {
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            border-radius: 12px;
            object-fit: cover;
            background: #f1f3f5;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            color: #6c757d;
        }

        .app-name {
            font-weight: 600;
            margin: 0;
            line-height: 1.2;
        }

        .app-desc {
            font-size: 13px;
            color: #6c757d;
            margin: 2px 0 0;
            max-width: 380px;
        }
    </style>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>

</head>

<!-- =========================
     NAVIGATION LINKS     
============================== -->

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <h5 class="card-title">RSSI App Store <span class="text-muted fs-6">Mobile &amp; desktop applications by RSSI NGO</span></h5>

                            <?php if (!empty($resultArr)) : ?>

                                <!-- Filters (use the search box on the right to search by app name) -->
                                <div class="row g-2 mb-3">
                                    <div class="col-md-3 col-6">
                                        <select id="filterPlatform" class="form-select form-select-sm" aria-label="Filter by platform">
                                            <option value="">All platforms</option>
                                            <option value="Mobile">Mobile</option>
                                            <option value="Desktop">Desktop</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3 col-6">
                                        <select id="filterStatus" class="form-select form-select-sm" aria-label="Filter by status">
                                            <option value="">All statuses</option>
                                            <?php foreach ($statusMeta as $meta) : ?>
                                                <option value="<?php echo $meta['label']; ?>"><?php echo $meta['label']; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="table-responsive">
                                    <table id="appsTable" class="table table-hover align-middle" style="width:100%">
                                        <thead>
                                            <tr>
                                                <th>App</th>
                                                <th>Platform</th>
                                                <th>Version</th>
                                                <th>Published On</th>
                                                <th>Status</th>
                                                <th class="text-center">Download</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($resultArr as $app) :
                                                $effective = app_effective_status($app);
                                                $meta      = $statusMeta[$effective] ?? ['label' => ucfirst($effective), 'class' => 'bg-secondary'];
                                                $url       = app_safe_url($app['download_url']);
                                                $isMobile  = ($app['platform'] === 'mobile');
                                                $canDownload = $url !== '' && in_array($effective, ['active', 'outdated'], true);
                                                $iconUrl   = app_safe_url($app['icon_url']);
                                            ?>
                                                <tr>
                                                    <td>
                                                        <div class="d-flex align-items-center gap-3">
                                                            <?php if ($iconUrl !== '') : ?>
                                                                <img src="<?php echo htmlspecialchars($iconUrl); ?>" alt="" class="app-icon">
                                                            <?php else : ?>
                                                                <span class="app-icon"><i class="bi <?php echo $isMobile ? 'bi-phone' : 'bi-pc-display'; ?>"></i></span>
                                                            <?php endif; ?>
                                                            <div>
                                                                <p class="app-name"><?php echo htmlspecialchars($app['app_name']); ?></p>
                                                                <?php if (!empty($app['description'])) : ?>
                                                                    <p class="app-desc"><?php echo htmlspecialchars($app['description']); ?></p>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <?php echo $isMobile ? 'Mobile' : 'Desktop'; ?>
                                                        <?php if (!empty($app['os_support'])) : ?>
                                                            <div class="small text-muted"><?php echo htmlspecialchars($app['os_support']); ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php echo htmlspecialchars($app['version'] ?: '-'); ?>
                                                        <?php if (!empty($app['file_size'])) : ?>
                                                            <div class="small text-muted"><?php echo htmlspecialchars($app['file_size']); ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td data-order="<?php echo htmlspecialchars((string) $app['published_on']); ?>">
                                                        <?php echo app_date($app['published_on']); ?>
                                                        <?php if (!empty($app['last_updated'])) : ?>
                                                            <div class="small text-muted">Updated <?php echo app_date($app['last_updated']); ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge <?php echo $meta['class']; ?>"><?php echo $meta['label']; ?></span>
                                                        <?php if (!empty($app['support_until'])) : ?>
                                                            <div class="small text-muted">Support till <?php echo app_date($app['support_until']); ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-center">
                                                        <?php if ($canDownload) : ?>
                                                            <a href="<?php echo htmlspecialchars($url); ?>" target="_blank" rel="noopener noreferrer"
                                                                class="btn btn-sm <?php echo $effective === 'outdated' ? 'btn-outline-warning' : 'btn-primary'; ?>"
                                                                <?php echo $effective === 'outdated' ? 'title="This version is outdated"' : ''; ?>>
                                                                <i class="bi bi-download"></i> Download
                                                            </a>
                                                        <?php else : ?>
                                                            <button type="button" class="btn btn-sm btn-outline-secondary" disabled>
                                                                <i class="bi bi-slash-circle"></i> Unavailable
                                                            </button>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>

                            <?php else : ?>
                                <p class="text-muted mb-0">No apps have been published yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            <?php if (!empty($resultArr)) : ?>
                var table = $('#appsTable').DataTable({
                    order: [
                        [0, 'asc']
                    ], // A to Z by app name
                    pageLength: 10,
                    columnDefs: [{
                        targets: 5,
                        orderable: false,
                        searchable: false
                    }],
                    language: {
                        search: 'Search app:',
                        searchPlaceholder: 'Type app name...'
                    }
                });

                $('#filterPlatform').on('change', function() {
                    table.column(1).search(this.value).draw();
                });
                $('#filterStatus').on('change', function() {
                    table.column(4).search(this.value).draw();
                });
            <?php endif; ?>
        });
    </script>

</body>

</html>