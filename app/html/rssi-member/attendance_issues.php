<?php
/**
 * Attendance "needs attention" rules, shared by:
 *   - attendance_followup.php (supervisors / Admin follow-up list)
 *   - attendance_alerts.php   (each associate's own alert: home page banner + notification bell)
 * Change the rules here and every place follows.
 */
if (!function_exists('att_issue_defs')) {

/** Issue types: label, colour, severity and what to do */
function att_issue_defs(): array
{
    return [
        'missout'  => [
            'label' => 'Missing punch-out',
            'color' => '#dc3545',
            'sev' => 'High',
            'action' => 'Ask the associate to raise an exit exception (missed exit) request with the actual exit time. Review and approve or reject it in the exception module.'
        ],
        'absent'   => [
            'label' => 'Absent',
            'color' => '#6c1d24',
            'sev' => 'High',
            'action' => 'Confirm the reason. If on leave, ask the associate to apply for it. If they worked, ask for a missed-entry exception. Otherwise system-enforced leave may apply.'
        ],
        'halfmiss' => [
            'label' => 'Punch missing (half day)',
            'color' => '#c2185b',
            'sev' => 'High',
            'action' => 'Half day leave is applied but no punch is recorded. Ask the associate to raise an entry/exit exception for the hours worked.'
        ],
        'latehalf' => [
            'label' => 'Late > 1 hr (half day required)',
            'color' => '#a4161a',
            'sev' => 'High',
            'action' => 'Punch-in is more than 1 hour after the reporting time, so this counts as a half day unless a late-entry exception is approved. Ask the associate to apply for half-day leave, or to raise a late-entry exception with a valid reason for approval.'
        ],
        'late'     => [
            'label' => 'Late',
            'color' => '#fd7e14',
            'sev' => 'Medium',
            'action' => 'Discuss the reason with the associate. If justified, ask them to raise a late-entry exception; otherwise record it for follow-up.'
        ],
        'early'    => [
            'label' => 'Early exit',
            'color' => '#e0a800',
            'sev' => 'Medium',
            'action' => 'Discuss the reason. If justified, ask the associate to raise an exit exception; otherwise record it for follow-up.'
        ],
    ];;
}

/** Returns list of issue keys for one day-row (empty = nothing to follow up). */
function classifyDay(array $r, string $today): array
{
    $issues = [];
    if ($r['attendance_status'] === null) return [];            // before joining
    if ($r['attendance_date'] >= $today) return [];             // today/future: day not over
    $hasIn  = !empty($r['punch_in']);
    $hasOut = !empty($r['punch_out']);
    $late   = $r['late_status'];
    $exc    = $r['exception_status'];
    $isHoliday = ($r['is_holiday'] === 't');
    $leave  = ((int)$r['has_full_leave'] === 1) || $late === 'Leave';
    $half   = ($late === 'HF');

    if ($isHoliday && !$hasIn) return [];

    if ($hasIn) {
        if (!$hasOut) $issues[] = 'missout';
        $entryExc = in_array($late, ['Exc.', 'Exc.L'], true) || ($exc !== null && strpos($exc, 'Exc') === 0);
        if ($late === 'L' && !$entryExc) {
            $lateMin = ($r['late_minutes'] ?? null) !== null ? (float)$r['late_minutes'] : null;
            $issues[] = ($lateMin !== null && $lateMin > 60) ? 'latehalf' : 'late';
        }
        if ($r['exit_status'] === 'EE') $issues[] = 'early';
    } else {
        if ($leave) {
            // approved leave, nothing to follow up
        } elseif ($half) {
            $issues[] = 'halfmiss';
        } elseif (!empty($r['reporting_time'])) {
            $issues[] = 'absent';
        }
    }
    return $issues;
}

/**
 * SQL for every day of $month (YYYY-MM) for the members in scope, with the columns classifyDay() needs.
 * $scopeIds: null = everyone, otherwise a list of associate numbers.
 */
function att_month_query($con, string $month, string $status, string $engagementFilter, ?array $scopeIds): string
{
    $startDate = date("Y-m-01", strtotime($month . '-01'));
    $endDate   = date("Y-m-t", strtotime($month . '-01'));
    $idCondition = "AND m.filterstatus = '" . pg_escape_string($con, $status) . "'";
    $engagementCondition = $engagementFilter !== '' ? "AND m.engagement = '" . pg_escape_string($con, $engagementFilter) . "'" : '';
    $scopeCondition = '';
    if ($scopeIds !== null) {
        $esc = array_map(fn($i) => pg_escape_string($con, (string)$i), $scopeIds);
        $scopeCondition = "AND m.associatenumber IN ('" . implode("','", $esc) . "')";
    }

    $query = "
WITH date_range AS (
    SELECT generate_series('$startDate'::date, '$endDate'::date, '1 day'::interval)::date AS attendance_date
),
holiday_set AS (
    SELECT holiday_date, location FROM holidays WHERE is_flexi = false
),
workday_exc AS (
    SELECT exception_date, location_id FROM workday_exceptions WHERE is_workday = TRUE
),
members AS (
    SELECT m.associatenumber, m.filterstatus, m.fullname, m.engagement, m.position,
           m.phone, m.supervisor, m.effectivedate, m.doj, m.depb
    FROM rssimyaccount_members m
    WHERE (m.filterstatus = 'Active'
           OR (m.filterstatus = 'Inactive'
               AND DATE_TRUNC('month', m.effectivedate)::date
                   >= DATE_TRUNC('month', TO_DATE('$month','YYYY-MM'))::date))
      AND DATE_TRUNC('month', m.doj)::date <= DATE_TRUNC('month', TO_DATE('$month','YYYY-MM'))::date
      $idCondition
      $engagementCondition
      $scopeCondition
),
punch_agg AS (
    SELECT a.user_id,
           DATE_TRUNC('day', a.punch_in)::date AS punch_date,
           MIN(a.punch_in) AS punch_in,
           CASE WHEN COUNT(*) = 1 THEN NULL ELSE MAX(a.punch_in) END AS punch_out
    FROM attendance a
    WHERE a.punch_in >= '$startDate'::date
      AND a.punch_in <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY a.user_id, DATE_TRUNC('day', a.punch_in)::date
),
entry_exc AS (
    SELECT e.submitted_by, DATE(e.start_date_time) AS exc_date,
           MIN(e.start_date_time) FILTER (WHERE e.sub_exception_type = 'missed-entry') AS missed_entry_time,
           MIN(e.start_date_time) FILTER (WHERE e.sub_exception_type = 'late-entry')   AS late_entry_time
    FROM exception_requests e
    WHERE e.status = 'Approved' AND e.exception_type = 'entry'
      AND e.start_date_time >= '$startDate'::date
      AND e.start_date_time <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY e.submitted_by, DATE(e.start_date_time)
),
exit_exc AS (
    SELECT e.submitted_by, DATE(e.end_date_time) AS exc_date, MIN(e.end_date_time) AS exit_time
    FROM exception_requests e
    WHERE e.status = 'Approved' AND e.exception_type = 'exit'
      AND e.end_date_time >= '$startDate'::date
      AND e.end_date_time <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY e.submitted_by, DATE(e.end_date_time)
),
leave_agg AS (
    SELECT l.applicantid, d.attendance_date,
           MAX(CASE WHEN l.halfday = 0 THEN 1 ELSE 0 END) AS has_full_leave,
           MAX(CASE WHEN l.halfday = 1 THEN 1 ELSE 0 END) AS halfday_count
    FROM leavedb_leavedb l
    JOIN date_range d ON d.attendance_date BETWEEN l.fromdate AND l.todate
    WHERE l.status = 'Approved'
    GROUP BY l.applicantid, d.attendance_date
),
sched AS (
    SELECT DISTINCT ON (s.associate_number, s.workday)
           s.associate_number, s.workday, s.start_date, s.end_date, s.reporting_time, s.exit_time
    FROM associate_schedule_v2 s
    WHERE s.start_date <= '$endDate'::date
      AND (s.end_date IS NULL OR s.end_date >= '$startDate'::date)
    ORDER BY s.associate_number, s.workday, s.start_date DESC
),
base AS (
    SELECT m.associatenumber, m.fullname, m.engagement, m.position, m.phone, m.supervisor, m.doj,
           d.attendance_date, p.punch_in, p.punch_out, sc.reporting_time, sc.exit_time,
           ee.missed_entry_time, ee.late_entry_time, xe.exit_time AS exc_exit_time,
           COALESCE(la.has_full_leave, 0) AS has_full_leave,
           COALESCE(la.halfday_count, 0)  AS halfday_count,
           EXISTS (SELECT 1 FROM holiday_set h
                    WHERE h.holiday_date = d.attendance_date
                      AND (h.location IS NULL OR h.location = m.depb)) AS holiday_match,
           EXISTS (SELECT 1 FROM workday_exc w
                    WHERE w.exception_date = d.attendance_date
                      AND (w.location_id IS NULL OR w.location_id = m.depb)) AS workday_override
    FROM members m
    CROSS JOIN date_range d
    LEFT JOIN punch_agg p ON p.user_id = m.associatenumber AND p.punch_date = d.attendance_date
    LEFT JOIN sched sc
           ON sc.associate_number = m.associatenumber
          AND sc.workday = CASE EXTRACT(DOW FROM d.attendance_date)
                              WHEN 1 THEN 'Mon' WHEN 2 THEN 'Tue' WHEN 3 THEN 'Wed'
                              WHEN 4 THEN 'Thu' WHEN 5 THEN 'Fri' WHEN 6 THEN 'Sat'
                              WHEN 0 THEN 'Sun' END
          AND sc.start_date <= d.attendance_date
          AND (sc.end_date IS NULL OR sc.end_date >= d.attendance_date)
    LEFT JOIN entry_exc ee ON ee.submitted_by = m.associatenumber AND ee.exc_date = d.attendance_date
    LEFT JOIN exit_exc  xe ON xe.submitted_by = m.associatenumber AND xe.exc_date = d.attendance_date
    LEFT JOIN leave_agg la ON la.applicantid  = m.associatenumber AND la.attendance_date = d.attendance_date
),
final AS (
    SELECT b.*,
        COALESCE(b.missed_entry_time, b.punch_in)  AS eff_punch_in,
        COALESCE(b.exc_exit_time,     b.punch_out) AS eff_punch_out,
        (b.holiday_match AND NOT b.workday_override) AS is_holiday,
        CASE WHEN b.punch_in IS NOT NULL THEN 'P'
             WHEN b.doj > b.attendance_date THEN NULL
             ELSE 'A' END AS attendance_status,
        CASE
            WHEN b.has_full_leave = 1 THEN 'Leave'
            WHEN b.halfday_count >= 2 THEN 'Leave'
            WHEN b.halfday_count = 1  THEN 'HF'
            WHEN b.late_entry_time IS NOT NULL THEN
                CASE WHEN b.punch_in IS NOT NULL AND b.punch_in::time <= b.late_entry_time::time THEN 'Exc.'
                     WHEN b.punch_in IS NOT NULL THEN 'Exc.L'
                     ELSE NULL END
            WHEN b.missed_entry_time IS NOT NULL THEN
                CASE WHEN b.missed_entry_time::time > b.reporting_time + INTERVAL '10 minutes' THEN 'L'
                     WHEN b.missed_entry_time::time > b.reporting_time
                      AND b.missed_entry_time::time <= b.reporting_time + INTERVAL '10 minutes' THEN 'W'
                     ELSE NULL END
            WHEN b.punch_in IS NOT NULL THEN
                CASE WHEN b.reporting_time IS NULL THEN 'NA'
                     WHEN b.punch_in::time > b.reporting_time + INTERVAL '1 minute'
                      AND b.punch_in::time <= b.reporting_time + INTERVAL '11 minutes' THEN 'W'
                     WHEN b.punch_in::time > b.reporting_time + INTERVAL '10 minutes' THEN 'L'
                     ELSE NULL END
            ELSE NULL
        END AS late_status,
        CASE WHEN b.exc_exit_time IS NOT NULL THEN 'Exc.'
             WHEN b.punch_out IS NOT NULL AND b.exit_time IS NOT NULL
              AND b.punch_out::time < b.exit_time AND b.halfday_count = 0 THEN 'EE'
             ELSE NULL END AS exit_status,
        CASE WHEN b.missed_entry_time IS NOT NULL
             THEN CASE WHEN b.reporting_time IS NULL THEN 'Exc.NA' ELSE 'Exc.' END
             ELSE NULL END AS exception_status,
             CASE WHEN b.punch_in IS NOT NULL AND b.reporting_time IS NOT NULL
             THEN EXTRACT(EPOCH FROM (b.punch_in::time - b.reporting_time)) / 60.0
             ELSE NULL END AS late_minutes
    FROM base b
)
SELECT f.associatenumber, f.fullname, f.engagement, f.position, f.phone, f.supervisor,
       f.attendance_date, f.attendance_status,
       f.eff_punch_in AS punch_in, f.eff_punch_out AS punch_out,
       f.reporting_time, f.exit_time AS sched_exit_time,
       f.has_full_leave, f.is_holiday, f.late_status, f.exit_status, f.exception_status, f.late_minutes
FROM final f
ORDER BY f.associatenumber, f.attendance_date;
";

    return $query;
}

}
