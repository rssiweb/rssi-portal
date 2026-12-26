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

/* ------------------------------------------------------------------
 * Helper functions
 * ------------------------------------------------------------------ */

/** HTML-escape a value for output. */
function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Format a date as d/m/Y, or '' when empty/invalid. */
function fmtDate($date)
{
    if (empty($date)) {
        return '';
    }
    $ts = strtotime($date);
    return $ts ? date('d/m/Y', $ts) : '';
}

/** 1 -> 1st, 2 -> 2nd, 3 -> 3rd, 11 -> 11th ... */
function addOrdinalSuffix($number)
{
    $number = (int)$number;
    if (!in_array($number % 100, [11, 12, 13], true)) {
        switch ($number % 10) {
            case 1:
                return $number . 'st';
            case 2:
                return $number . 'nd';
            case 3:
                return $number . 'rd';
        }
    }
    return $number . 'th';
}

/**
 * Assign ranks to students already sorted by total_marks DESC.
 * Students with equal marks share a rank; the next rank skips the tied positions
 * (e.g. 1, 2, 2, 4).
 */
function calculateRanksWithTies(array $students)
{
    $ranked        = [];
    $position      = 0;
    $currentRank   = 0;
    $previousMarks = null;

    foreach ($students as $student) {
        $position++;
        $marks = (float)$student['total_marks'];

        if ($previousMarks === null || $marks !== $previousMarks) {
            $currentRank = $position;
        }

        $student['rank'] = $currentRank;
        $previousMarks   = $marks;
        $ranked[]        = $student;
    }

    return $ranked;
}

/** Find a student's rank inside a ranked list. Returns int or null. */
function findRank(array $ranked, $studentId)
{
    foreach ($ranked as $row) {
        if ((string)$row['student_id'] === (string)$studentId) {
            return (int)$row['rank'];
        }
    }
    return null;
}

/**
 * Location-wise class rank of a student for an exam type / academic year.
 * Only students of the same branch are compared (students without a branch
 * are compared with each other). Returns an int, or null when no rank
 * can be assigned.
 */
function getLocationRank($con, $studentId, $examType, $academicYear, $location)
{
    $baseParams = [$examType, $academicYear, $location];   // $1, $2, $3

    // 1) Exams that span more than one class (ranked together)
    $res = pg_query_params(
        $con,
        "SELECT emd.exam_id
         FROM exam_marks_data emd
         JOIN exams e ON emd.exam_id = e.exam_id
         WHERE e.exam_type = $1
           AND e.academic_year = $2
         GROUP BY emd.exam_id
         HAVING COUNT(DISTINCT emd.class) > 1",
        [$examType, $academicYear]
    );
    $groupedExamIds = $res ? array_column(pg_fetch_all($res) ?: [], 'exam_id') : [];

    if (!empty($groupedExamIds)) {
        $placeholders = [];
        foreach ($groupedExamIds as $i => $unused) {
            $placeholders[] = '$' . (count($baseParams) + $i + 1);
        }

        $res = pg_query_params(
            $con,
            "SELECT emd.student_id,
                    ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
             FROM exam_marks_data emd
             JOIN exams e ON emd.exam_id = e.exam_id
             JOIN rssimyprofile_student rs ON rs.student_id = emd.student_id
             WHERE e.exam_type = $1
               AND e.academic_year = $2
               AND rs.preferredbranch::text IS NOT DISTINCT FROM $3::text
               AND emd.exam_id IN (" . implode(',', $placeholders) . ")
             GROUP BY emd.student_id
             ORDER BY total_marks DESC",
            array_merge($baseParams, $groupedExamIds)
        );

        if ($res) {
            $rank = findRank(calculateRanksWithTies(pg_fetch_all($res) ?: []), $studentId);
            if ($rank !== null) {
                return $rank;
            }
        }
    }

    // 2) Rank within the student's own class
    $res = pg_query_params(
        $con,
        "SELECT emd.student_id,
                ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
         FROM exam_marks_data emd
         JOIN exams e ON emd.exam_id = e.exam_id
         JOIN rssimyprofile_student rs ON rs.student_id = emd.student_id
         WHERE e.exam_type = $1
           AND e.academic_year = $2
           AND rs.preferredbranch::text IS NOT DISTINCT FROM $3::text
           AND emd.class = (
               SELECT emd2.class
               FROM exam_marks_data emd2
               JOIN exams e2 ON emd2.exam_id = e2.exam_id
               WHERE emd2.student_id = $4
                 AND e2.exam_type = $1
                 AND e2.academic_year = $2
               ORDER BY emd2.id DESC
               LIMIT 1
           )
         GROUP BY emd.student_id
         ORDER BY total_marks DESC",
        array_merge($baseParams, [$studentId])
    );

    if ($res) {
        return findRank(calculateRanksWithTies(pg_fetch_all($res) ?: []), $studentId);
    }

    return null;
}

