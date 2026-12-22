<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
require_once __DIR__ . "/ipf_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

//For appraisee

@$type = $_GET['get_id'];
@$year = $_GET['get_year'];
if (@$_GET['form-type'] == "appraisee") {
    $result = pg_query($con, "select appraisee.fullname aname, appraisee.email aemail, manager1.fullname m1name, manager1.email m1email, manager.fullname mname, manager.email memail, reviewer.fullname rname, reviewer.email remail,*  from appraisee_response
    LEFT JOIN (SELECT associatenumber,fullname,email,filterstatus FROM rssimyaccount_members) appraisee ON appraisee.associatenumber = appraisee_response.appraisee_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager ON manager.associatenumber = appraisee_response.manager_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager1 ON manager1.associatenumber = appraisee_response.manager1_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) reviewer ON reviewer.associatenumber = appraisee_response.reviewer_associatenumber
    WHERE appraisee_associatenumber='$associatenumber' AND appraisaltype='$type' AND appraisalyear='$year' order by goalsheet_created_on DESC");
} else {
    $result = pg_query($con, "select * from appraisee_response WHERE goalsheetid is null");
}
$resultArr = pg_fetch_all($result);
if (!$result) {
    echo "An error occurred.\n";
    exit;
}
// PDF copy requests (goalsheet_copy_request.php -> goalsheet_copy_approval.php)
require_once __DIR__ . '/goalsheet_copy_util.php';
$copyState = gc_latest($con, array_column($resultArr ?: [], 'goalsheetid'));

//For manager

@$yearm = $_GET['get_yearm'];
if (@$_GET['form-type'] == "manager") {
    $resultm = pg_query($con, "select appraisee.fullname aname, appraisee.email aemail, manager1.fullname m1name, manager1.email m1email, manager.fullname mname, manager.email memail, reviewer.fullname rname, reviewer.email remail,*  from appraisee_response
    LEFT JOIN (SELECT associatenumber,fullname,email,filterstatus FROM rssimyaccount_members) appraisee ON appraisee.associatenumber = appraisee_response.appraisee_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager ON manager.associatenumber = appraisee_response.manager_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager1 ON manager1.associatenumber = appraisee_response.manager1_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) reviewer ON reviewer.associatenumber = appraisee_response.reviewer_associatenumber
    WHERE (manager_associatenumber='$associatenumber' OR manager1_associatenumber='$associatenumber') AND appraisalyear='$yearm' ORDER BY ipf_process_closed_on DESC, (ipf IS NULL) DESC, goalsheet_created_on DESC");
} else {
    $resultm = pg_query($con, "select * from appraisee_response WHERE goalsheetid is null");
}
$resultArrm = pg_fetch_all($resultm);
if (!$resultm) {
    echo "An error occurred.\n";
    exit;
}

//For reviewer

@$yearr = $_GET['get_yearr'];
if (@$_GET['form-type'] == "reviewer") {
    $resultr = pg_query($con, "select appraisee.fullname aname, appraisee.email aemail, manager1.fullname m1name, manager1.email m1email, manager.fullname mname, manager.email memail, reviewer.fullname rname, reviewer.email remail,*  from appraisee_response
    LEFT JOIN (SELECT associatenumber,fullname,email,filterstatus FROM rssimyaccount_members) appraisee ON appraisee.associatenumber = appraisee_response.appraisee_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager ON manager.associatenumber = appraisee_response.manager_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) manager1 ON manager1.associatenumber = appraisee_response.manager1_associatenumber
    LEFT JOIN (SELECT associatenumber,fullname,email FROM rssimyaccount_members) reviewer ON reviewer.associatenumber = appraisee_response.reviewer_associatenumber
    WHERE reviewer_associatenumber='$associatenumber' AND appraisalyear='$yearr' ORDER BY ipf_process_closed_on DESC, (ipf IS NULL) DESC, goalsheet_created_on DESC");
} else {
    $resultr = pg_query($con, "select * from appraisee_response WHERE goalsheetid is null");
}
$resultArrr = pg_fetch_all($resultr);
if (!$resultr) {
    echo "An error occurred.\n";
    exit;
} ?>

