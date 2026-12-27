<?php
/**
 * The applicant's journey, worked out from their signup row, in words a candidate understands.
 * Shared by tap/home.php, tap/dashboard.php and tap/application_form.php so all three always agree.
 *
 *   $a  = tj_load($con, $application_number);      // signup row + branch_name (null if not found)
 *   $x  = tj_extras($con, $a);                      // documents, video interview, assessment, interview preferences
 *   $st = tj_steps($a, $x);                         // ordered steps: key, title, state, when, text, action
 *   $hd = tj_headline($a, $st);                     // one line for the top of the page + the next thing to do
 *   $ck = tj_checklist($a, $x);                     // what the candidate still has to give us
 *   $iv = tj_interview($a);                         // the next interview, if one is scheduled
 *
 * Step states: done, now (we are waiting on RSSI), action (the candidate must do something), missed/closed (stopped),
 * skipped (not needed for this application), later (not reached yet).
 * The rules follow the admin page (rssi-member/applicant_profile.php) and the old workflow table.
 */

const TJ_PHONE = '+91 7980168159';
const TJ_EMAIL = 'info@rssi.in';
const TJ_ADDRESS_LUCKNOW = 'D/1/122, Vinamra Khand, Gomti Nagar, Lucknow, Uttar Pradesh 226010';
const TJ_MAP_LUCKNOW = 'https://maps.app.goo.gl/?q=RSSI+NGO+Gomti+Nagar+Lucknow';

