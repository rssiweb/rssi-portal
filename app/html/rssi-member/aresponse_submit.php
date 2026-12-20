<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");
require_once __DIR__ . "/ipf_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Appraisee submits the self-assessment.
 * Comments are saved continuously in appraisee_response_N by goalsheet_comment_api.php,
 * so this handler only marks the goal sheet as submitted. It never writes appraisee_response_N
 * (doing so would wipe the conversation threads).
 */
$goalsheetid = $_POST['goalsheetid'] ?? '';
$cmdtuples = 0;
$error = null;

if (($_POST['form-type'] ?? '') !== 'appraisee_response_update') {
    $error = 'Invalid request.';
} else {
    $sheet = ipf_load_sheet($con, $goalsheetid);
    if (!$sheet)                                                        $error = 'Goal sheet not found.';
    elseif ($sheet['appraisee_associatenumber'] !== $associatenumber && !($role === 'Admin' && $filterstatus === 'Active')) $error = 'Only the appraisee (or Admin) can submit the self-assessment.';
    elseif ($sheet['appraisee_response_complete'] === 'yes')           $error = 'The self-assessment has already been submitted.';
    elseif ($sheet['ipf_process_closed_on'] !== null)                  $error = 'This goal sheet process is closed.';
    elseif (date('Y-m-d') < date('Y-m-d', strtotime($sheet['effective_end_date'] . ' -30 days'))) {
        $error = 'Submission opens on ' . date('F j, Y', strtotime($sheet['effective_end_date'] . ' -30 days')) . '.';
    } else {
        $result = pg_query_params($con, "UPDATE appraisee_response
                                         SET appraisee_response_complete = 'yes', goalsheet_submitted_by = $1, goalsheet_submitted_on = $2
                                         WHERE goalsheetid = $3 AND COALESCE(appraisee_response_complete, '') <> 'yes' AND ipf_process_closed_on IS NULL",
            [$associatenumber, date('Y-m-d H:i:s'), $goalsheetid]);
        $cmdtuples = $result ? pg_affected_rows($result) : 0;
        if ($cmdtuples !== 1) $error = 'The goal sheet could not be updated.';
    }
}

if ($cmdtuples === 1) {
    $people = ipf_people($con, $sheet);
    $manager1_email = $people['manager1']['email'];
    if ($manager1_email != "") {
        sendEmail("goal_sheet_evaluation_request_manager1", array(
            "goalsheetid"    => $goalsheetid,
            "appraisaltype"  => $sheet['appraisaltype'],
            "appraisalyear"  => $sheet['appraisalyear'],
            "appraisee_name" => $people['appraisee']['name'],
            "appraiseeemail" => $people['appraisee']['email'],
            "appraiseeid"    => $sheet['appraisee_associatenumber'],
            "manager1_name"  => $people['manager1']['name'],
        ), $manager1_email);
    }
    $emailTemplate = ($manager1_email != "") ? "goal_sheet_evaluation_request_cc" : "goal_sheet_evaluation_request_manager1";
    sendEmail($emailTemplate, array(
        "goalsheetid"              => $goalsheetid,
        "appraisaltype"            => $sheet['appraisaltype'],
        "appraisalyear"            => $sheet['appraisalyear'],
        "appraisee_name"           => $people['appraisee']['name'],
        "appraiseeemail"           => $people['appraisee']['email'],
        "appraiseeid"              => $sheet['appraisee_associatenumber'],
        "manager_name"             => $people['manager']['name'],
        "manager1_name"            => $people['manager1']['name'],
        "manager1_email"           => $manager1_email,
        "manager1_associatenumber" => $sheet['manager1_associatenumber'],
    ), $people['manager']['email']);
}

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$back = 'appraisee_response.php?goalsheetid=' . urlencode((string)$goalsheetid);
?>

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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.1.0/css/bootstrap.min.css">
</head>

<?php if ($cmdtuples !== 1) { ?>
    <div class="container">
        <div class="alert alert-danger" role="alert">
            <h4 class="alert-heading">Error submitting Goal Sheet!</h4>
            <hr>
            <p>Unfortunately, there was an error submitting your goal sheet. Please try again later or contact support for assistance.</p>
            <?php if ($error): ?><p><strong>Reason:</strong> <?= $h($error) ?></p><?php endif; ?>
            <a href="<?= $h($back) ?>" class="btn btn-primary">Back to Goal Sheet</a>
        </div>
    </div>
<?php } else { ?>
    <div class="container">
        <div class="alert alert-success" role="alert">
            <h4 class="alert-heading">Goal Sheet has been submitted successfully!</h4>
            <hr>
            <p>Your goal sheet has been submitted. The unique goal sheet ID is <?= $h($goalsheetid) ?>.</p>
            <a href="<?= $h($back) ?>" class="btn btn-primary">Back to Goal Sheet</a>
        </div>
    </div>
    <script>
        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
    </script>
<?php } ?>
