<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/ui_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/* ---------- constants & helpers ---------- */

const APP_PLATFORMS = ['mobile' => 'Mobile', 'desktop' => 'Desktop'];
const APP_STATUSES  = [
    'active'     => ['label' => 'Active',     'class' => 'bg-success'],
    'outdated'   => ['label' => 'Outdated',   'class' => 'bg-warning text-dark'],
    'expired'    => ['label' => 'Expired',    'class' => 'bg-danger'],
    'no_support' => ['label' => 'No Support', 'class' => 'bg-secondary'],
];

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Only http(s) links are allowed (blocks javascript: and similar)
function app_url_ok(string $url): bool
{
    return $url === '' || (bool) preg_match('#^https?://\S+$#i', $url);
}

// Returns the date (Y-m-d), '' for empty, or false for an invalid date
function app_date_in(?string $value)
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : false;
}

function app_date_out($date): string
{
    return empty($date) ? '-' : date('d M Y', strtotime($date));
}

function flash(string $type, string $message): void
{
    $_SESSION['apps_flash'] = ['type' => $type, 'message' => $message];
}

function redirect_self(): void
{
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

if (empty($_SESSION['apps_csrf'])) {
    $_SESSION['apps_csrf'] = bin2hex(random_bytes(32));
}

/* ---------- handle actions (POST only) ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['apps_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        flash('danger', 'Session expired. Please try again.');
        redirect_self();
    }

    $action = $_POST['action'] ?? '';
    $id     = ctype_digit((string) ($_POST['id'] ?? '')) ? (int) $_POST['id'] : 0;

    /* Add or update an app */
    if ($action === 'save') {
        $name         = trim($_POST['app_name'] ?? '');
        $description  = trim($_POST['description'] ?? '');
        $platform     = $_POST['platform'] ?? '';
        $os_support   = trim($_POST['os_support'] ?? '');
        $version      = trim($_POST['version'] ?? '');
        $file_size    = trim($_POST['file_size'] ?? '');
        $icon_url     = trim($_POST['icon_url'] ?? '');
        $download_url = trim($_POST['download_url'] ?? '');
        $published_on = app_date_in($_POST['published_on'] ?? '');
        $last_updated = app_date_in($_POST['last_updated'] ?? '');
        $support_until = app_date_in($_POST['support_until'] ?? '');
        $status       = $_POST['status'] ?? '';
        $is_visible   = isset($_POST['is_visible']) ? 'true' : 'false';

        $errors = [];
        if ($name === '' || mb_strlen($name) > 255) $errors[] = 'App name is required (max 255 characters).';
        if (!isset(APP_PLATFORMS[$platform]))       $errors[] = 'Choose a valid platform.';
        if (!isset(APP_STATUSES[$status]))          $errors[] = 'Choose a valid status.';
        if (!app_url_ok($download_url))             $errors[] = 'Download link must start with http:// or https://';
        if (!app_url_ok($icon_url))                 $errors[] = 'Icon link must start with http:// or https://';
        if ($published_on === false || $last_updated === false || $support_until === false) {
            $errors[] = 'One of the dates is invalid.';
        }

        if ($errors) {
            flash('danger', implode(' ', $errors));
            redirect_self();
        }

        // empty text/date fields are stored as NULL
        $nn = fn($v) => ($v === '' ? null : $v);
        $params = [
            $name,
            $nn($description),
            $platform,
            $nn($os_support),
            $nn($version),
            $nn($file_size),
            $nn($icon_url),
            $nn($download_url),
            $nn($published_on),
            $nn($last_updated),
            $nn($support_until),
            $status,
            $is_visible,
        ];

        if ($id > 0) {
            $params[] = $id;
            $ok = pg_query_params(
                $con,
                "UPDATE rssi_apps SET app_name=$1, description=$2, platform=$3, os_support=$4, version=$5,
                        file_size=$6, icon_url=$7, download_url=$8, published_on=$9, last_updated=$10,
                        support_until=$11, status=$12, is_visible=$13
                 WHERE id=$14",
                $params
            );
            $okMsg = 'App updated.';
        } else {
            $ok = pg_query_params(
                $con,
                "INSERT INTO rssi_apps (app_name, description, platform, os_support, version, file_size,
                        icon_url, download_url, published_on, last_updated, support_until, status, is_visible)
                 VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13)",
                $params
            );
            $okMsg = 'App added.';
        }

        if ($ok) {
            flash('success', $okMsg);
        } else {
            error_log('rssi_apps save failed: ' . pg_last_error($con));
            flash('danger', 'Could not save the app. Please try again.');
        }
        redirect_self();
    }

    /* Change status (active / outdated / expired / no support) */
    if ($action === 'set_status' && $id > 0) {
        $status = $_POST['status'] ?? '';
        if (isset(APP_STATUSES[$status])) {
            // clearing support_until on Active so an old date does not show it as Expired again
            $sql = $status === 'active'
                ? "UPDATE rssi_apps SET status=$1, support_until=NULL WHERE id=$2"
                : "UPDATE rssi_apps SET status=$1 WHERE id=$2";
            $ok = pg_query_params($con, $sql, [$status, $id]);
            $ok ? flash('success', 'Status changed to ' . APP_STATUSES[$status]['label'] . '.') : flash('danger', 'Could not change the status.');
        }
        redirect_self();
    }

    /* Show / hide on the public app store page */
    if ($action === 'toggle_visible' && $id > 0) {
        $ok = pg_query_params($con, "UPDATE rssi_apps SET is_visible = NOT is_visible WHERE id=$1", [$id]);
        $ok ? flash('success', 'Visibility changed.') : flash('danger', 'Could not change visibility.');
        redirect_self();
    }

    /* Remove permanently */
    if ($action === 'delete' && $id > 0) {
        $ok = pg_query_params($con, "DELETE FROM rssi_apps WHERE id=$1", [$id]);
        $ok ? flash('success', 'App removed.') : flash('danger', 'Could not remove the app.');
        redirect_self();
    }

    redirect_self();
}