/** First grade range that contains the percentage, or null. */
function findGrade(array $ranges, $percentage)
{
    foreach ($ranges as $range) {
        if ($percentage >= (float)$range['min_percentage'] && $percentage <= (float)$range['max_percentage']) {
            return $range;
        }
    }
    return null;
}

/* ------------------------------------------------------------------
 * Request handling
 * ------------------------------------------------------------------ */

$student_id    = trim($_GET['student_id'] ?? '');
$exam_type     = trim($_GET['exam_type'] ?? '');
$academic_year = trim($_GET['academic_year'] ?? '');
$print         = (($_GET['print'] ?? 'False') === 'True');

// Print rank on the report card: 'yes' (default) or 'no'
$show_rank = (($_GET['show_rank'] ?? 'yes') === 'no') ? 'no' : 'yes';

$valid_exam_types = ['First Term', 'Half Yearly', 'Annual'];

$student_exists   = false;
$no_records_found = false;
$invalid_input    = false;
$student_details  = [];
$class_category_data = ['class' => '', 'category' => ''];
$branch_name      = '';
$ordered_marks_data = [];
$exam_percentages = array_fill_keys($valid_exam_types, 'N/A');
$grade_ranges     = [];
$rank             = null;
$average_attendance_percentage = 'N/A';
$first_attendance_date = null;
$end_date = null;

$is_search = isset($_GET['student_id'], $_GET['exam_type'], $_GET['academic_year']);

