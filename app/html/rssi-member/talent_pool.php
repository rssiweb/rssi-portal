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
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$fmt = fn($ts, $f = 'd M Y, g:i a') => ($ts && ($t = strtotime($ts))) ? date($f, $t) : '';
$isDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d);

// Pipeline stages: every status belongs to one (used for the summary and the filter chips)
$stageOf = [
    'New' => ['Application Submitted', 'Application Re-Submitted', 'Identity verification document submitted'],
    'Verification' => ['Photo Verification Completed', 'Photo Verification Failed', 'Identity Verification Completed', 'Identity Verification Failed'],
    'Interviews' => ['Technical Interview Scheduled', 'Technical Interview Incomplete', 'Technical Interview Completed', 'HR Interview Scheduled', 'HR Interview Incomplete', 'On Hold'],
    'Decision' => ['Recommended', 'Not Recommended', 'No-Show', 'Interview Not Completed'],
    'Offer' => ['Offer Extended', 'Offer Not Extended'],
];
$allStatuses = array_merge(...array_values($stageOf));

// ---------------------------------------------------------------- Filters (in the address, so a view can be bookmarked or shared)
$q = trim((string)($_GET['q'] ?? ''));
$statuses = array_values(array_intersect((array)($_GET['status'] ?? []), $allStatuses));
$anyTime = !empty($_GET['any_time']);
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-1 month'));
$to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$iv = (string)($_GET['iv'] ?? '');            // interview date: today, tomorrow, week, next7, custom
$ivFrom = $ivTo = null;
switch ($iv) {
    case 'today': $ivFrom = $ivTo = date('Y-m-d'); break;
    case 'tomorrow': $ivFrom = $ivTo = date('Y-m-d', strtotime('+1 day')); break;
    case 'week': $ivFrom = date('Y-m-d', strtotime('monday this week')); $ivTo = date('Y-m-d', strtotime('sunday this week')); break;
    case 'next7': $ivFrom = date('Y-m-d'); $ivTo = date('Y-m-d', strtotime('+6 days')); break;
    case 'custom':
        $ivFrom = $isDate($_GET['iv_from'] ?? '') ? $_GET['iv_from'] : null;
        $ivTo = $isDate($_GET['iv_to'] ?? '') ? $_GET['iv_to'] : $ivFrom;
        if (!$ivFrom) $iv = '';
        break;
    default: $iv = '';
}
// An interview-date filter looks at interviews, not when people applied
$useApplied = !$anyTime && $q === '' && $iv === '';

