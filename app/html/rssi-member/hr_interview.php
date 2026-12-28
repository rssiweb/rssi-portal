<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include(__DIR__ . "/../image_functions.php");
require_once __DIR__ . "/../../util/interview_outcome.php";
require_once __DIR__ . "/../../util/rtet_marks.php";
require_once __DIR__ . "/../../util/applicant_docs.php";
require_once __DIR__ . "/../../util/requirements_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$scoreFields = [
    'adaptability' => 'Adaptability',
    'clarity_of_thoughts' => 'Clarity of thoughts',
    'educational_orientation' => 'Educational sector orientation',
    'communication' => 'Communication',
    'cultural_fit' => 'Cultural fit',
    'personality_bearing' => 'Personality / bearing',
];
// Scores that must be filled in are set on Interview requirements (util/requirements_util.php)
$decisions = [
    'Recommended' => ['ok', 'bi-hand-thumbs-up', 'Recommended'],
    'Not Recommended' => ['rejected', 'bi-hand-thumbs-down', 'Not recommended'],
    'On Hold' => ['waiting', 'bi-pause-circle', 'On hold'],
];
$techLabels = ['subject_knowledge' => 'Subject', 'computer_knowledge' => 'Computer', 'demo_class' => 'Demo class', 'written_test' => 'Written test'];

$applicationNumber = trim((string)($_GET['applicationNumber_verify'] ?? ''));
$applicant = null;
$hr = null;            // existing HR assessment
$tech = null;          // technical interview, for context
$interviewers = [];
$upcoming = [];
$error = '';

