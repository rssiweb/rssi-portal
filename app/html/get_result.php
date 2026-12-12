<?php
require_once __DIR__ . '/../bootstrap.php';
include(__DIR__ . "/../util/login_util.php");

// Security: Multiple checks (currently disabled)
function isAllowedAccess()
{
    $valid_api_key = 'YOUR_SECRET_API_KEY';
    $provided_api_key = $_GET['api_key'] ?? '';

    $allowed_origins = [
        'http://localhost:8082',
        'https://login.rssi.in',
        'https://rssi.in',
        'https://www.rssi.in'
    ];
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    $allowed_domains = ['localhost', 'login.rssi.in', 'rssi.in', 'www.rssi.in'];
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $is_allowed_referer = false;

    foreach ($allowed_domains as $domain) {
        if (strpos($referer, $domain) !== false) {
            $is_allowed_referer = true;
            break;
        }
    }

    return ($provided_api_key === $valid_api_key)
        || in_array($origin, $allowed_origins)
        || $is_allowed_referer;
}

// if (!isAllowedAccess()) {
//     http_response_code(403);
//     echo '<div class="alert alert-danger text-center">
//             <h4>Access Denied</h4>
//             <p>Please use the official student result portal to access your results.</p>
//             <p><a href="https://rssi.in/result-portal" class="btn btn-primary">Go to Result Portal</a></p>
//           </div>';
//     exit;
// }

/* ------------------------------------------------------------------
 * Helper functions
 * ------------------------------------------------------------------ */

/**
 * Location (office_locations.id) of the student, taken from the preferred
 * branch on the student record. Returns null when the student is not found
 * or has no branch set.
 */
function getStudentLocation($con, $student_id)
{
    $res = pg_query_params(
        $con,
        "SELECT preferredbranch FROM rssimyprofile_student WHERE student_id = $1",
        [$student_id]
    );
    if (!$res || pg_num_rows($res) === 0) {
        return null;
    }
    $branch = pg_fetch_assoc($res)['preferredbranch'] ?? null;
    return ($branch !== null && $branch !== '' && (int)$branch > 0) ? (int)$branch : null;
}

/**
 * Publication entry that applies to a student:
 *  1. the entry scheduled for the student's own location, if there is one;
 *  2. otherwise the entry scheduled for All Locations (location_id IS NULL).
 * When the student's location is unknown, only the All Locations entry applies.
 */
function getPublicationRow($con, $exam_type, $academic_year, $location_id = null)
{
    $res = pg_query_params(
        $con,
        "SELECT publish_date, fee_check_enabled, fee_check_month, location_id
         FROM result_publication_dates
         WHERE exam_type = $1
           AND academic_year = $2
           AND (location_id = $3::int OR location_id IS NULL)
         ORDER BY (location_id IS NULL) ASC
         LIMIT 1",
        [$exam_type, $academic_year, $location_id]
    );
    return ($res && pg_num_rows($res) > 0) ? pg_fetch_assoc($res) : null;
}

function getStudentInfoForDate($con, $studentId, $targetDate)
{
    // Same rule as the monthly fee collection sheet: the plan comes from the
    // history table only (type, class AND location). No fallback to the master
    // record, so a month without an active plan contributes no fee.
    $query = "SELECT category_type, class, location_id
              FROM student_category_history
              WHERE student_id = $1
                AND is_valid = true
                AND (
                    (effective_from <= $2::date
                        AND (effective_until >= $2::date OR effective_until IS NULL))
                    OR
                    (TO_CHAR(effective_from, 'YYYY-MM') = TO_CHAR($2::date, 'YYYY-MM'))
                )
              ORDER BY effective_from DESC, created_at DESC
              LIMIT 1";

    $result = pg_query_params($con, $query, [$studentId, $targetDate]);
    if ($result && ($row = pg_fetch_assoc($result))) {
        return $row;
    }

    return ['category_type' => null, 'class' => null, 'location_id' => null];
}