$where = ['is_active = true'];
$params = [];
$p = function ($v) use (&$params) { $params[] = $v; return '$' . count($params); };
if ($q !== '') {
    // Searching by name or number looks at everything, like before
    $where[] = '(application_number ILIKE ' . ($x = $p('%' . $q . '%')) . ' OR applicant_name ILIKE ' . $x . ' OR telephone ILIKE ' . $x . ' OR email ILIKE ' . $x . ')';
} else {
    if ($statuses) $where[] = 'application_status = ANY(' . $p('{' . implode(',', array_map(fn($s) => '"' . $s . '"', $statuses)) . '}') . '::text[])';
    if ($iv !== '') $where[] = '((tech_interview_schedule::date BETWEEN ' . ($a = $p($ivFrom)) . '::date AND ' . ($b = $p($ivTo)) . '::date) OR (hr_interview_schedule::date BETWEEN ' . $a . '::date AND ' . $b . '::date))';
    if ($useApplied) $where[] = 'timestamp::date BETWEEN ' . $p($from) . '::date AND ' . $p($to) . '::date';
}
$res = pg_query_params($con, "SELECT application_number, applicant_name, telephone, email, association, post_select, subject1, subject2, subject3,
        application_status, timestamp, tech_interview_schedule, hr_interview_schedule, online_interview_initiated, no_show,
        supporting_document, identity_verification
    FROM signup WHERE " . implode(' AND ', $where) . " ORDER BY timestamp DESC NULLS LAST", $params);
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

$stageCount = array_fill_keys(array_keys($stageOf), 0);
foreach ($rows as $r) foreach ($stageOf as $stage => $list) if (in_array($r['application_status'], $list, true)) { $stageCount[$stage]++; break; }

// ---------------------------------------------------------------- WhatsApp messages (same texts and choice as before)
function tp_messages($array)
{
    $message1 = "As per the system records, you have not yet completed your identity verification. Please check your registered email address and complete the verification at your convenience. Post that the interview will be scheduled with the technical team of RSSI.";
    $message2 = "Your photo has been rejected in the system due to one or more of the reasons mentioned below:\n\n"
        . "1) The photo is not formal.\n"
        . "2) The background of the photo is not clear.\n"
        . "3) The face is not camera-facing, straight, and formal, or the head or ears are covered.\n\n"
        . "Please log in to your account and re-submit a valid photo for verification.";
    $message3 = "Your identity verification has been REJECTED in the system due to any of the reasons mentioned below:\n\n"
        . "1) The document is invalid.\n"
        . "2) The document is password protected.\n"
        . "3) The National Identifier Number is invalid.\n"
        . "4) Improper scanning of the uploaded document. Please scan the entire document and if the address or any other relevant information is mentioned on the other side, scan both sides of the National Identifier.\n\n"
        . "Please ensure that the scanned document is clearly legible, and re-upload the same.";
    $message4 = "Your document has been successfully verified. You will receive your interview schedule soon.";
    $message5 = "We are pleased to inform you that your interview slot has been successfully booked. Please take note of the following details:\n\n"
        . "Reporting Date & Time: " . (!empty($array['tech_interview_schedule']) && $array['tech_interview_schedule'] !== null
        ? (new DateTime($array['tech_interview_schedule']))->format('d/m/Y h:i a')
        : 'No interview scheduled') . "\n"
        . "Reporting Address: D/1/122, Vinamra Khand, Gomti Nagar, Lucknow, Uttar Pradesh 226010\n\n"
        . "To know more about the interview process and specific instructions, kindly check your registered email ID.\n\n"
        . "We appreciate your interest in joining RSSI NGO and look forward to your participation in the interview process.";
    $message6 = "We are pleased to inform you that your profile has been shortlisted for the HR round. "
        . "You will receive the calendar invite shortly. Please keep checking your registered email ID for more details.";
    $message7 = "Thank you for exploring career opportunities with Rina Shiksha Sahayak Foundation (RSSI). "
        . "We are pleased to inform you that you have successfully completed our initial selection process, and we are delighted to extend an offer to you.\n\n"
        . "We will share the offer letter with you shortly. Upon receipt, please follow the instructions provided to proceed with the next steps.";
    $message8 = "Thank you for taking the time to interview with us. Your feedback is invaluable in helping us improve our recruitment process. "
        . "We would appreciate it if you could share your interview experience by leaving a review on Google.\n\n"
        . "https://g.page/r/CQkWqmErGMS7EAg/review\n\n"
        . "Your insights are important to us, and we are committed to continually enhancing our candidate experience. Thank you for your contribution.";
    $message9 = "Just a quick reminder that your interview for the Faculty position at RSSI NGO is scheduled for today " . (!empty($array['tech_interview_schedule']) && $array['tech_interview_schedule'] !== null
        ? (new DateTime($array['tech_interview_schedule']))->format('d/m/Y h:i a')
        : 'No interview scheduled') . ". Please ensure you arrive on time at the interview location.\n\n"
        . "Please ensure you have the following items with you for the interview:\n"
        . "• Proof of identity\n"
        . "• Educational certificates\n"
        . "• Professional certifications (if any)\n"
        . "• Any other relevant paperwork\n\n"
        . "Please note that the interview process typically takes around 1.5 hours. However, in certain unforeseen circumstances, it may take longer.\n\n"
        . "We look forward to meeting you.";
    $message10 = "Your application has progressed to the online interview stage. Please check your registered email for further details.";
    $message11 = "This is a reminder that the last date for submission of your documents and online interview video is " . (!empty($array['tech_interview_schedule']) && $array['tech_interview_schedule'] !== null
        ? (new DateTime($array['tech_interview_schedule']))->format('d/m/Y')
        : 'not scheduled yet') . ". Please ensure that you complete the submission at the earliest to avoid any inconvenience. If you have already submitted the required documents and video, please disregard this message.";
    return ['1' => $message1, '2' => $message2, '3' => $message3, '4' => $message4, '5' => $message5, '6' => $message6,
        '7' => $message7, '8' => $message8, '9' => $message9, '10' => $message10, '11' => $message11];
}
$tpTitles = ['1' => 'Reminder to complete identity verification', '2' => 'Photo rejected', '3' => 'Verification rejected', '4' => 'Verification approved',
    '5' => 'Interview scheduled', '6' => 'HR interview scheduled', '7' => 'Offer extended', '8' => 'Interview feedback (Google review)',
    '9' => 'Interview reminder (today)', '10' => 'Online interview started', '11' => 'Online interview reminder (today)'];
$tpShort = ['1' => 'ID reminder', '2' => 'Photo rejected', '3' => 'ID rejected', '4' => 'ID approved', '5' => 'Interview booked', '6' => 'HR round',
    '7' => 'Offer', '8' => 'Ask for review', '9' => 'Reminder', '10' => 'Online interview', '11' => 'Reminder'];
function tp_link($array, $text)
{
    $message = "Dear " . $array['applicant_name'] . " (" . $array['application_number'] . "),\n\n" . $text . "\n\n--RSSI\n\n**This is a system generated message.";
    $digits = preg_replace('/\D/', '', (string)$array['telephone']);
    if (strlen($digits) === 10) $digits = '91' . $digits;          // as before, Indian numbers get 91 in front
    elseif (strlen($digits) === 11 && $digits[0] === '0') $digits = '91' . substr($digits, 1);
    return "https://api.whatsapp.com/send?phone=" . $digits . "&text=" . urlencode($message);
}
// Which message to suggest (the same order of checks as before); returns ['main' => key|null, 'reminder' => key|null]
function tp_suggest($array)
{
    $st = $array['application_status'];
    $todayIv = !empty($array['tech_interview_schedule']) && date('Y-m-d', strtotime($array['tech_interview_schedule'])) === date('Y-m-d')
        && (empty($array['no_show']) || $array['no_show'] === 'f');
    $online = ($array['online_interview_initiated'] ?? '') === 't';
    if ($st === 'Technical Interview Completed') return ['main' => '8', 'reminder' => null];
    if ($st === 'HR Interview Scheduled') return ['main' => '6', 'reminder' => null];
    if ($st === 'Offer Extended') return ['main' => '7', 'reminder' => null];
    if ($st === 'Technical Interview Scheduled') return ['main' => $online ? '10' : '5', 'reminder' => $todayIv ? ($online ? '11' : '9') : null];
    if ($todayIv) return ['main' => null, 'reminder' => $online ? '11' : '9'];
    if ($st === 'Identity Verification Failed') return ['main' => '3', 'reminder' => null];
    if (empty($array['supporting_document']) || ($array['identity_verification'] === 'Rejected' && $st !== 'Identity verification document submitted')) return ['main' => '1', 'reminder' => null];
    if ($st === 'Photo Verification Failed') return ['main' => '2', 'reminder' => null];
    if ($st === 'Identity Verification Completed') return ['main' => '4', 'reminder' => null];
    return ['main' => null, 'reminder' => null];
}

$tone = function ($st) {
    if (in_array($st, ['No-Show', 'Photo Verification Failed', 'Identity Verification Failed', 'Not Recommended', 'Offer Not Extended', 'Interview Not Completed'], true)) return 'rejected';
    if (in_array($st, ['Offer Extended', 'Recommended'], true)) return 'ok';
    if (in_array($st, ['On Hold', 'Technical Interview Incomplete', 'HR Interview Incomplete', 'Identity verification document submitted', 'Technical Interview Completed', 'Application Re-Submitted'], true)) return 'waiting';
    if (stripos((string)$st, 'Scheduled') !== false) return 'blue';
    return 'grey';
};
$link = function ($extra = [], $drop = []) {
    $qs = array_merge($_GET, $extra);
    foreach ($drop as $d) unset($qs[$d]);
    return 'talent_pool.php' . ($qs ? '?' . http_build_query($qs) : '');
};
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
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .tp { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .tp-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .tp-btn { border: 0; border-radius: 9px; padding: 6px 13px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; cursor: pointer; }
        .tp-btn.soft { background: var(--soft); color: #374151; }
        .tp-btn.soft:hover { background: #eceff4; color: #111827; }
        .tp-btn.blue { background: var(--blue); color: #fff; }
        .tp-btn.wa { background: #e7f8ee; color: #0b7a3e; }
        .tp-btn.wa:hover { background: #128c4b; color: #fff; }
        .tp-btn.sm { padding: 4px 10px; font-size: 12px; }
        .tp-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; text-decoration: none; }
        .tp-chip.waiting { background: #fef7e0; color: #8a5a00; }
        .tp-chip.ok { background: #e6f4ea; color: #137333; }
        .tp-chip.rejected { background: #fdecea; color: #b3261e; }
        .tp-chip.grey { background: #f1f3f4; color: #5f6368; }
        .tp-chip.blue { background: #e8f0fe; color: #1a56c4; }
        .tp-sub { color: var(--sub); font-size: 13px; }
        .tp-filters { display: grid; grid-template-columns: minmax(220px, 1.4fr) auto auto; gap: 12px 18px; align-items: end; }
        .tp-filters label.k { display: block; font-size: 12px; font-weight: 600; color: var(--sub); margin-bottom: 4px; }
        .tp-dates { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .tp-dates input[type=date] { width: 150px; }
        .tp-pills { display: flex; flex-wrap: wrap; gap: 6px; }
        .tp-pill { border: 1px solid var(--line); background: #fff; border-radius: 20px; padding: 4px 12px; font-size: 13px; font-weight: 600; color: #374151; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; cursor: pointer; user-select: none; }
        .tp-pill:hover { background: var(--soft); }
        .tp-pill.on, .tp-pill:has(input:checked) { background: #e8f0fe; border-color: #c6dafc; color: #1a56c4; }
        .tp-pill input { display: none; }
        .tp-status-box summary { cursor: pointer; }
        .tp-statuses { margin-top: 10px; padding-top: 14px; border-top: 1px solid var(--line); display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
        .tp-statuses .grp { display: flex; flex-direction: column; gap: 5px; align-items: flex-start; }
        .tp-statuses .grp b { font-size: 12px; color: var(--sub); text-transform: uppercase; letter-spacing: .03em; }
        .tp-statuses .tp-pill { font-size: 12px; padding: 3px 10px; font-weight: 500; }
        .tp-funnel { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; margin-bottom: 18px; }
        .tp-stage { background: #fff; border-radius: 14px; padding: 12px 14px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); text-decoration: none; color: inherit; border: 2px solid transparent; }
        .tp-stage:hover { border-color: #c6dafc; }
        .tp-stage .k { font-size: 12px; color: var(--sub); font-weight: 600; }
        .tp-stage .v { font-size: 24px; font-weight: 700; color: #111827; }
        .tp-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .tp-table th { color: var(--sub); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; padding: 8px 10px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .tp-table th[data-sort] { cursor: pointer; }
        .tp-table th[data-sort]::after { content: ' ↕'; color: #c3cfe2; }
        .tp-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .tp-table tr:last-child td { border-bottom: 0; }
        .tp-name { font-weight: 600; color: #111827; text-decoration: none; }
        .tp-name:hover { color: var(--blue); }
        .tp-today { background: #fef7e0; color: #8a5a00; font-weight: 700; border-radius: 6px; padding: 1px 6px; }
        .tp-acts { display: flex; gap: 6px; justify-content: flex-end; align-items: center; flex-wrap: wrap; }
        .tp-menu .dropdown-menu { max-height: 340px; overflow: auto; font-size: 13px; }
        .tp-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .tp-empty i { font-size: 34px; display: block; margin-bottom: 8px; color: #c3cfe2; }
        @media (max-width: 1100px) {
            .tp-filters { grid-template-columns: minmax(0, 1fr); }
            .tp-statuses { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 760px) {
            .tp-funnel { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .tp-table thead { display: none; }
            .tp-table tr { display: block; border-bottom: 1px solid var(--line); padding: 10px 0; }
            .tp-table td { display: block; border: 0; padding: 3px 0; }
            .tp-table td.hide-sm { display: none; }
            .tp-acts { justify-content: flex-start; margin-top: 6px; }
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
        </div>

        <section class="section tp">
            <!-- Filters -->
            <form class="tp-card" method="get" action="talent_pool.php" id="tpForm">
                <div class="tp-filters">
                    <div>
                        <label class="k" for="tpQ">Search</label>
                        <input class="form-control" id="tpQ" name="q" value="<?php echo $h($q); ?>" placeholder="Name, application number, phone or email">
                    </div>
                    <div>
                        <label class="k">Applied between</label>
                        <div class="tp-dates">
                            <input type="date" class="form-control" name="from" value="<?php echo $h($from); ?>" max="<?php echo date('Y-m-d'); ?>" <?php echo $anyTime ? 'disabled' : ''; ?>>
                            <span class="tp-sub">to</span>
                            <input type="date" class="form-control" name="to" value="<?php echo $h($to); ?>" max="<?php echo date('Y-m-d'); ?>" <?php echo $anyTime ? 'disabled' : ''; ?>>
                            <label class="tp-pill"><input type="checkbox" name="any_time" value="1" id="tpAny" <?php echo $anyTime ? 'checked' : ''; ?>> Any time</label>
                        </div>
                    </div>
                    <div>
                        <label class="k">Interview on</label>
                        <div class="tp-pills">
                            <?php foreach (['' => 'Any', 'today' => 'Today', 'tomorrow' => 'Tomorrow', 'week' => 'This week', 'next7' => 'Next 7 days', 'custom' => 'Pick dates'] as $k => $label): ?>
                                <label class="tp-pill"><input type="radio" name="iv" value="<?php echo $k; ?>" <?php echo $iv === $k ? 'checked' : ''; ?>> <?php echo $label; ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="tp-dates mt-2" id="tpIvCustom" <?php echo $iv === 'custom' ? '' : 'hidden'; ?>>
                            <input type="date" class="form-control" name="iv_from" value="<?php echo $h($iv === 'custom' ? $ivFrom : ''); ?>">
                            <span class="tp-sub">to</span>
                            <input type="date" class="form-control" name="iv_to" value="<?php echo $h($iv === 'custom' ? $ivTo : ''); ?>">
                        </div>
                    </div>
                </div>
                <details class="tp-status-box" id="tpStatusBox" <?php echo $statuses ? 'open' : ''; ?>>
                    <summary class="tp-sub fw-semibold mt-3">Status<?php echo $statuses ? ' · ' . count($statuses) . ' selected' : ' · any'; ?></summary>
                <div class="tp-statuses">
                    <?php foreach ($stageOf as $stage => $list): ?>
                        <div class="grp"><b><?php echo $h($stage); ?></b>
                            <?php foreach ($list as $s): ?>
                                <label class="tp-pill"><input type="checkbox" name="status[]" value="<?php echo $h($s); ?>" <?php echo in_array($s, $statuses, true) ? 'checked' : ''; ?>> <?php echo $h($s); ?></label>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                </details>
                <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
                    <button class="tp-btn blue" type="submit"><i class="bi bi-funnel"></i> Apply filters</button>
                    <a class="tp-btn soft" href="talent_pool.php">Reset</a>
                    <span class="tp-sub">
                        <?php if ($q !== ''): ?>Searching by name or number looks at every active application; other filters are ignored.
                        <?php elseif ($iv !== ''): ?>Showing interviews <?php echo $ivFrom === $ivTo ? 'on ' . $h($fmt($ivFrom, 'd M')) : 'from ' . $h($fmt($ivFrom, 'd M')) . ' to ' . $h($fmt($ivTo, 'd M')); ?>, whenever they applied.
                        <?php elseif ($anyTime): ?>Showing applications from any date.
                        <?php else: ?>Showing applications from <?php echo $h($fmt($from, 'd M Y')); ?> to <?php echo $h($fmt($to, 'd M Y')); ?>.<?php endif; ?>
                    </span>
                </div>
            </form>

            <!-- Where these applicants are -->
            <div class="tp-funnel">
                <?php foreach ($stageCount as $stage => $n): ?>
                    <a class="tp-stage" href="<?php echo $h($link(['status' => $stageOf[$stage]], ['q'])); ?>" title="Show only <?php echo $h(strtolower($stage)); ?>">
                        <div class="k"><?php echo $h($stage); ?></div>
                        <div class="v"><?php echo $n; ?></div>
                    </a>
                <?php endforeach; ?>
            </div>

            <div class="tp-card">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <strong><?php echo count($rows); ?> application<?php echo count($rows) === 1 ? '' : 's'; ?></strong>
                    <?php if (count($rows) > 15): ?><input class="form-control form-control-sm" style="max-width:240px" id="tpQuick" placeholder="Quick find in this list"><?php endif; ?>
                </div>
                <?php if (!$rows): ?>
                    <div class="tp-empty"><i class="bi bi-people"></i>No applications match these filters.</div>
                <?php else: ?>
                    <table class="tp-table" id="tpTable">
                        <thead>
                            <tr>
                                <th data-sort="applied">Applicant</th>
                                <th class="hide-sm">Applied for</th>
                                <th>Status</th>
                                <th data-sort="iv">Next interview</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $r):
                                $msgs = tp_messages($r);
                                $sug = tp_suggest($r);
                                $st = (string)$r['application_status'];
                                // The interview that matters now (same rule as before)
                                $ivTs = null; $ivKind = '';
                                if (!empty($r['hr_interview_schedule']) && in_array($st, ['HR Interview Scheduled', 'Recommended'], true)) { $ivTs = $r['hr_interview_schedule']; $ivKind = 'HR'; }
                                elseif (!empty($r['tech_interview_schedule']) && empty($r['hr_interview_schedule']) && in_array($st, ['Technical Interview Scheduled', 'Technical Interview Completed'], true)) { $ivTs = $r['tech_interview_schedule']; $ivKind = 'Technical'; }
                                $isToday = $ivTs && date('Y-m-d', strtotime($ivTs)) === date('Y-m-d');
                                $ivPage = !empty($r['hr_interview_schedule']) ? 'hr_interview.php' : ((!empty($r['tech_interview_schedule']) && !in_array($st, ['No-Show', 'Interview Not Completed'], true)) ? 'technical_interview.php' : null);
                                $subjects = implode(', ', array_filter([trim((string)$r['subject1']), trim((string)$r['subject2']), trim((string)$r['subject3'])]));
                                $search = strtolower($r['applicant_name'] . ' ' . $r['application_number'] . ' ' . $r['telephone'] . ' ' . $st . ' ' . $r['association'] . ' ' . $r['post_select']);
                            ?>
                                <tr data-applied="<?php echo $h($r['timestamp']); ?>" data-iv="<?php echo $h($ivTs ?? ''); ?>" data-find="<?php echo $h($search); ?>">
                                    <td>
                                        <a class="tp-name" href="applicant_profile.php?application_number=<?php echo urlencode($r['application_number']); ?>"><?php echo $h($r['applicant_name']); ?></a>
                                        <div class="tp-sub"><?php echo $h($r['application_number']); ?> · applied <?php echo $h($fmt($r['timestamp'], 'd M Y')); ?></div>
                                    </td>
                                    <td class="hide-sm">
                                        <?php echo $h(trim($r['association'] . ($r['post_select'] ? ' · ' . $r['post_select'] : ''), ' ·') ?: '–'); ?>
                                        <?php if ($subjects !== ''): ?><div class="tp-sub"><?php echo $h($subjects); ?></div><?php endif; ?>
                                    </td>
                                    <td><span class="tp-chip <?php echo $tone($st); ?>"><?php echo $h($st ?: '–'); ?></span></td>
                                    <td>
                                        <?php if ($ivTs): ?>
                                            <span class="<?php echo $isToday ? 'tp-today' : ''; ?>"><?php echo $h($isToday ? 'Today, ' . date('g:i a', strtotime($ivTs)) : $fmt($ivTs)); ?></span>
                                            <div class="tp-sub"><?php echo $ivKind; ?><?php echo ($ivKind === 'Technical' && ($r['online_interview_initiated'] ?? '') === 't') ? ' · online' : ''; ?></div>
                                        <?php else: ?><span class="tp-sub">–</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="tp-acts">
                                            <?php if ($ivPage): ?><a class="tp-btn soft sm" href="<?php echo $ivPage; ?>?applicationNumber_verify=<?php echo urlencode($r['application_number']); ?>" target="_blank" rel="noopener" title="Open the interview page"><i class="bi bi-clipboard-check"></i> <?php echo $ivPage === 'hr_interview.php' ? 'HR' : 'Interview'; ?></a><?php endif; ?>
                                            <?php if (trim((string)$r['telephone']) !== ''): ?>
                                                <?php if ($sug['main']): ?><a class="tp-btn wa sm" href="<?php echo $h(tp_link($r, $msgs[$sug['main']])); ?>" target="_blank" rel="noopener" title="WhatsApp: <?php echo $h($tpTitles[$sug['main']]); ?>"><i class="bi bi-whatsapp"></i> <?php echo $h($tpShort[$sug['main']]); ?></a><?php endif; ?>
                                                <?php if ($sug['reminder']): ?><a class="tp-btn wa sm" href="<?php echo $h(tp_link($r, $msgs[$sug['reminder']])); ?>" target="_blank" rel="noopener" title="<?php echo $h($tpTitles[$sug['reminder']]); ?>"><i class="bi bi-alarm"></i> Reminder</a><?php endif; ?>
                                                <div class="dropdown tp-menu">
                                                    <button class="tp-btn soft sm" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Other WhatsApp messages"><i class="bi bi-whatsapp"></i><i class="bi bi-chevron-down" style="font-size:10px"></i></button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li><h6 class="dropdown-header">Send on WhatsApp</h6></li>
                                                        <?php foreach ($tpTitles as $k => $title): $k = (string)$k; ?>
                                                            <li><a class="dropdown-item <?php echo ($k === $sug['main'] || $k === $sug['reminder']) ? 'fw-semibold' : ''; ?>" href="<?php echo $h(tp_link($r, $msgs[$k])); ?>" target="_blank" rel="noopener"><?php echo $h($title); ?><?php echo ($k === $sug['main'] || $k === $sug['reminder']) ? ' · suggested' : ''; ?></a></li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = (s, el = document) => el.querySelector(s);
            const form = $('#tpForm');
            // Status chips: open on wide screens, folded on phones unless some are chosen
            if (window.innerWidth > 900) $('#tpStatusBox').open = true;
            // "Any time" switches the applied dates off
            $('#tpAny').addEventListener('change', e => form.querySelectorAll('input[name=from], input[name=to]').forEach(i => i.disabled = e.target.checked));
            // Interview date buttons: apply straight away; "Pick dates" opens two date boxes
            form.querySelectorAll('input[name=iv]').forEach(r => r.addEventListener('change', () => {
                $('#tpIvCustom').hidden = r.value !== 'custom' || !r.checked;
                if (r.value !== 'custom') form.submit();
            }));
            form.querySelectorAll('input[name=iv_to]').forEach(i => i.addEventListener('change', () => form.submit()));
            // Quick find within the list
            const quick = $('#tpQuick');
            if (quick) quick.addEventListener('input', () => {
                const t = quick.value.trim().toLowerCase();
                document.querySelectorAll('#tpTable tbody tr').forEach(tr => tr.hidden = t && !tr.dataset.find.includes(t));
            });
            // Sort by applied date or interview date
            document.querySelectorAll('#tpTable th[data-sort]').forEach(th => {
                let asc = false;
                th.addEventListener('click', () => {
                    asc = !asc;
                    const key = th.dataset.sort;
                    const body = $('#tpTable tbody');
                    const rows = [...body.rows];
                    rows.sort((a, b) => {
                        const x = a.dataset[key] || (asc ? '9999' : ''), y = b.dataset[key] || (asc ? '9999' : '');
                        return asc ? x.localeCompare(y) : y.localeCompare(x);
                    });
                    rows.forEach(r => body.appendChild(r));
                });
            });
        })();
    </script>
</body>

</html>