if ($applicationNumber !== '') {
    $res = pg_query_params($con, "SELECT * FROM signup WHERE application_number = $1", [$applicationNumber]);
    $applicant = $res ? pg_fetch_assoc($res) : null;
}
if ($applicant) {
    $res = pg_query_params($con, "SELECT * FROM hr_interview WHERE application_number = $1 LIMIT 1", [$applicationNumber]);
    $hr = $res ? pg_fetch_assoc($res) : null;
    $res = pg_query_params($con, "SELECT i.*, m.fullname AS submitted_by_name FROM interview i
                                  LEFT JOIN rssimyaccount_members m ON m.associatenumber = i.submitted_by
                                  WHERE i.application_number = $1 LIMIT 1", [$applicationNumber]);
    $tech = $res ? pg_fetch_assoc($res) : null;
    if ($hr && trim((string)$hr['interviewer_ids']) !== '') {
        $ids = array_values(array_filter(array_map('trim', explode(',', $hr['interviewer_ids']))));
        $res = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, position FROM rssimyaccount_members
                                      WHERE associatenumber = ANY(string_to_array($1, ','))", [implode(',', $ids)]);
        $found = [];
        while ($res && ($e = pg_fetch_assoc($res))) $found[$e['id']] = $e;
        foreach ($ids as $i) $interviewers[] = $found[$i] ?? ['id' => $i, 'name' => '', 'position' => ''];
    }
}

$association = $applicant['association'] ?? null;
$mustScores = $association ? rq_required_scores($con, 'hr', $association) : [];
$isRequired = fn($field) => in_array($field, $mustScores, true);
$scheduled = $applicant && !empty($applicant['hr_interview_schedule']);
// A decision of Recommended / Not recommended is final; On hold can still be changed
$isLocked = $hr && ($hr['hr_interview_status'] ?? '') !== 'On Hold';   // same rule as before: only On hold stays editable
$isNoShow = $applicant && ($applicant['application_status'] ?? '') === 'No-Show';
$isWaiting = $applicant && in_array(($applicant['application_status'] ?? ''), ['HR Interview Incomplete', 'Interview Not Completed'], true);
$canSubmit = !$isNoShow && !$isWaiting && $applicant && $scheduled && !$isLocked;

// Who was asked to take this interview (applicant_profile.php): a person, or 'role:<Role>'
$assignedTo = (string)($applicant['hr_interviewer'] ?? '');
$assignedLabel = '';
$assignedPerson = null;
if ($assignedTo !== '') {
    if (strpos($assignedTo, 'role:') === 0) {
        $assignedLabel = 'Anyone with role ' . substr($assignedTo, 5);
    } else {
        $res = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, position FROM rssimyaccount_members WHERE associatenumber = $1", [$assignedTo]);
        $assignedPerson = $res ? pg_fetch_assoc($res) : null;
        $assignedLabel = $assignedPerson ? $assignedPerson['name'] . ' (' . $assignedTo . ')' : $assignedTo;
    }
}

// Only the people this interview belongs to may open it: Admin, the assigned person or role, and the panel that took it
// (util/interview_outcome.php io_can_view). Everyone else sees a short note and none of the candidate's details.
$denied = $applicant && !io_can_view($applicant, 'hr', $associatenumber, $role ?? '', $hr['interviewer_ids'] ?? null, $hr['submitted_by'] ?? null);
if ($denied) {
    $applicant = null;
    $hr = null;
    $documentVerification = false;
    $isLocked = false;
    $canSubmit = false;
    $isNoShow = false;
}

$interview_exists = $hr && ($hr['hr_interview_status'] ?? '') !== 'On Hold';

// ---------------------------------------------------------------- Interview didn't go ahead: reschedule / incomplete / no-show
// Only the assigned interviewer (or anyone with the assigned role) and Admin; see util/interview_outcome.php
$outcomeActions = ['reschedule', 'incomplete', 'no_show'];
$ioOpen = $applicant && !$hr && io_is_open($applicant, 'hr');
$ioCanAct = io_can_act($applicant, 'hr', $associatenumber, $role ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), $outcomeActions, true)) {
    if (!$ioCanAct) {
        $error = 'Only the person this interview is assigned to (or Admin) can change it.';
    } elseif (!$ioOpen) {
        $error = 'This interview is no longer open, so nothing was changed.';
    } else {
        $out = io_apply($con, $applicant, 'hr', $_POST['action'], $_POST, $associatenumber);
        if ($out['ok']) {
            $_SESSION['io_flash'] = $out['msg'];
            header('Location: hr_interview.php?applicationNumber_verify=' . urlencode($applicationNumber));
            exit;
        }
        $error = $out['msg'];
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';   // don't treat it as an assessment
}
$ioFlash = $_SESSION['io_flash'] ?? '';
unset($_SESSION['io_flash']);
$ioEvents = $applicant ? io_events($con, $applicationNumber) : [];

// ---------------------------------------------------------------- Save the assessment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array(($_POST['action'] ?? ''), $outcomeActions, true)) {
    if (!$applicant) {
        $error = 'Open an applicant before submitting an assessment.';
    } elseif (!$canSubmit) {
        $error = $isLocked ? 'A final decision has already been recorded for this applicant.'
            : ($isWaiting ? 'This interview is waiting for a new date, so the assessment can\'t be saved yet.' : 'The HR interview has not been scheduled yet.');
    } else {
        $scoreOrNull = function ($key) {
            $v = isset($_POST[$key]) ? trim((string)$_POST[$key]) : '';
            return ($v === '' || !is_numeric($v)) ? null : (int)$v;
        };
        $scores = [];
        foreach ($scoreFields as $f => $label) $scores[$f] = $scoreOrNull($f);
        $experience = trim((string)($_POST['experience'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $interviewerIds = implode(',', array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($_POST['interviewer_ids'] ?? '')))))));
        $duration = $scoreOrNull('interview_duration');
        $status = (string)($_POST['hr_interview_status'] ?? '');
        $declaration = !empty($_POST['declaration']) ? 'true' : 'false';

        $missing = [];
        foreach ($scores as $f => $v) {
            if ($isRequired($f) && $v === null) $missing[] = strtolower($scoreFields[$f]);
            if ($v !== null && ($v < 1 || $v > 10)) $missing[] = 'scores between 1 and 10';
        }
        if ($experience === '') $missing[] = 'experience and qualifications';
        if ($remarks === '') $missing[] = 'remarks';
        if ($interviewerIds === '') $missing[] = 'at least one interviewer';
        if ($duration === null || $duration < 1) $missing[] = 'interview duration';
        if (!isset($decisions[$status])) $missing[] = 'a decision';
        if ($declaration !== 'true') $missing[] = 'the declaration';

        if ($missing) {
            $error = 'Still needed: ' . implode(', ', array_unique($missing)) . '.';
        } else {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $list = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
                if (filter_var(end($list), FILTER_VALIDATE_IP)) $ip = end($list);
            }
            $common = array_merge(array_values($scores), [$experience, $remarks, $interviewerIds, $duration, $declaration, $associatenumber, $ip, $status]);

            pg_query($con, "BEGIN");
            if ($hr) {
                $interviewId = $hr['interview_id'];
                $ok = pg_query_params($con, "UPDATE hr_interview SET adaptability = $1, clarity_of_thoughts = $2, educational_orientation = $3,
                        communication = $4, cultural_fit = $5, personality_bearing = $6, experience = $7, remarks = $8, interviewer_ids = $9,
                        interview_duration = $10, declaration = $11, submitted_by = $12, ip_address = $13, hr_interview_status = $14
                    WHERE application_number = $15", array_merge($common, [$applicationNumber]));
            } else {
                $interviewId = uniqid();
                $ok = pg_query_params($con, "INSERT INTO hr_interview (adaptability, clarity_of_thoughts, educational_orientation, communication,
                        cultural_fit, personality_bearing, experience, remarks, interviewer_ids, interview_duration, declaration, submitted_by,
                        ip_address, hr_interview_status, interview_id, application_number, applicant_name, applicant_email)
                    VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14, $15, $16, $17, $18)",
                    array_merge($common, [$interviewId, $applicationNumber, (string)$applicant['applicant_name'], (string)$applicant['email']]));
            }
            // The applicant's stage follows the decision, as before
            $ok = $ok && pg_query_params($con, "UPDATE signup SET application_status = $1 WHERE application_number = $2", [$status, $applicationNumber]);

            if ($ok && pg_query($con, "COMMIT")) {
                $res = pg_query_params($con, "SELECT email FROM rssimyaccount_members WHERE associatenumber = ANY(string_to_array($1, ',')) AND email <> ''", [$interviewerIds]);
                $recipients = $res ? array_column(pg_fetch_all($res) ?: [], 'email') : [];
                if ($recipients) {
                    try {
                        sendEmail("tap_hr_interview_completed", [
                            "application_number" => $applicationNumber,
                            "applicant_name" => (string)$applicant['applicant_name'],
                        ], $recipients);
                    } catch (Throwable $e) {
                        error_log('hr_interview email failed: ' . $e->getMessage());
                    }
                }
                header('Location: hr_interview.php?applicationNumber_verify=' . urlencode($applicationNumber) . '&saved=' . urlencode($interviewId));
                exit;
            }
            pg_query($con, "ROLLBACK");
            $error = 'We could not save the assessment. Please try again.';
        }
    }
}

