<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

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

// Handle filtering
$filter_ticket_id = isset($_POST['ticket_id']) ? $_POST['ticket_id'] : '';
$filter_type = isset($_POST['type']) ? $_POST['type'] : '';
$filter_category = isset($_POST['category']) ? $_POST['category'] : '';
$filter_concerned_individual = isset($_POST['concerned_individual']) ? $_POST['concerned_individual'] : '';
$filter_raised_by = isset($_POST['raised_by']) ? $_POST['raised_by'] : '';
$filter_assigned_to = isset($_POST['assigned_to']) ? $_POST['assigned_to'] : '';
$filter_status = isset($_POST['status']) ? $_POST['status'] : [];
$filter_academic_year = isset($_POST['academic_year']) ? $_POST['academic_year'] : '';

// Parse academic year to get start and end dates
if ($filter_academic_year) {
    list($start_year, $end_year) = explode('-', $filter_academic_year);
    $academic_year_start = $start_year . '-04-01';
    $academic_year_end = $end_year . '-03-31';
} else {
    // Default to current academic year if not set
    $current_year = date('Y');
    $current_month = date('n');

    if ($current_month < 4) {
        $academic_year_start = ($current_year - 1) . '-04-01';
        $academic_year_end = $current_year . '-03-31';
        $filter_academic_year = ($current_year - 1) . '-' . $current_year;
    } else {
        $academic_year_start = $current_year . '-04-01';
        $academic_year_end = ($current_year + 1) . '-03-31';
        $filter_academic_year = $current_year . '-' . ($current_year + 1);
    }
}

// Check if the form is submitted by checking if any filter was applied
$form_submitted = !empty($_POST) && (
    $filter_ticket_id ||
    $filter_type ||
    $filter_category ||
    $filter_concerned_individual ||
    $filter_raised_by ||
    $filter_assigned_to ||
    !empty($filter_status) ||
    !empty($_POST['show_all']) ||
    (isset($_POST['academic_year']) && $_POST['academic_year'] != $filter_academic_year)
);

// Set the filter for the query - show Open and In Progress only when no status is selected
if (empty($filter_status) && !$form_submitted) {
    // First load - no filters applied, show only Open and In Progress
    $filter_status_for_query = ['Open', 'In Progress'];
} else if (empty($filter_status) && $form_submitted) {
    // Form was submitted but no status selected - show all statuses
    $filter_status_for_query = [];
} else {
    // Statuses were explicitly selected
    $filter_status_for_query = $filter_status;
}

// Get unique values for filter dropdowns
$type_query = "SELECT DISTINCT action FROM support_ticket WHERE action IS NOT NULL ORDER BY action";
$type_result = pg_query($con, $type_query);
$types = pg_fetch_all($type_result);

$category_query = "SELECT DISTINCT category FROM support_ticket WHERE category IS NOT NULL ORDER BY category";
$category_result = pg_query($con, $category_query);
$categories = pg_fetch_all($category_result);

// Base query
$query = "
    SELECT 
        t.ticket_id,
        t.short_description,
        t.severity,
        t.raised_by,
        t.raised_for,
        t.action,
        t.category,
        t.timestamp AS ticket_timestamp,
        COALESCE(a.assigned_to, '') AS assigned_to,
        COALESCE(a.timestamp, NULL) AS latest_assignment_timestamp,
        COALESCE(s.status, 'Open') AS latest_status_description,
        COALESCE(s.timestamp, NULL) AS latest_status_timestamp,
        m1.fullname AS raised_by_name,
        m2.fullname AS assigned_to_name
    FROM support_ticket t
    LEFT JOIN (
        SELECT ticket_id, assigned_to, timestamp
        FROM support_ticket_assignment
        WHERE (ticket_id, timestamp) IN (
            SELECT ticket_id, MAX(timestamp)
            FROM support_ticket_assignment
            GROUP BY ticket_id
        )
    ) a ON t.ticket_id = a.ticket_id
    LEFT JOIN (
        SELECT ticket_id, status, timestamp
        FROM support_ticket_status
        WHERE (ticket_id, timestamp) IN (
            SELECT ticket_id, MAX(timestamp)
            FROM support_ticket_status
            GROUP BY ticket_id
        )
    ) s ON t.ticket_id = s.ticket_id
    LEFT JOIN rssimyaccount_members m1 ON t.raised_by = m1.associatenumber
    LEFT JOIN rssimyaccount_members m2 ON a.assigned_to = m2.associatenumber
    WHERE 1=1
