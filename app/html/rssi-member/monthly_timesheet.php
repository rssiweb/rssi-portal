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

// Get filter values from GET parameters
$id = isset($_GET['get_aid']) && in_array($_GET['get_aid'], ['Active', 'Inactive'], true) && $role === 'Admin' ? $_GET['get_aid'] : 'Active';

$selectedTeachers = isset($_GET['teacher_id_viva']) ? array_values(array_filter(array_map('strval', (array)$_GET['teacher_id_viva']), fn($t) => preg_match('/^[A-Za-z0-9_-]{1,30}$/', $t))) : [];
if ($role !== 'Admin') $selectedTeachers = [];
?>
<?php
// $month = isset($_GET['get_month']) ? $_GET['get_month'] : date('Y-m');
$engagementFilter = isset($_GET['engagement']) && in_array($_GET['engagement'], ['Employee', 'Intern', 'Member', 'Volunteer'], true) ? $_GET['engagement'] : '';

// MODIFIED: Set month to empty if not provided
$month = isset($_GET['get_month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['get_month']) ? $_GET['get_month'] : '';

// Only process data if month is selected
if (!empty($month)) {
    // Calculate the start and end dates of the month

    // Calculate the start and end dates of the month
    $startDate = date("Y-m-01", strtotime($month));
    $endDate = date("Y-m-t", strtotime($month));

    // Construct the ID condition
    $idCondition = $id != null ? "AND m.filterstatus = '" . pg_escape_string($con, $id) . "'" : '';

    // Construct the teacher condition
    $teacherCondition = '';
    if (!empty($selectedTeachers)) {
        $escapedTeachers = array_map(function ($teacher) use ($con) {
            return pg_escape_string($con, $teacher);
        }, $selectedTeachers);
        $teacherList = implode("','", $escapedTeachers);
        $teacherCondition = "AND m.associatenumber IN ('$teacherList')";
    }

    // NEW: Construct the engagement condition
    $engagementCondition = '';
    if (!empty($engagementFilter)) {
        $engagementCondition = "AND m.engagement = '" . pg_escape_string($con, $engagementFilter) . "'";
    }

    $query = "
WITH date_range AS (
    SELECT generate_series('$startDate'::date, '$endDate'::date, '1 day'::interval)::date AS attendance_date
),

-- 1. Holidays and workday exceptions as simple sets
holiday_set AS (
    SELECT holiday_date, location
    FROM holidays
    WHERE is_flexi = false
),
workday_exc AS (
    SELECT exception_date, location_id
    FROM workday_exceptions
    WHERE is_workday = TRUE
),

-- Calendar: all dates in the month, minus holidays (unless overridden by workday_exc)
calendar AS (
    -- Every date in the month; holiday exclusion is done per-member in `base`
    SELECT d.attendance_date
    FROM date_range d
),

-- Total Sundays (hoisted out of the SELECT list)
total_sundays AS (
    SELECT COUNT(*) AS cnt
    FROM date_range
    WHERE EXTRACT(DOW FROM attendance_date) = 0
),

-- 2. Filtered members ONCE
members AS (
    SELECT
        m.associatenumber,
        m.filterstatus,
        m.fullname,
        m.engagement,
        m.position,
        m.phone,
        m.doj,
        m.effectivedate,
        m.depb,
        COALESCE(substring(m.class FROM '^[^-]+'), NULL) AS mode
    FROM rssimyaccount_members m
    WHERE m.grade <> 'D'
      AND DATE_TRUNC('month', m.doj) <= DATE_TRUNC('month', '$startDate'::date)
      AND (
            m.filterstatus = 'Active'
            OR (m.filterstatus = 'Inactive'
                AND DATE_TRUNC('month', m.effectivedate)::date
                    >= DATE_TRUNC('month', TO_DATE('$month','YYYY-MM'))::date)
          )
      $engagementCondition
      " . ($role !== 'Admin' ? "AND m.associatenumber = '$associatenumber'" : "") . "
),

-- 3. Schedule: one row per (associate, workday) = latest schedule as of month end.
--    dow is computed once here so joins are plain integer equality.
sched_current AS (
    SELECT DISTINCT ON (s.associate_number, s.workday)
        s.associate_number,
        s.workday,
        CASE s.workday
            WHEN 'Mon' THEN 1 WHEN 'Tue' THEN 2 WHEN 'Wed' THEN 3
            WHEN 'Thu' THEN 4 WHEN 'Fri' THEN 5 WHEN 'Sat' THEN 6
            WHEN 'Sun' THEN 0
        END AS dow,
        s.start_date,
        s.end_date,
        s.reporting_time,
        s.exit_time
    FROM associate_schedule_v2 s
    WHERE s.start_date <= '$endDate'::date
      AND (s.end_date IS NULL OR s.end_date >= '$startDate'::date)
    ORDER BY s.associate_number, s.workday, s.start_date DESC
),

-- 4. Workdays per member (replaces employee_workdays + others_workdays)
member_workdays AS (
    SELECT
        m.associatenumber,
        COUNT(c.attendance_date) AS workdays
    FROM members m
    JOIN calendar c
      ON c.attendance_date BETWEEN
            GREATEST(DATE_TRUNC('month', c.attendance_date), m.doj)
        AND LEAST(
                CASE WHEN DATE_TRUNC('month', c.attendance_date) = DATE_TRUNC('month', CURRENT_DATE)
                     THEN CURRENT_DATE
                     ELSE (DATE_TRUNC('month', c.attendance_date) + INTERVAL '1 month - 1 day')::date
                END,
                COALESCE(m.effectivedate,
                         (DATE_TRUNC('month', c.attendance_date) + INTERVAL '1 month - 1 day')::date)
            )
    JOIN sched_current sc
      ON sc.associate_number = m.associatenumber
     AND sc.dow = EXTRACT(DOW FROM c.attendance_date)::int
     AND sc.start_date <= c.attendance_date
     AND (sc.end_date IS NULL OR sc.end_date >= c.attendance_date)
    WHERE
        -- Not a holiday for this member's location
        NOT EXISTS (
            SELECT 1
            FROM holiday_set h
            WHERE h.holiday_date = c.attendance_date
              AND (
                  h.location IS NULL
                  OR h.location = m.depb
              )
        )
        -- OR the date is force-enabled by a workday exception for this member's location
        OR EXISTS (
            SELECT 1
            FROM workday_exc w
            WHERE w.exception_date = c.attendance_date
              AND (
                  w.location_id IS NULL
                  OR w.location_id = m.depb
              )
        )
    GROUP BY m.associatenumber
),

-- 5. Current schedule string per member
current_schedule_str AS (
    SELECT
        associate_number,
        STRING_AGG(
            workday, ', '
            ORDER BY CASE workday
                WHEN 'Mon' THEN 1 WHEN 'Tue' THEN 2 WHEN 'Wed' THEN 3
                WHEN 'Thu' THEN 4 WHEN 'Fri' THEN 5 WHEN 'Sat' THEN 6 WHEN 'Sun' THEN 7
            END
        ) AS current_schedule
    FROM sched_current
    GROUP BY associate_number
),

-- 6. Holiday dates string per member
holiday_dates AS (
    SELECT
        m.associatenumber,
        STRING_AGG(h.holiday_date::text, ', ') AS holiday_dates
    FROM holidays h
    JOIN members m
      ON h.holiday_date BETWEEN GREATEST(m.doj, '$startDate'::date)
                            AND LEAST(COALESCE(m.effectivedate, '$endDate'::date), '$endDate'::date)
     AND (
         h.location IS NULL          -- global holiday
         OR h.location = m.depb      -- location-specific holiday
     )
    WHERE h.is_flexi = false
    GROUP BY m.associatenumber
),

-- 7. Punch in/out aggregated ONCE per (user, day) – no status split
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

-- 8. Exceptions aggregated ONCE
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

-- 9. Leaves aggregated ONCE
leave_agg AS (
    SELECT
        l.applicantid,
        d.attendance_date,
        MAX(CASE WHEN l.halfday = 0 THEN 1 ELSE 0 END) AS has_full_leave,
        SUM(CASE WHEN l.halfday = 1 THEN 1 ELSE 0 END) AS halfday_count
    FROM leavedb_leavedb l
    JOIN date_range d
      ON d.attendance_date BETWEEN l.fromdate AND l.todate
    WHERE l.status = 'Approved'
    GROUP BY l.applicantid, d.attendance_date
),

-- 10. Base grid: member × calendar
base AS (
    SELECT
        m.associatenumber, m.filterstatus, m.fullname, m.engagement, m.position,
        m.phone, m.mode, m.effectivedate, m.doj, m.depb,
        c.attendance_date,
        p.punch_in, p.punch_out,
        sc.reporting_time, sc.exit_time,
        ee.missed_entry_time, ee.late_entry_time,
        xe.exit_time AS exc_exit_time,
        COALESCE(la.has_full_leave, 0) AS has_full_leave,
        COALESCE(la.halfday_count, 0)  AS halfday_count
    FROM members m
    CROSS JOIN calendar c
    LEFT JOIN punch_agg p
           ON p.user_id = m.associatenumber
          AND p.punch_date = c.attendance_date
    LEFT JOIN sched_current sc
           ON sc.associate_number = m.associatenumber
          AND sc.dow = EXTRACT(DOW FROM c.attendance_date)::int
          AND sc.start_date <= c.attendance_date
          AND (sc.end_date IS NULL OR sc.end_date >= c.attendance_date)
    LEFT JOIN entry_exc ee
           ON ee.submitted_by = m.associatenumber
          AND ee.exc_date = c.attendance_date
    LEFT JOIN exit_exc xe
           ON xe.submitted_by = m.associatenumber
          AND xe.exc_date = c.attendance_date
    LEFT JOIN leave_agg la
           ON la.applicantid = m.associatenumber
          AND la.attendance_date = c.attendance_date
    WHERE (
        -- Not a holiday for this member's location
        NOT EXISTS (
            SELECT 1
            FROM holiday_set h
            WHERE h.holiday_date = c.attendance_date
              AND (
                  h.location IS NULL
                  OR h.location = m.depb
              )
        )
        -- OR the date is force-enabled by a workday exception for this member's location
        OR EXISTS (
            SELECT 1
            FROM workday_exc w
            WHERE w.exception_date = c.attendance_date
              AND (
                  w.location_id IS NULL
                  OR w.location_id = m.depb
              )
        )
    )
),

-- 11. Apply CASE logic once
final AS (
    SELECT
        b.*,
        COALESCE(b.missed_entry_time, b.punch_in)  AS eff_punch_in,
        COALESCE(b.exc_exit_time,     b.punch_out) AS eff_punch_out,

        CASE
            WHEN b.punch_in IS NOT NULL THEN 'P'
            WHEN b.doj > b.attendance_date THEN NULL
            ELSE 'A'
        END AS attendance_status,

        CASE
            WHEN b.has_full_leave = 1 THEN 'Leave'
            WHEN b.halfday_count >= 2 THEN 'Leave'
            WHEN b.halfday_count = 1  THEN 'HF'
            WHEN b.late_entry_time IS NOT NULL THEN
                CASE
                    WHEN b.punch_in IS NOT NULL
                     AND b.punch_in::time <= b.late_entry_time::time THEN 'Exc.'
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

        CASE
            WHEN b.exc_exit_time IS NOT NULL THEN 'Exc.'
            WHEN b.punch_out IS NOT NULL
             AND b.exit_time IS NOT NULL
             AND b.punch_out::time < b.exit_time
             AND b.halfday_count = 0 THEN 'EE'
            ELSE NULL
        END AS exit_status,

        CASE
            WHEN b.missed_entry_time IS NOT NULL THEN
                CASE WHEN b.reporting_time IS NULL THEN 'Exc.NA' ELSE 'Exc.' END
            ELSE NULL
        END AS exception_status
    FROM base b
)

SELECT
    f.associatenumber,
    f.fullname,
    f.engagement,
    f.position,
    f.phone,
    cs.current_schedule,
    CASE
        WHEN f.engagement = 'Employee' THEN COALESCE(mw.workdays, 0)
        WHEN f.engagement = 'Member'   THEN 0
        ELSE COALESCE(mw.workdays, 0)
    END AS work_schedule,
    hd.holiday_dates,
    (SELECT cnt FROM total_sundays) AS total_sundays,
    COUNT(*) FILTER (WHERE f.eff_punch_in IS NOT NULL AND f.eff_punch_out IS NOT NULL) AS days_worked,
    COUNT(*) FILTER (WHERE f.late_status = 'L') AS late_count,
    STRING_AGG(f.attendance_date::text, ', ') FILTER (WHERE f.late_status = 'L') AS late_dates,
    COUNT(*) FILTER (WHERE f.late_status = 'W') AS warning_count,
    STRING_AGG(f.attendance_date::text, ', ') FILTER (WHERE f.late_status = 'W') AS warning_dates,
    COUNT(*) FILTER (WHERE f.late_status = 'Leave') AS leave_count,
    STRING_AGG(f.attendance_date::text, ', ') FILTER (WHERE f.late_status = 'Leave') AS leave_dates,
    COUNT(*) FILTER (WHERE f.late_status = 'HF') AS halfday_count,
    STRING_AGG(f.attendance_date::text, ', ') FILTER (WHERE f.late_status = 'HF') AS halfday_dates,
    COUNT(*) FILTER (
        WHERE f.exception_status IN ('Exc.', 'Exc.NA')
           OR f.exit_status = 'Exc.'
           OR f.late_status IN ('Exc.', 'Exc.L')
    ) AS exception_count,
    STRING_AGG(f.attendance_date::text, ', ') FILTER (
        WHERE f.exception_status IN ('Exc.', 'Exc.NA')
           OR f.exit_status = 'Exc.'
           OR f.late_status IN ('Exc.', 'Exc.L')
    ) AS exception_dates
FROM final f
LEFT JOIN current_schedule_str cs ON cs.associate_number = f.associatenumber
LEFT JOIN member_workdays      mw ON mw.associatenumber = f.associatenumber
LEFT JOIN holiday_dates        hd ON hd.associatenumber = f.associatenumber
GROUP BY
    f.associatenumber,
    f.fullname,
    f.engagement,
    f.position,
    f.phone,
    cs.current_schedule,
    mw.workdays,
    hd.holiday_dates
ORDER BY f.associatenumber;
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
    // Set empty data when no month is selected
    $attendanceData = [];
    $uniqueAssociateNumbers = [];
    $associateNumberCount = 0;
}

// ---------- Rows for the page and the downloads ----------
$attendanceData = $attendanceData ?: [];
$days = function ($list) { if (!$list) return []; $d = array_values(array_unique(array_map(fn($x) => (int)date('j', strtotime($x)), explode(', ', $list)))); sort($d); return $d; };
$rows = [];
foreach ($attendanceData as $r) {
    $half = (int)$r['halfday_count'];
    $worked = (float)$r['days_worked'] - $half / 2;
    $leave = (int)$r['leave_count'] + $half / 2;
    $sched = (int)$r['work_schedule'];
    $rows[] = [
        'id' => $r['associatenumber'], 'name' => $r['fullname'], 'position' => $r['position'], 'engagement' => $r['engagement'], 'phone' => $r['phone'],
        'schedule' => $r['current_schedule'] ?: 'Default', 'sched' => $sched, 'worked' => $worked, 'leave' => $leave,
        'late' => (int)$r['late_count'], 'grace' => (int)$r['warning_count'], 'exc' => (int)$r['exception_count'],
        'd_leave' => $days($r['leave_dates']), 'd_half' => $days($r['halfday_dates']), 'd_late' => $days($r['late_dates']),
        'd_grace' => $days($r['warning_dates']), 'd_exc' => $days($r['exception_dates']), 'd_hol' => $days($r['holiday_dates']),
        'short' => ($worked + $leave) < $sched, 'off' => ($worked + $leave) != $sched,
    ];
}
$monthLabel = $month ? date('F Y', strtotime($month . '-01')) : '';
$st = ['people' => count($rows), 'short' => count(array_filter($rows, fn($r) => $r['short'])), 'late' => array_sum(array_column($rows, 'late')),
    'leave' => array_sum(array_column($rows, 'leave')), 'exc' => array_sum(array_column($rows, 'exc'))];
$picked = [];
if ($selectedTeachers) foreach (pg_fetch_all(pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])", ['{' . implode(',', $selectedTeachers) . '}'])) ?: [] as $t) $picked[$t['associatenumber']] = $t['fullname'];
$waMsg = "You have been marked as a timesheet defaulter in the system due to one or more of the following reasons:\n\n1) Missed punch-in or punch-out.\n2) Leave taken but not applied.\n\n"
    . "Please check your timesheet and ensure the following:\n- Any missed entry/exit, late entry, or early exit is updated.\n- Any leave taken is applied appropriately.\n\n"
    . "Failure to make these adjustments may result in system-enforced leave as per the leave policy.";
$wa = fn($r) => 'https://api.whatsapp.com/send?phone=91' . rawurlencode((string)$r['phone']) . '&text=' . rawurlencode("Dear {$r['name']} ({$r['id']}),\n\n$waMsg\n\n--RSSI\n\n**This is a system generated message.");
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.');
$chips = fn($list, $cls = '') => $list ? '<span class="mt-days ' . $cls . '">' . implode(', ', $list) . '</span>' : '<span class="mt-none">–</span>';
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
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?php if ($role == 'Admin'): ?>
        <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
        <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <?php endif; ?>
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .mt-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .mt-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; padding: 14px; border-bottom: 1px solid var(--rm-line); }
        .mt-bar .form-label { font-size: .74rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 2px; }
        .mt-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-bottom: 1px solid var(--rm-line); }
        .mt-sub { font-size: .78rem; color: var(--rm-sub); }
        .mt-wrap { overflow: auto; max-height: calc(100vh - 230px); }
        table.mt-t { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .84rem; }
        table.mt-t th { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 7px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; position: sticky; top: 0; z-index: 2; }
        table.mt-t thead tr.grp th { top: 0; text-align: center; color: #3c4b6b; background: #f1f4f9; border-left: 1px solid #fff; }
        table.mt-t thead tr.cols th { top: 29px; }
        table.mt-t td { padding: 9px 10px; border-bottom: 1px solid var(--rm-line); vertical-align: top; background: #fff; }
        table.mt-t td.num { text-align: center; font-variant-numeric: tabular-nums; }
        table.mt-t .sticky { position: sticky; left: 0; z-index: 1; box-shadow: 1px 0 0 var(--rm-line); }
        table.mt-t th.sticky { z-index: 3; }
        table.mt-t tr.short td { background: #fffbeb; }
        table.mt-t tr.short td.sticky { background: #fff6da; }
        .mt-days { display: inline-block; font-size: .78rem; line-height: 1.5; color: #344054; max-width: 180px; }
        .mt-days.bad { color: #b42318; } .mt-days.warn { color: #b45309; } .mt-days.hol { color: #6d28d9; }
        .mt-none { color: #c0c6d0; }
        .mt-flag { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #f59e0b; margin-left: 4px; vertical-align: 1px; }
        .mt-gap { color: #b45309; font-size: .74rem; }
        .mt-hint { padding: 40px 20px; text-align: center; color: var(--rm-sub); }
        .mt-hint i { font-size: 34px; display: block; color: #c4c8ce; margin-bottom: 6px; }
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
            <?php if ($month): ?>
                <div class="rm-stats mb-3">
                    <div class="rm-stat hl"><i class="bi bi-people"></i><div class="k"><?= $h($monthLabel) ?></div><div class="v"><?= $st['people'] ?></div><div class="n">associate<?= $st['people'] === 1 ? '' : 's' ?> in this timesheet</div></div>
                    <div class="rm-stat"><i class="bi bi-exclamation-circle"></i><div class="k">Short of schedule</div><div class="v" style="<?= $st['short'] ? 'color:#b45309' : '' ?>"><?= $st['short'] ?></div><div class="n">days worked + leave below scheduled days</div></div>
                    <div class="rm-stat"><i class="bi bi-clock-history"></i><div class="k">Late entries</div><div class="v"><?= $st['late'] ?></div><div class="n">across everyone</div></div>
                    <div class="rm-stat"><i class="bi bi-calendar-x"></i><div class="k">Leave taken</div><div class="v"><?= $fmt($st['leave']) ?></div><div class="n"><?= $st['exc'] ?> exception<?= $st['exc'] === 1 ? '' : 's' ?></div></div>
                </div>
            <?php endif; ?>

            <div class="mt-card">
                <form method="get" class="mt-bar">
                    <div><label class="form-label" for="get_month">Month</label><input type="month" class="form-control form-control-sm" id="get_month" name="get_month" value="<?= $h($month ?: date('Y-m')) ?>" max="<?= date('Y-m') ?>" required></div>
                    <div><label class="form-label" for="engagement">Engagement</label>
                        <select class="form-select form-select-sm" id="engagement" name="engagement"><option value="">All</option><?php foreach (['Employee', 'Intern', 'Member', 'Volunteer'] as $e): ?><option <?= $engagementFilter === $e ? 'selected' : '' ?>><?= $e ?></option><?php endforeach; ?></select></div>
                    <?php if ($role == 'Admin'): ?>
                        <div><label class="form-label" for="get_aid">Associates</label>
                            <select class="form-select form-select-sm" id="get_aid" name="get_aid"><option <?= $id === 'Active' ? 'selected' : '' ?>>Active</option><option <?= $id === 'Inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
                        <div style="min-width:280px;flex:1;max-width:460px"><label class="form-label" for="teacher_id_viva">Only these people <span class="fw-normal">(optional)</span></label>
                            <select class="form-select form-select-sm" id="teacher_id_viva" name="teacher_id_viva[]" multiple><?php foreach ($picked as $pid => $pn): ?><option value="<?= $h($pid) ?>" selected><?= $h($pn . ' - ' . $pid) ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                    <button class="btn btn-primary btn-sm"><i class="bi bi-search"></i> Show</button>
                </form>

                <?php if (!$month): ?>
                    <div class="mt-hint"><i class="bi bi-calendar3"></i>Choose a month and press <b>Show</b> to see the timesheet.</div>
                <?php elseif (!$rows): ?>
                    <div class="mt-hint"><i class="bi bi-inbox"></i>No attendance data for <?= $h($monthLabel) ?> with these filters.</div>
                <?php else: ?>
                    <div class="mt-tools">
                        <div class="input-group input-group-sm" style="max-width:260px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" class="form-control" id="find" placeholder="Find a name or ID"></div>
                        <label class="form-check form-check-inline mb-0 mt-sub"><input class="form-check-input" type="checkbox" id="onlyShort"> Only people short of schedule</label>
                        <span class="mt-sub" id="pickInfo"></span>
                        <div class="ms-auto d-flex gap-2">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-file-earmark-word"></i> Word</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item js-dl" data-f="docx" data-l="each">One page per associate</button></li>
                                    <li><button class="dropdown-item js-dl" data-f="docx" data-l="sum">Summary table (all on one sheet)</button></li>
                                </ul>
                            </div>
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-file-earmark-pdf"></i> PDF</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item js-dl" data-f="pdf" data-l="each">One page per associate</button></li>
                                    <li><button class="dropdown-item js-dl" data-f="pdf" data-l="sum">Summary table (all on one sheet)</button></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="mt-wrap">
                        <table class="mt-t" id="mtTable">
                            <thead>
                                <tr class="grp"><th class="sticky" colspan="2"></th><th colspan="3">Section A · Schedule</th><th colspan="4">Section B · Counts</th><th colspan="6">Section C · Dates (day of month)</th><th></th></tr>
                                <tr class="cols">
                                    <th class="sticky"><input type="checkbox" class="form-check-input" id="pickAll" title="Select all shown"></th>
                                    <th>Associate</th><th>Work schedule</th><th>Scheduled days</th><th>Days worked</th>
                                    <th>Leave</th><th>Late</th><th>Grace (W)</th><th>Exceptions</th>
                                    <th>Leave</th><th>Half day</th><th>Late</th><th>Grace (W)</th><th>Exception</th><th>Holiday</th><th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $i => $r): $gap = $r['sched'] - ($r['worked'] + $r['leave']); ?>
                                    <tr class="<?= $r['short'] ? 'short' : '' ?>" data-i="<?= $i ?>" data-find="<?= $h(strtolower($r['id'] . ' ' . $r['name'])) ?>">
                                        <td class="sticky"><input type="checkbox" class="form-check-input pick" value="<?= $i ?>"></td>
                                        <td style="min-width:190px"><b><?= $h($r['name']) ?></b><?= $r['short'] ? '<span class="mt-flag" title="Short of schedule"></span>' : '' ?><div class="mt-sub"><?= $h($r['id']) ?><?= $r['engagement'] ? ' · ' . $h($r['engagement']) : '' ?></div></td>
                                        <td class="mt-sub" style="min-width:120px"><?= $h($r['schedule']) ?></td>
                                        <td class="num"><?= (int)$r['sched'] ?></td>
                                        <td class="num"><b><?= $fmt($r['worked']) ?></b><?= $r['short'] ? '<div class="mt-gap">' . $fmt($gap) . ' short</div>' : '' ?></td>
                                        <td class="num"><?= $fmt($r['leave']) ?></td>
                                        <td class="num"><?= $r['late'] ?: '<span class="mt-none">0</span>' ?></td>
                                        <td class="num"><?= $r['grace'] ?: '<span class="mt-none">0</span>' ?></td>
                                        <td class="num"><?= $r['exc'] ?: '<span class="mt-none">0</span>' ?></td>
                                        <td><?= $chips($r['d_leave']) ?></td>
                                        <td><?= $chips($r['d_half']) ?></td>
                                        <td><?= $chips($r['d_late'], 'bad') ?></td>
                                        <td><?= $chips($r['d_grace'], 'warn') ?></td>
                                        <td><?= $chips($r['d_exc']) ?></td>
                                        <td><?= $chips($r['d_hol'], 'hol') ?></td>
                                        <td><?php if ($r['off'] && $r['phone']): ?><a class="btn btn-sm btn-light" href="<?= $h($wa($r)) ?>" target="_blank" title="Send a WhatsApp reminder to <?= $h($r['name']) ?>"><i class="bi bi-whatsapp text-success"></i></a><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="p-2 px-3 mt-sub d-flex flex-wrap gap-3"><span><span class="mt-flag"></span> short of schedule</span><span>Days worked and leave count a half day as ½.</span><span>Downloads include the people ticked, or everyone shown if no one is ticked.</span></div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($role == 'Admin'): ?><script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script><?php endif; ?>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            <?php if ($role == 'Admin'): ?>
            $('#teacher_id_viva').select2({
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results || d }), cache: true },
                placeholder: 'Everyone', allowClear: true, theme: 'bootstrap-5', width: '100%'
            });
            <?php endif; ?>
            const table = document.getElementById('mtTable');
            if (!table) return;
            const ROWS = <?= json_encode($rows) ?>, MONTH = <?= json_encode($monthLabel) ?>, YM = <?= json_encode($month) ?>;
            const trs = [...table.querySelectorAll('tbody tr')];
            const filter = () => {
                const q = document.getElementById('find').value.trim().toLowerCase(), only = document.getElementById('onlyShort').checked;
                trs.forEach(tr => tr.hidden = (q && !tr.dataset.find.includes(q)) || (only && !tr.classList.contains('short')));
                pickInfo();
            };
            const picked = () => trs.filter(tr => !tr.hidden && tr.querySelector('.pick').checked);
            const pickInfo = () => { const n = picked().length; document.getElementById('pickInfo').textContent = n ? `${n} selected for download` : ''; };
            document.getElementById('find').addEventListener('input', filter);
            document.getElementById('onlyShort').addEventListener('change', filter);
            document.getElementById('pickAll').addEventListener('change', e => { trs.forEach(tr => { if (!tr.hidden) tr.querySelector('.pick').checked = e.target.checked; }); pickInfo(); });
            table.addEventListener('change', e => { if (e.target.classList.contains('pick')) pickInfo(); });
            const chosen = () => { const p = picked(); return (p.length ? p : trs.filter(tr => !tr.hidden)).map(tr => ROWS[+tr.dataset.i]); };

            // ---------- shared document content ----------
            const n1 = v => String(Math.round(v * 10) / 10);
            const dl = l => l && l.length ? l.join(', ') : '–';
            const today = new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
            const SUM_HEAD = ['Associate no.', 'Name', 'Work schedule', 'Scheduled days', 'Days worked', 'Leave', 'Late', 'Grace (W)', 'Exceptions', 'Leave dates', 'Half day dates', 'Late dates', 'Grace (W) dates', 'Exception dates', 'Holidays'];
            const sumRow = r => [r.id, r.name, r.schedule, String(r.sched), n1(r.worked), n1(r.leave), String(r.late), String(r.grace), String(r.exc), dl(r.d_leave), dl(r.d_half), dl(r.d_late), dl(r.d_grace), dl(r.d_exc), dl(r.d_hol)];
            const details = r => [['Associate number', r.id], ['Name', r.name], ['Position', r.position || '–'], ['Engagement', r.engagement || '–'], ['Work schedule', r.schedule]];
            const counts = r => [['Scheduled workdays', String(r.sched)], ['Days worked', n1(r.worked)], ['Leave taken', n1(r.leave)], ['Late entries', String(r.late)], ['Grace entries (W)', String(r.grace)], ['Exceptions', String(r.exc)]];
            const dates = r => [['Leave', dl(r.d_leave)], ['Half day', dl(r.d_half)], ['Late', dl(r.d_late)], ['Grace entry (W)', dl(r.d_grace)], ['Exception', dl(r.d_exc)], ['Holiday', dl(r.d_hol)]];
            const gapText = r => r.short ? `Short of schedule by ${n1(r.sched - r.worked - r.leave)} day(s): days worked + leave are below the scheduled workdays.` : '';
            const fileBase = layout => `Timesheet_${YM}_${layout === 'each' ? 'associates' : 'summary'}`;
            let logo = null;
            const getLogo = () => logo ? Promise.resolve(logo) : fetch('../img/logo_bg.png').then(r => r.ok ? r.blob() : null).then(b => !b ? null : new Promise(ok => {
                const fr = new FileReader(); fr.onload = () => { const img = new Image(); img.onload = () => ok(logo = { url: fr.result, w: img.naturalWidth, h: img.naturalHeight, buf: null, blob: b }); img.onerror = () => ok(null); img.src = fr.result; }; fr.readAsDataURL(b);
            })).catch(() => null);
            const loadScript = src => new Promise((ok, no) => { if (document.querySelector(`script[src="${src}"]`)) return ok(); const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = no; document.head.appendChild(s); });
            const save = (blob, name) => { const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500); };

            // ---------- PDF ----------
            async function makePdf(list, layout) {
                await loadScript('https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js');
                await loadScript('https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.2/dist/jspdf.plugin.autotable.min.js');
                const lg = await getLogo();
                const { jsPDF } = window.jspdf;
                const land = layout === 'sum';
                const doc = new jsPDF({ orientation: land ? 'landscape' : 'portrait', unit: 'mm', format: 'a4' });
                const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), M = 14;
                const head = (title) => {
                    if (lg) { const h = 14, w = h * lg.w / lg.h; doc.addImage(lg.url, 'PNG', M, 10, w, h); }
                    doc.setFont('helvetica', 'bold'); doc.setFontSize(14); doc.setTextColor(20, 30, 60); doc.text(title, W - M, 16, { align: 'right' });
                    doc.setFont('helvetica', 'normal'); doc.setFontSize(9.5); doc.setTextColor(90); doc.text(MONTH, W - M, 21.5, { align: 'right' });
                    doc.setDrawColor(31, 59, 115); doc.setLineWidth(0.6); doc.line(M, 27, W - M, 27);
                };
                const foot = () => { doc.setFontSize(8); doc.setTextColor(130); doc.text(`Generated from the RSSI portal on ${today}`, M, H - 8); };
                const T = { theme: 'grid', styles: { font: 'helvetica', fontSize: 9, cellPadding: 2, lineColor: [207, 214, 226], lineWidth: 0.2, textColor: [30, 30, 30] }, headStyles: { fillColor: [235, 240, 249], textColor: [20, 30, 60], fontStyle: 'bold' }, margin: { left: M, right: M } };
                if (layout === 'sum') {
                    head('Monthly Timesheet – Summary');
                    doc.autoTable({ ...T, startY: 31, head: [SUM_HEAD], body: list.map(sumRow), styles: { ...T.styles, fontSize: 7.5, cellPadding: 1.6 }, headStyles: { ...T.headStyles, fontSize: 7.5 },
                        columnStyles: { 0: { cellWidth: 20 }, 1: { cellWidth: 30 }, 3: { halign: 'center' }, 4: { halign: 'center' }, 5: { halign: 'center' }, 6: { halign: 'center' }, 7: { halign: 'center' }, 8: { halign: 'center' } },
                        didDrawPage: d => { if (d.pageNumber > 1) head('Monthly Timesheet – Summary'); foot(); }, margin: { top: 31, left: M, right: M } });
                    let y = doc.lastAutoTable.finalY + 14;
                    if (y > H - 30) { doc.addPage(); head('Monthly Timesheet – Summary'); foot(); y = 50; }
                    sig(doc, y, W, M, ['Prepared by', 'Verified by (HR / Admin)', 'Approved by']);
                } else {
                    list.forEach((r, i) => {
                        if (i) doc.addPage();
                        head('Monthly Timesheet');
                        doc.autoTable({ ...T, startY: 32, body: details(r), columnStyles: { 0: { cellWidth: 50, fontStyle: 'bold', fillColor: [246, 248, 251] } } });
                        doc.setFont('helvetica', 'bold'); doc.setFontSize(10.5); doc.setTextColor(20, 30, 60); doc.text('Summary', M, doc.lastAutoTable.finalY + 8);
                        doc.autoTable({ ...T, startY: doc.lastAutoTable.finalY + 10, head: [counts(r).map(c => c[0])], body: [counts(r).map(c => c[1])], styles: { ...T.styles, halign: 'center', fontSize: 10 }, headStyles: { ...T.headStyles, halign: 'center', fontSize: 8.5 } });
                        let y = doc.lastAutoTable.finalY;
                        if (r.short) { doc.setFont('helvetica', 'italic'); doc.setFontSize(9); doc.setTextColor(180, 83, 9); doc.text(gapText(r), M, y + 6); y += 4; }
                        doc.setFont('helvetica', 'bold'); doc.setFontSize(10.5); doc.setTextColor(20, 30, 60); doc.text('Dates (day of the month)', M, y + 9);
                        doc.autoTable({ ...T, startY: y + 11, head: [['Type', 'Dates']], body: dates(r), columnStyles: { 0: { cellWidth: 50, fontStyle: 'bold' } } });
                        sig(doc, Math.max(doc.lastAutoTable.finalY + 22, H - 52), W, M, ['Associate', 'Reporting manager', 'HR / Admin']);
                        foot();
                    });
                }
                save(doc.output('blob'), fileBase(layout) + '.pdf');
            }
            function sig(doc, y, W, M, labels) {
                const w = (W - 2 * M - 20) / labels.length;
                doc.setDrawColor(120); doc.setLineWidth(0.3); doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(60);
                labels.forEach((l, i) => { const x = M + i * (w + 10); doc.line(x, y, x + w, y); doc.text(l, x, y + 5); doc.text('Date:', x, y + 11); });
            }

            // ---------- Word (.docx) ----------
            async function makeDocx(list, layout) {
                await loadScript('https://cdn.jsdelivr.net/npm/docx@8.5.0/build/index.umd.js');
                const lg = await getLogo();
                const D = window.docx;
                const { Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, AlignmentType, BorderStyle, ImageRun, ShadingType, PageOrientation, PageBreak, Footer } = D;
                const land = layout === 'sum';
                const B = { style: BorderStyle.SINGLE, size: 4, color: 'CFD6E2' };
                const borders = { top: B, bottom: B, left: B, right: B, insideHorizontal: B, insideVertical: B };
                const txt = (t, o = {}) => new TextRun({ text: String(t ?? ''), font: 'Arial', size: o.size || 19, bold: !!o.bold, color: o.color, italics: !!o.italics });
                const cell = (t, o = {}) => new TableCell({ children: [new Paragraph({ children: [txt(t, o)], alignment: o.center ? AlignmentType.CENTER : AlignmentType.LEFT })], shading: o.fill ? { type: ShadingType.CLEAR, color: 'auto', fill: o.fill } : undefined,
                    margins: { top: 60, bottom: 60, left: 100, right: 100 }, width: o.w ? { size: o.w, type: WidthType.PERCENTAGE } : undefined });
                const table = (rows, o = {}) => new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders, rows: rows.map((r, ri) => new TableRow({ tableHeader: o.head && ri === 0, children: r.map((c, ci) => cell(c, { bold: (o.head && ri === 0) || (o.keyCol && ci === 0), fill: (o.head && ri === 0) ? 'EBF0F9' : (o.keyCol && ci === 0 ? 'F6F8FB' : undefined), size: o.size, center: o.center && ci > (o.keyCol ? 0 : -1), w: o.widths ? o.widths[ci] : undefined })) })) });
                const logoBuf = lg ? await lg.blob.arrayBuffer() : null;
                const header = title => [
                    new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: { top: { style: BorderStyle.NONE }, left: { style: BorderStyle.NONE }, right: { style: BorderStyle.NONE }, insideVertical: { style: BorderStyle.NONE }, insideHorizontal: { style: BorderStyle.NONE }, bottom: { style: BorderStyle.SINGLE, size: 12, color: '1F3B73' } },
                        rows: [new TableRow({ children: [
                            new TableCell({ children: [new Paragraph({ children: logoBuf ? [new ImageRun({ data: logoBuf, transformation: { width: Math.round(52 * lg.w / lg.h), height: 52 } })] : [txt('RSSI', { bold: true, size: 32 })] })], width: { size: 50, type: WidthType.PERCENTAGE } }),
                            new TableCell({ children: [new Paragraph({ alignment: AlignmentType.RIGHT, children: [txt(title, { bold: true, size: 28, color: '14203C' })] }), new Paragraph({ alignment: AlignmentType.RIGHT, children: [txt(MONTH, { size: 19, color: '5A5A5A' })] })], width: { size: 50, type: WidthType.PERCENTAGE } })] })] }),
                    new Paragraph({ text: '' })];
                const h2 = t => new Paragraph({ spacing: { before: 200, after: 80 }, children: [txt(t, { bold: true, size: 21, color: '14203C' })] });
                const sigs = labels => new Table({ width: { size: 100, type: WidthType.PERCENTAGE }, borders: { top: { style: BorderStyle.NONE }, bottom: { style: BorderStyle.NONE }, left: { style: BorderStyle.NONE }, right: { style: BorderStyle.NONE }, insideHorizontal: { style: BorderStyle.NONE }, insideVertical: { style: BorderStyle.NONE } },
                    rows: [new TableRow({ children: labels.map(l => new TableCell({ margins: { left: 120, right: 120 }, children: [new Paragraph({ text: '' }), new Paragraph({ text: '' }), new Paragraph({ border: { top: { style: BorderStyle.SINGLE, size: 6, color: '777777', space: 4 } }, children: [txt(l, { size: 18 })] }), new Paragraph({ children: [txt('Date:', { size: 18, color: '555555' })] })] })) })] });
                const footer = new Footer({ children: [new Paragraph({ children: [txt(`Generated from the RSSI portal on ${today}`, { size: 15, color: '888888' })] })] });
                let children = [];
                if (layout === 'sum') {
                    children = [...header('Monthly Timesheet – Summary'), table([SUM_HEAD, ...list.map(sumRow)], { head: true, size: 15 }), new Paragraph({ text: '' }), new Paragraph({ text: '' }), sigs(['Prepared by', 'Verified by (HR / Admin)', 'Approved by'])];
                } else {
                    list.forEach((r, i) => {
                        children.push(...header('Monthly Timesheet'), table(details(r), { keyCol: true, widths: [32, 68] }), h2('Summary'),
                            table([counts(r).map(c => c[0]), counts(r).map(c => c[1])], { head: true, center: true, size: 18 }));
                        if (r.short) children.push(new Paragraph({ spacing: { before: 100 }, children: [txt(gapText(r), { italics: true, size: 18, color: 'B45309' })] }));
                        children.push(h2('Dates (day of the month)'), table([['Type', 'Dates'], ...dates(r)], { head: true, keyCol: true, widths: [32, 68] }), new Paragraph({ text: '' }), new Paragraph({ text: '' }), sigs(['Associate', 'Reporting manager', 'HR / Admin']));
                        if (i < list.length - 1) children.push(new Paragraph({ children: [new PageBreak()] }));
                    });
                }
                const doc = new Document({ creator: 'RSSI portal', title: 'Monthly Timesheet ' + MONTH, sections: [{ properties: { page: { size: land ? { orientation: PageOrientation.LANDSCAPE, width: 11906, height: 16838 } : { width: 11906, height: 16838 }, margin: { top: 800, bottom: 800, left: 850, right: 850 } } }, footers: { default: footer }, children }] });
                save(await Packer.toBlob(doc), fileBase(layout) + '.docx');
            }

            document.querySelectorAll('.js-dl').forEach(b => b.addEventListener('click', async () => {
                const list = chosen();
                if (!list.length) { alert('No one to include. Clear the search or tick some people.'); return; }
                const btn = b.closest('.dropdown').querySelector('.dropdown-toggle'), old = btn.innerHTML;
                btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Preparing…';
                try { await (b.dataset.f === 'pdf' ? makePdf(list, b.dataset.l) : makeDocx(list, b.dataset.l)); }
                catch (e) { console.error(e); alert('Could not make the file. Please check your internet connection and try again.'); }
                btn.disabled = false; btn.innerHTML = old;
            }));
        })();
    </script>
</body>

</html>
