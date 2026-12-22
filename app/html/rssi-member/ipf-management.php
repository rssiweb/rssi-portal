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
require_once __DIR__ . "/ipf_util.php";

/* ======================= FILTER INPUTS ======================= */
$toArray = fn($v) => array_values(array_filter(array_map('trim', is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v])), 'strlen'));

// Appraisal year(s) – also accepts the old ?get_aid=YYYY-YYYY links
$years = $toArray($_GET['year'] ?? ($_GET['get_aid'] ?? null));
$years = array_values(array_filter($years, fn($y) => preg_match('/^\d{4}-\d{4}$/', $y)));

$associates  = $toArray($_GET['associates'] ?? null);          // multiple associate numbers
$matchAs     = $_GET['match_as'] ?? 'any';                      // any | appraisee | manager | reviewer
if (!in_array($matchAs, ['any', 'appraisee', 'manager', 'reviewer'], true)) $matchAs = 'any';
$types       = $toArray($_GET['type'] ?? null);
$statuses    = $toArray($_GET['status'] ?? null);
$goalsheetId = trim($_GET['goalsheetid'] ?? '');

$allStatuses = [
    'Self-assessment',
    'Manager assessment in progress',
    'Reviewer assessment in progress',
    'IPF released',
    'IPF Accepted',
    'IPF Rejected',
    'Incomplete',
];
$statuses = array_values(array_intersect($statuses, $allStatuses));

$hasFilter = $years || $associates || $types || $statuses || $goalsheetId !== '';

/* ======================= DROPDOWN DATA ======================= */
// Last 5 appraisal years (Apr–Mar), current first
$fyStart   = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$yearOptions = [];
for ($i = 0; $i < 5; $i++) $yearOptions[] = ($fyStart - $i) . '-' . ($fyStart - $i + 1);
foreach ($years as $y) if (!in_array($y, $yearOptions, true)) $yearOptions[] = $y; // keep older selections

$typeOptions = [];
$tr = pg_query($con, "SELECT DISTINCT appraisaltype FROM appraisee_response WHERE appraisaltype IS NOT NULL AND appraisaltype <> '' ORDER BY 1");
if ($tr) while ($r = pg_fetch_row($tr)) $typeOptions[] = $r[0];

// Names for already-selected associates (to pre-fill Select2 after search)
$selectedAssociates = [];
if ($associates) {
    $ph = implode(',', array_map(fn($i) => '$' . ($i + 1), array_keys($associates)));
    $ar = pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber IN ($ph)", $associates);
    if ($ar) while ($r = pg_fetch_assoc($ar)) $selectedAssociates[] = ['id' => $r['associatenumber'], 'text' => $r['fullname'] . ' - ' . $r['associatenumber']];
}

/* ======================= QUERY ======================= */
$resultArr = [];
if ($hasFilter) {
    $params = [];
    $p = function ($v) use (&$params) {
        $params[] = $v;
        return '$' . count($params);
    };
    $in = function (array $vals) use ($p) {
        return implode(',', array_map($p, $vals));
    };

    $where = [];
    if ($years)  $where[] = "ar.appraisalyear IN (" . $in($years) . ")";
    if ($types)  $where[] = "ar.appraisaltype IN (" . $in($types) . ")";
    if ($goalsheetId !== '') $where[] = "ar.goalsheetid::text ILIKE " . $p('%' . $goalsheetId . '%');
    if ($associates) {
        $list = $in($associates);
        $roleCols = [
            'appraisee' => ["ar.appraisee_associatenumber"],
            'manager'   => ["ar.manager_associatenumber", "ar.manager1_associatenumber"],
            'reviewer'  => ["ar.reviewer_associatenumber"],
        ];
        $cols = $matchAs === 'any' ? array_merge(...array_values($roleCols)) : $roleCols[$matchAs];
        $where[] = '(' . implode(' OR ', array_map(fn($c) => "$c IN ($list)", $cols)) . ')';
    }
    $statusWhere = $statuses ? "WHERE t.status IN (" . $in($statuses) . ")" : '';

    $sql = "
        SELECT * FROM (
            SELECT
                appraisee.fullname AS aname, manager.fullname AS mname,
                manager1.fullname AS mname1, reviewer.fullname AS rname,
                ar.*,
                CASE
                    WHEN COALESCE(ar.appraisee_response_complete,'') = '' AND COALESCE(ar.manager_evaluation_complete,'') = ''
                     AND COALESCE(ar.reviewer_response_complete,'') = '' AND ar.ipf_process_closed_on IS NULL
                        THEN 'Self-assessment'
                    WHEN ar.appraisee_response_complete = 'yes' AND COALESCE(ar.manager_evaluation_complete,'') = ''
                     AND COALESCE(ar.reviewer_response_complete,'') = '' AND ar.ipf_process_closed_on IS NULL
                        THEN 'Manager assessment in progress'
                    WHEN ar.appraisee_response_complete = 'yes' AND ar.manager_evaluation_complete = 'yes'
                     AND COALESCE(ar.reviewer_response_complete,'') = '' AND ar.ipf_process_closed_on IS NULL
                        THEN 'Reviewer assessment in progress'
                    WHEN ar.appraisee_response_complete = 'yes' AND ar.manager_evaluation_complete = 'yes'
                     AND ar.reviewer_response_complete = 'yes' AND ar.ipf_response IS NULL
                        THEN 'IPF released'
                    WHEN ar.ipf_response = 'accepted' THEN 'IPF Accepted'
                    WHEN ar.ipf_response = 'rejected' THEN 'IPF Rejected'
                    WHEN COALESCE(ar.appraisee_response_complete,'') IN ('', 'yes') AND COALESCE(ar.manager_evaluation_complete,'') = ''
                     AND COALESCE(ar.reviewer_response_complete,'') = '' AND ar.ipf_process_closed_on IS NOT NULL
                        THEN 'Incomplete'
                    ELSE ''
                END AS status
            FROM appraisee_response ar
            LEFT JOIN rssimyaccount_members appraisee ON appraisee.associatenumber = ar.appraisee_associatenumber
            LEFT JOIN rssimyaccount_members manager1  ON manager1.associatenumber  = ar.manager1_associatenumber
            LEFT JOIN rssimyaccount_members manager   ON manager.associatenumber   = ar.manager_associatenumber
            LEFT JOIN rssimyaccount_members reviewer  ON reviewer.associatenumber  = ar.reviewer_associatenumber
            " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
        ) t
        $statusWhere
        ORDER BY t.ipf_process_closed_on DESC NULLS FIRST, (t.ipf IS NULL) DESC, t.goalsheet_created_on DESC";

    $result = pg_query_params($con, $sql, $params);
    if (!$result) {
        echo "An error occurred.\n";
        exit;
    }
    $resultArr = pg_fetch_all($result) ?: [];
}