";

// Apply academic year filter
$query .= " AND t.timestamp >= '" . pg_escape_string($con, $academic_year_start) . "' 
            AND t.timestamp <= '" . pg_escape_string($con, $academic_year_end) . " 23:59:59'";

// Apply role-based filtering
if ($role !== 'Admin') {
    $query .= " AND (
                    t.raised_by = '" . pg_escape_string($con, $associatenumber) . "' 
                    OR EXISTS (
                        SELECT 1
                        FROM support_ticket_assignment sa
                        WHERE sa.ticket_id = t.ticket_id
                        AND sa.assigned_to = '" . pg_escape_string($con, $associatenumber) . "'
                    )
                )";
}

// Apply ticket ID filter
if ($filter_ticket_id) {
    $query .= " AND t.ticket_id = '" . pg_escape_string($con, $filter_ticket_id) . "'";
}

// Apply type filter
if ($filter_type) {
    $query .= " AND t.action = '" . pg_escape_string($con, $filter_type) . "'";
}

// Apply category filter
if ($filter_category) {
    $escaped_value = pg_escape_string($con, $filter_category);
    $query .= " AND t.category::jsonb ? '" . $escaped_value . "'";
}

// Apply concerned individual filter
if ($filter_concerned_individual) {
    $escaped_value = pg_escape_string($con, $filter_concerned_individual);
    $query .= " AND t.raised_for::jsonb ? '" . $escaped_value . "'";
}

// Apply raised by filter
if ($filter_raised_by) {
    $query .= " AND t.raised_by = '" . pg_escape_string($con, $filter_raised_by) . "'";
}

// Apply assigned to filter
if ($filter_assigned_to) {
    $query .= " AND a.assigned_to = '" . pg_escape_string($con, $filter_assigned_to) . "'";
}

// Apply multi-select status filter only if we have statuses to filter by
if (!empty($filter_status_for_query)) {
    $escapedStatuses = array_map(function ($status) use ($con) {
        return "'" . pg_escape_string($con, $status) . "'";
    }, $filter_status_for_query);

    $query .= " AND COALESCE(s.status, 'Open') IN (" . implode(", ", $escapedStatuses) . ")";
}

// Order by ticket timestamp in descending order
$query .= " ORDER BY ticket_timestamp DESC";

// Execute the query
$result = pg_query($con, $query);
if (!$result) {
    echo "An error occurred.\n";
    exit;
}

// Fetch all results
$resultArr = pg_fetch_all($result);

// Dashboard metrics - always calculate for the current academic year without status filtering
$metrics_query = "
    SELECT 
        COUNT(*) as total_tickets,
        SUM(CASE WHEN COALESCE(s.status, 'Open') = 'Open' THEN 1 ELSE 0 END) as open_tickets,
        SUM(CASE WHEN s.status = 'In Progress' THEN 1 ELSE 0 END) as inprogress_tickets,
        SUM(CASE WHEN s.status IN ('Closed', 'Resolved') THEN 1 ELSE 0 END) as closed_tickets,
        AVG(CASE WHEN s.status IN ('Closed', 'Resolved') THEN 
            EXTRACT(EPOCH FROM (s.timestamp - t.timestamp)) / 3600 
        END) as avg_hours_to_resolve
    FROM support_ticket t
    LEFT JOIN (
        SELECT ticket_id, status, timestamp
        FROM support_ticket_status
        WHERE (ticket_id, timestamp) IN (
            SELECT ticket_id, MAX(timestamp)
            FROM support_ticket_status
            GROUP BY ticket_id
        )
    ) s ON t.ticket_id = s.ticket_id
    WHERE 1=1
