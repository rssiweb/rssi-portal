<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");
include(__DIR__ . "/../image_functions.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . "/../../util/interview_slots_util.php";
require_once __DIR__ . "/../../util/interview_outcome.php";
require_once __DIR__ . "/../../util/rtet_marks.php";
require_once __DIR__ . "/../../util/applicant_docs.php";

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$fmt = fn($ts, $f = 'd M Y, g:i a') => ($ts && ($t = strtotime($ts))) ? date($f, $t) : '';

$application_number = trim((string)($_GET['application_number'] ?? ''));

// ---------------------------------------------------------------- Who can take an interview
// signup.tech_interviewer / hr_interviewer: an associate number, or 'role:<Role>' (everyone with that role).
// Nobody chosen = Admin (see pending_tasks_sources.php). Needs migrations/interviewer_assignment.sql.
$res = pg_query($con, "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'signup' AND column_name IN ('tech_interviewer', 'hr_interviewer')");
$hasInterviewerCols = $res && (int)pg_fetch_result($res, 0, 0) === 2;
$interviewerPeople = [];
$interviewerRoles = [];
if ($hasInterviewerCols) {
    $res = pg_query($con, "SELECT associatenumber, fullname, position, role FROM rssimyaccount_members WHERE filterstatus = 'Active' ORDER BY fullname");
    while ($res && ($r = pg_fetch_assoc($res))) {
        $interviewerPeople[$r['associatenumber']] = $r;
        if ($r['role'] !== null && $r['role'] !== '') $interviewerRoles[$r['role']] = true;
    }
    $interviewerRoles = array_keys($interviewerRoles);
    sort($interviewerRoles);
}
function ap_interviewer_value($v, $people, $roles)
{
    $v = trim((string)$v);
    if ($v === '') return null;
    if (strpos($v, 'role:') === 0) return in_array(substr($v, 5), $roles, true) ? $v : false;
    return isset($people[$v]) ? $v : false;
}
function ap_interviewer_label($v, $people)
{
    if ($v === null || $v === '') return 'Not assigned (goes to Admin)';
    if (strpos($v, 'role:') === 0) return 'Anyone with role ' . substr($v, 5);
    return isset($people[$v]) ? $people[$v]['fullname'] . ' (' . $v . ')' : $v;
}

// ---------------------------------------------------------------- Load the applicant
function ap_load($con, $app)
{
    $res = pg_query_params($con, "SELECT s.*, ol.name AS branch_name FROM signup s
                                  LEFT JOIN office_locations ol ON ol.id::text = s.branch::text
                                  WHERE s.application_number = $1", [$app]);
    return $res ? pg_fetch_assoc($res) : null;
}
$a = $application_number !== '' ? ap_load($con, $application_number) : null;

// What may be done now. Same rules as before; the server checks them too.
function ap_rules($a)
{
    global $role;
    $st = (string)($a['application_status'] ?? '');
    $active = ($a['is_active'] ?? 't') !== 'f';
    // A closed interview (no-show / not completed) can be given another chance by setting a new time for that round
    $closed = in_array($st, ['No-Show', 'Interview Not Completed'], true);
    $hasHr = !empty($a['hr_interview_schedule']);
    return [
        'photo' => $active && in_array($st, ['Application Submitted', 'Application Re-Submitted', 'Identity verification document submitted'], true) && $a['photo_verification'] !== 'Approved',
        'identity' => $active && $a['photo_verification'] === 'Approved' && $a['identity_verification'] !== 'Approved' && !empty($a['supporting_document'])
            && !($a['identity_verification'] === 'Rejected' && $st !== 'Identity verification document submitted'),
        'tech_schedule' => $active && (($st === 'Identity Verification Completed' && empty($a['tech_interview_schedule']) && empty($a['hr_interview_schedule']))
            || in_array($st, ['Technical Interview Scheduled', 'Technical Interview Incomplete'], true) || ($closed && !$hasHr && !empty($a['tech_interview_schedule']))),
        'tech_skip' => $active && $st === 'Identity Verification Completed' && ($a['skip_tech_interview'] ?? '') !== 't',
        'hr_schedule' => $active && (($st === 'Technical Interview Completed' && empty($a['hr_interview_schedule'])) || in_array($st, ['HR Interview Scheduled', 'HR Interview Incomplete'], true)
            || ($closed && $hasHr)),
        'hr_skip' => $active && $st === 'Technical Interview Completed' && ($a['skip_hr_interview'] ?? '') !== 't',
        'no_show' => $active && in_array($st, ['Technical Interview Scheduled', 'HR Interview Scheduled', 'Technical Interview Incomplete', 'HR Interview Incomplete'], true),
        'offer' => $active && $st === 'Recommended' && empty($a['offer_extended']),
        'cancel' => $active,
        'tech_interviewer' => in_array($st, ['Identity Verification Completed', 'Technical Interview Scheduled', 'Technical Interview Incomplete'], true) || ($closed && !$hasHr),
        'hr_interviewer' => in_array($st, ['Technical Interview Completed', 'HR Interview Scheduled', 'HR Interview Incomplete', 'On Hold'], true) || ($closed && $hasHr),
        // the 6-month wait before applying again (util/interview_outcome.php); only Admin can waive it
        'waive' => (string)$role === 'Admin' && io_ready($GLOBALS['con']) && io_cooling_until($a) !== null,
    ];
}

// ---------------------------------------------------------------- Save (one action at a time)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a) {
    $action = (string)($_POST['action'] ?? '');
    $can = ap_rules($a);
    $set = [];          // column => value
    $mail = null;       // [template, data]
    $flash = ['ok', 'Saved.'];
    $email = (string)$a['email'];
    $name = (string)$a['applicant_name'];
    $baseMail = ["application_number" => $application_number, "applicant_name" => $name];
    $assign = function ($col) use (&$set, $hasInterviewerCols, $interviewerPeople, $interviewerRoles) {
        if (!$hasInterviewerCols || !isset($_POST[$col])) return;
        $v = ap_interviewer_value($_POST[$col], $interviewerPeople, $interviewerRoles);
        if ($v !== false) $set[$col] = $v;
    };
    $when = function ($field) {
        $v = trim((string)($_POST[$field] ?? ''));
        $t = $v !== '' ? strtotime($v) : false;
        return $t ? date('Y-m-d H:i:s', $t) : null;
    };
    $sameTime = fn($old, $new) => $old && $new && strtotime($old) === strtotime($new);
    $log = [];          // interview history to add once the change is saved: [round, action, fields]
    $by = (string)$associatenumber;
    $histFor = function ($round, $old, $new) use ($a, $sameTime, $by) {
        if (in_array($a['application_status'], ['No-Show', 'Interview Not Completed'], true)) return [$round, 'reopened', ['old' => $old, 'new' => $new, 'by' => $by, 'note' => 'Another chance given in the applicant profile']];
        if (!$old) return [$round, 'scheduled', ['new' => $new, 'by' => $by]];
        if (!$sameTime($old, $new)) return [$round, 'rescheduled', ['old' => $old, 'new' => $new, 'by' => $by, 'note' => 'Changed in the applicant profile']];
        return null;
    };

    switch ($action) {
        case 'photo':
            $v = $_POST['value'] ?? '';
            if (!$can['photo'] || !in_array($v, ['Approved', 'Rejected'], true)) break;
            $set = ['photo_verification' => $v, 'application_status' => $v === 'Approved' ? 'Photo Verification Completed' : 'Photo Verification Failed'];
            if ($v === 'Rejected') $mail = ['tap_photo_verification_failed', $baseMail];
            $flash = ['ok', $v === 'Approved' ? 'Photo approved.' : 'Photo rejected. The applicant has been emailed.'];
            break;

        case 'identity':
            $v = $_POST['value'] ?? '';
            if (!$can['identity'] || !in_array($v, ['Approved', 'Rejected'], true)) break;
            $set = ['identity_verification' => $v, 'application_status' => $v === 'Approved' ? 'Identity Verification Completed' : 'Identity Verification Failed'];
            $mail = [$v === 'Approved' ? 'tap_identity_verification_completed' : 'tap_identity_verification_failed', $baseMail];
            $flash = ['ok', 'Identity ' . strtolower($v) . '. The applicant has been emailed.'];
            break;

        case 'tech_schedule':
            $t = $when('tech_interview_schedule');
            if (!$can['tech_schedule'] || !$t) { $flash = ['err', 'Pick a date and time for the technical interview.']; $set = null; break; }
            $online = !empty($_POST['online_interview_initiated']);
            $set = ['tech_interview_schedule' => $t, 'application_status' => 'Technical Interview Scheduled', 'online_interview_initiated' => $online ? 'true' : 'false'];
            if (in_array($a['application_status'], ['No-Show', 'Interview Not Completed'], true)) $set['no_show'] = 'false';
            if ($ev = $histFor('tech', $a['tech_interview_schedule'] ?: null, $t)) $log[] = $ev;
            $assign('tech_interviewer');
            // The applicant is emailed when the time is new or changed (not when only the interviewer changes)
            if (!$sameTime($a['tech_interview_schedule'], $t) || ($a['online_interview_initiated'] === 't') !== $online || $a['application_status'] !== 'Technical Interview Scheduled') {
                if ($online) {
                    $mail = ['tap_pi_schedule_online', $baseMail + ["tech_interview_schedule" => date("d/m/Y", strtotime($t))]];
                } else {
                    $assoc = (string)$a['association'];
                    $template = ($assoc === 'Volunteer' || $assoc === 'Intern' || ($assoc === 'Employee' && $a['post_select'] !== 'Faculty')) ? 'tap_pi_schedule' : 'tap_technical_interview_schedule';
                    $mail = [$template, $baseMail + ["tech_interview_schedule" => date("d/m/Y g:i a", strtotime($t)), "post_select" => (string)$a['post_select']]];
                }
                $flash = ['ok', 'Technical interview scheduled for ' . date('d M, g:i a', strtotime($t)) . '. The applicant has been emailed.'];
            } else {
                $flash = ['ok', 'Saved. The interview time is unchanged, so the applicant was not emailed again.'];
            }
            break;

        case 'tech_skip':
            if (!$can['tech_skip']) break;
            $set = ['skip_tech_interview' => 'true', 'application_status' => 'Technical Interview Completed'];
            $flash = ['ok', 'Technical interview skipped. You can now schedule the HR interview.'];
            break;

        case 'hr_schedule':
            $t = $when('hr_interview_schedule');
            if (!$can['hr_schedule'] || !$t) { $flash = ['err', 'Pick a date and time for the HR interview.']; $set = null; break; }
            $set = ['hr_interview_schedule' => $t, 'application_status' => 'HR Interview Scheduled'];
            if (in_array($a['application_status'], ['No-Show', 'Interview Not Completed'], true)) $set['no_show'] = 'false';
            if ($ev = $histFor('hr', $a['hr_interview_schedule'] ?: null, $t)) $log[] = $ev;
            $assign('hr_interviewer');
            if (!$sameTime($a['hr_interview_schedule'], $t) || $a['application_status'] !== 'HR Interview Scheduled') {
                $mail = ['tap_hr_interview_schedule', $baseMail + ["hr_interview_schedule" => date("d/m/Y g:i a", strtotime($t))]];
                $flash = ['ok', 'HR interview scheduled for ' . date('d M, g:i a', strtotime($t)) . '. The applicant has been emailed.'];
            } else {
                $flash = ['ok', 'Saved. The interview time is unchanged, so the applicant was not emailed again.'];
            }
            break;

        case 'hr_skip':
            if (!$can['hr_skip']) break;
            $set = ['skip_hr_interview' => 'true', 'application_status' => 'Recommended'];
            $flash = ['ok', 'HR interview skipped. The applicant is now Recommended.'];
            break;

        case 'assign':
            $col = $_POST['column'] ?? '';
            if (!in_array($col, ['tech_interviewer', 'hr_interviewer'], true) || !$can[$col]) break;
            $assign($col);
            $flash = ['ok', 'Interviewer updated.'];
            break;

        case 'no_show':
            if (!$can['no_show']) break;
            $set = ['no_show' => 'true', 'application_status' => 'No-Show'];
            $log[] = [strpos($a['application_status'], 'HR') === 0 ? 'hr' : 'tech', 'no_show', ['old' => null, 'by' => $by, 'note' => 'Marked in the applicant profile']];
            $mail = ['tap_no_show', $baseMail];
            $flash = ['ok', 'Marked as a no-show. The applicant has been emailed.'];
            break;

        case 'waive_cooling':
            $why = trim((string)($_POST['waive_reason'] ?? ''));
            if (!$can['waive']) break;
            if ($why === '') { $flash = ['err', 'Please write why the wait is being waived.']; $set = null; break; }
            $set = ['cooling_waived' => 'true'];
            $log[] = [null, 'cooling_waived', ['by' => $by, 'note' => mb_substr($why, 0, 1000)]];
            $flash = ['ok', 'The ' . IO_COOLING_MONTHS . '-month wait is waived. This person can apply again now.'];
            break;

        case 'cancel':
            if (!$can['cancel']) break;
            $set = ['is_active' => 'false', 'application_status' => 'Cancelled'];
            $flash = ['ok', 'Application cancelled.'];
            break;

        case 'remarks':
            $set = ['remarks' => (string)($_POST['remarks'] ?? '')];
            $flash = ['ok', 'Remarks saved.'];
            break;

        case 'offer':
            $v = $_POST['value'] ?? '';
            if (!$can['offer'] || !in_array($v, ['Yes', 'No'], true)) break;
            if ($v === 'No') {
                $set = ['offer_extended' => 'No', 'application_status' => 'Offer Not Extended'];
                $flash = ['ok', 'Recorded: offer not extended.'];
                break;
            }
            // Offer extended: create the associate's record from the application, in one go
            pg_query($con, "BEGIN");
            $ins = pg_query_params($con, "
                INSERT INTO rssimyaccount_members (
                    fullname, email, basebranch, gender, dateofbirth, currentaddress, permanentaddress, workexperience,
                    nationalidentifier, applicationnumber, position, engagement, phone, identifier, raw_photo, filterstatus,
                    iddoc, eduq, mjorsub, approvedby, associatenumber, college_name, enrollment_number)
                SELECT applicant_name, email, NULLIF(TRIM(branch::text), '')::integer, gender, date_of_birth,
                    postal_address, permanent_address, work_experience, identifier_number, application_number, post_select,
                    association, telephone, identifier, applicant_photo, 'In Progress', supporting_document,
                    education_qualification, specialization, $2,
                    CONCAT(RIGHT(EXTRACT(YEAR FROM CURRENT_DATE)::text, 2), LPAD(EXTRACT(MONTH FROM CURRENT_DATE)::text, 2, '0'),
                           LPAD(RIGHT(NEXTVAL('global_entity_seq')::text, 3), 3, '0')),
                    college_name, enrollment_number
                FROM signup WHERE application_number = $1
                RETURNING associatenumber", [$application_number, (string)$associatenumber]);
            $newId = ($ins && pg_affected_rows($ins) > 0) ? pg_fetch_result($ins, 0, 0) : null;
            $upd = $newId ? pg_query_params($con, "UPDATE signup SET offer_extended = 'Yes', application_status = 'Offer Extended' WHERE application_number = $1", [$application_number]) : false;
            if ($newId && $upd && pg_affected_rows($upd) === 1) {
                pg_query($con, "COMMIT");
                $_SESSION['ap_flash'] = ['ok', "Offer extended. Associate record created with number $newId."];
            } else {
                $err = pg_last_error($con);
                pg_query($con, "ROLLBACK");
                error_log('applicant_profile offer failed: ' . $err);
                $_SESSION['ap_flash'] = ['err', 'Could not create the associate record. Nothing was changed. ' . $err];
            }
            header('Location: applicant_profile.php?application_number=' . urlencode($application_number));
            exit;
    }

    if ($set === null) {
        $_SESSION['ap_flash'] = $flash;
    } elseif (!$set) {
        $_SESSION['ap_flash'] = ['err', 'That step is not open for this applicant right now. The page has been refreshed.'];
    } else {
        $cols = [];
        $vals = [];
        foreach ($set as $col => $val) {
            $vals[] = $val;
            $cols[] = $col . ' = $' . count($vals);
        }
        $vals[] = $application_number;
        $res = pg_query_params($con, "UPDATE signup SET " . implode(', ', $cols) . " WHERE application_number = $" . count($vals), $vals);
        if ($res && pg_affected_rows($res) === 1) {
            foreach ($log as [$lr, $la, $lf]) io_log($con, $application_number, $lr, $la, $lf);
            if ($mail && $email !== '') {
                try {
                    sendEmail($mail[0], $mail[1], $email, false);
                } catch (Throwable $e) {
                    error_log('applicant_profile email failed: ' . $e->getMessage());
                }
            }
            $_SESSION['ap_flash'] = $flash;
        } else {
            $_SESSION['ap_flash'] = ['err', 'Could not save. Please try again.'];
        }
    }
    header('Location: applicant_profile.php?application_number=' . urlencode($application_number));
    exit;
}

// ---------------------------------------------------------------- Page data
$flash = $_SESSION['ap_flash'] ?? null;
unset($_SESSION['ap_flash']);

$list = [];
$statusCounts = [];
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterQ = trim((string)($_GET['q'] ?? ''));
$needsAction = ['Application Submitted', 'Application Re-Submitted', 'Identity verification document submitted', 'Photo Verification Completed',
    'Identity Verification Completed', 'Technical Interview Completed', 'Recommended'];

if (!$a) {
    $where = ['true'];
    $params = [];
    if ($filterStatus === '_action') {
        $params[] = '{' . implode(',', array_map(fn($s) => '"' . $s . '"', $needsAction)) . '}';
        $where[] = 'application_status = ANY($' . count($params) . '::text[]) AND COALESCE(is_active, true)';
    } elseif ($filterStatus !== '') {
        $params[] = $filterStatus;
        $where[] = 'application_status = $' . count($params);
    }
    if ($filterQ !== '') {
        $params[] = '%' . $filterQ . '%';
        $where[] = '(applicant_name ILIKE $' . count($params) . ' OR application_number ILIKE $' . count($params) . ' OR email ILIKE $' . count($params) . ' OR telephone ILIKE $' . count($params) . ')';
    }
    $res = pg_query_params($con, "SELECT application_number, applicant_name, association, post_select, application_status, timestamp, is_active
                                  FROM signup WHERE " . implode(' AND ', $where) . " ORDER BY timestamp DESC NULLS LAST LIMIT 60", $params);
    $list = $res ? (pg_fetch_all($res) ?: []) : [];
    $res = pg_query($con, "SELECT application_status, COUNT(*) AS n FROM signup WHERE application_status IS NOT NULL GROUP BY 1 ORDER BY 2 DESC");
    while ($res && ($r = pg_fetch_assoc($res))) $statusCounts[$r['application_status']] = (int)$r['n'];
}

$can = $a ? ap_rules($a) : [];
$tech = $hr = null;
$interviewPrefs = [];
if ($a) {
    $res = pg_query_params($con, "SELECT * FROM interview WHERE application_number = $1 LIMIT 1", [$application_number]);
    $tech = $res ? pg_fetch_assoc($res) : null;
    $res = @pg_query_params($con, "SELECT hr_interview_status, remarks FROM hr_interview WHERE application_number = $1 LIMIT 1", [$application_number]);
    $hr = $res ? pg_fetch_assoc($res) : null;
    $interviewPrefs = isl_get_prefs($con, $application_number);
}
$ioEvents = $a ? io_events($con, $application_number) : [];
$coolUntil = $a ? io_cooling_until($a) : null;
// Applied again while an earlier unsuccessful application was still in its wait (same email, phone or Aadhaar)
$reapply = $a ? io_cooling_match($con, (string)$a['email'], (string)$a['telephone'], (string)($a['identifier_number'] ?? ''),
                                 $a['timestamp'] ? date('Y-m-d', strtotime($a['timestamp'])) : null, $application_number) : null;

// Status colours
$tone = function ($st) {
    $st = (string)$st;
    if (in_array($st, ['Cancelled', 'No-Show', 'Photo Verification Failed', 'Identity Verification Failed', 'Not Recommended', 'Offer Not Extended', 'Interview Not Completed'], true)) return 'rejected';
    if (in_array($st, ['Offer Extended', 'Recommended'], true)) return 'ok';
    if (in_array($st, ['On Hold', 'Technical Interview Incomplete', 'HR Interview Incomplete'], true)) return 'waiting';
    if (stripos($st, 'Scheduled') !== false) return 'blue';
    return 'grey';
};

// The six stages, for the tracker at the top
$stages = [];
if ($a) {
    $st = (string)$a['application_status'];
    $avg = null;
    if ($tech) {
        $vals = array_filter([$tech['subject_knowledge'], $tech['computer_knowledge'], $tech['demo_class']], fn($v) => $v !== null && $v !== '');
        $avg = $vals ? round(array_sum($vals) / count($vals), 1) : null;
    }
    $photoCheck = $a['photo_verification'];
    $ident = $a['identity_verification'];
    $stages = [
        ['Application', 'done', $fmt($a['timestamp'], 'd M Y')],
        ['Photo', $photoCheck === 'Approved' ? 'done' : ($photoCheck === 'Rejected' ? 'fail' : 'now'), $photoCheck ?: 'To check'],
        ['Identity', $ident === 'Approved' ? 'done' : ($ident === 'Rejected' ? 'fail' : ($photoCheck === 'Approved' ? 'now' : 'todo')), $ident ?: ($photoCheck === 'Approved' ? (empty($a['supporting_document']) ? 'Waiting for document' : 'To check') : '')],
    ];
    if (($a['skip_tech_interview'] ?? '') === 't') $stages[] = ['Technical interview', 'done', 'Skipped'];
    elseif ($tech) {
        // written test with its full marks and percentage, e.g. "Written 18 / 25 · 72%" (util/rtet_marks.php)
        $wt = rtet_fmt($tech['written_test'], rtet_max_for($con, $tech, (string)$application_number));
        if ($wt !== null) $wt .= rtet_source_note($tech);
        // documents still not verified on Document verification (util/applicant_docs.php)
        $gapCount = count(ad_status($con, (string)$application_number, (string)$a['education_qualification'], $a['association'] ?? null)['gaps']);
        $stages[] = ['Technical interview', 'done', trim(($avg !== null ? "Average $avg/10" : 'Assessed') . ($wt !== null ? ' · Written ' . $wt : '')
            . ($gapCount ? ' · ' . $gapCount . ' document' . ($gapCount === 1 ? '' : 's') . ' not verified' : ''))];
    }
    elseif ($st === 'No-Show' && !empty($a['tech_interview_schedule']) && empty($a['hr_interview_schedule'])) $stages[] = ['Technical interview', 'fail', 'No-show'];
    elseif ($st === 'Interview Not Completed' && empty($a['hr_interview_schedule'])) $stages[] = ['Technical interview', 'fail', 'Not completed'];
    elseif ($st === 'Technical Interview Incomplete') $stages[] = ['Technical interview', 'now', 'Incomplete · needs a date'];
    elseif (!empty($a['tech_interview_schedule'])) $stages[] = ['Technical interview', 'now', $fmt($a['tech_interview_schedule'], 'd M, g:i a')];
    else $stages[] = ['Technical interview', $ident === 'Approved' ? 'now' : 'todo', $ident === 'Approved' ? 'To schedule' : ''];

    $techDone = ($a['skip_tech_interview'] ?? '') === 't' || $tech || in_array($st, ['Technical Interview Completed', 'HR Interview Scheduled', 'On Hold', 'Recommended', 'Not Recommended', 'Offer Extended', 'Offer Not Extended'], true);
    if (($a['skip_hr_interview'] ?? '') === 't') $stages[] = ['HR interview', 'done', 'Skipped'];
    elseif ($hr && in_array($hr['hr_interview_status'], ['Recommended', 'Not Recommended'], true)) $stages[] = ['HR interview', $hr['hr_interview_status'] === 'Recommended' ? 'done' : 'fail', $hr['hr_interview_status']];
    elseif ($st === 'No-Show' && !empty($a['hr_interview_schedule'])) $stages[] = ['HR interview', 'fail', 'No-show'];
    elseif ($st === 'Interview Not Completed' && !empty($a['hr_interview_schedule'])) $stages[] = ['HR interview', 'fail', 'Not completed'];
    elseif ($st === 'HR Interview Incomplete') $stages[] = ['HR interview', 'now', 'Incomplete · needs a date'];
    elseif ($hr && $hr['hr_interview_status'] === 'On Hold') $stages[] = ['HR interview', 'now', 'On hold'];
    elseif (!empty($a['hr_interview_schedule'])) $stages[] = ['HR interview', 'now', $fmt($a['hr_interview_schedule'], 'd M, g:i a')];
    else $stages[] = ['HR interview', $techDone ? 'now' : 'todo', $techDone ? 'To schedule' : ''];

    $off = $a['offer_extended'];
    $stages[] = ['Offer', $off === 'Yes' ? 'done' : ($off === 'No' ? 'fail' : ($st === 'Recommended' ? 'now' : 'todo')), $off === 'Yes' ? 'Extended' : ($off === 'No' ? 'Not extended' : ($st === 'Recommended' ? 'To decide' : ''))];
    if (($a['is_active'] ?? 't') === 'f' || $st === 'Cancelled') foreach ($stages as &$s) if ($s[1] === 'now') { $s[1] = 'todo'; } unset($s);
}

$photoUrl = $a && !empty($a['applicant_photo']) ? processImageUrl($a['applicant_photo']) : '';
$val = fn($k) => trim((string)($a[$k] ?? ''));
$dash = fn($v) => ($v === null || trim((string)$v) === '') ? '–' : $v;
$localTime = fn($ts) => $ts ? date('Y-m-d\TH:i', strtotime($ts)) : '';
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
        .ap { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .ap-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .ap-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
        .ap-find { display: flex; gap: 8px; margin-left: auto; min-width: min(100%, 340px); }
        .ap-btn { border: 0; border-radius: 9px; padding: 6px 13px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; cursor: pointer; }
        .ap-btn.soft { background: var(--soft); color: #374151; }
        .ap-btn.soft:hover { background: #eceff4; color: #111827; }
        .ap-btn.blue { background: var(--blue); color: #fff; }
        .ap-btn.ok { background: #e6f4ea; color: #137333; }
        .ap-btn.ok:hover { background: #137333; color: #fff; }
        .ap-btn.no { background: #fdecea; color: #b3261e; }
        .ap-btn.no:hover { background: #b3261e; color: #fff; }
        .ap-btn.big { padding: 9px 18px; font-size: 14px; border-radius: 11px; }
        .ap-btn:disabled { opacity: .55; cursor: default; }
        .ap-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .ap-chip.waiting { background: #fef7e0; color: #8a5a00; }
        .ap-chip.ok { background: #e6f4ea; color: #137333; }
        .ap-chip.rejected { background: #fdecea; color: #b3261e; }
        .ap-chip.grey { background: #f1f3f4; color: #5f6368; }
        .ap-chip.blue { background: #e8f0fe; color: #1a56c4; }
        .ap-sub { color: var(--sub); font-size: 13px; }
        .ap-head { display: grid; grid-template-columns: 96px minmax(0, 1fr) auto; gap: 18px; align-items: start; }
        .ap-photo { width: 96px; height: 120px; border-radius: 12px; overflow: hidden; background: var(--soft); display: flex; align-items: center; justify-content: center; color: #c3cfe2; font-size: 36px; }
        .ap-photo a { display: block; width: 100%; height: 100%; }
        .ap-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .ap-name { font-size: 20px; font-weight: 700; color: #111827; margin: 0; }
        .ap-facts { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 8px; font-size: 14px; color: #374151; }
        .ap-facts i { color: #9aa4b2; margin-right: 4px; }
        .ap-links { display: flex; flex-direction: column; gap: 6px; }
        /* stage tracker */
        .ap-track { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--line); }
        .ap-stage { position: relative; padding-top: 30px; text-align: center; }
        .ap-stage::before { content: ''; position: absolute; top: 11px; left: -50%; right: 50%; height: 2px; background: var(--line); }
        .ap-stage:first-child::before { display: none; }
        .ap-stage.done::before, .ap-stage.fail::before, .ap-stage.now::before { background: #a8c7fa; }
        .ap-dot { position: absolute; top: 0; left: 50%; transform: translateX(-50%); width: 24px; height: 24px; border-radius: 50%; background: #fff; border: 2px solid #d0d7e2; display: flex; align-items: center; justify-content: center; font-size: 13px; color: #fff; z-index: 1; }
        .ap-stage.done .ap-dot { background: #1e8e3e; border-color: #1e8e3e; }
        .ap-stage.fail .ap-dot { background: #d93025; border-color: #d93025; }
        .ap-stage.now .ap-dot { border-color: var(--blue); box-shadow: 0 0 0 4px #e8f0fe; }
        .ap-stage .t { font-size: 13px; font-weight: 600; color: #111827; }
        .ap-stage .d { font-size: 12px; color: var(--sub); }
        .ap-stage.todo .t { color: #9aa4b2; }
        /* next step */
        .ap-next { border: 1px solid #c6dafc; background: linear-gradient(180deg, #f5f9ff 0, #fff 70px); }
        .ap-next h5 { font-weight: 700; margin: 0 0 4px; }
        .ap-step { padding: 14px 0; border-top: 1px solid var(--line); }
        .ap-step:first-of-type { border-top: 0; padding-top: 6px; }
        .ap-step h6 { font-weight: 700; color: #111827; margin-bottom: 6px; }
        .ap-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ap-row .form-control, .ap-row .form-select { max-width: 280px; }
        .ap-prefs { list-style: none; padding: 0; margin: 6px 0 0; display: flex; flex-wrap: wrap; gap: 6px; }
        .ap-prefs button { border: 1px solid var(--line); background: #fff; border-radius: 9px; padding: 4px 10px; font-size: 13px; }
        .ap-prefs button:hover { background: #e8f0fe; border-color: #c6dafc; }
        .ap-done { background: var(--soft); border-radius: 12px; padding: 12px 14px; font-size: 14px; color: #374151; }
        /* details */
        .ap-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        .ap-dl { display: grid; grid-template-columns: 170px minmax(0, 1fr); gap: 8px 14px; font-size: 14px; margin: 0; }
        .ap-dl dt { color: var(--sub); font-weight: 500; }
        .ap-dl dd { margin: 0; color: #111827; overflow-wrap: anywhere; white-space: pre-line; }
        .ap-card h6.sec { font-weight: 700; color: #111827; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
        .ap-card h6.sec i { color: #9aa4b2; }
        .ap-hist { list-style: none; margin: 0; padding: 0; font-size: 14px; }
        .ap-hist li { padding: 8px 0; border-bottom: 1px solid #eceff4; }
        .ap-hist li:last-child { border-bottom: 0; }
        .ap-files { display: flex; flex-wrap: wrap; gap: 8px; }
        .ap-file { display: inline-flex; align-items: center; gap: 8px; border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; font-size: 14px; color: #1f2937; text-decoration: none; }
        .ap-file:hover { background: var(--soft); }
        .ap-file.none { color: #9aa4b2; border-style: dashed; }
        .ap-note { border-radius: 12px; padding: 12px 14px; font-size: 14px; display: flex; gap: 10px; align-items: flex-start; margin-bottom: 18px; }
        .ap-note.ok { background: #e6f4ea; color: #0d5323; }
        .ap-note.err { background: #fdecea; color: #8c1d18; }
        .ap-note.info { background: #e8f0fe; color: #1a3d7c; }
        .ap-danger { border: 1px dashed #f4b4ae; }
        .ap-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .ap-table th { color: var(--sub); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; padding: 8px 10px; border-bottom: 1px solid var(--line); }
        .ap-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .ap-table tr:last-child td { border-bottom: 0; }
        .ap-filters { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
        .ap-filters a { text-decoration: none; }
        .ap-filters .on { outline: 2px solid var(--blue); }
        .ap-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .ap-empty i { font-size: 34px; display: block; margin-bottom: 8px; color: #c3cfe2; }
        @media (max-width: 900px) {
            .ap-head { grid-template-columns: 72px minmax(0, 1fr); }
            .ap-photo { width: 72px; height: 90px; }
            .ap-links { grid-column: 1 / -1; flex-direction: row; flex-wrap: wrap; }
            .ap-find { margin-left: 0; width: 100%; min-width: 0; }
            .ap-grid { grid-template-columns: minmax(0, 1fr); }
            .ap-dl { grid-template-columns: minmax(0, 1fr); gap: 2px; }
            .ap-dl dd { margin-bottom: 8px; }
            .ap-track { grid-template-columns: repeat(3, minmax(0, 1fr)); row-gap: 14px; }
            .ap-stage:nth-child(4)::before { display: none; }
            .ap-table .hide-sm { display: none; }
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

        <section class="section ap">
            <div class="ap-card ap-top">
                <?php if ($a): ?>
                    <a class="ap-btn soft" href="applicant_profile.php"><i class="bi bi-list-ul"></i> All applications</a>
                <?php else: ?>
                    <div><strong>Applications</strong> <span class="ap-sub">· open one below, or search by application number</span></div>
                <?php endif; ?>
                <form class="ap-find" method="get" action="applicant_profile.php">
                    <input class="form-control" name="application_number" placeholder="Application number" value="<?php echo $h($application_number); ?>" required>
                    <button class="ap-btn blue" type="submit"><i class="bi bi-search"></i> Search</button>
                </form>
            </div>

            <?php if ($flash): ?>
                <div class="ap-note <?php echo $flash[0] === 'ok' ? 'ok' : 'err'; ?>"><i class="bi <?php echo $flash[0] === 'ok' ? 'bi-check-circle-fill' : 'bi-exclamation-octagon-fill'; ?>"></i><div><?php echo $h($flash[1]); ?></div></div>
            <?php endif; ?>

            <?php if ($application_number !== '' && !$a): ?>
                <div class="ap-card ap-empty"><i class="bi bi-person-x"></i>No application found with number <strong><?php echo $h($application_number); ?></strong>.</div>

            <?php elseif (!$a): ?>
                <!-- ======================= Application list ======================= -->
                <div class="ap-card">
                    <form class="d-flex gap-2 mb-3 flex-wrap" method="get" action="applicant_profile.php">
                        <input class="form-control" style="max-width:320px" name="q" value="<?php echo $h($filterQ); ?>" placeholder="Name, email, phone or number">
                        <?php if ($filterStatus !== ''): ?><input type="hidden" name="status" value="<?php echo $h($filterStatus); ?>"><?php endif; ?>
                        <button class="ap-btn soft" type="submit"><i class="bi bi-funnel"></i> Filter</button>
                        <?php if ($filterQ !== '' || $filterStatus !== ''): ?><a class="ap-btn soft" href="applicant_profile.php">Clear</a><?php endif; ?>
                    </form>
                    <div class="ap-filters">
                        <a href="?status=_action<?php echo $filterQ !== '' ? '&q=' . urlencode($filterQ) : ''; ?>" class="ap-chip blue <?php echo $filterStatus === '_action' ? 'on' : ''; ?>"><i class="bi bi-lightning-charge"></i> Needs action · <?php echo array_sum(array_intersect_key($statusCounts, array_flip($needsAction))); ?></a>
                        <?php foreach ($statusCounts as $s => $n): ?>
                            <a href="?status=<?php echo urlencode($s); ?><?php echo $filterQ !== '' ? '&q=' . urlencode($filterQ) : ''; ?>" class="ap-chip <?php echo $tone($s); ?> <?php echo $filterStatus === $s ? 'on' : ''; ?>"><?php echo $h($s); ?> · <?php echo $n; ?></a>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$list): ?>
                        <div class="ap-empty"><i class="bi bi-inbox"></i>No applications match.</div>
                    <?php else: ?>
                        <table class="ap-table">
                            <thead><tr><th>Applicant</th><th>Status</th><th class="hide-sm">Applied for</th><th class="hide-sm">Applied</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($list as $r): ?>
                                    <tr>
                                        <td><strong><?php echo $h($r['applicant_name']); ?></strong><div class="ap-sub"><?php echo $h($r['application_number']); ?></div></td>
                                        <td><span class="ap-chip <?php echo $tone($r['application_status']); ?>"><?php echo $h($r['application_status'] ?: '–'); ?></span></td>
                                        <td class="hide-sm ap-sub"><?php echo $h(trim($r['association'] . ($r['post_select'] ? ' · ' . $r['post_select'] : ''), ' ·')); ?></td>
                                        <td class="hide-sm ap-sub"><?php echo $h($fmt($r['timestamp'], 'd M Y')); ?></td>
                                        <td class="text-end"><a class="ap-btn soft" href="?application_number=<?php echo urlencode($r['application_number']); ?>">Open <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if (count($list) === 60): ?><p class="ap-sub mt-2 mb-0">Showing the 60 newest. Use the filter to narrow down.</p><?php endif; ?>
                    <?php endif; ?>
                </div>

            <?php else: ?>
                <!-- ======================= One applicant ======================= -->
                <div class="ap-card">
                    <div class="ap-head">
                        <div class="ap-photo"><?php if ($photoUrl): ?><a href="<?php echo $h($a['applicant_photo']); ?>" target="_blank" rel="noopener" title="Open full photo"><img src="<?php echo $h($photoUrl); ?>" alt="Photo of <?php echo $h($a['applicant_name']); ?>" loading="lazy" onerror="this.closest('.ap-photo').innerHTML='<i class=&quot;bi bi-person&quot;></i>'"></a><?php else: ?><i class="bi bi-person"></i><?php endif; ?></div>
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <p class="ap-name"><?php echo $h($a['applicant_name']); ?></p>
                                <span class="ap-chip <?php echo $tone($a['application_status']); ?>"><?php echo $h($a['application_status'] ?: 'No status'); ?></span>
                                <?php if (($a['is_active'] ?? 't') === 'f'): ?><span class="ap-chip rejected"><i class="bi bi-slash-circle"></i> Inactive</span><?php endif; ?>
                            </div>
                            <div class="ap-sub"><?php echo $h($a['application_number']); ?> · applied <?php echo $h($fmt($a['timestamp'], 'd M Y')); ?></div>
                            <div class="ap-facts">
                                <span><i class="bi bi-briefcase"></i><?php echo $h(trim($val('association') . ($val('post_select') !== '' ? ' · ' . $val('post_select') : ''), ' ·') ?: '–'); ?></span>
                                <span><i class="bi bi-geo-alt"></i><?php echo $h($a['branch_name'] ?: $dash($a['branch'])); ?></span>
                                <span><i class="bi bi-telephone"></i><?php echo $h($dash($a['telephone'])); ?></span>
                                <span><i class="bi bi-envelope"></i><?php echo $h($dash($a['email'])); ?></span>
                            </div>
                        </div>
                        <div class="ap-links">
                            <?php if ($val('resume_upload') !== ''): ?><a class="ap-btn soft" href="<?php echo $h($a['resume_upload']); ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-person"></i> CV</a><?php endif; ?>
                            <a class="ap-btn soft" href="tap_doc_approval.php?application_number=<?php echo urlencode($application_number); ?>"><i class="bi bi-file-earmark-check"></i> Documents</a>
                            <?php if (!empty($a['tech_interview_schedule']) || $tech): ?><a class="ap-btn soft" href="technical_interview.php?applicationNumber_verify=<?php echo urlencode($application_number); ?>"><i class="bi bi-clipboard-check"></i> Technical interview</a><?php endif; ?>
                            <?php if (!empty($a['hr_interview_schedule']) || $hr): ?><a class="ap-btn soft" href="hr_interview.php?applicationNumber_verify=<?php echo urlencode($application_number); ?>"><i class="bi bi-people"></i> HR interview</a><?php endif; ?>
                        </div>
                    </div>
                    <div class="ap-track" aria-label="Application progress">
                        <?php foreach ($stages as [$label, $state, $detail]): ?>
                            <div class="ap-stage <?php echo $state; ?>">
                                <span class="ap-dot"><?php echo $state === 'done' ? '<i class="bi bi-check"></i>' : ($state === 'fail' ? '<i class="bi bi-x"></i>' : ''); ?></span>
                                <div class="t"><?php echo $h($label); ?></div>
                                <div class="d"><?php echo $h($detail); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($reapply): ?>
                    <div class="ap-card" style="background:#fff8e6"><div class="d-flex gap-2"><i class="bi bi-exclamation-triangle" style="color:#8a5a00"></i><div>
                        <strong>Applied again within the <?php echo IO_COOLING_MONTHS; ?>-month period.</strong>
                        Earlier application <a href="?application_number=<?php echo urlencode($reapply['application_number']); ?>"><?php echo $h($reapply['application_number']); ?></a>
                        (<?php echo $h($reapply['applicant_name']); ?>) was <strong><?php echo $h($reapply['application_status']); ?></strong> after an interview on <?php echo $h($fmt($reapply['last_interview'], 'd M Y')); ?>;
                        they could apply again from <?php echo $h($fmt($reapply['until'], 'd M Y')); ?>. Same <?php echo $h(['email' => 'email', 'phone' => 'phone number', 'aadhaar' => 'Aadhaar number'][$reapply['matched_on']] ?? $reapply['matched_on']); ?>.
                        <div class="ap-sub mt-1">You can cancel this application below, or carry on. Admin can waive the wait on the earlier application.</div>
                    </div></div></div>
                <?php endif; ?>

                <?php
                // ---------- What can be done now
                $anyStep = $can['photo'] || $can['identity'] || $can['tech_schedule'] || $can['tech_skip'] || $can['hr_schedule'] || $can['hr_skip'] || $can['no_show'] || $can['offer'] || $can['waive']
                    || ($hasInterviewerCols && $a['application_status'] === 'On Hold');
                $form = fn($action, $extra = '') => '<input type="hidden" name="action" value="' . $action . '">' . $extra;
                $self = 'applicant_profile.php?application_number=' . urlencode($application_number);
                $picker = function ($col) use ($a, $interviewerPeople, $interviewerRoles, $h) {
                    $now = (string)($a[$col] ?? '');
                    ob_start(); ?>
                    <select class="form-select" name="<?php echo $col; ?>" aria-label="Interview taken by" style="max-width:320px">
                        <option value="">Not assigned (goes to Admin)</option>
                        <optgroup label="A role (everyone with this role)">
                            <?php foreach ($interviewerRoles as $r): ?><option value="role:<?php echo $h($r); ?>" <?php echo $now === 'role:' . $r ? 'selected' : ''; ?>><?php echo $h($r); ?></option><?php endforeach; ?>
                        </optgroup>
                        <optgroup label="A person">
                            <?php foreach ($interviewerPeople as $id => $p): ?><option value="<?php echo $h($id); ?>" <?php echo $now === (string)$id ? 'selected' : ''; ?>><?php echo $h($p['fullname'] . ' (' . $id . ')' . ($p['position'] ? ' · ' . $p['position'] : '')); ?></option><?php endforeach; ?>
                        </optgroup>
                    </select>
                <?php return ob_get_clean();
                };
                ?>
                <div class="ap-card ap-next">
                    <h5><i class="bi bi-signpost-2"></i> Next step</h5>
                    <?php if (!$anyStep): ?>
                        <div class="ap-done mt-2">
                            <?php
                            $st = (string)$a['application_status'];
                            if (($a['is_active'] ?? 't') === 'f' || $st === 'Cancelled') echo 'This application is cancelled. Nothing more to do.';
                            elseif ($st === 'Offer Extended') echo 'Offer extended. The associate record has been created; continue onboarding from the associate\'s profile.';
                            elseif ($st === 'Offer Not Extended') echo 'The offer was not extended. Nothing more to do.';
                            elseif ($st === 'No-Show') echo 'The applicant didn\'t attend the interview and is marked as a no-show.';
                            elseif ($st === 'Not Recommended') echo 'The HR interview did not recommend this applicant.';
                            elseif ($st === 'Interview Not Completed') echo 'The interview could not be completed for a reason on the candidate\'s side, and the application is closed.';
                            elseif ($st === 'Technical Interview Scheduled' || $st === 'HR Interview Scheduled') echo 'Waiting for the interview to take place.';
                            elseif ($a['photo_verification'] === 'Approved' && empty($a['supporting_document'])) echo 'Waiting for the applicant to upload their identity document.';
                            elseif (in_array($a['photo_verification'], ['Rejected'], true) || $a['identity_verification'] === 'Rejected') echo 'Waiting for the applicant to upload a new photo or document.';
                            else echo 'Nothing to do right now. The applicant is at "' . $h($st) . '".';
                            ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['photo']): ?>
                        <div class="ap-step">
                            <h6>Check the photo</h6>
                            <p class="ap-sub mb-2">Is it a clear, recent photo of the applicant's face? <?php if ($val('applicant_photo') !== ''): ?><a href="<?php echo $h($a['applicant_photo']); ?>" target="_blank" rel="noopener">Open the photo</a><?php endif; ?></p>
                            <form method="post" action="<?php echo $h($self); ?>" class="ap-row" data-confirm-reject="Reject the photo? The applicant will be emailed to upload a new one.">
                                <?php echo $form('photo'); ?>
                                <button class="ap-btn ok big" name="value" value="Approved"><i class="bi bi-check-lg"></i> Approve photo</button>
                                <button class="ap-btn no big" name="value" value="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['identity']): ?>
                        <div class="ap-step">
                            <h6>Check the identity document</h6>
                            <p class="ap-sub mb-2"><?php echo $h($val('identifier') ?: 'ID'); ?> number <strong><?php echo $h($dash($a['identifier_number'])); ?></strong> should match the document. <a href="<?php echo $h($a['supporting_document']); ?>" target="_blank" rel="noopener">Open the document</a></p>
                            <form method="post" action="<?php echo $h($self); ?>" class="ap-row" data-confirm-reject="Reject the identity document? The applicant will be emailed.">
                                <?php echo $form('identity'); ?>
                                <button class="ap-btn ok big" name="value" value="Approved"><i class="bi bi-check-lg"></i> Approve identity</button>
                                <button class="ap-btn no big" name="value" value="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['tech_schedule']): $re = $a['application_status'] === 'Technical Interview Scheduled'; $reopen = in_array($a['application_status'], ['No-Show', 'Interview Not Completed'], true); ?>
                        <div class="ap-step">
                            <h6><?php echo $re ? 'Technical interview is scheduled' : ($a['application_status'] === 'Technical Interview Incomplete' ? 'Set a new date for the technical interview' : ($reopen ? 'Give another chance: set a new technical interview time' : 'Schedule the technical interview')); ?></h6>
                            <?php if ($a['application_status'] === 'Technical Interview Incomplete'): ?><p class="ap-sub mb-2">The last interview could not be completed and is waiting for a new date.</p><?php endif; ?>
                            <?php if ($reopen): ?><p class="ap-sub mb-2">The applicant is currently <strong><?php echo $h($a['application_status']); ?></strong>. Setting a time reopens the interview and emails them.</p><?php endif; ?>
                            <?php if ($interviewPrefs): ?>
                                <div class="ap-sub">Times the applicant prefers (tap to use):</div>
                                <ul class="ap-prefs">
                                    <?php foreach ($interviewPrefs as $p): ?>
                                        <li><button type="button" class="use-pref" data-time="<?php echo $h(date('Y-m-d\TH:i', strtotime($p['slot_start']))); ?>"><?php echo $h(isl_label($p['slot_start'], $p['slot_end'])); ?><?php if (!empty($p['holiday'])): ?> <span class="ap-chip rejected">holiday</span><?php endif; ?></button></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (!empty($a['interview_mode'])): ?>
                                <div class="ap-sub mt-2">Applicant asked for an <strong><?php echo $h(strtolower($a['interview_mode'])); ?></strong> interview<?php if ($a['interview_mode'] === 'Online'): ?> (outstation student<?php echo $val('college_id_document') !== '' ? ', <a href="' . $h($a['college_id_document']) . '" target="_blank" rel="noopener">college ID</a>' : ', <span class="text-danger">college ID not uploaded</span>'; ?>)<?php endif; ?>.</div>
                            <?php endif; ?>
                            <form method="post" action="<?php echo $h($self); ?>" class="mt-3">
                                <?php echo $form('tech_schedule'); ?>
                                <div class="ap-row">
                                    <input type="datetime-local" class="form-control" name="tech_interview_schedule" id="techWhen" required value="<?php echo $h($localTime($a['tech_interview_schedule'])); ?>">
                                    <label class="form-check d-inline-flex align-items-center gap-2 m-0"><input class="form-check-input m-0" type="checkbox" name="online_interview_initiated" value="1" <?php echo ($a['online_interview_initiated'] ?? '') === 't' ? 'checked' : ''; ?>> Online interview</label>
                                </div>
                                <?php if ($hasInterviewerCols): ?>
                                    <div class="ap-row mt-2"><span class="ap-sub" style="min-width:90px">Taken by</span><?php echo $picker('tech_interviewer'); ?></div>
                                <?php endif; ?>
                                <div class="ap-row mt-3">
                                    <button class="ap-btn blue big" type="submit"><i class="bi bi-calendar-check"></i> <?php echo $re ? 'Save changes' : 'Schedule and email applicant'; ?></button>
                                    <?php if ($re): ?><span class="ap-sub">The applicant is emailed again only if the time changes.</span><?php endif; ?>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['hr_schedule']): $re = $a['application_status'] === 'HR Interview Scheduled'; $reopen = in_array($a['application_status'], ['No-Show', 'Interview Not Completed'], true); ?>
                        <div class="ap-step">
                            <h6><?php echo $re ? 'HR interview is scheduled' : ($a['application_status'] === 'HR Interview Incomplete' ? 'Set a new date for the HR interview' : ($reopen ? 'Give another chance: set a new HR interview time' : 'Schedule the HR interview')); ?></h6>
                            <?php if ($reopen): ?><p class="ap-sub mb-2">The applicant is currently <strong><?php echo $h($a['application_status']); ?></strong>. Setting a time reopens the interview and emails them.</p><?php endif; ?>
                            <form method="post" action="<?php echo $h($self); ?>">
                                <?php echo $form('hr_schedule'); ?>
                                <div class="ap-row"><input type="datetime-local" class="form-control" name="hr_interview_schedule" required value="<?php echo $h($localTime($a['hr_interview_schedule'])); ?>"></div>
                                <?php if ($hasInterviewerCols): ?>
                                    <div class="ap-row mt-2"><span class="ap-sub" style="min-width:90px">Taken by</span><?php echo $picker('hr_interviewer'); ?></div>
                                <?php endif; ?>
                                <div class="ap-row mt-3">
                                    <button class="ap-btn blue big" type="submit"><i class="bi bi-calendar-check"></i> <?php echo $re ? 'Save changes' : 'Schedule and email applicant'; ?></button>
                                    <?php if ($re): ?><span class="ap-sub">The applicant is emailed again only if the time changes.</span><?php endif; ?>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($hasInterviewerCols && $a['application_status'] === 'On Hold'): ?>
                        <div class="ap-step">
                            <h6>HR interview is on hold</h6>
                            <form method="post" action="<?php echo $h($self); ?>" class="ap-row">
                                <?php echo $form('assign', '<input type="hidden" name="column" value="hr_interviewer">'); ?>
                                <span class="ap-sub">Taken by</span><?php echo $picker('hr_interviewer'); ?>
                                <button class="ap-btn soft" type="submit">Save</button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($coolUntil): ?>
                        <div class="ap-step">
                            <h6>Re-application wait</h6>
                            <p class="ap-sub mb-2">Under the <?php echo IO_COOLING_MONTHS; ?>-month policy this person can apply again from <strong><?php echo $h($fmt($coolUntil, 'd M Y')); ?></strong>.</p>
                            <?php if ($can['waive']): ?>
                                <form method="post" action="<?php echo $h($self); ?>" class="ap-row" data-confirm="Waive the wait? This person will be able to apply again straight away.">
                                    <?php echo $form('waive_cooling'); ?>
                                    <input class="form-control" name="waive_reason" maxlength="1000" required placeholder="Why is the wait being waived?" style="max-width:420px">
                                    <button class="ap-btn soft" type="submit"><i class="bi bi-unlock"></i> Waive the wait</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['offer']): ?>
                        <div class="ap-step">
                            <h6>Extend the offer?</h6>
                            <p class="ap-sub mb-2">Yes creates the associate record (status "In Progress") from this application. This can't be undone here.</p>
                            <form method="post" action="<?php echo $h($self); ?>" class="ap-row" data-confirm-offer="1">
                                <?php echo $form('offer'); ?>
                                <button class="ap-btn ok big" name="value" value="Yes"><i class="bi bi-envelope-paper-heart"></i> Yes, extend offer</button>
                                <button class="ap-btn no big" name="value" value="No"><i class="bi bi-x-lg"></i> No</button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if ($can['tech_skip'] || $can['hr_skip'] || $can['no_show']): ?>
                        <div class="ap-step">
                            <div class="ap-row">
                                <?php if ($can['tech_skip']): ?>
                                    <form method="post" action="<?php echo $h($self); ?>" data-confirm="Skip the technical interview? The applicant moves straight to the HR interview."><?php echo $form('tech_skip'); ?><button class="ap-btn soft" type="submit"><i class="bi bi-skip-forward"></i> Skip technical interview</button></form>
                                <?php endif; ?>
                                <?php if ($can['hr_skip']): ?>
                                    <form method="post" action="<?php echo $h($self); ?>" data-confirm="Skip the HR interview? The applicant becomes Recommended."><?php echo $form('hr_skip'); ?><button class="ap-btn soft" type="submit"><i class="bi bi-skip-forward"></i> Skip HR interview</button></form>
                                <?php endif; ?>
                                <?php if ($can['no_show']): ?>
                                    <form method="post" action="<?php echo $h($self); ?>" data-confirm="Mark as a no-show? The applicant will be emailed and the interview closes."><?php echo $form('no_show'); ?><button class="ap-btn soft" type="submit" style="color:#b3261e"><i class="bi bi-person-slash"></i> Mark as no-show</button></form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($ioEvents): ?>
                    <div class="ap-card">
                        <h6 class="sec"><i class="bi bi-clock-history"></i> Interview history</h6>
                        <ul class="ap-hist">
                            <?php foreach ($ioEvents as $e): ?>
                                <li><div><?php echo $h(io_event_text($e)); ?></div>
                                    <div class="ap-sub"><?php echo $h($fmt($e['created_on'])); ?><?php if ($e['created_by']): ?> · by <?php echo $h(($e['by_name'] ?: $e['created_by']) . ' (' . $e['created_by'] . ')'); ?><?php endif; ?></div>
                                    <?php if ($e['note']): ?><div class="ap-sub" style="color:#4b5563;white-space:pre-wrap"><?php echo $h($e['note']); ?></div><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <!-- ---------- Details -->
                <div class="ap-grid">
                    <div class="ap-card">
                        <h6 class="sec"><i class="bi bi-person"></i> Personal</h6>
                        <dl class="ap-dl">
                            <dt>Date of birth</dt><dd><?php echo $h($a['date_of_birth'] ? $fmt($a['date_of_birth'], 'd M Y') . ' (' . (new DateTime($a['date_of_birth']))->diff(new DateTime())->y . ' yrs)' : '–'); ?></dd>
                            <dt>Gender</dt><dd><?php echo $h($dash($a['gender'])); ?></dd>
                            <dt>Current address</dt><dd><?php echo $h($dash($a['postal_address'])); ?></dd>
                            <dt>Permanent address</dt><dd><?php echo $h($dash($a['permanent_address'])); ?></dd>
                            <dt>Caste</dt><dd><?php echo $h($dash($a['caste'])); ?></dd>
                            <dt>National ID</dt><dd><?php echo $h(trim($val('identifier') . ' ' . $val('identifier_number')) ?: '–'); ?></dd>
                            <dt>Heard about us</dt><dd><?php echo $h($dash($a['heard_about'])); ?></dd>
                        </dl>
                    </div>
                    <div class="ap-card">
                        <h6 class="sec"><i class="bi bi-mortarboard"></i> Education and work</h6>
                        <dl class="ap-dl">
                            <dt>Qualification</dt><dd><?php echo $h($dash($a['education_qualification'])); ?></dd>
                            <dt>College / university</dt><dd><?php echo $h($dash($a['college_name'])); ?></dd>
                            <dt>Enrolment number</dt><dd><?php echo $h($dash($a['enrollment_number'])); ?></dd>
                            <dt>Specialisation</dt><dd><?php echo $h($dash($a['specialization'])); ?></dd>
                            <dt>Work experience</dt><dd><?php echo $h($dash($a['work_experience'])); ?></dd>
                        </dl>
                    </div>
                    <div class="ap-card">
                        <h6 class="sec"><i class="bi bi-briefcase"></i> Application</h6>
                        <dl class="ap-dl">
                            <dt>Association</dt><dd><?php echo $h($dash($a['association'])); ?></dd>
                            <dt>Post</dt><dd><?php echo $h($dash($a['post_select'])); ?></dd>
                            <dt>Job code</dt><dd><?php echo $h($dash($a['job_select'])); ?></dd>
                            <dt>Subjects</dt><dd><?php echo $h(implode(', ', array_filter([$val('subject1'), $val('subject2'), $val('subject3')])) ?: '–'); ?></dd>
                            <dt>Medium</dt><dd><?php echo $h($dash($a['medium'])); ?></dd>
                            <dt>Preferred branch</dt><dd><?php echo $h($a['branch_name'] ?: $dash($a['branch'])); ?></dd>
                            <dt>Availability</dt><dd><?php echo $h($dash($a['availability'])); ?></dd>
                            <dt>Interested in</dt><dd><?php echo $h($dash($a['interests'])); ?></dd>
                            <?php if ($val('purpose') !== ''): ?><dt>Why volunteer</dt><dd><?php echo $h($a['purpose']); ?></dd><?php endif; ?>
                            <?php if ($val('membership_purpose') !== ''): ?><dt>Why membership</dt><dd><?php echo $h($a['membership_purpose']); ?></dd><?php endif; ?>
                            <?php if ($val('duration') !== ''): ?><dt>Duration</dt><dd><?php echo $h($a['duration']); ?></dd><?php endif; ?>
                        </dl>
                    </div>
                    <div class="ap-card">
                        <h6 class="sec"><i class="bi bi-paperclip"></i> Uploaded files</h6>
                        <div class="ap-files">
                            <?php foreach ([['applicant_photo', 'Photo', 'bi-image'], ['resume_upload', 'CV / resume', 'bi-file-earmark-person'], ['supporting_document', 'Identity document', 'bi-person-vcard'],
                                ['caste_document', 'Caste certificate', 'bi-file-earmark-text'], ['college_id_document', 'College ID', 'bi-building'], ['payment_photo', 'Payment screenshot', 'bi-receipt']] as [$col, $label, $icon]):
                                $link = $val($col);
                                if ($link === '' && in_array($col, ['college_id_document', 'payment_photo', 'caste_document'], true)) continue; ?>
                                <?php if ($link !== '' && preg_match('~^https?://~i', $link)): ?>
                                    <a class="ap-file" href="<?php echo $h($link); ?>" target="_blank" rel="noopener"><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($label); ?> <i class="bi bi-box-arrow-up-right ap-sub"></i></a>
                                <?php elseif ($link !== ''): ?>
                                    <span class="ap-file"><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($label); ?>: <?php echo $h($link); ?></span>
                                <?php else: ?>
                                    <span class="ap-file none"><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($label); ?> · not uploaded</span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <h6 class="sec mt-4"><i class="bi bi-chat-left-text"></i> Remarks</h6>
                        <form method="post" action="<?php echo $h($self); ?>">
                            <?php echo $form('remarks'); ?>
                            <textarea class="form-control" name="remarks" rows="3" placeholder="Notes about this applicant (only staff see this)"><?php echo $h($a['remarks']); ?></textarea>
                            <div class="mt-2 text-end"><button class="ap-btn soft" type="submit"><i class="bi bi-save"></i> Save remarks</button></div>
                        </form>
                    </div>
                </div>

                <?php if ($can['cancel']): ?>
                    <div class="ap-card ap-danger d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div><strong>Cancel this application</strong><div class="ap-sub">Use this if the applicant withdraws or the application shouldn't continue.</div></div>
                        <form method="post" action="<?php echo $h($self); ?>" data-confirm="Cancel this application? It will be marked inactive."><?php echo $form('cancel'); ?><button class="ap-btn no" type="submit"><i class="bi bi-slash-circle"></i> Cancel application</button></form>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            // Ask before steps that can't easily be undone
            document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', e => {
                if (!confirm(f.dataset.confirm)) e.preventDefault();
            }));
            document.querySelectorAll('form[data-confirm-reject]').forEach(f => f.addEventListener('submit', e => {
                if (e.submitter && e.submitter.value === 'Rejected' && !confirm(f.dataset.confirmReject)) e.preventDefault();
            }));
            document.querySelectorAll('form[data-confirm-offer]').forEach(f => f.addEventListener('submit', e => {
                const yes = e.submitter && e.submitter.value === 'Yes';
                if (!confirm(yes ? 'Extend the offer? This creates the associate record now.' : 'Record that the offer is not extended?')) e.preventDefault();
            }));
            // A form can only be sent once; the clicked button shows it's working
            document.querySelectorAll('.ap form').forEach(f => f.addEventListener('submit', e => {
                if (e.defaultPrevented) return;
                const b = e.submitter;
                if (b && b.name) {
                    // keep the clicked button's value: disabling it would drop it from the form
                    const h = document.createElement('input');
                    h.type = 'hidden'; h.name = b.name; h.value = b.value;
                    f.appendChild(h);
                }
                f.querySelectorAll('button').forEach(x => x.disabled = true);
                if (b) b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving';
            }));
            // "Use this time" from the applicant's preferred slots
            document.querySelectorAll('.use-pref').forEach(b => b.addEventListener('click', () => {
                const f = document.getElementById('techWhen');
                if (!f) return;
                f.value = b.dataset.time;
                f.classList.add('border-success');
                f.focus();
            }));
        })();
    </script>
</body>

</html>
