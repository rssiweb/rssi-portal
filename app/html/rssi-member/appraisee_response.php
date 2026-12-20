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

$allowed = $array && ($array['appraisee_associatenumber'] == $associatenumber || ($role == 'Admin' && $filterstatus == 'Active'));
if ($array) {
    $people   = gt_people($con, $array);
    $released = $array['reviewer_response_complete'] === 'yes';
    $readOnly = $array['appraisee_response_complete'] === 'yes' || $array['ipf_process_closed_on'] !== null || $filterstatus != 'Active';
    // Submission opens 30 days before the effective end date (unchanged)
    $currentDate = date('Y-m-d');
    $enableDate  = date('Y-m-d', strtotime($array['effective_end_date'] . ' -30 days'));
    // The appraisee submits; Admin (Active) can also submit on their behalf, as before
    $mayUseSubmit = $array['appraisee_associatenumber'] == $associatenumber || ($role == 'Admin' && $filterstatus == 'Active');
    $canSubmit    = !$readOnly && $mayUseSubmit && $currentDate >= $enableDate;

    // Unlock request button (unchanged logic)
    $enableUnlock = ($array['appraisee_response_complete'] === 'yes' && $array['manager_evaluation_complete'] === null
        && $array['ipf_response'] === null && $array['unlock_request'] === null);
    // Shown in the bottom bar after submission, until the manager completes the evaluation
    $showUnlockBar = $mayUseSubmit && $array['appraisee_response_complete'] === 'yes' && $array['manager_evaluation_complete'] === null
        && $array['ipf_response'] === null && $array['ipf_process_closed_on'] === null;
    // IPF response (accept / reject) by the appraisee once the reviewer has approved
    $isAppraisee  = $array['appraisee_associatenumber'] == $associatenumber;
    $canRespond   = $isAppraisee && $released && $array['ipf_response'] === null && $array['ipf_process_closed_on'] === null;
    // Before seeing the IPF, the appraisee shares feedback on how the appraisal discussion went
    $feedbackPending = $isAppraisee && ipf_feedback_pending($con, $array, $associatenumber);
    $showResults     = $released && !$feedbackPending;
    $respondBy    = !empty($array['goalsheet_reviewed_on']) ? date('j M Y, g:i A', strtotime($array['goalsheet_reviewed_on'] . ' +3 days')) : '';
    $submittedOn = !empty($array['goalsheet_submitted_on']) ? date('j M Y, g:i A', strtotime($array['goalsheet_submitted_on'])) : '';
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
                                    <?php
                                    include 'feedforward_widget.php';
                                    $viewer = gt_viewer_role($array, $associatenumber, $role);
                                    $notice = '';
                                    if ($array['appraisee_response_complete'] === 'yes' && !$showResults && !$feedbackPending) {
                                        $notice = 'You have submitted your self-assessment. Comments posted by your managers after your submission will be visible once the IPF is released.';
                                    }
                                    if ($feedbackPending) include __DIR__ . '/appraisal_feedback_form.php';
                                    gt_render_workspace($con, $array, $viewer, $associatenumber, [
                                        'rating'      => $showResults ? 'show' : 'hidden',
                                        'ipf'         => $showResults ? (string)$array['ipf'] : '',
                                        'status'      => gt_status($array),
                                        'people'      => $people,
                                        'notice'      => $notice,
                                        'feedforward' => feedforwardButton($array['goalsheetid']),
                                    ]);
                                    ?>

                                    <?php if (!$readOnly && $mayUseSubmit): ?>
                                        <form method="post" name="a_response" id="a_response" class="gt-submitbar">
                                            <input type="hidden" name="form-type" value="appraisee_response_update">
                                            <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">
                                            <input type="hidden" name="manager_associatenumber" value="<?= $h($array['manager_associatenumber']) ?>">
                                            <input type="hidden" name="manager1_associatenumber" value="<?= $h($array['manager1_associatenumber']) ?>">
                                            <input type="hidden" name="appraisee_associatenumber" value="<?= $h($array['appraisee_associatenumber']) ?>">
                                            <div>
                                                Want to submit your evaluation? Please note once submitted, you cannot go back to continuous feedback.
                                                <div class="small text-muted mt-1">Your comments are saved as you post them. Submitting sends the goal sheet to your <?= !empty($array['manager1_associatenumber']) ? 'immediate manager' : 'manager' ?> for evaluation.</div>
                                                <?php if (!$canSubmit): ?>
                                                    <div class="small text-danger mt-1">Goal sheet submission opens on <?= $h(date('F j, Y', strtotime($enableDate))) ?>.
                                                        <a href="#" data-bs-toggle="modal" data-bs-target="#popup">Know more</a></div>
                                                <?php endif; ?>
                                            </div>
                                            <button type="submit" id="submit2" class="btn btn-submit" <?= $canSubmit ? '' : 'disabled' ?>>SUBMIT EVALUATION</button>
                                        </form>

                                        <div class="modal fade" id="popup" tabindex="-1" aria-labelledby="popupLabel" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="popupLabel">Goal Sheet Submission Opens Soon!</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <p>You can submit your goal sheets starting <b><?= $h(date("F j, Y", strtotime($enableDate))) ?></b>.</p>
                                                        <p>Keep the conversation going on each goal through the year: post updates, evidence and questions as comments. Don't let your hard work go unnoticed!</p>
                                                    </div>
                                                    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($showUnlockBar): ?>
                                        <!-- After submission: unlock request lives where the submit button was -->
                                        <form name="unlock_request" action="#" method="POST" class="gt-submitbar">
                                            <input type="hidden" name="form-type" value="unlock_request">
                                            <input type="hidden" name="goalsheetid" value="<?= $h($array['goalsheetid']) ?>">
                                            <div style="flex: 1 1 320px;">
                                                <i class="bi bi-check2-circle text-success"></i> Self-assessment submitted<?= $submittedOn ? ' on ' . $h($submittedOn) : '' ?>.
                                                <?php if ($enableUnlock): ?>
                                                    <div class="small text-muted mt-1">Need to change something? Ask your manager to unlock the goal sheet so you can edit and resubmit. You can do this once, before the manager evaluation is completed.</div>
                                                <?php elseif ($array['unlock_request'] === 'yes' && $array['manager_unlocked'] === null): ?>
                                                    <div class="small text-muted mt-1">Unlock request sent. Your manager will be able to unlock the goal sheet for you.</div>
                                                <?php elseif ($array['manager_unlocked'] === 'yes'): ?>
                                                    <div class="small text-muted mt-1">This goal sheet was already unlocked once, so it cannot be unlocked again.</div>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($enableUnlock): ?>
                                                <button type="submit" id="submit3" class="btn btn-outline-warning text-dark"><i class="bi bi-unlock"></i> Request unlock</button>
                                            <?php elseif ($array['unlock_request'] === 'yes' && $array['manager_unlocked'] === null): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split"></i> Unlock requested</span>
                                            <?php endif; ?>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($canRespond && $feedbackPending): ?>
                                        <div class="gt-submitbar">
                                            <div style="flex: 1 1 320px;">
                                                <i class="bi bi-patch-check text-success"></i> Your IPF has been released.
                                                <div class="small text-muted mt-1">Share your feedback on the appraisal discussion at the top of this page to see your IPF, ratings and comments.</div>
                                            </div>
                                            <a href="#discussionFeedback" class="btn btn-primary"><i class="bi bi-chat-heart"></i> Share feedback</a>
                                        </div>
                                    <?php elseif ($canRespond): ?>
                                        <!-- IPF released: accept or reject -->
                                        <div class="gt-submitbar" id="ipfRespondBar">
                                            <div style="flex: 1 1 320px;">
                                                <i class="bi bi-patch-check text-success"></i> Your IPF has been released: <strong><?= $h($array['ipf']) ?></strong>
                                                <div class="small text-muted mt-1">Go through your ratings and the comments above, then accept or reject the IPF.<?= $respondBy ? ' Please respond by <strong>' . $h($respondBy) . '</strong>, after which the goal sheet may be closed automatically.' : '' ?></div>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <button type="button" class="btn btn-outline-danger" data-ipf-decision="rejected"><i class="bi bi-x-lg"></i> Reject</button>
                                                <button type="button" class="btn btn-success" data-ipf-decision="accepted"><i class="bi bi-check2-circle"></i> Accept</button>
                                            </div>
                                        </div>

                                        <div class="modal fade" id="ipfConfirm" tabindex="-1" aria-labelledby="ipfConfirmTitle" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="ipfConfirmTitle"></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <p data-ipf-text="accepted">You are accepting the IPF of <strong><?= $h($array['ipf']) ?></strong> for goal sheet <strong><?= $h($array['goalsheetid']) ?></strong>. This cannot be changed later.</p>
                                                        <p data-ipf-text="rejected">If you are not satisfied with the outcome of your appraisal discussion and the IPF of <strong><?= $h($array['ipf']) ?></strong> issued against goal sheet <strong><?= $h($array['goalsheetid']) ?></strong>, you can reject it. Another round of discussion will then be scheduled with the concerned team to address your concerns. This cannot be changed later.</p>
                                                        <div class="text-danger small d-none" id="ipfError"></div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                                        <button type="button" class="btn" id="ipfConfirmBtn"></button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php elseif ($isAppraisee && $array['ipf_response'] !== null): ?>
                                        <div class="gt-submitbar">
                                            <div>
                                                <?php if ($array['ipf_response'] === 'accepted'): ?>
                                                    <i class="bi bi-check2-circle text-success"></i> You accepted your IPF (<strong><?= $h($array['ipf']) ?></strong>)
                                                <?php else: ?>
                                                    <i class="bi bi-x-circle text-danger"></i> You rejected your IPF (<strong><?= $h($array['ipf']) ?></strong>). Another round of discussion will be scheduled with the concerned team.
                                                <?php endif; ?>
                                                <?= !empty($array['ipf_response_on']) ? '<span class="small text-muted"> on ' . $h(date('j M Y, g:i A', strtotime($array['ipf_response_on']))) . '</span>' : '' ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <?php gt_render_status_card($array); ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Submission progress -->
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
    <script>
        document.getElementById('searchForm').addEventListener('submit', () => {
            const b = document.getElementById('searchBtn');
            b.disabled = true; b.textContent = 'Loading...';
        });

        // Unlock request (unchanged)
        const unlockBtn = document.getElementById('submit3');
        if (unlockBtn) unlockBtn.addEventListener('click', function(event) {
            event.preventDefault();
            if (!confirm('Are you sure you want to request the unlock of the Goalsheet?')) {
                alert("Goalsheet unlock request cancelled.");
                return;
            }
            fetch('payment-api.php', { method: 'POST', body: new FormData(document.forms['unlock_request']) })
                .then(r => r.text())
                .then(result => {
                    if (result == 'success') { alert("The unlock request has been successfully submitted."); location.reload(); }
                    else alert("Failed to send unlock request. Please try again later or contact support.");
                });
        });

        // IPF accept / reject (ipf_respond.php)
        (function() {
            const bar = document.getElementById('ipfRespondBar'), modalEl = document.getElementById('ipfConfirm');
            if (!bar || !modalEl) return;
            document.body.appendChild(modalEl);
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            const btn = document.getElementById('ipfConfirmBtn'), err = document.getElementById('ipfError');
            let decision = null;
            bar.querySelectorAll('[data-ipf-decision]').forEach(b => b.addEventListener('click', () => {
                decision = b.dataset.ipfDecision;
                const accept = decision === 'accepted';
                document.getElementById('ipfConfirmTitle').textContent = accept ? 'Accept IPF?' : 'Reject IPF?';
                modalEl.querySelectorAll('[data-ipf-text]').forEach(p => p.classList.toggle('d-none', p.dataset.ipfText !== decision));
                btn.className = 'btn ' + (accept ? 'btn-success' : 'btn-danger');
                btn.innerHTML = accept ? '<i class="bi bi-check2-circle"></i> Yes, accept' : '<i class="bi bi-x-lg"></i> Yes, reject';
                btn.disabled = false; err.classList.add('d-none');
                modal.show();
            }));
            btn.addEventListener('click', async () => {
                if (!decision || btn.disabled) return;
                const label = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (decision === 'accepted' ? 'Accepting...' : 'Rejecting...');
                try {
                    const fd = new FormData();
                    fd.append('goalsheetid', <?= json_encode($array['goalsheetid'] ?? '') ?>);
                    fd.append('decision', decision);
                    const res = await fetch('ipf_respond.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } });
                    const data = await res.json().catch(() => ({ success: false, message: 'Unexpected server response.' }));
                    if (!data.success) throw new Error(data.message || 'Could not save your response.');
                    alert(data.message);
                    location.reload();
                } catch (e) {
                    err.textContent = e.message; err.classList.remove('d-none');
                    btn.disabled = false; btn.innerHTML = label;
                }
            });
        })();

        // Final submit (same handler as before)
        const form = document.getElementById('a_response');
        if (form) form.addEventListener('submit', function(e) {
            e.preventDefault();
            const typing = [...document.querySelectorAll('.gt-composer textarea')].some(t => t.value.trim() !== '');
            const msg = (typing ? 'You have a comment that is typed but not posted. It will NOT be saved.\n\n' : '') +
                "Are you sure you want to submit the Goalsheet?\n\nPlease note:\n- Once submitted, you will not be able to add or change comments.\n- Comments from your managers after this point will be visible when the IPF is released.\n\nClick 'OK' to submit or 'Cancel' to go back.";
            if (!confirm(msg)) return;
            const btn = document.getElementById('submit2');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Submitting...';
            new bootstrap.Modal(document.getElementById('submissionModal'), { backdrop: 'static', keyboard: false }).show();
            form.action = 'aresponse_submit.php';
            form.submit();
        });
    </script>
</body>

</html>
