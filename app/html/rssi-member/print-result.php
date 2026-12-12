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

// Set initial values for form fields
$student_id = $_GET['student_id'] ?? '';
$exam_type = $_GET['exam_type'] ?? '';
$academic_year = $_GET['academic_year'] ?? '';
$print = (isset($_GET["print"]) ? $_GET["print"] : "False") == "True";
// Rank basis: 'location' (default) or 'all'
$rank_scope = (($_GET['rank_scope'] ?? 'location') === 'all') ? 'all' : 'location';

// Initialize flags
$student_exists = false;
$no_records_found = false;


// Check if form is submitted
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['student_id']) && isset($_GET['exam_type']) && isset($_GET['academic_year'])) {

    // Extract the start year from the academic year
    list($start_year, $end_year) = explode('-', $academic_year);
    $start_year = intval($start_year);  // Ensure it's an integer

    // Determine the start and end dates based on the exam type and academic year
    $today_date = date('Y-m-d');
    if ($exam_type == 'First Term') {
        $start_date = "$start_year-04-01";
        $end_date = "$start_year-07-31";
    } elseif ($exam_type == 'Half Yearly') {
        $start_date = "$start_year-08-01";
        $end_date = "$start_year-11-30";
    } else {  // annual
        $start_date = "$start_year-12-01";
        $end_date = ($start_year + 1) . "-03-31";
    }
    $end_date = min($end_date, $today_date); // Consider the current date if before the term end date

    // Get the filter data from the form
    $student_id = $_GET['student_id'];
    $exam_type = $_GET['exam_type'];
    $academic_year = $_GET['academic_year'];

    // Fetch student details
    $student_query = "SELECT * FROM rssimyprofile_student WHERE student_id = $1";
    $student_result = pg_query_params($con, $student_query, [$student_id]);

    // Check if student exists
    if ($student_result && pg_num_rows($student_result) > 0) {
        $student_details = pg_fetch_assoc($student_result);
        $student_exists = true;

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
            student.dateofbirth, 
            student.photourl,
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

        // Process and arrange marks data according to subject sequence
        if ($marks_result && pg_num_rows($marks_result) > 0) {
            $marks_data = [];
            while ($row = pg_fetch_assoc($marks_result)) {
                $marks_data[] = $row;
            }

            // Define the subject sequence
            $subject_sequence = ['Bengali', 'Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Sulekh+Imla', 'Art & Craft'];
            $ordered_marks_data = [];
            $total_full_marks = 0;
            $total_obtained_marks = 0;

            // Arrange marks data according to subject sequence
            foreach ($subject_sequence as $subject) {
                foreach ($marks_data as $key => $data) {
                    if ($data['subject'] === $subject) {
                        $ordered_marks_data[] = $data;
                        $total_full_marks += $data['full_marks_written'] + $data['full_marks_viva'];
                        $total_obtained_marks += $data['written_marks'] + $data['viva_marks'];
                        unset($marks_data[$key]);
                    }
                }
            }

            // Add any remaining subjects that were not in the defined sequence
            foreach ($marks_data as $data) {
                $ordered_marks_data[] = $data;
                $total_full_marks += $data['full_marks_written'] + $data['full_marks_viva'];
                $total_obtained_marks += $data['written_marks'] + $data['viva_marks'];
            }

            // Attendance for the term (same rules as the attendance summary report)
            $attendance_query = "
                WITH date_range AS (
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
                            -- Present: any punch-in that day
                            WHEN EXISTS (
                                SELECT 1 FROM attendance a
                                WHERE TRIM(a.user_id::text) = TRIM(s.student_id::text)
                                  AND a.punch_in::date = d.attendance_date
                            ) THEN 'P'

                            -- Holiday at the student's location
                            WHEN EXISTS (
                                SELECT 1 FROM holidays h
                                JOIN office_locations ol ON ol.id = h.location
                                WHERE h.holiday_date = d.attendance_date
                                  AND ol.id::text = s.preferredbranch::text
                            ) THEN NULL

                            -- Student-specific exception
                            WHEN EXISTS (
                                SELECT 1 FROM student_class_days_exceptions e
                                JOIN student_exception_mapping m ON e.exception_id = m.exception_id
                                WHERE m.student_id = s.student_id
                                  AND e.exception_date = d.attendance_date
                            ) THEN NULL

                            -- Scheduled class day (category + location + weekday),
                            -- not in the future / not today before class start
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
                FROM day_status
            ";

            $attendance_result = pg_query_params($con, $attendance_query, [$student_id, $start_date, $end_date]);

            $average_attendance_percentage = 'N/A';
            // Fallback for the label: later of term start and admission date
            $first_attendance_date = max($start_date, $student_details['doa'] ?? $start_date);

            if ($attendance_result && ($attendance_data = pg_fetch_assoc($attendance_result))) {
                $total_classes    = (int)$attendance_data['total_classes'];
                $attended_classes = (int)$attendance_data['attended_classes'];

                if ($total_classes > 0) {
                    $average_attendance_percentage = number_format(($attended_classes * 100) / $total_classes, 2) . '%';
                }
                if (!empty($attendance_data['first_attendance_date'])) {
                    $first_attendance_date = $attendance_data['first_attendance_date'];
                }
            }
        } else {
            $no_records_found = true;
        }
    }
}
?>
<?php
// Fetch exam results and calculate percentages for all exams conducted this academic year
$percentage_query = "
    SELECT 
        exams.exam_type,
        ROUND(exam_marks_data.written_marks) AS written_marks,
        ROUND(exam_marks_data.viva_marks) AS viva_marks,
        exams.full_marks_written,
        exams.full_marks_viva
    FROM exam_marks_data
    JOIN exams ON exam_marks_data.exam_id = exams.exam_id
    WHERE exam_marks_data.student_id = $1
    AND exams.academic_year = $2
    ORDER BY exams.exam_type";

// Prepare for storing exam percentages
$exam_percentages = [
    'First Term' => 'N/A',
    'Half Yearly' => 'N/A',
    'Annual' => 'N/A'
];

// Run the query to fetch marks data
$percentage_result = pg_query_params($con, $percentage_query, [$student_id, $academic_year]);

if ($percentage_result) {
    // Initialize variables to calculate marks for each exam type
    $exam_types = ['First Term', 'Half Yearly', 'Annual'];

    // Loop through each exam type and calculate percentage
    foreach ($exam_types as $exam_label) { // Using $exam_label instead of $exam_type
        // Initialize totals for each exam type using unique variable names
        $full_marks_for_exam = 0;
        $obtained_marks_for_exam = 0;

        // Fetch and process the data for the current exam type
        pg_result_seek($percentage_result, 0); // Reset the result pointer before processing
        while ($row = pg_fetch_assoc($percentage_result)) {
            if ($row['exam_type'] == $exam_label) { // Compare with $exam_label
                // Sum full marks and obtained marks using new variable names
                $full_marks_for_exam += $row['full_marks_written'] + $row['full_marks_viva'];
                $obtained_marks_for_exam += $row['written_marks'] + $row['viva_marks'];
            }
        }

        // Calculate percentage if total marks are greater than zero
        if ($full_marks_for_exam > 0) {
            $percentage = ($obtained_marks_for_exam / $full_marks_for_exam) * 100;
            $exam_percentages[$exam_label] = number_format($percentage, 2) . '%'; // Store result using $exam_label
        } else {
            $exam_percentages[$exam_label] = 'N/A';  // No data or no full marks
        }
    }
}

// Now you can use the $exam_percentages array to display the values in the HTML table

?>
<?php
// SQL query to fetch class and category from exam_marks_data based on filter criteria
$class_category_query = "
    SELECT emd.class, emd.category 
    FROM exam_marks_data emd
    INNER JOIN exams e ON emd.exam_id = e.exam_id
    WHERE emd.student_id = $1 
      AND e.exam_type = $2 
      AND e.academic_year = $3
    LIMIT 1;";  // Assuming class and category will be the same, fetching one row

// Execute query
$class_category_result = pg_query_params($con, $class_category_query, [$student_id, $exam_type, $academic_year]);
$class_category_data = pg_fetch_assoc($class_category_result);
?>
<?php
if ($class_category_data) {
    $rank = 'N/A';

    // Base parameters: $1 = exam type, $2 = academic year, ($3 = location when location-wise)
    $baseParams = [$exam_type, $academic_year];
    $locJoin    = '';
    $locWhere   = '';

    if ($rank_scope === 'location') {
        $rank_location = $student_details['preferredbranch'] ?? null;
        if ($rank_location === '') {
            $rank_location = null;
        }
        $baseParams[] = $rank_location;
        // Compare only with students of the same location
        // (students with no location are compared with each other)
        $locJoin  = "JOIN rssimyprofile_student rs ON rs.student_id = emd.student_id";
        $locWhere = "AND rs.preferredbranch::text IS NOT DISTINCT FROM $3::text";
    }
    $n = count($baseParams);

    // Step 1: grouped exam IDs (exams spanning more than one class)
    $class_group_result = pg_query_params(
        $con,
        "SELECT DISTINCT emd.exam_id
         FROM exam_marks_data emd
         JOIN exams e ON emd.exam_id = e.exam_id
         WHERE e.exam_type = $1
           AND e.academic_year = $2
         GROUP BY emd.exam_id
         HAVING COUNT(DISTINCT emd.class) > 1",
        [$exam_type, $academic_year]
    );

    $grouped_exam_ids = [];
    if ($class_group_result) {
        while ($row = pg_fetch_assoc($class_group_result)) {
            $grouped_exam_ids[] = $row['exam_id'];
        }
    }

    // Step 2: rank across grouped classes
    if (!empty($grouped_exam_ids)) {
        $placeholders = [];
        foreach ($grouped_exam_ids as $index => $id) {
            $placeholders[] = '$' . ($n + $index + 1);
        }
        $placeholders_str = implode(',', $placeholders);

        $class_group_query = "
        SELECT emd.student_id,
               ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
        FROM exam_marks_data emd
        JOIN exams e ON emd.exam_id = e.exam_id
        $locJoin
        WHERE e.exam_type = $1
          AND e.academic_year = $2
          $locWhere
          AND emd.exam_id IN ($placeholders_str)
        GROUP BY emd.student_id
        ORDER BY total_marks DESC";

        $class_group_result = pg_query_params(
            $con,
            $class_group_query,
            array_merge($baseParams, $grouped_exam_ids)
        );

        if ($class_group_result) {
            $class_marks = [];
            while ($row = pg_fetch_assoc($class_group_result)) {
                $class_marks[] = $row;
            }
            $class_marks = calculateRanksWithTies($class_marks);

            foreach ($class_marks as $student) {
                if ($student['student_id'] == $student_id) {
                    $rank = $student['rank'];
                    break;
                }
            }
        }
    }

    // Step 3: rank within the student's own class
    if ($rank === 'N/A') {
        $sidPh = '$' . ($n + 1);

        $individual_class_query = "
        SELECT emd.student_id,
               ROUND(SUM(COALESCE(emd.written_marks, 0)) + SUM(COALESCE(emd.viva_marks, 0))) AS total_marks
        FROM exam_marks_data emd
        JOIN exams e ON emd.exam_id = e.exam_id
        $locJoin
        WHERE e.exam_type = $1
          AND e.academic_year = $2
          $locWhere
          AND emd.class = (
              SELECT emd2.class
              FROM exam_marks_data emd2
              JOIN exams e2 ON emd2.exam_id = e2.exam_id
              WHERE emd2.student_id = $sidPh
                AND e2.exam_type = $1
                AND e2.academic_year = $2
              ORDER BY emd2.id DESC
              LIMIT 1
          )
        GROUP BY emd.student_id
        ORDER BY total_marks DESC";

        $individual_class_result = pg_query_params(
            $con,
            $individual_class_query,
            array_merge($baseParams, [$student_id])
        );

        if ($individual_class_result) {
            $class_marks = [];
            while ($row = pg_fetch_assoc($individual_class_result)) {
                $class_marks[] = $row;
            }
            $class_marks = calculateRanksWithTies($class_marks);

            foreach ($class_marks as $student) {
                if ($student['student_id'] == $student_id) {
                    $rank = $student['rank'];
                    break;
                }
            }
        }
    }
}

/**
 * Calculate ranks with proper tie handling
 * Students with same total marks get the same rank
 */
function calculateRanksWithTies($students)
{
    if (empty($students)) {
        return [];
    }

    $ranked_students = [];
    $current_rank = 1;
    $previous_marks = null;
    $skip_count = 0;

    foreach ($students as $index => $student) {
        $current_marks = $student['total_marks'];

        if ($current_marks === $previous_marks) {
            // Same marks as previous student - same rank
            $student['rank'] = $current_rank;
            $skip_count++;
        } else {
            // Different marks - increment rank considering skipped positions
            $current_rank += $skip_count;
            $student['rank'] = $current_rank;
            $skip_count = 1; // Reset skip count for new rank group
        }

        $previous_marks = $current_marks;
        $ranked_students[] = $student;
    }

    return $ranked_students;
}
?>
<?php
$branch_name = '';
if (!empty($student_details['preferredbranch'])) {
    $bn = pg_query_params($con, "SELECT name FROM office_locations WHERE id = $1", [$student_details['preferredbranch']]);
    if ($bn && pg_num_rows($bn) > 0) {
        $branch_name = pg_fetch_assoc($bn)['name'];
    }
}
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
    <title>
        <?php
        if (
            !isset($student_id) || !isset($exam_type) || !isset($academic_year) ||
            $student_id === "" || $exam_type === "" || $academic_year === ""
        ) {
            echo 'Print Report Card';
        } else {
            echo htmlspecialchars("$student_id" . "_" . "$exam_type" . "_" . "$academic_year");
        }
        ?>
    </title>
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
            /* thin ribbon */
            line-height: 1.2;
            border-top: none !important;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .hpc-heading-row h3 {
            margin: 0;
            font-size: 16px;
            /* smaller text keeps the band slim */
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        .hpc-spacer-row td {
            height: 12px;
            /* gap below the ribbon */
            padding: 0 !important;
            border-top: none !important;
        }
    </style>
    <script src="//cdnjs.cloudflare.com/ajax/libs/jquery/3.2.1/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@3.3.7/dist/js/bootstrap.min.js" integrity="sha384-Tc5IQib027qvyjSMfHjOMaLkfuWVxZxUPnCJA7l2mCWNIpG9mGCD8wGNIcPD7Txa" crossorigin="anonymous"></script>
    <script src="https://kit.fontawesome.com/58c4cdb942.js" crossorigin="anonymous"></script>
</head>

<body>
    <div class="col-md-12">
        <?php if ($print == FALSE) { ?>
            <div class="noprint" style="display: flex; justify-content: flex-end; margin-top: 2%;">
                <form action="" method="GET" id="formid">
                    <input name="student_id" class="form-control" style="width: max-content; display: inline-block;" required placeholder="Student ID" value="<?php echo @$student_id ?>">
                    <select name="exam_type" class="form-control" style="width: max-content; display: inline-block;" required>
                        <?php if ($exam_type == null) { ?>
                            <option disabled selected hidden value="">Select Exam Name</option>
                        <?php } else { ?>
                            <option hidden selected><?php echo $exam_type ?></option>
                        <?php } ?>
                        <option>First Term</option>
                        <option>Half Yearly</option>
                        <option>Annual</option>
                    </select>
                    <select name="academic_year" id="academic_year" class="form-control" style="width: max-content; display: inline-block;" required>
                        <?php if ($academic_year == null) { ?>
                            <option disabled selected hidden value="">Select Year</option>
                        <?php } else { ?>
                            <option hidden selected><?php echo $academic_year ?></option>
                        <?php } ?>
                    </select>
                    <select name="rank_scope" class="form-control" style="width: max-content; display: inline-block;">
                        <option value="location" <?php echo $rank_scope === 'location' ? 'selected' : ''; ?>>Rank: Location-wise</option>
                        <option value="all" <?php echo $rank_scope === 'all' ? 'selected' : ''; ?>>Rank: All locations</option>
                    </select>
                    <div class="col topbutton" style="display: inline-block;">
                        <button type="submit" name="search_by_id" class="btn btn-success btn-sm" style="outline: none;">
                            <i class="bi bi-search"></i>&nbsp;Search</button>
                        <button type="button" onclick="window.print()" name="print" class="btn btn-danger btn-sm" style="outline: none;">
                            <i class="fa-solid fa-print"></i>&nbsp;Print</button>
                    </div>
                </form>
                <br>
            </div>

            <script>
                <?php if (date('m') == 1 || date('m') == 2 || date('m') == 3) { ?>
                    var currentYear = new Date().getFullYear() - 1;
                <?php } else { ?>
                    var currentYear = new Date().getFullYear();
                <?php } ?>

                for (var i = 0; i < 5; i++) {
                    var next = currentYear + 1;
                    var year = currentYear + '-' + next;
                    //next.toString().slice(-2) 
                    $('#academic_year').append(new Option(year, year));
                    currentYear--;
                }
            </script>
        <?php } ?>

        <?php
        if ($exam_type > 0) {
            // Show error messages if any
            if (isset($_GET['student_id']) && !$student_exists) { ?>
                <div class="container alert alert-danger" role="alert" style="margin-top:20px;">
                    <h4 class="alert-heading">Student Not Found</h4>
                    <p>We couldn't find any student with the ID: <strong><?php echo htmlspecialchars($student_id); ?></strong></p>
                    <hr>
                    <p class="mb-0">Please verify the student ID and try again. If you believe this is an error, please contact support.</p>
                </div>
            <?php } elseif ($no_records_found) { ?>
                <div class="container alert alert-warning" role="alert" style="margin-top:20px;">
                    <h4 class="alert-heading">No Records Found</h4>
                    <p>We couldn't find any exam records matching your search criteria:</p>
                    <ul>
                        <li><strong>Student ID:</strong> <?php echo htmlspecialchars($student_id); ?></li>
                        <li><strong>Exam Type:</strong> <?php echo htmlspecialchars($exam_type); ?></li>
                        <li><strong>Academic Year:</strong> <?php echo htmlspecialchars($academic_year); ?></li>
                    </ul>
                    <hr>
                    <p class="mb-0">Please verify your search parameters and try again. If you believe this is an error, please contact your administrator.</p>
                </div>
            <?php } elseif ($student_exists && !$no_records_found && isset($marks_result)) { ?>

                <?php
                // ---------------------------------------
                // 1) Compute percentage
                // ---------------------------------------
                $percentage = ($total_obtained_marks / $total_full_marks) * 100;
                $formattedPercentage = number_format($percentage, 2);

                // ---------------------------------------
                // 2) Determine latest exam date (written & viva)
                // ---------------------------------------
                $written_date = null;
                $viva_date = null;

                foreach ($ordered_marks_data as $row) {
                    if (!empty($row['exam_date_written']) && $row['exam_date_written'] !== '0000-00-00') {
                        $written_date = $row['exam_date_written'];
                    }
                    if (!empty($row['exam_date_viva']) && $row['exam_date_viva'] !== '0000-00-00') {
                        $viva_date = $row['exam_date_viva'];
                    }
                }

                $latest_exam_date = max($written_date, $viva_date);

                // ---------------------------------------
                // 3) Fetch applicable grade rule based on latest exam date
                // ---------------------------------------
                $rule_query = "
                    SELECT rule_id
                    FROM grade_rules
                    WHERE valid_from <= $1
                    AND (valid_to IS NULL OR valid_to >= $1)
                    ORDER BY valid_from DESC
                    LIMIT 1
                ";
                $rule_result = pg_query_params($con, $rule_query, [$latest_exam_date]);

                if ($rule_result && pg_num_rows($rule_result) > 0) {
                    $rule_row = pg_fetch_assoc($rule_result);
                    $rule_id = $rule_row['rule_id'];
                } else {
                    // fallback if no matching rule found
                    $rule_id = null;
                }

                // ---------------------------------------
                // 4) Fetch grade & description from grade_rule_details
                // ---------------------------------------
                if ($rule_id !== null) {
                    $grade_query = "
                        SELECT grade, description
                        FROM grade_rule_details
                        WHERE rule_id = $1
                        AND $2 BETWEEN min_percentage AND max_percentage
                        LIMIT 1
                    ";
                    $grade_result = pg_query_params($con, $grade_query, [$rule_id, $percentage]);

                    if ($grade_result && pg_num_rows($grade_result) > 0) {
                        $grade_row = pg_fetch_assoc($grade_result);
                        $grade = $grade_row['grade'];
                        $gradeDescription = $grade_row['description'];
                    } else {
                        $grade = "N/A";
                        $gradeDescription = "Grade not defined";
                    }
                } else {
                    $grade = "N/A";
                    $gradeDescription = "No grading rule applied";
                }

                // ---------------------------------------
                // 5) Fetch fail cutoff directly from DB
                // ---------------------------------------
                $fail_query = "
                    SELECT max_percentage
                    FROM grade_rule_details
                    WHERE rule_id = $1
                    AND LOWER(description) = 'fail'
                ";

                $fail_result = pg_query_params($con, $fail_query, [$rule_id]);

                $failMax = 0;

                if ($fail_result) {
                    while ($row = pg_fetch_assoc($fail_result)) {
                        if ($row['max_percentage'] > $failMax) {
                            $failMax = $row['max_percentage'];
                        }
                    }
                }

                // Determine Pass / Fail
                $passOrFail = ($percentage > $failMax) ? 'Pass' : 'Fail';
                ?>

                <table class="table" border="0">
                    <thead> <!--class="no-display"-->
                        <tr>
                            <td colspan=4>
                                <div class="row">
                                    <div class="col" style="display: inline-block; width:65%;">

                                        <?php
                                        if ($student_details['category'] == 'LG1') {
                                            echo '<p><b>KALPANA BUDS SCHOOL</b></p>';
                                        } else {
                                            echo '<p><b>RSSI NGO</b></p>';
                                        }
                                        ?>
                                        <p>(A division of Rina Shiksha Sahayak Foundation)</p>
                                        <p>NGO-DARPAN Id: WB/2021/0282726, CIN: U80101WB2020NPL237900</p>
                                        <p>Email: info@rssi.in, Website: www.rssi.in</p>
                                    </div>
                                    <div class="col" style="display: inline-block; width:32%; vertical-align: top;">
                                        <p style="font-size: small;">Scan QR code to check authenticity</p>
                                        <?php
                                        $exam = str_replace(" ", "%20", $exam_type);
                                        $url = "https://login.rssi.in/result.php?student_id=$student_id&exam_type=$exam_type&academic_year=$academic_year";
                                        $url_u = urlencode($url); ?>
                                        <!-- https://qrcode.tec-it.com/API/QRCode?data= -->
                                        <img class="qrimage" src="https://api.qrserver.com/v1/create-qr-code/?data=<?php echo $url_u ?>" width="80px" />&nbsp;
                                        <img src=<?php echo $student_details['photourl'] ?> width=80px height=80px />
                                    </div>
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
                        <tr class="hpc-spacer-row">
                            <td colspan="4"></td>
                        </tr>
                        <tr>
                            <td>STUDENT ID</td>
                            <th><?php echo $student_details['student_id'] ?></th>
                            <td> LEARNING GROUP/CLASS </td>
                            <th><?php echo $class_category_data['category'] ?>/<?php echo $class_category_data['class'] ?></th>
                        </tr>
                        <tr>
                            <td>NAME OF STUDENT</td>
                            <th><?php echo $student_details['studentname'] ?></th>
                            <td>DATE OF BIRTH</td>
                            <th><?php echo date("d/m/Y", strtotime($student_details['dateofbirth'])) ?></th>
                        </tr>
                        <tr>
                            <th><?php echo $exam_type ?>&nbsp;Exam&nbsp; <?php echo $academic_year ?></td>
                            <td></td>
                            <td>BRANCH</td>
                            <th><?php echo htmlspecialchars($branch_name); ?></th>
                        </tr>
                    </tbody>
                </table>
                <!-- <br> -->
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
                    </tr>

                    <?php foreach ($ordered_marks_data as $row) {
                        $written_marks = ($row['written_attendance_status'] == 'A') ? 'A' : $row['written_marks'];
                        $viva_marks = ($row['viva_attendance_status'] == 'A') ? 'A' : $row['viva_marks'];
                        $total_marks = 0;

                        if ($row['written_attendance_status'] == 'A' && $row['viva_attendance_status'] != 'A') {
                            $total_marks = $row['viva_marks'];
                        } elseif ($row['viva_attendance_status'] == 'A' && $row['written_attendance_status'] != 'A') {
                            $total_marks = $row['written_marks'];
                        } elseif ($row['written_attendance_status'] != 'A' && $row['viva_attendance_status'] != 'A') {
                            $total_marks = $row['written_marks'] + $row['viva_marks'];
                        } else {
                            $total_marks = 0;
                        } // Calculate total marks

                        // Calculate subject percentage and fetch grade
                        $subject_total_full = $row['full_marks_written'] + $row['full_marks_viva'];
                        $subject_percentage = ($subject_total_full > 0) ? ($total_marks / $subject_total_full) * 100 : 0;

                        // Fetch grade for this subject based on its percentage
                        $subject_grade = "";

                        if ($rule_id !== null && $subject_total_full > 0 && !in_array($total_marks, ['A', 0])) {
                            $subject_grade_query = "
            SELECT grade
            FROM grade_rule_details
            WHERE rule_id = $1
            AND $2 BETWEEN min_percentage AND max_percentage
            LIMIT 1
        ";
                            $subject_grade_result = pg_query_params($con, $subject_grade_query, [$rule_id, $subject_percentage]);

                            if ($subject_grade_result && pg_num_rows($subject_grade_result) > 0) {
                                $subject_grade_row = pg_fetch_assoc($subject_grade_result);
                                $subject_grade = $subject_grade_row['grade'];
                            }
                        }
                        echo "<tr>
                <td>" . $row['subject'] . "</td>
                <td>" . $row['full_marks_viva'] . "</td>
                <td>" . $row['full_marks_written'] . "</td>
                <td>" . $viva_marks . "</td>
                <td>" . $written_marks . "</td>
                <td>" . $total_marks . "</td>
                <td>" . $subject_grade . "</td>
                <!--<td>" . $row['written_attendance_status'] . "</td>-->
                <!--<td>" . $row['viva_attendance_status'] . "</td>-->
            </tr>";
                    }

                    // Add total row
                    echo "<tr>
            <td><strong>Total</strong></td>
            <td colspan='2'><strong>$total_full_marks</strong></td>
            <td colspan='2'></td>
            <td><strong>$total_obtained_marks ($formattedPercentage%)</strong></td>
            <th>$grade-$gradeDescription</th>
                </tr>";
                    echo "</table>"; ?>
                    <table border="0" align="right" style="width: 50%; margin: 0 auto;">
                        <tbody>
                            <tr>
                                <td>
                                    <table class="table" border="0" style="width: 100%;">
                                        <tbody>
                                            <tr>
                                                <td>Result</td>
                                                <th><?php echo strtoupper($passOrFail) ?></th>
                                            </tr>
                                            <tr>
                                                <td>Class Rank<?php echo $rank_scope === 'all' ? ' (All Branches)' : ''; ?></td>
                                                <?php
                                                function addOrdinalSuffix($number)
                                                {
                                                    if (!in_array(($number % 100), [11, 12, 13])) {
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

                                                echo ($formattedPercentage >= 75 && $rank <= 3) ? "<th>" . addOrdinalSuffix($rank) . "</th>" : "<th></th>";
                                                ?>
                                            </tr>
                                            <tr>
                                                <td>Attendance (<?php echo date('d/m/Y', strtotime($first_attendance_date)) ?>-<?php echo date('d/m/Y', strtotime($end_date)) ?>)</td>
                                                <td><?php echo $average_attendance_percentage ?></td>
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
                            <th colspan="2">Summary of Examinations for Academic Year <?php echo $academic_year; ?></th>
                        </tr>
                        <tr>
                            <th>Exam Type</th>
                            <th>Marks Obtained</th>
                        </tr>
                        <tr>
                            <td>First Term</td>
                            <td><?php echo $exam_percentages['First Term']; ?></td>
                        </tr>
                        <tr>
                            <td>Half Yearly</td>
                            <td><?php echo $exam_percentages['Half Yearly']; ?></td>
                        </tr>
                        <tr>
                            <td>Annual</td>
                            <td><?php echo $exam_percentages['Annual']; ?></td>
                        </tr>
                    </table>
                    <?php
                    // Fetch grade ranges for display
                    if ($rule_id !== null) {
                        $grade_ranges_query = "
        SELECT grade, description, min_percentage, max_percentage
        FROM grade_rule_details
        WHERE rule_id = $1
        ORDER BY min_percentage DESC
    ";
                        $grade_ranges_result = pg_query_params($con, $grade_ranges_query, [$rule_id]);

                        if ($grade_ranges_result && pg_num_rows($grade_ranges_result) > 0) {
                            $grade_ranges = [];
                            while ($row = pg_fetch_assoc($grade_ranges_result)) {
                                $grade_ranges[] = $row;
                            }
                    ?>
                            <div style="margin-top: 10px; font-size: 12px; color: #666;">
                                <strong>Grading Scale:</strong>
                                <?php
                                $range_texts = [];
                                foreach ($grade_ranges as $range) {

                                    $min = round($range['min_percentage']);
                                    $max = floor($range['max_percentage']);

                                    if (strtolower($range['description']) == 'fail') {
                                        $range_texts[] = $range['grade'] .
                                            " (Below " . ($max + 1) . "%) - " .
                                            $range['description'];
                                    } else {
                                        $range_texts[] = $range['grade'] .
                                            " (" . $min . "-" . $max . "%) - " .
                                            $range['description'];
                                    }
                                }
                                echo implode(' | ', $range_texts);
                                ?>
                            </div>
                    <?php
                        }
                    }
                    ?>
                    <?php
                    // Find the passing percentage
                    $passing_query = "
                        SELECT min_percentage 
                        FROM grade_rule_details 
                        WHERE rule_id = $1 
                        AND LOWER(description) NOT LIKE '%fail%'
                        ORDER BY min_percentage ASC 
                        LIMIT 1
                    ";
                    $passing_result = pg_query_params($con, $passing_query, [$rule_id]);

                    $passing_percentage = 'N/A';
                    if ($passing_result && pg_num_rows($passing_result) > 0) {
                        $passing_row = pg_fetch_assoc($passing_result);
                        $passing_percentage = $passing_row['min_percentage'] . '%';
                    }
                    ?>

                    <div class="report-footer visible-print-block" style="text-align: right;">
                        <p>A - Absent denotes that the student was absent during the exam for that particular subject.</p>
                        <!-- <p>Minimum passing marks: <?php echo $passing_percentage ?? 'N/A'; ?></p> -->
                    </div>
                <?php }
        } elseif ($exam_type == "" && $student_id == "") {
                ?>
                <div class="noprint">
                    <style>
                        h1 {
                            font-size: 36px;
                            text-align: center;
                            margin-top: 50px;
                        }

                        p {
                            font-size: 24px;
                            text-align: center;
                            margin-top: 20px;
                        }

                        form {
                            margin: 50px auto;
                            width: 400px;
                            border: 2px solid #ccc;
                            padding: 20px;
                            border-radius: 10px;
                        }
                    </style>

                    <h1>Welcome to the Online Result Portal of RSSI NGO</h1>
                    <p>Please enter your Student ID, Exam Name, and Year to view your result.</p>
                </div>
            <?php
        }
            ?>
    </div>
    <script>
        function submit() {
            document.getElementById("formid").click();
            document.lostpasswordform.submit();
        }
    </script>
    <script type="text/javascript" src="https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit"></script>
</body>

</html>