<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include(__DIR__ . "/../image_functions.php");
require_once __DIR__ . "/../../util/interview_outcome.php";
require_once __DIR__ . "/../../util/interview_slots_util.php";
require_once __DIR__ . "/../../util/rtet_marks.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

$docLabels = [
    'highschool' => 'Highschool marksheet',
    'intermediate' => 'Intermediate marksheet',
    'graduation' => 'Graduation marksheet',
    'post_graduation' => 'Post-graduation marksheet',
    'additional_certificate' => 'Additional training or course certificate',
    'previous_employment_information' => 'Previous employment information',
    'pan_card' => 'PAN card',
    'aadhar_card' => 'Aadhaar card',
];
$requiredByQualification = [
    "11" => ["highschool"],
    "12" => ["highschool", "intermediate"],
    "Bachelor" => ["highschool", "intermediate", "graduation"],
    "Master" => ["highschool", "intermediate", "graduation", "post_graduation"],
    "Doctorate" => ["highschool", "intermediate", "graduation", "post_graduation"],
];
// Scores that must be filled in, by association type. Any other score may be left blank (saved as empty, not 0).
$associationRequirements = [
    'Intern' => [],
    'Employee' => ['subjectKnowledge', 'computerKnowledge', 'demoClass', 'writtenTest'],
    'Membership' => [],
];
$scoreFields = [
    'subjectKnowledge' => ['Subject knowledge', 'subject_knowledge'],
    'computerKnowledge' => ['Computer knowledge', 'computer_knowledge'],
    'demoClass' => ['Demo class performance', 'demo_class'],
];

$applicationNumber = trim((string)($_GET['applicationNumber_verify'] ?? ''));
$applicant = null;          // signup row
$interview = null;          // existing interview row
$interviewers = [];         // panel of the existing interview
$uploadedFiles = [];        // file_name => verification status (latest copy)
$requiredFiles = [];
$missingFiles = [];
$unverifiedFiles = [];
$documentVerification = false;
$isLocked = false;
$upcoming = [];
$error = '';

if ($applicationNumber !== '') {
    $res = pg_query_params($con, "SELECT * FROM signup WHERE application_number = $1", [$applicationNumber]);
    $applicant = $res ? pg_fetch_assoc($res) : null;
}

if ($applicant) {
    // ---- Documents: latest copy of each, and which ones this qualification needs
    foreach ($requiredByQualification as $key => $files) {
        if (stripos((string)$applicant['education_qualification'], (string)$key) !== false) {
            $requiredFiles = $files;
            break;
        }
    }
    $res = pg_query_params($con, "
        SELECT DISTINCT ON (file_name) file_name, verification_status
        FROM archive WHERE uploaded_by = $1
        ORDER BY file_name, uploaded_on DESC, doc_id DESC", [$applicationNumber]);
    $allVerified = true;
    while ($res && ($f = pg_fetch_assoc($res))) {
        $uploadedFiles[$f['file_name']] = $f['verification_status'];
        if (empty($f['verification_status'])) $allVerified = false;
    }
    if ($uploadedFiles) {
        $missingFiles = array_values(array_diff($requiredFiles, array_keys($uploadedFiles)));
        foreach ($requiredFiles as $file) {
            if (isset($uploadedFiles[$file]) && $uploadedFiles[$file] !== 'Verified') $unverifiedFiles[] = $file;
        }
        $documentVerification = $allVerified && !$missingFiles && !$unverifiedFiles;
    }
    $pendingOther = array_keys(array_filter($uploadedFiles, fn($s) => empty($s)));

    // ---- Existing assessment
    $res = pg_query_params($con, "SELECT * FROM interview WHERE application_number = $1 ORDER BY interview_id LIMIT 1", [$applicationNumber]);
    $interview = $res ? pg_fetch_assoc($res) : null;
    if ($interview) {
        // Once submitted, a technical interview can't be reopened or changed
        $isLocked = true;
        $ids = array_values(array_filter(array_map('trim', explode(',', (string)$interview['interviewer_ids']))));
        if ($ids) {
            $res = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, position FROM rssimyaccount_members
                                          WHERE associatenumber = ANY($1::text[])", ['{' . implode(',', array_map(fn($i) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $i) . '"', $ids)) . '}']);
            $found = [];
            while ($res && ($e = pg_fetch_assoc($res))) $found[$e['id']] = $e;
            foreach ($ids as $i) $interviewers[] = $found[$i] ?? ['id' => $i, 'name' => '', 'position' => ''];
        }
    }
}

$association = $applicant['association'] ?? null;
$isRequired = fn($field) => $association && in_array($field, $associationRequirements[$association] ?? [], true);
$scheduled = $applicant && !empty($applicant['tech_interview_schedule']);
$isNoShow = $applicant && ($applicant['application_status'] ?? '') === 'No-Show';
$isWaiting = $applicant && in_array(($applicant['application_status'] ?? ''), ['Technical Interview Incomplete', 'Interview Not Completed'], true);
$canSubmit = !$isNoShow && !$isWaiting && $applicant && $scheduled && $documentVerification && !$isLocked;

