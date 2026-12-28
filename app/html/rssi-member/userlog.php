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
require_once __DIR__ . "/../../util/userlog_cleanup.php";

// Clean up now (Admin): logins older than 6 months go, each person's latest login stays
$ulFlash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'cleanup' && ($role ?? '') === 'Admin') {
    $n = ul_cleanup($con);
    $_SESSION['ul_flash'] = number_format($n) . ' old login' . ($n === 1 ? '' : 's') . ' deleted.';
    header('Location: userlog.php');
    exit;
}
if (!empty($_SESSION['ul_flash'])) { $ulFlash = $_SESSION['ul_flash']; unset($_SESSION['ul_flash']); }
$ul = ul_stats($con);

$result = pg_query($con, "SELECT * FROM userlog_member ORDER BY logintime DESC LIMIT 100");
if (!$result) {
    echo "An error occurred.\n";
    exit;
}

$resultArr = pg_fetch_all($result);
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

                <!-- Reports -->
                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <?php if ($ulFlash): ?><div class="alert alert-success py-2 mt-3 mb-0"><?php echo htmlspecialchars($ulFlash); ?></div><?php endif; ?>
                            <div class="d-flex flex-wrap align-items-center gap-3 mt-3 p-3 rounded" style="background:#f6f8fb">
                                <div><div class="small text-muted">Logins kept</div><b><?php echo number_format($ul['total']); ?></b></div>
                                <div><div class="small text-muted">Oldest</div><b><?php echo $ul['oldest'] ? date('d M Y', strtotime($ul['oldest'])) : '–'; ?></b></div>
                                <div class="small text-muted" style="max-width:420px">Logins older than 6 months are deleted automatically once a day. Each person's latest login is always kept, so "last login" stays right.</div>
                                <?php if (($role ?? '') === 'Admin' && $ul['old'] > 0): ?>
                                    <form method="post" class="ms-auto" onsubmit="return confirm('Delete <?php echo number_format($ul['old']); ?> logins older than <?php echo date('d M Y', strtotime($ul['cutoff'])); ?>?\n\nEach person\'s latest login is kept.');">
                                        <input type="hidden" name="act" value="cleanup">
                                        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Clean up now (<?php echo number_format($ul['old']); ?>)</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="col mt-2" style="display: inline-block; width:99%; text-align:right">
                                Showing the latest&nbsp;<?php echo sizeof($resultArr ?: []) ?>
                            </div>
                            <?php echo '
                    <div class="container">
                    <div class="table-responsive">
                    <table class="table" id="table-id">
                        <thead>
                            <tr>
                                <th scope="col">SL.No</th>
                                <th scope="col">User name</th>
                                <th scope="col">IP Address</th>
                                <th scope="col">Login time</th>
                            </tr>
                        </thead>
                        <tbody>';
                            foreach ($resultArr as $array) {
                                echo '
                            <tr>
                                <td style="line-height: 1.7;">' . $array['id'] . '</td>
                                <td style="line-height: 1.7;">' . $array['username'] . '</td>
                                <td style="line-height: 1.7;">' . $array['ipaddress'] . '</td>
                                <td style="line-height: 1.7;">' . @date("d/m/Y g:i a", strtotime($array['logintime'])) . '</td>
                            </tr>';
                            }
                            echo '</tbody>
                        </table>
                        </div>';
                            ?>
                        </div>
                    </div>
                </div><!-- End Reports -->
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
            // Check if resultArr is empty
            <?php if (!empty($resultArr)) : ?>
                // Initialize DataTables only if resultArr is not empty
                $('#table-id').DataTable({
                    // paging: false,
                    "order": [] // Disable initial sorting
                    // other options...
                });
            <?php endif; ?>
        });
    </script>

</body>

</html>