<?php
function getAssessmentStatus($array)
{

    if ($array['ipf_process_closed_on'] != null && ($array['appraisee_response_complete'] == "" || $array['manager_evaluation_complete'] == "" || $array['reviewer_response_complete'] == "")) {
        return '<span>Incomplete</span>';
    } else {

        if ($array['appraisee_response_complete'] == "" && $array['manager_evaluation_complete'] == "" && $array['reviewer_response_complete'] == "") {
            return '<span class="badge bg-danger text-start">Self-assessment</span>';
        } else if ($array['appraisee_response_complete'] == "yes" && $array['manager_evaluation_complete'] == "" && $array['reviewer_response_complete'] == "") {
            return '<span class="badge bg-warning text-start">Manager assessment in progress</span>';
        } else if ($array['appraisee_response_complete'] == "yes" && $array['manager_evaluation_complete'] == "yes" && $array['reviewer_response_complete'] == "") {
            return '<span class="badge bg-primary text-start">Reviewer assessment in progress</span>';
        } else if ($array['appraisee_response_complete'] == "yes" && $array['manager_evaluation_complete'] == "yes" && $array['reviewer_response_complete'] == "yes" && $array['ipf_response'] == null) {
            return '<span class="badge bg-success text-start">IPF released</span>';
        } else if ($array['ipf_response'] == 'accepted') {
            return '<span class="badge bg-success text-start">IPF Accepted</span><br><br>' . date('d/m/y h:i:s a', strtotime($array['ipf_response_on']));
        } else if ($array['ipf_response'] == 'rejected') {
            return '<span class="badge bg-danger text-start">IPF Rejected</span><br><br>' . date('d/m/y h:i:s a', strtotime($array['ipf_response_on']));
        }
    }
}
?>


<?php
function displayTDs($array)
{
    $td1 = '<td>' . $array['aname'] . ' (' . $array['appraisee_associatenumber'] . ')</td>';
    $td2 = '<td>' . $array['m1name'] . ($array['manager1_associatenumber'] != null ? ' (' . $array['manager1_associatenumber'] . ')' : '') . '<br>' . $array['m1email'] . '</td>';
    $td3 = '<td>' . $array['mname'] . ' (' . $array['manager_associatenumber'] . ')<br>' . $array['memail'] . '</td>';
    $td4 = '<td>' . $array['rname'] . ' (' . $array['reviewer_associatenumber'] . ')<br>' . $array['remail'] . '</td>';
    $td5 = '<td>' . (isset($array['effective_start_date']) ? date("d/m/Y", strtotime($array['effective_start_date'])) : null) . '</td>';
    $td6 = '<td>' . (isset($array['effective_end_date']) ? date("d/m/Y", strtotime($array['effective_end_date'])) : null) . '</td>';
    $td7 = '<td>' . $array['appraisaltype'] . '<br>' . $array['appraisalyear'] . '</td>';
    // $td8 = '<td>' . (isset($array['ipf_process_closed_on']) ? date("d/m/Y", strtotime($array['ipf_process_closed_on'])) : null) . '</td>';

    return $td1 . $td2 . $td3 . $td4 . $td7 . $td5 . $td6;
}
?>


