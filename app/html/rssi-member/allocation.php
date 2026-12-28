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

// Get filter values
$engagementFilter = isset($_GET['engagement']) ? $_GET['engagement'] : '';
$selectedTeachers = isset($_GET['teacher_id_viva']) ? $_GET['teacher_id_viva'] : [];

// Default values for start_date and end_date - set to empty
$startDate = isset($_GET['start_date']) ? $_GET['start_date'] : '';
$endDate = isset($_GET['end_date']) ? $_GET['end_date'] : '';

// Get the user-provided start and end months
$startMonth = isset($_GET['start_month']) ? $_GET['start_month'] : '';
$endMonth = isset($_GET['end_month']) ? $_GET['end_month'] : '';
// Accept only YYYY-MM; anything else is treated as not selected
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $startMonth)) $startMonth = '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $endMonth)) $endMonth = '';
// Associates (not Admin) see their own timesheet; open it on this month straight away
if (($role ?? '') !== 'Admin' && $startMonth === '' && $endMonth === '' && !isset($_GET['start_month'])) {
    $startMonth = $endMonth = date('Y-m');
}
if ($startMonth !== '' && $endMonth === '') $endMonth = $startMonth;
if ($endMonth !== '' && $startMonth === '') $startMonth = $endMonth;
if ($startMonth !== '' && $endMonth !== '' && $startMonth > $endMonth) {
    [$startMonth, $endMonth] = [$endMonth, $startMonth];
}

// Fetch teacher names for selected IDs (for prepopulation)
$teachers = [];
if (!empty($selectedTeachers)) {
    $placeholders = implode(',', array_map(
        fn($i) => '$' . ($i + 1),
        array_keys($selectedTeachers)
    ));

    $teacherQuery = "
        SELECT associatenumber, fullname 
        FROM rssimyaccount_members 
        WHERE associatenumber IN ($placeholders) 
        AND filterstatus = 'Active'
    ";

    $teacherResult = pg_query_params($con, $teacherQuery, $selectedTeachers);
    if ($teacherResult) {
        while ($row = pg_fetch_assoc($teacherResult)) {
            $teachers[] = $row;
        }
        pg_free_result($teacherResult);
    }
}

// Only process data if both start and end months are selected
$showData = !empty($startMonth) && !empty($endMonth);

// 4-month breakdown (Apr-Jul, Aug-Nov, Dec-Mar) inside the selected range
$breakdown = isset($_GET['breakdown']) && $_GET['breakdown'] === '1';

