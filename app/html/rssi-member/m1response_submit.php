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

// Immediate manager submits their evaluation. IPF = weighted average (see ipf_util.php).
$goalsheetid = $_POST['goalsheetid'] ?? '';
$ok = false;
$error = null;

if (($_POST['form-type'] ?? '') !== 'manager_remarks_update') {
    $error = 'Invalid request.';
} else {
    $sheet = ipf_load_sheet($con, $goalsheetid);
    $error = ipf_access_error($sheet, $associatenumber, $role, 'submit_manager1');
    if (!$error) {
        [$ratings, $invalid, $unrated] = ipf_ratings_from_post($sheet, $_POST);
        if ($invalid) {
            $error = 'Ratings must be whole numbers from 0 to 5.';
        } elseif ($unrated) {
            $error = 'Please give a rating for every goal and attribute before submitting (' . count($unrated) . ' not rated). Use Save to keep a draft.';
        } else {
            $ipf = ipf_calculate($sheet, $ratings);
            $ok = ipf_save($con, $goalsheetid, $_POST, $ratings, $ipf, [
                'manager1_evaluation_complete' => 'yes',
                'goalsheet_evaluated1_by'      => $associatenumber,
                'goalsheet_evaluated1_on'      => date('Y-m-d H:i:s'),
            ]) === 1;
            if (!$ok) $error = 'The goal sheet could not be updated.';
        }
    }
}

if ($ok) {
    $people = ipf_people($con, $sheet);
    if ($people['manager']['email'] != '') {
        sendEmail("goal_sheet_immediate_manager_evaluation_complete", array(
            "goalsheetid"              => $goalsheetid,
            "appraisaltype"            => $sheet['appraisaltype'],
            "appraisalyear"            => $sheet['appraisalyear'],
            "appraisee_name"           => $people['appraisee']['name'],
            "appraiseeemail"           => $people['appraisee']['email'],
            "appraiseeid"              => $sheet['appraisee_associatenumber'],
            "manager_name"             => $people['manager']['name'],
            "manager1_name"            => $people['manager1']['name'],
            "manager1_email"           => $people['manager1']['email'],
            "manager1_associatenumber" => $sheet['manager1_associatenumber'],
        ), $people['manager']['email']);
    }
}

ipf_render_result(
    $ok,
    $goalsheetid,
    $ok ? 'Goal Sheet has been submitted successfully!' : 'Error submitting Goal Sheet!',
    $ok ? "Your goal sheet has been submitted. The unique goal sheet ID is $goalsheetid."
        : 'Unfortunately, there was an error submitting your goal sheet. Please try again later or contact support for assistance.',
    $ok ? null : $error
);