";

// Apply academic year filter to metrics too
$metrics_query .= " AND t.timestamp >= '" . pg_escape_string($con, $academic_year_start) . "' 
                    AND t.timestamp <= '" . pg_escape_string($con, $academic_year_end) . " 23:59:59'";

// Apply role-based filtering to metrics too
if ($role !== 'Admin') {
    $metrics_query .= " AND (
                    t.raised_by = '" . pg_escape_string($con, $associatenumber) . "' 
                    OR EXISTS (
                        SELECT 1
                        FROM support_ticket_assignment sa
                        WHERE sa.ticket_id = t.ticket_id
                        AND sa.assigned_to = '" . pg_escape_string($con, $associatenumber) . "'
                    )
                )";
}

$metrics_result = pg_query($con, $metrics_query);
$metrics = pg_fetch_assoc($metrics_result);

/*
 * Resolution time, shown as the TYPICAL time (median): half of the resolved tickets were sorted out faster than this.
 * For each ticket that is Resolved or Closed now: time from when it was raised to when it was FIRST marked Resolved or Closed
 * (later status updates, e.g. Resolved -> Closed, don't count). Same year and visibility rules as the cards above.
 */
$res_query = "
    WITH done AS (
        SELECT ticket_id, MIN(timestamp) AS done_at FROM support_ticket_status
        WHERE status IN ('Resolved', 'Closed') GROUP BY ticket_id
    ), latest AS (
        SELECT DISTINCT ON (ticket_id) ticket_id, status FROM support_ticket_status ORDER BY ticket_id, timestamp DESC
    )
    SELECT COUNT(*) AS n,
           percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (d.done_at - t.timestamp))) AS median_sec,
           percentile_cont(0.9) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (d.done_at - t.timestamp))) AS p90_sec,
           SUM(CASE WHEN d.done_at - t.timestamp <= INTERVAL '2 days' THEN 1 ELSE 0 END) AS within_2d
    FROM support_ticket t
    JOIN done d ON d.ticket_id = t.ticket_id
    JOIN latest l ON l.ticket_id = t.ticket_id AND l.status IN ('Resolved', 'Closed')
    WHERE d.done_at >= t.timestamp
      AND t.timestamp >= '" . pg_escape_string($con, $academic_year_start) . "'
      AND t.timestamp <= '" . pg_escape_string($con, $academic_year_end) . " 23:59:59'";
if ($role !== 'Admin') {
    $me = pg_escape_string($con, $associatenumber);
    $res_query .= " AND (t.raised_by = '$me' OR EXISTS (SELECT 1 FROM support_ticket_assignment sa WHERE sa.ticket_id = t.ticket_id AND sa.assigned_to = '$me'))";
}
$res_result = @pg_query($con, $res_query);
$resolution = $res_result ? pg_fetch_assoc($res_result) : ['n' => 0];

/** 3 hrs / 2.5 days / 40 min */
function tl_human($sec)
{
    if ($sec === null || $sec === '') return 'N/A';
    $sec = (float)$sec;
    if ($sec < 3600) return max(1, round($sec / 60)) . ' min';
    if ($sec < 48 * 3600) return rtrim(rtrim(number_format($sec / 3600, 1), '0'), '.') . ' hrs';
    return rtrim(rtrim(number_format($sec / 86400, 1), '0'), '.') . ' days';
}
?>
<?php
// Collect all unique selected associate numbers
$selected_associates = array_filter([
    $filter_concerned_individual,
    $filter_raised_by,
    $filter_assigned_to
]);

$selected_associates = array_unique($selected_associates);
$members_data = [];

