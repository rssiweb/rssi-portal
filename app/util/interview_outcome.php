<?php
/**
 * When an interview doesn't go ahead as planned: reschedule, incomplete (our side / candidate's side), no-show.
 * Also the re-application wait ("cooling period") after an unsuccessful interview.
 *
 * Used by rssi-member/technical_interview.php, hr_interview.php, applicant_profile.php, api/signup.php and util/tap_journey.php.
 * Needs migrations/interview_outcomes.sql. Without it everything still works as before, minus the history.
 *
 *   io_can_act($a, 'tech', $associatenumber, $role)   may this person act on this interview?
 *   io_is_open($a, 'tech')                            is the interview still waiting to happen?
 *   io_apply($con, $a, 'tech', $action, $_POST, $me)   reschedule / incomplete / no_show  → ['ok' => bool, 'msg' => string]
 *   io_events($con, $app)                              history, oldest first
 *   io_cooling_until($a)                               date (Y-m-d) the applicant may apply again, or null
 *   io_cooling_match($con, $email, $phone, $aadhaar, $onDate, $exclude)   an earlier unsuccessful application still in its wait
 */

const IO_COOLING_MONTHS = 6;
// Outcomes that start the wait (the offer letter: "not successful in clearing the selection process")
const IO_CLOSED = ['No-Show', 'Not Recommended', 'Interview Not Completed'];
// An application with one of these is finished; anything else still counts as an open application
const IO_FINISHED = ['No-Show', 'Not Recommended', 'Interview Not Completed', 'Offer Not Extended', 'Cancelled'];

const IO_ROUNDS = [
    'tech' => ['label' => 'Technical interview', 'word' => 'interview', 'col' => 'tech_interview_schedule', 'who' => 'tech_interviewer',
               'scheduled' => 'Technical Interview Scheduled', 'incomplete' => 'Technical Interview Incomplete', 'page' => 'technical_interview.php'],
    'hr'   => ['label' => 'HR interview', 'word' => 'HR interview', 'col' => 'hr_interview_schedule', 'who' => 'hr_interviewer',
               'scheduled' => 'HR Interview Scheduled', 'incomplete' => 'HR Interview Incomplete', 'page' => 'hr_interview.php'],
];

const IO_REASONS = [
    'reschedule' => [
        'candidate_request' => 'Candidate asked to move it',
        'panel_unavailable' => 'Panel or interviewer not available',
        'centre_closed' => 'Centre closed or not available',
        'technical' => 'Technical issue (power, internet, test portal)',
        'other' => 'Other',
    ],
    'incomplete_ours' => [
        'centre_panel' => 'Centre or panel issue',
        'technical' => 'Technical issue (power, internet, test portal)',
        'other' => 'Other',
    ],
    'incomplete_candidate' => [
        'left_midway' => 'Left midway',
        'late' => 'Arrived very late',
        'refused' => 'Refused the test or demo',
        'unprepared' => 'Not prepared',
        'conduct' => 'Conduct',
        'other' => 'Other',
    ],
    'no_show' => [
        'absent' => 'Did not come',
        'unreachable' => 'Not reachable',
        'declined' => 'Said they will not come',
        'other' => 'Other',
    ],
];

function io_ready($con): bool
{
    static $ok = null;
    if ($ok === null) {
        $r = @pg_query($con, "SELECT to_regclass('interview_events') IS NOT NULL");
        $ok = $r && pg_fetch_result($r, 0, 0) === 't';
    }
    return $ok;
}

function io_round(string $round): array
{
    return IO_ROUNDS[$round] ?? IO_ROUNDS['tech'];
}

/** The assigned person, anyone with the assigned role, or Admin. Nobody assigned: Admin only. */
function io_can_act(?array $a, string $round, $me, $role): bool
{
    if (!$a) return false;
    if ((string)$role === 'Admin') return true;
    $who = (string)($a[io_round($round)['who']] ?? '');
    return $who !== '' && ($who === (string)$me || $who === 'role:' . $role);
}

/**
 * May this person open the interview page for this applicant? Admin, the assigned person, anyone with the assigned role,
 * and anyone on the panel or who submitted the assessment (so the panel can come back to it later). Nobody assigned: Admin only.
 */
function io_can_view(?array $a, string $round, $me, $role, ?string $panelIds = null, ?string $submittedBy = null): bool
{
    if (!$a) return false;
    if (io_can_act($a, $round, $me, $role)) return true;
    $me = (string)$me;
    if ($me === '') return false;
    if ($submittedBy !== null && trim($submittedBy) === $me) return true;
    $panel = array_map('trim', explode(',', (string)$panelIds));
    return in_array($me, $panel, true);
}