if ($is_search) {

    if (
        $student_id === ''
        || !in_array($exam_type, $valid_exam_types, true)
        || !preg_match('/^(\d{4})-(\d{4})$/', $academic_year, $m)
    ) {
        $invalid_input = true;
    } else {
        $start_year = (int)$m[1];

        // Term period used for the attendance percentage
        if ($exam_type === 'First Term') {
            $start_date = "$start_year-04-01";
            $end_date   = "$start_year-07-31";
        } elseif ($exam_type === 'Half Yearly') {
            $start_date = "$start_year-08-01";
            $end_date   = "$start_year-11-30";
        } else { // Annual
            $start_date = "$start_year-12-01";
            $end_date   = ($start_year + 1) . "-03-31";
        }
        $end_date = min($end_date, date('Y-m-d'));   // never beyond today

        // Student details
        $student_result = pg_query_params(
            $con,
            "SELECT * FROM rssimyprofile_student WHERE student_id = $1",
            [$student_id]
        );

        if ($student_result && pg_num_rows($student_result) > 0) {
            $student_details = pg_fetch_assoc($student_result);
            $student_exists  = true;

            // Branch name
            if (!empty($student_details['preferredbranch'])) {
                $bn = pg_query_params(
                    $con,
                    "SELECT name FROM office_locations WHERE id = $1",
                    [$student_details['preferredbranch']]
                );
                if ($bn && pg_num_rows($bn) > 0) {
                    $branch_name = pg_fetch_assoc($bn)['name'];
                    $branch_id   = $student_details['preferredbranch'];
                }
            }

            // Marks. Written / viva attendance status follows the same rules as the
            // attendance summary report (punch-in, location holidays, student
            // exceptions, class days per category + location, re-examination).
            $marks_result = pg_query_params(
                $con,
                "SELECT
                    exam_marks_data.exam_id,
                    ROUND(exam_marks_data.viva_marks)    AS viva_marks,
                    ROUND(exam_marks_data.written_marks) AS written_marks,
                    exams.subject,
                    exams.full_marks_written,
                    exams.full_marks_viva,
                    exams.exam_date_written,
                    exams.exam_date_viva,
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
                   AND exams.academic_year = $3",
                [$student_id, $exam_type, $academic_year]
            );

            if ($marks_result && pg_num_rows($marks_result) > 0) {
                $marks_data = pg_fetch_all($marks_result);

                // Order subjects: defined sequence first, then any others
                $subject_sequence = ['Bengali', 'Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Sulekh+Imla', 'Art & Craft'];
                foreach ($subject_sequence as $subject) {
                    foreach ($marks_data as $key => $data) {
                        if ($data['subject'] === $subject) {
                            $ordered_marks_data[] = $data;
                            unset($marks_data[$key]);
                        }
                    }
                }
                foreach ($marks_data as $data) {
                    $ordered_marks_data[] = $data;
                }

                $total_full_marks     = 0;
                $total_obtained_marks = 0;
                foreach ($ordered_marks_data as $data) {
                    $total_full_marks     += $data['full_marks_written'] + $data['full_marks_viva'];
                    $total_obtained_marks += $data['written_marks'] + $data['viva_marks'];
                }

                // Attendance for the term (same rules as the attendance summary report)
                $attendance_result = pg_query_params(
                    $con,
                    "WITH date_range AS (
                        SELECT generate_series($2::date, $3::date, '1 day')::date AS attendance_date
                     ),
                     stu AS (
                        SELECT student_id, category, doa, preferredbranch
                        FROM rssimyprofile_student
                        WHERE student_id = $1
                     ),
                     day_status AS (
                        SELECT
                            d.attendance_date,
                            CASE
                                WHEN EXISTS (
                                    SELECT 1 FROM attendance a
                                    WHERE TRIM(a.user_id::text) = TRIM(s.student_id::text)
                                      AND a.punch_in::date = d.attendance_date
                                ) THEN 'P'

                                WHEN EXISTS (
                                    SELECT 1 FROM holidays h
                                    JOIN office_locations ol ON ol.id = h.location
                                    WHERE h.holiday_date = d.attendance_date
                                      AND ol.id::text = s.preferredbranch::text
                                ) THEN NULL

                                WHEN EXISTS (
                                    SELECT 1 FROM student_class_days_exceptions e
                                    JOIN student_exception_mapping m ON e.exception_id = m.exception_id
                                    WHERE m.student_id = s.student_id
                                      AND e.exception_date = d.attendance_date
                                ) THEN NULL

                                WHEN EXISTS (
                                    SELECT 1 FROM student_class_days cw
                                    JOIN office_locations ol ON ol.id = cw.location
                                    WHERE cw.category = s.category
                                      AND ol.id::text = s.preferredbranch::text
                                      AND cw.effective_from <= d.attendance_date
                                      AND (cw.effective_to IS NULL OR cw.effective_to >= d.attendance_date)
                                      AND LOWER(cw.class_days) LIKE '%' ||
                                          (ARRAY['sun','mon','tue','wed','thu','fri','sat'])[EXTRACT(DOW FROM d.attendance_date)::int + 1]
                                          || '%'
                                      AND (
                                          d.attendance_date < CURRENT_DATE
                                          OR (d.attendance_date = CURRENT_DATE AND CURRENT_TIME >= cw.class_start_time)
                                      )
                                ) THEN 'A'

                                ELSE NULL
                            END AS attendance_status
                        FROM date_range d
                        CROSS JOIN stu s
                        WHERE d.attendance_date >= s.doa
                     )
                     SELECT
                        COUNT(*) FILTER (WHERE attendance_status IS NOT NULL) AS total_classes,
                        COUNT(*) FILTER (WHERE attendance_status = 'P')      AS attended_classes,
                        MIN(attendance_date) FILTER (WHERE attendance_status IS NOT NULL) AS first_attendance_date
                     FROM day_status",
                    [$student_id, $start_date, $end_date]
                );

                // Fallback for the label: later of term start and admission date
                $first_attendance_date = max($start_date, $student_details['doa'] ?? $start_date);

                if ($attendance_result && ($att = pg_fetch_assoc($attendance_result))) {
                    $total_classes = (int)$att['total_classes'];
                    if ($total_classes > 0) {
                        $average_attendance_percentage =
                            number_format(((int)$att['attended_classes'] * 100) / $total_classes, 2) . '%';
                    }
                    if (!empty($att['first_attendance_date'])) {
                        $first_attendance_date = $att['first_attendance_date'];
                    }
                }

                // Class and category for this exam
                $cc = pg_query_params(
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
                if ($cc && ($row = pg_fetch_assoc($cc))) {
                    $class_category_data = $row;
                }

                // Percentage for every exam of the academic year (summary table)
                $pr = pg_query_params(
                    $con,
                    "SELECT exams.exam_type,
                            COALESCE(exams.full_marks_written, 0) AS full_marks_written,
                            COALESCE(exams.full_marks_viva, 0)    AS full_marks_viva,
                            COALESCE(ROUND(exam_marks_data.written_marks), 0) AS written_marks,
                            COALESCE(ROUND(exam_marks_data.viva_marks), 0)    AS viva_marks
                     FROM exam_marks_data
                     JOIN exams ON exam_marks_data.exam_id = exams.exam_id
                     WHERE exam_marks_data.student_id = $1
                       AND exams.academic_year = $2",
                    [$student_id, $academic_year]
                );
                if ($pr) {
                    $sum_full = [];
                    $sum_got  = [];
                    foreach (pg_fetch_all($pr) ?: [] as $row) {
                        $t = $row['exam_type'];
                        $sum_full[$t] = ($sum_full[$t] ?? 0) + (float)$row['full_marks_written'] + (float)$row['full_marks_viva'];
                        $sum_got[$t]  = ($sum_got[$t] ?? 0) + (float)$row['written_marks'] + (float)$row['viva_marks'];
                    }
                    foreach ($exam_percentages as $t => $unused) {
                        if (($sum_full[$t] ?? 0) > 0) {
                            $exam_percentages[$t] = number_format(($sum_got[$t] / $sum_full[$t]) * 100, 2) . '%';
                        }
                    }
                }

                // Result percentage
                $percentage = $total_full_marks > 0
                    ? ($total_obtained_marks / $total_full_marks) * 100
                    : 0;
                $formattedPercentage = number_format($percentage, 2);

                // Latest exam date (written / viva) decides the grade rule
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
                $latest_exam_date = max((string)$written_date, (string)$viva_date);

                $rule_id = null;
                if ($latest_exam_date !== '') {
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
                }

                // Grade ranges (loaded once; used for overall grade, subject grades,
                // fail cutoff and the grading scale legend)
                if ($rule_id !== null) {
                    $gr = pg_query_params(
                        $con,
                        "SELECT grade, description, min_percentage, max_percentage
                         FROM grade_rule_details
                         WHERE rule_id = $1
                         ORDER BY min_percentage DESC",
                        [$rule_id]
                    );
                    $grade_ranges = $gr ? (pg_fetch_all($gr) ?: []) : [];
                }

                $grade            = 'N/A';
                $gradeDescription = $rule_id === null ? 'No grading rule applied' : 'Grade not defined';
                $failMax          = 0;

                if ($rule_id !== null) {
                    if ($found = findGrade($grade_ranges, $percentage)) {
                        $grade            = $found['grade'];
                        $gradeDescription = $found['description'];
                    }
                    foreach ($grade_ranges as $range) {
                        if (strtolower($range['description']) === 'fail' && (float)$range['max_percentage'] > $failMax) {
                            $failMax = (float)$range['max_percentage'];
                        }
                    }
                }

                $passOrFail = ($percentage > $failMax) ? 'Pass' : 'Fail';

                // Location-wise class rank (only calculated when it will be printed)
                if ($show_rank === 'yes') {
                    $rank_location = $student_details['preferredbranch'] ?? null;
                    if ($rank_location === '') {
                        $rank_location = null;
                    }
                    $rank = getLocationRank($con, $student_id, $exam_type, $academic_year, $rank_location);
                }
            } else {
                $no_records_found = true;
            }
        }
    }
}

