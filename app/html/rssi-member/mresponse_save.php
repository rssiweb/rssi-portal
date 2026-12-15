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

// Save (draft) manager / immediate manager remarks and ratings. IPF = weighted average (see ipf_util.php).
$goalsheetid = $_POST['goalsheetid'] ?? '';
$ok = false;
$error = null;

if (($_POST['form-type'] ?? '') !== 'manager_remarks_update') {
    $error = 'Invalid request.';
} else {
    $sheet = ipf_load_sheet($con, $goalsheetid);
    $error = ipf_access_error($sheet, $associatenumber, $role, 'save');
    if (!$error) {
        [$ratings, $invalid] = ipf_ratings_from_post($sheet, $_POST);
        if ($invalid) {
            $error = 'Ratings must be whole numbers from 0 to 5.';
        } else {
            $ipf = ipf_calculate($sheet, $ratings);
            $ok = ipf_save($con, $goalsheetid, $_POST, $ratings, $ipf) === 1;
            if (!$ok) $error = 'The goal sheet could not be updated.';
        }
    }
}

ipf_render_result(
    $ok,
    $goalsheetid,
    $ok ? 'Goal Sheet has been saved successfully!' : 'Error saving Goal Sheet!',
    $ok ? "Your goal sheet has been saved. The unique goal sheet ID is $goalsheetid."
        : 'Unfortunately, there was an error saving your goal sheet. Please try again later or contact support for assistance.',
    $ok ? null : $error
);
