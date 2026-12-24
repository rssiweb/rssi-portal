<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("schedule_helper.php");

// Ensure user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Attendance exceptions: an associate asks for a late entry, early exit or a missed punch to be accepted.
 * Rules live in schedule_helper.php (validateExceptionRequest), checked live by check_exception_rule.php while
 * the form is filled in and again here on submit. Requests are reviewed in exception_admin.php.
 *   ?date=YYYY-MM-DD&sub=late-entry|missed-entry|early-exit|missed-exit  opens the form filled in.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
const EX_KINDS = [
    'late-entry'   => ['entry', 'Late entry', 'You came in late', 'bi-alarm', '#b06000', '#fef3e0', 'Time you came in'],
    'missed-entry' => ['entry', 'Missed punch in', 'You came in but did not punch in', 'bi-box-arrow-in-right', '#1a73e8', '#e8f0fe', 'Time you came in'],
    'early-exit'   => ['exit', 'Early exit', 'You had to leave early', 'bi-door-open', '#8e24aa', '#f3e8fd', 'Time you left'],
    'missed-exit'  => ['exit', 'Missed punch out', 'You left but did not punch out', 'bi-box-arrow-right', '#0b8043', '#e6f4ea', 'Time you left'],
];
const EX_MONTH_LIMIT = 3;
const EX_WINDOW_DAYS = 3;

/* ------------------------------------------------------------------ submit */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');
    $now = date('Y-m-d H:i:s');
    $exceptionType = (string)($_POST['exceptionType'] ?? '');
    $subExceptionType = (string)($_POST['subExceptionType'] ?? '');
    $startDateTime = !empty($_POST['startDateTime']) ? (string)$_POST['startDateTime'] : null;
    $endDateTime = !empty($_POST['endDateTime']) ? (string)$_POST['endDateTime'] : null;
    $reason = htmlspecialchars(trim((string)($_POST['reason'] ?? '')), ENT_QUOTES, 'UTF-8');
    $submittedBy = $associatenumber;
    $answer = ['success' => false, 'message' => ''];

    $check = validateExceptionRequest($con, $associatenumber, $exceptionType, $subExceptionType, $startDateTime, $endDateTime);
    if (!$check['valid']) {
        $answer['message'] = $check['message'];
        $answer['code'] = $check['code'];
    } elseif ($reason === '') {
        $answer['message'] = 'Please write the reason.';
        $answer['code'] = 'incomplete';
    } else {
        // keep only the date-time that belongs to the type
        if ($exceptionType === 'entry') $endDateTime = null; else $startDateTime = null;
        $day = substr($startDateTime ?: $endDateTime, 0, 10);

        // one request per type and day, unless the earlier one was rejected
        $dup = pg_query_params($con, "SELECT id, status FROM exception_requests
                WHERE submitted_by = $1 AND exception_type = $2 AND sub_exception_type = $3
                  AND COALESCE(start_date_time, end_date_time)::date = $4::date AND status <> 'Rejected' LIMIT 1",
            [$submittedBy, $exceptionType, $subExceptionType, $day]);
        if ($dup && pg_num_rows($dup) > 0) {
            $d = pg_fetch_assoc($dup);
            $answer['message'] = 'You already asked for this on ' . date('j M Y', strtotime($day)) . ' (request #' . $d['id'] . ', ' . strtolower($d['status']) . '). Only a rejected request can be sent again.';
            $answer['code'] = 'duplicate';
        } else {
            $ins = pg_query_params($con, "INSERT INTO exception_requests
                    (exception_type, sub_exception_type, start_date_time, end_date_time, reason, submitted_on, submitted_by, status)
                VALUES ($1, $2, $3, $4, $5, $6, $7, 'Pending') RETURNING id",
                [$exceptionType, $subExceptionType, $startDateTime, $endDateTime, $reason, $now, $submittedBy]);
            if (!$ins) {
                error_log('[exception-portal] ' . pg_last_error($con));
                $answer['message'] = 'Could not send the request. Please try again.';
            } else {
                $requestId = pg_fetch_result($ins, 0, 'id');
                if (!empty($email)) {
                    sendEmail("exceptionapply", array(
                        "id" => $requestId,
                        "submittedBy" => $submittedBy,
                        "applicantname" => @$fullname,
                        "dateTime" => date("d/m/Y g:i a", strtotime($startDateTime ?: $endDateTime)),
                        "exceptionType" => $subExceptionType,
                        "reason" => $reason,
                        "now" => date("d/m/Y g:i a", strtotime($now))
                    ), $email);
                }
                $answer = ['success' => true, 'id' => (int)$requestId,
                    'message' => 'Request #' . $requestId . ' sent. Your supervisor will review it; you will get an email when it is decided.'];
            }
        }
    }
    if ($ajax) { header('Content-Type: application/json'); echo json_encode($answer); exit; }
    $_SESSION['ex_flash'] = $answer;
    header('Location: exception-portal.php');
    exit;
}
$flash = $_SESSION['ex_flash'] ?? null;
unset($_SESSION['ex_flash']);