// Reminders (goalsheet_remind.php, controlled in the Access Panel)
require_once __DIR__ . '/config/menu_config.php';
$canRemind = MenuConfig::canAccessPage('goalsheet_remind.php') && $filterstatus === 'Active';
$canReminderSettings = MenuConfig::canAccessPage('goalsheet_reminder_settings.php');
/** Who the goal sheet is waiting for (same rules as goalsheet_remind.php): [role label, associate number, what] or null */
$waitingOn = function (array $g) {
    if (!empty($g['ipf_process_closed_on'])) return null;
    $yes = fn($v) => ($v ?? '') === 'yes';
    if (!$yes($g['appraisee_response_complete'])) return ['Appraisee', $g['appraisee_associatenumber'], $g['aname'], 'self-assessment'];
    if (!empty($g['manager1_associatenumber']) && !$yes($g['manager1_evaluation_complete'])) return ['Immediate Manager', $g['manager1_associatenumber'], $g['mname1'], 'evaluation'];
    if (!$yes($g['manager_evaluation_complete'])) return ['Manager', $g['manager_associatenumber'], $g['mname'], 'evaluation'];
    if (!$yes($g['reviewer_response_complete'])) return ['Reviewer', $g['reviewer_associatenumber'], $g['rname'], 'review'];
    if (empty($g['ipf_response'])) return ['Appraisee', $g['appraisee_associatenumber'], $g['aname'], 'IPF response'];
    return null;
};
$lastReminder = [];
if ($canRemind && !empty($resultArr)) {
    $lr = @pg_query_params($con, "SELECT DISTINCT ON (goalsheetid) goalsheetid, channel, sent_on FROM goalsheet_reminders
        WHERE goalsheetid = ANY($1::text[]) ORDER BY goalsheetid, sent_on DESC",
        ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], '', (string)$v) . '"', array_column($resultArr, 'goalsheetid'))) . '}']);
    if ($lr) while ($l = pg_fetch_assoc($lr)) $lastReminder[$l['goalsheetid']] = $l;
}

// PDF copies requested by appraisees (goalsheet_copy_approval.php, controlled in the Access Panel)
$canCopies = MenuConfig::canAccessPage('goalsheet_copy_approval.php');
$copyMap = [];
if ($canCopies && !empty($resultArr)) {
    require_once __DIR__ . '/goalsheet_copy_util.php';
    $copyMap = gc_latest($con, array_column($resultArr, 'goalsheetid'));
}