/** SQL condition: interviews in the waiting list this person may see (signup alias s). */
function io_visible_sql($con, string $round, $me, $role): string
{
    if ((string)$role === 'Admin') return 'true';
    $col = io_round($round)['who'];
    return "(s.$col = " . pg_escape_literal($con, (string)$me) . " OR s.$col = " . pg_escape_literal($con, 'role:' . $role) . ")";
}

function io_is_open(?array $a, string $round): bool
{
    if (!$a || ($a['is_active'] ?? 't') === 'f') return false;
    $r = io_round($round);
    return in_array((string)$a['application_status'], [$r['scheduled'], $r['incomplete']], true);
}

function io_reason_label(?string $action, ?string $side, ?string $code): string
{
    $key = $action === 'no_show' ? 'no_show' : (($action === 'incomplete' || $action === 'closed') ? 'incomplete_' . ($side ?: 'ours') : 'reschedule');
    return IO_REASONS[$key][$code] ?? (string)$code;
}

function io_log($con, string $app, ?string $round, string $action, array $f = []): bool
{
    if (!io_ready($con)) return true;
    return (bool)@pg_query_params($con, "INSERT INTO interview_events (application_number, round, action, side, reason, note, old_time, new_time, created_by)
                           VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9)", [
        $app, $round, $action, $f['side'] ?? null, $f['reason'] ?? null, ($f['note'] ?? '') !== '' ? $f['note'] : null,
        $f['old'] ?? null, $f['new'] ?? null, $f['by'] ?? null,
    ]);
}