function tj_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function tj_load($con, string $app): ?array
{
    $r = pg_query_params($con, "SELECT s.*, ol.name AS branch_name FROM signup s
                                LEFT JOIN office_locations ol ON ol.id::text = s.branch::text
                                WHERE s.application_number = $1", [$app]);
    $row = $r ? pg_fetch_assoc($r) : null;
    return $row ?: null;
}

function tj_table_exists($con, string $t): bool
{
    $r = pg_query_params($con, "SELECT to_regclass($1) IS NOT NULL", [$t]);
    return $r && pg_fetch_result($r, 0, 0) === 't';
}

function tj_date($ts, string $fmt = 'd M Y'): string
{
    $t = $ts ? strtotime((string)$ts) : false;
    return $t ? date($fmt, $t) : '';
}

/** Education documents this candidate is asked for (same rule as document_verification.php). */
function tj_required_docs(?string $edu): array
{
    $map = [
        "11" => ["highschool"],
        "12" => ["highschool", "intermediate"],
        "Bachelor" => ["highschool", "intermediate", "graduation"],
        "Master" => ["highschool", "intermediate", "graduation", "post_graduation"],
        "Doctorate" => ["highschool", "intermediate", "graduation", "post_graduation"],
    ];
    $need = [];
    foreach ($map as $k => $f) if ($edu && strpos($edu, $k) !== false) $need = array_merge($need, $f);
    return array_values(array_unique($need));
}

const TJ_DOC_NAMES = [
    'highschool' => 'High School (10th) marksheet',
    'intermediate' => 'Intermediate (12th) marksheet',
    'graduation' => 'Graduation certificate',
    'post_graduation' => 'Post-graduation certificate',
    'pan_card' => 'PAN card',
    'additional_certificate' => 'Additional certificate',
    'previous_employment_information' => 'Previous employment information',
];

/** Things outside the signup row: uploaded documents, the video interview, the online test, interview preferences. */
function tj_extras($con, array $a): array
{
    $app = (string)$a['application_number'];
    $x = ['docs' => [], 'docs_needed' => tj_required_docs($a['education_qualification'] ?? null), 'video' => null,
          'exam' => null, 'prefs' => [], 'prefs_ready' => false, 'moved' => [], 'stopped' => [], 'cool_until' => null];

    // latest upload of each document
    $r = pg_query_params($con, "SELECT DISTINCT ON (file_name) file_name, verification_status, remarks, uploaded_on
                                FROM archive WHERE uploaded_for = $1 ORDER BY file_name, uploaded_on DESC", [$app]);
    while ($r && ($d = pg_fetch_assoc($r))) $x['docs'][$d['file_name']] = $d;

    if (($a['online_interview_initiated'] ?? '') === 't' && tj_table_exists($con, 'vrc')) {
        $r = pg_query_params($con, "SELECT status, timestamp, drive_file_link FROM vrc WHERE application_number = $1
                                    ORDER BY timestamp DESC LIMIT 1", [$app]);
        $v = $r ? pg_fetch_assoc($r) : null;
        if ($v && !empty($v['drive_file_link']) && $v['drive_file_link'] !== 'NULL') $x['video'] = $v;
    }

    if (!empty($a['exam_id']) && tj_table_exists($con, 'test_exams')) {
        $r = pg_query_params($con, "SELECT name, total_questions, total_duration FROM test_exams WHERE id::text = $1", [(string)$a['exam_id']]);
        $x['exam'] = $r ? (pg_fetch_assoc($r) ?: null) : null;
    }

    $util = __DIR__ . '/interview_slots_util.php';
    if (is_file($util)) {
        require_once $util;
        if (function_exists('isl_ready') && isl_ready($con)) {
            $x['prefs_ready'] = true;
            $x['prefs'] = isl_get_prefs($con, $app);
        }
    }

    // Interviews that were moved or stopped (util/interview_outcome.php), and the wait before applying again
    $io = __DIR__ . '/interview_outcome.php';
    if (is_file($io)) {
        require_once $io;
        $x['cool_until'] = io_cooling_until($a);
        foreach (io_events($con, $app) as $e) {
            if (!in_array($e['round'], ['tech', 'hr'], true)) continue;
            $now = $a[$e['round'] === 'tech' ? 'tech_interview_schedule' : 'hr_interview_schedule'] ?? null;
            // "moved from": the latest change that led to the time now set
            if (in_array($e['action'], ['rescheduled', 'incomplete', 'reopened'], true) && $e['new_time'] && $now && strtotime($e['new_time']) === strtotime($now) && $e['old_time']) {
                $x['moved'][$e['round']] = $e['old_time'];
            }
            if (in_array($e['action'], ['incomplete', 'closed'], true)) $x['stopped'][$e['round']] = $e['old_time'];
        }
    }
    return $x;
}

/** Statuses at or after a stage, so a step knows it is behind us. */
function tj_after(string $st, string $stage): bool
{
    $order = [
        'tech' => ['Technical Interview Completed', 'HR Interview Scheduled', 'HR Interview Incomplete', 'Recommended', 'Not Recommended', 'On Hold', 'Offer Extended', 'Offer Not Extended', 'Joined'],
        'hr' => ['Recommended', 'Not Recommended', 'On Hold', 'Offer Extended', 'Offer Not Extended', 'Joined'],
        'result' => ['Offer Extended', 'Offer Not Extended', 'Joined'],
    ];
    return in_array($st, $order[$stage] ?? [], true);
}

function tj_is_faculty(array $a): bool
{
    $assoc = (string)($a['association'] ?? '');
    return !($assoc === 'Volunteer' || $assoc === 'Intern' || ($assoc === 'Employee' && ($a['post_select'] ?? '') !== 'Faculty'));
}

function tj_steps(array $a, array $x): array
{
    $st = (string)($a['application_status'] ?? '');
    $photo = (string)($a['photo_verification'] ?? '');
    $idv = (string)($a['identity_verification'] ?? '');
    $tech = $a['tech_interview_schedule'] ?? null;
    $hr = $a['hr_interview_schedule'] ?? null;
    $noShow = ($a['no_show'] ?? '') === 't' || $st === 'No-Show';
    $online = ($a['online_interview_initiated'] ?? '') === 't';
    $until = $x['cool_until'] ?? null;
    $againText = $until && $until > date('Y-m-d') ? ' Under our re-application policy you can apply again from ' . tj_date($until) . '.'
        : ' You are welcome to apply again.';
    $againAction = (!$until || $until <= date('Y-m-d')) ? ['Apply again', 'https://www.rssi.in/signup'] : null;
    $movedText = fn($round) => !empty($x['moved'][$round]) ? ' (moved from ' . tj_date($x['moved'][$round], 'd M, g:i A') . ')' : '';
    $steps = [];
    $add = function ($key, $title, $state, $text, $when = '', $action = null) use (&$steps) {
        $steps[] = compact('key', 'title', 'state', 'text', 'when', 'action');
    };

    // 1. Application
    $add('apply', 'Application submitted', 'done',
        'We have your application' . ($st === 'Application Re-Submitted' ? ' and the changes you made.' : '.'),
        tj_date($a['timestamp'] ?? null, 'd M Y, g:i A'));

    // A later stage means the earlier checks were passed, even if an old record lacks the flag
    $pastId = $idv === 'Approved' || !empty($tech) || !empty($hr) || tj_after($st, 'tech') || in_array($st, ['Identity Verification Completed', 'Technical Interview Scheduled', 'No-Show'], true);

    // 2. Photo
    if ($photo === 'Approved' || $pastId) {
        $add('photo', 'Photo check', 'done', 'Your photo has been accepted.');
    } elseif ($photo === 'Rejected') {
        $add('photo', 'Photo check', 'action', 'Your photo was not accepted. Please upload a clear, recent passport-size photo (JPG or PNG, up to 300 KB) with your face fully visible.',
            '', ['Upload a new photo', 'application_form.php#sec-photo']);
    } elseif (empty($a['applicant_photo'])) {
        $add('photo', 'Photo check', 'action', 'Please upload a recent passport-size photo.', '', ['Upload photo', 'application_form.php#sec-photo']);
    } else {
        $add('photo', 'Photo check', 'now', 'Our team is checking your photo. You will get an email when it is done.');
    }

    // 3. Identity
    if ($idv === 'Approved' || $pastId) {
        $add('identity', 'Identity check', 'done', 'Your identity document has been verified.');
    } elseif ($photo !== 'Approved' && empty($a['supporting_document'])) {
        $add('identity', 'Identity check', 'later', 'After your photo is accepted, you will upload a government ID (for example Aadhaar) for verification.',
            '', ['Submit ID now', 'identity_verification.php']);
    } elseif ($idv === 'Rejected' && $st !== 'Identity verification document submitted') {
        $add('identity', 'Identity check', 'action', 'Your ID could not be verified. Please upload a clear copy of a valid government ID again.',
            '', ['Upload ID again', 'identity_verification.php']);
    } elseif (!empty($a['supporting_document'])) {
        $add('identity', 'Identity check', 'now', 'We have your ID' . (!empty($a['identifier']) ? ' (' . $a['identifier'] . ')' : '') . ' and are verifying it.');
    } else {
        $add('identity', 'Identity check', 'action', 'Please upload a government ID (for example Aadhaar) so we can verify your identity.',
            '', ['Submit ID', 'identity_verification.php']);
    }

    // 4. Interview (first round: personal interview, or test + demo class for faculty)
    $round = tj_is_faculty($a) ? 'Test and demo class' : 'Interview';
    if (($a['skip_tech_interview'] ?? '') === 't') {
        $add('tech', $round, 'skipped', 'Not needed for your application.');
    } elseif (tj_after($st, 'tech') || (($noShow || $st === 'Interview Not Completed') && $hr)) {
        $add('tech', $round, 'done', 'Completed.', tj_date($tech));
    } elseif ($st === 'Technical Interview Incomplete') {
        $add('tech', $round, 'now', 'Your ' . strtolower($round) . ' on ' . tj_date($x['stopped']['tech'] ?? $tech, 'd M Y') . ' could not be completed. We will email you a new date to continue. You do not need to apply again.');
    } elseif ($st === 'Interview Not Completed' && !$hr) {
        $add('tech', $round, 'closed', 'Your ' . strtolower($round) . ' on ' . tj_date($tech, 'd M Y') . ' could not be completed, so your application is closed for now.' . $againText,
            tj_date($tech), $againAction);
    } elseif ($noShow && $tech && !$hr) {
        $add('tech', $round, 'missed', 'You were marked as not attending the interview on ' . tj_date($tech, 'd M Y, g:i A') . '. If this is a mistake, please contact us.' . $againText, tj_date($tech), $againAction);
    } elseif ($tech && $online) {
        if ($x['video'] && ($x['video']['status'] ?? '') !== 'rejected') {
            $add('tech', 'Online interview', 'now', 'We have your recorded video interview and are reviewing it.', tj_date($x['video']['timestamp'] ?? null));
        } else {
            $add('tech', 'Online interview', 'action', 'Please upload your documents and record your video interview by ' . tj_date($tech, 'd M Y') . $movedText('tech') . '.'
                . (($x['video']['status'] ?? '') === 'rejected' ? ' Your last video could not be accepted, so please record it again.' : ''),
                tj_date($tech), ['Record video interview', 'ivr.php']);
        }
    } elseif ($tech) {
        $add('tech', $round, 'action', 'Scheduled for ' . tj_date($tech, 'l, d M Y \a\t g:i A') . $movedText('tech') . '. Please arrive on time with your original documents.', tj_date($tech),
            ['See interview details', 'dashboard.php#interview']);
    } elseif ($idv === 'Approved') {
        $pref = $x['prefs_ready'] && !$x['prefs'];
        $add('tech', $round, 'now', 'We will schedule your ' . strtolower($round) . ' and email you the date and time.'
            . ($pref ? ' Tell us which times suit you to help us plan.' : ''), '', $pref ? ['Choose interview times', 'application_form.php#interview-prefs'] : null);
    } else {
        $add('tech', $round, 'later', 'Once your identity is verified, we will schedule your ' . strtolower($round) . '.'
            . ($x['prefs_ready'] && !$x['prefs'] ? ' You can already tell us which times suit you.' : ''),
            '', $x['prefs_ready'] && !$x['prefs'] ? ['Choose interview times', 'application_form.php#interview-prefs'] : null);
    }

    // 5. HR interview
    if (($a['skip_hr_interview'] ?? '') === 't') {
        $add('hr', 'HR interview', 'skipped', 'Not needed for your application.');
    } elseif (tj_after($st, 'hr')) {
        $add('hr', 'HR interview', 'done', 'Completed.', tj_date($hr));
    } elseif ($st === 'HR Interview Incomplete') {
        $add('hr', 'HR interview', 'now', 'Your HR interview on ' . tj_date($x['stopped']['hr'] ?? $hr, 'd M Y') . ' could not be completed. We will email you a new date to continue. You do not need to apply again.');
    } elseif ($st === 'Interview Not Completed' && $hr) {
        $add('hr', 'HR interview', 'closed', 'Your HR interview on ' . tj_date($hr, 'd M Y') . ' could not be completed, so your application is closed for now.' . $againText, tj_date($hr), $againAction);
    } elseif ($noShow && $hr) {
        $add('hr', 'HR interview', 'missed', 'You were marked as not attending the HR interview on ' . tj_date($hr, 'd M Y, g:i A') . '. If this is a mistake, please contact us.' . $againText, tj_date($hr), $againAction);
    } elseif ($hr && $st === 'HR Interview Scheduled') {
        $add('hr', 'HR interview', 'action', 'Scheduled for ' . tj_date($hr, 'l, d M Y \a\t g:i A') . $movedText('hr') . '. The joining link and details are in your email.', tj_date($hr),
            ['See interview details', 'dashboard.php#interview']);
    } elseif ($st === 'Technical Interview Completed') {
        $add('hr', 'HR interview', 'now', 'Well done on the first round. We will email you the HR interview time.');
    } else {
        $add('hr', 'HR interview', 'later', 'A short conversation about the role, your availability and how you will work with us.');
    }

    // 6. Result
    if ($st === 'Recommended' || tj_after($st, 'result')) {
        $add('result', 'Result', 'done', 'You have been recommended for selection.');
    } elseif ($st === 'Not Recommended') {
        $add('result', 'Result', 'closed', 'Thank you for your time. You have not been selected this time.' . $againText, '', $againAction);
    } elseif ($st === 'On Hold') {
        $add('result', 'Result', 'now', 'Your application is on hold for now. We will contact you if a suitable place opens.');
    } else {
        $add('result', 'Result', 'later', 'The panel decides after the interviews.');
    }

    // 7. Offer and joining
    if ($st === 'Joined') {
        $add('offer', 'Offer and joining', 'done', 'Welcome to RSSI! You have joined.');
    } elseif ($st === 'Offer Extended') {
        $add('offer', 'Offer and joining', 'done', 'Congratulations! An offer has been made to you. Please check your email for the offer letter and joining steps.');
    } elseif ($st === 'Offer Not Extended') {
        $add('offer', 'Offer and joining', 'closed', 'We are unable to make an offer at this time. Thank you for your interest in RSSI.');
    } elseif ($st === 'Recommended') {
        $add('offer', 'Offer and joining', 'now', 'We are preparing your offer. It will be sent to your email.');
    } else {
        $add('offer', 'Offer and joining', 'later', 'If selected, you receive an offer letter and then a joining letter by email.');
    }
    return $steps;
}

/** The big line at the top: where things stand and the one thing to do next. */
function tj_headline(array $a, array $steps): array
{
    $st = (string)($a['application_status'] ?? '');
    foreach ($steps as $s) if (in_array($s['state'], ['missed', 'closed'], true)) return ['tone' => 'bad', 'title' => $s['title'] . ': ' . ($s['state'] === 'missed' ? 'missed' : 'closed'), 'text' => $s['text'], 'action' => $s['action'], 'step' => $s['key']];
    if (in_array($st, ['Offer Extended', 'Joined'], true)) return ['tone' => 'ok', 'title' => $st === 'Joined' ? 'Welcome to RSSI!' : 'Congratulations, you have an offer!', 'text' => end($steps)['text'], 'action' => null, 'step' => 'offer'];
    foreach ($steps as $s) if ($s['state'] === 'action') return ['tone' => 'warn', 'title' => 'Action needed: ' . $s['title'], 'text' => $s['text'], 'action' => $s['action'], 'step' => $s['key']];
    foreach ($steps as $s) if ($s['state'] === 'now') return ['tone' => 'info', 'title' => 'In progress: ' . $s['title'], 'text' => $s['text'], 'action' => $s['action'], 'step' => $s['key']];
    return ['tone' => 'info', 'title' => 'Application received', 'text' => 'We will be in touch by email.', 'action' => null, 'step' => 'apply'];
}

/** How far along: done or skipped steps out of all. */
function tj_progress(array $steps): int
{
    $n = 0;
    foreach ($steps as $s) if (in_array($s['state'], ['done', 'skipped'], true)) $n++;
    return (int)round($n * 100 / max(1, count($steps)));
}

/** What the candidate still has to give us. Each: label, done (bool), note, link. */
function tj_checklist(array $a, array $x): array
{
    $c = [];
    $locked = !empty($a['tech_interview_schedule']) || !empty($a['hr_interview_schedule']);
    $form = fn($anchor) => $locked ? null : 'application_form.php#' . $anchor;   // the form is locked once an interview is scheduled
    $c[] = ['label' => 'Phone number', 'done' => preg_match('/^\d{10}$/', (string)($a['telephone'] ?? '')) === 1,
            'note' => 'So we can reach you about your interview.', 'link' => $form('sec-contact')];
    $c[] = ['label' => 'Passport-size photo', 'done' => !empty($a['applicant_photo']) && ($a['photo_verification'] ?? '') !== 'Rejected',
            'note' => ($a['photo_verification'] ?? '') === 'Rejected' ? 'Your photo was not accepted. Please upload a new one.' : 'JPG or PNG, up to 300 KB.', 'link' => $form('sec-photo')];
    $c[] = ['label' => 'Resume', 'done' => !empty($a['resume_upload']), 'note' => 'Helps the panel prepare for your interview.', 'link' => $form('sec-docs')];
    $c[] = ['label' => 'Government ID', 'done' => !empty($a['supporting_document']) && (($a['identity_verification'] ?? '') !== 'Rejected' || ($a['application_status'] ?? '') === 'Identity verification document submitted'),
            'note' => ($a['identity_verification'] ?? '') === 'Rejected' ? 'Your ID was not verified. Please upload it again.' : 'For example Aadhaar.', 'link' => 'identity_verification.php'];
    $need = $x['docs_needed'];
    if ($need) {
        $have = 0;
        foreach ($need as $d) if (!empty($x['docs'][$d]) && ($x['docs'][$d]['verification_status'] ?? '') !== 'Rejected') $have++;
        $open = ($a['identity_verification'] ?? '') === 'Approved';
        $c[] = ['label' => 'Education documents', 'done' => $have === count($need),
                'note' => $open ? "$have of " . count($need) . ' uploaded.' : 'You can upload these after your identity is verified.',
                'link' => $open ? 'document_verification.php' : null];
    }
    if ($x['prefs_ready'] && !$locked) {
        $c[] = ['label' => 'Interview times that suit you', 'done' => !empty($x['prefs']), 'note' => 'Pick up to 3 times. You can change them until your interview is scheduled.',
                'link' => 'application_form.php#interview-prefs'];
    }
    return $c;
}

/** The next scheduled interview, or null. */
function tj_interview(array $a): ?array
{
    $st = (string)($a['application_status'] ?? '');
    $isLucknow = stripos((string)($a['branch_name'] ?? ''), 'lucknow') !== false || (string)($a['branch'] ?? '') === '1';
    if ($st === 'HR Interview Scheduled' && !empty($a['hr_interview_schedule'])) {
        return ['kind' => 'HR interview', 'when' => $a['hr_interview_schedule'], 'online' => true,
                'where' => 'Online. The joining link is in your email.', 'bring' => [], 'what' => 'A conversation about the role, your availability and how you will work with the team.'];
    }
    if ($st === 'Technical Interview Scheduled' && !empty($a['tech_interview_schedule'])) {
        $online = ($a['online_interview_initiated'] ?? '') === 't';
        if ($online) {
            return ['kind' => 'Online interview', 'when' => $a['tech_interview_schedule'], 'online' => true, 'deadline' => true,
                    'where' => 'From home, on this portal.', 'bring' => [],
                    'what' => 'Step 1: upload scanned copies of your documents on the Document Verification page. Step 2: record and send your answers on the Online Interview page.'];
        }
        $faculty = tj_is_faculty($a);
        return ['kind' => $faculty ? 'Test and demo class' : 'Interview', 'when' => $a['tech_interview_schedule'], 'online' => false,
                'where' => $isLucknow ? TJ_ADDRESS_LUCKNOW : (($a['branch_name'] ?? '') !== '' ? 'RSSI ' . $a['branch_name'] . ' centre. The full address is in your interview email.' : 'The address is in your interview email.'),
                'map' => $isLucknow ? TJ_MAP_LUCKNOW : null,
                'bring' => ['Aadhaar card (original)', 'PAN card (original)', 'College/University ID card, if you have one',
                            '10th and 12th marksheets (originals)', 'Graduation / post-graduation certificates, if any',
                            'Certificates from courses or past jobs, if any'],
                'what' => $faculty
                    ? 'First, document checks and a 30-minute online test (language, subject knowledge, teaching methods and aptitude). Then a 45-minute demo class on a topic given to you in advance. The panel looks at lesson planning, class management and how you work with students.'
                    : 'First, your original documents are checked. Then a personal interview where the panel looks at your communication, subject knowledge, how well the role suits you and your fit with RSSI\'s values.'];
    }
    return null;
}

/** A Google Calendar link for an interview. */
function tj_calendar_link(array $iv, string $app): string
{
    $t = strtotime((string)$iv['when']);
    if (!$t) return '';
    $fmt = fn($x) => gmdate('Ymd\THis\Z', $x);
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action' => 'TEMPLATE',
        'text' => 'RSSI ' . $iv['kind'] . ' (' . $app . ')',
        'dates' => $fmt($t) . '/' . $fmt($t + 3600),
        'details' => "Application $app. Questions: " . TJ_PHONE . ' / ' . TJ_EMAIL,
        'location' => $iv['online'] ? 'Online' : $iv['where'],
    ]);
}

/** Shared look for the three applicant pages. */
function tj_css(): string
{
    return <<<CSS
<style>
  .tj-hero { display:flex; gap:18px; align-items:center; flex-wrap:wrap; }
  .tj-av { width:64px; height:64px; border-radius:50%; background:var(--rm-brand-soft); color:var(--rm-brand); display:flex; align-items:center; justify-content:center; font-weight:700; font-size:22px; overflow:hidden; flex:none; }
  .tj-av { position:relative; } .tj-av img { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
  .tj-hero h2 { font-size:1.35rem; margin:0 0 2px; font-weight:700; }
  .tj-meta { color:var(--rm-sub); font-size:.88rem; display:flex; gap:6px 14px; flex-wrap:wrap; }
  .tj-status { border-radius:var(--rm-radius); padding:16px 18px; display:flex; gap:14px; align-items:flex-start; }
  .tj-status i.ic { font-size:22px; line-height:1; margin-top:2px; }
  .tj-status h3 { font-size:1.05rem; margin:0 0 4px; font-weight:700; }
  .tj-status p { margin:0; }
  .tj-status.info { background:var(--rm-brand-soft); } .tj-status.info i.ic { color:var(--rm-brand); }
  .tj-status.warn { background:var(--rm-warn-soft); } .tj-status.warn i.ic { color:var(--rm-warn); }
  .tj-status.ok { background:var(--rm-ok-soft); } .tj-status.ok i.ic { color:var(--rm-ok); }
  .tj-status.bad { background:var(--rm-bad-soft); } .tj-status.bad i.ic { color:var(--rm-bad); }
  .tj-bar { height:6px; background:var(--rm-line); border-radius:6px; overflow:hidden; }
  .tj-bar i { display:block; height:100%; background:var(--rm-brand); border-radius:6px; }
  .tj-steps { list-style:none; margin:0; padding:0; }
  .tj-steps li { position:relative; padding:0 0 18px 40px; }
  .tj-steps li:last-child { padding-bottom:0; }
  .tj-steps li::before { content:''; position:absolute; left:13px; top:28px; bottom:0; width:2px; background:var(--rm-line); }
  .tj-steps li:last-child::before { display:none; }
  .tj-dot { position:absolute; left:0; top:0; width:28px; height:28px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:14px; background:#fff; border:2px solid var(--rm-line); color:var(--rm-sub); }
  .tj-steps .done .tj-dot { background:var(--rm-ok); border-color:var(--rm-ok); color:#fff; }
  .tj-steps .done::before { background:var(--rm-ok); }
  .tj-steps .now .tj-dot { border-color:var(--rm-brand); color:var(--rm-brand); }
  .tj-steps .action .tj-dot { background:var(--rm-warn-soft); border-color:#e0a800; color:var(--rm-warn); }
  .tj-steps .missed .tj-dot, .tj-steps .closed .tj-dot { background:var(--rm-bad-soft); border-color:var(--rm-bad); color:var(--rm-bad); }
  .tj-steps .skipped .tj-dot { border-style:dashed; }
  .tj-steps .later { opacity:.75; }
  .tj-steps .t { font-weight:650; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
  .tj-steps .w { color:var(--rm-sub); font-size:.82rem; font-weight:400; }
  .tj-steps p { margin:2px 0 0; color:var(--rm-sub); font-size:.9rem; }
  .tj-steps .now p, .tj-steps .action p { color:var(--rm-ink); }
  .tj-steps .btn { margin-top:8px; }
  .tj-pill { display:inline-block; font-size:.72rem; font-weight:600; padding:2px 9px; border-radius:20px; background:var(--rm-soft); color:var(--rm-sub); border:1px solid var(--rm-line); }
  .tj-pill.ok { background:var(--rm-ok-soft); color:var(--rm-ok); border-color:transparent; }
  .tj-pill.warn { background:var(--rm-warn-soft); color:var(--rm-warn); border-color:transparent; }
  .tj-pill.info { background:var(--rm-brand-soft); color:var(--rm-brand); border-color:transparent; }
  .tj-pill.bad { background:var(--rm-bad-soft); color:var(--rm-bad); border-color:transparent; }
  .tj-check { list-style:none; margin:0; padding:0; }
  .tj-check li { display:flex; gap:10px; padding:9px 0; border-bottom:1px solid var(--rm-line); align-items:flex-start; }
  .tj-check li:last-child { border-bottom:0; }
  .tj-check i.bi { font-size:18px; line-height:1.2; }
  .tj-check .ok { color:var(--rm-ok); } .tj-check .no { color:#c2c9d4; }
  .tj-check small { display:block; color:var(--rm-sub); }
  .tj-check a.go { margin-left:auto; white-space:nowrap; font-size:.85rem; font-weight:600; }
  .tj-iv { border:1px solid var(--rm-line); border-radius:var(--rm-radius); overflow:hidden; }
  .tj-iv .top { background:var(--rm-brand-soft); padding:14px 18px; display:flex; gap:14px; align-items:center; flex-wrap:wrap; }
  .tj-cal { width:58px; text-align:center; background:#fff; border-radius:10px; overflow:hidden; flex:none; box-shadow:0 1px 2px rgba(0,0,0,.06); }
  .tj-cal b { display:block; background:var(--rm-brand); color:#fff; font-size:.72rem; padding:2px 0; text-transform:uppercase; }
  .tj-cal span { display:block; font-size:1.4rem; font-weight:700; padding:2px 0; }
  .tj-iv .body { padding:14px 18px; }
  .tj-iv dt { font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; color:var(--rm-sub); font-weight:600; margin-top:10px; }
  .tj-iv dd { margin:2px 0 0; }
  .tj-iv ul { margin:4px 0 0; padding-left:18px; }
  .tj-count { font-size:.85rem; font-weight:600; color:var(--rm-brand); }
  .tj-help a { display:flex; gap:10px; align-items:center; padding:8px 0; color:var(--rm-ink); text-decoration:none; }
  .tj-help a:hover { color:var(--rm-brand); }
  .tj-help i { width:32px; height:32px; border-radius:50%; background:var(--rm-soft); display:inline-flex; align-items:center; justify-content:center; color:var(--rm-brand); flex:none; }
  .tj-faq .accordion-button { font-weight:600; font-size:.93rem; padding:12px 16px; }
  .tj-faq .accordion-button:not(.collapsed) { background:var(--rm-brand-soft); color:var(--rm-ink); box-shadow:none; }
  .tj-faq .accordion-body { font-size:.9rem; color:var(--rm-sub); }
  .tj-faq .accordion-item { border-color:var(--rm-line); }
</style>
CSS;
}

/** Step state -> icon, pill label, pill tone. */
function tj_state_look(string $s): array
{
    return [
        'done' => ['bi-check-lg', 'Done', 'ok'],
        'now' => ['bi-hourglass-split', 'With RSSI', 'info'],
        'action' => ['bi-exclamation', 'Your turn', 'warn'],
        'missed' => ['bi-x-lg', 'Missed', 'bad'],
        'closed' => ['bi-x-lg', 'Closed', 'bad'],
        'skipped' => ['bi-dash', 'Not needed', ''],
        'later' => ['', 'Coming up', ''],
    ][$s] ?? ['', '', ''];
}

/** Render the step list. */
function tj_steps_html(array $steps, bool $compact = false): string
{
    $h = '<ol class="tj-steps">';
    foreach ($steps as $i => $s) {
        [$icon, $pill, $tone] = tj_state_look($s['state']);
        $h .= '<li class="' . $s['state'] . '"><span class="tj-dot">' . ($icon ? '<i class="bi ' . $icon . '"></i>' : ($i + 1)) . '</span>'
            . '<div class="t">' . tj_e($s['title']) . ' <span class="tj-pill ' . $tone . '">' . $pill . '</span>'
            . ($s['when'] ? '<span class="w">' . tj_e($s['when']) . '</span>' : '') . '</div>';
        if (!$compact || in_array($s['state'], ['now', 'action', 'missed', 'closed'], true)) $h .= '<p>' . tj_e($s['text']) . '</p>';
        if ($s['action'] && in_array($s['state'], ['action', 'now', 'later', 'missed', 'closed'], true) && !$compact)
            $h .= '<a class="btn btn-sm ' . ($s['state'] === 'action' ? 'btn-primary' : 'btn-outline-primary') . '" href="' . tj_e($s['action'][1]) . '">' . tj_e($s['action'][0]) . '</a>';
        $h .= '</li>';
    }
    return $h . '</ol>';
}

function tj_headline_html(array $hd): string
{
    $icon = ['info' => 'bi-info-circle-fill', 'warn' => 'bi-exclamation-circle-fill', 'ok' => 'bi-stars', 'bad' => 'bi-x-circle-fill'][$hd['tone']];
    return '<div class="tj-status ' . $hd['tone'] . '"><i class="bi ' . $icon . ' ic"></i><div class="flex-grow-1"><h3>' . tj_e($hd['title']) . '</h3><p>' . tj_e($hd['text']) . '</p>'
        . ($hd['action'] ? '<a class="btn btn-primary btn-sm mt-2" href="' . tj_e($hd['action'][1]) . '">' . tj_e($hd['action'][0]) . ' <i class="bi bi-arrow-right"></i></a>' : '')
        . '</div></div>';
}

function tj_checklist_html(array $c): string
{
    $h = '<ul class="tj-check">';
    foreach ($c as $i) {
        $h .= '<li><i class="bi ' . ($i['done'] ? 'bi-check-circle-fill ok' : 'bi-circle no') . '"></i><div>' . tj_e($i['label']) . '<small>' . tj_e($i['note']) . '</small></div>'
            . ($i['link'] ? '<a class="go" href="' . tj_e($i['link']) . '">' . ($i['done'] ? 'View' : 'Add') . '</a>' : '') . '</li>';
    }
    return $h . '</ul>';
}

function tj_interview_html(?array $iv, string $app): string
{
    if (!$iv) return '';
    $t = strtotime((string)$iv['when']);
    $days = (int)floor((strtotime(date('Y-m-d', $t)) - strtotime(date('Y-m-d'))) / 86400);
    $count = $days > 1 ? "In $days days" : ($days === 1 ? 'Tomorrow' : ($days === 0 ? 'Today' : 'Date passed'));
    $h = '<div class="tj-iv" id="interview"><div class="top"><div class="tj-cal"><b>' . date('M', $t) . '</b><span>' . date('j', $t) . '</span></div>'
        . '<div class="flex-grow-1"><div class="fw-bold">' . tj_e($iv['kind']) . '</div><div>'
        . (!empty($iv['deadline']) ? 'Complete by ' . date('l, d M Y', $t) : date('l, d M Y \a\t g:i A', $t)) . '</div>'
        . '<div class="tj-count">' . $count . '</div></div>';
    $cal = tj_calendar_link($iv, $app);
    if ($cal && $days >= 0) $h .= '<a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="' . tj_e($cal) . '"><i class="bi bi-calendar-plus"></i> Add to calendar</a>';
    $h .= '</div><div class="body"><dl class="mb-0"><dt>Where</dt><dd>' . tj_e($iv['where'])
        . (!empty($iv['map']) ? ' <a href="' . tj_e($iv['map']) . '" target="_blank" rel="noopener">Map</a>' : '') . '</dd>'
        . '<dt>What happens</dt><dd>' . tj_e($iv['what']) . '</dd>';
    if ($iv['bring']) {
        $h .= '<dt>Bring with you</dt><dd><ul>';
        foreach ($iv['bring'] as $b) $h .= '<li>' . tj_e($b) . '</li>';
        $h .= '</ul></dd>';
    }
    if (!empty($iv['deadline'])) $h .= '<dt>Links</dt><dd><a href="document_verification.php">Document Verification</a> · <a href="ivr.php">Online Interview</a></dd>';
    $h .= '<dt>Can\'t make it?</dt><dd>Call ' . TJ_PHONE . ' or email ' . TJ_EMAIL . ' as early as possible, quoting ' . tj_e($app) . '.</dd></dl></div></div>';
    return $h;
}

function tj_help_html(): string
{
    return '<div class="tj-help"><a href="tel:' . str_replace(' ', '', TJ_PHONE) . '"><i class="bi bi-telephone"></i><span>' . TJ_PHONE . '<br><small class="text-muted">Call us</small></span></a>'
        . '<a href="mailto:' . TJ_EMAIL . '"><i class="bi bi-envelope"></i><span>' . TJ_EMAIL . '<br><small class="text-muted">Email, quoting your application number</small></span></a>'
        . '<a href="https://www.rssi.in" target="_blank" rel="noopener"><i class="bi bi-globe"></i><span>www.rssi.in<br><small class="text-muted">About RSSI</small></span></a></div>';
}

/** Photo or initials for the applicant. */
function tj_avatar(array $a): string
{
    $p = preg_split('/\s+/', trim((string)($a['applicant_name'] ?? ''))) ?: [];
    $ini = tj_e(mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : '')));
    $photo = (string)($a['applicant_photo'] ?? '');
    $img = ($photo !== '' && preg_match('~/d/([a-zA-Z0-9_-]+)~', $photo, $m))
        ? '<img src="../proxy_image.php?id=' . tj_e($m[1]) . '&w=200&h=200" alt="" onerror="this.remove()">' : '';
    return '<div class="tj-av">' . $ini . $img . '</div>';
}