// Appraisee feedback on the appraisal discussion: Admin only
$showFeedback = ($role == 'Admin');
$fbMap = [];
if ($showFeedback && !empty($resultArr)) {
    $ids = array_column($resultArr, 'goalsheetid');
    $fr = @pg_query_params($con, "SELECT * FROM appraisal_discussion_feedback WHERE goalsheetid = ANY($1::text[])",
        ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $ids)) . '}']);
    if ($fr) while ($f = pg_fetch_assoc($fr)) $fbMap[$f['goalsheetid']] = $f;
}

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fmtDT = fn($v) => $v ? date('d/m/y h:i:s a', strtotime($v)) : '';
$fmtD  = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '';
$person = fn($name, $id) => $id ? $h(trim(($name ?? '') . ' (' . $id . ')')) : '';
?>
<!doctype html>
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

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

    <style>
        /* make Select2 look like Bootstrap 5 inputs */
        .select2-container--default .select2-selection--multiple {
            min-height: 38px;
            border: 1px solid #ced4da;
            border-radius: .375rem;
            padding: 2px 4px;
        }

        .select2-container--default.select2-container--focus .select2-selection--multiple {
            border-color: #86b7fe;
            box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25);
        }

        .select2-container--default .select2-selection--multiple .select2-selection__choice {
            background: #e7f1ff;
            border-color: #b6d4fe;
            margin-top: 4px;
        }

        .filter-label {
            font-size: .8rem;
            color: #6c757d;
            margin-bottom: .2rem;
        }

        .active-filters .badge {
            font-weight: 500;
        }
    </style>