// ---------------------------------------------------------------- Applicants waiting for HR
if ($applicationNumber === '') {
    // "Taken by" needs migrations/interviewer_assignment.sql; without it the list still works
    $res = pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'signup' AND column_name = 'hr_interviewer'");
    $takenBySql = ($res && pg_num_rows($res))
        ? "(SELECT CASE WHEN s.hr_interviewer LIKE 'role:%' THEN SUBSTRING(s.hr_interviewer FROM 6) ELSE COALESCE((SELECT fullname FROM rssimyaccount_members WHERE associatenumber = s.hr_interviewer), s.hr_interviewer) END) AS taken_by, "
        : "NULL AS taken_by, ";
    $res = pg_query($con, "
        SELECT s.application_number, s.applicant_name, s.association, " . $takenBySql . "s.hr_interview_schedule, s.application_status, h.hr_interview_status
        FROM signup s
        LEFT JOIN hr_interview h ON h.application_number = s.application_number
        WHERE s.hr_interview_schedule IS NOT NULL
          AND s.application_status IN ('HR Interview Scheduled', 'HR Interview Incomplete', 'On Hold') AND COALESCE(s.is_active, true)
          AND (h.application_number IS NULL OR h.hr_interview_status = 'On Hold')
          AND " . (($res && pg_num_rows($res)) ? io_visible_sql($con, 'hr', $associatenumber, $role ?? '') : (($role ?? '') === 'Admin' ? 'true' : 'false')) . "
        ORDER BY (s.hr_interview_schedule::date < CURRENT_DATE), abs(extract(epoch from (s.hr_interview_schedule::timestamp - now())))
        LIMIT 40");
    $upcoming = $res ? (pg_fetch_all($res) ?: []) : [];
}

$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && $error && !in_array(($_POST['action'] ?? ''), $outcomeActions, true);
$val = fn($field) => $posted ? trim((string)($_POST[$field] ?? '')) : (string)($hr[$field] ?? '');
$panel = $posted ? [] : $interviewers;
if (!$posted && !$panel && $assignedPerson && !$isLocked) $panel = [$assignedPerson];   // the person asked to take it
if ($posted && !empty($_POST['interviewer_ids'])) {
    $res = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, position FROM rssimyaccount_members WHERE associatenumber = ANY(string_to_array($1, ','))", [(string)$_POST['interviewer_ids']]);
    $panel = $res ? (pg_fetch_all($res) ?: []) : [];
}
$currentStatus = $posted ? (string)($_POST['hr_interview_status'] ?? '') : (string)($hr['hr_interview_status'] ?? '');

$submittedById = $hr['submitted_by'] ?? $associatenumber;
$submittedByName = $fullname ?? '';
if (!empty($hr['submitted_by'])) {
    $res = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$hr['submitted_by']]);
    $submittedByName = ($res && ($r = pg_fetch_assoc($res))) ? $r['fullname'] : '';
}