if ($showData) {
    // Extract year and month for SQL query
    list($startYear, $startMonthNum) = explode('-', $startMonth);
    list($endYear, $endMonthNum) = explode('-', $endMonth);

    // Set the start and end dates based on the adjusted months
    $startDate = $startMonth . '-01';
    $endDate = date('Y-m-t', strtotime($endMonth . '-01'));

    // Construct the engagement condition
    $engagementCondition = '';
    if (!empty($engagementFilter)) {
        $engagementCondition = "AND m.engagement = '" . pg_escape_string($con, $engagementFilter) . "'";
    }

    // Construct the teacher condition
    $teacherCondition = '';
    if (!empty($selectedTeachers)) {
        $escapedTeachers = array_map(function ($teacher) use ($con) {
            return pg_escape_string($con, $teacher);
        }, $selectedTeachers);
        $teacherList = implode("','", $escapedTeachers);
        $teacherCondition = "AND m.associatenumber IN ('$teacherList')";
    }

    // Attendance logic aligned with the monthly attendance page:
    //  - a day is SCHEDULED when the schedule in force on that date has a reporting time
    //    and the day is not a holiday for the member's location (unless a workday exception applies)
    //  - the schedule in force = the latest associate_schedule_v2 row for that weekday that has
    //    started on/before the date and not ended (so schedule changes inside the range are respected);
    //    dates before the associate's first schedule use that first schedule
    //  - only completed days are counted (today is excluded)
    $query = "
WITH date_range AS (
    SELECT generate_series(
        '$startDate'::date,
        LEAST('$endDate'::date, CURRENT_DATE - 1),
        INTERVAL '1 day'
    )::date AS attendance_date
),

holiday_set AS (
    SELECT holiday_date, location FROM holidays WHERE is_flexi = false
),
workday_exc AS (
    SELECT exception_date, location_id FROM workday_exceptions WHERE is_workday = TRUE
),

total_sundays AS (
    SELECT COUNT(*) AS cnt FROM date_range WHERE EXTRACT(DOW FROM attendance_date) = 0
),

-- 1. Members filtered ONCE
members AS (
    SELECT
        m.associatenumber, m.filterstatus, m.fullname, m.engagement, m.phone,
        m.doj, m.effectivedate, m.depb
    FROM rssimyaccount_members m
    WHERE DATE_TRUNC('month', TO_DATE('$startMonth','YYYY-MM'))::date
          <= COALESCE(DATE_TRUNC('month', m.effectivedate)::date, NOW())
      AND DATE_TRUNC('month', TO_DATE('$endMonth','YYYY-MM'))::date
          >= DATE_TRUNC('month', m.doj)::date
      AND m.doj <= '$endDate'::date
      $engagementCondition
      $teacherCondition
      " . ($role !== 'Admin' ? "AND m.associatenumber = '" . pg_escape_string($con, $associatenumber) . "'" : "") . "
),

-- 2. Member x day grid, limited to the member's own active window (DOJ .. effective date)
grid AS (
    SELECT
        m.associatenumber, m.fullname, m.engagement, m.phone, m.doj, m.depb,
        d.attendance_date,
        CASE EXTRACT(DOW FROM d.attendance_date)
            WHEN 1 THEN 'Mon' WHEN 2 THEN 'Tue' WHEN 3 THEN 'Wed'
            WHEN 4 THEN 'Thu' WHEN 5 THEN 'Fri' WHEN 6 THEN 'Sat'
            WHEN 0 THEN 'Sun' END AS wd
    FROM members m
    JOIN date_range d
      ON d.attendance_date >= m.doj
     AND d.attendance_date <= COALESCE(m.effectivedate, d.attendance_date)
),

-- 3. All schedule rows of the selected members
sched_all AS (
    SELECT s.associate_number, s.workday, s.start_date, s.end_date, s.reporting_time, s.exit_time
    FROM associate_schedule_v2 s
    WHERE s.associate_number IN (SELECT associatenumber FROM members)
),

-- first schedule version per associate (used for dates before any schedule existed)
first_ver AS (
    SELECT associate_number, MIN(start_date) AS fv
    FROM sched_all
    GROUP BY associate_number
),

-- 4. Schedule in force on EACH date (latest version for that weekday);
--    dates before the first schedule use the first schedule, so the whole range is covered
day_sched AS (
    SELECT DISTINCT ON (g.associatenumber, g.attendance_date)
        g.associatenumber, g.attendance_date, s.reporting_time, s.exit_time
    FROM grid g
    JOIN first_ver f ON f.associate_number = g.associatenumber
    JOIN sched_all s
      ON s.associate_number = g.associatenumber
     AND s.workday = g.wd
     AND (
           (s.start_date <= g.attendance_date
            AND (s.end_date IS NULL OR s.end_date >= g.attendance_date))
        OR (g.attendance_date < f.fv AND s.start_date = f.fv)
     )
    ORDER BY g.associatenumber, g.attendance_date, s.start_date DESC
),

-- 5. Holiday dates string per member
holiday_dates AS (
    SELECT m.associatenumber, STRING_AGG(h.holiday_date::text, ', ') AS holiday_dates
    FROM holidays h
    JOIN members m
      ON h.holiday_date BETWEEN GREATEST(m.doj, '$startDate'::date)
                            AND LEAST(COALESCE(m.effectivedate, '$endDate'::date), '$endDate'::date)
     AND (h.location IS NULL OR h.location = m.depb)
    WHERE h.is_flexi = false
    GROUP BY m.associatenumber
),

-- 6. Punches per (user, day)
punch_agg AS (
    SELECT
        a.user_id,
        DATE_TRUNC('day', a.punch_in)::date AS punch_date,
        MIN(a.punch_in) AS punch_in,
        CASE WHEN COUNT(*) = 1 THEN NULL ELSE MAX(a.punch_in) END AS punch_out
    FROM attendance a
    WHERE a.punch_in >= '$startDate'::date
      AND a.punch_in <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY a.user_id, DATE_TRUNC('day', a.punch_in)::date
),

-- 7. Approved exceptions
entry_exc AS (
    SELECT
        e.submitted_by,
        DATE(e.start_date_time) AS exc_date,
        MIN(e.start_date_time) FILTER (WHERE e.sub_exception_type = 'missed-entry') AS missed_entry_time,
        MIN(e.start_date_time) FILTER (WHERE e.sub_exception_type = 'late-entry')   AS late_entry_time
    FROM exception_requests e
    WHERE e.status = 'Approved'
      AND e.exception_type = 'entry'
      AND e.start_date_time >= '$startDate'::date
      AND e.start_date_time <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY e.submitted_by, DATE(e.start_date_time)
),
exit_exc AS (
    SELECT
        e.submitted_by,
        DATE(e.end_date_time) AS exc_date,
        MIN(e.end_date_time) AS exit_time
    FROM exception_requests e
    WHERE e.status = 'Approved'
      AND e.exception_type = 'exit'
      AND e.end_date_time >= '$startDate'::date
      AND e.end_date_time <  ('$endDate'::date + INTERVAL '1 day')
    GROUP BY e.submitted_by, DATE(e.end_date_time)
),

-- 8. Approved leaves (same as monthly attendance page)
leave_agg AS (
    SELECT
        l.applicantid,
        d.attendance_date,
        MAX(CASE WHEN l.halfday = 0 THEN 1 ELSE 0 END) AS has_full_leave,
        MAX(CASE WHEN l.halfday = 1 THEN 1 ELSE 0 END) AS halfday_count
    FROM leavedb_leavedb l
    JOIN date_range d
      ON d.attendance_date BETWEEN l.fromdate AND l.todate
    WHERE l.status = 'Approved'
    GROUP BY l.applicantid, d.attendance_date
),

-- 9. Base grid with everything joined
base AS (
    SELECT
        g.associatenumber, g.fullname, g.engagement, g.phone, g.doj, g.attendance_date,
        p.punch_in, p.punch_out,
        ds.reporting_time, ds.exit_time,
        ee.missed_entry_time, ee.late_entry_time,
        xe.exit_time AS exc_exit_time,
        COALESCE(la.has_full_leave, 0) AS has_full_leave,
        COALESCE(la.halfday_count, 0)  AS halfday_count,
        (
            EXISTS (SELECT 1 FROM holiday_set h
                     WHERE h.holiday_date = g.attendance_date
                       AND (h.location IS NULL OR h.location = g.depb))
            AND NOT EXISTS (SELECT 1 FROM workday_exc w
                     WHERE w.exception_date = g.attendance_date
                       AND (w.location_id IS NULL OR w.location_id = g.depb))
        ) AS is_holiday
    FROM grid g
    LEFT JOIN day_sched ds
           ON ds.associatenumber = g.associatenumber
          AND ds.attendance_date = g.attendance_date
    LEFT JOIN punch_agg p
           ON p.user_id = g.associatenumber
          AND p.punch_date = g.attendance_date
    LEFT JOIN entry_exc ee
           ON ee.submitted_by = g.associatenumber
          AND ee.exc_date = g.attendance_date
    LEFT JOIN exit_exc xe
           ON xe.submitted_by = g.associatenumber
          AND xe.exc_date = g.attendance_date
    LEFT JOIN leave_agg la
           ON la.applicantid = g.associatenumber
          AND la.attendance_date = g.attendance_date
),

-- 10. Day-level statuses (same CASE logic as the monthly attendance page)
final AS (
    SELECT
        b.*,
        COALESCE(b.missed_entry_time, b.punch_in)  AS eff_punch_in,
        COALESCE(b.exc_exit_time,     b.punch_out) AS eff_punch_out,
        (b.reporting_time IS NOT NULL AND NOT b.is_holiday) AS is_scheduled,

        CASE
            WHEN b.has_full_leave = 1 THEN 'Leave'
            WHEN b.halfday_count >= 2 THEN 'Leave'
            WHEN b.halfday_count = 1  THEN 'HF'
            WHEN b.late_entry_time IS NOT NULL THEN
                CASE
                    WHEN b.punch_in IS NOT NULL AND b.punch_in::time <= b.late_entry_time::time THEN 'Exc.'
                    WHEN b.punch_in IS NOT NULL THEN 'Exc.L'
                    ELSE NULL
                END
            WHEN b.missed_entry_time IS NOT NULL THEN
                CASE
                    WHEN b.missed_entry_time::time > b.reporting_time + INTERVAL '10 minutes' THEN 'L'
                    WHEN b.missed_entry_time::time > b.reporting_time
                     AND b.missed_entry_time::time <= b.reporting_time + INTERVAL '10 minutes' THEN 'W'
                    ELSE NULL
                END
            WHEN b.punch_in IS NOT NULL THEN
                CASE
                    WHEN b.reporting_time IS NULL THEN 'NA'
                    WHEN b.punch_in::time > b.reporting_time + INTERVAL '1 minute'
                     AND b.punch_in::time <= b.reporting_time + INTERVAL '11 minutes' THEN 'W'
                    WHEN b.punch_in::time > b.reporting_time + INTERVAL '10 minutes' THEN 'L'
                    ELSE NULL
                END
            ELSE NULL
        END AS late_status,

        CASE WHEN b.exc_exit_time IS NOT NULL THEN 'Exc.' ELSE NULL END AS exit_status,

        CASE
            WHEN b.missed_entry_time IS NOT NULL THEN
                CASE WHEN b.reporting_time IS NULL THEN 'Exc.NA' ELSE 'Exc.' END
            ELSE NULL
        END AS exception_status,

        -- 4-month period the day belongs to: Apr-Jul, Aug-Nov, Dec-Mar
        CASE
            WHEN EXTRACT(MONTH FROM b.attendance_date) BETWEEN 4 AND 7
                THEN make_date(EXTRACT(YEAR FROM b.attendance_date)::int, 4, 1)
            WHEN EXTRACT(MONTH FROM b.attendance_date) BETWEEN 8 AND 11
                THEN make_date(EXTRACT(YEAR FROM b.attendance_date)::int, 8, 1)
            WHEN EXTRACT(MONTH FROM b.attendance_date) = 12
                THEN make_date(EXTRACT(YEAR FROM b.attendance_date)::int, 12, 1)
            ELSE make_date(EXTRACT(YEAR FROM b.attendance_date)::int - 1, 12, 1)
        END AS bucket_start
    FROM base b
)

SELECT
    f.associatenumber,
    f.fullname,
    f.engagement,
    f.phone,
    f.doj,
    " . ($breakdown ? "f.bucket_start" : "NULL::date") . " AS bucket_start,
    CASE WHEN f.engagement = 'Member' THEN 0
         ELSE COUNT(*) FILTER (WHERE f.is_scheduled) END AS work_schedule,
    CASE WHEN f.engagement = 'Member' THEN NULL
         ELSE MIN(f.attendance_date) FILTER (WHERE f.is_scheduled) END AS schedule_start_date,
    CASE WHEN f.engagement = 'Member' THEN NULL
         ELSE MAX(f.attendance_date) FILTER (WHERE f.is_scheduled) END AS schedule_end_date,
    hd.holiday_dates,
    (SELECT cnt FROM total_sundays) AS total_sundays,

    -- Worked: scheduled day with punch-in AND punch-out (half day = 0.5, full-leave day not counted)
    COALESCE(SUM(CASE
        WHEN f.is_scheduled AND f.has_full_leave = 0
         AND f.eff_punch_in IS NOT NULL AND f.eff_punch_out IS NOT NULL
        THEN CASE WHEN f.halfday_count = 1 THEN 0.5 ELSE 1 END
        ELSE 0 END), 0) AS days_worked,

    -- Leave: approved full day = 1, approved half day = 0.5 (scheduled days only)
    COALESCE(SUM(CASE
        WHEN f.is_scheduled AND f.has_full_leave = 1 THEN 1
        WHEN f.is_scheduled AND f.halfday_count = 1 THEN 0.5
        ELSE 0 END), 0) AS leave_taken,

    -- Absent: scheduled day, no punch-in, no leave (half day with no punch = 0.5 absent)
    COALESCE(SUM(CASE
        WHEN f.is_scheduled AND f.eff_punch_in IS NULL AND f.has_full_leave = 0
        THEN CASE WHEN f.halfday_count = 1 THEN 0.5 ELSE 1 END
        ELSE 0 END), 0) AS absent_count,

    -- Punched in but punch-out missing (not counted as worked until corrected)
    COUNT(*) FILTER (WHERE f.is_scheduled AND f.has_full_leave = 0
                       AND f.eff_punch_in IS NOT NULL AND f.eff_punch_out IS NULL) AS missing_punch_out,

    COUNT(*) FILTER (WHERE f.late_status = 'L') AS late_count,
    COUNT(*) FILTER (WHERE f.late_status = 'W') AS warning_count,
    COUNT(*) FILTER (
        WHERE f.exception_status IN ('Exc.', 'Exc.NA')
           OR f.exit_status = 'Exc.'
           OR f.late_status IN ('Exc.', 'Exc.L')
    ) AS exception_count
FROM final f
LEFT JOIN holiday_dates hd ON hd.associatenumber = f.associatenumber
GROUP BY f.associatenumber, f.fullname, f.engagement, f.phone, f.doj, hd.holiday_dates" . ($breakdown ? ", f.bucket_start" : "") . "
ORDER BY f.associatenumber" . ($breakdown ? ", f.bucket_start" : "") . ";
    ";

    $result = pg_query($con, $query);

    if (!$result) {
        echo "Query failed: " . pg_last_error($con);
        exit();
    }
    // Fetch attendance data
    $attendanceData = pg_fetch_all($result);
    $uniqueAssociateNumbers = array_unique(array_column($attendanceData, 'associatenumber'));
    $associateNumberCount = count($uniqueAssociateNumbers);
} else {
    // Set empty data when no months are selected
    $attendanceData = [];
    $uniqueAssociateNumbers = [];
    $associateNumberCount = 0;
}
?>