if (count($selected_associates) > 0) {
    $params = array_values($selected_associates);
    $placeholders = [];
    foreach ($params as $i => $param) {
        $placeholders[] = '$' . ($i + 1);
    }
    $in_clause = implode(',', $placeholders);

    $query = "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber IN ($in_clause)";
    $result = pg_query_params($con, $query, $params);

    if ($result && pg_num_rows($result) > 0) {
        while ($row = pg_fetch_assoc($result)) {
            $members_data[$row['associatenumber']] = $row['fullname'];
        }
    }
}
?>

<?php
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$dec = fn($v) => html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');   // subjects are stored HTML-escaped
$tlInitials = function ($name) {
    $i = '';
    foreach (preg_split('/\s+/', trim((string)$name)) as $p) if ($p !== '') $i .= mb_strtoupper(mb_substr($p, 0, 1));
    return mb_substr($i, 0, 2) ?: '?';
};
$tlColor = fn($seed) => sprintf('hsl(%d,55%%,45%%)', (int)(hexdec(substr(md5((string)$seed), 0, 2)) * 360 / 255));
$tlAgo = function ($ts) {
    $d = time() - $ts;
    if ($d < 3600) return max(1, floor($d / 60)) . ' min ago';
    if ($d < 86400) return floor($d / 3600) . ' hrs ago';
    if ($d < 30 * 86400) return floor($d / 86400) . ' days ago';
    return date('d M Y', $ts);
};
$statusClass = ['Open' => 'new', 'In Progress' => 'prog', 'Resolved' => 'res', 'Closed' => 'cl'];
$typeLabel = ['support_ticket' => 'Support', 'incident' => 'Incident', 'memo' => 'Memo', 'escalation' => 'Escalation'];
$typeIcon = ['support_ticket' => 'bi-life-preserver', 'incident' => 'bi-exclamation-octagon', 'memo' => 'bi-file-earmark-text', 'escalation' => 'bi-arrow-up-right-circle'];
$resolvedCount = (int)($resolution['n'] ?? 0);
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />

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
        :root { --tk-blue: #0052cc; --tk-text: #172b4d; --tk-sub: #5e6c84; --tk-line: #ebecf0; --tk-border: #dfe1e6; }
        .tl { color: var(--tk-text); }
        .tk-top { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .tk-find { position: relative; display: flex; align-items: center; width: 240px; height: 36px; background: #fff; border: 1px solid var(--tk-border); border-radius: 999px; padding: 0 12px 0 34px; transition: all .15s; box-shadow: 0 1px 2px rgba(9, 30, 66, .06); }
        .tk-find:focus-within { border-color: #4c9aff; box-shadow: 0 0 0 3px #deebff; width: 280px; }
        .tk-find > i { position: absolute; left: 13px; color: #7a869a; font-size: 14px; }
        .tk-find input { border: 0; outline: 0; background: transparent; flex: 1; min-width: 0; font-size: 13.5px; color: var(--tk-text); }
        .tk-new { border-radius: 8px; font-weight: 600; }
        .tl-card { background: #fff; border-radius: 12px; box-shadow: 0 1px 2px rgba(9, 30, 66, .12); }
        .tl-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)) minmax(0, 1.6fr); gap: 14px; margin-bottom: 16px; }
        @media (max-width: 1199px) { .tl-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } .tl-stat.res { grid-column: 1 / -1; } }
        .tl-stat { padding: 14px 16px; position: relative; cursor: default; }
        .tl-stat[data-status] { cursor: pointer; transition: box-shadow .15s, transform .15s; }
        .tl-stat[data-status]:hover { box-shadow: 0 4px 12px rgba(9, 30, 66, .15); transform: translateY(-1px); }
        .tl-stat .k { font-size: 12px; font-weight: 700; color: var(--tk-sub); text-transform: uppercase; letter-spacing: .04em; display: flex; justify-content: space-between; align-items: center; }
        .tl-stat .k i { font-size: 18px; }
        .tl-stat .n { font-size: 28px; font-weight: 700; margin-top: 4px; line-height: 1.1; }
        .tl-stat .s { font-size: 12px; color: var(--tk-sub); margin-top: 2px; }
        .tl-stat.res .n { font-size: 26px; }
        .tl-stat.res .help { font-size: 12.5px; color: #42526e; margin-top: 4px; line-height: 1.45; }
        .tl-stat::before { content: ""; position: absolute; left: 0; top: 14px; bottom: 14px; width: 3px; border-radius: 0 3px 3px 0; }
        .tl-stat.c-all::before { background: #0052cc; } .tl-stat.c-open::before { background: #8993a4; } .tl-stat.c-prog::before { background: #2684ff; }
        .tl-stat.c-done::before { background: #36b37e; } .tl-stat.res::before { background: #6554c0; }
        .tl-filters { padding: 14px 16px; margin-bottom: 16px; }
        .tl-filters .form-label { font-size: 12px; font-weight: 600; color: var(--tk-sub); margin-bottom: 4px; }
        .tl-hint { font-size: 12px; color: var(--tk-sub); }
        .tl-table { padding: 6px 12px 12px; }
        #table-id { font-size: 13.5px; }
        #table-id thead th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--tk-sub); font-weight: 700; border-bottom: 2px solid var(--tk-line); white-space: nowrap; }
        #table-id td { vertical-align: middle; border-color: var(--tk-line); }
        #table-id tbody tr:hover td { background: #f7f8fa; }
        .tl-key { font-weight: 600; color: var(--tk-blue); text-decoration: none; white-space: nowrap; }
        .tl-key:hover { text-decoration: underline; }
        .tl-sum { font-weight: 600; color: var(--tk-text); text-decoration: none; display: block; max-width: 420px; }
        .tl-sum:hover { color: var(--tk-blue); }
        .tl-sub { font-size: 12px; color: var(--tk-sub); margin-top: 2px; }
        .tl-sub i { margin-right: 3px; }
        .tk-loz { display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; border-radius: 3px; padding: 2px 6px; white-space: nowrap; }
        .tk-loz.new { background: #dfe1e6; color: #42526e; } .tk-loz.prog { background: #deebff; color: #0747a6; }
        .tk-loz.res { background: #e3fcef; color: #006644; } .tk-loz.cl { background: #dfe1e6; color: #42526e; }
        .tl-pri { white-space: nowrap; font-weight: 600; }
        .tl-pri.Critical, .tl-pri.High { color: #de350b; } .tl-pri.Medium { color: #ff8b00; } .tl-pri.Low { color: #00875a; }
        .tl-person { display: inline-flex; align-items: center; gap: 7px; white-space: nowrap; }
        .tl-av { width: 24px; height: 24px; border-radius: 50%; color: #fff; font-size: 10px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .tl-when { white-space: nowrap; }
        .select2-container--bootstrap-5 { width: 100% !important; }
    </style>

    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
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
                <form method="GET" action="ticket-dashboard.php" class="tk-find" role="search">
                    <i class="bi bi-search"></i>
                    <input type="text" name="ticket_id" placeholder="Go to ticket ID" aria-label="Go to ticket ID" required>
                </form>
                <a href="create_ticket.php" class="btn btn-primary btn-sm tk-new"><i class="bi bi-plus-lg"></i> Create ticket</a>
            </div>
        </div><!-- End Page Title -->

        <section class="section tl">
            <!-- ===== Summary for the academic year ===== -->
            <div class="tl-stats">
                <div class="tl-card tl-stat c-all" data-status="">
                    <div class="k">All tickets <i class="bi bi-ticket-detailed text-primary"></i></div>
                    <div class="n"><?= (int)($metrics['total_tickets'] ?? 0) ?></div>
                    <div class="s"><?= $h($filter_academic_year) ?></div>
                </div>
                <div class="tl-card tl-stat c-open" data-status="Open">
                    <div class="k">Open <i class="bi bi-inbox text-secondary"></i></div>
                    <div class="n"><?= (int)($metrics['open_tickets'] ?? 0) ?></div>
                    <div class="s">Not picked up yet</div>
                </div>
                <div class="tl-card tl-stat c-prog" data-status="In Progress">
                    <div class="k">In progress <i class="bi bi-arrow-repeat text-primary"></i></div>
                    <div class="n"><?= (int)($metrics['inprogress_tickets'] ?? 0) ?></div>
                    <div class="s">Being worked on</div>
                </div>
                <div class="tl-card tl-stat c-done" data-status="Resolved,Closed">
                    <div class="k">Resolved / closed <i class="bi bi-check2-circle text-success"></i></div>
                    <div class="n"><?= (int)($metrics['closed_tickets'] ?? 0) ?></div>
                    <div class="s">Done</div>
                </div>
                <div class="tl-card tl-stat res">
                    <div class="k">Typical time to resolve
                        <i class="bi bi-info-circle" style="font-size:15px;color:#6554c0" data-bs-toggle="tooltip" data-bs-placement="left"
                            title="For each resolved or closed ticket: the time from when it was raised to when it was first marked Resolved or Closed. The typical time is the middle value (median), so one very old ticket does not distort it."></i></div>
                    <?php if ($resolvedCount > 0): ?>
                        <div class="n"><?= $h(tl_human($resolution['median_sec'])) ?></div>
                        <div class="help">Half of the <?= $resolvedCount ?> ticket<?= $resolvedCount === 1 ? '' : 's' ?> resolved in <?= $h($filter_academic_year) ?> were sorted out within this time.
                            <?php if ($resolvedCount >= 5): ?>9 in 10 within <b><?= $h(tl_human($resolution['p90_sec'])) ?></b>.<?php endif; ?></div>
                    <?php else: ?>
                        <div class="n">&mdash;</div>
                        <div class="help">No tickets have been resolved in <?= $h($filter_academic_year) ?> yet.</div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== Filters ===== -->
            <form method="POST" class="tl-card tl-filters" id="tl-filter-form">
                <input type="hidden" name="show_all" id="tl-show-all" value="">
                <div class="row g-3">
                    <div class="col-md-3 col-lg-2">
                        <label class="form-label" for="academic_year">Academic year</label>
                        <select id="academic_year" name="academic_year" class="form-control select2" required>
                            <?php
                            $current_year = date('Y');
                            $current_month = date('n');
                            for ($i = 0; $i < 5; $i++) {
                                if ($current_month < 4) {
                                    $start_year = $current_year - 1 - $i;
                                    $end_year = $current_year - $i;
                                } else {
                                    $start_year = $current_year - $i;
                                    $end_year = $current_year + 1 - $i;
                                }
                                $academic_year_value = $start_year . '-' . $end_year;
                                $is_selected = ($filter_academic_year == $academic_year_value) ? 'selected' : '';
                                echo "<option value='$academic_year_value' $is_selected>$academic_year_value</option>";
                            }
                            ?>
                        </select>
                    </div>
                    <div class="col-md-3 col-lg-2">
                        <label class="form-label" for="ticket_id">Ticket ID</label>
                        <input type="text" id="ticket_id" name="ticket_id" class="form-control" placeholder="Exact ID" value="<?= $h($filter_ticket_id) ?>">
                    </div>
                    <div class="col-md-3 col-lg-2">
                        <label class="form-label" for="type">Type</label>
                        <select id="type" name="type" class="form-control select2">
                            <option value="">All types</option>
                            <?php foreach ($types ?: [] as $type): ?>
                                <option value="<?= $h($type['action']) ?>" <?= $filter_type == $type['action'] ? 'selected' : '' ?>><?= $h($typeLabel[$type['action']] ?? $type['action']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 col-lg-2">
                        <label class="form-label" for="category">Category</label>
                        <select id="category" name="category" class="form-control select2">
                            <option value="">All categories</option>
                            <?php
                            $catNames = [];
                            foreach ($categories ?: [] as $category) {
                                $catData = json_decode($category['category'], true);
                                foreach (is_array($catData) ? $catData : [$category['category']] as $cn) if (trim((string)$cn) !== '') $catNames[$cn] = true;
                            }
                            ksort($catNames);
                            foreach (array_keys($catNames) as $catName): ?>
                                <option value="<?= $h($catName) ?>" <?= $filter_category == $catName ? 'selected' : '' ?>><?= $h($catName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <label class="form-label" for="status">Status</label>
                        <select class="form-select" id="status" name="status[]" multiple>
                            <?php foreach (['Open', 'In Progress', 'Resolved', 'Closed'] as $st): ?>
                                <option value="<?= $st ?>" <?= in_array($st, $filter_status) ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php
                    $personSelect = function ($id, $label, $value) use ($members_data, $h) {
                        echo '<div class="col-md-4 col-lg-3"><label class="form-label" for="' . $id . '">' . $label . '</label>';
                        echo '<select id="' . $id . '" name="' . $id . '" class="form-control select2">';
                        if ($value) echo '<option value="' . $h($value) . '" selected>' . $h(($members_data[$value] ?? '') ? $members_data[$value] . ' (' . $value . ')' : $value) . '</option>';
                        echo '</select></div>';
                    };
                    $personSelect('concerned_individual', 'Concerned individual', $filter_concerned_individual);
                    $personSelect('raised_by', 'Raised by', $filter_raised_by);
                    $personSelect('assigned_to', 'Assigned to', $filter_assigned_to);
                    ?>
                    <div class="col-md-12 col-lg-3 d-flex align-items-end gap-2">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-funnel"></i> Apply</button>
                        <a href="<?= $h($_SERVER['PHP_SELF']) ?>" class="btn btn-light border"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
                    </div>
                </div>
                <div class="tl-hint mt-2">
                    <?php if (empty($filter_status) && !$form_submitted): ?>
                        <i class="bi bi-info-circle"></i> Showing <b>Open</b> and <b>In progress</b> tickets. Pick statuses above, or click a card, to see others.
                    <?php elseif (empty($filter_status) && $form_submitted): ?>
                        <i class="bi bi-info-circle"></i> Showing tickets in every status.
                    <?php endif; ?>
                </div>
            </form>

            <!-- ===== Ticket list ===== -->
            <div class="tl-card tl-table">
                <div class="table-responsive">
                    <table class="table" id="table-id">
                        <thead>
                            <tr>
                                <th>Key</th>
                                <th>Summary</th>
                                <th>Priority</th>
                                <th>Reporter</th>
                                <th>Assignee</th>
                                <th>Status</th>
                                <th>Created</th>
                                <th>Last activity</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resultArr ?: [] as $r):
                                $link = 'ticket-dashboard.php?ticket_id=' . urlencode($r['ticket_id']);
                                $cats = json_decode((string)$r['category'], true);
                                $cats = is_array($cats) ? array_filter($cats, 'strlen') : array_filter([(string)$r['category']], 'strlen');
                                $st = $r['latest_status_description'] ?: 'Open';
                                $created = strtotime($r['ticket_timestamp']);
                                $last = max($created, $r['latest_status_timestamp'] ? strtotime($r['latest_status_timestamp']) : 0, $r['latest_assignment_timestamp'] ? strtotime($r['latest_assignment_timestamp']) : 0);
                                $assigneeName = $r['assigned_to_name'] ?: $r['assigned_to'];
                                $reporter = $r['raised_by_name'] ?: $r['raised_by'];
                            ?>
                                <tr>
                                    <td><a class="tl-key" href="<?= $h($link) ?>"><?= $h($r['ticket_id']) ?></a></td>
                                    <td>
                                        <a class="tl-sum" href="<?= $h($link) ?>"><?= $h($dec($r['short_description'])) ?></a>
                                        <div class="tl-sub"><i class="bi <?= $typeIcon[$r['action']] ?? 'bi-ticket' ?>"></i><?= $h($typeLabel[$r['action']] ?? $r['action']) ?><?= $cats ? ' · ' . $h(implode(', ', $cats)) : '' ?></div>
                                    </td>
                                    <td data-order="<?= ['Critical' => 4, 'High' => 3, 'Medium' => 2, 'Low' => 1][$r['severity']] ?? 0 ?>"><span class="tl-pri <?= $h(preg_replace('/\W/', '', (string)$r['severity'])) ?>"><i class="bi bi-flag-fill"></i> <?= $h($r['severity'] ?: '-') ?></span></td>
                                    <td><span class="tl-person"><span class="tl-av" style="background:<?= $tlColor($r['raised_by']) ?>"><?= $h($tlInitials($reporter)) ?></span><?= $h($reporter) ?></span></td>
                                    <td><?php if ($assigneeName): ?><span class="tl-person"><span class="tl-av" style="background:<?= $tlColor($r['assigned_to']) ?>"><?= $h($tlInitials($assigneeName)) ?></span><?= $h($assigneeName) ?></span><?php else: ?><span class="text-muted">Unassigned</span><?php endif; ?></td>
                                    <td data-order="<?= array_search($st, ['Open', 'In Progress', 'Resolved', 'Closed']) ?>"><span class="tk-loz <?= $statusClass[$st] ?? 'new' ?>"><?= $h($st) ?></span></td>
                                    <td class="tl-when" data-order="<?= $created ?>" title="<?= $h(date('d/m/Y g:i a', $created)) ?>"><?= $h(date('d M Y', $created)) ?><div class="tl-sub"><?= $h($tlAgo($created)) ?></div></td>
                                    <td class="tl-when" data-order="<?= $last ?>" title="<?= $h(date('d/m/Y g:i a', $last)) ?>"><?= $h($tlAgo($last)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (empty($resultArr)): ?>
                        <div class="text-center text-muted py-5"><i class="bi bi-inbox" style="font-size:32px"></i>
                            <div class="mt-1">No tickets match these filters.</div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            const selects = {
                'academic_year': 'Academic year',
                'type': 'All types',
                'category': 'All categories',
                'status': 'Open and In progress (default)'
            };
            $.each(selects, function(id, placeholder) {
                $('#' + id).select2({ theme: 'bootstrap-5', placeholder: placeholder, allowClear: id !== 'academic_year', width: '100%' });
            });

            <?php if (!empty($resultArr)) : ?>
                if ($.fn.DataTable) $('#table-id').DataTable({
                    order: [],
                    pageLength: 25,
                    language: { search: "", searchPlaceholder: "Search in list", lengthMenu: "Show _MENU_" }
                });
            <?php endif; ?>

            function personSelect(selector, placeholderText) {
                $(selector).select2({
                    ajax: {
                        url: 'fetch_associates.php',
                        dataType: 'json',
                        delay: 250,
                        data: params => ({ q: params.term }),
                        processResults: data => ({ results: data.results }),
                        cache: true
                    },
                    theme: 'bootstrap-5',
                    minimumInputLength: 2,
                    placeholder: placeholderText,
                    allowClear: true
                });
            }
            personSelect('#concerned_individual', 'Anyone');
            personSelect('#raised_by', 'Anyone');
            personSelect('#assigned_to', 'Anyone');

            // Click a card to see those tickets
            document.querySelectorAll('.tl-stat[data-status]').forEach(function(card) {
                card.addEventListener('click', function() {
                    const st = card.dataset.status ? card.dataset.status.split(',') : [];
                    $('#status').val(st).trigger('change');
                    document.getElementById('tl-show-all').value = st.length ? '' : '1';
                    document.getElementById('tl-filter-form').submit();
                });
            });
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => new bootstrap.Tooltip(el));
        });
    </script>
</body>

</html>