$fmt = fn($ts, $f = 'd M Y, g:i a') => ($ts && ($t = strtotime($ts))) ? date($f, $t) : '';
$aadhaar = (string)($applicant['identifier_number'] ?? '');
if (strlen($aadhaar) === 12) $aadhaar = substr($aadhaar, 0, 2) . 'XX-XXXX-' . substr($aadhaar, -4);
// Applicant photo through the portal's image proxy (a plain picture, not Drive's viewer)
$photoUrl = !empty($applicant['applicant_photo']) ? processImageUrl($applicant['applicant_photo']) : '';
$avg = function ($row, $fields) {
    $vals = array_filter(array_map(fn($f) => $row[$f] ?? null, $fields), fn($v) => $v !== null && $v !== '');
    return $vals ? round(array_sum($vals) / count($vals), 1) : null;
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
        .ti { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .ti-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .ti-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
        .ti-find { display: flex; gap: 8px; margin-left: auto; min-width: min(100%, 340px); }
        .ti-btn { border: 0; border-radius: 9px; padding: 6px 13px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; }
        .ti-btn.soft { background: var(--soft); color: #374151; }
        .ti-btn.soft:hover { background: #eceff4; color: #111827; }
        .ti-btn.blue { background: var(--blue); color: #fff; }
        .ti-btn.big { padding: 10px 22px; font-size: 15px; border-radius: 11px; }
        .ti-btn:disabled { opacity: .55; }
        .ti-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .ti-chip.waiting { background: #fef7e0; color: #8a5a00; }
        .ti-chip.verified, .ti-chip.ok { background: #e6f4ea; color: #137333; }
        .ti-chip.rejected { background: #fdecea; color: #b3261e; }
        .ti-chip.missing, .ti-chip.grey { background: #f1f3f4; color: #5f6368; }
        .ti-chip.blue { background: #e8f0fe; color: #1a56c4; }
        .ti-sub { color: var(--sub); font-size: 13px; }
        .ti-head { display: grid; grid-template-columns: 96px minmax(0, 1fr) auto; gap: 18px; align-items: start; }
        .ti-photo { width: 96px; height: 120px; border-radius: 12px; overflow: hidden; background: var(--soft); display: flex; align-items: center; justify-content: center; color: #c3cfe2; font-size: 36px; }
        .ti-photo a { display: block; width: 100%; height: 100%; }
        .ti-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .ti-name { font-size: 20px; font-weight: 700; color: #111827; margin: 0; }
        .ti-facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 6px 18px; margin-top: 8px; font-size: 14px; }
        .ti-facts span { color: var(--sub); }
        .ti-facts i { color: #9aa4b2; margin-right: 4px; }
        .ti-links { display: flex; flex-direction: column; gap: 6px; }
        .ti-docs { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ti-note { border-radius: 12px; padding: 12px 14px; font-size: 14px; display: flex; gap: 10px; align-items: flex-start; }
        .ti-note.warn { background: #fef7e0; color: #6b4a00; }
        .ti-note.info { background: #e8f0fe; color: #1a3d7c; }
        .ti-note.ok { background: #e6f4ea; color: #0d5323; }
        .ti-note.err { background: #fdecea; color: #8c1d18; }
        .ti-sec { border-top: 1px solid var(--line); padding-top: 16px; margin-top: 16px; }
        .ti-sec:first-of-type { border-top: 0; margin-top: 0; padding-top: 0; }
        .ti-sec h6 { font-weight: 700; color: #111827; margin-bottom: 10px; display: flex; align-items: center; gap: 8px; }
        .ti-sec h6 .n { width: 22px; height: 22px; border-radius: 50%; background: #e8f0fe; color: #1a56c4; font-size: 12px; display: inline-flex; align-items: center; justify-content: center; }
        .ti-check { display: inline-flex; align-items: center; gap: 7px; border: 1px solid var(--line); border-radius: 10px; padding: 7px 12px; font-size: 14px; cursor: pointer; background: #fff; user-select: none; }
        .ti-check input { margin: 0; }
        .ti-check:has(input:checked) { background: #e8f0fe; border-color: #c6dafc; }
        .ti-score { display: grid; grid-template-columns: 200px minmax(0, 1fr); gap: 8px 16px; align-items: center; margin-bottom: 12px; }
        .ti-score label { font-weight: 600; font-size: 14px; margin: 0; }
        .ti-req { color: #d93025; }
        .ti-scale { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; }
        .ti-scale button { width: 36px; height: 34px; border-radius: 9px; border: 1px solid var(--line); background: #fff; font-weight: 600; font-size: 14px; color: #374151; }
        .ti-scale button:hover { background: var(--soft); }
        .ti-scale button.on { background: var(--blue); border-color: var(--blue); color: #fff; }
        .ti-scale .clear { width: auto; padding: 0 10px; font-size: 12px; color: var(--sub); }
        .ti-scale .val { font-size: 13px; color: var(--sub); margin-left: 6px; min-width: 90px; }
        .ti-written { display: flex; gap: 8px; max-width: 340px; }
        .ti-panel { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
        .ti-person { display: inline-flex; align-items: center; gap: 8px; background: var(--soft); border-radius: 22px; padding: 5px 6px 5px 12px; font-size: 14px; }
        .ti-person small { color: var(--sub); }
        .ti-person button { border: 0; background: #e3e7ee; width: 24px; height: 24px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: #4b5563; }
        .ti-person button:hover { background: #fdecea; color: #b3261e; }
        .ti-add { display: flex; gap: 8px; max-width: 420px; }
        .ti-sum { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px; }
        .ti-stat { background: var(--soft); border-radius: 12px; padding: 10px 14px; }
        .ti-stat .k { font-size: 12px; color: var(--sub); font-weight: 600; }
        .ti-stat .v { font-size: 22px; font-weight: 700; color: #111827; }
        .ti-stat .v small { font-size: 13px; color: var(--sub); font-weight: 600; }
        .ti-text { white-space: pre-wrap; background: var(--soft); border-radius: 10px; padding: 10px 12px; font-size: 14px; }
        .ti-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .ti-table th { color: var(--sub); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; padding: 8px 10px; border-bottom: 1px solid var(--line); }
        .ti-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .ti-table tr:last-child td { border-bottom: 0; }
        .ti-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .ti-empty i { font-size: 34px; display: block; margin-bottom: 8px; color: #c3cfe2; }
        .ti-otp { font-size: 26px; font-weight: 700; letter-spacing: .15em; color: #b3261e; }
        .ti-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 900px) {
            .ti-head { grid-template-columns: 72px minmax(0, 1fr); }
            .ti-photo { width: 72px; height: 90px; }
            .ti-links { grid-column: 1 / -1; flex-direction: row; flex-wrap: wrap; }
            .ti-find { margin-left: 0; width: 100%; min-width: 0; }
            .ti-score { grid-template-columns: minmax(0, 1fr); gap: 6px; }
            .ti-table .hide-sm { display: none; }
        }
    </style>
    <style>
        .ti-decide { display: flex; flex-wrap: wrap; gap: 8px; }
        .ti-decide label { display: inline-flex; align-items: center; gap: 8px; border: 1px solid var(--line); border-radius: 12px; padding: 10px 16px; font-weight: 600; cursor: pointer; background: #fff; }
        .ti-decide input { display: none; }
        .ti-decide label.ok:has(input:checked) { background: #e6f4ea; border-color: #a8dab5; color: #137333; }
        .ti-decide label.rejected:has(input:checked) { background: #fdecea; border-color: #f4b4ae; color: #b3261e; }
        .ti-decide label.waiting:has(input:checked) { background: #fef7e0; border-color: #f6d777; color: #8a5a00; }
        .ti-tech { display: flex; flex-wrap: wrap; gap: 8px 18px; align-items: center; font-size: 14px; }
        .ti-tech b { color: #111827; }
        .ti-docwarn { margin-top: 10px; background: #fef7e0; color: #6b4a00; border-radius: 10px; padding: 8px 12px; font-size: 13.5px; }
        .ti-docwarn a { color: #6b4a00; font-weight: 600; }
        .ti-an { display: inline-flex; align-items: center; gap: 4px; margin-left: 6px; color: #1a73e8; font-size: 13px; font-weight: 500; text-decoration: none; white-space: nowrap; }
        .ti-an:hover { text-decoration: underline; }
        .ti-an .bi-box-arrow-up-right { font-size: 10px; }
        .ti-qs ol { padding-left: 20px; }
        .ti-qs li { margin-bottom: 10px; }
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

        <section class="section ti">
            <div class="ti-card ti-top">
                <?php if ($applicationNumber !== ''): ?>
                    <a class="ti-btn soft" href="hr_interview.php"><i class="bi bi-calendar-event"></i> Interviews to assess</a>
                <?php else: ?>
                    <div><strong>HR interviews</strong> <span class="ti-sub">· pick an applicant below or search by application number</span></div>
                <?php endif; ?>
                <button type="button" class="ti-btn soft" data-bs-toggle="modal" data-bs-target="#tiQuestions"><i class="bi bi-list-check"></i> Questions to ask</button>
                <form class="ti-find" method="get" action="hr_interview.php">
                    <input class="form-control" name="applicationNumber_verify" placeholder="Application number" value="<?php echo $h($applicationNumber); ?>" required>
                    <button class="ti-btn blue" type="submit"><i class="bi bi-search"></i> Search</button>
                </form>
            </div>

            <?php if ($applicationNumber === ''): ?>
                <div class="ti-card">
                    <?php if (!$upcoming): ?>
                        <div class="ti-empty"><i class="bi bi-check2-all"></i>No scheduled HR interview is waiting for a decision.</div>
                    <?php else: ?>
                        <table class="ti-table">
                            <thead><tr><th>Applicant</th><th>Interview</th><th class="hide-sm">Taken by</th><th class="hide-sm">Type</th><th class="hide-sm">Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($upcoming as $u):
                                    $t = strtotime($u['hr_interview_schedule']);
                                    $when = $t && date('Y-m-d', $t) === date('Y-m-d') ? 'Today, ' . date('g:i a', $t) : $fmt($u['hr_interview_schedule']);
                                    $past = $t && date('Y-m-d', $t) < date('Y-m-d'); ?>
                                    <tr>
                                        <td><strong><?php echo $h($u['applicant_name']); ?></strong><div class="ti-sub"><?php echo $h($u['application_number']); ?></div></td>
                                        <td><?php if ($u['application_status'] === 'HR Interview Incomplete'): ?><span class="ti-chip waiting">Incomplete · needs a new date</span><?php else: ?><span class="ti-chip <?php echo $past ? 'grey' : 'blue'; ?>"><?php echo $h($when); ?></span><?php endif; ?></td>
                                        <td class="hide-sm ti-sub"><?php echo $h($u['taken_by'] ?: 'Admin (not assigned)'); ?></td>
                                        <td class="hide-sm ti-sub"><?php echo $h($u['association']); ?></td>
                                        <td class="hide-sm"><?php echo $u['hr_interview_status'] === 'On Hold' ? '<span class="ti-chip waiting">On hold</span>' : '<span class="ti-sub">Not assessed</span>'; ?></td>
                                        <td class="text-end"><a class="ti-btn soft" href="?applicationNumber_verify=<?php echo urlencode($u['application_number']); ?>">Assess <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

            <?php elseif ($denied): ?>
                <div class="ti-card ti-empty"><i class="bi bi-shield-lock"></i>This interview isn't assigned to you, so its details aren't shown.<div class="ti-sub mt-1">Ask Admin to assign it to you in the applicant profile if you are taking it.</div></div>

            <?php elseif (!$applicant): ?>
                <div class="ti-card ti-empty"><i class="bi bi-person-x"></i>No applicant found with application number <strong><?php echo $h($applicationNumber); ?></strong>.</div>

            <?php else: ?>
                <!-- Applicant -->
                <div class="ti-card">
                    <div class="ti-head">
                        <div class="ti-photo"><?php if ($photoUrl): ?><a href="<?php echo $h($applicant['applicant_photo']); ?>" target="_blank" rel="noopener" title="Open full photo"><img src="<?php echo $h($photoUrl); ?>" alt="Photo of <?php echo $h($applicant['applicant_name']); ?>" loading="lazy" onerror="this.closest('.ti-photo').innerHTML='<i class=&quot;bi bi-person&quot;></i>'"></a><?php else: ?><i class="bi bi-person"></i><?php endif; ?></div>
                        <div>
                            <p class="ti-name"><?php echo $h($applicant['applicant_name']); ?></p>
                            <div class="ti-sub"><?php echo $h($applicant['application_number']); ?> · <?php echo $h($applicant['application_status']); ?></div>
                            <div class="ti-facts">
                                <div><i class="bi bi-calendar-event"></i><span>HR interview</span> <?php echo $h($scheduled ? $fmt($applicant['hr_interview_schedule']) : 'Not scheduled'); ?></div>
                                <div><i class="bi bi-briefcase"></i><span>Type</span> <?php echo $h($association ?: '–'); ?></div>
                                <div><i class="bi bi-person-workspace"></i><span>Post</span> <?php echo $h(trim(($applicant['post_select'] ?? '') . ' · ' . ($applicant['job_select'] ?? ''), ' ·') ?: '–'); ?></div>
                                <div><i class="bi bi-book"></i><span>Subject</span> <?php echo $h($applicant['subject1'] ?: '–'); ?></div>
                                <div><i class="bi bi-telephone"></i><?php echo $h($applicant['telephone']); ?></div>
                                <div><i class="bi bi-envelope"></i><?php echo $h($applicant['email']); ?></div>
                                <div><i class="bi bi-mortarboard"></i><?php echo $h($applicant['education_qualification'] ?: '–'); ?></div>
                                <div><i class="bi bi-person-vcard"></i><span>Aadhaar</span> <?php echo $h($aadhaar ?: '–'); ?></div>
                                <div><i class="bi bi-person-check"></i><span>Taken by</span> <?php echo $h($assignedLabel ?: 'Not assigned (Admin)'); ?></div>
                            </div>
                        </div>
                        <div class="ti-links">
                            <?php if (!empty($applicant['resume_upload'])): ?><a class="ti-btn soft" href="<?php echo $h($applicant['resume_upload']); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-person"></i> CV</a><?php endif; ?>
                            <a class="ti-btn soft" href="tap_doc_approval.php?application_number=<?php echo urlencode($applicant['application_number']); ?>"><i class="bi bi-file-earmark-check"></i> Documents</a>
                            <a class="ti-btn soft" href="technical_interview.php?applicationNumber_verify=<?php echo urlencode($applicant['application_number']); ?>"><i class="bi bi-clipboard-check"></i> Technical interview</a>
                        </div>
                    </div>
                    <div class="ti-sec">
                        <?php if ($tech): $techAvg = $avg($tech, ['subject_knowledge', 'computer_knowledge', 'demo_class']); $rtetUrl = rtet_analysis_url($con, (string)$tech['application_number']); ?>
                            <div class="ti-tech">
                                <span class="ti-sub">Technical interview:</span>
                                <?php foreach ($techLabels as $col => $label): ?>
                                    <span><?php echo $h($label); ?> <b><?php echo ($tech[$col] === null || $tech[$col] === '') ? '–' : ($col === 'written_test' ? $h(rtet_fmt($tech[$col], rtet_max_for($con, $tech, (string)$tech['application_number'])) . rtet_source_note($tech)) : $h($tech[$col]) . '/10'); ?></b><?php if ($col === 'written_test' && $rtetUrl): ?> <a class="ti-an" href="<?php echo $h($rtetUrl); ?>" target="_blank" rel="noopener">View exam analysis <i class="bi bi-box-arrow-up-right"></i></a><?php endif; ?></span>
                                <?php endforeach; ?>
                                <?php if ($techAvg !== null): ?><span class="ti-chip blue">Average <?php echo $h($techAvg); ?>/10</span><?php endif; ?>
                            </div>
                            <?php if (!empty($tech['remarks'])): ?><div class="ti-sub mt-2"><i class="bi bi-chat-left-quote"></i> <?php echo $h($tech['remarks']); ?><?php echo $tech['submitted_by_name'] ? ' – ' . $h($tech['submitted_by_name']) : ''; ?></div><?php endif; ?>
                        <?php else: ?>
                            <span class="ti-sub"><i class="bi bi-info-circle"></i> No technical interview assessment yet.</span>
                        <?php endif; ?>
                        <?php $docGaps = ad_status($con, (string)$applicant['application_number'], (string)$applicant['education_qualification'], $applicant['association'] ?? null)['gaps']; if ($docGaps): ?>
                            <div class="ti-docwarn"><i class="bi bi-exclamation-triangle"></i> Documents not verified: <?php echo $h(implode(', ', $docGaps)); ?>. <a href="tap_doc_approval.php?application_number=<?php echo urlencode($applicant['application_number']); ?>">Document verification</a></div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (isset($_GET['saved']) && $hr): ?>
                    <div class="ti-note ok mb-3"><i class="bi bi-check-circle-fill"></i><div>Assessment saved<?php echo $hr['hr_interview_status'] ? ' as <strong>' . $h($decisions[$hr['hr_interview_status']][2] ?? $hr['hr_interview_status']) . '</strong>' : ''; ?>. Reference <strong><?php echo $h($_GET['saved']); ?></strong>. The panel has been emailed.</div></div>
                <?php endif; ?>
                <?php if ($ioFlash): ?>
                    <div class="ti-note ok mb-3"><i class="bi bi-check-circle-fill"></i><div><?php echo $h($ioFlash); ?></div></div>
                <?php endif; ?>
                <?php if ($error): ?>
                    <div class="ti-note err mb-3"><i class="bi bi-exclamation-octagon-fill"></i><div><?php echo $h($error); ?></div></div>
                <?php endif; ?>

                <?php $ioRound = 'hr'; $ioSelf = 'hr_interview.php?applicationNumber_verify=' . urlencode($applicationNumber); include __DIR__ . '/includes/interview_outcome_ui.php'; ?>

                <?php if ($isNoShow): ?>
                    <div class="ti-card"><div class="ti-note warn"><i class="bi bi-person-slash"></i><div>This applicant didn't attend and is marked as a <strong>no-show</strong>. To give them another chance, set a new interview time in the <a href="applicant_profile.php?application_number=<?php echo urlencode($applicant['application_number']); ?>">applicant profile</a>.</div></div></div>

                <?php elseif ($isWaiting): ?>
                    <?php /* explained in the box above */ ?>

                <?php elseif (!$scheduled): ?>
                    <div class="ti-card"><div class="ti-note info"><i class="bi bi-calendar-x"></i><div>The HR interview hasn't been scheduled for this applicant yet.</div></div></div>

                <?php elseif ($isLocked): [$cls, $icon, $word] = $decisions[$hr['hr_interview_status'] ?? ''] ?? ['grey', 'bi-lock', $hr['hr_interview_status'] ?: 'Submitted']; ?>
                    <!-- Final decision (read-only) -->
                    <div class="ti-card">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3 align-items-center">
                            <h5 class="m-0 fw-bold">HR assessment</h5>
                            <div class="d-flex gap-2 flex-wrap">
                                <span class="ti-chip <?php echo $cls; ?>" style="font-size:14px;padding:4px 12px"><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($word); ?></span>
                                <span class="ti-chip grey"><i class="bi bi-lock-fill"></i> <?php echo $h($submittedByName ?: $submittedById); ?> (<?php echo $h($submittedById); ?>)</span>
                            </div>
                        </div>
                        <div class="ti-sum">
                            <?php foreach ($scoreFields as $f => $label): ?>
                                <div class="ti-stat"><div class="k"><?php echo $h($label); ?></div><div class="v"><?php echo ($hr[$f] === null || $hr[$f] === '') ? '<small>Not assessed</small>' : $h($hr[$f]) . ' <small>/ 10</small>'; ?></div></div>
                            <?php endforeach; ?>
                            <div class="ti-stat"><div class="k">Duration</div><div class="v"><?php echo $hr['interview_duration'] ? $h($hr['interview_duration']) . ' <small>min</small>' : '<small>–</small>'; ?></div></div>
                        </div>
                        <div class="ti-sec"><div class="row g-3">
                            <div class="col-md-6"><h6>Experience and qualifications</h6><div class="ti-text"><?php echo $h($hr['experience']); ?></div></div>
                            <div class="col-md-6"><h6>Remarks</h6><div class="ti-text"><?php echo $h($hr['remarks']); ?></div></div>
                        </div></div>
                        <div class="ti-sec">
                            <h6>Interview panel</h6>
                            <div class="ti-panel">
                                <?php foreach ($interviewers as $p): ?><span class="ti-person"><?php echo $h($p['name'] ?: $p['id']); ?> <small><?php echo $h(trim($p['id'] . ($p['position'] ? ' · ' . $p['position'] : ''))); ?></small></span><?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                <?php else: ?>
                    <!-- Assessment form -->
                    <form class="ti-card" id="tiForm" method="post" action="hr_interview.php?applicationNumber_verify=<?php echo urlencode($applicationNumber); ?>" novalidate>
                        <?php if ($hr): ?>
                            <div class="ti-note warn mb-3"><i class="bi bi-pause-circle"></i><div>This applicant is <strong>on hold</strong>. You can update the assessment and record a final decision.</div></div>
                        <?php endif; ?>

                        <div class="ti-sec">
                            <h6><span class="n">1</span> Scores</h6>
                            <p class="ti-sub mt-n1">Out of 10. Leave a score empty if it wasn't assessed<?php echo $association === 'Employee' ? '; for employees all scores are needed' : ''; ?>.</p>
                            <?php foreach ($scoreFields as $field => $label): ?>
                                <div class="ti-score">
                                    <label for="<?php echo $field; ?>"><?php echo $h($label); ?><?php echo $isRequired($field) ? ' <span class="ti-req">*</span>' : ''; ?></label>
                                    <div class="ti-scale" data-for="<?php echo $field; ?>" data-required="<?php echo $isRequired($field) ? '1' : ''; ?>">
                                        <input type="hidden" name="<?php echo $field; ?>" id="<?php echo $field; ?>" value="<?php echo $h($val($field)); ?>">
                                        <?php for ($i = 1; $i <= 10; $i++): ?><button type="button" data-v="<?php echo $i; ?>" aria-label="<?php echo $h($label) . ' ' . $i; ?>"><?php echo $i; ?></button><?php endfor; ?>
                                        <button type="button" class="clear" data-v="">Clear</button>
                                        <span class="val"></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="ti-sec"><div class="row g-3">
                            <h6 class="col-12 mb-0"><span class="n">2</span> Notes <button type="button" class="ti-btn soft ms-2" data-bs-toggle="modal" data-bs-target="#tiQuestions" style="font-size:12px;padding:3px 10px"><i class="bi bi-list-check"></i> Questions to ask</button></h6>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="experience">Experience and qualifications <span class="ti-req">*</span></label>
                                <textarea class="form-control" name="experience" id="experience" rows="4" required placeholder="Background, current commitments, notice period"><?php echo $h($val('experience')); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="remarks">Remarks <span class="ti-req">*</span></label>
                                <textarea class="form-control" name="remarks" id="remarks" rows="4" required placeholder="Salary agreed, joining date, concerns"><?php echo $h($val('remarks')); ?></textarea>
                            </div>
                        </div></div>

                        <div class="ti-sec">
                            <h6><span class="n">3</span> Interview panel <span class="ti-req">*</span></h6>
                            <div class="ti-panel" id="tiPanel"></div>
                            <div class="ti-add">
                                <input class="form-control" id="tiEmp" placeholder="Interviewer's associate number">
                                <button type="button" class="ti-btn soft" id="tiAdd"><i class="bi bi-person-plus"></i> Add</button>
                            </div>
                            <input type="hidden" name="interviewer_ids" id="interviewer_ids">
                            <div class="row g-3 mt-1 align-items-end">
                                <div class="col-sm-5 col-md-3">
                                    <label class="form-label fw-semibold" for="interview_duration">Duration (minutes) <span class="ti-req">*</span></label>
                                    <input type="number" class="form-control" name="interview_duration" id="interview_duration" min="1" required value="<?php echo $h($val('interview_duration')); ?>">
                                </div>
                                <div class="col ti-sub">Filled by <strong><?php echo $h($fullname ?? ''); ?></strong> (<?php echo $h($associatenumber); ?>)</div>
                            </div>
                        </div>

                        <div class="ti-sec">
                            <h6><span class="n">4</span> Decision <span class="ti-req">*</span></h6>
                            <div class="ti-decide" id="tiDecide">
                                <?php foreach ($decisions as $value => [$cls, $icon, $word]): ?>
                                    <label class="<?php echo $cls; ?>"><input type="radio" name="hr_interview_status" value="<?php echo $h($value); ?>" <?php echo $currentStatus === $value ? 'checked' : ''; ?>><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($word); ?></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="ti-sub mt-2 mb-0">Recommended and Not recommended are final. On hold keeps the assessment open for changes.</p>
                        </div>

                        <div class="ti-sec">
                            <div class="form-check mb-3">
                                <input type="checkbox" class="form-check-input" id="declaration" name="declaration" required <?php echo ($posted ? !empty($_POST['declaration']) : ($hr['declaration'] ?? '') === 't') ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="declaration">I accept that I have read the terms of agreement and agree to abide by the terms and conditions mentioned therein. <span class="ti-req">*</span></label>
                            </div>
                            <button type="submit" class="ti-btn blue big" id="tiSubmit"><i class="bi bi-send"></i> Save assessment</button>
                        </div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <!-- Questions to ask -->
    <div class="modal fade" id="tiQuestions" tabindex="-1" aria-labelledby="tiQuestionsTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
            <div class="modal-content" style="border-radius:16px">
                <div class="modal-header border-0">
                    <h5 class="modal-title fw-bold" id="tiQuestionsTitle">Questions to ask the applicant</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body pt-0 ti-qs">
                    <ol>
                        <li><strong>Salary and Compensation</strong><br>
                            Can you confirm your expectations regarding the salary, and are you comfortable with the offered compensation package of ₹10,500 + ₹500 (Performance Pay starting from the second month), totaling ₹11,000 per month?</li>

                        <li><strong>Minimum Service Period</strong><br>
                            The minimum service period for this role is 1 year. If you choose to leave the role before completing this period, there will be a penalty as per the organization’s policy. Are you comfortable with this condition and ready to commit to serving the full term?</li>

                        <li><strong>Probation Period</strong><br>
                            The probation period for this role is 1 month. During this period, your performance will be evaluated. Are you comfortable with this arrangement?</li>

                        <li><strong>Notice Period</strong><br>
                            The required notice period for resignation is 3 months. Does this timeline work for you, considering your current obligations?</li>

                        <li><strong>Reporting Time and Work Hours</strong><br>
                            The reporting time for this role is 10:45 AM, and the working hours are from 11:00 AM to 6:30 PM. Are you comfortable with this schedule, and do you foresee any issues with meeting these hours?</li>

                        <li><strong>Family Background</strong><br>
                            Could you share some information about your family background? This will help us understand your personal situation better.</li>

                        <li><strong>Future Career Plans</strong><br>
                            What are your long-term professional goals? Where do you see yourself in the next 3-5 years, and how do you plan to achieve these objectives?</li>

                        <li><strong>Current Professional Engagement</strong><br>
                            Could you please tell us about your current professional commitments or any ongoing engagements that you are involved in? How soon would you be able to transition to this new role?</li>

                        <li><strong>Alternative Career Plan</strong><br>
                            If you are not selected for this role, what is your Plan B? Do you have any backup career plans in place?</li>

                        <li><strong>Interest in Joining Our Organization</strong><br>
                            What attracted you to this organization? Why have you chosen to apply to our NGO, and what is it about our mission and vision that resonates with you?</li>

                        <li><strong>Knowledge of Our Organization</strong><br>
                            What do you know about our organization’s journey so far and the projects we have undertaken? How do you think you can contribute to our ongoing efforts?</li>

                        <li><strong>Contribution to the Organization’s Growth</strong><br>
                            How do you envision contributing to the growth and development of the organization? What specific skills or ideas do you bring to help us advance our goals and objectives?</li>

                        <li><strong>Understanding of the Role</strong><br>
                            Based on the job description and your understanding of the position, how do you think you can add value to this role? Are there any aspects of the job that you find particularly challenging or exciting?</li>

                        <li><strong>Work Environment and Culture</strong><br>
                            What type of work environment are you looking for? How do you adapt to different organizational cultures, especially in a dynamic setting like an NGO or a school?</li>

                        <li><strong>Work-Life Balance</strong><br>
                            In an environment like ours, balancing work and personal life is essential. How do you manage your time and ensure you maintain this balance while performing effectively at work?</li>

                        <li><strong>Teamwork and Collaboration</strong><br>
                            Our organization values collaboration. Can you provide examples of how you have successfully worked in teams in your previous roles? How do you approach teamwork, particularly in a diverse work environment?</li>

                        <li><strong>Commitment to Social Causes</strong><br>
                            As an organization dedicated to societal impact, how do you connect personally with the causes we support? How do you see yourself contributing beyond the regular duties of your role?</li>

                        <li><strong>Adapting to Change</strong><br>
                            In our sector, the challenges and goals can evolve frequently. How do you approach change and adapt to new circumstances or responsibilities in a professional setting?</li>

                        <li><strong>Contribution to Educational Development</strong><br>
                            Since our work combines education with social causes, how do you see yourself contributing to the growth and development of the students we serve, both academically and personally?</li>

                        <li><strong>Questions for the HR/Organization</strong><br>
                            Do you have any questions or concerns about the organization, role, or work culture that you would like us to address?</li>
                    </ol>
                </div>
                <div class="modal-footer border-0"><button type="button" class="ti-btn blue" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <?php if ($canSubmit): ?>
        <script>
            (function() {
                const $ = (s, el = document) => el.querySelector(s);
                const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const toast = (msg) => {
                    const t = document.createElement('div');
                    t.className = 'ti-toast'; t.textContent = msg;
                    document.body.appendChild(t);
                    setTimeout(() => t.remove(), 2800);
                };
                const form = $('#tiForm');
                if (!form) return;

                // 1-10 scales (clicking the selected number again clears it)
                const words = ['', 'Very poor', 'Poor', 'Weak', 'Below average', 'Average', 'Fair', 'Good', 'Very good', 'Excellent', 'Outstanding'];
                form.querySelectorAll('.ti-scale').forEach(scale => {
                    const input = scale.querySelector('input');
                    const paint = () => {
                        scale.querySelectorAll('button[data-v]').forEach(b => b.classList.toggle('on', b.dataset.v !== '' && b.dataset.v === input.value));
                        scale.querySelector('.val').textContent = input.value ? words[+input.value] || '' : 'Not assessed';
                    };
                    scale.addEventListener('click', e => {
                        const b = e.target.closest('button[data-v]');
                        if (!b) return;
                        input.value = (b.dataset.v === input.value) ? '' : b.dataset.v;
                        paint();
                    });
                    paint();
                });

                // Interview panel
                const panel = <?php echo json_encode(array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'position' => $p['position']], $panel), JSON_HEX_TAG); ?>;
                function drawPanel() {
                    $('#interviewer_ids').value = panel.map(p => p.id).join(',');
                    $('#tiPanel').innerHTML = panel.length ? panel.map((p, i) =>
                        `<span class="ti-person">${esc(p.name || p.id)} <small>${esc(p.id)}${p.position ? ' · ' + esc(p.position) : ''}</small><button type="button" data-i="${i}" aria-label="Remove ${esc(p.name || p.id)}"><i class="bi bi-x"></i></button></span>`).join('') :
                        '<span class="ti-sub">No interviewer added yet.</span>';
                }
                $('#tiPanel').addEventListener('click', e => {
                    const b = e.target.closest('button[data-i]');
                    if (b) { panel.splice(+b.dataset.i, 1); drawPanel(); }
                });
                function addInterviewer() {
                    const id = $('#tiEmp').value.trim();
                    if (!id) return toast('Type an associate number first.');
                    if (panel.some(p => p.id.toUpperCase() === id.toUpperCase())) return toast('Already on the panel.');
                    const btn = $('#tiAdd');
                    btn.disabled = true;
                    const fd = new FormData();
                    fd.append('form-type', 'fetch_employee');
                    fd.append('employee_no', id);
                    fetch('payment-api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(r => r.json())
                        .then(r => {
                            if (!r.success) throw new Error(r.message || 'No active associate with that number.');
                            const d = r.data;
                            if (panel.some(p => p.id === d.id)) return toast('Already on the panel.');
                            panel.push({ id: d.id, name: d.name, position: d.position });
                            $('#tiEmp').value = '';
                            drawPanel();
                        })
                        .catch(err => toast(err.message || 'Could not find that associate.'))
                        .finally(() => { btn.disabled = false; });
                }
                $('#tiAdd').addEventListener('click', addInterviewer);
                $('#tiEmp').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); addInterviewer(); } });
                drawPanel();

                // Check before sending
                form.addEventListener('submit', e => {
                    const problems = [];
                    form.querySelectorAll('.ti-scale[data-required="1"]').forEach(s => { if (!s.querySelector('input').value) problems.push(s.closest('.ti-score').querySelector('label').textContent.replace('*', '').trim().toLowerCase()); });
                    if (!$('#experience').value.trim()) problems.push('experience and qualifications');
                    if (!$('#remarks').value.trim()) problems.push('remarks');
                    if (!panel.length) problems.push('at least one interviewer');
                    if (!(+$('#interview_duration').value > 0)) problems.push('interview duration');
                    const decision = form.querySelector('input[name="hr_interview_status"]:checked');
                    if (!decision) problems.push('a decision');
                    if (!$('#declaration').checked) problems.push('the declaration');
                    if (problems.length) {
                        e.preventDefault();
                        toast('Still needed: ' + problems.join(', ') + '.');
                        return;
                    }
                    if (decision.value !== 'On Hold' && !confirm(`Record "${decision.value}" as the final decision? It can't be changed afterwards.`)) {
                        e.preventDefault();
                        return;
                    }
                    $('#tiSubmit').disabled = true;
                    $('#tiSubmit').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving';
                });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
