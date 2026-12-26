<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

// Check admin
$is_admin = ($role == 'Admin');
$associatenumber = $associatenumber;

// Check if supervisor
$is_supervisor = false;
$supervisor_check = pg_query($con, "SELECT supervisor FROM rssimyaccount_members WHERE associatenumber='$associatenumber'");
if ($supervisor_check && pg_num_rows($supervisor_check) > 0) {
    $supervisor_data = pg_fetch_assoc($supervisor_check);
    $is_supervisor = !empty($supervisor_data['supervisor']);
}

// Redirect if neither admin nor supervisor
if (!$is_admin && !$is_supervisor) {
    header("Location: access_denied.php");
    exit;
}

validation();

// Academic year calculation
if (in_array(date('m'), [1, 2, 3])) {
    $academic_year = (date('Y') - 1) . '-' . date('Y');
} else {
    $academic_year = date('Y') . '-' . (date('Y') + 1);
}

$now = date('Y-m-d H:i:s');
$year = $academic_year;

// --------------------
// Handle bulk approval
// --------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['form-type']) && $_POST['form-type'] === "bulkapproval") {

    $message = '';
    $message_type = '';

    if (!empty($_POST['leave_ids']) && is_array($_POST['leave_ids'])) {
        $leave_ids = $_POST['leave_ids'];
        $status = $_POST['bulk_status'] ?? '';
        $comment = htmlspecialchars($_POST['bulk_comment'] ?? '', ENT_QUOTES, 'UTF-8');

        if (!empty($status)) {
            $success_count = 0;

            foreach ($leave_ids as $leave_id) {
                $update_query = "UPDATE leavedb_leavedb SET 
                                status = '$status', 
                                comment = '$comment',
                                reviewer_id = '$associatenumber',
                                reviewed_on = '$now'
                                WHERE leaveid = '$leave_id'";
                $result = pg_query($con, $update_query);

                if ($result) {
                    $success_count++;

                    // Fetch leave info
                    $leave_info = pg_query($con, "SELECT * FROM leavedb_leavedb WHERE leaveid = '$leave_id'");
                    if ($leave_info && pg_num_rows($leave_info) > 0) {
                        $leave_data = pg_fetch_assoc($leave_info);
                        $applicantid = $leave_data['applicantid'];

                        // Fetch applicant details from members table
                        $nameassociate = '';
                        $emailassociate = '';
                        $resultt = pg_query($con, "SELECT fullname, email FROM rssimyaccount_members WHERE associatenumber='$applicantid'");
                        if ($resultt && pg_num_rows($resultt) > 0) {
                            $nameassociate = pg_fetch_result($resultt, 0, 0);
                            $emailassociate = pg_fetch_result($resultt, 0, 1);
                        }

                        // Fetch applicant details from student table
                        $namestudent = '';
                        $emailstudent = '';
                        $resulttt = pg_query($con, "SELECT studentname, emailaddress FROM rssimyprofile_student WHERE student_id='$applicantid'");
                        if ($resulttt && pg_num_rows($resulttt) > 0) {
                            $namestudent = pg_fetch_result($resulttt, 0, 0);
                            $emailstudent = pg_fetch_result($resulttt, 0, 1);
                        }

                        $applicantname = trim($nameassociate . ' ' . $namestudent);
                        $emailList = array_filter([$emailassociate, $emailstudent]); // clean empty ones
                        $emails = implode(',', $emailList);

                        $fromdate = $leave_data['fromdate'];
                        $todate   = $leave_data['todate'];
                        $halfday  = $leave_data['halfday']; // assuming you have this column in leavedb_leavedb

                        $days = round((strtotime($todate) - strtotime($fromdate)) / (60 * 60 * 24) + 1);

                        if ($halfday == 1) {
                            $days = $days / 2;
                        }

                        if (!empty($emails)) {
                            sendEmail("leaveconf", [
                                "leaveid" => $leave_id,
                                "applicantid" => $applicantid,
                                "applicantname" => $applicantname,
                                "fromdate" => date("d/m/Y", strtotime($leave_data['fromdate'])),
                                "todate" => date("d/m/Y", strtotime($leave_data['todate'])),
                                "typeofleave" => $leave_data['typeofleave'],
                                "status" => $status,
                                "comment" => $comment,
                                "reviewer" => $fullname,
                                "now" => $now,
                                "day" => $days
                            ], $emails);
                        }
                    }
                }
            }

            $message = $success_count > 0
                ? "Successfully updated $success_count leave request(s)."
                : "No leaves were updated.";
            $message_type = $success_count > 0 ? "success" : "warning";
        } else {
            $message = "Please select a status for bulk action.";
            $message_type = "danger";
        }
    } else {
        $message = "Please select at least one leave request.";
        $message_type = "danger";
    }

    // --------------------
    // Redirect to prevent resubmission
    // --------------------
    $_SESSION['flash_message'] = $message;
    $_SESSION['flash_message_type'] = $message_type;
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// Retrieve flash message
$message = $_SESSION['flash_message'] ?? '';
$message_type = $_SESSION['flash_message_type'] ?? '';
unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);

// --------------------
// Filters for TABLE VIEW only
// --------------------
$lyear = $_POST['lyear'] ?? $year;
$status_filter = $_POST['status_filter'] ?? '';
$type_filter = $_POST['type_filter'] ?? '';
$applicant_id = $_POST['applicant_id'] ?? '';
$leave_id = $_POST['leave_id'] ?? '';
$enable_leave_id = isset($_POST['enable_leave_id']); // Check if checkbox was checked

// Date range filters
$date_from = $_POST['date_from'] ?? '';
$date_to = $_POST['date_to'] ?? '';

// Build query for TABLE VIEW
$where_conditions = [];

// If searching exclusively by leave_id - IGNORE ALL OTHER FILTERS including academic year
if ($enable_leave_id && !empty($leave_id)) {
    $where_conditions[] = "l.leaveid = '$leave_id'";
}
// Normal multi-filter search
else {
    // Always apply academic year filter in normal mode
    $where_conditions[] = "l.lyear = '$lyear'";

    // Date range filter - checks if leave date range overlaps with selected range
    if (!empty($date_from) && !empty($date_to)) {
        // Convert to proper date format if needed
        $date_from = date('Y-m-d', strtotime($date_from));
        $date_to = date('Y-m-d', strtotime($date_to));
        
        // Check if the leave period overlaps with the selected date range
        // This will show leaves that have any day falling within the selected range
        $where_conditions[] = "(l.fromdate <= '$date_to' AND l.todate >= '$date_from')";
    } elseif (!empty($date_from)) {
        // Only from date provided - show leaves starting from this date
        $date_from = date('Y-m-d', strtotime($date_from));
        $where_conditions[] = "l.todate >= '$date_from'";
    } elseif (!empty($date_to)) {
        // Only to date provided - show leaves up to this date
        $date_to = date('Y-m-d', strtotime($date_to));
        $where_conditions[] = "l.fromdate <= '$date_to'";
    }

    // Status filter
    if (!empty($status_filter)) {
        $where_conditions[] = "l.status = '$status_filter'";
    } else if (empty($status_filter) && empty($type_filter) && empty($applicant_id) && empty($leave_id)) {
        // Default: show only pending/under review when no specific filters are applied
        $where_conditions[] = "l.status IN ('Pending', 'Under review') AND f.filterstatus = 'Active'";
    }

    // Type filter
    if (!empty($type_filter)) {
        $where_conditions[] = "l.typeofleave = '$type_filter'";
    }

    // Applicant ID filter
    if (!empty($applicant_id)) {
        $where_conditions[] = "l.applicantid = '$applicant_id'";
    }

    // Leave ID filter (when not in exclusive mode)
    if (!empty($leave_id) && !$enable_leave_id) {
        $where_conditions[] = "l.leaveid = '$leave_id'";
    }
}

