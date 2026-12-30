<?php
/**
 * Report card helpers for the all-terms report card (rssi-member/print-result-v2.php).
 * Same rules as the single-exam report card (print-result.php):
 *   - a component is "A" (absent) when the student had a class that day and did not punch in
 *     (location holidays, student exceptions and re-exams are not counted as absent)
 *   - an absent component counts as 0
 *   - grades come from grade_rules / grade_rule_details valid on the latest exam date of the term
 *   - class rank is location-wise; it is printed only for ranks 1 to 3 with at least 75%
 * All functions start with rc_ so they never clash with a page's own helpers.
 */

const RC_TERMS = ['First Term', 'Half Yearly', 'Annual'];
const RC_SUBJECT_ORDER = ['Bengali', 'Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Sulekh+Imla', 'Art & Craft'];

function rc_e($v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function rc_date($d): string
{
    $t = $d ? strtotime($d) : false;
    return $t ? date('d/m/Y', $t) : '';
}

function rc_ordinal(int $n): string
{
    if (!in_array($n % 100, [11, 12, 13], true)) {
        switch ($n % 10) {
            case 1: return $n . 'st';
            case 2: return $n . 'nd';
            case 3: return $n . 'rd';
        }
    }
    return $n . 'th';
}

/** Start and end of a session: from Academic sessions (academic_sessions table), else 1 April – 31 March. */
function rc_session_bounds($con, string $academicYear): array
{
    $y = (int) substr($academicYear, 0, 4);
    $r = $con ? @pg_query_params($con, "SELECT starts_on::text, ends_on::text FROM academic_sessions WHERE academic_year = $1", [$academicYear]) : false;
    if ($r && pg_num_rows($r)) return pg_fetch_row($r);
    return [$y . '-04-01', ($y + 1) . '-03-31'];
}

/**
 * Term dates used for attendance: First Term from the session start to 31 July, Half Yearly 1 August – 30 November,
 * Annual 1 December to the session end. $bounds = rc_session_bounds(); without it 1 April – 31 March is used.
 * Never past today unless $capToday is false.
 */
function rc_term_dates(string $term, int $startYear, ?array $bounds = null, bool $capToday = true): array
{
    [$sStart, $sEnd] = $bounds ?: [$startYear . '-04-01', ($startYear + 1) . '-03-31'];
    [$from, $to] = match ($term) {
        'First Term' => [$sStart, "$startYear-07-31"],
        'Half Yearly' => ["$startYear-08-01", "$startYear-11-30"],
        default => ["$startYear-12-01", $sEnd],
    };
    return [$from, $capToday ? min($to, date('Y-m-d')) : $to];
}

/**
 * Days a student punched in between two dates, as a Postgres date array literal ('{2026-04-02,...}').
 * Read once per student and range (one query on the date range) instead of searching the whole attendance table
 * for every single day, which made the all-terms card very slow on a large attendance table.
 */
function rc_punch_days($con, string $studentId, string $from, string $to): string
{
    static $cache = [];
    $k = $studentId . '|' . $from . '|' . $to;
    if (isset($cache[$k])) return $cache[$k];
    $r = pg_query_params($con, "SELECT DISTINCT a.punch_in::date::text FROM attendance a
        WHERE a.punch_in >= $2::date AND a.punch_in < ($3::date + 1) AND TRIM(a.user_id::text) = TRIM($1)", [$studentId, $from, $to]);
    $days = $r ? (pg_fetch_all_columns($r) ?: []) : [];
    return $cache[$k] = '{' . implode(',', $days) . '}';
}

/**
 * Attendance status of a student on an exam date – the one rule used by the report card and by marks entry
 * (rssi-member/exam_marks_upload.php), so both always agree. Needs the student row aliased "student".
 *   $dt       SQL for the exam date        $present  SQL that is true when the student punched in that day
 *   $sid      SQL for the student id (for the re-exam check)
 * Result: 'A' absent (a class day that has passed, no punch, no re-exam) – the report card shows A and counts 0;
 *         'P' present; 'R' re-exam recorded for that date; 'H' holiday or class-day exception;
 *         'F' date still to come (or today before class starts); 'N' not counted (no date, before admission, not a class day).
 * The report card only acts on 'A'.
 */
function rc_att_case_sql(string $dt, string $present, string $sid): string
{
    return "CASE
                    WHEN $dt IS NULL OR $dt < student.doa THEN 'N'
                    WHEN $present THEN 'P'
                    WHEN EXISTS (SELECT 1 FROM holidays h JOIN office_locations ol ON ol.id = h.location
                                 WHERE h.holiday_date = $dt AND ol.id::text = student.preferredbranch::text) THEN 'H'
                    WHEN EXISTS (SELECT 1 FROM student_class_days_exceptions e JOIN student_exception_mapping m ON e.exception_id = m.exception_id
                                 WHERE m.student_id = student.student_id AND e.exception_date = $dt) THEN 'H'
                    WHEN EXISTS (SELECT 1 FROM reexamination r WHERE r.student_id = $sid AND r.date = $dt) THEN 'R'
                    WHEN EXISTS (SELECT 1 FROM student_class_days cw JOIN office_locations ol ON ol.id = cw.location
                                 WHERE cw.category = student.category AND ol.id::text = student.preferredbranch::text
                                   AND cw.effective_from <= $dt AND (cw.effective_to IS NULL OR cw.effective_to >= $dt)
                                   AND LOWER(cw.class_days) LIKE '%' || (ARRAY['sun','mon','tue','wed','thu','fri','sat'])[EXTRACT(DOW FROM $dt)::int + 1] || '%'
                                   AND ($dt < CURRENT_DATE OR ($dt = CURRENT_DATE AND CURRENT_TIME >= cw.class_start_time))) THEN 'A'
                    WHEN $dt >= CURRENT_DATE THEN 'F'
                    ELSE 'N'
                END";
}

/**
 * Written / viva attendance status of every student of one exam (see rc_att_case_sql), for marks entry.
 * Returns [student_id => ['w' => code|null, 'v' => code|null, 're' => re-exam date or null]] – null when that part has no date.
 */
function rc_exam_attendance($con, string $examId): array
{
    $present = "EXISTS (SELECT 1 FROM attendance a WHERE TRIM(a.user_id::text) = TRIM(student.student_id::text) AND a.punch_in >= d.dt AND a.punch_in < (d.dt + 1))";
    $r = @pg_query_params($con, "
        SELECT emd.student_id, att.w, att.v
        FROM exam_marks_data emd
        JOIN exams ON exams.exam_id = emd.exam_id
        JOIN rssimyprofile_student student ON student.student_id = emd.student_id
        LEFT JOIN LATERAL (
            SELECT MAX(s.status) FILTER (WHERE d.kind = 'W') AS w, MAX(s.status) FILTER (WHERE d.kind = 'V') AS v
            FROM (VALUES ('W', exams.exam_date_written::date), ('V', exams.exam_date_viva::date)) AS d(kind, dt)
            CROSS JOIN LATERAL (SELECT CASE WHEN d.dt IS NULL THEN NULL ELSE " . rc_att_case_sql('d.dt', $present, 'emd.student_id') . " END AS status) s
        ) att ON true
        WHERE emd.exam_id = $1", [$examId]);
    if (!$r) { error_log('[rc_exam_attendance] ' . pg_last_error($con)); return []; }
    $out = [];
    foreach (pg_fetch_all($r) ?: [] as $x) $out[$x['student_id']] = ['w' => $x['w'], 'v' => $x['v']];
    return $out;
}

/** Every subject row of every exam of the academic year, with absent status per component. */
function rc_marks($con, string $studentId, string $academicYear): array
{
    [$sFrom, $sTo] = rc_session_bounds($con, $academicYear);
    $punch = rc_punch_days($con, $studentId, $sFrom, $sTo);
    $r = pg_query_params($con, "
        SELECT exams.exam_type, exams.subject, exam_marks_data.class, exam_marks_data.category,
               ROUND(exam_marks_data.viva_marks) AS viva_marks, ROUND(exam_marks_data.written_marks) AS written_marks,
               COALESCE(exams.full_marks_written, 0) AS full_marks_written, COALESCE(exams.full_marks_viva, 0) AS full_marks_viva,
               exams.exam_date_written, exams.exam_date_viva,
               att.written_attendance_status, att.viva_attendance_status
        FROM exam_marks_data
        JOIN exams ON exam_marks_data.exam_id = exams.exam_id
        JOIN rssimyprofile_student student ON exam_marks_data.student_id = student.student_id
        LEFT JOIN LATERAL (
            SELECT MAX(s.status) FILTER (WHERE d.kind = 'W') AS written_attendance_status,
                   MAX(s.status) FILTER (WHERE d.kind = 'V') AS viva_attendance_status
            FROM (VALUES ('W', exams.exam_date_written::date), ('V', exams.exam_date_viva::date)) AS d(kind, dt)
            CROSS JOIN LATERAL (
                SELECT " . rc_att_case_sql('d.dt', 'd.dt = ANY($3::date[])', 'exam_marks_data.student_id') . " AS status
            ) s
        ) att ON true
        WHERE exam_marks_data.student_id = $1 AND exams.academic_year = $2", [$studentId, $academicYear, $punch]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/** Attendance % for a date range (same rules as the attendance summary). Returns [percent or null, first counted day]. */
function rc_attendance($con, string $studentId, string $from, string $to, ?string $punch = null): array
{
    if ($from > $to) return [null, null];
    $punch ??= rc_punch_days($con, $studentId, $from, $to);
    $r = pg_query_params($con, "
        WITH date_range AS (SELECT generate_series($2::date, $3::date, '1 day')::date AS dt),
        stu AS (SELECT student_id, category, doa, preferredbranch FROM rssimyprofile_student WHERE student_id = $1),
        day_status AS (
            SELECT d.dt, CASE
                WHEN d.dt = ANY($4::date[]) THEN 'P'
                WHEN EXISTS (SELECT 1 FROM holidays h JOIN office_locations ol ON ol.id = h.location WHERE h.holiday_date = d.dt AND ol.id::text = s.preferredbranch::text) THEN NULL
                WHEN EXISTS (SELECT 1 FROM student_class_days_exceptions e JOIN student_exception_mapping m ON e.exception_id = m.exception_id
                             WHERE m.student_id = s.student_id AND e.exception_date = d.dt) THEN NULL
                WHEN EXISTS (SELECT 1 FROM student_class_days cw JOIN office_locations ol ON ol.id = cw.location
                             WHERE cw.category = s.category AND ol.id::text = s.preferredbranch::text
                               AND cw.effective_from <= d.dt AND (cw.effective_to IS NULL OR cw.effective_to >= d.dt)
                               AND LOWER(cw.class_days) LIKE '%' || (ARRAY['sun','mon','tue','wed','thu','fri','sat'])[EXTRACT(DOW FROM d.dt)::int + 1] || '%'
                               AND (d.dt < CURRENT_DATE OR (d.dt = CURRENT_DATE AND CURRENT_TIME >= cw.class_start_time))) THEN 'A'
                ELSE NULL END AS st
            FROM date_range d CROSS JOIN stu s WHERE d.dt >= s.doa
        )
        SELECT COUNT(*) FILTER (WHERE st IS NOT NULL) AS total, COUNT(*) FILTER (WHERE st = 'P') AS present,
               MIN(dt) FILTER (WHERE st IS NOT NULL) AS first_day
        FROM day_status", [$studentId, $from, $to, $punch]);
    $a = $r ? pg_fetch_assoc($r) : null;
    if (!$a || (int) $a['total'] === 0) return [null, $a['first_day'] ?? null];
    return [round((int) $a['present'] * 100 / (int) $a['total'], 2), $a['first_day']];
}

/** Grade ranges valid on a date (highest first), or []. */
function rc_grade_ranges($con, ?string $date): array
{
    static $cache = [];
    if (!$date) return [];
    if (isset($cache[$date])) return $cache[$date];
    $r = pg_query_params($con, "SELECT rule_id FROM grade_rules WHERE valid_from <= $1 AND (valid_to IS NULL OR valid_to >= $1) ORDER BY valid_from DESC LIMIT 1", [$date]);
    $rule = $r && pg_num_rows($r) ? pg_fetch_result($r, 0, 0) : null;
    $ranges = [];
    if ($rule !== null) {
        $g = pg_query_params($con, "SELECT grade, description, min_percentage, max_percentage FROM grade_rule_details WHERE rule_id = $1 ORDER BY min_percentage DESC", [$rule]);
        $ranges = $g ? (pg_fetch_all($g) ?: []) : [];
    }
    return $cache[$date] = $ranges;
}

function rc_find_grade(array $ranges, float $pct): ?array
{
    foreach ($ranges as $g) if ($pct >= (float) $g['min_percentage'] && $pct <= (float) $g['max_percentage']) return $g;
    return null;
}

/** Highest "Fail" percentage in the scale; above it is a pass. */
function rc_fail_max(array $ranges): float
{
    $m = 0.0;
    foreach ($ranges as $g) if (strtolower($g['description']) === 'fail') $m = max($m, (float) $g['max_percentage']);
    return $m;
}

/** Ranks with ties (1, 2, 2, 4) from rows sorted by total_marks DESC. */
function rc_rank_of(array $rows, string $studentId): ?int
{
    $pos = 0;
    $rank = 0;
    $prev = null;
    foreach ($rows as $row) {
        $pos++;
        $m = (float) $row['total_marks'];
        if ($prev === null || $m !== $prev) $rank = $pos;
        $prev = $m;
        if ((string) $row['student_id'] === $studentId) return $rank;
    }
    return null;
}

/** Location-wise class rank for one exam type (same method as print-result.php). */
function rc_location_rank($con, string $studentId, string $examType, string $academicYear, $location): ?int
{
    $res = pg_query_params($con, "SELECT emd.exam_id FROM exam_marks_data emd JOIN exams e ON emd.exam_id = e.exam_id
        WHERE e.exam_type = $1 AND e.academic_year = $2 GROUP BY emd.exam_id HAVING COUNT(DISTINCT emd.class) > 1", [$examType, $academicYear]);
    $grouped = $res ? array_column(pg_fetch_all($res) ?: [], 'exam_id') : [];
    if ($grouped) {
        $ph = [];
        foreach ($grouped as $i => $_) $ph[] = '$' . (4 + $i);
        $res = pg_query_params($con, "SELECT emd.student_id, ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
            FROM exam_marks_data emd JOIN exams e ON emd.exam_id = e.exam_id JOIN rssimyprofile_student rs ON rs.student_id = emd.student_id
            WHERE e.exam_type = $1 AND e.academic_year = $2 AND rs.preferredbranch::text IS NOT DISTINCT FROM $3::text
              AND emd.exam_id IN (" . implode(',', $ph) . ")
            GROUP BY emd.student_id ORDER BY total_marks DESC", array_merge([$examType, $academicYear, $location], $grouped));
        if ($res && ($rank = rc_rank_of(pg_fetch_all($res) ?: [], $studentId)) !== null) return $rank;
    }
    $res = pg_query_params($con, "SELECT emd.student_id, ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
        FROM exam_marks_data emd JOIN exams e ON emd.exam_id = e.exam_id JOIN rssimyprofile_student rs ON rs.student_id = emd.student_id
        WHERE e.exam_type = $1 AND e.academic_year = $2 AND rs.preferredbranch::text IS NOT DISTINCT FROM $3::text
          AND emd.class = (SELECT emd2.class FROM exam_marks_data emd2 JOIN exams e2 ON emd2.exam_id = e2.exam_id
                           WHERE emd2.student_id = $4 AND e2.exam_type = $1 AND e2.academic_year = $2 ORDER BY emd2.id DESC LIMIT 1)
        GROUP BY emd.student_id ORDER BY total_marks DESC", [$examType, $academicYear, $location, $studentId]);
    return $res ? rc_rank_of(pg_fetch_all($res) ?: [], $studentId) : null;
}

/**
 * Everything the all-terms report card prints, worked out from the database.
 * Returns ['subjects' => [name => [term => cell]], 'terms' => [term => summary], 'overall' => [...], 'class' => ..., 'category' => ...]
 */
function rc_build($con, array $student, string $academicYear, bool $withRank): array
{
    $startYear = (int) substr($academicYear, 0, 4);
    $rows = rc_marks($con, (string) $student['student_id'], $academicYear);
    $subjects = [];
    $terms = [];
    $class = $category = '';
    foreach ($rows as $r) {
        $t = $r['exam_type'];
        if (!in_array($t, RC_TERMS, true)) continue;
        $wA = $r['written_attendance_status'] === 'A';
        $vA = $r['viva_attendance_status'] === 'A';
        $fw = (float) $r['full_marks_written'];
        $fv = (float) $r['full_marks_viva'];
        $got = ($wA ? 0 : (float) $r['written_marks']) + ($vA ? 0 : (float) $r['viva_marks']);
        $subjects[$r['subject']][$t] = [
            'w' => $fw > 0 ? ($wA ? 'A' : ($r['written_marks'] === null ? '' : $r['written_marks'] + 0)) : null, 'fw' => $fw,
            'v' => $fv > 0 ? ($vA ? 'A' : ($r['viva_marks'] === null ? '' : $r['viva_marks'] + 0)) : null, 'fv' => $fv,
            'got' => $got, 'full' => $fw + $fv,
        ];
        $terms[$t]['full'] = ($terms[$t]['full'] ?? 0) + $fw + $fv;
        $terms[$t]['got'] = ($terms[$t]['got'] ?? 0) + $got;
        foreach (['exam_date_written', 'exam_date_viva'] as $k) {
            if (!empty($r[$k]) && $r[$k] !== '0000-00-00') $terms[$t]['date'] = max($terms[$t]['date'] ?? '', $r[$k]);
        }
        $class = $r['class'] ?: $class;
        $category = $r['category'] ?: $category;
    }
    // subject order: the usual sequence first, then the rest
    $ordered = [];
    foreach (RC_SUBJECT_ORDER as $s) if (isset($subjects[$s])) $ordered[$s] = $subjects[$s];
    foreach ($subjects as $s => $v) if (!isset($ordered[$s])) $ordered[$s] = $v;

    $location = ($student['preferredbranch'] ?? '') !== '' ? $student['preferredbranch'] : null;
    $bounds = rc_session_bounds($con, $academicYear);

    // What the card says for each term (term_state):
    //   ok            the student has this term's exam created (marks entries): shown and counted as usual,
    //                 whatever the admission date
    //   joined_later  no exam created for the student, and they were admitted after the exam started
    //   not_created   no exam created for the student, though the exam was held while they were enrolled
    //   not_held      no paper of this term has been held yet
    // "Held" = the first paper of the term for this class at the student's centre (any centre if none there),
    // counting only papers already held.
    $doa = substr((string) ($student['doa'] ?? ''), 0, 10);
    $held = [];
    $hc = $class !== '' ? $class : (string) ($student['class'] ?? '');
    $hr = @pg_query_params($con, "SELECT x.exam_type, MIN(x.d) FILTER (WHERE x.here)::text, MIN(x.d)::text FROM (
            SELECT e.exam_type, LEAST(COALESCE(e.exam_date_written, e.exam_date_viva), COALESCE(e.exam_date_viva, e.exam_date_written))::date AS d,
                   EXISTS (SELECT 1 FROM exam_marks_data m JOIN rssimyprofile_student s ON s.student_id = m.student_id
                           WHERE m.exam_id = e.exam_id AND m.class = $2 AND s.preferredbranch::text IS NOT DISTINCT FROM $3::text) AS here
            FROM exams e WHERE e.academic_year = $1 AND EXISTS (SELECT 1 FROM exam_marks_data m WHERE m.exam_id = e.exam_id AND m.class = $2)) x
        WHERE x.d <= CURRENT_DATE GROUP BY x.exam_type", [$academicYear, $hc, $location]);
    while ($hr && ($x = pg_fetch_row($hr))) if ($x[1] ?: $x[2]) $held[$x[0]] = $x[1] ?: $x[2];
    $joinedLater = [];
    $state = [];
    foreach (RC_TERMS as $t) {
        if (isset($terms[$t])) $state[$t] = 'ok';
        elseif (!isset($held[$t])) $state[$t] = 'not_held';
        elseif ($doa !== '' && $doa > $held[$t]) $state[$t] = 'joined_later';
        else $state[$t] = 'not_created';
        $joinedLater[$t] = $state[$t] === 'joined_later';
    }

    $latestRanges = [];
    foreach (RC_TERMS as $t) {
        if (!isset($terms[$t])) continue;
        $x = &$terms[$t];
        $x['pct'] = $x['full'] > 0 ? $x['got'] * 100 / $x['full'] : 0;
        $x['ranges'] = rc_grade_ranges($con, $x['date'] ?? null);
        if ($x['ranges']) $latestRanges = $x['ranges'];
        $g = rc_find_grade($x['ranges'], $x['pct']);
        $x['grade'] = $g['grade'] ?? '';
        $x['grade_desc'] = $g['description'] ?? '';
        $x['result'] = $x['ranges'] ? ($x['pct'] > rc_fail_max($x['ranges']) ? 'Pass' : 'Fail') : '';
        $x['joined_later'] = !empty($x['joined_later']);
        if ($x['joined_later']) { $x['result'] = ''; $x['grade'] = ''; $x['grade_desc'] = ''; }
        [$from, $to] = rc_term_dates($t, $startYear, $bounds);
        [$x['att'], $first] = rc_attendance($con, (string) $student['student_id'], $from, $to, rc_punch_days($con, (string) $student['student_id'], $bounds[0], $bounds[1]));
        $x['att_from'] = $first ?: max($from, $student['doa'] ?? $from);
        $x['att_to'] = $to;
        $x['rank'] = null;
        if ($withRank && !$x['joined_later']) {
            $rank = rc_location_rank($con, (string) $student['student_id'], $t, $academicYear, $location);
            if ($rank !== null && $rank <= 3 && round($x['pct'], 2) >= 75) $x['rank'] = rc_ordinal($rank);
        }
        // grade for each subject in this term
        foreach ($ordered as &$cells) {
            if (!isset($cells[$t])) continue;
            $c = &$cells[$t];
            $c['grade'] = ($c['full'] > 0 && $c['got'] > 0 && $x['ranges']) ? (rc_find_grade($x['ranges'], $c['got'] * 100 / $c['full'])['grade'] ?? '') : '';
            unset($c);
        }
        unset($cells, $x);
    }

    // whole year: the terms added together, leaving out exams held before the student joined
    $counted = array_filter($terms, fn($x) => empty($x['joined_later']));
    $full = array_sum(array_column($counted, 'full'));
    $got = array_sum(array_column($counted, 'got'));
    $pct = $full > 0 ? $got * 100 / $full : 0;
    $g = rc_find_grade($latestRanges, $pct);
    $overall = ['full' => $full, 'got' => $got, 'pct' => $pct, 'grade' => $g['grade'] ?? '', 'grade_desc' => $g['description'] ?? '',
        'result' => $latestRanges ? ($pct > rc_fail_max($latestRanges) ? 'Pass' : 'Fail') : '', 'ranges' => $latestRanges];
    // subject total across terms
    foreach ($ordered as &$cells) {
        $sf = $sg = 0;
        foreach (RC_TERMS as $t) if (isset($cells[$t]) && empty($cells[$t]['joined_later'])) { $sf += $cells[$t]['full']; $sg += $cells[$t]['got']; }
        $cells['_year'] = ['full' => $sf, 'got' => $sg, 'grade' => ($sf > 0 && $sg > 0 && $latestRanges) ? (rc_find_grade($latestRanges, $sg * 100 / $sf)['grade'] ?? '') : ''];
    }
    unset($cells);
    $overall['terms_counted'] = array_values(array_filter(RC_TERMS, fn($t) => isset($counted[$t])));
    return ['subjects' => $ordered, 'terms' => $terms, 'overall' => $overall, 'class' => $class, 'category' => $category,
        'joined_later' => $joinedLater, 'term_state' => $state, 'doa' => $doa];
}

/**
 * Holistic progress cards of the academic year, one per term: [term => card].
 * Only submitted cards are returned (same rule as print-holistic.php); 'teacher' is the class teacher
 * of the latest term that has a card, submitted or not.
 */
function rc_holistic($con, string $studentId, string $academicYear): array
{
    $r = @pg_query_params($con, "
        SELECT hc.exam_type, hc.status, hc.ratings, hc.height_cm, hc.weight_kg, hc.overall_remarks, hc.strengths,
               hc.areas_to_improve, hc.parent_suggestions, hc.submitted_on, hc.teacher_id, t.fullname AS teacher_name
        FROM holistic_cards hc LEFT JOIN rssimyaccount_members t ON t.associatenumber = hc.teacher_id
        WHERE hc.student_id = $1 AND hc.academic_year = $2", [$studentId, $academicYear]);
    $cards = [];
    $teacher = '';
    foreach (($r ? pg_fetch_all($r) : []) ?: [] as $c) {
        if (!in_array($c['exam_type'], RC_TERMS, true)) continue;
        $c['ratings'] = json_decode($c['ratings'] ?? '{}', true) ?: [];
        $cards[$c['exam_type']] = $c;
    }
    foreach (RC_TERMS as $t) if (isset($cards[$t])) $teacher = $cards[$t]['teacher_name'] ?: $cards[$t]['teacher_id'];
    $submitted = array_filter($cards, fn($c) => $c['status'] === 'Submitted');
    return ['cards' => $submitted, 'teacher' => $teacher];
}

/**
 * Class teacher from the Class Teachers page (class_teachers table) for a centre, class and group over a
 * report period. Assignments whose dates overlap the period are considered; the latest start date wins,
 * then one set for this group over one for all groups, then the newest entry. Returns empty name and id if none
 * (or if the table does not exist yet).
 */
function rc_class_teacher($con, $locationId, string $class, string $category, string $from, string $to): array
{
    if ((string) $locationId === '' || $class === '') return ['name' => '', 'id' => ''];
    $r = @pg_query_params($con, "
        SELECT ct.teacher_id, COALESCE(NULLIF(m.fullname, ''), ct.teacher_id) AS name
        FROM class_teachers ct
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = ct.teacher_id
        WHERE ct.is_active AND ct.location_id::text = $1::text
          AND (ct.class = $2 OR ct.class IN (SELECT value FROM school_classes WHERE class_name = $2)) -- marks may hold 'Class 1' for value '1'
          AND (ct.category IS NULL OR ct.category = $3)
          AND ct.valid_from <= $5::date AND (ct.valid_to IS NULL OR ct.valid_to >= $4::date)
        ORDER BY ct.valid_from DESC, (ct.category IS NOT NULL) DESC, ct.id DESC
        LIMIT 1", [(string) $locationId, $class, $category, $from, $to]);
    if (!$r || !pg_num_rows($r)) return ['name' => '', 'id' => ''];
    $row = pg_fetch_assoc($r);
    return ['name' => (string) $row['name'], 'id' => (string) $row['teacher_id']];
}

/** Display name of a class: school_classes.class_name for a value (or the text itself if it is already a name). */
function rc_class_name($con, string $class): string
{
    if ($class === '') return '';
    $r = @pg_query_params($con, "SELECT class_name FROM school_classes WHERE value = $1 OR class_name = $1 ORDER BY (value = $1) DESC, id LIMIT 1", [$class]);
    return $r && pg_num_rows($r) ? (string) pg_fetch_result($r, 0, 0) : $class;
}

/**
 * Class the student moves to for the next session, from student_category_history (written by the plan update in
 * Admission Admin): the first valid entry starting between 1 March and 30 June after the session ends, if its class
 * differs from this year's. Returns '' when there is no such entry (not moved up in the system yet).
 */
function rc_promoted_class($con, string $studentId, string $academicYear, string $thisYearClass): string
{
    $next = (int) substr($academicYear, 0, 4) + 1;
    $r = @pg_query_params($con, "
        SELECT class FROM student_category_history
        WHERE student_id = $1 AND is_valid AND COALESCE(class, '') <> ''
          AND effective_from BETWEEN $2::date AND $3::date
        ORDER BY effective_from, id LIMIT 1", [$studentId, $next . '-03-01', $next . '-06-30']);
    if (!$r || !pg_num_rows($r)) return '';
    $newName = rc_class_name($con, (string) pg_fetch_result($r, 0, 0));
    return $newName !== rc_class_name($con, $thisYearClass) ? $newName : '';
}

/**
 * Start date of a session from Academic sessions (academic_sessions table). If not set: the first class day from
 * 1 April of its first year (no holiday or week-off; for the student's centre and group when given).
 */
function rc_session_start($con, string $academicYear, $locationId = null, ?string $category = null): string
{
    $r = @pg_query_params($con, "SELECT starts_on FROM academic_sessions WHERE academic_year = $1", [$academicYear]);
    if ($r && pg_num_rows($r)) return (string) pg_fetch_result($r, 0, 0);
    return rc_first_class_day($con, substr($academicYear, 0, 4) . '-04-01', $locationId, $category);
}

/**
 * First class day on or after $date (looks ahead up to 45 days), so a default session start never falls on a
 * holiday or a week-off day.
 *   With a centre (and group): skips that centre's holidays and the days missing from its class schedule
 *   (student_class_days, as set on the class scheduler); with no schedule for that group it skips Sundays.
 *   Without a centre: skips days that are a holiday at any active centre, and days that are not a class day in
 *   any current schedule (Sundays if there are no schedules).
 * Falls back to $date itself if nothing is found.
 */
function rc_first_class_day($con, string $date, $locationId = null, ?string $category = null): string
{
    $loc = ($locationId === null || $locationId === '') ? null : (string) $locationId;
    $cat = ($category === null || $category === '') ? null : $category;
    $r = @pg_query_params($con, "
        WITH days AS (SELECT d::date AS dt FROM generate_series($1::date, $1::date + 45, interval '1 day') d),
        sched AS (
            SELECT cw.class_days, cw.effective_from, cw.effective_to FROM student_class_days cw
            WHERE ($2::text IS NULL OR cw.location::text = $2) AND ($3::text IS NULL OR cw.category = $3)
              AND ($2::text IS NOT NULL OR cw.location IN (SELECT id FROM office_locations WHERE is_active))
        )
        SELECT dt::text FROM days
        WHERE NOT EXISTS (SELECT 1 FROM holidays h WHERE h.holiday_date = days.dt
                            AND (CASE WHEN $2::text IS NULL THEN h.location IN (SELECT id FROM office_locations WHERE is_active)
                                      ELSE h.location::text = $2 END))
          AND CASE
                WHEN EXISTS (SELECT 1 FROM sched s WHERE s.effective_from <= days.dt AND (s.effective_to IS NULL OR s.effective_to >= days.dt))
                THEN EXISTS (SELECT 1 FROM sched s WHERE s.effective_from <= days.dt AND (s.effective_to IS NULL OR s.effective_to >= days.dt)
                               AND LOWER(s.class_days) LIKE '%' || (ARRAY['sun','mon','tue','wed','thu','fri','sat'])[EXTRACT(DOW FROM days.dt)::int + 1] || '%')
                ELSE EXTRACT(DOW FROM days.dt) <> 0
              END
        ORDER BY dt LIMIT 1", [$date, $loc, $cat]);
    return $r && pg_num_rows($r) ? (string) pg_fetch_result($r, 0, 0) : $date;
}