<?php
$attendanceData = $attendanceData ?: [];
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role ?? '') === 'Admin';
$fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.');
$fmtDate = fn($d) => !empty($d) ? date('d M Y', strtotime($d)) : '–';

// Label of a 4-month period, clipped to the selected range (e.g. "Apr–Jul 2025", "Dec 2025–Mar 2026")
$periodLabel = function ($bucketStart) use ($startDate, $endDate) {
    $from = max($bucketStart, $startDate);
    $to = min(date('Y-m-t', strtotime($bucketStart . ' +3 months')), $endDate);
    if (date('Y-m', strtotime($from)) === date('Y-m', strtotime($to))) return date('M Y', strtotime($from));
    return date('Y', strtotime($from)) === date('Y', strtotime($to))
        ? date('M', strtotime($from)) . '–' . date('M Y', strtotime($to))
        : date('M Y', strtotime($from)) . '–' . date('M Y', strtotime($to));
};

// Rows to show: one per associate, or one per 4-month period plus a total
$sumKeys = ['work_schedule', 'days_worked', 'leave_taken', 'absent_count', 'missing_punch_out', 'late_count', 'warning_count', 'exception_count'];
$groups = [];
foreach ($attendanceData as $row) $groups[$row['associatenumber']][] = $row;
$view = [];
foreach ($groups as $rows) {
    if (!$breakdown) { $view[] = ['row' => $rows[0], 'period' => null, 'total' => false, 'first' => true]; continue; }
    $total = $rows[0];
    foreach ($sumKeys as $k) $total[$k] = 0;
    $starts = $ends = [];
    foreach ($rows as $i => $row) {
        $view[] = ['row' => $row, 'period' => $periodLabel($row['bucket_start']), 'total' => false, 'first' => $i === 0];
        foreach ($sumKeys as $k) $total[$k] += (float)$row[$k];
        if (!empty($row['schedule_start_date'])) $starts[] = $row['schedule_start_date'];
        if (!empty($row['schedule_end_date'])) $ends[] = $row['schedule_end_date'];
    }
    if (count($rows) > 1) {
        $total['schedule_start_date'] = $starts ? min($starts) : null;
        $total['schedule_end_date'] = $ends ? max($ends) : null;
        $view[] = ['row' => $total, 'period' => 'Total', 'total' => true, 'first' => false];
    }
}