<!DOCTYPE html>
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
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    <?php include 'includes/meta.php' ?>

    <meta content="" name="description">
    <meta content="" name="keywords">

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">


    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.0/jquery.min.js"></script>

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
        /*
 CSS for the main interaction
*/
        .tabset>input[type="radio"] {
            position: absolute;
            left: -200vw;
        }

        .tabset .tab-panel {
            display: none;
        }

        .tabset>input:first-child:checked~.tab-panels>.tab-panel:first-child,
        .tabset>input:nth-child(3):checked~.tab-panels>.tab-panel:nth-child(2),
        .tabset>input:nth-child(5):checked~.tab-panels>.tab-panel:nth-child(3),
        .tabset>input:nth-child(7):checked~.tab-panels>.tab-panel:nth-child(4),
        .tabset>input:nth-child(9):checked~.tab-panels>.tab-panel:nth-child(5),
        .tabset>input:nth-child(11):checked~.tab-panels>.tab-panel:nth-child(6) {
            display: block;
        }

        .tabset>label {
            position: relative;
            display: inline-block;
            padding: 15px 15px 25px;
            border: 1px solid transparent;
            border-bottom: 0;
            cursor: pointer;
            font-weight: 600;
        }

        .tabset>label::after {
            content: "";
            position: absolute;
            left: 15px;
            bottom: 10px;
            width: 22px;
            height: 4px;
            background: #8d8d8d;
        }

        .tabset>label:hover,
        .tabset>input:focus+label {
            color: #06c;
        }

        .tabset>label:hover::after,
        .tabset>input:focus+label::after,
        .tabset>input:checked+label::after {
            background: #06c;
        }

        .tabset>input:checked+label {
            border-color: #ccc;
            border-bottom: 1px solid #fff;
            margin-bottom: -1px;
        }

        .tab-panel {
            padding: 30px 0;
            border-top: 1px solid #ccc;
        }


        /* #conf {
            position: fixed;
            bottom: 0;
            width: 81%;
            background-color: #f9f9f9;
        } */

        #close {
            float: right;
            padding: 2px 5px;
            background: #ccc;
        }

        #close:hover {
            float: right;
            padding: 2px 5px;
            background: #ccc;
            color: #fff;
        }
    </style>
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
                            <br>

                            <div class="row">
                                <?php
                                if ($role == 'Admin') { ?>
                                    <div class="col" style="display: inline-block; width:100%; text-align:right">
                                        <span class="noticea"><a href="create_goalsheet.php" title="Set Goals Now">Goal Setting Form</a> | <a href="ipf-management.php" title="Appraisal Workflow">Appraisal Workflow</a></span>
                                    </div>
                                <?php } ?>


                                <div class="tabset">
                                    <!-- Tab 1 -->
                                    <input type="radio" name="tabset" id="tab1" aria-controls="marzen" <?php echo (@$_GET['form-type'] == "") ? "checked" : "checked"; ?>>
                                    <label for="tab1">Appraisee</label>
                                    <!-- Tab 2 -->
                                    <input type="radio" name="tabset" id="tab2" aria-controls="rauchbier" <?php if (@$_GET['form-type'] == "manager") {
                                                                                                                echo "checked";
                                                                                                            } ?>>
                                    <label for="tab2">Manager</label>
                                    <!-- Tab 3 -->
                                    <input type="radio" name="tabset" id="tab3" aria-controls="dunkles" <?php if (@$_GET['form-type'] == "reviewer") {
                                                                                                            echo "checked";
                                                                                                        } ?>>
                                    <label for="tab3">Reviewer</label>

                                    <div class="tab-panels">
                                        <section id="marzen" class="tab-panel">
                                            <form action="" method="GET">
                                                <div class="form-group" style="display: inline-block;">
                                                    <input type="hidden" name="form-type" value="appraisee">
                                                    <div class="col2" style="display: inline-block;">
                                                        <select name="get_id" class="form-select" style="width:max-content; display:inline-block" placeholder="Appraisal type" required>
                                                            <?php if ($type == null) { ?>
                                                                <option hidden selected>Select Appraisal type</option>
                                                            <?php
                                                            } else { ?>
                                                                <option hidden selected><?php echo $type ?></option>
                                                            <?php }
                                                            ?>
                                                            <!--<option>Quarterly 2/2021</option>-->
                                                            <option>Quarterly</option>
                                                            <option>Annual</option>
                                                            <option>Project End</option>
                                                        </select>

                                                        <select name="get_year" id="get_year" class="form-select" style="width:max-content; display:inline-block" placeholder="Year" required>
                                                            <?php if ($year == null) { ?>
                                                                <option hidden selected>Select Year</option>
                                                            <?php
                                                            } else { ?>
                                                                <option hidden selected><?php echo $year ?></option>
                                                            <?php }
                                                            ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col2 left" style="display: inline-block;">
                                                    <button type="submit" name="search_by_id" class="btn btn-primary btn-sm" style="outline: none;">
                                                        <i class="bi bi-search"></i>&nbsp;Search</button>
                                                </div>
                                            </form>
                                            <script>
                                                <?php if (date('m') == 1 || date('m') == 2 || date('m') == 3) { ?>
                                                    var currentYear = new Date().getFullYear() - 1;
                                                <?php } else { ?>
                                                    var currentYear = new Date().getFullYear();
                                                <?php } ?>

                                                for (var i = 0; i < 5; i++) {
                                                    var next = currentYear + 1;
                                                    var year = currentYear + '-' + next;
                                                    //next.toString().slice(-2) 
                                                    $('#get_year').append(new Option(year, year));
                                                    currentYear--;
                                                }
                                            </script>
                                            <?php if (sizeof($resultArr) > 0) { ?>
                                                <div class="table-responsive">
                                                    <table class="table">
                                                        <thead>
                                                            <tr>
                                                                <th scope="col">Goal sheet ID</th>
                                                                <th scope="col">Appraisee</th>
                                                                <th scope="col">Manager1</th>
                                                                <th scope="col">Manager</th>
                                                                <th scope="col">Reviewer</th>
                                                                <th scope="col">Appraisal Type</th>
                                                                <th scope="col">Effective Start Date</th>
                                                                <th scope="col">Effective End Date</th>
                                                                <th scope="col">Status</th>
                                                                <th scope="col">IPF</th>
                                                                <th scope="col">Closed on</th>
                                                                <th scope="col">Goal Sheet</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php
                                                            foreach ($resultArr as $array) {
                                                            ?>
                                                                <tr>

                                                                    <td><?php echo $array['goalsheetid'] ?></td>
                                                                    <?php echo displayTDs($array); ?>
                                                                    <td>
                                                                        <?php echo getAssessmentStatus($array); ?>
                                                                    </td>
                                                                    <td>
                                                                        <?php if (ipf_feedback_pending($con, $array, $associatenumber)): ?>
                                                                            <a href="appraisee_response.php?goalsheetid=<?php echo urlencode($array['goalsheetid']) ?>#discussionFeedback" class="small" title="Share feedback on your appraisal discussion to see your IPF">Share feedback to view</a>
                                                                        <?php else: ?>
                                                                            <?php echo ($array['reviewer_response_complete'] == "yes") ? $array['ipf'] : "" ?>
                                                                        <?php endif; ?>
                                                                    </td>
                                                                    <td>
                                                                        <?php echo (isset($array['ipf_process_closed_on']) ? date("d/m/Y", strtotime($array['ipf_process_closed_on'])) : null) ?>
                                                                    </td>
                                                                    <td>
                                                                        <span class="noticea">
                                                                            <a href="appraisee_response.php?goalsheetid=<?php echo $array['goalsheetid'] ?>" class="edit-link" title="Access Goal Sheet">Access Goal Sheet</a>
                                                                        </span>
                                                                        <?php
                                                                        // PDF copy of the goal sheet: request after the IPF is released, Admin / HR approves, the copy is emailed
                                                                        if ($array['appraisee_associatenumber'] === $associatenumber && $array['reviewer_response_complete'] === 'yes'):
                                                                            $cp = $copyState[$array['goalsheetid']] ?? null;
                                                                            $gid = htmlspecialchars($array['goalsheetid'], ENT_QUOTES, 'UTF-8'); ?>
                                                                            <div class="mt-2 small">
                                                                                <?php if ($cp && $cp['status'] === 'Pending'): ?>
                                                                                    <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split"></i> PDF copy requested</span>
                                                                                    <div class="text-muted">on <?= date('d/m/Y', strtotime($cp['requested_on'])) ?>, awaiting approval</div>
                                                                                <?php else: ?>
                                                                                    <?php if ($cp && $cp['status'] === 'Approved'): ?>
                                                                                        <div class="text-success"><i class="bi bi-envelope-check"></i> Copy emailed on <?= date('d/m/Y', strtotime($cp['decided_on'])) ?></div>
                                                                                    <?php elseif ($cp && $cp['status'] === 'Rejected'): ?>
                                                                                        <div class="text-danger" title="<?= htmlspecialchars((string)$cp['remarks'], ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-x-circle"></i> Last request not approved</div>
                                                                                    <?php endif; ?>
                                                                                    <?php if (!ipf_feedback_pending($con, $array, $associatenumber) && $filterstatus === 'Active'): ?>
                                                                                        <a href="#" role="button" class="gc-request" data-id="<?= $gid ?>"><i class="bi bi-file-earmark-pdf"></i> <?= $cp ? 'Request another copy' : 'Request PDF copy' ?></a>
                                                                                    <?php endif; ?>
                                                                                <?php endif; ?>
                                                                            </div>
                                                                        <?php endif; ?>
                                                                    </td>
                                                                </tr>
                                                            <?php } ?>
                                                        </tbody>
                                                    </table>
                                                </div>

                                            <?php
                                            } else if ($type == null && $year == null) {
                                            ?>
                                                <p>Please enter the appraisal type and year.</p>
                                            <?php
                                            } else {
                                            ?>
                                                <p>No results found for the filter value entered. Please adjust your search criteria and try again.</p>
                                            <?php } ?>
                                        </section>
                                        <section id="rauchbier" class="tab-panel">
                                            <form action="" method="GET">
                                                <div class="form-group" style="display: inline-block;">
                                                    <input type="hidden" name="form-type" value="manager">
                                                    <div class="col2" style="display: inline-block;">

                                                        <select name="get_yearm" id="get_yearm" class="form-select" style="width:max-content; display:inline-block" placeholder="Year" required>
                                                            <?php if ($yearm == null) { ?>
                                                                <option hidden selected>Select Year</option>
                                                            <?php
                                                            } else { ?>
                                                                <option hidden selected><?php echo $yearm ?></option>
                                                            <?php }
                                                            ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col2 left" style="display: inline-block;">
                                                    <button type="submit" name="search_by_id" class="btn btn-primary btn-sm" style="outline: none;">
                                                        <i class="bi bi-search"></i>&nbsp;Search</button>
                                                </div>
                                            </form>
                                            <script>
                                                <?php if (date('m') == 1 || date('m') == 2 || date('m') == 3) { ?>
                                                    var currentYearm = new Date().getFullYear() - 1;
                                                <?php } else { ?>
                                                    var currentYearm = new Date().getFullYear();
                                                <?php } ?>

                                                for (var i = 0; i < 5; i++) {
                                                    var nextm = currentYearm + 1;
                                                    var yearm = currentYearm + '-' + nextm;
                                                    //next.toString().slice(-2) 
                                                    $('#get_yearm').append(new Option(yearm, yearm));
                                                    currentYearm--;
                                                }
                                            </script>
                                            <?php if (sizeof($resultArrm) > 0) { ?>
                                                <div class="table-responsive">
                                                    <table class="table">
                                                        <thead>
                                                            <tr>
                                                                <th scope="col">Goal sheet ID</th>
                                                                <th scope="col">Appraisee</th>
                                                                <th scope="col">Manager1</th>
                                                                <th scope="col">Manager</th>
                                                                <th scope="col">Reviewer</th>
                                                                <th scope="col">Appraisal Type</th>
                                                                <th scope="col">Effective Start Date</th>
                                                                <th scope="col">Effective End Date</th>
                                                                <th scope="col">Status</th>
                                                                <th scope="col">IPF</th>
                                                                <th scope="col">Closed on</th>
                                                                <th scope="col">Goal Sheet</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php
                                                            foreach ($resultArrm as $array) {
                                                            ?>

                                                                <tr>
                                                                    <td><?php echo $array['goalsheetid'] ?></td>
                                                                    <?php echo displayTDs($array); ?>
                                                                    <td>
                                                                        <?php echo getAssessmentStatus($array); ?>
                                                                    </td>
                                                                    <td><?php echo ($array['reviewer_response_complete'] == "yes") ? $array['ipf'] : "" ?></td>
                                                                    <td>
                                                                        <?php echo (isset($array['ipf_process_closed_on']) ? date("d/m/Y", strtotime($array['ipf_process_closed_on'])) : null) ?>
                                                                    </td>
                                                                    <td>
                                                                        <span class="noticea">
                                                                            <a href="manager_response.php?goalsheetid=<?php echo $array['goalsheetid'] ?>" class="edit-link" title="Access Goal Sheet">Access Goal Sheet</a>
                                                                        </span>
                                                                    </td>
                                                                </tr>
                                                            <?php } ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            <?php
                                            } else if ($yearm == null) {
                                            ?>
                                                <p>Please enter the appraisal year.</p>
                                            <?php
                                            } else {
                                            ?>
                                                <p>No results found for the filter value entered. Please adjust your search criteria and try again.</p>
                                            <?php } ?>
                                        </section>

                                        <!-- REVIEWER -->

                                        <section id="dunkles" class="tab-panel">
                                            <form action="" method="GET">
                                                <div class="form-group" style="display: inline-block;">
                                                    <input type="hidden" name="form-type" value="reviewer">
                                                    <div class="col2" style="display: inline-block;">

                                                        <select name="get_yearr" id="get_yearr" class="form-select" style="width:max-content; display:inline-block" placeholder="Year" required>
                                                            <?php if ($yearr == null) { ?>
                                                                <option hidden selected>Select Year</option>
                                                            <?php
                                                            } else { ?>
                                                                <option hidden selected><?php echo $yearr ?></option>
                                                            <?php }
                                                            ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col2 left" style="display: inline-block;">
                                                    <button type="submit" name="search_by_id" class="btn btn-primary btn-sm" style="outline: none;">
                                                        <i class="bi bi-search"></i>&nbsp;Search</button>
                                                </div>
                                            </form>
                                            <script>
                                                <?php if (date('m') == 1 || date('m') == 2 || date('m') == 3) { ?>
                                                    var currentYearr = new Date().getFullYear() - 1;
                                                <?php } else { ?>
                                                    var currentYearr = new Date().getFullYear();
                                                <?php } ?>

                                                for (var i = 0; i < 5; i++) {
                                                    var nextr = currentYearr + 1;
                                                    var yearr = currentYearr + '-' + nextr;
                                                    //next.toString().slice(-2) 
                                                    $('#get_yearr').append(new Option(yearr, yearr));
                                                    currentYearr--;
                                                }
                                            </script>
                                            <?php if (sizeof($resultArrr) > 0) { ?>
                                                <div class="table-responsive">
                                                    <table class="table">
                                                        <thead>
                                                            <tr>
                                                                <th scope="col">Goal sheet ID</th>
                                                                <th scope="col">Appraisee</th>
                                                                <th scope="col">Manager1</th>
                                                                <th scope="col">Manager</th>
                                                                <th scope="col">Reviewer</th>
                                                                <th scope="col">Appraisal Type</th>
                                                                <th scope="col">Effective Start Date</th>
                                                                <th scope="col">Effective End Date</th>
                                                                <th scope="col">Status</th>
                                                                <th scope="col">IPF</th>
                                                                <th scope="col">Closed on</th>
                                                                <th scope="col">Goal Sheet</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php
                                                            foreach ($resultArrr as $array) {
                                                            ?>
                                                                <tr>
                                                                    <td><?php echo $array['goalsheetid'] ?></td>
                                                                    <?php echo displayTDs($array); ?>
                                                                    <td>
                                                                        <?php echo getAssessmentStatus($array); ?>
                                                                    </td>
                                                                    <td><?php echo ($array['reviewer_response_complete'] == "yes") ? $array['ipf'] : "" ?></td>
                                                                    <td>
                                                                        <?php echo (isset($array['ipf_process_closed_on']) ? date("d/m/Y", strtotime($array['ipf_process_closed_on'])) : null) ?>
                                                                    </td>
                                                                    <td>
                                                                        <span class="noticea">
                                                                            <a href="reviewer_response.php?goalsheetid=<?php echo $array['goalsheetid'] ?>" class="edit-link" title="Access Goal Sheet">Access Goal Sheet</a>
                                                                        </span>
                                                                    </td>

                                                                </tr>
                                                            <?php } ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            <?php
                                            } else if ($yearr == null) {
                                            ?>
                                                <p>Please enter the appraisal year.</p>
                                            <?php
                                            } else {
                                            ?>
                                                <p>You're up-to-date! No review is pending at your end.</p>
                                            <?php } ?>
                                        </section>
                                    </div>
                                </div>



        </section>
        </section>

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

    <!-- Request a PDF copy of the goal sheet (goalsheet_copy_request.php) -->
    <div class="modal fade" id="gcReqModal" tabindex="-1" aria-labelledby="gcReqTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="gcReqTitle">Request a PDF copy</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-2">Your request for a PDF copy of goal sheet <strong id="gcReqId"></strong> will be sent to HR for approval. Once approved, the copy is emailed to you.</p>
                    <label for="gcPurpose" class="form-label small fw-semibold">Purpose <span class="fw-normal text-muted">(optional)</span></label>
                    <input type="text" class="form-control" id="gcPurpose" maxlength="200" placeholder="e.g. To share with my college supervisor">
                    <div class="alert alert-danger small mt-3 mb-0 d-none" id="gcReqErr"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="gcReqSend"><i class="bi bi-send"></i> Send request</button>
                </div>
            </div>
        </div>
    </div>
    <script>
        (function() {
            const m = document.getElementById('gcReqModal');
            if (!m) return;
            let gid = '';
            document.addEventListener('click', e => {
                const a = e.target.closest('.gc-request');
                if (!a) return;
                e.preventDefault();
                gid = a.dataset.id;
                document.getElementById('gcReqId').textContent = gid;
                document.getElementById('gcPurpose').value = '';
                document.getElementById('gcReqErr').classList.add('d-none');
                const b = document.getElementById('gcReqSend');
                b.disabled = false;
                b.innerHTML = '<i class="bi bi-send"></i> Send request';
                bootstrap.Modal.getOrCreateInstance(m).show();
            });
            document.getElementById('gcReqSend').addEventListener('click', () => {
                const b = document.getElementById('gcReqSend'), err = document.getElementById('gcReqErr');
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending...';
                const fd = new FormData();
                fd.append('goalsheetid', gid);
                fd.append('purpose', document.getElementById('gcPurpose').value);
                fetch('goalsheet_copy_request.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } })
                    .then(r => r.text().then(t => { try { return JSON.parse(t); } catch (e) { return { success: false, message: 'The request could not be sent (server error ' + r.status + '). Please try again later or contact HR.' }; } }))
                    .catch(() => ({ success: false, message: 'Could not reach the server. Please check your connection and try again.' }))
                    .then(d => {
                        if (d.success) {
                            m.querySelector('.modal-body').innerHTML = '<div class="alert alert-success mb-0"><i class="bi bi-check2-circle"></i> ' + d.message.replace(/</g, '&lt;') + '</div>';
                            b.classList.add('d-none');
                            m.addEventListener('hidden.bs.modal', () => location.reload(), { once: true });
                        } else {
                            err.textContent = d.message || 'The request could not be sent.';
                            err.classList.remove('d-none');
                            b.disabled = false;
                            b.innerHTML = '<i class="bi bi-send"></i> Send request';
                        }
                    });
            });
        })();
    </script>


</body>

</html>