// Who was asked to take this interview (applicant_profile.php): a person, or 'role:<Role>'
$assignedTo = (string)($applicant['tech_interviewer'] ?? '');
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
$denied = $applicant && !io_can_view($applicant, 'tech', $associatenumber, $role ?? '', $interview['interviewer_ids'] ?? null, $interview['submitted_by'] ?? null);
if ($denied) {
    $applicant = null;
    $interview = null;
    $documentVerification = false;
    $isLocked = false;
    $canSubmit = false;
    $isNoShow = false;
}

$interview_exists = (bool)$interview;

// ---------------------------------------------------------------- Interview didn't go ahead: reschedule / incomplete / no-show
// Only the assigned interviewer (or anyone with the assigned role) and Admin; see util/interview_outcome.php
$outcomeActions = ['reschedule', 'incomplete', 'no_show'];
$ioOpen = $applicant && !$interview && io_is_open($applicant, 'tech');
$ioCanAct = io_can_act($applicant, 'tech', $associatenumber, $role ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), $outcomeActions, true)) {
    if (!$ioCanAct) {
        $error = 'Only the person this interview is assigned to (or Admin) can change it.';
    } elseif (!$ioOpen) {
        $error = 'This interview is no longer open, so nothing was changed.';
    } else {
        $out = io_apply($con, $applicant, 'tech', $_POST['action'], $_POST, $associatenumber);
        if ($out['ok']) {
            $_SESSION['io_flash'] = $out['msg'];
            header('Location: technical_interview.php?applicationNumber_verify=' . urlencode($applicationNumber));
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
        $error = $isLocked ? 'This assessment is already submitted and locked.'
            : ($isWaiting ? 'This interview is waiting for a new date, so the assessment can\'t be submitted yet.' : (!$scheduled ? 'The technical interview has not been scheduled yet.' : 'Finish document verification before submitting the assessment.'));
    } else {
        // A score left blank is saved as empty (NULL), not 0
        $scoreOrNull = function ($key) {
            $v = isset($_POST[$key]) ? trim((string)$_POST[$key]) : '';
            return ($v === '' || !is_numeric($v)) ? null : (int)$v;
        };
        $documents = isset($_POST['documents']) && is_array($_POST['documents'])
            ? implode(',', array_values(array_intersect(array_keys($docLabels), $_POST['documents']))) : '';
        $values = [
            'subject_knowledge' => $scoreOrNull('subjectKnowledge'),
            'computer_knowledge' => $scoreOrNull('computerKnowledge'),
            'demo_class' => $scoreOrNull('demoClass'),
            'written_test' => $scoreOrNull('writtenTest'),
        ];
        $experience = trim((string)($_POST['experience'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $interviewerIds = implode(',', array_values(array_unique(array_filter(array_map('trim', explode(',', (string)($_POST['interviewer_ids'] ?? '')))))));
        $duration = $scoreOrNull('interview_duration');
        // full marks of the written test (RTET: one mark per question) – needed with the marks to show "18 / 25 · 72%"
        $wMaxRaw = trim((string)($_POST['writtenTestMax'] ?? ''));
        $writtenMax = ($wMaxRaw === '' || !is_numeric($wMaxRaw)) ? null : (float)$wMaxRaw;
        $declaration = !empty($_POST['declaration']) ? 'true' : 'false';

        $missing = [];
        foreach (['subjectKnowledge' => 'subject_knowledge', 'computerKnowledge' => 'computer_knowledge', 'demoClass' => 'demo_class', 'writtenTest' => 'written_test'] as $field => $col) {
            if ($isRequired($field) && $values[$col] === null) $missing[] = $field === 'writtenTest' ? 'written test marks' : strtolower($scoreFields[$field][0]);
        }
        foreach (['subject_knowledge', 'computer_knowledge', 'demo_class'] as $col) {
            if ($values[$col] !== null && ($values[$col] < 1 || $values[$col] > 10)) $missing[] = 'scores between 1 and 10';
        }
        if ($values['written_test'] !== null) {
            if ($writtenMax === null || $writtenMax <= 0) $missing[] = 'the full marks of the written test ("Out of")';
            elseif ($values['written_test'] < 0 || $values['written_test'] > $writtenMax) $missing[] = 'written test marks between 0 and the full marks';
        }
        if ($documents === '') $missing[] = 'the documents you checked';
        if ($experience === '') $missing[] = 'experience and qualifications';
        if ($remarks === '') $missing[] = 'remarks';
        if ($interviewerIds === '') $missing[] = 'at least one interviewer';
        if ($duration === null || $duration < 1) $missing[] = 'interview duration';
        if ($declaration !== 'true') $missing[] = 'the declaration';

        if ($missing) {
            $error = 'Still needed: ' . implode(', ', array_unique($missing)) . '.';
        } else {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $list = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
                if (filter_var(end($list), FILTER_VALIDATE_IP)) $ip = end($list);
            }
            $common = [$documents, $values['subject_knowledge'], $values['computer_knowledge'], $values['demo_class'], $values['written_test'],
                $experience, $remarks, $interviewerIds, $duration, $declaration, $associatenumber, $ip];

            pg_query($con, "BEGIN");
            $interviewId = uniqid();
            $withMax = rtet_has_max_col($con);   // migrations/interview_written_test_max.sql
            $ok = pg_query_params($con, "INSERT INTO interview (documents, subject_knowledge, computer_knowledge, demo_class, written_test,
                    experience, remarks, interviewer_ids, interview_duration, declaration, submitted_by, ip_address,
                    interview_id, application_number, applicant_name, applicant_email" . ($withMax ? ", written_test_max" : "") . ")
                SELECT $1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14::text, $15, $16" . ($withMax ? ", $17::numeric" : "") . "
                WHERE NOT EXISTS (SELECT 1 FROM interview WHERE application_number::text = $14::text)",
                array_merge($common, [$interviewId, $applicationNumber, (string)$applicant['applicant_name'], (string)$applicant['email']],
                    $withMax ? [$values['written_test'] === null ? null : $writtenMax] : []));
            // Someone else may have submitted a moment ago
            if ($ok && pg_affected_rows($ok) === 0) $ok = false;
            $ok = $ok && pg_query_params($con, "UPDATE signup SET application_status = $1 WHERE application_number = $2",
                ['Technical Interview Completed', $applicationNumber]);

            if ($ok && pg_query($con, "COMMIT")) {
                // Let the panel know
                $res = pg_query_params($con, "SELECT email FROM rssimyaccount_members WHERE associatenumber = ANY(string_to_array($1, ',')) AND email <> ''", [$interviewerIds]);
                $recipients = $res ? array_column(pg_fetch_all($res) ?: [], 'email') : [];
                if ($recipients) {
                    try {
                        sendEmail("tap_technical_interview_completed", [
                            "application_number" => $applicationNumber,
                            "applicant_name" => (string)$applicant['applicant_name'],
                        ], $recipients);
                    } catch (Throwable $e) {
                        error_log('technical_interview email failed: ' . $e->getMessage());
                    }
                }
                header('Location: technical_interview.php?applicationNumber_verify=' . urlencode($applicationNumber) . '&saved=' . urlencode($interviewId));
                exit;
            }
            $dbErr = pg_last_error($con);
            pg_query($con, "ROLLBACK");
            error_log('technical_interview save failed for ' . $applicationNumber . ': ' . $dbErr);
            $error = 'We could not save the assessment. Please try again.'
                . (($role ?? '') === 'Admin' && $dbErr !== '' ? ' (Database: ' . $dbErr . ')'
                    : ($dbErr === '' ? ' It may have been submitted by someone else a moment ago – open the applicant again to check.' : ''));
        }
    }
}

// ---------------------------------------------------------------- Applicants waiting for an assessment
if ($applicationNumber === '') {
    // "Taken by" needs migrations/interviewer_assignment.sql; without it the list still works
    $res = pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'signup' AND column_name = 'tech_interviewer'");
    $takenBySql = ($res && pg_num_rows($res))
        ? "(SELECT CASE WHEN s.tech_interviewer LIKE 'role:%' THEN SUBSTRING(s.tech_interviewer FROM 6) ELSE COALESCE((SELECT fullname FROM rssimyaccount_members WHERE associatenumber = s.tech_interviewer), s.tech_interviewer) END) AS taken_by, "
        : "NULL AS taken_by, ";
    $res = pg_query($con, "
        SELECT s.application_number, s.applicant_name, s.association, " . $takenBySql . "s.tech_interview_schedule, s.application_status
        FROM signup s
        WHERE s.tech_interview_schedule IS NOT NULL
          AND s.application_status IN ('Technical Interview Scheduled', 'Technical Interview Incomplete') AND COALESCE(s.is_active, true)
          AND NOT EXISTS (SELECT 1 FROM interview i WHERE i.application_number = s.application_number)
          AND " . (($res && pg_num_rows($res)) ? io_visible_sql($con, 'tech', $associatenumber, $role ?? '') : (($role ?? '') === 'Admin' ? 'true' : 'false')) . "
        ORDER BY (s.tech_interview_schedule::date < CURRENT_DATE), abs(extract(epoch from (s.tech_interview_schedule::timestamp - now())))
        LIMIT 40");
    $upcoming = $res ? (pg_fetch_all($res) ?: []) : [];
}

// Values to show in the form: what was just posted (after an error), else what is saved
$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && $error && !in_array(($_POST['action'] ?? ''), $outcomeActions, true);
$val = function ($field, $col) use ($posted, $interview) {
    if ($posted) return trim((string)($_POST[$field] ?? ''));
    return $interview[$col] ?? '';
};
$checkedDocs = $posted
    ? (array)($_POST['documents'] ?? [])
    : ($interview ? array_filter(explode(',', (string)$interview['documents'])) : array_keys(array_filter($uploadedFiles, fn($s) => $s === 'Verified')));
$panel = $posted ? [] : $interviewers;
if (!$posted && !$panel && $assignedPerson && !$isLocked) $panel = [$assignedPerson];   // the person asked to take it
if ($posted && !empty($_POST['interviewer_ids'])) {
    $ids = array_values(array_filter(array_map('trim', explode(',', $_POST['interviewer_ids']))));
    $res = pg_query_params($con, "SELECT associatenumber AS id, fullname AS name, position FROM rssimyaccount_members WHERE associatenumber = ANY(string_to_array($1, ','))", [implode(',', $ids)]);
    $panel = $res ? (pg_fetch_all($res) ?: []) : [];
}

$submittedById = $interview['submitted_by'] ?? $associatenumber;
$submittedByName = $fullname ?? '';
if (!empty($interview['submitted_by'])) {
    $res = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$interview['submitted_by']]);
    $submittedByName = ($res && ($r = pg_fetch_assoc($res))) ? $r['fullname'] : '';
}

$fmt = fn($ts, $f = 'd M Y, g:i a') => ($ts && ($t = strtotime($ts))) ? date($f, $t) : '';
$aadhaar = (string)($applicant['identifier_number'] ?? '');
if (strlen($aadhaar) === 12) $aadhaar = substr($aadhaar, 0, 2) . 'XX-XXXX-' . substr($aadhaar, -4);
// Applicant photo through the portal's image proxy (a plain picture, not Drive's viewer)
$photoUrl = !empty($applicant['applicant_photo']) ? processImageUrl($applicant['applicant_photo']) : '';
$docState = function ($name) use ($uploadedFiles) {
    if (!array_key_exists($name, $uploadedFiles)) return ['missing', 'Not uploaded'];
    $s = $uploadedFiles[$name];
    return $s === 'Verified' ? ['verified', 'Verified'] : ($s === 'Rejected' ? ['rejected', 'Rejected'] : ['waiting', 'Waiting']);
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
        /* also on the popups, which sit outside .ti */
        .ti, #tiRtetModal { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .ti-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .ti-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
        .ti-find { display: flex; gap: 8px; margin-left: auto; min-width: min(100%, 340px); }
        .ti-btn { border: 0; border-radius: 9px; padding: 6px 13px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; }
        .ti-btn.soft { background: var(--soft); color: #374151; }
        .ti-btn.soft:hover { background: #eceff4; color: #111827; }
        .ti-btn.blue { background: var(--blue); color: #fff; }
        .ti-btn.light { background: #eef4fe; color: #1a5fc9; border: 1px solid #d6e4fb; }
        .ti-btn.light:hover { background: #e2ecfd; color: #174ea6; }
        .ti-btn.light .bi-box-arrow-up-right { font-size: 11px; opacity: .7; }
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
        .ti-written { display: flex; gap: 8px; max-width: 520px; flex-wrap: wrap; }
        .ti-written .form-control { max-width: 120px; }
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
                    <a class="ti-btn soft" href="technical_interview.php"><i class="bi bi-calendar-event"></i> Interviews to assess</a>
                <?php else: ?>
                    <div><strong>Technical interviews</strong> <span class="ti-sub">· pick an applicant below or search by application number</span></div>
                <?php endif; ?>
                <form class="ti-find" method="get" action="technical_interview.php">
                    <input class="form-control" name="applicationNumber_verify" placeholder="Application number" value="<?php echo $h($applicationNumber); ?>" required>
                    <button class="ti-btn blue" type="submit"><i class="bi bi-search"></i> Search</button>
                </form>
            </div>

            <?php if ($applicationNumber === ''): ?>
                <div class="ti-card">
                    <?php if (!$upcoming): ?>
                        <div class="ti-empty"><i class="bi bi-check2-all"></i>No scheduled interview is waiting for an assessment.</div>
                    <?php else: ?>
                        <table class="ti-table">
                            <thead><tr><th>Applicant</th><th>Interview</th><th class="hide-sm">Taken by</th><th class="hide-sm">Type</th><th class="hide-sm">Stage</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($upcoming as $u):
                                    $t = strtotime($u['tech_interview_schedule']);
                                    $when = $t && date('Y-m-d', $t) === date('Y-m-d') ? 'Today, ' . date('g:i a', $t) : $fmt($u['tech_interview_schedule']);
                                    $past = $t && date('Y-m-d', $t) < date('Y-m-d'); ?>
                                    <tr>
                                        <td><strong><?php echo $h($u['applicant_name']); ?></strong><div class="ti-sub"><?php echo $h($u['application_number']); ?></div></td>
                                        <td><?php if ($u['application_status'] === 'Technical Interview Incomplete'): ?><span class="ti-chip waiting">Incomplete · needs a new date</span><?php else: ?><span class="ti-chip <?php echo $past ? 'grey' : 'blue'; ?>"><?php echo $h($when); ?></span><?php endif; ?></td>
                                        <td class="hide-sm ti-sub"><?php echo $h($u['taken_by'] ?: 'Admin (not assigned)'); ?></td>
                                        <td class="hide-sm ti-sub"><?php echo $h($u['association']); ?></td>
                                        <td class="hide-sm ti-sub"><?php echo $h($u['application_status']); ?></td>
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
                                <div><i class="bi bi-calendar-event"></i><span>Interview</span> <?php echo $h($scheduled ? $fmt($applicant['tech_interview_schedule']) : 'Not scheduled'); ?></div>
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
                            <?php if ($documentVerification): ?><button type="button" class="ti-btn soft" id="tiRtet"><i class="bi bi-ui-checks"></i> Written test (RTET)</button><?php endif; ?>
                        </div>
                    </div>
                    <div class="ti-sec">
                        <div class="ti-docs">
                            <span class="ti-sub me-1">Documents<?php echo $requiredFiles ? ' needed for ' . $h($applicant['education_qualification']) : ''; ?>:</span>
                            <?php
                            $show = array_values(array_unique(array_merge($requiredFiles, array_keys($uploadedFiles))));
                            if (!$show): ?><span class="ti-chip missing">Nothing uploaded yet</span><?php endif;
                            foreach ($show as $name): [$cls, $word] = $docState($name); ?>
                                <span class="ti-chip <?php echo $cls; ?>" title="<?php echo $h($word); ?>"><?php echo $h($docLabels[$name] ?? ucwords(str_replace('_', ' ', $name))); ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <?php if ($ioFlash): ?>
                    <div class="ti-note ok mb-3"><i class="bi bi-check-circle-fill"></i><div><?php echo $h($ioFlash); ?></div></div>
                <?php endif; ?>
                <?php if (isset($_GET['saved']) && $interview): ?>
                    <div class="ti-note ok mb-3"><i class="bi bi-check-circle-fill"></i><div>Assessment saved. Reference <strong><?php echo $h($_GET['saved']); ?></strong>. The panel has been emailed.</div></div>
                <?php endif; ?>
                <?php if ($error): ?>
                    <div class="ti-note err mb-3"><i class="bi bi-exclamation-octagon-fill"></i><div><?php echo $h($error); ?></div></div>
                <?php endif; ?>

                <?php $ioRound = 'tech'; $ioSelf = 'technical_interview.php?applicationNumber_verify=' . urlencode($applicationNumber); include __DIR__ . '/includes/interview_outcome_ui.php'; ?>

                <?php if ($isNoShow): ?>
                    <div class="ti-card"><div class="ti-note warn"><i class="bi bi-person-slash"></i><div>This applicant didn't attend and is marked as a <strong>no-show</strong>. To give them another chance, set a new interview time in the <a href="applicant_profile.php?application_number=<?php echo urlencode($applicant['application_number']); ?>">applicant profile</a>.</div></div></div>

                <?php elseif ($isWaiting): ?>
                    <?php /* explained in the box above */ ?>

                <?php elseif (!$scheduled): ?>
                    <div class="ti-card"><div class="ti-note info"><i class="bi bi-calendar-x"></i><div>The technical interview hasn't been scheduled for this applicant yet.</div></div></div>

                <?php elseif ($isLocked): ?>
                    <!-- Submitted assessment (read-only) -->
                    <div class="ti-card">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                            <h5 class="m-0 fw-bold">Assessment</h5>
                            <span class="ti-chip ok"><i class="bi bi-lock-fill"></i> Submitted by <?php echo $h($submittedByName ?: $submittedById); ?> (<?php echo $h($submittedById); ?>)</span>
                        </div>
                        <div class="ti-sum">
                            <?php foreach ($scoreFields as $field => [$label, $col]): ?>
                                <div class="ti-stat"><div class="k"><?php echo $h($label); ?></div><div class="v"><?php echo $interview[$col] === null || $interview[$col] === '' ? '<small>Not assessed</small>' : $h($interview[$col]) . ' <small>/ 10</small>'; ?></div></div>
                            <?php endforeach; ?>
                            <?php $wt = rtet_fmt($interview['written_test'], rtet_max_for($con, $interview, $applicationNumber)); ?>
                            <div class="ti-stat"><div class="k">Written test (RTET)</div><div class="v"><?php echo $wt === null ? '<small>Not given</small>' : $h($wt); ?></div></div>
                            <div class="ti-stat"><div class="k">Duration</div><div class="v"><?php echo $interview['interview_duration'] ? $h($interview['interview_duration']) . ' <small>min</small>' : '<small>–</small>'; ?></div></div>
                        </div>
                        <div class="ti-sec">
                            <h6>Documents checked</h6>
                            <div class="ti-docs">
                                <?php foreach (array_filter(explode(',', (string)$interview['documents'])) as $d): ?><span class="ti-chip blue"><?php echo $h($docLabels[$d] ?? $d); ?></span><?php endforeach; ?>
                            </div>
                        </div>
                        <div class="ti-sec"><div class="row g-3">
                            <div class="col-md-6"><h6>Experience and qualifications</h6><div class="ti-text"><?php echo $h($interview['experience']); ?></div></div>
                            <div class="col-md-6"><h6>Remarks</h6><div class="ti-text"><?php echo $h($interview['remarks']); ?></div></div>
                        </div></div>
                        <div class="ti-sec">
                            <h6>Interview panel</h6>
                            <div class="ti-panel">
                                <?php foreach ($interviewers as $p): ?><span class="ti-person"><?php echo $h($p['name'] ?: $p['id']); ?> <small><?php echo $h(trim($p['id'] . ($p['position'] ? ' · ' . $p['position'] : ''))); ?></small></span><?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                <?php elseif (!$documentVerification): ?>
                    <div class="ti-card">
                        <div class="ti-note warn"><i class="bi bi-hourglass-split"></i>
                            <div>
                                <strong>Finish document verification first.</strong>
                                <?php if (!$uploadedFiles): ?> The applicant hasn't uploaded any documents yet.
                                <?php else: ?>
                                    <?php if ($missingFiles): ?> Not uploaded: <?php echo $h(implode(', ', array_map(fn($f) => $docLabels[$f] ?? $f, $missingFiles))); ?>.<?php endif; ?>
                                    <?php $toReview = array_values(array_unique(array_merge($unverifiedFiles, $pendingOther))); if ($toReview): ?> Still to review or re-upload: <?php echo $h(implode(', ', array_map(fn($f) => $docLabels[$f] ?? $f, $toReview))); ?>.<?php endif; ?>
                                <?php endif; ?>
                                <div class="mt-2"><a class="ti-btn soft" href="tap_doc_approval.php?application_number=<?php echo urlencode($applicant['application_number']); ?>"><i class="bi bi-file-earmark-check"></i> Open document verification</a></div>
                            </div>
                        </div>
                    </div>

                <?php else: ?>
                    <!-- Assessment form -->
                    <form class="ti-card" id="tiForm" method="post" action="technical_interview.php?applicationNumber_verify=<?php echo urlencode($applicationNumber); ?>" novalidate>

                        <div class="ti-sec">
                            <h6><span class="n">1</span> Documents you checked <span class="ti-req">*</span></h6>
                            <div class="ti-docs" id="tiDocs">
                                <?php foreach ($docLabels as $key => $label): ?>
                                    <label class="ti-check"><input type="checkbox" class="form-check-input" name="documents[]" value="<?php echo $h($key); ?>" <?php echo in_array($key, $checkedDocs, true) ? 'checked' : ''; ?>> <?php echo $h($label); ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="ti-sec">
                            <h6><span class="n">2</span> Scores</h6>
                            <p class="ti-sub mt-n1">Out of 10. Leave a score empty if it wasn't assessed<?php echo $association === 'Employee' ? '; for employees all scores are needed' : ''; ?>.</p>
                            <?php foreach ($scoreFields as $field => [$label, $col]): $v = $val($field, $col); ?>
                                <div class="ti-score">
                                    <label for="<?php echo $field; ?>"><?php echo $h($label); ?><?php echo $isRequired($field) ? ' <span class="ti-req">*</span>' : ''; ?></label>
                                    <div class="ti-scale" data-for="<?php echo $field; ?>" data-required="<?php echo $isRequired($field) ? '1' : ''; ?>">
                                        <input type="hidden" name="<?php echo $field; ?>" id="<?php echo $field; ?>" value="<?php echo $h($v); ?>">
                                        <?php for ($i = 1; $i <= 10; $i++): ?><button type="button" data-v="<?php echo $i; ?>" aria-label="<?php echo $h($label) . ' ' . $i; ?>"><?php echo $i; ?></button><?php endfor; ?>
                                        <button type="button" class="clear" data-v="">Clear</button>
                                        <span class="val"></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div class="ti-score">
                                <label for="writtenTest">Written test marks (RTET)<?php echo $isRequired('writtenTest') ? ' <span class="ti-req">*</span>' : ''; ?></label>
                                <div class="ti-written">
                                    <input type="number" class="form-control" name="writtenTest" id="writtenTest" placeholder="Marks" min="0" step="any" value="<?php echo $h($val('writtenTest', 'written_test')); ?>" <?php echo $isRequired('writtenTest') ? 'required' : ''; ?>>
                                    <span class="ti-sub align-self-center">out of</span>
                                    <input type="number" class="form-control" name="writtenTestMax" id="writtenTestMax" placeholder="Full marks" min="1" step="any" value="<?php echo $h($posted ? ($_POST['writtenTestMax'] ?? '') : (string)(rtet_full_marks($con, $applicationNumber) ?? '')); ?>">
                                    <button type="button" class="ti-btn soft" id="tiFetchRtet"><i class="bi bi-cloud-download"></i> Get from RTET</button>
                                </div>
                                <div class="ti-sub mt-1" id="writtenPct"></div>
                            </div>
                        </div>

                        <div class="ti-sec"><div class="row g-3">
                            <h6 class="col-12 mb-0"><span class="n">3</span> Notes</h6>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="experience">Experience and qualifications <span class="ti-req">*</span></label>
                                <textarea class="form-control" name="experience" id="experience" rows="4" required placeholder="What the applicant has done before, relevant skills"><?php echo $h($val('experience', 'experience')); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="remarks">Remarks <span class="ti-req">*</span></label>
                                <textarea class="form-control" name="remarks" id="remarks" rows="4" required placeholder="Your overall view and recommendation"><?php echo $h($val('remarks', 'remarks')); ?></textarea>
                            </div>
                        </div></div>

                        <div class="ti-sec">
                            <h6><span class="n">4</span> Interview panel <span class="ti-req">*</span></h6>
                            <div class="ti-panel" id="tiPanel"></div>
                            <div class="ti-add">
                                <input class="form-control" id="tiEmp" placeholder="Interviewer's associate number">
                                <button type="button" class="ti-btn soft" id="tiAdd"><i class="bi bi-person-plus"></i> Add</button>
                            </div>
                            <input type="hidden" name="interviewer_ids" id="interviewer_ids">
                            <div class="row g-3 mt-1 align-items-end">
                                <div class="col-sm-5 col-md-3">
                                    <label class="form-label fw-semibold" for="interview_duration">Duration (minutes) <span class="ti-req">*</span></label>
                                    <input type="number" class="form-control" name="interview_duration" id="interview_duration" min="1" required value="<?php echo $h($val('interview_duration', 'interview_duration')); ?>">
                                </div>
                                <div class="col ti-sub">Filled by <strong><?php echo $h($fullname ?? ''); ?></strong> (<?php echo $h($associatenumber); ?>)</div>
                            </div>
                        </div>

                        <div class="ti-sec">
                            <div class="form-check mb-3">
                                <input type="checkbox" class="form-check-input" id="declaration" name="declaration" required <?php echo ($posted ? !empty($_POST['declaration']) : ($interview['declaration'] ?? '') === 't') ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="declaration">I accept that I have read the terms of agreement and agree to abide by the terms and conditions mentioned therein. <span class="ti-req">*</span></label>
                            </div>
                            <div class="d-flex flex-wrap gap-3 align-items-center">
                                <button type="submit" class="ti-btn blue big" id="tiSubmit"><i class="bi bi-send"></i> Submit assessment</button>
                                <span class="ti-sub">Once submitted, the assessment can't be changed.</span>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($applicant && $documentVerification): ?>
        <!-- RTET details -->
        <div class="modal fade" id="tiRtetModal" tabindex="-1" aria-labelledby="tiRtetTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content" style="border-radius:16px">
                    <div class="modal-header border-0">
                        <h5 class="modal-title fw-bold" id="tiRtetTitle">Written test (RTET)</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body pt-0">
                        <div id="tiRtetBody" class="ti-sub">Loading…</div>
                        <details class="mt-3">
                            <summary class="fw-semibold">Before you share the OTP</summary>
                            <ol class="mt-2 mb-0 small">
                                <li>Ask the applicant to log in to their profile and open the <strong>Assessment</strong> section.</li>
                                <li>Check that their exam setup meets the required standards.</li>
                                <li>Only then share the OTP.</li>
                                <li>Remind them the exam is monitored, and suspicious activity can disqualify them.</li>
                            </ol>
                        </details>
                    </div>
                    <div class="modal-footer border-0">
                        <a class="ti-btn light me-auto d-none" id="tiRtetAn" target="_blank" rel="noopener"><i class="bi bi-bar-chart-line"></i> Exam analysis <i class="bi bi-box-arrow-up-right"></i></a>
                        <button type="button" class="ti-btn soft" id="tiRtetRefresh"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                        <button type="button" class="ti-btn blue" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <?php if ($applicant && $documentVerification): ?>
        <script>
            (function() {
                const app = <?php echo json_encode($applicationNumber); ?>;
                const $ = (s, el = document) => el.querySelector(s);
                const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const toast = (msg) => {
                    const t = document.createElement('div');
                    t.className = 'ti-toast'; t.textContent = msg;
                    document.body.appendChild(t);
                    setTimeout(() => t.remove(), 2800);
                };
                const post = (data) => {
                    const fd = new FormData();
                    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
                    return fetch('payment-api.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json());
                };

                // ---- RTET details (OTP, status)
                const rtetBtn = $('#tiRtet');
                function loadRtet() {
                    const body = $('#tiRtetBody');
                    const an = $('#tiRtetAn');
                    an.classList.add('d-none');   // shown again once the exam is completed
                    body.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Loading…';
                    fetch('get_exam_details.php?application_number=' + encodeURIComponent(app), { credentials: 'same-origin' })
                        .then(r => r.json())
                        .then(d => {
                            if (!d.success) { body.innerHTML = '<div class="ti-note info"><i class="bi bi-info-circle"></i><div>The written test hasn\'t been created for this applicant yet.</div></div>'; return; }
                            const status = { pending: ['waiting', 'Not started yet'], active: ['blue', 'In progress'], submitted: ['ok', 'Completed'] }[d.status] || ['grey', 'Unknown status'];
                            body.innerHTML = `
                                <div class="d-flex justify-content-between align-items-center"><div><div class="fw-semibold text-dark">${esc(d.examName)}</div><div>Session ${esc(d.sessionId)}</div></div><span class="ti-chip ${status[0]}">${status[1]}</span></div>
                                <div class="mt-3">OTP</div><div class="ti-otp">${esc(d.otp)}</div>
`;
                            if (d.status === 'submitted') {
                                an.href = 'redirect_iexplore.php?path=exam_analysis&session_name=' + encodeURIComponent(d.sessionId) + '&auth_code=' + encodeURIComponent(d.otp);
                                an.classList.remove('d-none');
                            }
                        })
                        .catch(() => { body.textContent = 'Could not load the test details. Please try again.'; });
                }
                if (rtetBtn) {
                    const modal = new bootstrap.Modal($('#tiRtetModal'));
                    rtetBtn.addEventListener('click', () => { modal.show(); loadRtet(); });
                    $('#tiRtetRefresh').addEventListener('click', loadRtet);
                }

                const form = $('#tiForm');
                if (!form) return;

                // ---- 1-10 score scales (clicking the selected number again clears it)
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

                // ---- Written test: marks, full marks and percentage
                function writtenPct() {
                    const m = parseFloat($('#writtenTest').value), x = parseFloat($('#writtenTestMax').value);
                    $('#writtenPct').textContent = (m >= 0 && x > 0) ? (m + ' / ' + x + ' · ' + Math.round(m / x * 100) + '%' + (m > x ? ' – more than the full marks?' : '')) : '';
                }
                $('#writtenTest').addEventListener('input', writtenPct);
                $('#writtenTestMax').addEventListener('input', writtenPct);
                writtenPct();

                // ---- Written test from RTET
                $('#tiFetchRtet').addEventListener('click', function() {
                    const btn = this;
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Getting';
                    post({ 'form-type': 'fetch_rtet', application_number: app })
                        .then(r => {
                            if (r.status === 'success') {
                                $('#writtenTest').value = parseFloat(r.writtenTest);
                                if (r.writtenMax) $('#writtenTestMax').value = parseFloat(r.writtenMax);
                                writtenPct();
                                toast('Written test marks filled in' + (r.writtenMax ? ' (out of ' + parseFloat(r.writtenMax) + ').' : '.'));
                            }
                            else toast(r.message || 'No result found.');
                        })
                        .catch(() => toast('Could not reach the RTET results.'))
                        .finally(() => { btn.disabled = false; btn.innerHTML = '<i class="bi bi-cloud-download"></i> Get from RTET'; });
                });

                // ---- Interview panel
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
                    post({ 'form-type': 'fetch_employee', employee_no: id })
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

                // ---- Check before sending
                form.addEventListener('submit', e => {
                    const problems = [];
                    if (!form.querySelector('input[name="documents[]"]:checked')) problems.push('documents you checked');
                    form.querySelectorAll('.ti-scale[data-required="1"]').forEach(s => { if (!s.querySelector('input').value) problems.push(s.closest('.ti-score').querySelector('label').textContent.replace('*', '').trim().toLowerCase()); });
                    if ($('#writtenTest').required && $('#writtenTest').value === '') problems.push('written test marks');
                    if ($('#writtenTest').value !== '') {
                        const wm = parseFloat($('#writtenTest').value), wx = parseFloat($('#writtenTestMax').value);
                        if (!(wx > 0)) problems.push('the full marks of the written test ("Out of")');
                        else if (wm < 0 || wm > wx) problems.push('written test marks between 0 and the full marks');
                    }
                    if (!$('#experience').value.trim()) problems.push('experience and qualifications');
                    if (!$('#remarks').value.trim()) problems.push('remarks');
                    if (!panel.length) problems.push('at least one interviewer');
                    if (!(+$('#interview_duration').value > 0)) problems.push('interview duration');
                    if (!$('#declaration').checked) problems.push('the declaration');
                    if (problems.length) {
                        e.preventDefault();
                        toast('Still needed: ' + problems.join(', ') + '.');
                        return;
                    }
                    $('#tiSubmit').disabled = true;
                    $('#tiSubmit').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Submitting';
                });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