// Totals for the cards (whole range per associate)
$tot = ['sched' => 0, 'worked' => 0, 'leave' => 0, 'absent' => 0, 'nopo' => 0, 'late' => 0, 'warn' => 0, 'exc' => 0];
$indexes = [];
foreach ($groups as $rows) {
    $s = $w = 0;
    foreach ($rows as $r) {
        $s += (float)$r['work_schedule']; $w += (float)$r['days_worked'];
        $tot['leave'] += (float)$r['leave_taken']; $tot['absent'] += (float)$r['absent_count']; $tot['nopo'] += (int)$r['missing_punch_out'];
        $tot['late'] += (int)$r['late_count']; $tot['warn'] += (int)$r['warning_count']; $tot['exc'] += (int)$r['exception_count'];
    }
    $tot['sched'] += $s; $tot['worked'] += $w;
    if ($s > 0) $indexes[] = $w / $s * 100;
}
$avgIndex = $indexes ? array_sum($indexes) / count($indexes) : null;
$below = count(array_filter($indexes, fn($x) => $x < 75));
$tone = fn($p) => $p >= 90 ? 'ok' : ($p >= 75 ? 'wait' : 'bad');

// Quick ranges
$ym = fn($t) => date('Y-m', $t);
$now = time();
$ayStartY = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$m = (int)date('n');
$bStart = $m >= 4 && $m <= 7 ? sprintf('%04d-04', (int)date('Y')) : ($m >= 8 && $m <= 11 ? sprintf('%04d-08', (int)date('Y')) : ($m === 12 ? sprintf('%04d-12', (int)date('Y')) : sprintf('%04d-12', (int)date('Y') - 1)));
$presets = [
    'This month' => [$ym($now), $ym($now)],
    'Last month' => [$ym(strtotime('first day of last month')), $ym(strtotime('first day of last month'))],
    'This 4-month period' => [$bStart, $ym($now)],
    'This academic year' => [sprintf('%04d-04', $ayStartY), $ym($now)],
];
$qsKeep = function (array $over) {
    $q = array_merge($_GET, $over);
    unset($q['search_by_id']);
    return '?' . http_build_query($q);
};
$rangeText = $showData ? (date('M Y', strtotime($startMonth . '-01')) . ($startMonth !== $endMonth ? ' – ' . date('M Y', strtotime($endMonth . '-01')) : '')) : '';
$untilText = $showData && $endDate >= date('Y-m-d') ? ' · counted up to ' . date('d M', strtotime('-1 day')) : '';
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .al-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .al-filters { padding: 12px 14px; margin-bottom: 14px; }
        .al-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
        .al-row > div { min-width: 140px; }
        .al-row .grow { flex: 1 1 220px; }
        .al-row .form-label { font-size: .74rem; color: var(--rm-sub); font-weight: 600; margin-bottom: 3px; }
        .al-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .al-chip { border: 1px solid var(--rm-line); background: #fff; border-radius: 20px; padding: 3px 12px; font-size: .8rem; color: #374151; text-decoration: none; }
        .al-chip:hover { background: var(--rm-soft, #f6f8fb); color: var(--rm-brand); }
        .al-chip.on { background: var(--rm-brand-soft, #eef3fd); border-color: #c9d8f6; color: var(--rm-brand); font-weight: 600; }
        .al-switch { display: inline-flex; align-items: center; gap: 6px; font-size: .84rem; margin: 0 0 6px; cursor: pointer; }
        .select2-container .select2-selection--multiple { min-height: 34px; border: 1px solid #dfe3ea; border-radius: 8px; }
        .select2-container--default .select2-selection--multiple .select2-selection__choice { background: var(--rm-brand-soft, #eef3fd); border: 0; border-radius: 6px; font-size: .8rem; }

        .al-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .al-head .t { font-weight: 700; }
        .al-head .s { font-size: .8rem; color: var(--rm-sub); }
        .al-tools { display: flex; gap: 8px; align-items: center; }
        .al-tools input { width: 200px; }
        .al-wrap { overflow: auto; }
        table.al-t { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .85rem; }
        table.al-t th { position: sticky; top: 0; z-index: 1; background: #fafbfc; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 8px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.al-t th.grp { font-size: .68rem; color: #9ca3af; border-bottom: 0; padding-bottom: 0; background: #fafbfc; }
        table.al-t th.sort { cursor: pointer; }
        table.al-t th.sort:hover { color: var(--rm-brand); }
        table.al-t th.sort.asc::after { content: ' ↑'; }
        table.al-t th.sort.desc::after { content: ' ↓'; }
        table.al-t td { padding: 9px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; vertical-align: middle; }
        table.al-t td.num, table.al-t th.num { text-align: right; }
        table.al-t tr.tot td { background: #fafbfc; font-weight: 700; }
        table.al-t tr.sub td.who > *, table.al-t tr.tot td.who > * { visibility: hidden; }
        table.al-t tr.sub td, table.al-t tr.tot td { border-top: 0; }
        .al-name { font-weight: 600; color: var(--rm-ink, #1f2937); }
        .al-sub { font-size: .75rem; color: var(--rm-sub); }
        .al-idx { display: flex; align-items: center; gap: 8px; min-width: 110px; }
        .al-idx .bar { flex: 1; height: 6px; background: #f1f3f7; border-radius: 4px; overflow: hidden; }
        .al-idx .bar i { display: block; height: 100%; border-radius: 4px; }
        .al-idx.ok .bar i { background: #2e9b5f; } .al-idx.wait .bar i { background: #d39a12; } .al-idx.bad .bar i { background: #d14343; }
        .al-idx b { min-width: 46px; text-align: right; }
        .al-idx.ok b { color: #1e7a46; } .al-idx.wait b { color: #9a6b00; } .al-idx.bad b { color: #b42318; }
        .al-z { color: #c4c9d2; }
        .al-warn { color: #b45309; font-weight: 600; }
        .al-legend { display: flex; gap: 14px; flex-wrap: wrap; font-size: .76rem; color: var(--rm-sub); padding: 10px 14px; border-top: 1px solid var(--rm-line); }
        .al-legend b { color: var(--rm-ink, #1f2937); font-weight: 600; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <form method="get" id="search_form" class="al-card al-filters">
                <div class="al-row">
                    <?php if ($isAdmin): ?>
                        <div>
                            <label class="form-label" for="engagement">Engagement</label>
                            <select name="engagement" id="engagement" class="form-select form-select-sm">
                                <option value="">All</option>
                                <?php foreach (['Employee', 'Intern', 'Member', 'Volunteer'] as $en): ?>
                                    <option value="<?= $en ?>" <?= $engagementFilter === $en ? 'selected' : '' ?>><?= $en ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="grow">
                            <label class="form-label" for="teacher_id_viva">Associates</label>
                            <select id="teacher_id_viva" name="teacher_id_viva[]" multiple>
                                <?php foreach ($teachers as $t): ?>
                                    <option value="<?= $h($t['associatenumber']) ?>" selected><?= $h($t['associatenumber'] . ' - ' . $t['fullname']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div>
                        <label class="form-label" for="start_month">From</label>
                        <input type="month" name="start_month" id="start_month" class="form-control form-control-sm" value="<?= $h($startMonth) ?>" max="<?= date('Y-m') ?>">
                    </div>
                    <div>
                        <label class="form-label" for="end_month">To</label>
                        <input type="month" name="end_month" id="end_month" class="form-control form-control-sm" value="<?= $h($endMonth) ?>" max="<?= date('Y-m') ?>">
                    </div>
                    <div style="min-width:auto">
                        <label class="al-switch form-check form-switch m-0 mb-1" title="Split the range into Apr–Jul, Aug–Nov and Dec–Mar">
                            <input class="form-check-input" type="checkbox" name="breakdown" id="breakdown" value="1" <?= $breakdown ? 'checked' : '' ?>> 4-month split
                        </label>
                    </div>
                    <div style="min-width:auto" class="d-flex gap-2">
                        <button type="submit" id="search_by_id" class="btn btn-primary btn-sm"><i class="bi bi-search"></i> <span id="button_text">Show</span></button>
                        <?php if ($isAdmin && ($showData || $engagementFilter || $selectedTeachers)): ?><a href="allocation.php" class="btn btn-light btn-sm">Reset</a><?php endif; ?>
                    </div>
                </div>
                <div class="al-chips">
                    <?php foreach ($presets as $label => [$a, $b]): ?>
                        <a class="al-chip <?= $showData && $startMonth === $a && $endMonth === $b ? 'on' : '' ?>" href="<?= $h($qsKeep(['start_month' => $a, 'end_month' => $b])) ?>"><?= $h($label) ?></a>
                    <?php endforeach; ?>
                </div>
            </form>

            <?php if (!$showData): ?>
                <div class="al-card">
                    <div class="rm-empty py-5"><i class="bi bi-calendar-range"></i>Pick a range above – for example <b>This month</b> – to see scheduled days, days worked and the allocation index.</div>
                </div>
            <?php elseif (!$attendanceData): ?>
                <div class="al-card">
                    <div class="rm-empty py-5"><i class="bi bi-inbox"></i>No timesheet data for <?= $h($rangeText) ?>.</div>
                </div>
            <?php else: ?>
                <div class="rm-stats mb-3">
                    <div class="rm-stat hl"><i class="bi bi-speedometer2"></i>
                        <div class="k"><?= $isAdmin ? 'Average allocation index' : 'Allocation index' ?></div>
                        <div class="v"><?= $avgIndex === null ? '–' : number_format($avgIndex, 1) . '%' ?></div>
                        <div class="n"><?= $isAdmin ? $associateNumberCount . ' associate' . ($associateNumberCount === 1 ? '' : 's') . ($below ? ' · ' . $below . ' below 75%' : '') : 'days worked ÷ scheduled days' ?></div>
                    </div>
                    <div class="rm-stat"><i class="bi bi-calendar-check"></i>
                        <div class="k">Days worked</div>
                        <div class="v"><?= $fmt($tot['worked']) ?> <small class="text-muted fw-normal" style="font-size:.9rem">/ <?= (int)$tot['sched'] ?></small></div>
                        <div class="n">of scheduled workdays</div>
                    </div>
                    <div class="rm-stat"><i class="bi bi-person-x"></i>
                        <div class="k">Absent · Leave</div>
                        <div class="v"><?= $fmt($tot['absent']) ?> <small class="text-muted fw-normal" style="font-size:.9rem">· <?= $fmt($tot['leave']) ?></small></div>
                        <div class="n">days absent · days on approved leave</div>
                    </div>
                    <div class="rm-stat"><i class="bi bi-clock-history"></i>
                        <div class="k">Late · Grace · Exceptions</div>
                        <div class="v"><?= $tot['late'] ?> <small class="text-muted fw-normal" style="font-size:.9rem">· <?= $tot['warn'] ?> · <?= $tot['exc'] ?></small></div>
                        <div class="n"><?= $tot['nopo'] ? '<span class="al-warn">' . $tot['nopo'] . ' day' . ($tot['nopo'] === 1 ? '' : 's') . ' without punch-out</span>' : 'no missing punch-outs' ?></div>
                    </div>
                </div>

                <div class="al-card">
                    <div class="al-head">
                        <div>
                            <div class="t"><?= $h($rangeText) ?><?= $breakdown ? ' · 4-month split' : '' ?></div>
                            <div class="s">Completed days only<?= $h($untilText) ?> · same rules as the monthly attendance page</div>
                        </div>
                        <div class="al-tools">
                            <?php if ($isAdmin && $associateNumberCount > 1): ?><input type="search" class="form-control form-control-sm" id="alSearch" placeholder="Search name or ID"><?php endif; ?>
                            <button type="button" class="btn btn-light btn-sm" id="alCsv"><i class="bi bi-download"></i> CSV</button>
                        </div>
                    </div>
                    <div class="al-wrap">
                        <table class="al-t" id="alTable">
                            <thead>
                                <tr>
                                    <th class="grp" colspan="<?= $breakdown ? 3 : 2 ?>"></th>
                                    <th class="grp" colspan="6">Section A · attendance</th>
                                    <th class="grp" colspan="3">Section B · punctuality</th>
                                </tr>
                                <tr>
                                    <th class="sort" data-k="name">Associate</th>
                                    <?php if ($breakdown): ?><th>Period</th><?php endif; ?>
                                    <th>Schedule period</th>
                                    <th class="num sort" data-k="sched">Scheduled</th>
                                    <th class="num sort" data-k="worked">Worked</th>
                                    <th class="num sort" data-k="leave">Leave</th>
                                    <th class="num sort" data-k="absent">Absent</th>
                                    <th class="num sort" data-k="nopo" title="Punched in but no punch-out – not counted as worked until corrected">No punch-out</th>
                                    <th class="sort" data-k="idx" title="Days worked ÷ scheduled workdays">Allocation index</th>
                                    <th class="num sort" data-k="late">Late</th>
                                    <th class="num sort" data-k="warn" title="Came in within the 10-minute grace time">Grace (W)</th>
                                    <th class="num sort" data-k="exc">Exceptions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($view as $v):
                                    $r = $v['row'];
                                    $s = (float)$r['work_schedule'];
                                    $p = $s > 0 ? (float)$r['days_worked'] / $s * 100 : null;
                                    $z = fn($n, $f = null) => (float)$n == 0 ? '<span class="al-z">0</span>' : ($f ? $f($n) : (int)$n);
                                    $cls = $v['total'] ? 'tot' : ($breakdown && !$v['first'] ? 'sub' : ''); ?>
                                    <tr class="<?= $cls ?>" data-id="<?= $h($r['associatenumber']) ?>" data-name="<?= $h(mb_strtolower($r['fullname'] . ' ' . $r['associatenumber'])) ?>"
                                        data-sched="<?= $s ?>" data-worked="<?= (float)$r['days_worked'] ?>" data-leave="<?= (float)$r['leave_taken'] ?>" data-absent="<?= (float)$r['absent_count'] ?>"
                                        data-nopo="<?= (int)$r['missing_punch_out'] ?>" data-idx="<?= $p ?? -1 ?>" data-late="<?= (int)$r['late_count'] ?>" data-warn="<?= (int)$r['warning_count'] ?>" data-exc="<?= (int)$r['exception_count'] ?>"
                                        data-csv="<?= $h(json_encode([$r['associatenumber'], $r['fullname'], $r['engagement'], $r['doj'], $v['period'] ?? '', $r['schedule_start_date'], $r['schedule_end_date'], (int)$s, $fmt($r['days_worked']), $fmt($r['leave_taken']), $fmt($r['absent_count']), (int)$r['missing_punch_out'], $p === null ? '' : number_format($p, 2), (int)$r['late_count'], (int)$r['warning_count'], (int)$r['exception_count']])) ?>">
                                        <td class="who">
                                            <div class="al-name"><?= $h($r['fullname']) ?></div>
                                            <div class="al-sub"><?= $h($r['associatenumber']) ?> · <?= $h($r['engagement']) ?> · joined <?= $h($fmtDate($r['doj'])) ?></div>
                                        </td>
                                        <?php if ($breakdown): ?><td><?= $h($v['period']) ?></td><?php endif; ?>
                                        <td><?= !empty($r['schedule_start_date']) ? $h(date('d M', strtotime($r['schedule_start_date']))) . ' – ' . $h($fmtDate($r['schedule_end_date'])) : '<span class="al-z">no schedule</span>' ?></td>
                                        <td class="num"><?= (int)$s ?></td>
                                        <td class="num"><b><?= $fmt($r['days_worked']) ?></b></td>
                                        <td class="num"><?= $z($r['leave_taken'], $fmt) ?></td>
                                        <td class="num"><?= (float)$r['absent_count'] > 0 ? '<span style="color:#b42318;font-weight:600">' . $fmt($r['absent_count']) . '</span>' : '<span class="al-z">0</span>' ?></td>
                                        <td class="num"><?= (int)$r['missing_punch_out'] ? '<span class="al-warn">' . (int)$r['missing_punch_out'] . '</span>' : '<span class="al-z">0</span>' ?></td>
                                        <td><?php if ($p === null): ?><span class="al-z">–</span><?php else: ?>
                                                <div class="al-idx <?= $tone($p) ?>"><span class="bar"><i style="width:<?= min(100, round($p)) ?>%"></i></span><b><?= number_format($p, 1) ?>%</b></div>
                                            <?php endif; ?></td>
                                        <td class="num"><?= $z($r['late_count']) ?></td>
                                        <td class="num"><?= $z($r['warning_count']) ?></td>
                                        <td class="num"><?= $z($r['exception_count']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="al-legend">
                        <span><b>Worked</b> = scheduled day with punch-in and punch-out (half-day leave = 0.5)</span>
                        <span><b>Absent</b> = scheduled day with no punch-in and no leave</span>
                        <span><b>Allocation index</b>: <span style="color:#1e7a46">90%+</span> · <span style="color:#9a6b00">75–90%</span> · <span style="color:#b42318">below 75%</span></span>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.0/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            if ($('#teacher_id_viva').length) {
                $('#teacher_id_viva').select2({
                    ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results }), cache: true },
                    minimumInputLength: 2, placeholder: 'All associates', width: '100%'
                });
            }
            const s = document.getElementById('start_month'), e = document.getElementById('end_month');
            const link = () => { if (s.value) e.min = s.value; if (e.value) s.max = e.value; };
            s.addEventListener('change', () => { if (!e.value || e.value < s.value) e.value = s.value; link(); });
            e.addEventListener('change', link);
            link();
            document.getElementById('search_form').addEventListener('submit', function() {
                document.getElementById('button_text').textContent = 'Loading…';
                document.getElementById('search_by_id').disabled = true;
            });

            const table = document.getElementById('alTable');
            if (!table) return;
            const body = table.tBodies[0];
            // Keep each associate's rows together (period rows + total) when sorting or searching
            const groups = () => {
                const g = [];
                [...body.rows].forEach(r => { if (!g.length || g[g.length - 1].id !== r.dataset.id) g.push({ id: r.dataset.id, rows: [] }); g[g.length - 1].rows.push(r); });
                return g;
            };
            const keyRow = g => g.rows.find(r => r.classList.contains('tot')) || g.rows[0];
            table.querySelectorAll('th.sort').forEach(th => th.addEventListener('click', () => {
                const k = th.dataset.k, asc = !th.classList.contains('asc');
                table.querySelectorAll('th.sort').forEach(x => x.classList.remove('asc', 'desc'));
                th.classList.add(asc ? 'asc' : 'desc');
                const g = groups();
                g.sort((a, b) => {
                    const x = keyRow(a).dataset[k], y = keyRow(b).dataset[k];
                    const c = k === 'name' ? x.localeCompare(y) : parseFloat(x) - parseFloat(y);
                    return asc ? c : -c;
                });
                g.forEach(x => x.rows.forEach(r => body.appendChild(r)));
            }));
            const q = document.getElementById('alSearch');
            if (q) q.addEventListener('input', () => {
                const t = q.value.trim().toLowerCase();
                groups().forEach(g => { const show = !t || g.rows[0].dataset.name.includes(t); g.rows.forEach(r => r.style.display = show ? '' : 'none'); });
            });
            document.getElementById('alCsv').addEventListener('click', () => {
                const head = ['Associate ID', 'Name', 'Engagement', 'Date of joining', 'Period', 'Schedule start', 'Schedule end', 'Scheduled workdays', 'Days worked', 'Leave taken', 'Absent', 'Missing punch-out', 'Allocation index %', 'Late', 'Grace (W)', 'Exceptions'];
                const rows = [...body.rows].filter(r => r.style.display !== 'none').map(r => JSON.parse(r.dataset.csv));
                const csv = [head, ...rows].map(r => r.map(v => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(',')).join('\r\n');
                const a = document.createElement('a');
                a.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv' }));
                a.download = 'allocation_<?= $h($startMonth) ?>_to_<?= $h($endMonth) ?>.csv';
                a.click();
            });
        })();
    </script>
</body>

</html>