// Supervisor: show only team members' leaves
if ($is_supervisor && !$is_admin) {
    $team_members = pg_query($con, "SELECT associatenumber FROM rssimyaccount_members WHERE supervisor = '$associatenumber'");
    $team_ids = [];
    if ($team_members && pg_num_rows($team_members) > 0) {
        while ($member = pg_fetch_assoc($team_members)) {
            $team_ids[] = "'" . $member['associatenumber'] . "'";
        }
    }
    if (!empty($team_ids)) {
        $where_conditions[] = "l.applicantid IN (" . implode(",", $team_ids) . ")";
    } else {
        $where_conditions[] = "1 = 0";
    }
}

// Exclude current user's own leaves
$where_conditions[] = "l.applicantid != '$associatenumber'";
$where_clause = implode(" AND ", $where_conditions);

// Get leave requests for TABLE VIEW
$result = pg_query($con, "SELECT l.*, 
                         TO_CHAR(l.fromdate, 'YYYY-MM-DD') as fromdate_formatted,
                         TO_CHAR(l.todate, 'YYYY-MM-DD') as todate_formatted,
                         REPLACE(l.doc, 'view', 'preview') docp,
                         COALESCE(f.fullname, s.studentname) as applicant_name,
                         COALESCE(f.email, s.emailaddress) as applicant_email,
                         r.fullname as reviewer_name
                         FROM leavedb_leavedb l
                         LEFT JOIN rssimyaccount_members f ON l.applicantid = f.associatenumber  
                         LEFT JOIN rssimyprofile_student s ON l.applicantid = s.student_id 
                         LEFT JOIN rssimyaccount_members r ON l.reviewer_id = r.associatenumber
                         WHERE $where_clause
                         ORDER BY l.timestamp DESC");

$resultArr = $result ? pg_fetch_all($result) : [];

// For Calendar View - we'll load data via AJAX to optimize performance
?>

<!doctype html>
<html lang="en">

<head>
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
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .x-btn:focus,
        .button:focus,
        [type="submit"]:focus {
            outline: none;
        }

        #passwordHelpBlock {
            display: block;
        }

        .input-help {
            vertical-align: top;
            display: inline-block;
        }

        tbody tr {
            cursor: pointer;
        }

        tbody tr:hover {
            background-color: #f5f5f5;
        }

        .bulk-actions {
            background-color: #f8f9fa;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
            display: none;
        }

        .checkbox-cell {
            width: 30px;
        }

        .pdf-viewer {
            width: 100%;
            height: 50vh;
            border: none;
        }

        /* Leave calendar (same look as the interview slots calendar) */
        .lc { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; background: #fff; border-radius: 12px; padding: 18px; box-shadow: 0 0 20px rgba(1, 41, 112, .08); align-items: start; }
        @media (max-width: 991px) { .lc { grid-template-columns: minmax(0, 1fr); } .lc-side { order: 2; } }
        .lc-side { display: flex; flex-direction: column; gap: 14px; }
        /* mini month */
        .lc .mini-top { display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 14px; padding: 0 4px 6px; }
        .lc .mini-top button, .lc .cal-nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
        .lc .mini-top button:hover, .lc .cal-nav button:hover { background: #f1f3f4; }
        .lc .mini { display: grid; grid-template-columns: repeat(7, 1fr); text-align: center; row-gap: 2px; }
        .lc .mini .dh { font-size: 11px; color: var(--c-sub); padding: 2px 0; }
        .lc .mini button { border: 0; background: none; height: 30px; width: 30px; margin: 0 auto; border-radius: 50%; font-size: 12px; color: #3c4043; position: relative; padding: 0; }
        .lc .mini button.out { color: #b0b5bd; }
        .lc .mini button:hover { background: #f1f3f4; }
        .lc .mini button.inrange { background: #e8f0fe; border-radius: 0; width: 100%; }
        .lc .mini button.today { color: #fff; background: var(--c-blue); border-radius: 50%; width: 30px; }
        .lc .mini button.sel { box-shadow: inset 0 0 0 2px var(--c-blue); }
        .lc .mini button.has { font-weight: 700; }
        .lc .mini .md { position: absolute; left: 50%; bottom: 2px; transform: translateX(-50%); display: flex; gap: 2px; pointer-events: none; }
        .lc .mini .md i { width: 5px; height: 5px; border-radius: 50%; background: var(--k); }
        .lc .mini button.today .md i { box-shadow: 0 0 0 1px #fff; }
        .lc .mini button.out .md { opacity: .45; }
        .lc .mini-key { display: flex; gap: 10px; justify-content: center; font-size: 11px; color: var(--c-sub); margin-top: 6px; }
        .lc .mini-key span { display: inline-flex; align-items: center; gap: 4px; }
        .lc .mini-key i { width: 7px; height: 7px; border-radius: 50%; background: var(--k); }
        .lc .side-box { border-top: 1px solid var(--c-line); padding-top: 12px; font-size: 13px; }
        .lc .side-box h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 8px; }
        .lc .stat { display: flex; justify-content: space-between; padding: 3px 0; }
        .lc .stat b { font-weight: 600; }
        .lc .flt { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; cursor: pointer; margin: 0; }
        .lc .flt input { accent-color: var(--k); width: 15px; height: 15px; }
        /* toolbar */
        .lc .cal-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 10px; }
        .lc .cal-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 5px 14px; font-weight: 500; color: #3c4043; }
        .lc .cal-bar .today:hover { background: #f8f9fa; }
        .lc .cal-nav { display: flex; }
        .lc .cal-title { font-size: 20px; font-weight: 500; color: #3c4043; margin: 0 6px 0 2px; white-space: nowrap; }
        .lc .seg { margin-left: auto; display: inline-flex; border: 1px solid #dadce0; border-radius: 6px; overflow: hidden; }
        .lc .seg button { border: 0; background: #fff; padding: 5px 14px; font-size: 14px; color: #3c4043; }
        .lc .seg button + button { border-left: 1px solid #dadce0; }
        .lc .seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
        .lc .range { display: none; align-items: center; gap: 6px; font-size: 13px; }
        .lc .range.on { display: inline-flex; }
        .lc .range input { border: 1px solid #dadce0; border-radius: 6px; padding: 4px 8px; font-size: 13px; }
        .lc .cal-main { background: #fff; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; position: relative; min-height: 420px; }
        .lc .cal-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: lcld 1s linear infinite; display: none; z-index: 5; }
        .lc .cal-main.busy .cal-loading { display: block; }
        @keyframes lcld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        .lc .empty { padding: 60px 16px; text-align: center; color: var(--c-sub); }
        /* status colours */
        .lc .st-approved, .lv-pill.st-approved { --bg: #e6f4ea; --k: #1e8e3e; --ink: #0d652d; }
        .lc .st-pending, .lv-pill.st-pending { --bg: #fef7e0; --k: #f9ab00; --ink: #7a5600; }
        .lc .st-rejected, .lv-pill.st-rejected { --bg: #fce8e6; --k: #d93025; --ink: #a50e0e; }
        .lc .st-other, .lv-pill.st-other { --bg: #f1f3f4; --k: #9aa0a6; --ink: #5f6368; }
        /* month */
        .lc .mg-head, .lc .mg { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .lc .mg-head div { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
        .lc .mg-cell { min-height: 110px; border-right: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); padding: 4px; cursor: pointer; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .lc .mg-cell:nth-child(7n) { border-right: 0; }
        .lc .mg-cell:hover { background: #f8fafd; }
        .lc .mg-cell.out { background: #fafbfc; }
        .lc .mg-cell.out .dn { color: #b0b5bd; }
        .lc .mg-cell.wkend:not(.out) { background: #fcfcfd; }
        .lc .mg-cell .dn { font-size: 12px; font-weight: 500; text-align: center; width: 24px; height: 24px; line-height: 24px; border-radius: 50%; margin: 0 auto 2px; }
        .lc .mg-cell.today .dn { background: var(--c-blue); color: #fff; }
        .lc .mg-ev { font-size: 11px; border-radius: 4px; padding: 1px 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #3c4043; }
        .lc .mg-ev::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: var(--k); margin-right: 4px; vertical-align: 0; }
        .lc .mg-ev:hover { background: #f1f3f4; }
        .lc .mg-ev.st-rejected { color: #8a9099; text-decoration: line-through; }
        .lc .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
        .lc .mg-more:hover { background: #f1f3f4; }
        .lc .mg-dots { display: none; justify-content: center; gap: 3px; flex-wrap: wrap; }
        .lc .mg-dots i { width: 6px; height: 6px; border-radius: 50%; background: var(--k); }
        @media (max-width: 575px) {
            .lc { padding: 12px; }
            .lc .mg-cell { min-height: 58px; padding: 2px; }
            .lc .mg-ev, .lc .mg-more { display: none; }
            .lc .mg-dots { display: flex; }
            .lc .seg { margin-left: 0; }
        }
        /* week: a column per day, each leave a bar across its days */
        .lc .wk-head, .lc .wk-body { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .lc .wk-head { border-bottom: 1px solid var(--c-line); }
        .lc .wk-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; }
        .lc .wk-dh:first-child { border-left: 0; }
        .lc .wk-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
        .lc .wk-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
        .lc .wk-dh:hover .n { background: #f1f3f4; }
        .lc .wk-dh.today .w { color: var(--c-blue); }
        .lc .wk-dh.today .n { background: var(--c-blue); color: #fff; }
        .lc .wk-dh .c { font-size: 11px; color: var(--c-sub); margin-top: 2px; min-height: 16px; }
        .lc .wk-body { position: relative; grid-auto-rows: 44px; row-gap: 4px; padding: 6px 0 10px; min-height: 380px; align-content: start;
                        background-image: linear-gradient(90deg, var(--c-line) 1px, transparent 1px); background-size: calc(100% / 7) 100%; }
        .lc .wk-bar { margin: 0 3px; border-radius: 6px; padding: 4px 8px; font-size: 12px; line-height: 1.3; overflow: hidden; cursor: pointer; background: var(--bg); border-left: 3px solid var(--k); color: var(--ink); transition: box-shadow .08s, transform .08s; min-width: 0; }
        .lc .wk-bar:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); }
        .lc .wk-bar .t { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .lc .wk-bar .b { opacity: .85; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 11px; }
        .lc .wk-bar.st-rejected .t { text-decoration: line-through; }
        .lc .wk-bar.cut-l { border-top-left-radius: 0; border-bottom-left-radius: 0; }
        .lc .wk-bar.cut-r { border-top-right-radius: 0; border-bottom-right-radius: 0; }
        .lc .wk-empty { grid-column: 1 / -1; padding: 60px 16px; text-align: center; color: var(--c-sub); }
        /* schedule (any date range) */
        .lc .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
        .lc .sc-day:last-child { border-bottom: 0; }
        .lc .sc-date { cursor: pointer; }
        .lc .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
        .lc .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
        .lc .sc-date.today .n { color: var(--c-blue); }
        .lc .sc-row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; padding: 6px 8px; border-radius: 8px; cursor: pointer; font-size: 13px; }
        .lc .sc-row:hover { background: #f8fafd; }
        .lc .sc-row .dot { width: 9px; height: 9px; border-radius: 50%; background: var(--k); flex: none; }
        .lc .sc-row .nm { font-weight: 600; color: #3c4043; }
        .lc .sc-row .sub { color: var(--c-sub); }
        .lc .sc-row .lv-pill { margin-left: auto; }
        @media (max-width: 575px) { .lc .sc-day { grid-template-columns: 64px minmax(0, 1fr); padding: 10px; } }
        /* details modal */
        .lv-pill { display: inline-block; font-size: 11.5px; font-weight: 600; padding: 2px 9px; border-radius: 20px; background: var(--bg); color: var(--ink); white-space: nowrap; }
        .lv-item { border: 1px solid #eef0f3; border-left: 3px solid var(--k); border-radius: 10px; padding: 10px 14px; margin-bottom: 10px; }
        .lv-item:last-child { margin-bottom: 0; }
        .lv-item.st-approved { --k: #1e8e3e; } .lv-item.st-pending { --k: #f9ab00; } .lv-item.st-rejected { --k: #d93025; } .lv-item.st-other { --k: #9aa0a6; }
        .lv-item .top { display: flex; align-items: flex-start; gap: 10px; }
        .lv-item .nm { font-weight: 600; }
        .lv-item .id { font-size: 12px; color: #6b7280; }
        .lv-item .top .lv-pill { margin-left: auto; }
        .lv-item .kv { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 6px 16px; margin-top: 8px; font-size: 13px; }
        .lv-item .kv span { display: block; font-size: 11px; color: #6b7280; text-transform: uppercase; letter-spacing: .03em; }
        .lv-item .note { margin-top: 8px; font-size: 13px; background: #f8f9fb; border-radius: 8px; padding: 6px 10px; color: #3c4043; }
    </style>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Leave Approval</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item"><a href="#">Leave Management System</a></li>
                    <li class="breadcrumb-item active">Leave Approval</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <!-- Reports -->
                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <br>

                            <?php if (!empty($message)): ?>
                                <div class="alert alert-<?php echo $message_type; ?> alert-dismissible fade show" role="alert">
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    <i class="bi <?php echo $message_type == 'success' ? 'bi-check-circle' : 'bi-exclamation-triangle'; ?>"></i>
                                    <span><?php echo $message; ?></span>
                                </div>
                            <?php endif; ?>

                            <div class="calendar-view-selector mb-3">
                                <div class="btn-group" role="group">
                                    <input type="radio" class="btn-check" name="view-type" id="view-table" autocomplete="off" <?php echo (!isset($_GET['view']) || $_GET['view'] == 'list') ? 'checked' : ''; ?>>
                                    <label class="btn btn-outline-primary" for="view-table">
                                        <i class="bi bi-list"></i> Table View
                                    </label>

                                    <input type="radio" class="btn-check" name="view-type" id="view-calendar" autocomplete="off" <?php echo (isset($_GET['view']) && $_GET['view'] == 'calendar') ? 'checked' : ''; ?>>
                                    <label class="btn btn-outline-primary" for="view-calendar">
                                        <i class="bi bi-calendar"></i> Calendar View
                                    </label>
                                </div>
                            </div>

                            <!-- TABLE VIEW SECTION -->
                            <div id="table-view-section">
                                <div class="row align-items-center">
                                    <div class="col-md-12">
                                        <form action="" method="POST" class="mb-3">
                                            <div class="form-group d-inline-block">
                                                <div class="col2 d-inline-block">
                                                    <input name="leave_id" id="leave_id" class="form-control d-inline-block" style="width:max-content;"
                                                        placeholder="Leave ID" value="<?php echo $leave_id ?>"
                                                        <?php echo empty($leave_id) ? 'disabled' : '' ?>>

                                                    <input name="applicant_id" id="applicant_id" class="form-control d-inline-block" style="width:max-content;" placeholder="Applicant ID" value="<?php echo $applicant_id ?>">

                                                    <select name="lyear" id="lyear" class="form-select d-inline-block" style="width:max-content;" required>
                                                        <?php if ($lyear == null) { ?>
                                                            <option disabled selected hidden>Academic Year</option>
                                                        <?php } else { ?>
                                                            <option hidden selected><?php echo $lyear ?></option>
                                                        <?php } ?>
                                                        <?php
                                                        $currentYear = (in_array(date('m'), [1, 2, 3])) ? date('Y') - 1 : date('Y');
                                                        for ($i = 0; $i < 5; $i++) {
                                                            $startYear = $currentYear;
                                                            $endYear = $startYear + 1;
                                                            echo "<option value='$startYear-$endYear'>$startYear-$endYear</option>";
                                                            $currentYear--;
                                                        }
                                                        ?>
                                                    </select>

                                                    <select name="status_filter" id="status_filter" class="form-select d-inline-block" style="width:max-content;">
                                                        <option value="" <?php echo $status_filter == '' ? 'selected' : ''; ?> disabled>Select Status</option>
                                                        <option value="Pending" <?php echo $status_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                                        <option value="Under review" <?php echo $status_filter == 'Under review' ? 'selected' : ''; ?>>Under Review</option>
                                                        <option value="Approved" <?php echo $status_filter == 'Approved' ? 'selected' : ''; ?>>Approved</option>
                                                        <option value="Rejected" <?php echo $status_filter == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                                                    </select>

                                                    <select name="type_filter" id="type_filter" class="form-select d-inline-block" style="width:max-content;">
                                                        <option value="" <?php echo $type_filter == '' ? 'selected' : ''; ?> disabled>Select Type</option>
                                                        <option value="Sick Leave" <?php echo $type_filter == 'Sick Leave' ? 'selected' : ''; ?>>Sick Leave</option>
                                                        <option value="Casual Leave" <?php echo $type_filter == 'Casual Leave' ? 'selected' : ''; ?>>Casual Leave</option>
                                                        <option value="Leave Without Pay" <?php echo $type_filter == 'Leave Without Pay' ? 'selected' : ''; ?>>Leave Without Pay</option>
                                                        <option value="Adjustment Leave" <?php echo $type_filter == 'Adjustment Leave' ? 'selected' : ''; ?>>Adjustment Leave</option>
                                                    </select>
                                                    <input type="date" name="date_from" id="date_from" class="form-control d-inline-block" style="width:max-content;"
                                                        placeholder="From Date" value="<?php echo $_POST['date_from'] ?? ''; ?>">
                                                    <input type="date" name="date_to" id="date_to" class="form-control d-inline-block" style="width:max-content;"
                                                        placeholder="To Date" value="<?php echo $_POST['date_to'] ?? ''; ?>">
                                                </div>
                                            </div>

                                            <div class="col2 left mb-3 d-inline-block">
                                                <button type="submit" name="search_by_id" class="btn btn-primary">
                                                    <i class="bi bi-filter"></i>&nbsp;Search
                                                </button>
                                                <a href="<?php echo $_SERVER['PHP_SELF']; ?>" class="btn btn-secondary">
                                                    <i class="bi bi-arrow-clockwise"></i>&nbsp;Reset Filters
                                                </a>
                                            </div>
                                            <!-- Checkbox to toggle Leave ID filter -->
                                            <div class="form-check d-inline-block me-2">
                                                <input class="form-check-input" type="checkbox" name="enable_leave_id" id="enable_leave_id"
                                                    <?php echo !empty($leave_id) ? 'checked' : '' ?>>
                                                <label class="form-check-label" for="enable_leave_id">Search by Leave ID</label>
                                            </div>
                                        </form>
                                    </div>

                                    <div class="col-md-12 text-end">
                                        <button id="bulk-review-button" class="btn btn-primary" disabled>Bulk Review (0)</button>
                                    </div>
                                </div>

                                <!-- Bulk Review Modal -->
                                <div class="modal fade" id="bulkReviewModal" tabindex="-1" aria-labelledby="bulkReviewModalLabel" aria-hidden="true">
                                    <div class="modal-dialog">
                                        <div class="modal-content">
                                            <div class="modal-header">
                                                <h5 class="modal-title" id="bulkReviewModalLabel">Bulk Review</h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body">
                                                <form id="bulk-review-form" action="" method="POST">
                                                    <input type="hidden" name="form-type" value="bulkapproval">
                                                    <div class="mb-3">
                                                        <label for="bulk-status" class="form-label">Status</label>
                                                        <select name="bulk_status" id="bulk-status" class="form-select" required>
                                                            <option disabled selected hidden>Select Status</option>
                                                            <option value="Approved">Approved</option>
                                                            <option value="Under review">Under review</option>
                                                            <option value="Rejected">Rejected</option>
                                                        </select>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label for="bulk_comment" class="form-label">Remarks</label>
                                                        <textarea name="bulk_comment" id="bulk_comment" class="form-control" placeholder="Remarks"></textarea>
                                                    </div>
                                                    <button type="submit" class="btn btn-primary">Apply</button>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <form id="main-form" method="POST" action="">
                                    <input type="hidden" name="form-type" value="bulkapproval">

                                    <div class="table-responsive">
                                        <table class="table" id="table-id">
                                            <thead>
                                                <tr>
                                                    <th class="checkbox-cell"></th>
                                                    <th>Leave ID</th>
                                                    <th>Applicant</th>
                                                    <th>Applied On</th>
                                                    <th>From - To Date</th>
                                                    <th>Days</th>
                                                    <th>Leave Details</th>
                                                    <th>Applied by</th>
                                                    <th>Status</th>
                                                    <th>Reviewer</th>
                                                    <th width="15%">Remarks</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php if (!empty($resultArr)) { ?>
                                                    <?php foreach ($resultArr as $array) { ?>
                                                        <tr>
                                                            <td class="checkbox-cell">
                                                                <input
                                                                    type="checkbox"
                                                                    class="form-check-input leave-checkbox"
                                                                    name="leave_ids[]"
                                                                    value="<?php echo $array['leaveid']; ?>"
                                                                    <?php echo ($array['status'] === 'Approved' || $array['status'] === 'Rejected') ? 'disabled' : ''; ?>>
                                                            </td>
                                                            <td>
                                                                <?php if ($array['doc'] != null): ?>
                                                                    <a href="javascript:void(0)" onclick="showpdf('<?php echo $array['docp']; ?>')">
                                                                        <?php echo $array['leaveid']; ?>
                                                                    </a>
                                                                <?php else: ?>
                                                                    <?php echo $array['leaveid']; ?>
                                                                <?php endif; ?>
                                                            </td>
                                                            <td><?php echo $array['applicantid'] . '<br>' . $array['applicant_name']; ?></td>
                                                            <td><?php echo date("d/m/Y g:i a", strtotime($array['timestamp'])); ?></td>
                                                            <td><?php echo date("d/m/Y", strtotime($array['fromdate'])) . ' - ' . date("d/m/Y", strtotime($array['todate'])); ?></td>
                                                            <td><?php echo $array['days']; ?></td>
                                                            <td>
                                                                <?php
                                                                $typeofLeave = htmlspecialchars($array['typeofleave'] ?? '');
                                                                $shift = htmlspecialchars($array['shift'] ?? '');
                                                                echo $typeofLeave . ($shift ? '-' . $shift : '') . '<br>' . $array['creason'] . '<br>';

                                                                $applicantComment = isset($array['applicantcomment']) ? $array['applicantcomment'] : '';
                                                                $shortComment = strlen($applicantComment) > 30 ? substr($applicantComment, 0, 30) . "..." : $applicantComment;
                                                                echo '<span class="short-comment">' . htmlspecialchars($shortComment) . '</span>';
                                                                echo '<span class="full-comment" style="display: none;">' . htmlspecialchars($applicantComment) . '</span>';

                                                                if (strlen($applicantComment) > 30) {
                                                                    echo ' <a href="#" class="more-link">more</a>';
                                                                }
                                                                ?>
                                                            </td>
                                                            <td>
                                                                <?php echo ($array['appliedby'] === $array['applicantid']) ? 'Self' : 'System';  ?>
                                                            </td>
                                                            <td>
                                                                <?php echo $array['status']; ?>
                                                            </td>
                                                            <td>
                                                                <?php echo $array['reviewer_id'] . '<br>' . $array['reviewer_name']; ?>
                                                            </td>
                                                            <td>
                                                                <?php echo $array['comment']; ?>
                                                            </td>
                                                        </tr>
                                                    <?php } ?>
                                                <?php } else { ?>
                                                    <tr>
                                                        <td colspan="11">No records found or you are not authorized to view this data.</td>
                                                    </tr>
                                                <?php } ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </form>
                            </div>

                            <!-- CALENDAR VIEW SECTION -->
                            <div id="calendar-view-section" style="display: none;">
                                <div class="lc">
                                    <!-- Side panel -->
                                    <aside class="lc-side">
                                        <div>
                                            <div class="mini-top">
                                                <button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                                                <span id="miniTitle"></span>
                                                <button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
                                            </div>
                                            <div class="mini" id="mini"></div>
                                            <div class="mini-key"><span class="st-approved"><i></i>Approved</span><span class="st-pending"><i></i>Pending</span><span class="st-rejected"><i></i>Rejected</span></div>
                                        </div>
                                        <div class="side-box">
                                            <h6>Show</h6>
                                            <label class="flt st-approved"><input type="checkbox" data-st="approved" checked> Approved</label>
                                            <label class="flt st-pending"><input type="checkbox" data-st="pending" checked> Pending / under review</label>
                                            <label class="flt st-rejected"><input type="checkbox" data-st="rejected" checked> Rejected</label>
                                        </div>
                                        <div class="side-box">
                                            <h6 id="statTitle">This period</h6>
                                            <div class="stat"><span>Leave days applied</span><b id="sTotal">0</b></div>
                                            <div class="stat"><span>Approved</span><b id="sApproved">0</b></div>
                                            <div class="stat"><span>Pending</span><b id="sPending">0</b></div>
                                            <div class="stat"><span>Rejected</span><b id="sRejected">0</b></div>
                                            <div class="stat"><span>People with leave</span><b id="sPeople">0</b></div>
                                        </div>
                                        <div class="small text-muted">Click a day or a leave to see its details.</div>
                                    </aside>

                                    <!-- Calendar -->
                                    <div style="min-width:0">
                                        <div class="cal-bar">
                                            <button type="button" class="today" id="todayBtn">Today</button>
                                            <div class="cal-nav">
                                                <button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button>
                                                <button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button>
                                            </div>
                                            <div class="cal-title" id="calTitle"></div>
                                            <div class="range" id="rangeBox">
                                                <input type="date" id="rFrom" aria-label="From"> <span>to</span> <input type="date" id="rTo" aria-label="To">
                                            </div>
                                            <div class="seg" role="group">
                                                <button type="button" data-view="week">Week</button>
                                                <button type="button" data-view="month">Month</button>
                                                <button type="button" data-view="range">Date range</button>
                                            </div>
                                        </div>
                                        <div class="cal-main" id="calMain"><div class="cal-loading"></div><div id="calView"></div></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Leave Details Modal -->
                            <div class="modal fade" id="leaveDetailsModal" tabindex="-1" aria-labelledby="leaveDetailsModalLabel" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-scrollable modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title" id="leaveDetailsModalLabel">Leave on <span id="modal-date"></span></h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div id="leave-details-content">
                                                <!-- Leave details will be populated by JavaScript -->
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div><!-- End Reports -->
            </div>
        </section>

    </main><!-- End #main -->

    <!-- PDF Viewer Modal -->
    <div class="modal fade" id="pdfViewerModal" tabindex="-1" aria-labelledby="pdfViewerModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="pdfViewerModalLabel">Document Viewer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <iframe id="pdf-viewer" class="pdf-viewer" src="" sandbox="allow-scripts allow-same-origin"></iframe>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>


    <script>
        // ---- Calendar view (same layout as the interview slots calendar)
        let calendarInitialized = false;

        function showView(isCal) {
            document.getElementById('table-view-section').style.display = isCal ? 'none' : 'block';
            document.getElementById('calendar-view-section').style.display = isCal ? 'block' : 'none';
            if (isCal && !calendarInitialized) {
                calendarInitialized = true;
                LeaveCal.init();
            }
        }

        // Table / Calendar toggle
        document.querySelectorAll('input[name="view-type"]').forEach(radio => {
            radio.addEventListener('change', function() {
                const url = new URL(window.location);
                if (this.id === 'view-calendar') url.searchParams.set('view', 'calendar');
                else { url.searchParams.delete('view'); url.searchParams.delete('cv'); url.searchParams.delete('d'); }
                window.history.replaceState({}, '', url);
                showView(this.id === 'view-calendar');
            });
        });

        document.addEventListener('DOMContentLoaded', function() {
            if (new URLSearchParams(window.location.search).get('view') === 'calendar') {
                document.getElementById('view-calendar').checked = true;
                showView(true);
            }
        });

        const LeaveCal = (() => {
            const $ = (id) => document.getElementById(id);
            const MONTH = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            const MON = MONTH.map(m => m.slice(0, 3));
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const pad = (n) => String(n).padStart(2, '0');
            const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            const parse = (s) => { const [y, m, d] = String(s).split('-').map(Number); return new Date(y, m - 1, d); };
            const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
            const startOfWeek = (d) => addDays(d, -d.getDay());
            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const num = (v) => { const n = Math.round((parseFloat(v) || 0) * 10) / 10; return n % 1 === 0 ? String(n) : n.toFixed(1); };
            const fmt = (s) => { const d = parse(s); return `${d.getDate()} ${MON[d.getMonth()]} ${d.getFullYear()}`; };
            const TODAY = iso(new Date());
            const stKey = (s) => { s = String(s || '').toLowerCase(); return s === 'approved' ? 'approved' : s === 'rejected' ? 'rejected' : (s === '' || s === 'pending' || s === 'under review') ? 'pending' : 'other'; };
            const stLabel = (s) => s || 'Pending';

            const q = new URLSearchParams(location.search);
            const st = {
                view: ['week', 'month', 'range'].includes(q.get('cv')) ? q.get('cv') : (window.innerWidth < 576 ? 'range' : 'month'),
                date: q.get('d') ? parse(q.get('d')) : new Date(),
                from: q.get('from'), to: q.get('to'),
                show: { approved: true, pending: true, rejected: true, other: true },
                data: {}, loaded: null
            };
            st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
            if (!st.from || !st.to) { st.from = iso(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); st.to = iso(new Date(st.date.getFullYear(), st.date.getMonth() + 1, 0)); }

            function range() {
                if (st.view === 'month') { const a = startOfWeek(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); return [a, addDays(a, 41)]; }
                if (st.view === 'week') { const a = startOfWeek(st.date); return [a, addDays(a, 6)]; }
                let a = parse(st.from), b = parse(st.to); if (b < a) [a, b] = [b, a]; return [a, b];
            }
            // the days that count for the side totals (month view: only that month)
            function countRange() {
                if (st.view === 'month') return [new Date(st.date.getFullYear(), st.date.getMonth(), 1), new Date(st.date.getFullYear(), st.date.getMonth() + 1, 0)];
                return range();
            }
            function title() {
                const [a, b] = range();
                if (st.view === 'month') return `${MONTH[st.date.getMonth()]} ${st.date.getFullYear()}`;
                if (st.view === 'range') return '';
                return a.getMonth() === b.getMonth() ? `${a.getDate()} – ${b.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`
                    : `${a.getDate()} ${MON[a.getMonth()]}${a.getFullYear() !== b.getFullYear() ? ' ' + a.getFullYear() : ''} – ${b.getDate()} ${MON[b.getMonth()]} ${b.getFullYear()}`;
            }
            const dayList = (k) => (st.data[k] || []).filter(e => st.show[stKey(e.status)]);

            function sync() {
                const url = new URL(location);
                url.searchParams.set('view', 'calendar'); url.searchParams.set('cv', st.view);
                if (st.view === 'range') { url.searchParams.set('from', st.from); url.searchParams.set('to', st.to); url.searchParams.delete('d'); }
                else { url.searchParams.set('d', iso(st.date)); url.searchParams.delete('from'); url.searchParams.delete('to'); }
                history.replaceState({}, '', url);
                document.querySelectorAll('.lc .seg button').forEach(b => b.classList.toggle('on', b.dataset.view === st.view));
                $('rangeBox').classList.toggle('on', st.view === 'range');
                $('rFrom').value = st.from; $('rTo').value = st.to;
                $('calTitle').textContent = title();
                drawMini(); load();
            }

            function load() {
                const [a, b] = range(), key = iso(a) + iso(b);
                if (st.loaded === key) return render();
                $('calMain').classList.add('busy');
                fetch('get_calendar_leaves.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ start: iso(a), end: iso(b), month: st.date.getMonth(), year: st.date.getFullYear() })
                })
                    .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
                    .then(d => { if (iso(range()[0]) + iso(range()[1]) !== key) return; st.data = d.leaves || {}; st.loaded = key; render(); })
                    .catch(() => { $('calView').innerHTML = '<div class="empty">Could not load the calendar. Please try again.</div>'; })
                    .finally(() => $('calMain').classList.remove('busy'));
            }

            function render() {
                stats();
                if (st.view === 'month') return renderMonth();
                if (st.view === 'week') return renderWeek();
                return renderRange();
            }

            function stats() {
                const [a, b] = countRange(), from = iso(a), to = iso(b), s = { t: 0, approved: 0, pending: 0, rejected: 0 }, people = new Set();
                Object.keys(st.data).forEach(k => {
                    if (k < from || k > to) return;
                    st.data[k].forEach(e => {
                        const v = parseFloat(e.days_this_date) || 0, sk = stKey(e.status);
                        s.t += v; if (s[sk] !== undefined) s[sk] += v;
                        if (sk !== 'rejected') people.add(e.applicantid);
                    });
                });
                $('statTitle').textContent = st.view === 'month' ? `${MONTH[st.date.getMonth()]} at a glance` : st.view === 'week' ? 'This week' : 'This period';
                $('sTotal').textContent = num(s.t); $('sApproved').textContent = num(s.approved); $('sPending').textContent = num(s.pending); $('sRejected').textContent = num(s.rejected); $('sPeople').textContent = people.size;
            }

            const chipText = (e) => `${e.applicant_name || e.applicantid} · ${e.typeofleave || 'Leave'}${(parseFloat(e.days_this_date) || 1) < 1 ? ' (½)' : ''}`;

            function renderMonth() {
                const [a] = range(), m = st.date.getMonth();
                let html = '<div class="mg-head">' + WD.map(w => `<div>${w}</div>`).join('') + '</div><div class="mg">';
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d), list = dayList(k), shown = list.slice(0, 3);
                    html += `<div class="mg-cell ${d.getMonth() !== m ? 'out' : ''} ${k === TODAY ? 'today' : ''} ${d.getDay() % 6 === 0 ? 'wkend' : ''}" data-day="${k}">
                        <div class="dn">${d.getDate()}</div>
                        ${shown.map(e => `<div class="mg-ev st-${stKey(e.status)}" data-day="${k}" data-leave="${esc(e.leaveid)}" title="${esc(chipText(e) + ' – ' + stLabel(e.status))}">${esc(chipText(e))}</div>`).join('')}
                        ${list.length > 3 ? `<div class="mg-more" data-day="${k}">+${list.length - 3} more</div>` : ''}
                        ${list.length ? `<div class="mg-dots">${list.slice(0, 6).map(e => `<i class="st-${stKey(e.status)}"></i>`).join('')}</div>` : ''}
                    </div>`;
                }
                $('calView').innerHTML = html + '</div>';
            }

            function renderWeek() {
                const [a, b] = range(), from = iso(a), to = iso(b);
                // one bar per leave, clipped to this week
                const map = {};
                for (let i = 0; i < 7; i++) dayList(iso(addDays(a, i))).forEach(e => { map[e.leaveid] = e; });
                const bars = Object.values(map).map(e => {
                    const s = e.fromdate < from ? from : e.fromdate, f = e.todate > to ? to : e.todate;
                    return { e, c1: Math.round((parse(s) - a) / 864e5) + 1, c2: Math.round((parse(f) - a) / 864e5) + 2, cutL: e.fromdate < from, cutR: e.todate > to };
                }).sort((x, y) => x.c1 - y.c1 || (y.c2 - y.c1) - (x.c2 - x.c1));
                // put bars in rows so they never overlap
                const rows = [];
                bars.forEach(bar => {
                    let r = rows.findIndex(end => end <= bar.c1);
                    if (r < 0) { r = rows.length; rows.push(0); }
                    rows[r] = bar.c2; bar.row = r + 1;
                });
                let head = '';
                for (let i = 0; i < 7; i++) {
                    const d = addDays(a, i), k = iso(d), n = dayList(k).length;
                    head += `<div class="wk-dh ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="w">${WD[d.getDay()]}</div><div class="n">${d.getDate()}</div><div class="c">${n ? n + ' on leave' : ''}</div></div>`;
                }
                const body = bars.length ? bars.map(({ e, c1, c2, row, cutL, cutR }) =>
                    `<div class="wk-bar st-${stKey(e.status)} ${cutL ? 'cut-l' : ''} ${cutR ? 'cut-r' : ''}" style="grid-column:${c1} / ${c2};grid-row:${row}" data-leave="${esc(e.leaveid)}" data-day="${e.fromdate < from ? from : e.fromdate}" title="${esc(stLabel(e.status))}">
                        <div class="t">${esc(e.applicant_name || e.applicantid)}</div>
                        <div class="b">${esc(e.typeofleave || 'Leave')}${e.shift ? ' · ' + esc(e.shift) : ''} · ${num(e.days)} day${parseFloat(e.days) === 1 ? '' : 's'} · ${esc(stLabel(e.status))}</div>
                    </div>`).join('') : '<div class="wk-empty">No leave this week.</div>';
                $('calView').innerHTML = `<div class="wk-head">${head}</div><div class="wk-body">${body}</div>`;
            }

            function renderRange() {
                const [a, b] = range();
                if ((b - a) / 864e5 > 366) { $('calView').innerHTML = '<div class="empty">Please choose at most one year.</div>'; return; }
                // each leave once, under its first day in this period
                const seen = new Set();
                let html = '';
                for (let d = new Date(a); d <= b; d = addDays(d, 1)) {
                    const k = iso(d), list = dayList(k).filter(e => !seen.has(e.leaveid) && seen.add(e.leaveid));
                    if (!list.length) continue;
                    html += `<div class="sc-day"><div class="sc-date ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="n">${d.getDate()}</div><div class="w">${MON[d.getMonth()]}, ${WD[d.getDay()]}</div></div><div>
                        ${list.map(e => `<div class="sc-row st-${stKey(e.status)}" data-day="${k}" data-leave="${esc(e.leaveid)}"><span class="dot"></span>
                            <span class="nm">${esc(e.applicant_name || e.applicantid)}</span>
                            <span class="sub">${esc(e.typeofleave || 'Leave')}${e.shift ? ' · ' + esc(e.shift) : ''}</span>
                            <span class="sub">${e.fromdate === e.todate ? fmt(e.fromdate) : fmt(e.fromdate) + ' – ' + fmt(e.todate)} · ${num(e.days)} day${parseFloat(e.days) === 1 ? '' : 's'}</span>
                            <span class="lv-pill st-${stKey(e.status)}">${esc(stLabel(e.status))}</span></div>`).join('')}
                    </div></div>`;
                }
                $('calView').innerHTML = html || '<div class="empty">No leave in this period.</div>';
            }

            // ---- mini month (click a day to open it in the current view)
            // Coloured dots under each day show which kinds of leave fall on it (green approved, amber pending,
            // red rejected), following the Show filters. The mini month loads its own days, so any month can be browsed.
            const miniCache = {};
            const miniKey = (m) => m.getFullYear() + '-' + m.getMonth();
            function loadMini(m) {
                const key = miniKey(m);
                if (miniCache[key]) return;
                const a = startOfWeek(m), b = addDays(a, 41);
                miniCache[key] = 'loading';
                fetch('get_calendar_leaves.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ start: iso(a), end: iso(b), month: m.getMonth(), year: m.getFullYear() })
                })
                    .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
                    .then(d => { miniCache[key] = d.leaves || {}; if (miniKey(st.mini) === key) drawMini(); })
                    .catch(() => { delete miniCache[key]; });
            }
            function drawMini() {
                const m = st.mini, a = startOfWeek(m), [ra, rb] = range();
                const cached = miniCache[miniKey(m)], data = (cached && cached !== 'loading') ? cached : st.data;
                if (!cached) loadMini(m);
                $('miniTitle').textContent = `${MONTH[m.getMonth()]} ${m.getFullYear()}`;
                let html = WD.map(w => `<div class="dh">${w[0]}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d);
                    const list = (data[k] || []).filter(e => st.show[stKey(e.status)]);
                    const kinds = ['approved', 'pending', 'rejected', 'other'].filter(s => list.some(e => stKey(e.status) === s));
                    const cls = [d.getMonth() !== m.getMonth() ? 'out' : '', k === TODAY ? 'today' : '', k >= iso(ra) && k <= iso(rb) && st.view === 'week' ? 'inrange' : '', k === iso(st.date) && st.view !== 'range' ? 'sel' : '', list.length ? 'has' : ''];
                    const tip = list.length ? ` title="${list.length} leave${list.length === 1 ? '' : 's'}: ${kinds.map(s => list.filter(e => stKey(e.status) === s).length + ' ' + s).join(', ')}"` : '';
                    html += `<button type="button" class="${cls.join(' ')}" data-go="${k}"${tip}>${d.getDate()}${kinds.length ? `<span class="md">${kinds.map(s => `<i class="st-${s}"></i>`).join('')}</span>` : ''}</button>`;
                }
                $('mini').innerHTML = html;
            }

            // ---- details modal
            function openDetails(day, leaveId) {
                let list = day ? dayList(day) : [];
                if (leaveId) list = list.filter(e => String(e.leaveid) === String(leaveId)).slice(0, 1);
                const d = parse(day);
                document.getElementById('modal-date').textContent = `${WD[d.getDay()]}, ${d.getDate()} ${MONTH[d.getMonth()]} ${d.getFullYear()}`;
                document.getElementById('leave-details-content').innerHTML = list.length ? list.map(e => `
                    <div class="lv-item st-${stKey(e.status)}">
                        <div class="top"><div><div class="nm">${esc(e.applicant_name || '—')}</div><div class="id">${esc(e.applicantid)} · ${esc(e.leaveid)}</div></div>
                            <span class="lv-pill st-${stKey(e.status)}">${esc(stLabel(e.status))}</span></div>
                        <div class="kv">
                            <div><span>Leave type</span>${esc(e.typeofleave || '—')}${e.shift ? ' · ' + esc(e.shift) : ''}</div>
                            <div><span>Period</span>${e.fromdate === e.todate ? fmt(e.fromdate) : fmt(e.fromdate) + ' – ' + fmt(e.todate)}</div>
                            <div><span>Days</span>${num(e.days)}</div>
                            <div><span>Reviewed by</span>${esc(e.reviewer_name || '—')}</div>
                        </div>
                        ${e.comment ? `<div class="note">${esc(e.comment)}</div>` : ''}
                    </div>`).join('') : '<p class="text-muted mb-0">No leave on this day.</p>';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('leaveDetailsModal')).show();
            }

            function step(dir) {
                if (st.view === 'week') st.date = addDays(st.date, 7 * dir);
                else if (st.view === 'month') st.date = new Date(st.date.getFullYear(), st.date.getMonth() + dir, 1);
                else {
                    const [a, b] = range(), len = Math.round((b - a) / 864e5) + 1;
                    st.from = iso(addDays(a, len * dir)); st.to = iso(addDays(b, len * dir));
                }
                st.mini = new Date((st.view === 'range' ? parse(st.from) : st.date).getFullYear(), (st.view === 'range' ? parse(st.from) : st.date).getMonth(), 1);
                sync();
            }

            function init() {
                $('prevBtn').onclick = () => step(-1);
                $('nextBtn').onclick = () => step(1);
                $('todayBtn').onclick = () => {
                    st.date = new Date();
                    if (st.view === 'range') { const t = new Date(); st.from = iso(new Date(t.getFullYear(), t.getMonth(), 1)); st.to = iso(new Date(t.getFullYear(), t.getMonth() + 1, 0)); }
                    st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync();
                };
                $('miniPrev').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() - 1, 1); drawMini(); };
                $('miniNext').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() + 1, 1); drawMini(); };
                $('mini').addEventListener('click', (e) => {
                    const b = e.target.closest('[data-go]'); if (!b) return;
                    st.date = parse(b.dataset.go);
                    if (st.view === 'range') { st.view = 'week'; }
                    st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync();
                });
                document.querySelectorAll('.lc .seg button').forEach(b => b.onclick = () => {
                    if (b.dataset.view === 'range' && st.view !== 'range') {
                        const [a, z] = countRange(); st.from = iso(a); st.to = iso(z);
                    } else if (st.view === 'range' && b.dataset.view !== 'range') st.date = parse(st.from);
                    st.view = b.dataset.view; sync();
                });
                ['rFrom', 'rTo'].forEach(id => $(id).addEventListener('change', () => {
                    if (!$('rFrom').value || !$('rTo').value) return;
                    st.from = $('rFrom').value; st.to = $('rTo').value; sync();
                }));
                document.querySelectorAll('.lc .flt input').forEach(c => c.addEventListener('change', () => { st.show[c.dataset.st] = c.checked; render(); drawMini(); }));
                $('calView').addEventListener('click', (e) => {
                    const ev = e.target.closest('[data-leave]');
                    if (ev) return openDetails(ev.dataset.day, ev.dataset.leave);
                    const day = e.target.closest('[data-day]');
                    if (day) openDetails(day.dataset.day);
                });
                sync();
            }
            return { init };
        })();
        // Make the entire row clickable to toggle the checkbox
        document.querySelectorAll('#table-view-section tbody tr').forEach(row => {
            row.addEventListener('click', (e) => {
                // Check if the click was on a checkbox, link, or button to avoid unwanted toggling
                if (e.target.tagName !== 'INPUT' && e.target.tagName !== 'A' && e.target.tagName !== 'BUTTON') {
                    const checkbox = row.querySelector('td .leave-checkbox');
                    if (checkbox && !checkbox.disabled) {
                        checkbox.checked = !checkbox.checked;

                        // Trigger the change event manually to update the bulk review button
                        checkbox.dispatchEvent(new Event('change', {
                            bubbles: true
                        }));
                    }
                }
            });
        });

        $(document).ready(function() {
            <?php if (!empty($resultArr)) : ?>
                // Initialize DataTables only if resultArr is not empty
                $('#table-id').DataTable({
                    "order": [] // Disable initial sorting
                });
            <?php endif; ?>
        });

        // PDF viewer function
        function showpdf(docUrl) {
            $('#pdf-viewer').attr('src', docUrl);
            $('#pdfViewerModal').modal('show');
        }

        // Function to update the bulk review button
        function updateBulkReviewButton() {
            // Only count checkboxes inside the table
            const selectedCount = document.querySelectorAll('.leave-checkbox:checked').length;
            const bulkReviewButton = document.getElementById('bulk-review-button');
            bulkReviewButton.textContent = `Bulk Review (${selectedCount})`;
            bulkReviewButton.disabled = selectedCount === 0;
        }

        // Attach event listeners to table checkboxes only
        document.querySelectorAll('.leave-checkbox').forEach(checkbox => {
            checkbox.addEventListener('change', updateBulkReviewButton);
        });

        // Initial update of the button
        updateBulkReviewButton();

        // Open the bulk review modal and populate selected IDs
        document.getElementById('bulk-review-button').addEventListener('click', () => {
            const selectedIds = getSelectedIds();
            if (selectedIds.length > 0) {
                // Initialize and show the modal
                const bulkReviewModal = new bootstrap.Modal(document.getElementById('bulkReviewModal'));
                bulkReviewModal.show();
            } else {
                alert('Please select at least one leave request to proceed.');
            }
        });

        // Handle form submission from the modal
        document.getElementById('bulk-review-form').addEventListener('submit', function(e) {
            // Get selected IDs
            const selectedIds = getSelectedIds();

            // Create hidden inputs for each selected ID
            selectedIds.forEach(id => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'leave_ids[]';
                input.value = id;
                this.appendChild(input);
            });

            // The form will now submit with all the necessary data
        });

        // Function to get selected IDs (only from table checkboxes)
        function getSelectedIds() {
            const selectedIds = [];
            document.querySelectorAll('.leave-checkbox:checked').forEach(checkbox => {
                selectedIds.push(checkbox.value);
            });
            return selectedIds;
        }

        // Use event delegation for dynamically created rows
        $('#table-id').on('click', '.more-link', function(e) {
            e.preventDefault();
            var shortComment = $(this).siblings('.short-comment');
            var fullComment = $(this).siblings('.full-comment');
            if (fullComment.is(':visible')) {
                shortComment.show();
                fullComment.hide();
                $(this).text('more');
            } else {
                shortComment.hide();
                fullComment.show();
                $(this).text('less');
            }
        });
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const enableLeaveIdCheckbox = document.getElementById('enable_leave_id');
            const leaveIdInput = document.getElementById('leave_id');
            const applicantIdInput = document.getElementById('applicant_id');
            const lyearSelect = document.getElementById('lyear');
            const statusFilterSelect = document.getElementById('status_filter');
            const typeFilterSelect = document.getElementById('type_filter');
            const dateFromInput = document.getElementById('date_from');
            const dateToInput = document.getElementById('date_to');

            function toggleFilters() {
                const isLeaveIdEnabled = enableLeaveIdCheckbox.checked;

                // Toggle Leave ID field
                leaveIdInput.disabled = !isLeaveIdEnabled;

                // Toggle other filters
                applicantIdInput.disabled = isLeaveIdEnabled;
                lyearSelect.disabled = isLeaveIdEnabled;
                statusFilterSelect.disabled = isLeaveIdEnabled;
                typeFilterSelect.disabled = isLeaveIdEnabled;
                dateFromInput.disabled = isLeaveIdEnabled;
                dateToInput.disabled = isLeaveIdEnabled;

                // Clear other filters when Leave ID is enabled
                if (isLeaveIdEnabled) {
                    applicantIdInput.value = '';
                    // Don't clear lyear as it's required
                    statusFilterSelect.value = '';
                    typeFilterSelect.value = '';
                    dateFromInput.value = '';
                    dateToInput.value = '';
                }
            }

            // Initialize on page load
            toggleFilters();

            // Add event listener for checkbox changes
            enableLeaveIdCheckbox.addEventListener('change', toggleFilters);
        });
    </script>
</body>

</html>