/* ------------------------------------------------------------------ what to show */
$q = function (string $sql, array $p = []) use ($con) {
    $r = @pg_query_params($con, $sql, $p);
    return $r ? (pg_fetch_all($r) ?: []) : [];
};
$mine = $q("SELECT id, exception_type, sub_exception_type, start_date_time, end_date_time, reason, submitted_on, status, reviewer_remarks
            FROM exception_requests WHERE submitted_by = $1 ORDER BY submitted_on DESC NULLS LAST, id DESC LIMIT 12", [(string)$associatenumber]);
// requests that count towards the monthly limit, for this month and last month (the window can reach back into it)
$used = [];
foreach ($q("SELECT TO_CHAR(COALESCE(start_date_time, end_date_time), 'YYYY-MM') AS m, COUNT(*) AS n FROM exception_requests
             WHERE submitted_by = $1 AND status IN ('Pending', 'Approved', 'Under review')
               AND COALESCE(start_date_time, end_date_time) >= DATE_TRUNC('month', CURRENT_DATE - INTERVAL '1 month')
             GROUP BY 1", [(string)$associatenumber]) as $r) $used[$r['m']] = (int)$r['n'];
$thisMonth = date('Y-m');
$usedNow = $used[$thisMonth] ?? 0;

// days from the attendance report that still need something (attendance_alerts.php)
$todo = [];
try {
    if (is_file(__DIR__ . '/attendance_alerts.php')) {
        require_once __DIR__ . '/attendance_alerts.php';
        if (function_exists('att_my_open_items')) $todo = array_values(array_filter(att_my_open_items($con, (string)$associatenumber), fn($i) => $i['open']));
    }
} catch (Throwable $e) { error_log('[exception-portal] ' . $e->getMessage()); }
$keyToSub = ['missout' => 'missed-exit', 'absent' => 'missed-entry', 'halfmiss' => 'missed-entry', 'latehalf' => 'late-entry', 'late' => 'late-entry', 'early' => 'early-exit'];

$minDate = date('Y-m-d', strtotime('-' . EX_WINDOW_DAYS . ' days'));
$startSub = isset(EX_KINDS[$_GET['sub'] ?? '']) ? $_GET['sub'] : '';
$startDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') && $_GET['date'] >= $minDate ? $_GET['date'] : '';
$statusChip = function (?string $s) {
    $m = ['Approved' => ['ok', 'bi-check-circle-fill'], 'Rejected' => ['bad', 'bi-x-circle-fill'], 'Pending' => ['wait', 'bi-hourglass-split'], 'Under review' => ['wait', 'bi-eye']];
    [$c, $i] = $m[$s] ?? ['none', 'bi-circle'];
    return '<span class="ex-chip ' . $c . '"><i class="bi ' . $i . '"></i> ' . htmlspecialchars($s ?: 'Pending') . '</span>';
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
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
        .ex { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; }
        .ex-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 20px; margin-bottom: 18px; }
        .ex-card h2 { font-size: 17px; font-weight: 600; color: var(--ink); margin: 0 0 4px; }
        .ex-card .lead-sub { color: var(--sub); font-size: 13.5px; margin: 0 0 16px; }
        .ex-step { font-size: 12px; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; color: #6b7280; margin: 18px 0 8px; display: flex; gap: 8px; align-items: center; }
        .ex-step b { width: 20px; height: 20px; border-radius: 50%; background: #e8f0fe; color: #1967d2; display: grid; place-items: center; font-size: 11px; }
        .ex-step:first-of-type { margin-top: 4px; }
        /* kind tiles */
        .ex-kinds { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
        .ex-kind { border: 1px solid #dde3ea; border-radius: 14px; padding: 12px; display: flex; gap: 11px; align-items: center; cursor: pointer; background: #fff; text-align: left; transition: border-color .15s, background .15s; }
        .ex-kind:hover { border-color: #b9c3d0; }
        .ex-kind input { display: none; }
        .ex-kind .ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; font-size: 19px; flex: none; }
        .ex-kind .t { font-weight: 600; color: var(--ink); font-size: 14.5px; }
        .ex-kind .d { font-size: 12.5px; color: var(--sub); }
        .ex-kind:has(input:checked) { border-color: #1a73e8; background: #f3f7ff; box-shadow: 0 0 0 1px #1a73e8 inset; }
        /* date / time */
        .ex-when { display: grid; grid-template-columns: 1.2fr 1fr; gap: 10px; }
        .ex-when label { font-size: 13px; color: #374151; font-weight: 500; margin-bottom: 4px; }
        .ex-days { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
        .ex-day { border: 1px solid #dde3ea; border-radius: 10px; background: #fff; padding: 5px 10px; font-size: 13px; line-height: 1.2; text-align: center; min-width: 64px; }
        .ex-day small { display: block; color: var(--sub); font-size: 11px; }
        .ex-day.on { border-color: #1a73e8; background: #e8f0fe; color: #1967d2; }
        .ex-day.on small { color: #1967d2; }
        .ex-hint { border-radius: 12px; padding: 10px 12px; font-size: 13.5px; margin-top: 10px; display: none; gap: 9px; align-items: flex-start; }
        .ex-hint.on { display: flex; }
        .ex-hint i { margin-top: 1px; }
        .ex-hint.info { background: #f1f6fe; color: #1e4b8f; }
        .ex-hint.ok { background: #e6f4ea; color: #0d5323; }
        .ex-hint.bad { background: #fdecea; color: #8c1d18; }
        .ex-hint.warn { background: #fff4d6; color: #6b4500; }
        .ex-hint a { color: inherit; font-weight: 600; }
        .ex-count { font-size: 12px; color: var(--sub); text-align: right; margin-top: 4px; }
        .ex-reasons { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
        .ex-reasons button { border: 1px solid #dde3ea; background: var(--soft); border-radius: 20px; font-size: 12.5px; padding: 3px 11px; color: #374151; }
        .ex-reasons button:hover { background: #eef2f8; }
        .ex-send { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--line); }
        .ex-send .summary { flex: 1 1 240px; font-size: 13.5px; color: var(--sub); }
        .ex-send .summary b { color: var(--ink); }
        .ex-send .btn { border-radius: 12px; padding: 9px 20px; font-weight: 600; }
        .ex-done { text-align: center; padding: 26px 10px 10px; }
        .ex-done i.big { font-size: 46px; color: #34a853; }
        /* side */
        .ex-meter { display: flex; gap: 6px; margin: 10px 0 6px; }
        .ex-meter i { flex: 1; height: 8px; border-radius: 4px; background: #e8eaed; }
        .ex-meter i.f { background: #1a73e8; }
        .ex-meter.full i.f { background: #e37400; }
        .ex-todo { display: flex; gap: 10px; align-items: center; padding: 10px 0; border-top: 1px solid var(--line); }
        .ex-todo:first-of-type { border-top: 0; }
        .ex-date { width: 48px; text-align: center; border-radius: 10px; background: var(--soft); padding: 4px 0; line-height: 1.1; flex: none; }
        .ex-date b { display: block; font-size: 17px; color: var(--ink); }
        .ex-date span { font-size: 10.5px; color: var(--sub); text-transform: uppercase; }
        .ex-todo .what { flex: 1; min-width: 0; font-size: 13.5px; }
        .ex-todo .what b { display: block; font-weight: 600; color: var(--ink); }
        .ex-todo .what span { color: var(--sub); font-size: 12.5px; }
        .ex-left { font-size: 11.5px; font-weight: 600; border-radius: 20px; padding: 1px 8px; white-space: nowrap; }
        .ex-left.now { background: #fde7e7; color: #b42318; }
        .ex-left.soon { background: #fff1d6; color: #9a5b00; }
        .ex-left.ok { background: #e6f4ea; color: #137333; }
        .ex-btn { border: 0; border-radius: 9px; padding: 5px 11px; font-size: 13px; font-weight: 600; background: #e8f0fe; color: #1967d2; white-space: nowrap; text-decoration: none; }
        .ex-btn:hover { background: #d7e5fd; color: #174ea6; }
        .ex-req { padding: 11px 0; border-top: 1px solid var(--line); font-size: 13.5px; }
        .ex-req:first-of-type { border-top: 0; }
        .ex-req .top { display: flex; gap: 8px; align-items: center; justify-content: space-between; }
        .ex-req .top b { font-weight: 600; color: var(--ink); }
        .ex-req .sub { color: var(--sub); font-size: 12.5px; margin-top: 2px; }
        .ex-req .note { font-size: 12.5px; margin-top: 5px; border-radius: 8px; padding: 4px 9px; background: var(--soft); color: #374151; }
        .ex-req .note.bad { background: #fdecea; color: #8c1d18; }
        .ex-req.fresh { animation: exflash 2.6s ease 1; border-radius: 10px; }
        @keyframes exflash { 0%, 60% { background: #fff8e1; } 100% { background: transparent; } }
        .ex-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; font-weight: 600; border-radius: 20px; padding: 2px 9px; white-space: nowrap; }
        .ex-chip.ok { background: #e6f4ea; color: #137333; } .ex-chip.wait { background: #fff4d6; color: #8a5a00; }
        .ex-chip.bad { background: #fdecea; color: #b3261e; } .ex-chip.none { background: #f1f3f4; color: #5f6368; }
        .ex-empty { color: var(--sub); font-size: 13.5px; padding: 6px 0; }
        .ex-rules { font-size: 13px; color: #4b5563; padding-left: 0; list-style: none; margin: 0; }
        .ex-rules li { display: flex; gap: 8px; padding: 4px 0; }
        .ex-rules i { color: #1a73e8; }
        @media (max-width: 576px) {
            .ex-card { padding: 16px; }
            .ex-kinds { grid-template-columns: 1fr; }
            .ex-when { grid-template-columns: 1fr; }
            .ex-send .btn { width: 100%; }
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

        <section class="section ex">
            <div class="row">
                <div class="col-lg-7">
                    <div class="ex-card" id="exFormCard">
                        <?php if ($flash): ?>
                            <div class="alert <?php echo $flash['success'] ? 'alert-success' : 'alert-danger'; ?> py-2"><?php echo $h($flash['message']); ?></div>
                        <?php endif; ?>
                        <h2>Ask for an attendance exception</h2>
                        <p class="lead-sub">For a day you came late, left early or forgot to punch. Ask within <?php echo EX_WINDOW_DAYS; ?> days of that day.</p>

                        <form id="exForm" method="post" action="exception-portal.php" novalidate>
                            <input type="hidden" name="exceptionType" id="exType">
                            <input type="hidden" name="startDateTime" id="exStart">
                            <input type="hidden" name="endDateTime" id="exEnd">

                            <div class="ex-step"><b>1</b> What happened?</div>
                            <div class="ex-kinds" role="radiogroup" aria-label="What happened">
                                <?php foreach (EX_KINDS as $k => [$type, $title, $desc, $icon, $c, $bg]): ?>
                                    <label class="ex-kind"><input type="radio" name="subExceptionType" value="<?php echo $k; ?>" <?php echo $startSub === $k ? 'checked' : ''; ?>>
                                        <span class="ico" style="color:<?php echo $c; ?>;background:<?php echo $bg; ?>"><i class="bi <?php echo $icon; ?>"></i></span>
                                        <span><span class="t d-block"><?php echo $h($title); ?></span><span class="d"><?php echo $h($desc); ?></span></span></label>
                                <?php endforeach; ?>
                            </div>

                            <div class="ex-step"><b>2</b> When?</div>
                            <div class="ex-days" id="exDays">
                                <?php for ($i = 0; $i <= EX_WINDOW_DAYS; $i++): $d = date('Y-m-d', strtotime("-$i days")); ?>
                                    <button type="button" class="ex-day" data-date="<?php echo $d; ?>"><?php echo $i === 0 ? 'Today' : ($i === 1 ? 'Yesterday' : date('D', strtotime($d))); ?><small><?php echo date('j M', strtotime($d)); ?></small></button>
                                <?php endfor; ?>
                            </div>
                            <div class="ex-when">
                                <div><label for="exDate">Date</label><input type="date" class="form-control" id="exDate" min="<?php echo $minDate; ?>" value="<?php echo $h($startDate); ?>"></div>
                                <div><label for="exTime" id="exTimeLabel">Time</label><input type="time" class="form-control" id="exTime"></div>
                            </div>
                            <div class="ex-hint info" id="exSched"><i class="bi bi-calendar-week"></i><span></span></div>
                            <div class="ex-hint" id="exCheck"><i class="bi"></i><span></span></div>

                            <div class="ex-step"><b>3</b> Why?</div>
                            <div class="ex-reasons" id="exQuick"></div>
                            <textarea class="form-control" id="exReason" name="reason" rows="3" maxlength="500" placeholder="A short, clear reason. For example: Bus was late because of road work near the centre."></textarea>
                            <div class="ex-count"><span id="exChars">0</span>/500</div>

                            <div class="ex-hint warn" id="exLimit"><i class="bi bi-exclamation-triangle"></i><div><span></span>
                                    <label class="d-flex gap-2 mt-1" style="font-weight:500"><input type="checkbox" class="form-check-input mt-0" id="exLimitOk"> Send it for review anyway</label></div></div>

                            <div class="ex-send">
                                <div class="summary" id="exSummary">Choose what happened, the day and the time.</div>
                                <button type="submit" class="btn btn-primary" id="exSubmit" disabled><i class="bi bi-send me-1"></i> Send request</button>
                            </div>
                        </form>

                        <div class="ex-done" id="exDone" hidden>
                            <i class="bi bi-check-circle-fill big"></i>
                            <h2 class="mt-2" id="exDoneTitle">Request sent</h2>
                            <p class="lead-sub mb-3" id="exDoneText"></p>
                            <button type="button" class="btn btn-light" id="exAgain"><i class="bi bi-plus-lg"></i> Ask for another</button>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <?php if ($todo): ?>
                        <div class="ex-card">
                            <h2><i class="bi bi-calendar-x text-danger me-1"></i> Days that need attention</h2>
                            <p class="lead-sub">From your attendance this month. Fix them before the window closes.</p>
                            <?php foreach ($todo as $it):
                                $sub = $keyToSub[$it['key']] ?? '';
                                $cls = $it['days_left'] <= 0 ? 'now' : ($it['days_left'] === 1 ? 'soon' : 'ok'); ?>
                                <div class="ex-todo">
                                    <div class="ex-date"><b><?php echo date('j', strtotime($it['date'])); ?></b><span><?php echo date('D', strtotime($it['date'])); ?></span></div>
                                    <div class="what"><b><?php echo $h($it['label']); ?></b><span class="ex-left <?php echo $cls; ?>"><?php echo $h(att_left_text($it['days_left'])); ?></span></div>
                                    <?php if ($sub): ?><button type="button" class="ex-btn" data-fill-date="<?php echo $h($it['date']); ?>" data-fill-sub="<?php echo $sub; ?>">Fix this</button>
                                    <?php elseif (!empty($it['leave'])): ?><a class="ex-btn" href="leave.php">Apply leave</a><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="ex-card">
                        <h2>This month</h2>
                        <div class="ex-meter <?php echo $usedNow >= EX_MONTH_LIMIT ? 'full' : ''; ?>"><?php for ($i = 0; $i < EX_MONTH_LIMIT; $i++): ?><i class="<?php echo $i < $usedNow ? 'f' : ''; ?>"></i><?php endfor; ?></div>
                        <div style="font-size:13.5px;color:#4b5563"><?php echo $usedNow >= EX_MONTH_LIMIT
                            ? '<b>' . $usedNow . ' of ' . EX_MONTH_LIMIT . ' used.</b> More can still be sent, but your supervisor will see you are over the limit.'
                            : '<b>' . $usedNow . ' of ' . EX_MONTH_LIMIT . '</b> exceptions used. Pending and approved requests count; rejected ones do not.'; ?></div>
                    </div>

                    <div class="ex-card">
                        <h2>Your requests</h2>
                        <?php if (!$mine): ?>
                            <div class="ex-empty">You have not asked for any exceptions yet.</div>
                        <?php endif; ?>
                        <?php foreach ($mine as $r):
                            $kind = EX_KINDS[$r['sub_exception_type']] ?? null;
                            $when = $r['start_date_time'] ?: $r['end_date_time']; ?>
                            <div class="ex-req" id="req-<?php echo (int)$r['id']; ?>">
                                <div class="top"><b><?php echo $h($kind ? $kind[1] : ucwords(str_replace('-', ' ', (string)$r['sub_exception_type']))); ?></b><?php echo $statusChip($r['status']); ?></div>
                                <div class="sub"><?php echo $when ? date('D, j M Y · g:i a', strtotime($when)) : ''; ?> · #<?php echo (int)$r['id']; ?></div>
                                <?php if (trim((string)$r['reviewer_remarks']) !== ''): ?><div class="note <?php echo $r['status'] === 'Rejected' ? 'bad' : ''; ?>"><i class="bi bi-chat-left-text me-1"></i><?php echo $h($r['reviewer_remarks']); ?></div><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="ex-card">
                        <h2>Good to know</h2>
                        <ul class="ex-rules">
                            <li><i class="bi bi-calendar-check"></i> Ask for today, a future day, or up to <?php echo EX_WINDOW_DAYS; ?> days back.</li>
                            <li><i class="bi bi-alarm"></i> A late entry can be up to 1 hour after your reporting time. Later than that, apply for leave.</li>
                            <li><i class="bi bi-door-open"></i> An early exit can be up to 1 hour before your exit time. Earlier than that, apply for leave.</li>
                            <li><i class="bi bi-123"></i> Up to <?php echo EX_MONTH_LIMIT; ?> exceptions a month. One request per type per day.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = (s, el = document) => el.querySelector(s);
            const $$ = (s, el = document) => [...el.querySelectorAll(s)];
            const KINDS = <?php echo json_encode(array_map(fn($k) => ['type' => $k[0], 'title' => $k[1], 'timeLabel' => $k[6]], EX_KINDS)); ?>;
            const USED = <?php echo json_encode((object)$used); ?>, LIMIT = <?php echo EX_MONTH_LIMIT; ?>;
            const QUICK = {
                'late-entry': ['Traffic or transport delay', 'Health issue in the morning', 'Family emergency'],
                'missed-entry': ['Forgot to punch in', 'Punch device or app was not working', 'Was on field work'],
                'early-exit': ['Health issue', 'Family emergency', 'Official work outside the centre'],
                'missed-exit': ['Forgot to punch out', 'Punch device or app was not working', 'Left for field work']
            };
            const form = $('#exForm'), dateIn = $('#exDate'), timeIn = $('#exTime'), reason = $('#exReason'), btn = $('#exSubmit');
            let checkOk = false, seq = 0, schedFor = '';
            const fmtDay = (d) => new Date(d + 'T00:00').toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' });
            const fmtTime = (t) => { if (!t) return ''; const [H, M] = t.split(':').map(Number); return ((H % 12) || 12) + ':' + String(M).padStart(2, '0') + ' ' + (H < 12 ? 'AM' : 'PM'); };
            const addMin = (t, m) => { const [H, M] = t.split(':').map(Number); const x = H * 60 + M + m; return String(Math.floor((x + 1440) % 1440 / 60)).padStart(2, '0') + ':' + String((x + 1440) % 60).padStart(2, '0'); };
            const sub = () => (form.querySelector('input[name=subExceptionType]:checked') || {}).value || '';
            function hint(id, cls, icon, html) { const el = $(id); el.className = 'ex-hint ' + (html ? cls + ' on' : ''); if (icon) $('i', el).className = 'bi ' + icon; $('span', el).innerHTML = html || ''; }

            function sync() {
                const s = sub(), k = KINDS[s];
                $('#exType').value = k ? k.type : '';
                $('#exTimeLabel').textContent = k ? k.timeLabel : 'Time';
                const v = dateIn.value && timeIn.value ? dateIn.value + 'T' + timeIn.value : '';
                $('#exStart').value = k && k.type === 'entry' ? v : '';
                $('#exEnd').value = k && k.type === 'exit' ? v : '';
                $$('.ex-day').forEach(b => b.classList.toggle('on', b.dataset.date === dateIn.value));
                // quick reasons
                $('#exQuick').innerHTML = (QUICK[s] || []).map(r => `<button type="button">${r}</button>`).join('');
                // monthly limit for the chosen day's month
                const m = dateIn.value ? dateIn.value.slice(0, 7) : '';
                const n = m ? (USED[m] || 0) : 0;
                const over = m && n >= LIMIT;
                hint('#exLimit', 'warn', 'bi-exclamation-triangle', over ? `You already have <b>${n}</b> pending or approved exceptions in ${new Date(m + '-01T00:00').toLocaleDateString('en-IN', { month: 'long' })}. The limit is ${LIMIT} a month.` : '');
                if (over) $('#exLimit').classList.add('on'); // keeps the checkbox inside visible
                $('#exLimit').querySelector('label').style.display = over ? 'flex' : 'none';
                const ready = k && v && checkOk && reason.value.trim() && (!over || $('#exLimitOk').checked);
                btn.disabled = !ready;
                $('#exSummary').innerHTML = k && v ? `<b>${k.title}</b> on <b>${fmtDay(dateIn.value)}</b> at <b>${fmtTime(timeIn.value)}</b>` + (reason.value.trim() ? '' : '. Now add the reason.') : 'Choose what happened, the day and the time.';
                $('#exChars').textContent = reason.value.length;
            }
            async function ask(params) {
                const r = await fetch('check_exception_rule.php?' + new URLSearchParams(params), { cache: 'no-store', credentials: 'same-origin' });
                return r.json();
            }
            // the schedule for that day, so people know the limits before they type a time
            async function loadSchedule() {
                const s = sub(), k = KINDS[s];
                if (!k || !dateIn.value || schedFor === s + dateIn.value) return;
                schedFor = s + dateIn.value;
                const my = ++seq;
                if (s.startsWith('missed')) { hint('#exSched', 'info', '', ''); timeIn.removeAttribute('max'); timeIn.removeAttribute('min'); return; }
                try {
                    const probe = dateIn.value + (k.type === 'entry' ? 'T00:00' : 'T23:59');
                    const d = await ask({ exception_type: k.type, sub_type: s, start: k.type === 'entry' ? probe : '', end: k.type === 'exit' ? probe : '' });
                    if (my !== seq) return;
                    timeIn.removeAttribute('max'); timeIn.removeAttribute('min');
                    if (d.code === 'no_schedule' || d.code === 'window') { hint('#exSched', 'bad', 'bi-calendar-x', d.message); return; }
                    if (s === 'late-entry' && d.reporting_time) {
                        const lim = addMin(d.reporting_time.slice(0, 5), 60); timeIn.max = lim;
                        hint('#exSched', 'info', 'bi-calendar-week', `Your reporting time on ${fmtDay(dateIn.value)} is <b>${fmtTime(d.reporting_time)}</b>. A late entry can be up to <b>${fmtTime(lim)}</b>.`);
                    } else if (s === 'early-exit' && d.exit_time) {
                        const lim = addMin(d.exit_time.slice(0, 5), -60); timeIn.min = lim;
                        hint('#exSched', 'info', 'bi-calendar-week', `Your exit time on ${fmtDay(dateIn.value)} is <b>${fmtTime(d.exit_time)}</b>. An early exit can be from <b>${fmtTime(lim)}</b>.`);
                    } else hint('#exSched', 'info', '', '');
                } catch (e) { hint('#exSched', 'info', '', ''); }
            }
            // the real check: same rules the server uses when the request is sent
            async function check() {
                checkOk = false; sync();
                const s = sub(), k = KINDS[s];
                if (!k || !dateIn.value || !timeIn.value) { hint('#exCheck', '', '', ''); return; }
                const my = ++seq;
                try {
                    const d = await ask({ exception_type: k.type, sub_type: s, start: $('#exStart').value, end: $('#exEnd').value });
                    if (my !== seq) return;
                    if (d.valid) { checkOk = true; hint('#exCheck', 'ok', 'bi-check-circle-fill', 'This day and time can be asked for.'); }
                    else {
                        let msg = d.message;
                        if (d.code === 'window' || d.code === 'no_schedule') hint('#exSched', '', '', '');   // said once, below
                        if (d.code === 'late' || d.code === 'early') msg += ' <a href="leave.php">Apply for leave</a>';
                        if (d.code === 'unauthorized') msg = 'Your session has ended. Please <a href="index.php">log in again</a>.';
                        hint('#exCheck', d.code === 'incomplete' ? '' : 'bad', 'bi-x-circle-fill', d.code === 'incomplete' ? '' : msg);
                    }
                } catch (e) { checkOk = true; hint('#exCheck', '', '', ''); }  // the server checks again on send
                sync();
            }
            form.addEventListener('change', (e) => {
                if (e.target.name === 'subExceptionType') { schedFor = ''; loadSchedule().then(check); }
                else if (e.target === dateIn) { loadSchedule().then(check); }
                else if (e.target === timeIn) check();
                else sync();
            });
            reason.addEventListener('input', sync);
            $('#exDays').addEventListener('click', (e) => { const b = e.target.closest('.ex-day'); if (!b) return; dateIn.value = b.dataset.date; loadSchedule().then(check); });
            $('#exQuick').addEventListener('click', (e) => { const b = e.target.closest('button'); if (!b) return; reason.value = b.textContent + '. '; reason.focus(); sync(); });
            function fill(date, s) {
                const r = form.querySelector(`input[name=subExceptionType][value="${s}"]`); if (r) r.checked = true;
                dateIn.value = date; timeIn.value = ''; schedFor = '';
                loadSchedule().then(check);
                $('#exFormCard').scrollIntoView({ behavior: 'smooth', block: 'start' }); setTimeout(() => timeIn.focus(), 400);
            }
            $$('[data-fill-date]').forEach(b => b.addEventListener('click', () => fill(b.dataset.fillDate, b.dataset.fillSub)));

            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (btn.disabled) return;
                btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Sending…';
                try {
                    const r = await fetch('exception-portal.php', { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'fetch' } });
                    const d = await r.json();
                    if (!d.success) {
                        hint('#exCheck', 'bad', 'bi-x-circle-fill', d.message); checkOk = d.code !== 'window' && d.code !== 'late' && d.code !== 'early' && d.code !== 'no_schedule' && d.code !== 'duplicate';
                        btn.innerHTML = '<i class="bi bi-send me-1"></i> Send request'; sync(); return;
                    }
                    window.onbeforeunload = null;
                    $('#exDoneText').textContent = d.message; form.hidden = true; $('#exDone').hidden = false;
                    try { sessionStorage.setItem('exFresh', d.id); } catch (er) { }
                } catch (er) {
                    hint('#exCheck', 'bad', 'bi-wifi-off', 'Could not send. Check your connection and try again.');
                    btn.innerHTML = '<i class="bi bi-send me-1"></i> Send request'; btn.disabled = false;
                }
            });
            $('#exAgain').addEventListener('click', () => location.reload());
            try { const f = sessionStorage.getItem('exFresh'); if (f) { sessionStorage.removeItem('exFresh'); const el = document.getElementById('req-' + f); if (el) el.classList.add('fresh'); } } catch (e) { }
            // warn before leaving a half-filled form
            window.onbeforeunload = () => (reason.value.trim() && form.hidden === false && !btn.innerHTML.includes('Sending')) ? true : undefined;
            if (sub() || dateIn.value) loadSchedule().then(check); else sync();
        })();
    </script>
</body>

</html>
