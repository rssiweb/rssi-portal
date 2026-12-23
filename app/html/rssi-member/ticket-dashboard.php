<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php"); // Make sure you have the email sending function
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// Resolved tickets that nobody closed within the set number of days are closed automatically (ticket_util.php)
require_once __DIR__ . '/ticket_util.php';
tk_auto_close($con);

$ticket_id = $_GET['ticket_id'] ?? '';
$comment = $_POST['comment'] ?? '';
$status = $_POST['status'] ?? '';
$assigned_to = $_POST['assigned_to'] ?? '';
$category = isset($_POST['category']) ? json_encode($_POST['category']) : '[]';
$ticket = null;
$comments = [];

// Initialize default status value
$latest_status = '';

// Function to handle database insertion and prevent form resubmission
function handleInsertion($con, $query, $params)
{
    $result = pg_query_params($con, $query, $params);
    if ($result) {
        echo '<script>
            if (window.history.replaceState) {
                window.history.replaceState(null, null, window.location.href);
            }
        </script>';
    }
}

// Fetch ticket details with raised_by information
if ($ticket_id) {
    // Base query to fetch ticket details with raised_by information
    $ticketQuery = "
        SELECT st.*, rm.fullname AS raised_by_name, rm.phone AS raised_by_contact, rm.email AS raised_by_email, rm.photo AS raised_by_photo 
        FROM support_ticket st
        LEFT JOIN rssimyaccount_members rm ON st.raised_by = rm.associatenumber
        WHERE st.ticket_id = $1
    ";

    // Apply role-based filtering for non-admin users
    if ($role !== 'Admin') {
        $ticketQuery .= " AND (
                            st.raised_by = '" . pg_escape_string($con, $associatenumber) . "' 
                            OR EXISTS (
                                SELECT 1
                                FROM support_ticket_assignment sa
                                WHERE sa.ticket_id = st.ticket_id
                                AND sa.assigned_to = '" . pg_escape_string($con, $associatenumber) . "'
                            )
                        )";
    }

    // Execute the query for ticket details
    $result = pg_query_params($con, $ticketQuery, array($ticket_id));
    if ($result) {
        $ticket = pg_fetch_assoc($result);
    }

    // Check if ticket was fetched successfully
    if ($ticket === false) {
        // echo '<p class="text-danger">Error fetching ticket details.</p>';
    } else {
        // Fetch comments for the ticket with commented_by information
        $result = pg_query_params($con, "
            SELECT sc.*, rm.fullname AS commenter_name, rm.phone AS commenter_contact, rm.email AS commenter_email, rm.photo AS commenter_photo 
            FROM support_comment sc
            LEFT JOIN rssimyaccount_members rm ON sc.commented_by = rm.associatenumber
            WHERE sc.ticket_id = $1
            ORDER BY sc.timestamp DESC
        ", array($ticket_id));
        if ($result) {
            $comments = pg_fetch_all($result);
        }

        // Status before this request (a Closed ticket takes no comments until it is reopened)
        $statusBefore = tk_current_status($con, $ticket_id);
        $comment_blocked = false;

        // Handle status insertion (only real changes, unless it comes with a new assignment as before)
        if ($status && in_array($status, ['Open', 'In Progress', 'Resolved', 'Closed'], true) && ($status !== $statusBefore || $assigned_to)) {
            $inserted_by = $associatenumber;
            handleInsertion($con, "
                INSERT INTO support_ticket_status (ticket_id, status, updated_by) 
                VALUES ($1, $2, $3)
            ", array($ticket_id, $status, $inserted_by));

            // Status changed on its own (status menu): tell the assignee and the person who raised it when it is resolved or closed
            if (!$assigned_to && in_array($status, ['Resolved', 'Closed'], true)) {
                $ar = pg_query_params($con, "SELECT rm.email FROM support_ticket_assignment sta JOIN rssimyaccount_members rm ON rm.associatenumber = sta.assigned_to
                    WHERE sta.ticket_id = $1 ORDER BY sta.timestamp DESC LIMIT 1", [$ticket_id]);
                $to = array_filter([$ar && pg_num_rows($ar) ? pg_fetch_result($ar, 0, 0) : '', $ticket['raised_by_email'] ?? '']);
                if ($to) {
                    sendEmail("ticket_status", array(
                        "ticket_id" => $ticket_id,
                        "short_description" => $ticket['short_description'],
                        "severity" => $ticket['severity'],
                        "status" => $status,
                        "category" => $ticket['category']
                    ), implode(',', array_unique($to)));
                }
            }
        }

        // Handle assigned_to insertion
        if ($assigned_to) {
            $inserted_by = $associatenumber;
            handleInsertion($con, "
        INSERT INTO support_ticket_assignment (ticket_id, assigned_to, assigned_by) 
        VALUES ($1, $2, $3)
    ", array($ticket_id, $assigned_to, $inserted_by));

            // Send email notification to the newly assigned person
            $result = pg_query_params($con, "
        SELECT rm.email, rm.fullname 
        FROM rssimyaccount_members rm 
        WHERE rm.associatenumber = $1
    ", array($assigned_to));

            if ($result) {
                $assigned_person = pg_fetch_assoc($result);
                if (!empty($assigned_person['email']) && ($status != 'Closed' && $status != 'Resolved')) {
                    sendEmail("ticketassign", array(
                        "ticket_id" => $ticket_id,
                        "assigned_to_name" => $assigned_person['fullname'],
                        "assigned_to_id" => $assigned_to,
                        "short_description" => $ticket['short_description'],
                        "severity" => $ticket['severity'],
                        "category" => $ticket['category']
                    ), $assigned_person['email']);
                }
                if (!empty($assigned_person['email']) && ($status == 'Closed' || $status == 'Resolved')) {
                    $recipients = $assigned_person['email'] . ',' . $ticket['raised_by_email'];

                    sendEmail("ticket_status", array(
                        "ticket_id" => $ticket_id,
                        "short_description" => $ticket['short_description'],
                        "severity" => $ticket['severity'],
                        "status" => $status,
                        "category" => $ticket['category']
                    ), $recipients);
                }
            }
        }


        // Handle new comment submission (not on a Closed ticket)
        if ($comment && $statusBefore === 'Closed') {
            $comment_blocked = true;
        } elseif ($comment) {
            $commented_by = $associatenumber;
            // Upload and insert passbook page if provided
            $doclink = null;
            $filename = null;
            if (!empty($_FILES['attachment']['name'])) {
                $attachment = $_FILES['attachment'];
                $filename = basename($attachment['name']); // Extract original file name
                $parent = '19j8P2pM1kSy3Dc_Clr-GcQlYCl5ZMAiQ';
                $doclink = uploadeToDrive($attachment, $parent, $filename);
            }
            handleInsertion($con, "
        INSERT INTO support_comment (ticket_id, timestamp, comment, commented_by,attachment,attachment_name) 
        VALUES ($1, NOW(), $2, $3, $4, $5)
    ", array($ticket_id, $comment, $commented_by, $doclink, $filename));

            // Refresh comments after inserting the new one
            $result = pg_query_params($con, "
        SELECT sc.*, rm.fullname AS commenter_name, rm.phone AS commenter_contact, rm.email AS commenter_email,rm.photo AS commenter_photo 
        FROM support_comment sc
        LEFT JOIN rssimyaccount_members rm ON sc.commented_by = rm.associatenumber
        WHERE sc.ticket_id = $1
        ORDER BY sc.timestamp DESC
    ", array($ticket_id));
            if ($result) {
                $comments = pg_fetch_all($result);
            }
            $latest_comment = ($result) ? pg_fetch_assoc($result) : [];

            // Fetch the latest assigned_to person for the ticket and their details
            $result = pg_query_params($con, "
        SELECT sta.assigned_to, rm.email, rm.fullname 
        FROM support_ticket_assignment sta
        JOIN rssimyaccount_members rm ON sta.assigned_to = rm.associatenumber
        WHERE sta.ticket_id = $1
        ORDER BY sta.timestamp DESC
        LIMIT 1
    ", array($ticket_id));

            $recipients = [];
            if (!empty($ticket['raised_by_email']) && ($ticket['raised_by_email'] != $latest_comment['commenter_email'])) {
                $recipients[] = $ticket['raised_by_email'];
            }

            if ($result && pg_num_rows($result) > 0) {
                $assigned_person = pg_fetch_assoc($result);
                if (!empty($assigned_person['email']) && ($assigned_person['email'] != $latest_comment['commenter_email'])) {
                    $recipients[] = $assigned_person['email'];
                }
            }

            if (!empty($recipients)) {
                // Send email notification to all recipients
                sendEmail("ticketcomment_others", array(
                    "ticket_id" => $ticket_id,
                    "short_description" => $ticket['short_description'],
                    "severity" => $ticket['severity'],
                    "category" => $ticket['category'],
                    "comment" => $latest_comment['comment'],
                    "commentby_name" => $latest_comment['commenter_name'],
                    "commentby_initials" => strtoupper(implode('', array_map(function ($part) {
                        return $part[0];
                    }, explode(' ', $latest_comment['commenter_name'])))),
                    "commentby_id" => $latest_comment['commented_by'],
                    "ticket_raisedby_name" => $ticket['raised_by_name'],
                    "ticket_raisedby_id" => $ticket['raised_by'],
                    "ticket_assigned_to_name" => isset($assigned_person) ? $assigned_person['fullname'] : null,
                    "ticket_assigned_to_id" => isset($assigned_person) ? $assigned_person['assigned_to'] : null,
                ), implode(',', $recipients));
            }
        }


        // Fetch the latest status from support_ticket_status
        $result = pg_query_params($con, "
            SELECT status 
            FROM support_ticket_status 
            WHERE ticket_id = $1 
            ORDER BY timestamp DESC 
            LIMIT 1
        ", array($ticket_id));

        if ($result) {
            $latest_status_row = pg_fetch_assoc($result);
            $latest_status = $latest_status_row['status'] ?? ''; // Handle missing 'status' key gracefully
        }

        // Fetch the latest assigned_to from support_ticket_assignment
        $result = pg_query_params($con, "
            SELECT assigned_to 
            FROM support_ticket_assignment 
            WHERE ticket_id = $1 
            ORDER BY timestamp DESC 
            LIMIT 1
        ", array($ticket_id));

        if ($result) {
            $latest_assigned_row = pg_fetch_assoc($result);
            $ticket['assigned_to'] = $latest_assigned_row['assigned_to'] ?? ''; // Handle missing 'assigned_to' key gracefully
        }
    }
}

// Assuming $con is your PostgreSQL connection resource
// and $ticket['raised_for'] contains the JSON-encoded IDs

$members = [];
if (!empty($ticket['raised_for'])) {
    // Decode the JSON string to an array of IDs
    $raisedForArray = json_decode($ticket['raised_for'], true);

    if (is_array($raisedForArray) && count($raisedForArray) > 0) {
        // Sanitize and format IDs for use in SQL query
        $escapedIds = array_map(function ($id) use ($con) {
            return "'" . pg_escape_string($con, $id) . "'";
        }, $raisedForArray);

        $idList = implode(',', $escapedIds);

        // Query to fetch data from both tables separately
        $sqlMembers = "
            SELECT fullname AS name, associatenumber AS id
            FROM rssimyaccount_members
            WHERE associatenumber IN ($idList);
        ";

        $sqlStudents = "
            SELECT studentname AS name, student_id AS id
            FROM rssimyprofile_student
            WHERE student_id IN ($idList);
        ";

        // Execute the queries
        $resultMembers = pg_query($con, $sqlMembers);
        $resultStudents = pg_query($con, $sqlStudents);

        if ($resultMembers) {
            $members = pg_fetch_all($resultMembers);
        }

        if ($resultStudents) {
            $students = pg_fetch_all($resultStudents);
            // Merge student results into members array
            $members = array_merge($members, $students);
        }
    }
}

// Get the current action type for this ticket
$current_action = $ticket['action'] ?? '';

// Handle category update with AJAX
if (isset($_POST['category_update'])) {
    $category = isset($_POST['category']) ? $_POST['category'] : [];

    // Filter out empty values and trim whitespace
    $filtered_categories = array_filter($category, function ($cat) {
        return !empty(trim($cat));
    });

    // Remove duplicates and reindex array
    $filtered_categories = array_values(array_unique($filtered_categories));

    if (empty($filtered_categories)) {
        echo json_encode(['success' => false, 'message' => 'Please select at least one category']);
        exit;
    }

    // Proceed with the update
    $category_json = json_encode($filtered_categories, JSON_UNESCAPED_UNICODE);
    $result = pg_query_params($con, "
        UPDATE support_ticket 
        SET category = $1 
        WHERE ticket_id = $2
    ", array($category_json, $ticket_id));

    if ($result) {
        // CRITICAL: Fetch FRESH data from database after update
        $refresh_result = pg_query_params($con, "
            SELECT category 
            FROM support_ticket 
            WHERE ticket_id = $1
        ", array($ticket_id));

        if ($refresh_result) {
            $ticket['category'] = pg_fetch_result($refresh_result, 0, 'category');
        }

        echo json_encode(['success' => true, 'message' => 'Category updated successfully']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to update category. Please try again.']);
    }
    exit;
}
?>
<?php
/* ======================= Activity timeline (comments + status + assignment history) ======================= */
if (!function_exists('tk_text')) {
    /** Escaped text with clickable links and line breaks (comments, description) */
    function tk_text($text)
    {
        $safe = htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        $safe = preg_replace('~(https?://[^\s<]+)~i', '<a href="$1" target="_blank" rel="noopener">$1</a>', $safe);
        return nl2br($safe);
    }
    function tk_initials($name)
    {
        $parts = preg_split('/\s+/', trim((string)$name));
        $i = '';
        foreach ($parts as $p) if ($p !== '') $i .= mb_strtoupper(mb_substr($p, 0, 1));
        return mb_substr($i, 0, 2) ?: '?';
    }
    function tk_color($seed)
    {
        $h = hexdec(substr(md5((string)$seed), 0, 2)) * 360 / 255;
        return sprintf('hsl(%d,55%%,45%%)', (int)$h);
    }
    /** Round photo, or coloured initials when there is no photo / it fails to load */
    function tk_avatar($name, $photo, $seed, $size = 34)
    {
        $style = 'width:' . $size . 'px;height:' . $size . 'px;font-size:' . round($size * .36) . 'px;background:' . tk_color($seed);
        $out = '<span class="tk-av" style="' . $style . '">' . htmlspecialchars(tk_initials($name), ENT_QUOTES, 'UTF-8');
        if (!empty($photo)) $out .= '<img src="' . htmlspecialchars($photo, ENT_QUOTES, 'UTF-8') . '" alt="" loading="lazy" onerror="this.remove()">';
        return $out . '</span>';
    }
    function tk_ago($ts)
    {
        $d = time() - $ts;
        if ($d < 60) return 'just now';
        if ($d < 3600) return floor($d / 60) . ' min ago';
        if ($d < 86400) return floor($d / 3600) . ' hour' . (floor($d / 3600) == 1 ? '' : 's') . ' ago';
        if ($d < 172800) return 'Yesterday, ' . date('g:i A', $ts);
        if ($d < 7 * 86400) return floor($d / 86400) . ' days ago';
        return date('d M Y, g:i A', $ts);
    }
    function tk_duration($secs)
    {
        $secs = max(0, (int)$secs);
        $d = intdiv($secs, 86400);
        $h = intdiv($secs % 86400, 3600);
        $m = intdiv($secs % 3600, 60);
        if ($d > 0) return $d . 'd ' . $h . 'h';
        if ($h > 0) return $h . 'h ' . $m . 'm';
        return $m . 'm';
    }
    function tk_status_class($s)
    {
        return ['In Progress' => 'prog', 'Resolved' => 'res', 'Closed' => 'cl'][$s] ?? 'new';
    }
}

$events = [];
$currentStatus = $latest_status !== '' ? $latest_status : 'Open';
$assignee = null;
$assignedSince = null;
$statusSince = null;
$lastUpdate = null;
$categoryList = [];
if ($ticket) {
    $createdTs = strtotime($ticket['timestamp']);
    $lastUpdate = $createdTs;
    $events[] = ['type' => 'created', 'ts' => $createdTs, 'by' => $ticket['raised_by_name'] ?: $ticket['raised_by']];

    // status changes (each row compared with the one before; a new ticket starts as Open)
    $sr = pg_query_params($con, "SELECT s.status, s.updated_by, s.timestamp, m.fullname
        FROM support_ticket_status s LEFT JOIN rssimyaccount_members m ON m.associatenumber = s.updated_by
        WHERE s.ticket_id = $1 ORDER BY s.timestamp ASC", [$ticket_id]);
    $prev = 'Open';
    if ($sr) while ($s = pg_fetch_assoc($sr)) {
        $ts = strtotime($s['timestamp']);
        $lastUpdate = max($lastUpdate, $ts);
        if ($s['status'] !== $prev) {
            $events[] = ['type' => 'status', 'ts' => $ts, 'by' => $s['fullname'] ?: $s['updated_by'], 'from' => $prev, 'to' => $s['status'],
                'auto' => $s['updated_by'] === TK_SYSTEM_USER];
            $statusSince = $ts;
        }
        $prev = $s['status'];
    }

    // assignments (only when the assignee actually changes)
    $ar = pg_query_params($con, "SELECT a.assigned_to, a.assigned_by, a.timestamp, t.fullname AS to_name, t.photo AS to_photo, b.fullname AS by_name
        FROM support_ticket_assignment a
        LEFT JOIN rssimyaccount_members t ON t.associatenumber = a.assigned_to
        LEFT JOIN rssimyaccount_members b ON b.associatenumber = a.assigned_by
        WHERE a.ticket_id = $1 ORDER BY a.timestamp ASC", [$ticket_id]);
    $prevA = null;
    if ($ar) while ($a = pg_fetch_assoc($ar)) {
        $ts = strtotime($a['timestamp']);
        $lastUpdate = max($lastUpdate, $ts);
        if ($a['assigned_to'] !== $prevA) {
            $events[] = ['type' => 'assign', 'ts' => $ts, 'by' => $a['by_name'] ?: $a['assigned_by'], 'to' => $a['to_name'] ?: $a['assigned_to'],
                'to_id' => $a['assigned_to'], 'to_photo' => $a['to_photo'], 'reassign' => $prevA !== null];
            $assignedSince = $ts;
            $assignee = ['id' => $a['assigned_to'], 'name' => $a['to_name'] ?: $a['assigned_to'], 'photo' => $a['to_photo']];
        }
        $prevA = $a['assigned_to'];
    }

    foreach ($comments ?: [] as $c) {
        $ts = strtotime($c['timestamp']);
        $lastUpdate = max($lastUpdate, $ts);
        $events[] = ['type' => 'comment', 'ts' => $ts, 'c' => $c];
    }
    usort($events, fn($x, $y) => $y['ts'] <=> $x['ts']);

    $cat = json_decode((string)$ticket['category'], true);
    $categoryList = is_array($cat) ? array_values(array_filter($cat, 'strlen')) : array_filter([trim((string)$ticket['category'])], 'strlen');
}
$isDone = in_array($currentStatus, ['Resolved', 'Closed'], true);
$isClosed = $currentStatus === 'Closed';
// what the status menu offers from the current status: [new status, label, icon]
$transitions = [
    'Open'        => [['In Progress', 'Start progress', 'bi-play-circle'], ['Resolved', 'Resolve', 'bi-check2-circle'], ['Closed', 'Close', 'bi-x-circle']],
    'In Progress' => [['Resolved', 'Resolve', 'bi-check2-circle'], ['Closed', 'Close', 'bi-x-circle']],
    'Resolved'    => [['Closed', 'Close', 'bi-x-circle'], ['In Progress', 'Reopen', 'bi-arrow-counterclockwise']],
    'Closed'      => [['In Progress', 'Reopen', 'bi-arrow-counterclockwise']],
][$currentStatus] ?? [['In Progress', 'Start progress', 'bi-play-circle']];
$autoCloseOn = ($currentStatus === 'Resolved' && $statusSince) ? $statusSince + TK_AUTO_CLOSE_DAYS * 86400 : null;
$commentCount = count(array_filter($events, fn($e) => $e['type'] === 'comment'));
$historyCount = count($events) - $commentCount;
$flow = ['Open', 'In Progress', 'Resolved', 'Closed'];
$flowIdx = array_search($currentStatus, $flow, true);
if ($flowIdx === false) $flowIdx = 0;
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// create_ticket.php stores the subject and description HTML-escaped: decode once so they are not shown as &#039; etc.
$tkSubject = $ticket ? html_entity_decode((string)$ticket['short_description'], ENT_QUOTES, 'UTF-8') : '';
$tkDesc = $ticket ? html_entity_decode((string)$ticket['long_description'], ENT_QUOTES, 'UTF-8') : '';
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
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <!-- Include jQuery -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <!-- Include Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <style>
        :root { --tk-blue: #0052cc; --tk-text: #172b4d; --tk-sub: #5e6c84; --tk-line: #ebecf0; --tk-border: #dfe1e6; }
        .tk { color: var(--tk-text); }
        .tk-top { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .tk-find { position: relative; display: flex; align-items: center; width: 260px; height: 36px; background: #fff; border: 1px solid var(--tk-border); border-radius: 999px; padding: 0 10px 0 34px; transition: all .15s; box-shadow: 0 1px 2px rgba(9, 30, 66, .06); }
        .tk-find:focus-within { border-color: #4c9aff; box-shadow: 0 0 0 3px #deebff; width: 300px; }
        .tk-find > i { position: absolute; left: 13px; color: #7a869a; font-size: 14px; }
        .tk-find input { border: 0; outline: 0; background: transparent; flex: 1; min-width: 0; font-size: 13.5px; color: var(--tk-text); }
        .tk-find kbd { background: #f4f5f7; color: #7a869a; border: 1px solid var(--tk-border); border-radius: 4px; font-size: 10.5px; padding: 1px 5px; box-shadow: none; opacity: 0; transition: opacity .15s; }
        .tk-find:focus-within kbd { opacity: 1; }
        .tk-link { font-size: 13px; font-weight: 600; color: var(--tk-sub); text-decoration: none; }
        .tk-link:hover { color: var(--tk-blue); }
        .tk-new { border-radius: 8px; font-weight: 600; }
        .tk-card { background: #fff; border-radius: 12px; box-shadow: 0 1px 2px rgba(9, 30, 66, .12); }
        .tk-head { padding: 20px 24px 14px; }
        .tk-key { display: flex; gap: 8px; align-items: center; font-size: 13px; color: var(--tk-sub); flex-wrap: wrap; }
        .tk-key .ic { width: 20px; height: 20px; border-radius: 5px; background: #e5493a; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 12px; }
        .tk-title { font-size: 24px; font-weight: 600; margin: 8px 0 12px; display: flex; gap: 10px; align-items: flex-start; word-break: break-word; }
        .tk-pen { color: #97a0af; font-size: 15px; cursor: pointer; margin-top: 7px; }
        .tk-pen:hover { color: var(--tk-blue); }
        .tk-sec { padding: 4px 24px 22px; }
        .tk-sec h3 { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--tk-sub); margin: 16px 0 8px; font-weight: 700; }
        .tk-desc { line-height: 1.6; color: #253858; position: relative; word-break: break-word; }
        .tk-file { display: inline-flex; gap: 8px; align-items: center; border: 1px solid var(--tk-border); border-radius: 8px; padding: 7px 12px; margin-top: 10px; font-size: 13px; color: var(--tk-text); text-decoration: none; }
        .tk-file i { color: #de350b; font-size: 17px; }
        .tk-file:hover { background: #f4f5f7; color: var(--tk-blue); }
        .tk-tabs { display: flex; gap: 4px; border-bottom: 2px solid var(--tk-line); margin: 4px 0 16px; }
        .tk-tabs a { padding: 7px 12px; font-size: 13px; font-weight: 600; color: var(--tk-sub); text-decoration: none; margin-bottom: -2px; border-bottom: 2px solid transparent; }
        .tk-tabs a.on { color: var(--tk-blue); border-bottom-color: var(--tk-blue); }
        .tk-av { position: relative; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; color: #fff; font-weight: 700; flex-shrink: 0; overflow: hidden; }
        .tk-av img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .tk-composer { display: flex; gap: 10px; margin-bottom: 20px; }
        .tk-composer textarea { border-radius: 8px; }
        .tk-composer .tools { display: flex; flex-wrap: wrap; gap: 8px; justify-content: space-between; align-items: center; margin-top: 8px; font-size: 12px; color: #7a869a; }
        .tk-tl { position: relative; }
        .tk-tl::before { content: ""; position: absolute; left: 16px; top: 8px; bottom: 8px; width: 2px; background: var(--tk-line); }
        .tk-ev { position: relative; display: flex; gap: 12px; margin-bottom: 16px; }
        .tk-ev > .tk-av, .tk-dot { z-index: 1; }
        .tk-dot { width: 34px; height: 34px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: #fff; border: 2px solid var(--tk-border); color: var(--tk-sub); flex-shrink: 0; font-size: 15px; }
        .tk-dot.st { border-color: #4c9aff; color: var(--tk-blue); background: #deebff; }
        .tk-dot.as { border-color: #79e2f2; color: #00a3bf; background: #e6fcff; }
        .tk-dot.ok { border-color: #57d9a3; color: #00875a; background: #e3fcef; }
        .tk-ev .body { flex: 1; min-width: 0; padding-top: 6px; }
        .tk-ev .who { font-size: 13.5px; }
        .tk-ev .who b { font-weight: 600; }
        .tk-ev .when { color: #7a869a; font-size: 12px; margin-left: 6px; white-space: nowrap; }
        .tk-ev.comment .body { padding-top: 2px; }
        .tk-bubble { margin-top: 6px; background: #fff; border: 1px solid var(--tk-border); border-radius: 10px; padding: 10px 13px; line-height: 1.55; word-break: break-word; }
        .tk-meta { font-size: 12px; margin-top: 4px; }
        .tk-meta a { color: var(--tk-sub); margin-right: 12px; text-decoration: none; cursor: pointer; }
        .tk-meta a:hover { color: var(--tk-blue); }
        .tk-meta a.del:hover { color: #de350b; }
        .tk-loz { display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; border-radius: 3px; padding: 1px 6px; vertical-align: 1px; }
        .tk-loz.new { background: #dfe1e6; color: #42526e; }
        .tk-loz.prog { background: #deebff; color: #0747a6; }
        .tk-loz.res { background: #e3fcef; color: #006644; }
        .tk-loz.cl { background: #dfe1e6; color: #42526e; }
        .tk-arrow { color: #97a0af; margin: 0 4px; }
        .tk-side .block { padding: 16px 18px; border-bottom: 1px solid var(--tk-line); }
        .tk-side .block:last-child { border-bottom: 0; }
        .tk-side h4 { margin: 0 0 12px; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: var(--tk-sub); font-weight: 700; display: flex; justify-content: space-between; align-items: center; }
        .tk-side h4 a { text-transform: none; letter-spacing: 0; font-weight: 600; font-size: 12px; }
        .tk-row { display: grid; grid-template-columns: 110px 1fr; gap: 8px; padding: 6px 0; font-size: 13px; align-items: start; }
        .tk-row .k { color: var(--tk-sub); }
        .tk-row .v { word-break: break-word; }
        .tk-person { display: inline-flex; align-items: center; gap: 8px; }
        .tk-chip { display: inline-block; background: #f4f5f7; border: 1px solid var(--tk-border); border-radius: 4px; padding: 1px 7px; font-size: 12px; margin: 0 4px 4px 0; }
        .tk-sev-High, .tk-sev-Critical { color: #de350b; font-weight: 600; }
        .tk-sev-Medium { color: #ff8b00; font-weight: 600; }
        .tk-sev-Low { color: #00875a; font-weight: 600; }
        .tk-flow { display: flex; }
        .tk-flow .s { flex: 1; text-align: center; font-size: 11px; color: #7a869a; position: relative; }
        .tk-flow .s .c { width: 24px; height: 24px; border-radius: 50%; margin: 0 auto 5px; background: var(--tk-border); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 12px; position: relative; z-index: 1; }
        .tk-flow .s.done .c { background: #00875a; }
        .tk-flow .s.now .c { background: var(--tk-blue); box-shadow: 0 0 0 4px #deebff; }
        .tk-flow .s.now { color: var(--tk-blue); font-weight: 700; }
        .tk-flow .s:not(:last-child)::after { content: ""; position: absolute; top: 12px; left: 50%; width: 100%; height: 2px; background: var(--tk-border); }
        .tk-flow .s.done:not(:last-child)::after { background: #00875a; }
        .tk-count { display: flex; gap: 10px; margin-top: 10px; }
        .tk-count div { flex: 1; background: #f4f5f7; border-radius: 8px; padding: 8px 10px; }
        .tk-count b { display: block; font-size: 17px; }
        .tk-count span { font-size: 11px; color: var(--tk-sub); }
        .tk-empty { text-align: center; padding: 60px 20px; color: var(--tk-sub); }
        .tk-empty i { font-size: 40px; color: #c1c7d0; }
        @media (min-width: 992px) { .tk-side { position: sticky; top: 80px; } }
        .tk-statusbar { padding-bottom: 12px !important; }
        .tk-status-btn { border: 0; border-radius: 6px; padding: 7px 12px; font-size: 13px; font-weight: 700; text-transform: uppercase; display: inline-flex; align-items: center; gap: 8px; }
        .tk-status-btn.new, .tk-status-btn.cl { background: #dfe1e6; color: #42526e; }
        .tk-status-btn.prog { background: #deebff; color: #0747a6; }
        .tk-status-btn.res { background: #e3fcef; color: #006644; }
        .tk-status-btn:hover { filter: brightness(.96); }
        .tk-statusbar .dropdown-menu { min-width: 230px; font-size: 13.5px; }
        .tk-status-note { font-size: 12px; color: var(--tk-sub); margin-top: 8px; }
        .tk-editable { display: inline-flex; align-items: center; gap: 6px; border-radius: 6px; padding: 2px 6px; margin: -2px -6px; cursor: pointer; }
        .tk-editable:hover { background: #f4f5f7; }
        .tk-edit-ic { color: #97a0af; font-size: 12px; opacity: 0; }
        .tk-editable:hover .tk-edit-ic, .tk-editable:focus .tk-edit-ic { opacity: 1; }
        .tk-closed { display: flex; align-items: center; gap: 10px; background: #f4f5f7; border: 1px dashed #c1c7d0; border-radius: 10px; padding: 10px 14px; margin-bottom: 20px; font-size: 13.5px; color: #42526e; }
        .tk-closed > i { font-size: 18px; color: #7a869a; }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>
    <main id="main" class="main">

        <div class="pagetitle d-flex flex-wrap align-items-center gap-3">
            <div>
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="tk-top ms-auto">
                <form method="GET" class="tk-find" role="search">
                    <i class="bi bi-search"></i>
                    <input type="text" name="ticket_id" placeholder="Go to ticket ID" value="" aria-label="Go to ticket ID" required>
                    <kbd>Enter</kbd>
                </form>
                <a href="ticket_log.php" class="tk-link"><i class="bi bi-list-ul"></i> All tickets</a>
                <a href="create_ticket.php" class="btn btn-primary btn-sm tk-new"><i class="bi bi-plus-lg"></i> Create</a>
            </div>
        </div>

        <section class="section tk">
            <?php if (!$ticket_id): ?>
                <div class="tk-card tk-empty"><i class="bi bi-ticket-perforated"></i>
                    <div class="mt-2">Enter a ticket ID above to open the ticket.</div>
                </div>
            <?php elseif (!$ticket): ?>
                <div class="tk-card tk-empty"><i class="bi bi-search"></i>
                    <div class="mt-2">We could not find ticket <b><?= $h($ticket_id) ?></b>. It may not exist, or you may not have access to it.</div>
                </div>
            <?php else: ?>
                <div class="row g-4">
                    <!-- ================= Main ================= -->
                    <div class="col-lg-8">
                        <div class="tk-card">
                            <div class="tk-head">
                                <div class="tk-key">
                                    <span class="ic"><i class="bi bi-ticket-detailed"></i></span>
                                    <span><?= $h($ticket['ticket_id']) ?></span> &middot;
                                    <span>Raised <?= $h(tk_ago($createdTs)) ?> by <?= $h($ticket['raised_by_name']) ?></span>
                                    <span class="tk-loz <?= tk_status_class($currentStatus) ?> ms-1"><?= $h($currentStatus) ?></span>
                                </div>

                                <!-- Subject (editable by the person who raised it) -->
                                <div class="tk-title">
                                    <span id="subject-text"><?= $h($tkSubject) ?></span>
                                    <?php if ($ticket['raised_by'] == $associatenumber): ?>
                                        <i class="bi bi-pencil tk-pen" id="edit-subject" title="Edit subject"></i>
                                    <?php endif; ?>
                                </div>
                                <div id="subject-edit-container" class="d-none mb-3">
                                    <form id="subject-form" method="POST" action="payment-api.php" class="d-flex gap-2">
                                        <input type="hidden" name="form-type" value="short_description">
                                        <input type="hidden" name="ticket_id" value="<?= $h($ticket['ticket_id']) ?>">
                                        <input type="text" id="subject-input" class="form-control" name="value" value="<?= $h($tkSubject) ?>">
                                        <button type="submit" id="save-subject" class="btn btn-primary btn-sm">Save</button>
                                        <button type="button" class="btn btn-light btn-sm" data-cancel="subject">Cancel</button>
                                    </form>
                                </div>


                            </div>

                            <div class="tk-sec">
                                <h3>Description</h3>
                                <div class="tk-desc" id="description-container">
                                    <div id="description-text"><?= tk_text($tkDesc) ?>
                                        <?php if ($ticket['raised_by'] == $associatenumber): ?>
                                            <i class="bi bi-pencil tk-pen ms-1" id="edit-description" title="Edit description"></i>
                                        <?php endif; ?>
                                    </div>
                                    <div id="description-edit-container" class="d-none">
                                        <form id="description-form" method="POST" action="payment-api.php">
                                            <input type="hidden" name="form-type" value="long_description">
                                            <input type="hidden" name="ticket_id" value="<?= $h($ticket['ticket_id']) ?>">
                                            <textarea id="description-input" class="form-control mb-2" rows="4" name="value"><?= $h($tkDesc) ?></textarea>
                                            <button type="submit" id="save-description" class="btn btn-primary btn-sm">Save</button>
                                            <button type="button" class="btn btn-light btn-sm" data-cancel="description">Cancel</button>
                                        </form>
                                    </div>
                                </div>
                                <?php if (!empty($ticket['upload_file'])): ?>
                                    <a class="tk-file" href="<?= $h($ticket['upload_file']) ?>" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> View attachment</a>
                                <?php endif; ?>

                                <h3 style="margin-top:26px">Activity</h3>
                                <div class="tk-tabs" role="tablist">
                                    <a href="#" class="on" data-tk-filter="all">All</a>
                                    <a href="#" data-tk-filter="comment">Comments (<?= $commentCount ?>)</a>
                                    <a href="#" data-tk-filter="history">History (<?= $historyCount ?>)</a>
                                </div>

                                <?php if (!empty($comment_blocked)): ?>
                                    <div class="alert alert-warning py-2 small"><i class="bi bi-lock"></i> Your comment was not posted because this ticket is closed. Reopen it first.</div>
                                <?php endif; ?>
                                <?php if ($isClosed): ?>
                                    <div class="tk-closed">
                                        <i class="bi bi-lock"></i>
                                        <div class="flex-grow-1"><b>This ticket is closed.</b> Reopen it to add a comment.</div>
                                        <form method="POST"><input type="hidden" name="status" value="In Progress">
                                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-counterclockwise"></i> Reopen</button></form>
                                    </div>
                                <?php else: ?>
                                <!-- Add comment -->
                                <form method="POST" enctype="multipart/form-data" class="tk-composer" id="tk-comment-form">
                                    <?= tk_avatar($fullname ?? '', $photo ?? '', $associatenumber, 34) ?>
                                    <div class="flex-grow-1">
                                        <textarea class="form-control" id="comment" name="comment" rows="2" placeholder="Add a comment…" required></textarea>
                                        <div class="tools">
                                            <label class="mb-0" style="cursor:pointer"><i class="bi bi-paperclip"></i> <span id="tk-file-name">Attach a file</span>
                                                <input type="file" id="attachment" name="attachment" class="d-none"></label>
                                            <span class="d-flex align-items-center gap-2"><span class="d-none d-md-inline">Ctrl + Enter to post</span>
                                                <button type="submit" class="btn btn-primary btn-sm" id="tk-post">Post comment</button></span>
                                        </div>
                                    </div>
                                </form>
                                <?php endif; ?>

                                <div class="tk-tl" id="tk-timeline">
                                    <?php foreach ($events as $e): ?>
                                        <?php if ($e['type'] === 'comment'): $c = $e['c']; ?>
                                            <div class="tk-ev comment" data-kind="comment" id="comment-<?= (int)$c['comment_id'] ?>">
                                                <?= tk_avatar($c['commenter_name'], $c['commenter_photo'] ?? '', $c['commented_by'], 34) ?>
                                                <div class="body">
                                                    <div class="who"><b><?= $h($c['commenter_name'] ?: $c['commented_by']) ?></b>
                                                        <span class="when" title="<?= $h(date('d/m/Y h:i A', $e['ts'])) ?>"><?= $h(tk_ago($e['ts'])) ?><?= in_array($c['edit_flag'], [true, 't', 'true', '1', 1], true) ? ' · edited' : '' ?></span></div>
                                                    <div class="tk-bubble">
                                                        <div id="comment-text-<?= (int)$c['comment_id'] ?>"><?= tk_text($c['comment']) ?></div>
                                                        <?php if (!empty($c['attachment'])): ?>
                                                            <a class="tk-file" href="<?= $h($c['attachment']) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark"></i> <?= $h($c['attachment_name'] ?: 'Attachment') ?></a>
                                                        <?php endif; ?>
                                                        <?php if ($c['commented_by'] == $associatenumber): ?>
                                                            <form id="comment-edit-form-<?= (int)$c['comment_id'] ?>" method="POST" action="payment-api.php">
                                                                <input type="hidden" name="form-type" value="comment_edit">
                                                                <input type="hidden" name="comment_id" value="<?= (int)$c['comment_id'] ?>">
                                                                <div id="edit-container-<?= (int)$c['comment_id'] ?>" class="d-none">
                                                                    <textarea class="form-control" id="comment-input-<?= (int)$c['comment_id'] ?>" name="comment"><?= $h(trim($c['comment'])) ?></textarea>
                                                                    <button type="button" class="btn btn-sm btn-primary mt-2" onclick="saveCommentEdit(<?= (int)$c['comment_id'] ?>)">Save</button>
                                                                    <button type="button" class="btn btn-sm btn-light mt-2" onclick="cancelEdit(<?= (int)$c['comment_id'] ?>)">Cancel</button>
                                                                </div>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php if ($c['commented_by'] == $associatenumber && !$isClosed): ?>
                                                        <div class="tk-meta"><a onclick="editComment(<?= (int)$c['comment_id'] ?>)">Edit</a><a class="del" onclick="deleteComment(<?= (int)$c['comment_id'] ?>)">Delete</a></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php elseif ($e['type'] === 'status'): ?>
                                            <div class="tk-ev" data-kind="history">
                                                <span class="tk-dot <?= in_array($e['to'], ['Resolved', 'Closed'], true) ? 'ok' : 'st' ?>"><i class="bi <?= in_array($e['to'], ['Resolved', 'Closed'], true) ? 'bi-check2-circle' : 'bi-arrow-repeat' ?>"></i></span>
                                                <div class="body"><div class="who"><?= !empty($e['auto']) ? '<b>Closed automatically</b> (not closed within ' . TK_AUTO_CLOSE_DAYS . ' days of being resolved)' : '<b>' . $h($e['by']) . '</b> changed the status' ?>
                                                    <span class="tk-loz <?= tk_status_class($e['from']) ?>"><?= $h($e['from']) ?></span><span class="tk-arrow">&rarr;</span><span class="tk-loz <?= tk_status_class($e['to']) ?>"><?= $h($e['to']) ?></span>
                                                    <span class="when" title="<?= $h(date('d/m/Y h:i A', $e['ts'])) ?>"><?= $h(tk_ago($e['ts'])) ?></span></div></div>
                                            </div>
                                        <?php elseif ($e['type'] === 'assign'): ?>
                                            <div class="tk-ev" data-kind="history">
                                                <span class="tk-dot as"><i class="bi bi-person-check"></i></span>
                                                <div class="body"><div class="who"><b><?= $h($e['by']) ?></b> <?= $e['reassign'] ? 'reassigned' : 'assigned' ?> the ticket to
                                                    <span class="tk-person"><?= tk_avatar($e['to'], $e['to_photo'], $e['to_id'], 22) ?><b><?= $h($e['to']) ?></b></span>
                                                    <span class="when" title="<?= $h(date('d/m/Y h:i A', $e['ts'])) ?>"><?= $h(tk_ago($e['ts'])) ?></span></div></div>
                                            </div>
                                        <?php else: ?>
                                            <div class="tk-ev" data-kind="history">
                                                <span class="tk-dot"><i class="bi bi-plus-lg"></i></span>
                                                <div class="body"><div class="who"><b><?= $h($e['by']) ?></b> raised this ticket
                                                    <span class="when"><?= $h(date('d M Y, g:i A', $e['ts'])) ?></span></div></div>
                                            </div>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ================= Side panel ================= -->
                    <div class="col-lg-4">
                        <div class="tk-card tk-side">
                            <div class="block tk-statusbar">
                                <div class="dropdown">
                                    <button type="button" class="tk-status-btn <?= tk_status_class($currentStatus) ?>" data-bs-toggle="dropdown" aria-expanded="false">
                                        <?= $h($currentStatus) ?> <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu shadow-sm">
                                        <?php foreach ($transitions as [$to, $label, $icon]): ?>
                                            <li>
                                                <form method="POST">
                                                    <input type="hidden" name="status" value="<?= $h($to) ?>">
                                                    <button type="submit" class="dropdown-item d-flex align-items-center gap-2"><i class="bi <?= $icon ?>"></i> <?= $h($label) ?>
                                                        <span class="tk-loz <?= tk_status_class($to) ?> ms-auto"><?= $h($to) ?></span></button>
                                                </form>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <?php if ($autoCloseOn): ?>
                                    <div class="tk-status-note"><i class="bi bi-hourglass-split"></i> Closes automatically on <?= $h(date('d M Y', $autoCloseOn)) ?> unless reopened.</div>
                                <?php elseif ($isClosed): ?>
                                    <div class="tk-status-note"><i class="bi bi-lock"></i> Closed tickets can't be commented on. Reopen to continue.</div>
                                <?php endif; ?>
                            </div>
                            <div class="block">
                                <h4>Workflow</h4>
                                <div class="tk-flow">
                                    <?php foreach ($flow as $i => $st): $cls = $i < $flowIdx ? 'done' : ($i === $flowIdx ? ($isDone ? 'done' : 'now') : ''); ?>
                                        <div class="s <?= $cls ?>"><div class="c"><?= $cls === 'done' ? '<i class="bi bi-check"></i>' : $i + 1 ?></div><?= $h($st) ?></div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="block">
                                <h4>Details <a href="#" data-bs-toggle="modal" data-bs-target="#categoryModal"><i class="bi bi-tags"></i> Update category</a></h4>
                                <div class="tk-row"><span class="k">Assignee</span>
                                    <span class="v">
                                        <span class="tk-editable" id="tk-assignee-view" role="button" tabindex="0" title="Change assignee">
                                            <?php if ($assignee): ?><span class="tk-person"><?= tk_avatar($assignee['name'], $assignee['photo'], $assignee['id'], 24) ?><?= $h($assignee['name']) ?></span><?php else: ?><span class="text-muted">Unassigned</span><?php endif; ?>
                                            <i class="bi bi-pencil tk-edit-ic"></i>
                                        </span>
                                        <form method="POST" id="tk-assignee-form" class="d-none">
                                            <select id="assigned_to" name="assigned_to" class="form-select form-select-sm" required>
                                                <?php if ($assignee): ?><option value="<?= $h($assignee['id']) ?>" selected><?= $h($assignee['name']) ?> (<?= $h($assignee['id']) ?>)</option><?php endif; ?>
                                            </select>
                                            <div class="d-flex gap-1 mt-1">
                                                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check2"></i></button>
                                                <button type="button" class="btn btn-light btn-sm border" id="tk-assignee-cancel"><i class="bi bi-x"></i></button>
                                            </div>
                                        </form>
                                    </span></div>
                                <div class="tk-row"><span class="k">Reporter</span><span class="v"><span class="tk-person"><?= tk_avatar($ticket['raised_by_name'], $ticket['raised_by_photo'], $ticket['raised_by'], 24) ?><?= $h($ticket['raised_by_name'] ?: $ticket['raised_by']) ?></span></span></div>
                                <div class="tk-row"><span class="k">Concerned</span><span class="v">
                                        <?php if ($members): foreach ($members as $m): ?><div><?= $h($m['name']) ?> (<?= $h($m['id']) ?>)</div><?php endforeach;
                                        else: ?><span class="text-muted">None</span><?php endif; ?></span></div>
                                <div class="tk-row"><span class="k">Action</span><span class="v"><?= $h($ticket['action'] ?: '-') ?></span></div>
                                <div class="tk-row"><span class="k">Severity</span><span class="v tk-sev-<?= $h(preg_replace('/\W/', '', (string)$ticket['severity'])) ?>"><i class="bi bi-flag-fill"></i> <?= $h($ticket['severity'] ?: '-') ?></span></div>
                                <div class="tk-row"><span class="k">Category</span><span class="v"><?php foreach ($categoryList as $cat): ?><span class="tk-chip"><?= $h($cat) ?></span><?php endforeach; ?><?= $categoryList ? '' : '<span class="text-muted">-</span>' ?></span></div>
                            </div>
                            <div class="block">
                                <h4>Reporter contact</h4>
                                <div class="tk-row"><span class="k">Phone</span><span class="v"><?= !empty($ticket['raised_by_contact']) ? '<a href="tel:' . $h($ticket['raised_by_contact']) . '">' . $h($ticket['raised_by_contact']) . '</a>' : '-' ?></span></div>
                                <div class="tk-row"><span class="k">Email</span><span class="v"><?= !empty($ticket['raised_by_email']) ? '<a href="mailto:' . $h($ticket['raised_by_email']) . '">' . $h($ticket['raised_by_email']) . '</a>' : '-' ?></span></div>
                            </div>
                            <div class="block">
                                <h4>Dates</h4>
                                <div class="tk-row"><span class="k">Created</span><span class="v"><?= $h(date('d M Y, g:i A', $createdTs)) ?></span></div>
                                <div class="tk-row"><span class="k">Updated</span><span class="v"><?= $h(date('d M Y, g:i A', $lastUpdate)) ?></span></div>
                                <div class="tk-count">
                                    <?php if ($isDone): ?>
                                        <div title="From raised to <?= $h(strtolower($currentStatus)) ?>"><b><?= $h(tk_duration(($statusSince ?: time()) - $createdTs)) ?></b><span><?= $h($currentStatus) ?> in</span></div>
                                    <?php else: ?>
                                        <div title="Since the ticket was raised"><b><?= $h(tk_duration(time() - $createdTs)) ?></b><span>Open for</span></div>
                                        <?php if ($assignedSince): ?>
                                            <div title="Since it was assigned to <?= $h($assignee['name'] ?? '') ?>"><b><?= $h(tk_duration(time() - $assignedSince)) ?></b><span>With current assignee</span></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Modal for updating category (unchanged behaviour) -->
                <div class="modal fade" id="categoryModal" tabindex="-1" aria-labelledby="categoryModalLabel" aria-hidden="true">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="categoryModalLabel">Update Category</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <form method="POST" id="categoryForm">
                                    <input type="hidden" name="category_update" value="1">
                                    <input type="hidden" name="ticket_id" value="<?= $h($ticket_id) ?>">
                                    <div class="mb-3">
                                        <label class="form-label">Current Action</label>
                                        <input type="text" class="form-control" value="<?= $h($current_action) ?>" readonly>
                                        <div class="form-text">Categories are filtered based on the selected action</div>
                                    </div>
                                    <div class="mb-3">
                                        <label for="category" class="form-label">Category</label>
                                        <select id="category" name="category[]" class="form-control" multiple="multiple" style="width:100%" disabled>
                                            <option value="">Loading categories...</option>
                                        </select>
                                        <div class="d-none mt-2" id="categoryLoading">
                                            <div class="d-flex align-items-center">
                                                <div class="spinner-border spinner-border-sm text-secondary me-2" role="status"><span class="visually-hidden">Loading...</span></div>
                                                <span class="small text-muted">Loading categories...</span>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                <button type="submit" form="categoryForm" class="btn btn-primary" id="updateCategoryBtn" disabled>Update</button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>

    </main><!-- End #main -->

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/text-refiner.js?v=1.2.0"></script>

    <script>
        // Activity tabs, comment shortcuts and edit toggles
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('[data-tk-filter]').forEach(function(tab) {
                tab.addEventListener('click', function(e) {
                    e.preventDefault();
                    document.querySelectorAll('[data-tk-filter]').forEach(t => t.classList.toggle('on', t === tab));
                    const f = tab.dataset.tkFilter;
                    document.querySelectorAll('#tk-timeline .tk-ev').forEach(function(ev) {
                        ev.style.display = (f === 'all' || ev.dataset.kind === f) ? '' : 'none';
                    });
                });
            });
            const form = document.getElementById('tk-comment-form');
            if (form) {
                const ta = document.getElementById('comment');
                ta.addEventListener('keydown', function(e) {
                    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && ta.value.trim()) { e.preventDefault(); form.requestSubmit(); }
                });
                document.getElementById('attachment').addEventListener('change', function() {
                    document.getElementById('tk-file-name').textContent = this.files.length ? this.files[0].name : 'Attach a file';
                });
                form.addEventListener('submit', function() {
                    const b = document.getElementById('tk-post');
                    b.disabled = true;
                    b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Posting...';
                });
            }
            const toggle = (show, hide) => { document.getElementById(show).classList.remove('d-none'); document.getElementById(hide).classList.add('d-none'); };
            const es = document.getElementById('edit-subject'), ed = document.getElementById('edit-description');
            if (es) es.addEventListener('click', () => toggle('subject-edit-container', 'subject-text') || es.classList.add('d-none'));
            if (ed) ed.addEventListener('click', () => toggle('description-edit-container', 'description-text'));
            document.querySelectorAll('[data-cancel]').forEach(function(b) {
                b.addEventListener('click', function() {
                    if (b.dataset.cancel === 'subject') { toggle('subject-text', 'subject-edit-container'); es && es.classList.remove('d-none'); }
                    else toggle('description-text', 'description-edit-container');
                });
            });
        });
    </script>
    <script>
        $(document).ready(function() {
            const currentAction = <?= json_encode((string)$current_action) ?>;

            // Initialize Select2 when modal is shown
            $('#categoryModal').on('shown.bs.modal', function() {
                initializeCategorySelect2();
                loadCategoriesForAction(currentAction);
            });

            // Reset button state when modal is hidden
            $('#categoryModal').on('hidden.bs.modal', function() {
                resetButtonState();
            });

            function initializeCategorySelect2() {
                $('#category').select2({
                    dropdownParent: $('#categoryModal'),
                    placeholder: "Select a category...",
                    allowClear: true,
                    width: '100%'
                }).on('change', function() {
                    validateCategorySelection();
                });
            }

            function loadCategoriesForAction(action) {
                const $categorySelect = $('#category');
                const $categoryLoading = $('#categoryLoading');
                const $updateBtn = $('#updateCategoryBtn');

                $categorySelect.empty().prop('disabled', true);
                $categorySelect.trigger('change');
                $categoryLoading.removeClass('d-none');
                $updateBtn.prop('disabled', true);

                if (!action) {
                    $categorySelect.prop('disabled', true);
                    $categoryLoading.addClass('d-none');
                    return;
                }

                $.ajax({
                    url: 'get_categories.php',
                    type: 'GET',
                    data: {
                        action: action,
                        ticket_id: <?= json_encode((string)$ticket_id) ?>
                    },
                    dataType: 'json',
                    success: function(response) {
                        $categorySelect.empty();
                        if (response.categories && response.categories.length > 0) {
                            response.categories.forEach(function(category) {
                                $categorySelect.append($('<option>', { value: category, text: category }));
                            });
                            $categorySelect.prop('disabled', false);
                            if (response.current_categories && response.current_categories.length > 0) {
                                $('#category').val(null).trigger('change');
                                setTimeout(function() {
                                    $('#category').val(response.current_categories).trigger('change');
                                }, 100);
                            }
                        } else {
                            $categorySelect.append('<option value="" disabled>No categories available</option>');
                            $categorySelect.prop('disabled', true);
                        }
                        $categoryLoading.addClass('d-none');
                        $categorySelect.trigger('change');
                        validateCategorySelection();
                    },
                    error: function(xhr, status, error) {
                        console.error('Failed to load categories:', error);
                        $categorySelect.empty();
                        $categorySelect.prop('disabled', true);
                        $categoryLoading.addClass('d-none');
                        $categorySelect.trigger('change');
                        alert('Failed to load categories. Please try again.');
                    }
                });
            }

            function validateCategorySelection() {
                const selected = $('#category').val();
                const filtered = selected ? selected.filter(c => c !== "" && c !== null && c !== undefined) : [];
                $('#updateCategoryBtn').prop('disabled', filtered.length === 0);
            }

            function resetButtonState() {
                $('#updateCategoryBtn').prop('disabled', true).html('Update');
            }

            $('#categoryForm').on('submit', function(e) {
                e.preventDefault();
                const selected = $('#category').val();
                const filtered = selected ? selected.filter(c => c !== "" && c !== null && c !== undefined) : [];
                if (filtered.length === 0) {
                    alert('Please select at least one category');
                    return false;
                }
                const $btn = $('#updateCategoryBtn');
                $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status"></span> Updating...');
                $.ajax({
                    url: window.location.href,
                    type: 'POST',
                    data: $(this).serialize(),
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            alert(response.message);
                            location.reload();   // show the new categories in the Details panel
                        } else {
                            alert(response.message);
                            resetButtonState();
                        }
                    },
                    error: function(xhr, status, error) {
                        console.error('AJAX Error:', error);
                        alert('An error occurred while updating category. Please try again.');
                        resetButtonState();
                    }
                });
            });
        });
    </script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            ['subject-form', 'description-form'].forEach(function(id) {
                const f = document.getElementById(id);
                if (!f) return;
                f.addEventListener('submit', function(event) {
                    event.preventDefault();
                    const xhr = new XMLHttpRequest();
                    xhr.open("POST", "payment-api.php", true);
                    xhr.onreadystatechange = function() {
                        if (xhr.readyState === 4 && xhr.status === 200) {
                            let response = {};
                            try { response = JSON.parse(xhr.responseText); } catch (e) {}
                            if (response.success) {
                                alert("Data has been successfully updated!");
                                location.reload();
                            } else {
                                alert(response.message || "Update failed. Please try again.");
                            }
                        }
                    };
                    xhr.send(new FormData(f));
                });
            });
        });
    </script>
    <script>
        function editComment(commentId) {
            document.getElementById("comment-text-" + commentId).classList.add("d-none");
            document.getElementById("edit-container-" + commentId).classList.remove("d-none");
        }

        function cancelEdit(commentId) {
            document.getElementById("comment-text-" + commentId).classList.remove("d-none");
            document.getElementById("edit-container-" + commentId).classList.add("d-none");
        }

        function saveCommentEdit(commentId) {
            const formData = new FormData();
            formData.append('form-type', 'comment_edit');
            formData.append('comment_id', commentId);
            formData.append('comment', document.getElementById("comment-input-" + commentId).value);
            fetch('payment-api.php', { method: 'POST', body: formData })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert("Comment updated successfully.");
                        location.reload();
                    } else {
                        alert(data.message || "Failed to update comment.");
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert("An error occurred while updating the comment.");
                });
        }

        function deleteComment(commentId) {
            if (!confirm('Delete this comment?')) return;
            const formData = new FormData();
            formData.append('form-type', 'comment_delete');
            formData.append('comment_id', commentId);
            fetch('payment-api.php', { method: 'POST', body: formData })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert("Comment deleted successfully.");
                        location.reload();
                    } else {
                        alert("Failed to delete comment.");
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert("An error occurred while deleting the comment.");
                });
        }
    </script>
    <script>
        $(document).ready(function() {
            $('#assigned_to').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return { q: params.term, isActive: true };
                    },
                    processResults: function(data) {
                        return { results: data.results };
                    },
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Search associate',
                allowClear: true,
                width: '100%'
            });
            // Assignee: click to change, like JIRA
            const view = document.getElementById('tk-assignee-view'), form = document.getElementById('tk-assignee-form');
            if (view && form) {
                const open = () => { view.classList.add('d-none'); form.classList.remove('d-none'); $('#assigned_to').select2('open'); };
                view.addEventListener('click', open);
                view.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
                document.getElementById('tk-assignee-cancel').addEventListener('click', () => { form.classList.add('d-none'); view.classList.remove('d-none'); });
            }
        });
    </script>
</body>

</html>