/* ---------- load data ---------- */

$result = pg_query($con, "SELECT * FROM rssi_apps ORDER BY app_name ASC");
if (!$result) {
    echo "An error occurred.\n";
    exit;
}
$resultArr = pg_fetch_all($result);

$flash = $_SESSION['apps_flash'] ?? null;
unset($_SESSION['apps_flash']);
$csrf = $_SESSION['apps_csrf'];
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
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>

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

        .app-name {
            font-weight: 600;
            margin: 0;
        }

        .app-sub {
            font-size: 12px;
            color: #6c757d;
            margin: 0;
        }

        .status-select {
            min-width: 125px;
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

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <?= ui_nav('apps', 'app_management.php') ?>
            <div class="row">

                <div class="col-12">

                    <?php if ($flash) : ?>
                        <div class="alert alert-<?php echo h($flash['type']); ?> alert-dismissible fade show" role="alert">
                            <?php echo h($flash['message']); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php endif; ?>

                    <div class="card">
                        <div class="card-body">

                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 mb-3">
                                <h5 class="card-title p-0 m-0">Manage RSSI Apps</h5>
                                <div class="d-flex gap-2">
                                    <a href="app_store.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye"></i> View App Store</a>
                                    <button type="button" class="btn btn-primary btn-sm" id="btnAdd"><i class="bi bi-plus-lg"></i> Add App</button>
                                </div>
                            </div>

                            <?php if (!empty($resultArr)) : ?>
                                <div class="table-responsive">
                                    <table id="manageTable" class="table table-hover align-middle" style="width:100%">
                                        <thead>
                                            <tr>
                                                <th>App</th>
                                                <th>Platform</th>
                                                <th>Version</th>
                                                <th>Published</th>
                                                <th>Status</th>
                                                <th>Visible</th>
                                                <th class="text-end">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($resultArr as $app) :
                                                $st = APP_STATUSES[$app['status']] ?? ['label' => $app['status'], 'class' => 'bg-secondary'];
                                                $visible = ($app['is_visible'] === 't');
                                                $pastSupport = ($app['status'] === 'active' && !empty($app['support_until']) && $app['support_until'] < date('Y-m-d'));
                                            ?>
                                                <tr>
                                                    <td>
                                                        <p class="app-name"><?php echo h($app['app_name']); ?></p>
                                                        <?php if (!empty($app['os_support'])) : ?><p class="app-sub"><?php echo h($app['os_support']); ?></p><?php endif; ?>
                                                    </td>
                                                    <td><?php echo h(APP_PLATFORMS[$app['platform']] ?? $app['platform']); ?></td>
                                                    <td><?php echo h($app['version'] ?: '-'); ?></td>
                                                    <td data-order="<?php echo h($app['published_on']); ?>"><?php echo app_date_out($app['published_on']); ?></td>
                                                    <td>
                                                        <form method="post" class="status-form">
                                                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                                                            <input type="hidden" name="action" value="set_status">
                                                            <input type="hidden" name="id" value="<?php echo (int) $app['id']; ?>">
                                                            <select name="status" class="form-select form-select-sm status-select" aria-label="Change status">
                                                                <?php foreach (APP_STATUSES as $key => $meta) : ?>
                                                                    <option value="<?php echo h($key); ?>" <?php echo $app['status'] === $key ? 'selected' : ''; ?>><?php echo h($meta['label']); ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </form>
                                                        <?php if ($pastSupport) : ?>
                                                            <div class="small text-danger mt-1">Support ended <?php echo app_date_out($app['support_until']); ?></div>
                                                        <?php elseif (!empty($app['support_until'])) : ?>
                                                            <div class="small text-muted mt-1">Support till <?php echo app_date_out($app['support_until']); ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <form method="post">
                                                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                                                            <input type="hidden" name="action" value="toggle_visible">
                                                            <input type="hidden" name="id" value="<?php echo (int) $app['id']; ?>">
                                                            <button type="submit" class="btn btn-sm <?php echo $visible ? 'btn-outline-success' : 'btn-outline-secondary'; ?>" title="Click to <?php echo $visible ? 'hide' : 'show'; ?>">
                                                                <i class="bi <?php echo $visible ? 'bi-eye' : 'bi-eye-slash'; ?>"></i> <?php echo $visible ? 'Shown' : 'Hidden'; ?>
                                                            </button>
                                                        </form>
                                                    </td>
                                                    <td class="text-end text-nowrap">
                                                        <button type="button" class="btn btn-sm btn-outline-primary btn-edit"
                                                            data-app="<?php echo h(json_encode($app)); ?>"><i class="bi bi-pencil"></i> Edit</button>
                                                        <form method="post" class="d-inline delete-form">
                                                            <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                                                            <input type="hidden" name="action" value="delete">
                                                            <input type="hidden" name="id" value="<?php echo (int) $app['id']; ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger" data-name="<?php echo h($app['app_name']); ?>"><i class="bi bi-trash"></i> Remove</button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else : ?>
                                <p class="text-muted">No apps yet. Click <strong>Add App</strong> to publish the first one.</p>
                            <?php endif; ?>

                            <p class="small text-muted mb-0 mt-3">
                                <strong>Expire</strong> an app by setting its status to Expired or No Support, and it stays listed but its download is disabled.
                                <strong>Hidden</strong> apps are not shown on the app store page. <strong>Remove</strong> deletes the app permanently.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <!-- Add / Edit modal -->
    <div class="modal fade" id="appModal" tabindex="-1" aria-labelledby="appModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <form method="post" class="modal-content">
                <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" id="f_id" value="">

                <div class="modal-header">
                    <h5 class="modal-title" id="appModalTitle">Add App</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="f_app_name" class="form-label">App name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="f_app_name" name="app_name" maxlength="255" required>
                        </div>
                        <div class="col-md-4">
                            <label for="f_platform" class="form-label">Platform <span class="text-danger">*</span></label>
                            <select class="form-select" id="f_platform" name="platform" required>
                                <?php foreach (APP_PLATFORMS as $key => $label) : ?>
                                    <option value="<?php echo h($key); ?>"><?php echo h($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12">
                            <label for="f_description" class="form-label">Description</label>
                            <textarea class="form-control" id="f_description" name="description" rows="3"></textarea>
                        </div>

                        <div class="col-md-4">
                            <label for="f_os_support" class="form-label">OS support</label>
                            <input type="text" class="form-control" id="f_os_support" name="os_support" placeholder="Android, iOS / Windows 10/11">
                        </div>
                        <div class="col-md-4">
                            <label for="f_version" class="form-label">Version</label>
                            <input type="text" class="form-control" id="f_version" name="version" placeholder="1.0.0">
                        </div>
                        <div class="col-md-4">
                            <label for="f_file_size" class="form-label">File size</label>
                            <input type="text" class="form-control" id="f_file_size" name="file_size" placeholder="24 MB">
                        </div>

                        <div class="col-12">
                            <label for="f_download_url" class="form-label">Download link</label>
                            <input type="url" class="form-control" id="f_download_url" name="download_url" placeholder="https://...">
                        </div>
                        <div class="col-12">
                            <label for="f_icon_url" class="form-label">Icon link (optional)</label>
                            <input type="url" class="form-control" id="f_icon_url" name="icon_url" placeholder="https://...">
                        </div>

                        <div class="col-md-4">
                            <label for="f_published_on" class="form-label">Published on</label>
                            <input type="date" class="form-control" id="f_published_on" name="published_on">
                        </div>
                        <div class="col-md-4">
                            <label for="f_last_updated" class="form-label">Last updated</label>
                            <input type="date" class="form-control" id="f_last_updated" name="last_updated">
                        </div>
                        <div class="col-md-4">
                            <label for="f_support_until" class="form-label">Support until</label>
                            <input type="date" class="form-control" id="f_support_until" name="support_until">
                            <div class="form-text">After this date the app shows as Expired.</div>
                        </div>

                        <div class="col-md-6">
                            <label for="f_status" class="form-label">Status</label>
                            <select class="form-select" id="f_status" name="status">
                                <?php foreach (APP_STATUSES as $key => $meta) : ?>
                                    <option value="<?php echo h($key); ?>"><?php echo h($meta['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="f_is_visible" name="is_visible" checked>
                                <label class="form-check-label" for="f_is_visible">Show on app store page</label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            <?php if (!empty($resultArr)) : ?>
                $('#manageTable').DataTable({
                    order: [
                        [0, 'asc']
                    ],
                    columnDefs: [{
                        targets: [4, 5, 6],
                        orderable: false,
                        searchable: false
                    }],
                    language: {
                        search: 'Search app:',
                        searchPlaceholder: 'Type app name...'
                    }
                });
            <?php endif; ?>

            var modal = new bootstrap.Modal(document.getElementById('appModal'));
            var fields = ['app_name', 'description', 'platform', 'os_support', 'version', 'file_size',
                'download_url', 'icon_url', 'published_on', 'last_updated', 'support_until', 'status'
            ];

            function fill(app) {
                $('#f_id').val(app ? app.id : '');
                fields.forEach(function(f) {
                    var v = app && app[f] != null ? app[f] : '';
                    if (!app && f === 'status') v = 'active';
                    if (!app && f === 'platform') v = 'mobile';
                    $('#f_' + f).val(v);
                });
                $('#f_is_visible').prop('checked', app ? app.is_visible === 't' : true);
                $('#appModalTitle').text(app ? 'Edit App' : 'Add App');
            }

            $('#btnAdd').on('click', function() {
                fill(null);
                modal.show();
            });

            // DataTables may redraw rows, so listen on the document
            $(document).on('click', '.btn-edit', function() {
                fill(JSON.parse($(this).attr('data-app')));
                modal.show();
            });

            // Changing the status dropdown saves right away (after confirmation)
            $(document).on('change', '.status-select', function() {
                var label = $(this).find('option:selected').text();
                if (confirm('Change status to "' + label + '"?')) {
                    this.form.submit();
                } else {
                    location.reload();
                }
            });

            $(document).on('submit', '.delete-form', function() {
                var name = $(this).find('button').data('name');
                return confirm('Remove "' + name + '" permanently? This cannot be undone.');
            });
        });
    </script>

</body>

</html>