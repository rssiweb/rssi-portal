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
require_once __DIR__ . "/ipf_util.php";        // weighted IPF
require_once __DIR__ . "/goalsheet_thread.php"; // continuous-feedback comments

$goalsheetid = trim($_GET['goalsheetid'] ?? '');
$array = $goalsheetid !== '' ? ipf_load_sheet($con, $goalsheetid) : null;
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if ($array) {
    $isManager1 = !empty($array['manager1_associatenumber']) && $array['manager1_associatenumber'] == $associatenumber;
    $isManager  = $array['manager_associatenumber'] == $associatenumber;
    $isAdmin    = $role == 'Admin';
    // Managers can open the goal sheet (and comment) from creation
    $allowed    = $isManager1 || $isManager || $isAdmin;

    $selfDone   = $array['appraisee_response_complete'] == 'yes';
    $m1Pending  = !empty($array['manager1_associatenumber']) && $array['manager1_evaluation_complete'] != 'yes';
    // Same lock rule as before
    $locked = $array['manager_evaluation_complete'] == 'yes'
        || ($isManager1 && $array['manager1_evaluation_complete'] == 'yes')
        || $array['ipf_process_closed_on'] != null;
    // Ratings open once the self-assessment is submitted; the manager waits for the immediate manager
    $ratingOpen = $selfDone && !$locked && ($isManager1 || $isAdmin || !$m1Pending);

    $notice = '';
    if (!$selfDone) $notice = 'Self-assessment in progress. You can comment on any goal now; ratings and submission open once the appraisee submits.';
    elseif ($isManager && !$isManager1 && !$isAdmin && $m1Pending && !$locked) $notice = 'The immediate manager has not submitted yet. You can comment now; ratings and submission open after their evaluation.';

    // Unlock button (unchanged)
    $enableUnlock = $array['unlock_request'] !== null && $array['manager_evaluation_complete'] === null && $array['ipf_response'] === null;
    if ($array['manager_unlocked'] !== null) $enableUnlock = false;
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
        .gt-submitbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 1rem; background: #fff; border-top: 1px solid #e3e6ea; border-bottom: 1px solid #e3e6ea; padding: 1.1rem 1.5rem; margin-top: 1.5rem; position: sticky; bottom: 0; z-index: 5; box-shadow: 0 -2px 8px rgba(0,0,0,.04); }
        .gt-submitbar .btn-submit { padding: .5rem 1.25rem; }
        .gt-submitbar .btn-submit { border: 1.5px solid #f45b5b; color: #f45b5b; letter-spacing: .05em; }
        .gt-submitbar .btn-submit:hover { background: #f45b5b; color: #fff; }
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
                                <?php elseif (!$allowed): ?>
                                    <p>Oops! It looks like you're trying to access a goal sheet that doesn't belong to you.</p>
                                <?php else: ?>
                                    <?php if ($enableUnlock):
                                        $apName = gt_names($con, [$array['appraisee_associatenumber']])[$array['appraisee_associatenumber']] ?? $array['appraisee_associatenumber']; ?>
                                        <!-- Only shown while an unlock request is waiting -->
                                        <form name="manager_unlock" action="#" method="POST" class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                            <input type="hidden" name="form-type" value="manager_unlock">
                                            <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">
                                            <div>
                                                <i class="bi bi-unlock"></i> <strong><?= $h($apName) ?></strong> has asked to unlock this goal sheet.
                                                <div class="small mt-1">Unlocking reopens their self-assessment so they can edit and resubmit. This can only be done once.</div>
                                            </div>
                                            <button type="submit" id="submit3" class="btn btn-warning btn-sm">Unlock goal sheet</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php include 'feedforward_widget.php'; ?>
                                    <form method="post" name="m_response" id="m_response">
                                        <input type="hidden" name="form-type" value="manager_remarks_update">
                                        <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">
                                        <input type="hidden" name="appraisee_associatenumber" value="<?= $h($array['appraisee_associatenumber']) ?>">
                                        <input type="hidden" name="manager_associatenumber" value="<?= $h($array['manager_associatenumber']) ?>">
                                        <input type="hidden" name="manager1_associatenumber" value="<?= $h($array['manager1_associatenumber']) ?>">
                                        <?php
                                        gt_render_workspace($con, $array, gt_viewer_role($array, $associatenumber, $role), $associatenumber, [
                                            'rating'         => $selfDone || $locked ? 'edit' : 'hidden',
                                            'ratingDisabled' => !$ratingOpen,
                                            'ipf'            => (string)($array['ipf'] ?? ''),
                                            'status'         => gt_status($array),
                                            'people'         => gt_people($con, $array),
                                            'notice'         => $notice,
                                            'feedforward'    => feedforwardButton($array['goalsheetid']),
                                        ]);
                                        ?>

                                        <?php if ($ratingOpen): ?>
                                            <div class="gt-submitbar">
                                                <div>Want to submit your evaluation? Please note once submitted, you cannot go back to continuous feedback.
                                                    <div class="small text-muted mt-1">Comments are saved as you post them; use <strong>Save ratings</strong> to keep ratings as a draft.</div></div>
                                                <div class="d-flex gap-2">
                                                    <button type="submit" id="submit1" class="btn btn-outline-secondary">Save ratings</button>
                                                    <?php if ($isManager1): ?>
                                                        <button type="submit" id="submit4" class="btn btn-submit">SUBMIT EVALUATION</button>
                                                    <?php endif; ?>
                                                    <?php if (($isManager || $isAdmin) && !$isManager1): ?>
                                                        <button type="submit" id="submit2" class="btn btn-submit">SUBMIT EVALUATION</button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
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

        // Weighted live IPF (same formula as mresponse_save / mresponse_submit)
        const ratingSelects = document.querySelectorAll('.rating-select');
        function calculateRatingAverage() {
            let sumW = 0, sumRW = 0;
            ratingSelects.forEach(s => {
                if (s.disabled) return;
                const r = parseInt(s.value, 10);
                if (isNaN(r)) return;
                const w = parseInt(s.dataset.weight, 10) || 1;
                sumW += w; sumRW += r * w;
            });
            const out = document.getElementById('rating-average');
            if (out) out.textContent = sumW > 0 ? `Live Calculation: ${(sumRW / sumW).toFixed(2)}` : '';
        }
        ratingSelects.forEach(s => s.addEventListener('change', calculateRatingAverage));
        calculateRatingAverage();

        // Unlock (unchanged)
        const unlockBtn = document.getElementById('submit3');
        if (unlockBtn) unlockBtn.addEventListener('click', function(event) {
            event.preventDefault();
            if (!confirm('Are you sure you want to unlock Goalsheet?')) { alert("Goalsheet unlock cancelled."); return; }
            fetch('payment-api.php', { method: 'POST', body: new FormData(document.forms['manager_unlock']) })
                .then(r => r.text())
                .then(result => {
                    if (result == 'success') { alert("The Goalsheet has been successfully unlocked."); location.reload(); }
                    else alert("Error unlocking Goalsheet. Please try again later or contact support.");
                });
        });

        // Save / Submit (same handlers as before)
        const form = document.getElementById('m_response');
        const modal = () => new bootstrap.Modal(document.getElementById('submissionModal'), { backdrop: 'static', keyboard: false });
        const typed = () => [...document.querySelectorAll('.gt-composer textarea')].some(t => t.value.trim() !== '');
        const s1 = document.getElementById('submit1');
        if (s1) s1.addEventListener('click', () => { form.action = 'mresponse_save.php'; });
        [['submit4', 'm1response_submit.php'], ['submit2', 'mresponse_submit.php']].forEach(([id, action]) => {
            const b = document.getElementById(id);
            if (!b) return;
            b.addEventListener('click', e => {
                e.preventDefault();
                const unrated = [...ratingSelects].filter(s => !s.disabled && s.value === '').length;
                if (unrated) return alert(`Please give a rating for every goal and attribute before submitting (${unrated} not rated).`);
                const msg = (typed() ? 'You have a comment that is typed but not posted. It will NOT be saved.\n\n' : '') +
                    'Are you sure you want to submit your evaluation? Once submitted, you cannot add comments or change ratings.';
                if (!confirm(msg)) return;
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Submitting...';
                modal().show();
                setTimeout(() => { form.action = action; form.submit(); }, 500);
            });
        });
    </script>
</body>

</html>
