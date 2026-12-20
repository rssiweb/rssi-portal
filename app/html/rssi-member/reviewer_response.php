<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
require_once __DIR__ . "/ipf_util.php";
require_once __DIR__ . "/goalsheet_thread.php";

$goalsheetid = trim($_GET['goalsheetid'] ?? '');
$array = $goalsheetid !== '' ? ipf_load_sheet($con, $goalsheetid) : null;
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if ($array) {
    $isReviewer = $array['reviewer_associatenumber'] == $associatenumber;
    $allowed    = ($array['manager_evaluation_complete'] == "yes" && $isReviewer) || $role == 'Admin';
    $remarksLocked = ($array['reviewer_response_complete'] === "yes" && $array['ipf_response'] !== "rejected") || $array['ipf_process_closed_on'] != null;
}
?>
<!DOCTYPE html>
<html>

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
    <meta name="description" content="">
    <meta name="author" content="">
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=Edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <script src="https://kit.fontawesome.com/58c4cdb942.js" crossorigin="anonymous"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .gt-submitbar { background: #fff; border: 1px solid #e3e6ea; border-radius: 8px; padding: 1rem 1.5rem; margin-top: 1.5rem; }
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

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <div class="container mt-5">
                                <form method="GET" action="" id="searchForm" class="row g-2 align-items-end mb-4">
                                    <div class="col-md-6">
                                        <label for="goalsheetid" class="form-label">Goal sheet ID:</label>
                                        <input type="text" class="form-control" name="goalsheetid" id="goalsheetid" value="<?= $h($goalsheetid) ?>" placeholder="Goal sheet ID">
                                    </div>
                                    <div class="col-auto"><button type="submit" class="btn btn-primary" id="searchBtn">Search</button></div>
                                </form>

                                <?php if (!$array && $goalsheetid === ''): ?>
                                    <p>Please enter the Goal sheet ID.</p>
                                <?php elseif (!$array): ?>
                                    <p>We could not find any records matching the entered Goal sheet ID.</p>
                                <?php elseif (!$allowed && !$isReviewer && $role != 'Admin'): ?>
                                    <p>Oops! It looks like you're trying to access a goal sheet that doesn't belong to you.</p>
                                <?php elseif (!$allowed): ?>
                                    <p>The goal sheet you are trying to access is currently in either the self-assessment or manager evaluation phase. You will be able to access the goal sheet once the manager evaluation phase is completed.</p>
                                <?php else: ?>
                                    <?php
                                    include 'feedforward_widget.php';
                                    gt_render_workspace($con, $array, gt_viewer_role($array, $associatenumber, $role), $associatenumber, [
                                        'rating'      => 'show',
                                        'ipf'         => (string)($array['ipf'] ?? ''),
                                        'status'      => gt_status($array),
                                        'people'      => gt_people($con, $array),
                                        'feedforward' => feedforwardButton($array['goalsheetid']),
                                    ]);
                                    ?>

                                    <form method="post" name="r_response" id="r_response" class="gt-submitbar">
                                        <input type="hidden" name="form-type" value="reviewer_remarks_update">
                                        <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">
                                        <input type="hidden" name="appraisee_associatenumber" value="<?= $h($array['appraisee_associatenumber']) ?>">
                                        <input type="hidden" name="manager_associatenumber" value="<?= $h($array['manager_associatenumber']) ?>">
                                        <input type="hidden" name="reviewer_associatenumber" value="<?= $h($array['reviewer_associatenumber']) ?>">
                                        <fieldset <?= $remarksLocked ? 'disabled' : '' ?>>
                                            <div class="mb-3">
                                                <label for="reviewer_remarks" class="form-label">Reviewer Remarks:</label>
                                                <textarea class="form-control" id="reviewer_remarks" name="reviewer_remarks" rows="4" placeholder="Enter your overall remarks here"><?= $h($array['reviewer_remarks'] ?? '') ?></textarea>
                                                <div class="form-text">Overall feedback on the goal sheet. Use the comment box on each goal for goal-specific feedback.</div>
                                            </div>
                                            <button type="submit" id="submit1" class="btn btn-warning">Unlock</button>
                                            <button type="submit" id="submit2" class="btn btn-success">Approved</button>
                                        </fieldset>
                                    </form>

                                    <?php gt_render_status_card($array); ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <div class="modal fade" id="submissionModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-body text-center">
                    <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>
                    <p class="mt-3">Submission in progress. Please do not close or reload this page.</p>
                </div>
            </div>
        </div>
    </div>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/text-refiner.js?v=1.2.0"></script>
    <script>
        document.getElementById('searchForm').addEventListener('submit', () => {
            const b = document.getElementById('searchBtn');
            b.disabled = true; b.textContent = 'Loading...';
        });

        // Unlock / Approved (same handlers as before)
        const form = document.getElementById('r_response');
        const s1 = document.getElementById('submit1'), s2 = document.getElementById('submit2');
        if (s1) s1.addEventListener('click', () => { form.action = 'rresponse_save.php'; });
        if (s2) s2.addEventListener('click', e => {
            e.preventDefault();
            if (!confirm("Are you sure you want to approve this goal sheet? The IPF will be released and the comment threads will be closed.")) return;
            s2.disabled = true;
            s2.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Approving...';
            new bootstrap.Modal(document.getElementById('submissionModal'), { backdrop: 'static', keyboard: false }).show();
            setTimeout(() => { form.action = 'rresponse_submit.php'; form.submit(); }, 500);
        });
    </script>
</body>

</html>
