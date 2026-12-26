<?php
/*
 * Year Transition: move students to their next class (and, when needed, another fee plan) for a new session,
 * the same way as the plan update in Admission Admin: one new student_category_history row per student from the
 * session start date, the previous row closed the day before. The fee portal reads that history, so fees follow.
 *
 * Tables (migrations/year_transition.sql):
 *   class_progression     which class each class moves to (to_class '' = final class / leaves)
 *   plan_transition_map   saved plan choices per centre + old class + old plan + new class (to_plan NULL = leave out)
 *   year_transition_log   every move made here; applied_at = when the student record (class, plan, centre) was updated
 *
 * Used by rssi-member/year_transition.php, the alert on Exam Management / Result Scheduler / Academic Sessions,
 * and the header bell (pending_tasks_sources.php).
 */
require_once __DIR__ . '/report_card.php';

const YT_PAGE = 'year_transition.php';

function yt_ready($con): bool
{
    static $ok = null;
    if ($ok === null) $ok = (bool) @pg_query($con, "SELECT 1 FROM class_progression, plan_transition_map, year_transition_log LIMIT 0");
    return $ok;
}

/** Session that contains $date (from Academic sessions, else April–March). */
function yt_session_of($con, ?string $date = null): string
{
    $date = $date ?: date('Y-m-d');
    $r = @pg_query_params($con, "SELECT academic_year FROM academic_sessions WHERE $1::date BETWEEN starts_on AND ends_on LIMIT 1", [$date]);
    if ($r && pg_num_rows($r)) return (string) pg_fetch_result($r, 0, 0);
    $y = (int) substr($date, 0, 4);
    $s = (int) substr($date, 5, 2) >= 4 ? $y : $y - 1;
    return $s . '-' . ($s + 1);
}

function yt_next_session(string $ay): string
{
    $s = (int) substr($ay, 0, 4) + 1;
    return $s . '-' . ($s + 1);
}

/**
 * The session being moved into and its start date. Before the new session starts that is the next one; in the
 * first weeks of a session (until 60 days in) it is the session that has just started, so late moves still work.
 */
function yt_target($con): array
{
    $cur = yt_session_of($con);
    $curStart = rc_session_start($con, $cur);
    if (date('Y-m-d') <= date('Y-m-d', strtotime($curStart . ' +60 days'))) {
        return ['from' => yt_session_of($con, date('Y-m-d', strtotime($curStart . ' -1 day'))), 'to' => $cur, 'start' => $curStart];
    }
    $next = yt_next_session($cur);
    return ['from' => $cur, 'to' => $next, 'start' => rc_session_start($con, $next)];
}

/** All classes: school_classes values plus any class used by active students. [value => label] in class-list order. */
function yt_classes($con): array
{
    $out = [];
    $r = pg_query($con, "SELECT value, class_name FROM school_classes WHERE COALESCE(value, '') <> '' ORDER BY id");
    while ($r && ($x = pg_fetch_assoc($r))) $out[$x['value']] ??= ($x['class_name'] ?: $x['value']);
    $r = pg_query($con, "SELECT DISTINCT class FROM rssimyprofile_student WHERE filterstatus = 'Active' AND COALESCE(class, '') <> '' ORDER BY 1");
    while ($r && ($x = pg_fetch_assoc($r))) {
        $v = yt_norm_class($con, $x['class']);
        $out[$v] ??= $v;
    }
    return $out;
}

/** A class written as its name ("Class 1") turned into its value ("1"), so history, fees and the class list agree. */
function yt_norm_class($con, ?string $class): string
{
    static $map = null;
    $class = trim((string) $class);
    if ($map === null) {
        $map = [];
        $r = pg_query($con, "SELECT value, class_name FROM school_classes WHERE COALESCE(value, '') <> '' ORDER BY id");
        $vals = [];
        while ($r && ($x = pg_fetch_assoc($r))) { $vals[$x['value']] = true; if ($x['class_name'] !== null) $map[$x['class_name']] ??= $x['value']; }
        foreach (array_keys($vals) as $v) $map[$v] = $v; // a value always maps to itself
    }
    return $map[$class] ?? $class;
}

function yt_progression($con): array
{
    $out = [];
    $r = @pg_query($con, "SELECT from_class, to_class FROM class_progression");
    while ($r && ($x = pg_fetch_assoc($r))) $out[$x['from_class']] = $x['to_class'];
    return $out;
}