</head>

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
                            <!-- ================= FILTERS ================= -->
                            <form action="" method="GET" id="filterForm" class="mb-3">
                                <div class="row g-3">
                                    <div class="col-lg-5 col-md-8">
                                        <div class="filter-label">Associates</div>
                                        <select name="associates[]" id="associates" class="form-select" multiple>
                                            <?php foreach ($selectedAssociates as $a): ?>
                                                <option value="<?= $h($a['id']) ?>" selected><?= $h($a['text']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-lg-2 col-md-4">
                                        <div class="filter-label">Match associates as</div>
                                        <select name="match_as" class="form-select">
                                            <?php foreach (['any' => 'Any role', 'appraisee' => 'Appraisee', 'manager' => 'Manager / Immediate Manager', 'reviewer' => 'Reviewer'] as $k => $label): ?>
                                                <option value="<?= $k ?>" <?= $matchAs === $k ? 'selected' : '' ?>><?= $label ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-lg-2 col-md-4">
                                        <div class="filter-label">Appraisal year</div>
                                        <select name="year[]" id="year" class="form-select" multiple>
                                            <?php foreach ($yearOptions as $y): ?>
                                                <option value="<?= $h($y) ?>" <?= in_array($y, $years, true) ? 'selected' : '' ?>><?= $h($y) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-lg-3 col-md-8">
                                        <div class="filter-label">Status</div>
                                        <select name="status[]" id="status" class="form-select" multiple>
                                            <?php foreach ($allStatuses as $s): ?>
                                                <option value="<?= $h($s) ?>" <?= in_array($s, $statuses, true) ? 'selected' : '' ?>><?= $h($s) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-lg-3 col-md-6">
                                        <div class="filter-label">Appraisal type</div>
                                        <select name="type[]" id="type" class="form-select" multiple>
                                            <?php foreach ($typeOptions as $t): ?>
                                                <option value="<?= $h($t) ?>" <?= in_array($t, $types, true) ? 'selected' : '' ?>><?= $h($t) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-lg-2 col-md-6">
                                        <div class="filter-label">Goal sheet ID</div>
                                        <input type="text" name="goalsheetid" class="form-control" value="<?= $h($goalsheetId) ?>" placeholder="Full or partial ID">
                                    </div>
                                    <div class="col-lg-4 col-md-12 d-flex align-items-end gap-2">
                                        <button type="submit" class="btn btn-primary" id="searchBtn">
                                            <i class="bi bi-search"></i>&nbsp;Search
                                        </button>
                                        <a href="<?= $h(strtok($_SERVER['REQUEST_URI'], '?')) ?>" class="btn btn-outline-secondary">
                                            <i class="bi bi-arrow-counterclockwise"></i>&nbsp;Clear
                                        </a>
                                    </div>
                                </div>
                                <div class="form-text mt-2">Use any combination of filters. Type at least 2 characters of a name or associate number to find associates; you can pick several.</div>
                            </form>

                            <?php if ($hasFilter): ?>
                                <div class="active-filters mb-3 small">
                                    <strong><?= count($resultArr) ?></strong> goal sheet(s) found
                                    <?php if ($years): ?><span class="badge bg-light text-dark border ms-1">Year: <?= $h(implode(', ', $years)) ?></span><?php endif; ?>
                                    <?php if ($associates): ?><span class="badge bg-light text-dark border ms-1"><?= count($associates) ?> associate(s) as <?= $h($matchAs === 'any' ? 'any role' : $matchAs) ?></span><?php endif; ?>
                                    <?php if ($statuses): ?><span class="badge bg-light text-dark border ms-1">Status: <?= $h(implode(', ', $statuses)) ?></span><?php endif; ?>
                                    <?php if ($types): ?><span class="badge bg-light text-dark border ms-1">Type: <?= $h(implode(', ', $types)) ?></span><?php endif; ?>
                                    <?php if ($goalsheetId !== ''): ?><span class="badge bg-light text-dark border ms-1">ID contains: <?= $h($goalsheetId) ?></span><?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <!-- ================= RESULTS ================= -->
                            <?php if ($canRemind && $resultArr): ?>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2 p-2 rounded border bg-light" id="remindBar">
                                    <span class="small" id="remindCount">Select goal sheets to remind the person they are waiting for.</span>
                                    <?php if ($canReminderSettings): ?><a href="goalsheet_reminder_settings.php" class="btn btn-sm btn-outline-secondary ms-auto" title="Business days before the end date each step is due"><i class="bi bi-gear"></i> Reminder settings</a><?php endif; ?>
                                    <?php if ($canCopies): ?><a href="goalsheet_copy_approval.php" class="btn btn-sm btn-outline-secondary <?= $canReminderSettings ? '' : 'ms-auto' ?>" title="Approve copy requests or download any goal sheet as PDF"><i class="bi bi-file-earmark-pdf"></i> Goal sheet copies</a><?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-primary <?= ($canReminderSettings || $canCopies) ? '' : 'ms-auto' ?>" id="remindSelected" disabled><i class="bi bi-bell"></i> Remind selected</button>
                                </div>
                            <?php endif; ?>
                            <div class="table-responsive">
                                <table class="table" id="table-id">
                                    <thead>
                                        <tr>
                                            <?php if ($canRemind): ?><th scope="col" style="width:30px"><input type="checkbox" class="form-check-input" id="remindAll" title="Select all pending"></th><?php endif; ?>
                                            <th scope="col">Goal sheet ID</th>
                                            <th scope="col">Appraisee</th>
                                            <th scope="col">Manager1</th>
                                            <th scope="col">Manager</th>
                                            <th scope="col">Reviewer</th>
                                            <th scope="col">Appraisal Type</th>
                                            <th scope="col">Effective Start Date</th>
                                            <th scope="col">Effective End Date</th>
                                            <th scope="col">Initiated on</th>
                                            <th scope="col">IPF</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Appraisee responded on</th>
                                            <th scope="col">Closed on</th>
                                            <?php if ($showFeedback): ?><th scope="col">Discussion feedback</th><?php endif; ?>
                                            <?php if ($canRemind): ?><th scope="col">Waiting on / Reminder</th><?php endif; ?>
                                            <?php if ($canCopies): ?><th scope="col">PDF copy request</th><?php endif; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($resultArr): ?>
                                            <?php foreach ($resultArr as $array):
                                                // Link to the page for the user's own role on this goal sheet
                                                $roleBasedLink = '';
                                                $gsParam = '?goalsheetid=' . urlencode($array['goalsheetid']);
                                                if ($associatenumber == $array['appraisee_associatenumber']) {
                                                    $roleBasedLink = 'appraisee_response.php' . $gsParam;
                                                } elseif (!empty($array['manager1_associatenumber']) && $associatenumber == $array['manager1_associatenumber']) {
                                                    $roleBasedLink = 'manager_response.php' . $gsParam;   // immediate manager
                                                } elseif ($associatenumber == $array['manager_associatenumber']) {
                                                    $roleBasedLink = 'manager_response.php' . $gsParam;
                                                } elseif ($associatenumber == $array['reviewer_associatenumber']) {
                                                    $roleBasedLink = 'reviewer_response.php' . $gsParam;
                                                }
                                            ?>
                                                <tr>
                                                    <?php if ($canRemind): $wo = $waitingOn($array); ?>
                                                        <td><?php if ($wo): ?><input type="checkbox" class="form-check-input remind-check" value="<?= $h($array['goalsheetid']) ?>" aria-label="Select goal sheet <?= $h($array['goalsheetid']) ?>"><?php endif; ?></td>
                                                    <?php endif; ?>
                                                    <td>
                                                        <?php if ($roleBasedLink != ''): ?>
                                                            <a href="<?= $h($roleBasedLink) ?>"><?= $h($array['goalsheetid']) ?></a>
                                                        <?php else: ?>
                                                            <?= $h($array['goalsheetid']) ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= $person($array['aname'], $array['appraisee_associatenumber']) ?></td>
                                                    <td><?= $person($array['mname1'], $array['manager1_associatenumber']) ?></td>
                                                    <td><?= $person($array['mname'], $array['manager_associatenumber']) ?></td>
                                                    <td><?= $person($array['rname'], $array['reviewer_associatenumber']) ?></td>
                                                    <td><?= $h($array['appraisaltype']) ?><br><?= $h($array['appraisalyear']) ?></td>
                                                    <td><?= $fmtD($array['effective_start_date']) ?></td>
                                                    <td><?= $fmtD($array['effective_end_date']) ?></td>
                                                    <td><?= $fmtDT($array['goalsheet_created_on']) ?></td>
                                                    <td><?= $h($array['ipf']) ?></td>
                                                    <td><?= $h($array['status']) ?></td>
                                                    <td><?= $fmtDT($array['ipf_response_on']) ?></td>
                                                    <td>
                                                        <?php if ($array['ipf_process_closed_by'] == null && $role == 'Admin'): ?>
                                                            <form name="ipfclose<?= $h($array['goalsheetid']) ?>" class="ipfclose-form" action="#" method="POST">
                                                                <input type="hidden" name="form-type" value="ipfclose">
                                                                <input type="hidden" name="ipfid" value="<?= $h($array['goalsheetid']) ?>">
                                                                <input type="hidden" name="ipf_process_closed_by" value="<?= $h($associatenumber) ?>">
                                                                <button type="submit" style="display:inline-flex; width:fit-content; word-wrap:break-word; outline:none; background:none; padding:0; border:none;" title="Close process">
                                                                    <i class="bi bi-box-arrow-up"></i>
                                                                </button>
                                                            </form>
                                                        <?php else: ?>
                                                            <?= $fmtDT($array['ipf_process_closed_on']) ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <?php if ($showFeedback): ?>
                                                        <td>
                                                            <?php if (isset($fbMap[$array['goalsheetid']])): $f = $fbMap[$array['goalsheetid']]; ?>
                                                                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-feedback='<?= $h(json_encode([
                                                                    'goalsheetid' => $array['goalsheetid'],
                                                                    'appraisee'   => trim(($array['aname'] ?? '') . ' (' . $array['appraisee_associatenumber'] . ')'),
                                                                    'manager'     => trim(($array['mname'] ?? '') . ' (' . $array['manager_associatenumber'] . ')'),
                                                                    'held'        => $f['discussion_held'] === 't',
                                                                    'rating'      => $f['overall_rating'],
                                                                    'explained'   => $f['explained'],
                                                                    'guidance'    => $f['guidance'],
                                                                    'heard'       => $f['heard'],
                                                                    'comments'    => $f['comments'],
                                                                    'on'          => $fmtDT($f['submitted_on']),
                                                                ])) ?>'>
                                                                    <?php if ($f['discussion_held'] !== 't'): ?><i class="bi bi-exclamation-triangle text-danger"></i> No discussion
                                                                    <?php else: ?><i class="bi bi-star-fill text-warning"></i> <?= (int)$f['overall_rating'] ?>/5<?php endif; ?>
                                                                </button>
                                                            <?php elseif ($array['status'] === 'IPF released'): ?>
                                                                <span class="text-muted small">Awaiting</span>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endif; ?>
                                                    <?php if ($canRemind): ?>
                                                        <td style="min-width:170px">
                                                            <?php if ($wo): ?>
                                                                <div class="small"><strong><?= $h($wo[0]) ?></strong> &middot; <?= $h($wo[3]) ?></div>
                                                                <div class="small text-muted"><?= $h(trim(($wo[2] ?? '') . ' (' . $wo[1] . ')')) ?></div>
                                                                <button type="button" class="btn btn-sm btn-outline-primary mt-1 remind-one" data-id="<?= $h($array['goalsheetid']) ?>"><i class="bi bi-bell"></i> Remind</button>
                                                                <?php if (isset($lastReminder[$array['goalsheetid']])): $lrm = $lastReminder[$array['goalsheetid']]; ?>
                                                                    <div class="small text-muted mt-1" title="Last reminder"><i class="bi bi-clock-history"></i> <?= $h(ucfirst($lrm['channel'])) ?>, <?= $h(date('d M, g:i A', strtotime($lrm['sent_on']))) ?></div>
                                                                <?php endif; ?>
                                                            <?php else: ?>
                                                                <span class="small text-muted">Nothing pending</span>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endif; ?>
                                                    <?php if ($canCopies): $cp = $copyMap[$array['goalsheetid']] ?? null; ?>
                                                        <td class="small" style="min-width:120px">
                                                            <?php if (!$cp): ?>
                                                                <span class="text-muted">-</span>
                                                            <?php else: ?>
                                                                <?php if ($cp['status'] === 'Pending'): ?>
                                                                    <a href="goalsheet_copy_approval.php?id=<?= (int)$cp['id'] ?>" class="badge bg-warning text-dark text-decoration-none">Requested</a>
                                                                    <div class="text-muted"><?= $h(date('d/m/Y', strtotime($cp['requested_on']))) ?></div>
                                                                <?php elseif ($cp['status'] === 'Rejected'): ?>
                                                                    <span class="badge bg-danger">Rejected</span>
                                                                    <div class="text-muted"><?= $h(date('d/m/Y', strtotime($cp['decided_on']))) ?></div>
                                                                <?php else: ?>
                                                                    <span class="badge bg-success">Emailed</span>
                                                                    <div class="text-muted"><?= $h(date('d/m/Y', strtotime($cp['decided_on']))) ?></div>
                                                                <?php endif; ?>
                                                                <?php if (!empty($cp['last_pdf_id'])): ?>
                                                                    <a href="goalsheet_copy_download.php?id=<?= (int)$cp['last_pdf_id'] ?>" class="d-inline-block mt-1" title="The copy that was emailed to the appraisee"><i class="bi bi-envelope-paper"></i> Emailed copy</a>
                                                                <?php endif; ?>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endif; ?>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                                <?php if (!$hasFilter): ?>
                                    <div class="alert alert-info"><i class="bi bi-funnel"></i> Select at least one filter and click <strong>Search</strong>.</div>
                                <?php elseif (!$resultArr): ?>
                                    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> No goal sheets match the selected filters.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div><!-- End Reports -->
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <?php if ($showFeedback): $fbQ = ipf_feedback_questions(); $fbR = ipf_feedback_rating_labels(); ?>
        <!-- Appraisee feedback on the appraisal discussion -->
        <div class="modal fade" id="feedbackModal" tabindex="-1" aria-labelledby="feedbackModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="feedbackModalTitle">Appraisal discussion feedback</h5>
                            <div class="small text-muted" id="fbSub"></div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-danger d-none" id="fbNoDiscussion"><i class="bi bi-exclamation-triangle"></i> The appraisee said the appraisal discussion <strong>did not happen</strong>.</div>
                        <table class="table align-middle mb-3" id="fbTable">
                            <tbody>
                                <tr><th class="fw-normal text-muted" style="width:60%"><?= $h($fbQ['overall_rating']) ?></th><td id="fb_rating"></td></tr>
                                <tr><th class="fw-normal text-muted"><?= $h($fbQ['explained']) ?></th><td id="fb_explained"></td></tr>
                                <tr><th class="fw-normal text-muted"><?= $h($fbQ['guidance']) ?></th><td id="fb_guidance"></td></tr>
                                <tr><th class="fw-normal text-muted"><?= $h($fbQ['heard']) ?></th><td id="fb_heard"></td></tr>
                            </tbody>
                        </table>
                        <div class="fw-semibold mb-1">Comments</div>
                        <div id="fb_comments" class="border rounded p-2 bg-light" style="white-space:pre-wrap"></div>
                        <div class="small text-muted mt-3"><i class="bi bi-info-circle"></i> Given before the appraisee saw the IPF. Not visible to the managers or reviewer.</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
                </div>
            </div>
        </div>
        <script>
            document.addEventListener('click', e => {
                const b = e.target.closest('[data-feedback]');
                if (!b) return;
                const d = JSON.parse(b.dataset.feedback), labels = <?= json_encode($fbR) ?>;
                const badge = v => ({ yes: '<span class="badge bg-success">Yes</span>', partly: '<span class="badge bg-warning text-dark">Partly</span>', no: '<span class="badge bg-danger">No</span>' }[v] || '<span class="text-muted">-</span>');
                const set = (id, html) => document.getElementById(id).innerHTML = html;
                document.getElementById('fbSub').textContent = 'Goal sheet ' + d.goalsheetid + ' · ' + d.appraisee + ' · Manager: ' + d.manager + ' · ' + d.on;
                document.getElementById('fbNoDiscussion').classList.toggle('d-none', d.held);
                document.getElementById('fbTable').classList.toggle('d-none', !d.held);
                if (d.held) {
                    const r = parseInt(d.rating, 10);
                    set('fb_rating', '<span class="text-warning">' + '★'.repeat(r) + '</span><span class="text-black-50">' + '★'.repeat(5 - r) + '</span> ' + r + '/5 · ' + (labels[r] || ''));
                    set('fb_explained', badge(d.explained)); set('fb_guidance', badge(d.guidance)); set('fb_heard', badge(d.heard));
                }
                document.getElementById('fb_comments').textContent = d.comments || 'No comments.';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('feedbackModal')).show();
            });
        </script>
    <?php endif; ?>

    <!-- Vendor JS Files -->
    <?php if ($canRemind): ?>
        <!-- Reminder preview (goalsheet_remind.php) -->
        <div class="modal fade" id="remindModal" tabindex="-1" aria-labelledby="remindTitle" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="remindTitle">Send reminder</h5>
                            <div class="small text-muted">Check the message, then send it by email, or open it in WhatsApp.</div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <label for="remindNote" class="form-label small fw-semibold">Personal note <span class="fw-normal text-muted">(optional, added to every message)</span></label>
                        <div class="d-flex gap-2 mb-3">
                            <textarea class="form-control no-refiner" id="remindNote" rows="2" maxlength="1000" placeholder="e.g. The appraisal cycle closes on 31 March. Please complete it this week."></textarea>
                            <button type="button" class="btn btn-outline-secondary btn-sm align-self-start text-nowrap" id="remindRefresh"><i class="bi bi-arrow-repeat"></i> Update preview</button>
                        </div>
                        <div id="remindResult"></div>
                        <div id="remindBody"><div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm"></span> Preparing preview...</div></div>
                    </div>
                    <div class="modal-footer">
                        <span class="small text-muted me-auto" id="remindFoot"></span>
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-primary" id="remindSend" disabled><i class="bi bi-envelope"></i> Send email</button>
                    </div>
                </div>
            </div>
        </div>
        <style>
            .rm-item { border: 1px solid #e6e9f2; border-radius: 10px; padding: .7rem .85rem; margin-bottom: .6rem; }
            .rm-item .to { font-weight: 600; color: #18214d; }
            .rm-item .meta { font-size: 12.5px; color: #6b7280; }
            .rm-item pre { white-space: pre-wrap; font-family: inherit; font-size: 13px; background: #f8f9fc; border-radius: 8px; padding: .55rem .7rem; margin: .5rem 0 0; max-height: 200px; overflow: auto; }
            .rm-item .subj { font-size: 13px; margin-top: .35rem; }
        </style>
    <?php endif; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <?php if ($canRemind): ?>
        <script>
            (function() {
                const modalEl = document.getElementById('remindModal');
                if (!modalEl) return;
                const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                let ids = [], items = [];
                const post = data => {
                    const fd = new FormData();
                    Object.entries(data).forEach(([k, v]) => Array.isArray(v) ? v.forEach(x => fd.append(k + '[]', x)) : fd.append(k, v));
                    return fetch('goalsheet_remind.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } })
                        .then(r => r.json()).catch(() => ({ success: false, message: 'Could not reach the server.' }));
                };
                const checks = () => Array.from(document.querySelectorAll('.remind-check'));
                function syncBar() {
                    const sel = checks().filter(c => c.checked).length;
                    const btn = document.getElementById('remindSelected');
                    if (btn) btn.disabled = !sel;
                    const c = document.getElementById('remindCount');
                    if (c) c.textContent = sel ? sel + ' goal sheet(s) selected' : 'Select goal sheets to remind the person they are waiting for.';
                    const all = document.getElementById('remindAll');
                    if (all) { all.checked = sel > 0 && sel === checks().length; all.indeterminate = sel > 0 && sel < checks().length; }
                }
                document.addEventListener('change', e => {
                    if (e.target.id === 'remindAll') checks().forEach(c => c.checked = e.target.checked);
                    if (e.target.id === 'remindAll' || e.target.classList.contains('remind-check')) syncBar();
                });
                document.addEventListener('click', e => {
                    const one = e.target.closest('.remind-one');
                    if (one) open([one.dataset.id]);
                    if (e.target.closest('#remindSelected')) open(checks().filter(c => c.checked).map(c => c.value));
                });

                function open(list) {
                    ids = list;
                    document.getElementById('remindNote').value = '';
                    document.getElementById('remindResult').innerHTML = '';
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                    preview();
                }
                function preview() {
                    const body = document.getElementById('remindBody'), send = document.getElementById('remindSend');
                    body.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm"></span> Preparing preview...</div>';
                    send.disabled = true;
                    post({ action: 'preview', ids, note: document.getElementById('remindNote').value }).then(d => {
                        if (!d.success) { body.innerHTML = '<div class="alert alert-danger">' + esc(d.message || 'Could not prepare the preview.') + '</div>'; return; }
                        items = d.items || [];
                        let html = '';
                        if (d.skipped && d.skipped.length) {
                            html += '<div class="alert alert-warning small"><strong>Not included:</strong><ul class="mb-0">' + d.skipped.map(s => '<li>' + esc(s.goalsheetid) + ': ' + esc(s.reason) + '</li>').join('') + '</ul></div>';
                        }
                        items.forEach((it, i) => {
                            html += '<div class="rm-item">' +
                                '<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">' +
                                '<div><div class="to">' + esc(it.to_name) + ' <span class="badge bg-light text-dark border">' + esc(it.role) + '</span></div>' +
                                '<div class="meta">Goal sheet ' + esc(it.goalsheetid) + ' &middot; ' + (it.email ? esc(it.email) : '<span class="text-danger">no email</span>') + ' &middot; ' + (it.phone ? esc(it.phone) : '<span class="text-danger">no phone</span>') + '</div>' +
                                (it.due ? '<div class="meta' + (it.overdue ? ' text-danger fw-semibold' : '') + '"><i class="bi bi-calendar-event"></i> ' + (it.overdue ? 'Was due on ' : 'Due by ') + esc(it.due) + '</div>' : '') +
                                (it.cc_email ? '<div class="meta"><i class="bi bi-arrow-up-right-circle"></i> Email copied to ' + esc(it.cc_name) + ' (' + esc(it.cc_role) + ')</div>' : '') +
                                (it.cc_note ? '<div class="meta text-warning">' + esc(it.cc_note) + '</div>' : '') +
                                (it.last ? '<div class="meta"><i class="bi bi-clock-history"></i> Last reminder: ' + esc(it.last) + '</div>' : '') + '</div>' +
                                '<div class="d-flex gap-2">' + (it.wa_url ? '<a class="btn btn-sm btn-success wa-btn" target="_blank" rel="noopener" data-i="' + i + '" href="' + esc(it.wa_url) + '"><i class="bi bi-whatsapp"></i> WhatsApp</a>' : '<span class="small text-muted">No WhatsApp number</span>') + '</div></div>' +
                                '<div class="subj"><span class="text-muted">Email subject:</span> ' + esc(it.subject) + '</div>' +
                                '<pre>' + esc(it.text) + '</pre></div>';
                        });
                        if (!items.length) html += '<div class="text-muted text-center py-3">There is nothing to remind for the selected goal sheet(s).</div>';
                        body.innerHTML = html;
                        const withEmail = items.filter(it => it.email).length;
                        send.disabled = !withEmail;
                        send.innerHTML = '<i class="bi bi-envelope"></i> Send email' + (withEmail > 1 ? ' to ' + withEmail : '');
                        document.getElementById('remindTitle').textContent = items.length === 1 ? 'Remind ' + items[0].to_name : 'Remind ' + items.length + ' people';
                        document.getElementById('remindFoot').textContent = items.length > withEmail ? (items.length - withEmail) + ' without an email address: use WhatsApp for them.' : '';
                    });
                }
                document.getElementById('remindRefresh').addEventListener('click', preview);
                // WhatsApp opens in a new tab with the message ready; we only record that a reminder was sent
                document.getElementById('remindBody').addEventListener('click', e => {
                    const a = e.target.closest('.wa-btn');
                    if (!a) return;
                    const it = items[parseInt(a.dataset.i, 10)];
                    post({ action: 'log_whatsapp', ids: [it.goalsheetid], note: document.getElementById('remindNote').value });
                    a.classList.replace('btn-success', 'btn-outline-success');
                    a.innerHTML = '<i class="bi bi-check2"></i> Opened in WhatsApp';
                });
                document.getElementById('remindSend').addEventListener('click', () => {
                    const send = document.getElementById('remindSend'), withEmail = items.filter(it => it.email).length;
                    if (!confirm('Send ' + withEmail + ' reminder email(s) now?')) return;
                    send.disabled = true;
                    send.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending...';
                    post({ action: 'send_email', ids: items.map(it => it.goalsheetid), note: document.getElementById('remindNote').value }).then(d => {
                        const res = document.getElementById('remindResult');
                        res.innerHTML = '<div class="alert ' + (d.success ? (d.failed && d.failed.length ? 'alert-warning' : 'alert-success') : 'alert-danger') + '">' +
                            '<strong>' + esc(d.message || '') + '</strong>' +
                            (d.failed && d.failed.length ? '<ul class="mb-0 mt-1 small">' + d.failed.map(f => '<li>' + esc(f) + '</li>').join('') + '</ul>' : '') + '</div>';
                        send.innerHTML = '<i class="bi bi-check2-all"></i> Sent';
                        res.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    });
                });
                modalEl.addEventListener('hidden.bs.modal', () => { if (document.getElementById('remindSend').innerHTML.includes('Sent')) location.reload(); });
                syncBar();
            })();
        </script>
    <?php endif; ?>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(function() {
            // Associates: multi-select with search via fetch_associates.php
            $('#associates').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: params => ({
                        q: params.term
                    }),
                    processResults: data => ({
                        results: data.results
                    }),
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Search by name or associate number',
                multiple: true,
                width: '100%'
            });

            // Simple multi-selects
            $('#year').select2({
                placeholder: 'All years',
                width: '100%',
                closeOnSelect: false
            });
            $('#status').select2({
                placeholder: 'All statuses',
                width: '100%',
                closeOnSelect: false
            });
            $('#type').select2({
                placeholder: 'All types',
                width: '100%',
                closeOnSelect: false
            });

            $('#filterForm').on('submit', function() {
                $('#searchBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Searching...');
            });

            <?php if (!empty($resultArr)) : ?>
                $('#table-id').DataTable({
                    <?php if ($canRemind): ?>columnDefs: [{ orderable: false, targets: 0 }],<?php endif; ?>
                    order: [] // keep server order
                });
            <?php endif; ?>
        });

        // Close-process forms (Admin)
        const scriptURL = 'payment-api.php';
        document.querySelectorAll('form.ipfclose-form').forEach(form => {
            form.addEventListener('submit', e => {
                e.preventDefault();
                const id = form.querySelector('[name="ipfid"]').value;
                if (!confirm('Are you sure you want to close the process?')) {
                    alert("Process close cancelled.");
                    return;
                }
                fetch(scriptURL, {
                        method: 'POST',
                        body: new FormData(form)
                    })
                    .then(response => response.text())
                    .then(result => {
                        if (result === 'success') {
                            alert("The process for form ID " + id + " has been closed in the system.");
                            location.reload();
                        } else {
                            alert("Error closing the process for form ID " + id + ". Please try again later or contact support.");
                        }
                    })
                    .catch(error => console.error('Error!', error.message));
            });
        });
    </script>
</body>

</html>