// Rank display logic: only show rank if it's 1st, 2nd, or 3rd and percentage >= 75
$rank_display = '***';
if (
    $show_rank === 'yes'
    && isset($percentage)
    && $rank !== null
    && $rank <= 3
    && round($percentage, 2) >= 75
) {
    $rank_display = addOrdinalSuffix($rank);
}

$page_title = ($student_id === '' || $exam_type === '' || $academic_year === '')
    ? 'Print Report Card'
    : $student_id . '_' . $exam_type . '_' . $academic_year;
?>
<!DOCTYPE html>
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
    <meta name="description" content="">
    <meta name="author" content="">
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=Edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <title><?php echo e($page_title); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@3.3.7/dist/css/bootstrap.min.css" integrity="sha384-BVYiiSIFeK1dGmJRAkycuHAHRg32OmUcww7on3RYdg4Va+PmSTsz/K68vbdEjh4u" crossorigin="anonymous">
    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Roboto&display=swap');
        @import url('https://fonts.googleapis.com/css2?family=Poppins:wght@500&display=swap');
        @import url('https://fonts.googleapis.com/css2?family=Comfortaa');
        @import url('https://fonts.googleapis.com/css2?family=Cinzel:wght@600&display=swap');

        body {
            background: #ffffff;
            font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, Cantarell, 'Open Sans', 'Helvetica Neue', sans-serif;
        }

        @media (min-width:767px) {
            .top {
                margin-top: 2%
            }
        }

        @media (max-width:767px) {
            .top {
                margin-top: 10%
            }

            .topbutton {
                margin-top: 5%
            }
        }

        @media print {
            .noprint {
                visibility: hidden;
                position: absolute;
                left: 0;
                top: 0;
            }

            .footer {
                position: fixed;
                bottom: 0;
            }
        }

        @media screen {
            .no-display {
                display: none;
            }
        }

        /* search bar */
        .rp-bar { display: flex; justify-content: center; margin: 24px 0 12px; }
        .rp-form { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: center;
            background: #fff; border: 1px solid #e3e7ee; border-radius: 12px; padding: 12px 14px; box-shadow: 0 2px 10px rgba(30, 50, 90, .05); }
        .rp-form .form-control { width: auto; height: 38px; border-radius: 8px; box-shadow: none; }
        .rp-form .rp-id { width: 170px; }
        .rp-form .btn { height: 38px; border-radius: 8px; padding: 0 16px; }
        .rp-form .btn[disabled] { opacity: .45; }
        .rp-welcome h1 { font-size: 30px; text-align: center; margin-top: 70px; font-weight: 600; }
        .rp-welcome p { font-size: 18px; text-align: center; margin-top: 12px; color: #555; }

        .report-footer {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            border-top: 1px solid #ccc;
        }

        .hpc-heading-row td {
            background-color: #e0e0e0 !important;
            padding: 2px 8px !important;
            line-height: 1.2;
            border-top: none !important;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .hpc-heading-row h3 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        .hpc-spacer-row td {
            height: 12px;
            padding: 0 !important;
            border-top: none !important;
        }

        hr {
            margin-top: 0px;
            margin-bottom: 0px;
            border: 0;
            border-top: 1px solid #ddd;
        }

        /* Space between the HPC band and the student details */
        .no-top-border td,
        .no-top-border th {
            border-top: none !important;
            padding-top: 12px !important;
            /* increase for more space, decrease for less */
        }
    </style>
    <script src="//cdnjs.cloudflare.com/ajax/libs/jquery/3.2.1/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@3.3.7/dist/js/bootstrap.min.js" integrity="sha384-Tc5IQib027qvyjSMfHjOMaLkfuWVxZxUPnCJA7l2mCWNIpG9mGCD8wGNIcPD7Txa" crossorigin="anonymous"></script>
    <script src="https://kit.fontawesome.com/58c4cdb942.js" crossorigin="anonymous"></script>
</head>

<body>
    <div class="col-md-12">
        <?php if (!$print) { ?>
            <div class="noprint rp-bar">
                <form action="" method="GET" id="formid" class="rp-form">
                    <input name="student_id" class="form-control rp-id" required placeholder="Student ID" value="<?php echo e($student_id); ?>" aria-label="Student ID">
                    <select name="exam_type" class="form-control" required aria-label="Exam">
                        <?php if ($exam_type === '') { ?>
                            <option disabled selected hidden value="">Select Exam Name</option>
                        <?php } else { ?>
                            <option hidden selected><?php echo e($exam_type); ?></option>
                        <?php } ?>
                        <option>First Term</option>
                        <option>Half Yearly</option>
                        <option>Annual</option>
                    </select>
                    <select name="academic_year" id="academic_year" class="form-control" required aria-label="Academic year">
                        <?php if ($academic_year === '') { ?>
                            <option disabled selected hidden value="">Select Year</option>
                        <?php } else { ?>
                            <option hidden selected><?php echo e($academic_year); ?></option>
                        <?php } ?>
                    </select>
                    <select name="show_rank" class="form-control" aria-label="Print rank">
                        <option value="yes" <?php echo $show_rank === 'yes' ? 'selected' : ''; ?>>Print Rank: Yes</option>
                        <option value="no" <?php echo $show_rank === 'no' ? 'selected' : ''; ?>>Print Rank: No</option>
                    </select>
                    <button type="submit" name="search_by_id" class="btn btn-success">
                        <i class="fa-solid fa-magnifying-glass"></i>&nbsp;Search</button>
                    <button type="button" onclick="window.print()" name="print" class="btn btn-danger" <?php echo ($student_exists && !empty($ordered_marks_data)) ? '' : 'disabled'; ?>>
                        <i class="fa-solid fa-print"></i>&nbsp;Print</button>
                    <a href="print-result-v2.php<?php echo $student_id !== '' ? '?student_id=' . urlencode($student_id) . ($academic_year !== '' ? '&academic_year=' . urlencode($academic_year) : '') : ''; ?>" class="btn btn-default" title="Holistic Progress Card: all three exams and the holistic cards of the year">HPC (all terms)</a>
                </form>
            </div>

            <script>
                <?php if ((int)date('m') <= 3) { ?>
                    var currentYear = new Date().getFullYear() - 1;
                <?php } else { ?>
                    var currentYear = new Date().getFullYear();
                <?php } ?>

                for (var i = 0; i < 5; i++) {
                    var next = currentYear + 1;
                    var year = currentYear + '-' + next;
                    $('#academic_year').append(new Option(year, year));
                    currentYear--;
                }
            </script>
        <?php } ?>

        <?php if ($is_search && $invalid_input) { ?>
            <div class="container alert alert-warning" role="alert" style="margin-top:20px;">
                <h4 class="alert-heading">Invalid Search</h4>
                <p>Please enter a Student ID and choose a valid Exam Name and Academic Year.</p>
            </div>

        <?php } elseif ($is_search && !$student_exists) { ?>
            <div class="container alert alert-danger" role="alert" style="margin-top:20px;">
                <h4 class="alert-heading">Student Not Found</h4>
                <p>We couldn't find any student with the ID: <strong><?php echo e($student_id); ?></strong></p>
                <hr>
                <p class="mb-0">Please verify the student ID and try again. If you believe this is an error, please contact support.</p>
            </div>

        <?php } elseif ($no_records_found) { ?>
            <div class="container alert alert-warning" role="alert" style="margin-top:20px;">
                <h4 class="alert-heading">No Records Found</h4>
                <p>We couldn't find any exam records matching your search criteria:</p>
                <ul>
                    <li><strong>Student ID:</strong> <?php echo e($student_id); ?></li>
                    <li><strong>Exam Type:</strong> <?php echo e($exam_type); ?></li>
                    <li><strong>Academic Year:</strong> <?php echo e($academic_year); ?></li>
                </ul>
                <hr>
                <p class="mb-0">Please verify your search parameters and try again. If you believe this is an error, please contact your administrator.</p>
            </div>

        <?php } elseif ($student_exists && !empty($ordered_marks_data)) {
            $qr_url = "https://login.rssi.in/result.php?student_id=" . urlencode($student_id)
                . "&exam_type=" . urlencode($exam_type)
                . "&academic_year=" . urlencode($academic_year);
        ?>

            <table class="table" style="margin-bottom: 0px;" border="0">
                <thead>
                    <tr>
                        <td colspan="4">
                            <div class="row">
                                <div class="col" style="display: inline-block; width:65%;">
                                    <?php if ($student_details['category'] == 'LG1') { ?>
                                        <p><b>KALPANA BUDS SCHOOL</b></p>
                                    <?php } else { ?>
                                        <p><b>RSSI NGO</b></p>
                                    <?php } ?>
                                    <p>(A division of Rina Shiksha Sahayak Foundation)</p>
                                    <p>NGO-DARPAN Id: WB/2021/0282726, CIN: U80101WB2020NPL237900</p>
                                    <p>Email: info@rssi.in, Website: www.rssi.in</p>
                                </div>
                                <div class="col" style="display: inline-block; width:32%; vertical-align: top;">
                                    <p style="font-size: small;">Scan QR code to check authenticity</p>
                                    <img class="qrimage" src="https://api.qrserver.com/v1/create-qr-code/?data=<?php echo urlencode($qr_url); ?>" width="80" />&nbsp;
                                    <img src="<?php echo e($student_details['photourl']); ?>" width="80" height="80" />
                                </div>
                                <hr>
                            </div>

                        </td>
                    </tr>
                </thead>
                <tbody>
                    <tr class="hpc-heading-row">
                        <td colspan="4">
                            <h3 class="text-center">Holistic Progress Card (HPC)</h3>
                        </td>
                    </tr>
                    <tr class="no-top-border">
                        <td>STUDENT ID</td>
                        <th><?php echo e($student_details['student_id']); ?></th>
                        <td>LEARNING GROUP/CLASS</td>
                        <th><?php echo e($class_category_data['category']); ?>/<?php echo e($class_category_data['class']); ?></th>
                    </tr>
                    <tr>
                        <td>NAME OF STUDENT</td>
                        <th><?php echo e($student_details['studentname']); ?></th>
                        <td>DATE OF BIRTH</td>
                        <th><?php echo e(fmtDate($student_details['dateofbirth'] ?? '')); ?></th>
                    </tr>
                    <tr>
                        <td></td>
                        <td></td>
                        <td>BRANCH</td>
                        <th><?php echo e($branch_id . '-' . $branch_name); ?></th>
                    </tr>
                </tbody>
            </table>
            <table style="border: 0; border-collapse: collapse;">
                <tr>
                    <th style="text-align:center;"><?php echo $exam_type ?>&nbsp;Exam&nbsp; <?php echo $academic_year ?></th>
                </tr>
            </table>
            <br>

            <table class="table" border="1" align="center" style="width: 100%;">
                <tr>
                    <th>Subject</th>
                    <th colspan="2">Full Marks</th>
                    <th colspan="2">Marks Obtained</th>
                    <th>Total Marks Obtained</th>
                    <th>Grade</th>
                </tr>
                <tr>
                    <th></th>
                    <th>Viva</th>
                    <th>Written</th>
                    <th>Viva</th>
                    <th>Written</th>
                    <th></th>
                    <th></th>
                </tr>

                <?php foreach ($ordered_marks_data as $row) {
                    $written_absent = ($row['written_attendance_status'] === 'A');
                    $viva_absent    = ($row['viva_attendance_status'] === 'A');

                    $written_marks = $written_absent ? 'A' : $row['written_marks'];
                    $viva_marks    = $viva_absent ? 'A' : $row['viva_marks'];

                    // Absent in a component: that component counts as 0
                    $total_marks = ($written_absent ? 0 : (float)$row['written_marks'])
                        + ($viva_absent ? 0 : (float)$row['viva_marks']);

                    // Subject grade
                    $subject_total_full = $row['full_marks_written'] + $row['full_marks_viva'];
                    $subject_grade = '';
                    if ($rule_id !== null && $subject_total_full > 0 && $total_marks > 0) {
                        $sg = findGrade($grade_ranges, ($total_marks / $subject_total_full) * 100);
                        $subject_grade = $sg['grade'] ?? '';
                    }
                ?>
                    <tr>
                        <td><?php echo e($row['subject']); ?></td>
                        <td><?php echo e($row['full_marks_viva']); ?></td>
                        <td><?php echo e($row['full_marks_written']); ?></td>
                        <td><?php echo e($viva_marks); ?></td>
                        <td><?php echo e($written_marks); ?></td>
                        <td><?php echo e($total_marks + 0); ?></td>
                        <td><?php echo e($subject_grade); ?></td>
                    </tr>
                <?php } ?>

                <tr>
                    <td><strong>Total</strong></td>
                    <td colspan="2"><strong><?php echo e($total_full_marks); ?></strong></td>
                    <td colspan="2"></td>
                    <td><strong><?php echo e($total_obtained_marks); ?> (<?php echo e($formattedPercentage); ?>%)</strong></td>
                    <th><?php echo e($grade . '-' . $gradeDescription); ?></th>
                </tr>
            </table>

            <table border="0" align="right" style="width: 50%; margin: 0 auto;">
                <tbody>
                    <tr>
                        <td>
                            <table class="table" border="0" style="width: 100%;">
                                <tbody>
                                    <tr>
                                        <td>Result</td>
                                        <th><?php echo e(strtoupper($passOrFail)); ?></th>
                                    </tr>
                                    <?php if ($show_rank === 'yes') { ?>
                                        <tr>
                                            <td>Class Rank</td>
                                            <?php if (in_array($rank_display, ['1st', '2nd', '3rd'], true)) { ?>
                                                <th><?php echo e($rank_display); ?></th>
                                            <?php } else { ?>
                                                <td><?php echo e($rank_display); ?></td>
                                            <?php } ?>
                                        </tr>
                                    <?php } ?>
                                    <tr>
                                        <td>Attendance (<?php echo e(fmtDate($first_attendance_date)); ?>-<?php echo e(fmtDate($end_date)); ?>)</td>
                                        <td><?php echo e($average_attendance_percentage); ?></td>
                                    </tr>
                                </tbody>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td>
                            <table class="table visible-print-block" border="0" style="width: 100%; margin-top: 20%;">
                                <tbody>
                                    <tr>
                                        <td>Signature of Class Teacher / Center In-charge<br><br>Date:</td>
                                    </tr>
                                </tbody>
                            </table>
                        </td>
                    </tr>
                </tbody>
            </table>

            <table class="table" border="1" style="width: 45%;">
                <tr>
                    <th colspan="2">Summary of Examinations for Academic Year <?php echo e($academic_year); ?></th>
                </tr>
                <tr>
                    <th>Exam Type</th>
                    <th>Marks Obtained</th>
                </tr>
                <?php foreach ($exam_percentages as $label => $value) { ?>
                    <tr>
                        <td><?php echo e($label); ?></td>
                        <td><?php echo e($value); ?></td>
                    </tr>
                <?php } ?>
            </table>

            <?php if (!empty($grade_ranges)) {
                $range_texts = [];
                foreach ($grade_ranges as $range) {
                    $min = round($range['min_percentage']);
                    $max = floor($range['max_percentage']);

                    if (strtolower($range['description']) === 'fail') {
                        $range_texts[] = $range['grade'] . ' (Below ' . ($max + 1) . '%) - ' . $range['description'];
                    } else {
                        $range_texts[] = $range['grade'] . ' (' . $min . '-' . $max . '%) - ' . $range['description'];
                    }
                }
            ?>
                <table style="margin-top: 10px; border: 0; border-collapse: collapse; width: 45%;">
                    <tr>
                        <td colspan="2">
                            <div style="margin-top: 10px; font-size: 12px; color: #666;">
                                <strong>Grading Scale:</strong>
                                <?php echo e(implode(' | ', $range_texts)); ?>
                            </div>
                        </td>
                    </tr>
                </table>
            <?php } ?>
            <div class="report-footer visible-print-block" style="text-align: right;">
                <p>A - Absent denotes that the student was absent during the exam for that particular subject.</p>
            </div>

        <?php } elseif ($student_id === '' && $exam_type === '') { ?>
            <div class="noprint rp-welcome">
                <h1>Welcome to the Online Result Portal of RSSI NGO</h1>
                <p>Please enter your Student ID, Exam Name, and Year to view your result.</p>
            </div>
        <?php } ?>
    </div>

    <script type="text/javascript" src="https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit"></script>
</body>

</html>