/** Fee rows (one query) and helpers: does a class + plan + centre have a fee on a date, and its monthly fee. */
function yt_fees($con): array
{
    static $rows = null;
    if ($rows === null) {
        $r = pg_query($con, "SELECT fs.class, fs.student_type, fs.location_id, fs.amount, fs.effective_from::text ef,
                COALESCE(fs.effective_until, '9999-12-31')::text eu, fc.category_name
            FROM fee_structure fs JOIN fee_categories fc ON fc.id = fs.category_id");
        $rows = $r ? (pg_fetch_all($r) ?: []) : [];
    }
    return $rows;
}

/** Same matching as the fee ledger: class, plan, centre (NULL only matches NULL) and the date. */
function yt_fee_lines($con, string $class, string $plan, $loc, string $date): array
{
    $out = [];
    foreach (yt_fees($con) as $f) {
        if ($f['class'] !== $class || $f['student_type'] !== $plan) continue;
        if (($loc === null || $loc === '') ? $f['location_id'] !== null : (string) $f['location_id'] !== (string) $loc) continue;
        if (!($f['ef'] <= $date && $date <= $f['eu'])) continue;
        $out[] = $f;
    }
    return $out;
}

function yt_monthly($con, string $class, string $plan, $loc, string $date): ?float
{
    $lines = yt_fee_lines($con, $class, $plan, $loc, $date);
    if (!$lines) return null;
    $m = 0.0;
    foreach ($lines as $l) if ($l['category_name'] === 'Monthly Fee') $m += (float) $l['amount'];
    return $m;
}

/** Plans that have a fee for a class at a centre on a date. */
function yt_plans_with_fee($con, string $class, $loc, string $date): array
{
    $p = [];
    foreach (yt_fees($con) as $f) {
        if ($f['class'] !== $class) continue;
        if (($loc === null || $loc === '') ? $f['location_id'] !== null : (string) $f['location_id'] !== (string) $loc) continue;
        if (!($f['ef'] <= $date && $date <= $f['eu'])) continue;
        $p[$f['student_type']] = true;
    }
    $p = array_keys($p);
    sort($p);
    return $p;
}

/** Annual result (Pass / Fail / '' = no Annual marks) for a session, with the same rules as the report cards. */
function yt_annual_result($con, string $studentId, string $ay): string
{
    $full = $got = 0.0;
    $date = '';
    foreach (rc_marks($con, $studentId, $ay) as $r) {
        if ($r['exam_type'] !== 'Annual') continue;
        $wA = $r['written_attendance_status'] === 'A';
        $vA = $r['viva_attendance_status'] === 'A';
        $full += (float) $r['full_marks_written'] + (float) $r['full_marks_viva'];
        $got += ($wA ? 0 : (float) $r['written_marks']) + ($vA ? 0 : (float) $r['viva_marks']);
        foreach (['exam_date_written', 'exam_date_viva'] as $k) if (!empty($r[$k])) $date = max($date, (string) $r[$k]);
    }
    if ($full <= 0) return '';
    $ranges = rc_grade_ranges($con, $date ?: null);
    if (!$ranges) return '';
    return ($got * 100 / $full) > rc_fail_max($ranges) ? 'Pass' : 'Fail';
}

/**
 * One row per active student of a centre (optionally one current class) with what the move would be.
 * status: ready | done | needs_order | final | needs_plan | left_out
 * plan_how: same | mapped | only (the only plan with a fee, suggested) | ''
 */
function yt_preview($con, string $loc, string $start, string $fromAy, ?string $onlyClass = null, bool $withResults = true): array
{
    $before = date('Y-m-d', strtotime($start . ' -1 day'));
    $st = pg_query_params($con, "SELECT student_id, studentname, category, class, type_of_admission, preferredbranch
        FROM rssimyprofile_student WHERE filterstatus = 'Active' AND preferredbranch::text = $1::text ORDER BY studentname", [$loc]);
    $students = $st ? (pg_fetch_all($st) ?: []) : [];
    if (!$students) return [];
    $ids = '{' . implode(',', array_map(fn($s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s['student_id']) . '"', $students)) . '}';
    $hist = [];
    $h = pg_query_params($con, "SELECT id, student_id, category_type, class, location_id, effective_from::text ef, effective_until::text eu
        FROM student_category_history WHERE is_valid AND student_id = ANY($1::text[]) ORDER BY effective_from DESC, created_at DESC", [$ids]);
    while ($h && ($x = pg_fetch_assoc($h))) $hist[$x['student_id']][] = $x;
    $maps = [];
    $m = @pg_query_params($con, "SELECT from_class, from_plan, to_class, to_plan FROM plan_transition_map WHERE location_id::text = $1::text", [$loc]);
    while ($m && ($x = pg_fetch_assoc($m))) $maps[$x['from_class'] . '|' . $x['from_plan'] . '|' . $x['to_class']] = $x['to_plan'];
    $prog = yt_progression($con);

    $rows = [];
    foreach ($students as $s) {
        $sid = $s['student_id'];
        $cur = null;
        $later = null;
        foreach ($hist[$sid] ?? [] as $x) {
            if ($x['ef'] >= $start) { $later ??= $x; continue; }        // a change already set from the new session
            if ($cur === null && $x['ef'] <= $before && ($x['eu'] === null || $x['eu'] >= $before)) $cur = $x;
        }
        $fromClass = yt_norm_class($con, $cur['class'] ?? $s['class']);
        $fromPlan = (string) ($cur['category_type'] ?? $s['type_of_admission'] ?? '');
        if ($onlyClass !== null && $onlyClass !== '' && $fromClass !== $onlyClass) continue;
        $row = ['id' => $sid, 'name' => $s['studentname'], 'group' => $s['category'], 'from_class' => $fromClass, 'from_plan' => $fromPlan,
            'to_class' => '', 'to_plan' => '', 'plan_how' => '', 'status' => '', 'note' => '', 'options' => [],
            'fee_old' => $fromPlan !== '' ? yt_monthly($con, $fromClass, $fromPlan, $loc, $before) : null, 'fee_new' => null,
            'result' => $withResults ? yt_annual_result($con, $sid, $fromAy) : ''];
        if ($later) {
            $row['status'] = 'done';
            $row['to_class'] = yt_norm_class($con, $later['class']);
            $row['to_plan'] = (string) $later['category_type'];
            $row['note'] = 'Already set from ' . date('d/m/Y', strtotime($later['ef']));
            $row['fee_new'] = yt_monthly($con, $row['to_class'], $row['to_plan'], $later['location_id'], $later['ef']);
        } elseif (!array_key_exists($fromClass, $prog)) {
            $row['status'] = 'needs_order';
            $row['note'] = 'Set where this class moves to';
        } elseif ($prog[$fromClass] === '') {
            $row['status'] = 'final';
            $row['note'] = 'Final class: handle individually';
        } else {
            $to = $prog[$fromClass];
            $row['to_class'] = $to;
            $row['options'] = yt_plans_with_fee($con, $to, $loc, $start);
            $key = $fromClass . '|' . $fromPlan . '|' . $to;
            if ($fromPlan !== '' && yt_fee_lines($con, $to, $fromPlan, $loc, $start)) {
                $row['to_plan'] = $fromPlan;
                $row['plan_how'] = 'same';
            } elseif (array_key_exists($key, $maps) && $maps[$key] === null) {
                $row['status'] = 'left_out';
                $row['note'] = 'Left out (plan choice)';
            } elseif (array_key_exists($key, $maps) && in_array($maps[$key], $row['options'], true)) {
                $row['to_plan'] = $maps[$key];
                $row['plan_how'] = 'mapped';
            } elseif (count($row['options']) === 1) {
                $row['to_plan'] = $row['options'][0];
                $row['plan_how'] = 'only';
            } else {
                $row['status'] = 'needs_plan';
                $row['note'] = $row['options'] ? 'Choose the plan in ' . $to : 'No plan has a fee in this class here yet';
            }
            if ($row['status'] === '') {
                $row['status'] = 'ready';
                $row['fee_new'] = yt_monthly($con, $to, $row['to_plan'], $loc, $start);
            }
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Save the moves for these students (each re-checked here). Same steps as the plan update in Admission Admin:
 * a row with the same start date is made invalid, an open (or overlapping) row is closed the day before,
 * the new row is added; the student record is updated now if the date has come, else later by yt_apply_due().
 */
function yt_apply($con, array $ids, string $loc, string $start, string $toAy, string $fromAy, string $by): array
{
    $rows = [];
    foreach (yt_preview($con, $loc, $start, $fromAy, null, false) as $r) $rows[$r['id']] = $r;
    $before = date('Y-m-d', strtotime($start . ' -1 day'));
    $applyNow = $start <= date('Y-m-d');
    $done = [];
    $skipped = [];
    pg_query($con, 'BEGIN');
    foreach (array_unique($ids) as $sid) {
        $r = $rows[$sid] ?? null;
        if (!$r || $r['status'] !== 'ready') { $skipped[] = $sid; continue; }
        $ok = pg_query_params($con, "UPDATE student_category_history SET is_valid = false, updated_by = $2, updated_on = now()
                WHERE student_id = $1 AND is_valid AND effective_from = $3::date", [$sid, $by, $start])
            && pg_query_params($con, "UPDATE student_category_history SET effective_until = $3::date, updated_by = $2, updated_on = now()
                WHERE student_id = $1 AND is_valid AND effective_from < $4::date AND (effective_until IS NULL OR effective_until >= $4::date)", [$sid, $by, $before, $start]);
        $ins = $ok ? pg_query_params($con, "INSERT INTO student_category_history (student_id, category_type, class, location_id, effective_from, created_by, is_valid, remarks)
                VALUES ($1, $2, $3, $4, $5, $6, true, $7) RETURNING id", [$sid, $r['to_plan'], $r['to_class'], (int) $loc, $start, $by, 'Year transition ' . $toAy]) : false;
        if (!$ins || !pg_num_rows($ins)) {
            error_log('year transition failed for ' . $sid . ': ' . pg_last_error($con));
            pg_query($con, 'ROLLBACK');
            return ['ok' => false, 'done' => [], 'skipped' => $skipped, 'error' => 'Could not save the move for ' . $sid . '. Nothing was changed.'];
        }
        $hid = (int) pg_fetch_result($ins, 0, 0);
        pg_query_params($con, "INSERT INTO year_transition_log (academic_year, student_id, location_id, from_class, from_plan, to_class, to_plan, effective_from, history_id, created_by, applied_at)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, " . ($applyNow ? 'now()' : 'NULL') . ")",
            [$toAy, $sid, (int) $loc, $r['from_class'], $r['from_plan'], $r['to_class'], $r['to_plan'], $start, $hid, $by]);
        if ($applyNow) {
            pg_query_params($con, "UPDATE rssimyprofile_student SET class = $2, type_of_admission = $3, preferredbranch = $4, updated_by = $5, updated_on = now() WHERE student_id = $1",
                [$sid, $r['to_class'], $r['to_plan'], (int) $loc, $by]);
        }
        // remember a suggested plan (the only plan with a fee) so next year it is already chosen
        if ($r['plan_how'] === 'only') {
            pg_query_params($con, "INSERT INTO plan_transition_map (location_id, from_class, from_plan, to_class, to_plan, updated_by, updated_at)
                VALUES ($1, $2, $3, $4, $5, $6, now()) ON CONFLICT (location_id, from_class, from_plan, to_class) DO NOTHING",
                [(int) $loc, $r['from_class'], $r['from_plan'], $r['to_class'], $r['to_plan'], $by]);
        }
        $done[] = $r;
    }
    pg_query($con, 'COMMIT');
    return ['ok' => true, 'done' => $done, 'skipped' => $skipped, 'error' => ''];
}

/**
 * Moves whose date has come: copy the student's current plan row (class, plan, centre) to the student record.
 * Uses the row valid today, so a later individual correction in Admission Admin wins. Cheap; safe to call often.
 */
function yt_apply_due($con): int
{
    if (!yt_ready($con)) return 0;
    $r = @pg_query($con, "
        WITH due AS (SELECT DISTINCT student_id FROM year_transition_log WHERE applied_at IS NULL AND effective_from <= CURRENT_DATE),
        cur AS (SELECT DISTINCT ON (h.student_id) h.student_id, h.class, h.category_type, h.location_id
                FROM student_category_history h JOIN due USING (student_id)
                WHERE h.is_valid AND h.effective_from <= CURRENT_DATE AND (h.effective_until IS NULL OR h.effective_until >= CURRENT_DATE)
                ORDER BY h.student_id, h.effective_from DESC, h.created_at DESC)
        UPDATE rssimyprofile_student s SET class = cur.class, type_of_admission = cur.category_type, preferredbranch = cur.location_id,
               updated_by = 'System', updated_on = now()
        FROM cur WHERE s.student_id = cur.student_id");
    $n = $r ? pg_affected_rows($r) : 0;
    @pg_query($con, "UPDATE year_transition_log SET applied_at = now() WHERE applied_at IS NULL AND effective_from <= CURRENT_DATE");
    return $n;
}

/**
 * Progress for the alert and the bell: active students per centre, how many already have a class from the new
 * session, how many are still to move (final classes left out). Counts the current class from the student record.
 */
function yt_progress($con, string $start): array
{
    $prog = yt_progression($con);
    $out = [];
    $r = pg_query_params($con, "SELECT s.preferredbranch::text AS loc, ol.name, s.class,
            EXISTS (SELECT 1 FROM student_category_history h WHERE h.student_id = s.student_id AND h.is_valid AND h.effective_from >= $1::date) AS moved
        FROM rssimyprofile_student s JOIN office_locations ol ON ol.id::text = s.preferredbranch::text AND ol.is_active
        WHERE s.filterstatus = 'Active'", [$start]);
    while ($r && ($x = pg_fetch_assoc($r))) {
        $o = &$out[$x['loc']];
        $o ??= ['name' => $x['name'] ?: $x['loc'], 'total' => 0, 'moved' => 0, 'pending' => 0];
        $o['total']++;
        if ($x['moved'] === 't') $o['moved']++;
        elseif (($prog[yt_norm_class($con, $x['class'])] ?? null) !== '') $o['pending']++;
        unset($o);
    }
    return $out;
}

/** Annual result publication date for a session (earliest across centres), or null. */
function yt_publish_date($con, string $ay): ?string
{
    $r = @pg_query_params($con, "SELECT MIN(publish_date)::date::text FROM result_publication_dates WHERE exam_type = 'Annual' AND academic_year = $1", [$ay]);
    $d = $r ? pg_fetch_result($r, 0, 0) : null;
    return $d ?: null;
}

/**
 * The reminder: shown from about 100 days before the new session until 30 days into it, while students are still
 * to move. Returns null when there is nothing to say.
 */
function yt_alert($con): ?array
{
    if (!yt_ready($con)) return null;
    $t = yt_target($con);
    $today = date('Y-m-d');
    if ($today < date('Y-m-d', strtotime($t['start'] . ' -100 days')) || $today > date('Y-m-d', strtotime($t['start'] . ' +30 days'))) return null;
    $prog = yt_progress($con, $t['start']);
    $pending = array_sum(array_column($prog, 'pending'));
    if ($pending === 0) return null;
    $pub = yt_publish_date($con, $t['from']);
    $daysToPub = $pub ? (int) floor((strtotime($pub) - strtotime($today)) / 86400) : null;
    $urgent = $today >= $t['start'] || ($daysToPub !== null && $daysToPub <= 7);
    return ['target' => $t, 'pending' => $pending, 'total' => array_sum(array_column($prog, 'total')), 'centres' => $prog,
        'publish' => $pub, 'days_to_publish' => $daysToPub, 'urgent' => $urgent];
}

/** Only Admins and Offline Managers see the reminder (on pages and in the bell). */
function yt_can_see(): bool
{
    $role = (string) ($GLOBALS['role'] ?? '');
    return $role === 'Admin' || $role === 'Offline Manager';
}

function yt_alert_html($con, bool $withLink = true): string
{
    if (!yt_can_see()) return '';
    $a = yt_alert($con);
    if (!$a) return '';
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $ns = substr($a['target']['to'], 0, 4) . '–' . substr($a['target']['to'], -2);
    $when = $a['publish']
        ? ($a['days_to_publish'] < 0 ? 'The Annual result was published on ' . date('d/m/Y', strtotime($a['publish'])) . '.'
            : 'The Annual result is scheduled for ' . date('d/m/Y', strtotime($a['publish'])) . ($a['days_to_publish'] === 0 ? ' (today)' : ' (in ' . $a['days_to_publish'] . ' day' . ($a['days_to_publish'] === 1 ? '' : 's') . ')') . '.')
        : 'Do it before the Annual result is published.';
    $centres = [];
    foreach ($a['centres'] as $c) if ($c['pending']) $centres[] = $e($c['name']) . ' ' . $c['pending'];
    return '<div class="alert ' . ($a['urgent'] ? 'alert-danger' : 'alert-warning') . ' d-flex gap-2 align-items-start" role="alert">'
        . '<i class="bi bi-arrow-up-right-circle fs-5"></i><div class="flex-grow-1"><b>Action needed: year transition for ' . $ns . '.</b> '
        . $a['pending'] . ' of ' . $a['total'] . ' active students are still on last session\'s class (' . implode(' · ', $centres) . '). '
        . $e($when) . ' Moving them first lets the Holistic Progress Card print “Promoted to class” and the fees switch on '
        . date('d/m/Y', strtotime($a['target']['start'])) . '.</div>'
        . ($withLink ? '<a class="btn btn-sm ' . ($a['urgent'] ? 'btn-danger' : 'btn-warning') . ' text-nowrap" href="' . YT_PAGE . '">Open Year Transition</a>' : '')
        . '</div>';
}
