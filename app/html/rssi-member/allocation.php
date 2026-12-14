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

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.0/jquery.min.js"></script>

    <!-- Include Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <!-- Include Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

    <script>
        $(document).ready(function() {
            // Initialize Select2 for associate numbers
            $('#teacher_id_viva').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return {
                            q: params.term
                        };
                    },
                    processResults: function(data) {
                        return {
                            results: data.results
                        };
                    },
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Select associate(s)',
                multiple: true,
                width: '100%'
            });

            // Prepopulate selected values from GET
            <?php if (!empty($_GET['teacher_id_viva'])): ?>
                var selectedTeachers = <?php echo json_encode($_GET['teacher_id_viva']); ?>;
                var teacherData = <?php echo json_encode($teachers); ?>;

                // Add selected options
                $.each(teacherData, function(index, teacher) {
                    var option = new Option(teacher.associatenumber + ' - ' + teacher.fullname, teacher.associatenumber, true, true);
                    $('#teacher_id_viva').append(option).trigger('change');
                });
            <?php endif; ?>
        });
    </script>

    <style>
        .blink-text {
            color: red;
            animation: blinkAnimation 1s infinite;
        }

        @keyframes blinkAnimation {

            0%,
            50% {
                opacity: 0;
            }

            100% {
                opacity: 1;
            }
        }

        .status-indicator {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 10px;
        }

        .status-indicator.yellow {
            background-color: #FFBF00;
        }

        .status-indicator.green {
            background-color: #28a745;
        }

        .status-indicator.red {
            background-color: #dc3545;
        }

        .send-link {
            color: #888;
            text-decoration: none;
            font-weight: normal;
            cursor: pointer;
            opacity: 0.6;
            transition: opacity 0.3s;
        }

        .send-link:hover {
            color: #555;
            opacity: 1;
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
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">

                <!-- Reports -->
                <div class="col-12">
                    <div class="card">

                        <div class="card-body">
                            <br>
                            <div class="row">
                                <div class="col-md-8 mb-3">
                                    <?php if ($showData && !empty($attendanceData)): ?>
                                        Record count:&nbsp;<?php echo $associateNumberCount ?>
                                    <?php endif; ?>
                                </div>
                                <form action="" method="GET" class="row g-2 align-items-center" id="search_form">
                                    <div class="row">
                                        <?php if ($role == 'Admin') { ?>
                                            <!-- Engagement Dropdown -->
                                            <div class="col-md-3 col-lg-2">
                                                <div class="form-group">
                                                    <select name="engagement" id="engagement" class="form-select">
                                                        <option value="">All Engagements</option>
                                                        <option value="Employee" <?php echo (isset($_GET['engagement']) && $_GET['engagement'] == 'Employee') ? 'selected' : ''; ?>>Employee</option>
                                                        <option value="Intern" <?php echo (isset($_GET['engagement']) && $_GET['engagement'] == 'Intern') ? 'selected' : ''; ?>>Intern</option>
                                                        <option value="Member" <?php echo (isset($_GET['engagement']) && $_GET['engagement'] == 'Member') ? 'selected' : ''; ?>>Member</option>
                                                        <option value="Volunteer" <?php echo (isset($_GET['engagement']) && $_GET['engagement'] == 'Volunteer') ? 'selected' : ''; ?>>Volunteer</option>
                                                    </select>
                                                    <small class="form-text text-muted">Engagement Type</small>
                                                </div>
                                            </div>

                                            <!-- Teacher ID Select2 Dropdown -->
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <select class="form-select" id="teacher_id_viva" name="teacher_id_viva[]" multiple="multiple">
                                                        <!-- Leave empty; Select2 will load options dynamically -->
                                                    </select>
                                                    <small class="form-text text-muted">Associate ID</small>
                                                </div>
                                            </div>
                                        <?php } ?>

                                        <!-- Start Month Input - Empty by default -->
                                        <div class="col-12 col-sm-2">
                                            <div class="form-group">
                                                <input type="month" name="start_month" id="start_month" class="form-control"
                                                    value="<?php echo isset($_GET['start_month']) ? htmlspecialchars($_GET['start_month']) : ''; ?>">
                                                <small class="form-text text-muted">Start Month</small>
                                            </div>
                                        </div>

                                        <!-- End Month Input - Empty by default -->
                                        <div class="col-12 col-sm-2">
                                            <div class="form-group">
                                                <input type="month" name="end_month" id="end_month" class="form-control"
                                                    value="<?php echo isset($_GET['end_month']) ? htmlspecialchars($_GET['end_month']) : ''; ?>">
                                                <small class="form-text text-muted">End Month</small>
                                            </div>
                                        </div>

                                        <!-- 4-month breakdown -->
                                        <div class="col-12 col-sm-2">
                                            <div class="form-check mt-2">
                                                <input class="form-check-input" type="checkbox" name="breakdown" id="breakdown" value="1" <?php echo $breakdown ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="breakdown">4-month breakdown</label>
                                            </div>
                                            <small class="form-text text-muted">Apr-Jul, Aug-Nov, Dec-Mar</small>
                                        </div>

                                        <!-- Submit Button -->
                                        <div class="col-12 col-sm-2">
                                            <button type="submit" name="search_by_id" id="search_by_id" class="btn btn-success" style="outline: none;">
                                                <i class="bi bi-search"></i> <span id="button_text">Search</span>
                                            </button>
                                            <!-- </div> -->

                                            <?php if ($role == 'Admin'): ?>
                                                <!-- <div class="col-12 col-sm-2"> -->
                                                <a href="<?php echo $_SERVER['PHP_SELF']; ?>" class="btn btn-secondary" style="outline: none;">
                                                    <i class="bi bi-arrow-counterclockwise"></i> Clear
                                                </a>
                                        </div>
                                    <?php endif; ?>
                                    </div>
                                </form>

                                <?php if ($showData && !empty($attendanceData)): ?>
                                    <div class="row align-items-center mt-3">
                                        <div class="col-6">
                                            <?php
                                            $startDateTime = DateTime::createFromFormat('Y-m', $startMonth);
                                            $endDateTime = DateTime::createFromFormat('Y-m', $endMonth);
                                            if ($startDateTime !== false && $endDateTime !== false):
                                            ?>
                                                You are viewing data for
                                                <span class="blink-text">
                                                    <?= $startDateTime->format('M Y') ?> to <?= $endDateTime->format('M Y') ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <div class="table-responsive mt-5 mb-3">
                                    <?php if (empty($startMonth) || empty($endMonth)): ?>
                                        <div class="alert alert-info mt-3">
                                            <h5><i class="bi bi-calendar-event"></i> Select Date Range</h5>
                                            <p>Please select both <strong>Start Month</strong> and <strong>End Month</strong> from the dropdowns above and click <strong>"Search"</strong> to view the timesheet data.</p>
                                        </div>
                                    <?php elseif ($showData && empty($attendanceData)): ?>
                                        <div class="alert alert-warning mt-3">
                                            <i class="bi bi-exclamation-triangle"></i> No timesheet data found for the selected date range.
                                        </div>
                                    <?php else: ?>
                                        <table class="table table-bordered">
                                            <thead>
                                                <tr>
                                                    <td></td>
                                                    <td></td>
                                                    <td></td>
                                                    <?php if ($breakdown): ?><td></td><?php endif; ?>
                                                    <th colspan="2">Allocation Period</th>
                                                    <th colspan="7">Section A</th>
                                                    <th colspan="3">Section B</th>
                                                </tr>
                                                <tr>
                                                    <th>Associate Number</th>
                                                    <th>Full Name</th>
                                                    <th>Date of Join</th>
                                                    <?php if ($breakdown): ?><th>Period</th><?php endif; ?>
                                                    <th>Start Date</th>
                                                    <th>End Date</th>
                                                    <th>Scheduled Workdays</th>
                                                    <th>Days Worked</th>
                                                    <th>Leave Taken</th>
                                                    <th>Absent</th>
                                                    <th>Missing Punch-Out</th>
                                                    <th colspan="2">Allocation Index</th>
                                                    <th>Late Count</th>
                                                    <th>Grace entry (W) Count</th>
                                                    <th>Exception Count</th>
                                                </tr>

                                            </thead>
                                            <tbody>
                                                <?php
                                                $fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.');
                                                $fmtDate = fn($d) => !empty($d) ? date('d/m/Y', strtotime($d)) : '';

                                                // Label of a 4-month period, clipped to the selected range (e.g. "Apr-Jul 2025", "Dec 2025-Mar 2026")
                                                $periodLabel = function ($bucketStart) use ($startDate, $endDate) {
                                                    $from = max($bucketStart, $startDate);
                                                    $to   = min(date('Y-m-t', strtotime($bucketStart . ' +3 months')), $endDate);
                                                    if (date('Y-m', strtotime($from)) === date('Y-m', strtotime($to))) {
                                                        return date('M Y', strtotime($from)); // single month
                                                    }
                                                    return date('Y', strtotime($from)) === date('Y', strtotime($to))
                                                        ? date('M', strtotime($from)) . '-' . date('M Y', strtotime($to))
                                                        : date('M Y', strtotime($from)) . '-' . date('M Y', strtotime($to));
                                                };

                                                $renderRow = function ($row, $period = null, $isTotal = false) use ($fmt, $fmtDate, $breakdown) {
                                                    $scheduled  = (float)$row['work_schedule'];
                                                    // Allocation Index = days worked / scheduled workdays
                                                    $percentage = $scheduled > 0 ? ((float)$row['days_worked'] / $scheduled) * 100 : 0;
                                                    $cls = $isTotal ? ' class="fw-bold table-light"' : '';
                                                    echo "<tr$cls>";
                                                    echo '<td>' . htmlspecialchars($row['associatenumber']) . '</td>';
                                                    echo '<td>' . htmlspecialchars($row['fullname']) . '</td>';
                                                    echo '<td>' . $fmtDate($row['doj']) . '</td>';
                                                    if ($breakdown) echo '<td class="text-nowrap">' . htmlspecialchars($period ?? '') . '</td>';
                                                    echo '<td>' . $fmtDate($row['schedule_start_date']) . '</td>';
                                                    echo '<td>' . $fmtDate($row['schedule_end_date']) . '</td>';
                                                    echo '<td>' . (int)$row['work_schedule'] . '</td>';
                                                    echo '<td>' . $fmt($row['days_worked']) . '</td>';
                                                    echo '<td>' . $fmt($row['leave_taken']) . '</td>';
                                                    echo '<td>' . $fmt($row['absent_count']) . '</td>';
                                                    echo '<td>' . (int)$row['missing_punch_out'] . '</td>';
                                                    echo '<td>' . number_format($percentage, 2) . '%</td>';
                                                    echo '<td><meter value="' . round($percentage, 2) . '" min="0" max="100"></meter></td>';
                                                    echo '<td>' . (int)$row['late_count'] . '</td>';
                                                    echo '<td>' . (int)$row['warning_count'] . '</td>';
                                                    echo '<td>' . (int)$row['exception_count'] . '</td>';
                                                    echo '</tr>';
                                                };

                                                if (!$breakdown) {
                                                    foreach ($attendanceData as $row) $renderRow($row);
                                                } else {
                                                    // group period rows per associate, then add a total row for the whole range
                                                    $byAssociate = [];
                                                    foreach ($attendanceData as $row) $byAssociate[$row['associatenumber']][] = $row;

                                                    $sumKeys = ['work_schedule', 'days_worked', 'leave_taken', 'absent_count', 'missing_punch_out', 'late_count', 'warning_count', 'exception_count'];
                                                    foreach ($byAssociate as $rows) {
                                                        $total = $rows[0];
                                                        foreach ($sumKeys as $k) $total[$k] = 0;
                                                        $starts = $ends = [];
                                                        foreach ($rows as $row) {
                                                            $renderRow($row, $periodLabel($row['bucket_start']));
                                                            foreach ($sumKeys as $k) $total[$k] += (float)$row[$k];
                                                            if (!empty($row['schedule_start_date'])) $starts[] = $row['schedule_start_date'];
                                                            if (!empty($row['schedule_end_date']))   $ends[]   = $row['schedule_end_date'];
                                                        }
                                                        if (count($rows) > 1) {
                                                            $total['schedule_start_date'] = $starts ? min($starts) : null;
                                                            $total['schedule_end_date']   = $ends ? max($ends) : null;
                                                            $renderRow($total, 'Total', true);
                                                        }
                                                    }
                                                }
                                                ?>
                                            </tbody>
                                        </table>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i
            class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4"
        crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        const today = new Date();
        const maxMonth = today.toISOString().slice(0, 7);

        const startMonthInput = document.getElementById('start_month');
        const endMonthInput = document.getElementById('end_month');

        // Set the max attribute for both inputs
        if (startMonthInput) {
            startMonthInput.setAttribute('max', maxMonth);
        }
        if (endMonthInput) {
            endMonthInput.setAttribute('max', maxMonth);
        }

        // Initialize min/max attributes if values are pre-selected
        if (startMonthInput && startMonthInput.value) {
            endMonthInput.setAttribute('min', startMonthInput.value);
        }

        if (endMonthInput && endMonthInput.value) {
            startMonthInput.setAttribute('max', endMonthInput.value);
        }

        // Update the min and max attributes based on selected start_month
        if (startMonthInput) {
            startMonthInput.addEventListener('change', function() {
                const selectedStartMonth = this.value;
                endMonthInput.setAttribute('min', selectedStartMonth);
            });
        }

        // Update the min and max attributes based on selected end_month
        if (endMonthInput) {
            endMonthInput.addEventListener('change', function() {
                const selectedEndMonth = this.value;
                startMonthInput.setAttribute('max', selectedEndMonth);
            });
        }
    </script>
    <script>
        const searchForm = document.getElementById('search_form');
        const searchButton = document.getElementById('search_by_id');
        const buttonText = document.getElementById('button_text');

        if (searchForm) {
            searchForm.addEventListener('submit', function() {
                // Change the button text to "Loading..."
                buttonText.textContent = 'Loading...';
                // Disable the button to prevent multiple submissions
                searchButton.setAttribute('disabled', true);
            });
        }
    </script>
</body>

</html>