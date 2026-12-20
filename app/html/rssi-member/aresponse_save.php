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
 * The conversation layout saves comments as they are posted (goalsheet_comment_api.php),
 * so appraisee_response.php no longer calls this file. It is kept for old links/forms:
 * it only writes the appraisee_response_N fields that are actually posted, and never
 * after submission, so it can never blank the comment threads.
 */
$goalsheetid = $_POST['goalsheetid'] ?? '';
$cmdtuples = 0;
$error = null;

if (($_POST['form-type'] ?? '') !== 'appraisee_response_update') {
    $error = 'Invalid request.';
} else {
    $sheet = ipf_load_sheet($con, $goalsheetid);
    $set = [];
    $params = [];
    for ($i = 1; $i <= 20; $i++) {
        if (array_key_exists("appraisee_response_$i", $_POST)) {
            $params[] = $_POST["appraisee_response_$i"];
            $set[] = "appraisee_response_$i = $" . count($params);
        }
    }
    if (!$sheet)                                                        $error = 'Goal sheet not found.';
    elseif ($sheet['appraisee_associatenumber'] !== $associatenumber)  $error = 'Only the appraisee can save the self-assessment.';
    elseif ($sheet['appraisee_response_complete'] === 'yes' || $sheet['ipf_process_closed_on'] !== null) $error = 'The self-assessment has already been submitted.';
    elseif (!$set)                                                     $error = 'Nothing to save. Comments are saved automatically when you post them.';
    else {
        $params[] = $goalsheetid;
        $result = pg_query_params($con, "UPDATE appraisee_response SET " . implode(', ', $set) . " WHERE goalsheetid = $" . count($params), $params);
        $cmdtuples = $result ? pg_affected_rows($result) : 0;
        if ($cmdtuples !== 1) $error = 'The goal sheet could not be updated.';
    }
}

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$back = 'appraisee_response.php?goalsheetid=' . urlencode((string)$goalsheetid);
?>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <?php include 'includes/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.1.0/css/bootstrap.min.css">
</head>

<?php if ($cmdtuples !== 1) { ?>
    <div class="container">
        <div class="alert alert-danger" role="alert">
            <h4 class="alert-heading">Error saving Goal Sheet!</h4>
            <hr>
            <p><?= $h($error ?? 'Unfortunately, there was an error saving your goal sheet. Please try again later or contact support for assistance.') ?></p>
            <a href="<?= $h($back) ?>" class="btn btn-primary">Back to Goal Sheet</a>
        </div>
    </div>
<?php } else { ?>
    <div class="container">
        <div class="alert alert-success" role="alert">
            <h4 class="alert-heading">Goal Sheet has been saved successfully!</h4>
            <hr>
            <p>Your goal sheet has been saved. The unique goal sheet ID is <?= $h($goalsheetid) ?>.</p>
            <a href="<?= $h($back) ?>" class="btn btn-primary">Back to Goal Sheet</a>
        </div>
    </div>
<?php } ?>