/** History, oldest first, with the name of who did it. */
function io_events($con, string $app): array
{
    if (!io_ready($con)) return [];
    $r = pg_query_params($con, "SELECT e.*, m.fullname AS by_name FROM interview_events e
                                LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.created_by
                                WHERE e.application_number = $1 ORDER BY e.created_on, e.id", [$app]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/** One line for the history list. */
function io_event_text(array $e): string
{
    $d = fn($t) => $t ? date('d M Y, g:i a', strtotime($t)) : '';
    $lbl = isset(IO_ROUNDS[$e['round'] ?? '']) ? IO_ROUNDS[$e['round']]['label'] : 'Interview';
    $why = $e['reason'] ? io_reason_label($e['action'], $e['side'], $e['reason']) : '';
    switch ($e['action']) {
        case 'scheduled':   $t = "$lbl scheduled for " . $d($e['new_time']); break;
        case 'rescheduled': $t = "$lbl moved" . ($e['old_time'] ? ' from ' . $d($e['old_time']) : '') . ' to ' . $d($e['new_time']); break;
        case 'incomplete':  $t = "$lbl incomplete (" . ($e['side'] === 'candidate' ? "candidate's side" : 'our side') . ')'
                                 . ($e['new_time'] ? ', continues on ' . $d($e['new_time']) : ', new date to be decided'); break;
        case 'closed':      $t = "$lbl not completed (candidate's side). Application closed"; break;
        case 'no_show':     $t = "$lbl: no-show"; break;
        case 'reopened':    $t = "$lbl reopened" . ($e['new_time'] ? ' for ' . $d($e['new_time']) : ''); break;
        case 'cooling_waived': $t = IO_COOLING_MONTHS . '-month wait before applying again was waived'; break;
        default:            $t = ucfirst(str_replace('_', ' ', (string)$e['action']));
    }
    return $t . ($why !== '' ? ' · ' . $why : '');
}

/** How many times this round has been moved (reschedules + incompletes with a new date). */
function io_move_count(array $events, string $round): int
{
    $n = 0;
    foreach ($events as $e) if ($e['round'] === $round && in_array($e['action'], ['rescheduled', 'incomplete'], true) && $e['new_time']) $n++;
    return $n;
}

function io_parse_time($v): ?string
{
    $v = trim((string)$v);
    $t = $v !== '' ? strtotime($v) : false;
    return $t ? date('Y-m-d H:i:s', $t) : null;
}

/**
 * Record what happened. $p: action-specific fields from the form:
 *   reschedule: new_time, reason, note
 *   incomplete: side (ours|candidate), reason, note, next (ours: now|later; candidate: again|close), new_time
 *   no_show:    reason, note
 */
function io_apply($con, array $a, string $round, string $action, array $p, $me): array
{
    $R = io_round($round);
    $app = (string)$a['application_number'];
    $st = (string)$a['application_status'];
    if (!io_is_open($a, $round)) return ['ok' => false, 'msg' => 'This interview is no longer open, so nothing was changed. The page has been refreshed.'];

    $note = trim(mb_substr((string)($p['note'] ?? ''), 0, 1000));
    $reason = (string)($p['reason'] ?? '');
    $side = ($p['side'] ?? '') === 'candidate' ? 'candidate' : 'ours';
    $list = $action === 'incomplete' ? IO_REASONS['incomplete_' . $side] : (IO_REASONS[$action] ?? []);
    if (!$list) return ['ok' => false, 'msg' => 'Unknown action.'];
    if (!isset($list[$reason])) return ['ok' => false, 'msg' => 'Please choose a reason.'];
    if ($reason === 'other' && $note === '') return ['ok' => false, 'msg' => 'Please write a short note when the reason is "Other".'];

    $old = $a[$R['col']] ?: null;
    $new = null;
    $next = (string)($p['next'] ?? '');
    $needTime = $action === 'reschedule' || ($action === 'incomplete' && in_array($next, ['now', 'again'], true));
    if ($action === 'incomplete' && !in_array($next, $side === 'ours' ? ['now', 'later'] : ['again', 'close'], true)) {
        return ['ok' => false, 'msg' => 'Please choose what happens next.'];
    }
    if ($needTime) {
        $new = io_parse_time($p['new_time'] ?? '');
        if (!$new) return ['ok' => false, 'msg' => 'Please pick the new date and time.'];
        if (strtotime($new) < time() - 300) return ['ok' => false, 'msg' => 'The new time is in the past. Please pick a later time.'];
        if ($action === 'reschedule' && $old && strtotime($old) === strtotime($new)) return ['ok' => false, 'msg' => 'That is the same time as now. Pick a different time.'];
    }

    // What changes
    $set = [];
    $logAction = $action === 'reschedule' ? 'rescheduled' : $action;
    $mail = null;
    $base = ['application_number' => $app, 'applicant_name' => (string)$a['applicant_name'], 'round' => $R['word']];
    $nice = fn($t) => date('l, d M Y \a\t g:i A', strtotime($t));
    if ($action === 'reschedule') {
        $set = [$R['col'] => $new, 'application_status' => $R['scheduled']];
        $mail = ['tap_interview_rescheduled', $base + ['new_time' => $nice($new), 'old_time' => $old ? date('d M Y, g:i A', strtotime($old)) : '']];
        $msg = $R['label'] . ' moved to ' . date('d M, g:i a', strtotime($new)) . '. The applicant has been emailed.';
    } elseif ($action === 'incomplete') {
        if ($next === 'close') {
            $logAction = 'closed';
            $set = ['application_status' => 'Interview Not Completed'];
            $until = io_cooling_until(['application_status' => 'Interview Not Completed', 'tech_interview_schedule' => $a['tech_interview_schedule'], 'hr_interview_schedule' => $a['hr_interview_schedule']]);
            $mail = ['tap_interview_not_completed', $base + ['interview_date' => $old ? date('d M Y', strtotime($old)) : 'your interview date',
                                                             'reapply_date' => $until ? date('d M Y', strtotime($until)) : '']];
            $msg = 'Marked as not completed and the application is closed. The applicant has been emailed.';
        } elseif ($new) {
            $set = [$R['col'] => $new, 'application_status' => $R['scheduled']];
            $mail = ['tap_interview_incomplete', $base + ['next_line' => 'We will continue on <strong>' . $nice($new) . '</strong>. Please come at the same place, and bring your original documents again.']];
            $msg = 'Marked as incomplete. It continues on ' . date('d M, g:i a', strtotime($new)) . ' and the applicant has been emailed.';
        } else {
            $set = ['application_status' => $R['incomplete']];
            $mail = ['tap_interview_incomplete', $base + ['next_line' => 'We will email you a new date and time soon.']];
            $msg = 'Marked as incomplete. It now waits for a new date, and the applicant has been emailed.';
        }
    } else { // no_show
        $set = ['no_show' => 'true', 'application_status' => 'No-Show'];
        $mail = ['tap_no_show', ['application_number' => $app, 'applicant_name' => (string)$a['applicant_name']]];
        $msg = 'Marked as a no-show. The applicant has been emailed and the interview is off everyone\'s list.';
    }

    $cols = [];
    $vals = [];
    foreach ($set as $c => $v) {
        $vals[] = $v;
        $cols[] = $c . ' = $' . count($vals);
    }
    $vals[] = $app;
    $vals[] = $st;
    pg_query($con, 'BEGIN');
    $res = pg_query_params($con, 'UPDATE signup SET ' . implode(', ', $cols) . ' WHERE application_number = $' . (count($vals) - 1)
                               . ' AND application_status = $' . count($vals), $vals);
    if (!$res || pg_affected_rows($res) !== 1) {
        pg_query($con, 'ROLLBACK');
        return ['ok' => false, 'msg' => 'Someone else changed this application just now, so nothing was saved. Please check and try again.'];
    }
    $logged = io_log($con, $app, $round, $logAction, ['side' => $action === 'incomplete' ? $side : null, 'reason' => $reason, 'note' => $note,
                                                      'old' => $old, 'new' => $new, 'by' => (string)$me]);
    if (!$logged || !pg_query($con, 'COMMIT')) {
        pg_query($con, 'ROLLBACK');
        error_log('interview_outcome: could not save ' . $action . ' for ' . $app . ': ' . pg_last_error($con));
        return ['ok' => false, 'msg' => 'Could not save. Nothing was changed. Please try again.'];
    }

    if ($mail && !empty($a['email']) && function_exists('sendEmail')) {
        try {
            sendEmail($mail[0], $mail[1], $a['email'], false);
        } catch (Throwable $e) {
            error_log('interview_outcome email failed: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'msg' => $msg];
}

// ---------------------------------------------------------------- Re-application wait

/** SQL for the last date of the wait, for a signup alias. NULL when no interview was booked. */
function io_until_sql(string $s = 's'): string
{
    return "(GREATEST(NULLIF($s.tech_interview_schedule::text, '')::timestamp, NULLIF($s.hr_interview_schedule::text, '')::timestamp)::date + INTERVAL '"
        . IO_COOLING_MONTHS . " months')::date";
}

/** Y-m-d from which this applicant may apply again, or null (not an unsuccessful outcome, waived, or no interview). */
function io_cooling_until(array $a): ?string
{
    if (!in_array((string)($a['application_status'] ?? ''), IO_CLOSED, true)) return null;
    if (($a['cooling_waived'] ?? '') === 't') return null;
    $ts = array_filter([strtotime((string)($a['tech_interview_schedule'] ?? '')), strtotime((string)($a['hr_interview_schedule'] ?? ''))]);
    if (!$ts) return null;
    return date('Y-m-d', strtotime('+' . IO_COOLING_MONTHS . ' months', strtotime(date('Y-m-d', max($ts)))));
}

function io_digits($v, int $last = 0): string
{
    $d = preg_replace('/\D/', '', (string)$v);
    return $last && strlen($d) > $last ? substr($d, -$last) : $d;
}

/**
 * An earlier unsuccessful application by the same person (email, last 10 digits of the phone, or Aadhaar)
 * whose wait had not ended on $onDate. Returns the row + until + matched_on, or null.
 */
function io_cooling_match($con, string $email, string $phone, string $aadhaar, ?string $onDate = null, string $exclude = ''): ?array
{
    $email = strtolower(trim($email));
    $phone = io_digits($phone, 10);
    $aadhaar = io_digits($aadhaar);
    if (strlen($phone) !== 10) $phone = '';
    if (strlen($aadhaar) !== 12) $aadhaar = '';
    if ($email === '' && $phone === '' && $aadhaar === '') return null;
    $hasWaive = io_ready($con);
    $until = io_until_sql('s');
    $last = "GREATEST(NULLIF(s.tech_interview_schedule::text, '')::timestamp, NULLIF(s.hr_interview_schedule::text, '')::timestamp)::date";
    $r = pg_query_params($con, "
        SELECT * FROM (
            SELECT s.application_number, s.applicant_name, s.application_status, $until AS until, $last AS last_interview,
                   CASE WHEN $1 <> '' AND LOWER(TRIM(s.email)) = $1 THEN 'email'
                        WHEN $2 <> '' AND RIGHT(REGEXP_REPLACE(COALESCE(s.telephone::text, ''), '\\D', '', 'g'), 10) = $2 THEN 'phone'
                        ELSE 'aadhaar' END AS matched_on
            FROM signup s
            WHERE s.application_status = ANY($3::text[])
              AND s.application_number <> $5
              " . ($hasWaive ? "AND NOT COALESCE(s.cooling_waived, false)" : "") . "
              AND (($1 <> '' AND LOWER(TRIM(s.email)) = $1)
                OR ($2 <> '' AND RIGHT(REGEXP_REPLACE(COALESCE(s.telephone::text, ''), '\\D', '', 'g'), 10) = $2)
                OR ($4 <> '' AND REGEXP_REPLACE(COALESCE(s.identifier_number::text, ''), '\\D', '', 'g') = $4))
        ) t
        WHERE t.until > $6::date AND t.last_interview <= $6::date
        ORDER BY t.until DESC LIMIT 1",
        [$email, $phone, '{' . implode(',', array_map(fn($x) => '"' . $x . '"', IO_CLOSED)) . '}', $aadhaar, $exclude, $onDate ?: date('Y-m-d')]);
    $row = $r ? pg_fetch_assoc($r) : null;
    return $row ?: null;
}

/** The sentence a candidate sees. */
function io_cooling_message(array $m): string
{
    return 'You had an interview with us on ' . date('d M Y', strtotime($m['last_interview']))
        . '. Under our re-application policy you can apply again from ' . date('d M Y', strtotime($m['until'])) . '.';
}