function fetchTotal($con, $sql, $params)
{
    $r = pg_query_params($con, $sql, $params);
    if (!$r) {
        return 0.0;
    }
    $row = pg_fetch_assoc($r);
    return (float)($row['total'] ?? 0);
}

/**
 * Total outstanding fee (cumulative from April of the academic year
 * up to and including the check month).
 *
 * $feeCheckMonth      : optional 'Y-m-d' (1st of month). The check never goes
 *                       beyond this month, but never later than the month the
 *                       original logic would have used (current month for active
 *                       students, last attended month for inactive students).
 * $countLaterPayments : when true, payments recorded under ANY month after the
 *                       check month (till March of the academic year) are
 *                       credited against the dues up to the check month.
 */
function getStudentFeeDueStatus($con, $student_id, $feeCheckMonth = null, $countLaterPayments = true)
{
    $res = pg_query_params(
        $con,
        "SELECT filterstatus, doa, class FROM rssimyprofile_student WHERE student_id = $1",
        [$student_id]
    );

    if (!$res || pg_num_rows($res) === 0) {
        return 0; // Student not found
    }

    $student     = pg_fetch_assoc($res);
    $doa         = $student['doa'];
    $is_inactive = ($student['filterstatus'] === 'Inactive');

    if ($is_inactive) {
        // Inactive: use the last attended month
        $att = pg_query_params(
            $con,
            "SELECT MAX(punch_in) AS last_attended_date FROM attendance WHERE user_id = $1",
            [$student_id]
        );
        $attRow = $att ? pg_fetch_assoc($att) : [];
        $lastAttendanceDate = $attRow['last_attended_date'] ?? null;

        if (!$lastAttendanceDate) {
            $lastAttendanceDate = $doa;
        }

        // If last attendance is on the 1st, shift to the previous month
        if (date('d', strtotime($lastAttendanceDate)) == '01') {
            $lastAttendanceDate = date('Y-m-t', strtotime($lastAttendanceDate . ' -1 month'));
        }

        $current_month = date('m', strtotime($lastAttendanceDate));
        $current_year  = date('Y', strtotime($lastAttendanceDate));
    } else {
        // Active: current month
        $current_month = date('m');
        $current_year  = date('Y');
    }

    // Admin-controlled cutoff: never check beyond this month
    if (
        $feeCheckMonth !== null
        && strtotime($feeCheckMonth) < strtotime("$current_year-$current_month-01")
    ) {
        $current_month = date('m', strtotime($feeCheckMonth));
        $current_year  = date('Y', strtotime($feeCheckMonth));
    }

    $cm = (int)$current_month;
    $cy = (int)$current_year;

    // Student not admitted yet in the check month -> nothing can be due
    if ($doa) {
        $doaTs = strtotime($doa);
        if (strtotime("$cy-$cm-01") < strtotime(date('Y-m-01', $doaTs))) {
            return 0;
        }
        $doaMonth = (int)date('m', $doaTs);
        $doaYear  = (int)date('Y', $doaTs);
    } else {
        $doaMonth = 0;
        $doaYear  = 0;
    }

    // Academic-year aware list of months: April -> check month
    $monthsToProcess = [];
    if ($cm >= 4) {
        for ($m = 4; $m <= $cm; $m++) {
            $monthsToProcess[] = [$cy, $m];
        }
    } else {
        for ($m = 4; $m <= 12; $m++) {
            $monthsToProcess[] = [$cy - 1, $m];
        }
        for ($m = 1; $m <= $cm; $m++) {
            $monthsToProcess[] = [$cy, $m];
        }
    }

    $totalDue = 0.0;

    foreach ($monthsToProcess as [$loopYear, $m]) {

        // Skip months before admission
        if ($doaYear && ($loopYear < $doaYear || ($loopYear == $doaYear && $m < $doaMonth))) {
            continue;
        }

        $loopMonthName = date('F', mktime(0, 0, 0, $m, 1));
        $loopMonthDate = sprintf('%04d-%02d-01', $loopYear, $m);

        // Student type, class and location for that month (from the active plan)
        $info            = getStudentInfoForDate($con, $student_id, $loopMonthDate);
        $loopStudentType = $info['category_type'];
        $loopClass       = $info['class'];
        $loopLocationId  = ($info['location_id'] !== null && $info['location_id'] !== '')
            ? (int)$info['location_id']
            : null;

        // No active plan for this month -> no base fee (matches the collection sheet)
        if ($loopStudentType === null || $loopClass === null) {
            continue;
        }

        // Admission fee applies in April or in the admission month
        $includeAdmission = ($m == 4) || ($loopYear == $doaYear && $m == $doaMonth);

        // Base fees
        $baseFee = fetchTotal(
            $con,
            "SELECT COALESCE(SUM(fs.amount), 0) AS total
             FROM fee_structure fs
             JOIN fee_categories fc ON fs.category_id = fc.id
             WHERE fs.class = $1
               AND fs.student_type = $2
               AND fs.location_id IS NOT DISTINCT FROM $5::int
               AND $3::date BETWEEN fs.effective_from AND COALESCE(fs.effective_until, '9999-12-31')
               AND (fc.category_name <> 'Admission Fee' OR $4::boolean)",
            [$loopClass, $loopStudentType, $loopMonthDate, $includeAdmission ? 'true' : 'false', $loopLocationId]
        );

        // Student specific fees
        $ssfFee = fetchTotal(
            $con,
            "SELECT COALESCE(SUM(amount), 0) AS total
             FROM student_specific_fees
             WHERE student_id = $1
               AND $2::date BETWEEN effective_from AND COALESCE(effective_until, '9999-12-31')",
            [$student_id, $loopMonthDate]
        );

        // Concessions
        $concession = fetchTotal(
            $con,
            "SELECT COALESCE(SUM(concession_amount), 0) AS total
             FROM student_concessions
             WHERE student_id = $1
               AND $2::date BETWEEN effective_from AND COALESCE(effective_until, '9999-12-31')",
            [$student_id, $loopMonthDate]
        );

        // Payments (core fees only)
        $paid = fetchTotal(
            $con,
            "SELECT COALESCE(SUM(p.amount), 0) AS total
             FROM fee_payments p
             JOIN fee_categories fc ON p.category_id = fc.id
             WHERE p.student_id = $1
               AND p.month = $2
               AND p.academic_year = $3
               AND fc.category_name IN ('Admission Fee', 'Monthly Fee')",
            [$student_id, $loopMonthName, (string)$loopYear]
        );

        $totalDue += ($baseFee + $ssfFee - $concession) - $paid;
    }

    // Payments recorded under ANY month after the cutoff (till March of the
    // academic year) are credited against the dues up to the cutoff.
    if ($countLaterPayments && $totalDue > 0) {
        $ayStartYear = ($cm >= 4) ? $cy : $cy - 1;
        $laterPaid   = 0.0;

        // Start from the month after the cutoff
        $y = $cy;
        $m = $cm + 1;
        if ($m > 12) {
            $m = 1;
            $y++;
        }

        // Walk until March of the academic year (stop when we reach next April)
        while (!($y == $ayStartYear + 1 && $m == 4)) {

            $laterPaid += fetchTotal(
                $con,
                "SELECT COALESCE(SUM(p.amount), 0) AS total
                 FROM fee_payments p
                 JOIN fee_categories fc ON p.category_id = fc.id
                 WHERE p.student_id = $1
                   AND p.month = $2
                   AND p.academic_year = $3
                   AND fc.category_name IN ('Admission Fee', 'Monthly Fee')",
                [$student_id, date('F', mktime(0, 0, 0, $m, 1)), (string)$y]
            );

            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        $totalDue -= $laterPaid;
    }

    return $totalDue;
}

/* ------------------------------------------------------------------
 * Request handling
 * ------------------------------------------------------------------ */

$student_id    = trim($_GET['student_id'] ?? '');
$exam_type     = trim($_GET['exam_type'] ?? '');
$academic_year = trim($_GET['academic_year'] ?? '');

$student_exists   = false;
$no_records_found = false;
$result_published = false;

if (isset($_GET['student_id'], $_GET['exam_type'], $_GET['academic_year'])) {

    // Basic input validation
    if (
        $student_id === '' || strlen($student_id) > 50
        || !in_array($exam_type, ['First Term', 'Half Yearly', 'Annual'], true)
        || !preg_match('/^\d{4}-\d{4}$/', $academic_year)
    ) {
        echo '<div class="alert alert-warning text-center">
                <h4>No Result Found</h4>
                <p>Please check your Student ID, Exam Type, and Academic Year</p>
              </div>';
        exit;
    }

    // Location of this student (decides which publication entry applies)
    $student_location = getStudentLocation($con, $student_id);

    // Is the result published for the student's location?
    $publication      = getPublicationRow($con, $exam_type, $academic_year, $student_location);
    $result_published = $publication && time() >= strtotime($publication['publish_date']);

    if (!$result_published) {
        echo '<div class="alert alert-info text-center">
                <i class="glyphicon glyphicon-time"></i>
                <h4>Result Not Published Yet</h4>
                <p>The result for ' . htmlspecialchars($exam_type) . ' exam of academic year ' . htmlspecialchars($academic_year) . ' has not been published yet.</p>
                <p>Please check back later or contact your school administration.</p>
              </div>';
        exit;
    }

    // Fee due check (controlled from the publication entry)
    if ($publication['fee_check_enabled'] === 't') {
        $cutoff     = $publication['fee_check_month'] ?: null;
        $due_amount = getStudentFeeDueStatus($con, $student_id, $cutoff);

        if ($due_amount > 0) {
            $cutoffLabel = $cutoff ? date('F Y', strtotime($cutoff)) : date('F Y');
            echo '<div class="alert alert-warning text-center">
                    <i class="glyphicon glyphicon-exclamation-sign"></i>
                    <h4>Fee Due Detected</h4>
                    <p>We cannot display your result as there is an outstanding fee amount of
                       <strong>₹' . number_format($due_amount, 2) . '</strong> up to ' . htmlspecialchars($cutoffLabel) . '.</p>
                    <p>Please contact the Centre In-charge to clear your dues and access your result.</p>
                  </div>';
            exit;
        }
    }

    // Fetch student details
    $student_result = pg_query_params(
        $con,
        "SELECT * FROM rssimyprofile_student WHERE student_id = $1",
        [$student_id]
    );

    if ($student_result && pg_num_rows($student_result) > 0) {
        $student_details = pg_fetch_assoc($student_result);
        $student_exists  = true;

        // Fetch exam details and marks.
        // Attendance status for the written / viva dates follows the same rules
        // as the attendance summary report.
        $marks_query = "
        SELECT 
            exam_marks_data.exam_id, 
            ROUND(exam_marks_data.viva_marks) AS viva_marks, 
            ROUND(exam_marks_data.written_marks) AS written_marks, 
            exams.subject, 
            exams.full_marks_written, 
            exams.full_marks_viva, 
            exams.exam_date_written, 
            exams.exam_date_viva, 
            student.doa,
            att.written_attendance_status,
            att.viva_attendance_status
        FROM exam_marks_data
        JOIN exams ON exam_marks_data.exam_id = exams.exam_id
        JOIN rssimyprofile_student student ON exam_marks_data.student_id = student.student_id
        LEFT JOIN LATERAL (
            SELECT
                MAX(s.status) FILTER (WHERE d.kind = 'W') AS written_attendance_status,
                MAX(s.status) FILTER (WHERE d.kind = 'V') AS viva_attendance_status
            FROM (VALUES
                    ('W', exams.exam_date_written::date),
                    ('V', exams.exam_date_viva::date)
                 ) AS d(kind, dt)
            CROSS JOIN LATERAL (
                SELECT CASE
                    -- No date, or before admission: no status
                    WHEN d.dt IS NULL OR d.dt < student.doa THEN NULL

                    -- Present: any punch-in on that day
                    WHEN EXISTS (
                        SELECT 1 FROM attendance a
                        WHERE TRIM(a.user_id::text) = TRIM(student.student_id::text)
                          AND a.punch_in::date = d.dt
                    ) THEN 'P'

                    -- Holiday at the student's location
                    WHEN EXISTS (
                        SELECT 1 FROM holidays h
                        JOIN office_locations ol ON ol.id = h.location
                        WHERE h.holiday_date = d.dt
                          AND ol.id::text = student.preferredbranch::text
                    ) THEN NULL

                    -- Student-specific class-day exception
                    WHEN EXISTS (
                        SELECT 1 FROM student_class_days_exceptions e
                        JOIN student_exception_mapping m ON e.exception_id = m.exception_id
                        WHERE m.student_id = student.student_id
                          AND e.exception_date = d.dt
                    ) THEN NULL

                    -- Re-examination scheduled: never absent
                    WHEN EXISTS (
                        SELECT 1 FROM reexamination r
                        WHERE r.student_id = exam_marks_data.student_id
                          AND r.date = d.dt
                    ) THEN NULL

                    -- Scheduled class day (category + location + weekday),
                    -- not in the future / not today before class start
                    WHEN EXISTS (
                        SELECT 1 FROM student_class_days cw
                        JOIN office_locations ol ON ol.id = cw.location
                        WHERE cw.category = student.category
                          AND ol.id::text = student.preferredbranch::text
                          AND cw.effective_from <= d.dt
                          AND (cw.effective_to IS NULL OR cw.effective_to >= d.dt)
                          AND LOWER(cw.class_days) LIKE '%' ||
                              (ARRAY['sun','mon','tue','wed','thu','fri','sat'])[EXTRACT(DOW FROM d.dt)::int + 1]
                              || '%'
                          AND (
                              d.dt < CURRENT_DATE
                              OR (d.dt = CURRENT_DATE AND CURRENT_TIME >= cw.class_start_time)
                          )
                    ) THEN 'A'

                    ELSE NULL
                END AS status
            ) s
        ) att ON true
        WHERE exam_marks_data.student_id = $1 
          AND exams.exam_type = $2 
          AND exams.academic_year = $3";
        $marks_result = pg_query_params($con, $marks_query, [$student_id, $exam_type, $academic_year]);

        if ($marks_result && pg_num_rows($marks_result) > 0) {
            $marks_data = [];
            while ($row = pg_fetch_assoc($marks_result)) {
                $marks_data[] = $row;
            }

            $subject_sequence     = ['Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Sulekh+Imla', 'Art & Craft'];
            $ordered_marks_data   = [];
            $total_full_marks     = 0;
            $total_obtained_marks = 0;

            foreach ($subject_sequence as $subject) {
                foreach ($marks_data as $key => $data) {
                    if ($data['subject'] === $subject) {
                        $ordered_marks_data[] = $data;
                        $total_full_marks     += $data['full_marks_written'] + $data['full_marks_viva'];
                        $total_obtained_marks += $data['written_marks'] + $data['viva_marks'];
                        unset($marks_data[$key]);
                    }
                }
            }

            // Subjects not in the defined sequence
            foreach ($marks_data as $data) {
                $ordered_marks_data[] = $data;
                $total_full_marks     += $data['full_marks_written'] + $data['full_marks_viva'];
                $total_obtained_marks += $data['written_marks'] + $data['viva_marks'];
            }
        } else {
            $no_records_found = true;
        }
    }
}

// Class and category for the exam
$class_category_data = false;
if ($student_id !== '' && $exam_type !== '' && $academic_year !== '') {
    $class_category_result = pg_query_params(
        $con,
        "SELECT emd.class, emd.category
         FROM exam_marks_data emd
         INNER JOIN exams e ON emd.exam_id = e.exam_id
         WHERE emd.student_id = $1
           AND e.exam_type = $2
           AND e.academic_year = $3
         LIMIT 1",
        [$student_id, $exam_type, $academic_year]
    );
    $class_category_data = $class_category_result ? pg_fetch_assoc($class_category_result) : false;
}
$class_category_data = $class_category_data ?: ['class' => '', 'category' => ''];

// Percentage and grade
if (isset($total_obtained_marks, $total_full_marks) && $total_full_marks > 0) {
    $percentage          = ($total_obtained_marks / $total_full_marks) * 100;
    $formattedPercentage = number_format($percentage, 2);

    // Latest exam date (written and viva)
    $written_date = null;
    $viva_date    = null;

    foreach ($ordered_marks_data as $row) {
        if (!empty($row['exam_date_written']) && $row['exam_date_written'] !== '0000-00-00') {
            $written_date = $row['exam_date_written'];
        }
        if (!empty($row['exam_date_viva']) && $row['exam_date_viva'] !== '0000-00-00') {
            $viva_date = $row['exam_date_viva'];
        }
    }

    $latest_exam_date = max($written_date, $viva_date);

    // Grade rule applicable on the latest exam date
    $rule_id = null;
    $rule_result = pg_query_params(
        $con,
        "SELECT rule_id
         FROM grade_rules
         WHERE valid_from <= $1
           AND (valid_to IS NULL OR valid_to >= $1)
         ORDER BY valid_from DESC
         LIMIT 1",
        [$latest_exam_date]
    );
    if ($rule_result && pg_num_rows($rule_result) > 0) {
        $rule_id = pg_fetch_assoc($rule_result)['rule_id'];
    }

    $grade            = "N/A";
    $gradeDescription = "No grading rule applied";
    $failMax          = 0;

    if ($rule_id !== null) {
        $grade_result = pg_query_params(
            $con,
            "SELECT grade, description
             FROM grade_rule_details
             WHERE rule_id = $1
               AND $2 BETWEEN min_percentage AND max_percentage
             LIMIT 1",
            [$rule_id, $percentage]
        );

        if ($grade_result && pg_num_rows($grade_result) > 0) {
            $grade_row        = pg_fetch_assoc($grade_result);
            $grade            = $grade_row['grade'];
            $gradeDescription = $grade_row['description'];
        } else {
            $grade            = "N/A";
            $gradeDescription = "Grade not defined";
        }

        // Fail cutoff
        $fail_result = pg_query_params(
            $con,
            "SELECT max_percentage
             FROM grade_rule_details
             WHERE rule_id = $1
               AND LOWER(description) = 'fail'",
            [$rule_id]
        );
        if ($fail_result) {
            while ($row = pg_fetch_assoc($fail_result)) {
                if ($row['max_percentage'] > $failMax) {
                    $failMax = $row['max_percentage'];
                }
            }
        }
    }

    $passOrFail = ($percentage > $failMax) ? 'Pass' : 'Fail';
}

// Output the result HTML
?>
<?php if ($student_exists && !$no_records_found && isset($marks_result) && isset($ordered_marks_data, $percentage)): ?>
    <div class="result-card">
        <!-- Student Information -->
        <div class="panel panel-info">
            <div class="panel-heading">
                <h4 class="panel-title">Student Information</h4>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-3"><strong>Student ID:</strong> <?php echo htmlspecialchars($student_details['student_id']); ?></div>
                    <div class="col-md-3"><strong>Student Name:</strong> <?php echo htmlspecialchars($student_details['studentname']); ?></div>
                    <div class="col-md-3"><strong>Class:</strong> <?php echo htmlspecialchars($class_category_data['category'] . '/' . $class_category_data['class']); ?></div>
                    <div class="col-md-3"><strong>Exam:</strong> <?php echo htmlspecialchars($exam_type); ?> <?php echo htmlspecialchars($academic_year); ?></div>
                </div>
            </div>
        </div>

        <!-- Marks Table -->
        <div class="panel panel-default">
            <div class="panel-heading">
                <h4 class="panel-title">Subject-wise Marks</h4>
            </div>
            <div class="panel-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr class="bg-primary text-white">
                                <th>Subject</th>
                                <th>Full Marks</th>
                                <th>Written Marks</th>
                                <th>Viva Marks</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $grandFullMarks    = 0;
                            $grandWrittenMarks = 0;
                            $grandVivaMarks    = 0;
                            $grandTotalMarks   = 0;

                            foreach ($ordered_marks_data as $row):
                                $written_marks = ($row['written_attendance_status'] == 'A') ? 'A' : $row['written_marks'];
                                $viva_marks    = ($row['viva_attendance_status'] == 'A') ? 'A' : $row['viva_marks'];

                                // Calculate total marks
                                if ($row['written_attendance_status'] == 'A' && $row['viva_attendance_status'] != 'A') {
                                    $total_marks = $row['viva_marks'];
                                } elseif ($row['viva_attendance_status'] == 'A' && $row['written_attendance_status'] != 'A') {
                                    $total_marks = $row['written_marks'];
                                } elseif ($row['written_attendance_status'] != 'A' && $row['viva_attendance_status'] != 'A') {
                                    $total_marks = $row['written_marks'] + $row['viva_marks'];
                                } else {
                                    $total_marks = 0;
                                }

                                $subjectFullMarks = $row['full_marks_written'] + $row['full_marks_viva'];

                                $grandFullMarks += $subjectFullMarks;
                                if ($written_marks !== 'A') $grandWrittenMarks += $written_marks;
                                if ($viva_marks !== 'A') $grandVivaMarks += $viva_marks;
                                $grandTotalMarks += $total_marks;
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['subject']); ?></strong></td>
                                    <td><?php echo $subjectFullMarks; ?></td>
                                    <td><?php echo $written_marks; ?></td>
                                    <td><?php echo $viva_marks; ?></td>
                                    <td><?php echo $total_marks; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="bg-warning">
                                <td><strong>Grand Total</strong></td>
                                <td><strong><?php echo $grandFullMarks; ?></strong></td>
                                <td><strong><?php echo $grandWrittenMarks; ?></strong></td>
                                <td><strong><?php echo $grandVivaMarks; ?></strong></td>
                                <td><strong><?php echo $grandTotalMarks; ?></strong></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <!-- Result Summary -->
        <div class="panel panel-success">
            <div class="panel-heading">
                <h4 class="panel-title">Result Summary</h4>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-3">
                        <strong>Marks Obtained:</strong><br>
                        <?php echo $total_obtained_marks; ?>/<?php echo $total_full_marks; ?>
                    </div>
                    <div class="col-md-3">
                        <strong>Percentage:</strong><br>
                        <?php echo $formattedPercentage; ?>%
                    </div>
                    <div class="col-md-3">
                        <strong>Grade:</strong><br>
                        <?php echo htmlspecialchars($grade . ' - ' . $gradeDescription); ?>
                    </div>
                    <div class="col-md-3">
                        <strong>Result:</strong><br>
                        <span class="label label-<?php echo $passOrFail == 'Pass' ? 'success' : 'danger'; ?>">
                            <?php echo $passOrFail; ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="alert alert-warning text-center">
        <i class="glyphicon glyphicon-warning-sign"></i>
        <h4>No Result Found</h4>
        <p>Please check your Student ID, Exam Type, and Academic Year</p>
    </div>
<?php endif; ?>