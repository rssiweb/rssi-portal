<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

// Helper function to handle plan update errors
function handlePlanUpdateError($error_message, $updated_fields, $redirect_url = null)
{
    global $field_names_mapping;

    // If no redirect URL provided, create one
    if ($redirect_url === null) {
        $redirect_params = $_GET;
        $redirect_url = $_SERVER['PHP_SELF'] . '?' . http_build_query($redirect_params);
    }

    // Escape the error message for JavaScript - fix for newlines
    $escaped_error = str_replace(
        ["'", "\n"],
        ["\\'", "\\n"],
        $error_message
    );

    if (!empty($updated_fields)) {
        // Convert field names to readable format
        $changedFieldsList = implode(", ", array_map(function ($field) use ($field_names_mapping) {
            return $field_names_mapping[$field] ?? $field;
        }, $updated_fields));

        echo "<script>
            alert('Student details updated successfully. Changed fields: $changedFieldsList\\nPlan update failed: $escaped_error');
            
            // Clear form data in history
            if (window.history.replaceState) {
                window.history.replaceState(null, null, '$redirect_url');
            }
            
            // Redirect preserving all parameters
            setTimeout(function() {
                window.location.href = '$redirect_url';
            }, 100);
        </script>";
    } else {
        echo "<script>
            alert('Plan update failed: $escaped_error');
            
            // Clear form data in history
            if (window.history.replaceState) {
                window.history.replaceState(null, null, '$redirect_url');
            }
            
            // Redirect preserving all parameters
            setTimeout(function() {
                window.location.href = '$redirect_url';
            }, 100);
        </script>";
    }
}

// Helper function for month-based date calculations
function getFirstDayOfMonth($date)
{
    return date('Y-m-01', strtotime($date));
}

function getLastDayOfMonth($date)
{
    return date('Y-m-t', strtotime($date));
}

// Start output buffering to prevent header issues
ob_start();

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// Define permission levels (higher number = higher permission)
$permission_levels = [
    'Admin' => 2,            // Highest level  
    'Offline Manager' => 1,  // Basic level
];

// Get current user's permission level
$current_user_level = isset($permission_levels[$role]) ? $permission_levels[$role] : 0;

// Convenience flag: is current user an Admin?
$isAdmin = ($current_user_level >= 2);

// Define field access with minimum required level
$field_access_levels = [
    'admin_fields' => 2,        // Admin only
    'manager_fields' => 1,      // Offline Manager and above
];

// Define fields for each level
$field_definitions = [
    // Level 2: Admin only fields
    'admin_fields' => [
        'photourl',
        'doa',
    ],

    // Level 1: Manager and above fields
    'manager_fields' => [
        'studentname',
        'dateofbirth',
        'gender',
        'aadhar_available',
        'studentaadhar',
        'guardiansname',
        'relationwithstudent',
        'guardianaadhar',
        'stateofdomicile',
        'postaladdress',
        'permanentaddress',
        'contact',
        'alternate_number',
        'emergency_contact_name',
        'emergency_contact_number',
        'emergency_contact_relation',
        'emailaddress',
        'supporting_doc',
        'student_photo_raw',
        'upload_aadhar_card',
        'caste_document',
        'type_of_admission',
        'category',
        'module',
        'filterstatus',
        'remarks',
        'scode',
        'payment_type',
        'effectivefrom',
        'preferredbranch',
        'class',
        'schooladmissionrequired',
        'nameoftheschool',
        'nameoftheboard',
        'medium',
        'familymonthlyincome',
        'totalnumberoffamilymembers',
        'nameofthesubjects',
        'caste',
    ],
];

// Function to get field's required permission level
function getFieldLevel($field_name, $field_definitions, $field_access_levels)
{
    foreach ($field_definitions as $level_name => $fields) {
        if (in_array($field_name, $fields)) {
            return $field_access_levels[$level_name];
        }
    }
    return 0; // Default to user level
}

// Function to get all fields user can access
function getUserAccessibleFields($user_level, $field_definitions, $field_access_levels)
{
    $accessible_fields = [];

    foreach ($field_definitions as $level_name => $fields) {
        $required_level = $field_access_levels[$level_name];
        if ($user_level >= $required_level) {
            $accessible_fields = array_merge($accessible_fields, $fields);
        }
    }

    return array_unique($accessible_fields);
}

// Get user's accessible fields
$user_accessible_fields = getUserAccessibleFields($current_user_level, $field_definitions, $field_access_levels);

?>
<?php
$search_id = isset($_GET['student_id']) ? $_GET['student_id'] : null;

// Fetch current student data
$sql = "SELECT * FROM rssimyprofile_student WHERE student_id = '$search_id'";
$result = pg_query($con, $sql);
$resultArr = pg_fetch_all($result);

if ($resultArr && count($resultArr) > 0) {
    $currentStudent = $resultArr[0];
}
// Fetch active locations for dropdowns
$locationsList = pg_fetch_all(
    pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = TRUE ORDER BY name")
) ?? [];

// Compute active plan for each student once, so header and Plan tab can reuse it
$activePlanByStudent = [];
if (!empty($resultArr)) {
    $today = date('Y-m-d');
    foreach ($resultArr as $row) {
        if (empty($row['student_id'])) continue;

        $sid = pg_escape_string($con, $row['student_id']);
        $q = "
            SELECT sch.category_type,
                   sch.class,
                   ol.name AS location_name,
                   sch.effective_from
            FROM student_category_history sch
            LEFT JOIN office_locations ol ON sch.location_id = ol.id
            WHERE sch.student_id = '$sid'
              AND sch.is_valid = true
              AND sch.effective_from <= '$today'
              AND (sch.effective_until >= '$today' OR sch.effective_until IS NULL)
            ORDER BY sch.effective_from DESC, sch.created_at DESC
            LIMIT 1
        ";
        $res = pg_query($con, $q);
        $activePlanByStudent[$row['student_id']] = $res && pg_num_rows($res) ? pg_fetch_assoc($res) : null;
    }
}

// Add this mapping array BEFORE form processing
$field_names_mapping = [
    // Basic Details
    'student_id' => 'Student ID',
    'studentname' => 'Student Name',
    'dateofbirth' => 'Date of Birth',
    'gender' => 'Gender',
    'photourl' => 'Photo URL',
    'filterstatus' => 'Status',

    // Identification
    'aadhar_available' => 'Aadhar Card Available',
    'studentaadhar' => 'Aadhar Number',
    'student_photo_raw' => 'Student Photo',
    'upload_aadhar_card' => 'Aadhar Card Upload',

    // Plan & Enrollment
    'type_of_admission' => 'Access Category',
    'category' => 'Category',
    'module' => 'Module',
    'effectivefrom' => 'Effective From',
    'supporting_doc' => 'Supporting Document',
    'remarks' => 'Remarks',
    'scode' => 'Scode',
    'payment_type' => 'Payment Type',
    'division' => 'Division',
    'class' => 'Class',

    // Guardian Info
    'guardiansname' => 'Guardian Name',
    'relationwithstudent' => 'Relation with Student',
    'guardianaadhar' => 'Guardian Aadhar',
    'emergency_contact_name' => 'Emergency Contact Name',
    'emergency_contact_relation' => 'Emergency Contact Relation',
    'emergency_contact_number' => 'Emergency Contact Number',

    // Address Details
    'stateofdomicile' => 'State of Domicile',
    'postaladdress' => 'Current Address',
    'permanentaddress' => 'Permanent Address',

    // Contact Info
    'contact' => 'Telephone Number',
    'alternate_number' => 'Alternate Number',
    'emailaddress' => 'Email Address',

    // Social & Caste
    'caste' => 'Caste',
    'caste_document' => 'Caste Certificate',

    // Education Info
    'schooladmissionrequired' => 'School Admission Required',
    'nameoftheschool' => 'School Name',
    'nameoftheboard' => 'Board Name',
    'medium' => 'Medium',
    'preferredbranch' => 'Preferred Branch',
    'nameofthesubjects' => 'Subjects',

    // Family Info
    'familymonthlyincome' => 'Family Monthly Income',
    'totalnumberoffamilymembers' => 'Total Family Members',

    // System fields
    'updated_by' => 'Updated By',
    'updated_on' => 'Updated On',
];

$required_fields = [
    'studentname',
    'dateofbirth',
    'gender',
    'guardiansname',
    'relationwithstudent',
    'emergency_contact_number',
    'stateofdomicile',
    'postaladdress',
    'permanentaddress',
    'contact',
    'caste',
    'schooladmissionrequired',
    'category',
    'module',
    'filterstatus',
    'preferredbranch',
];

// Create the mapped array
$required_fields_with_names = [];
foreach ($required_fields as $field) {
    // Check if the field exists in your mapping
    if (isset($field_names_mapping[$field])) {
        $required_fields_with_names[$field] = $field_names_mapping[$field];
    }
}

$fields_requiring_approval = [
    'studentname',
    'dateofbirth',
    'contact',
    'student_photo_raw'
];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ==============================================
    // DECLARE REDIRECT URL ONCE - REUSE EVERYWHERE
    // ==============================================
    $redirect_params = $_GET;
    if (!empty($search_id)) {
        $redirect_params['student_id'] = $search_id;
    }
    $redirect_url = $_SERVER['PHP_SELF'] . '?' . http_build_query($redirect_params);
    // ==============================================
    // SERVER-SIDE VALIDATION - ONLY CHECK SUBMITTED FIELDS
    // ==============================================
    $missingFields = [];

    // Check each required field only if it exists in POST
    foreach ($required_fields_with_names as $field => $displayName) {
        // Only validate if this field was submitted in POST
        if (array_key_exists($field, $_POST)) {
            $value = $_POST[$field] ?? '';

            // For select fields
            if (is_array($value)) {
                if (empty($value)) {
                    $missingFields[] = $displayName;
                }
            }
            // For regular inputs
            elseif (trim($value) === '') {
                $missingFields[] = $displayName;
            }
        }
        // If field not in POST at all, don't validate it
        // (user didn't edit/change this field)
    }

    // Also check file uploads if needed
    $file_fields = ['student_photo', 'upload_aadhar_card', 'caste_document', 'supporting_doc'];
    foreach ($file_fields as $file_field) {
        if (isset($_FILES[$file_field]['name']) && empty($_FILES[$file_field]['name'])) {
            // File field was submitted but empty
            if (isset($required_fields_with_names[$file_field])) {
                $missingFields[] = $required_fields_with_names[$file_field];
            }
        }
    }

    if (!empty($missingFields)) {
        $js_message = "Please fill all required fields: " . implode(', ', $missingFields);
        $js_message = str_replace("'", "\\'", $js_message);

        echo "<script>
        alert('$js_message');
        
        // Clear form data in history
        if (window.history.replaceState) {
            window.history.replaceState(null, null, '$redirect_url');
        }
        
        // Redirect back preserving all parameters
        setTimeout(function() {
            window.location.href = '$redirect_url';
        }, 100);
    </script>";
        exit;
    }
    // ==============================================
    // CONTINUE WITH YOUR EXISTING CODE BELOW
    // ==============================================

    // Fetch existing student data
    $query = "SELECT * FROM rssimyprofile_student WHERE student_id = $1";
    $result = pg_query_params($con, $query, [$search_id]);

    if ($result && pg_num_rows($result) > 0) {
        $current_data = pg_fetch_assoc($result);
        $studentname = $current_data['studentname'];

        // Initialize arrays for updates
        $update_fields = [];
        $updated_fields = [];
        $unauthorized_updates = [];
        $pending_approval_fields = [];

        // Process each accessible field
        foreach ($user_accessible_fields as $field) {
            $is_file_field = in_array($field, ['student_photo_raw', 'upload_aadhar_card', 'caste_document', 'supporting_doc']);

            if ($is_file_field) {
                // Handle file upload
                $form_field_name = str_replace('_raw', '', $field); // student_photo_raw → student_photo
                if (!empty($_FILES[$form_field_name]['name'])) {
                    $timestamp = date('Y-m-d H:i:s');
                    $filename = $form_field_name . "_" . $search_id . "_" . $timestamp;

                    $parent_folders = [
                        'student_photo' => '1R1jZmG7xUxX_oaNJaT9gu68IV77zCbg9',
                        'upload_aadhar_card' => '186KMGzX07IohJUhQ72mfHQ6NHiIKV33E',
                        'caste_document' => '186KMGzX07IohJUhQ72mfHQ6NHiIKV33E',
                        'supporting_doc' => '1h2elj3V86Y65RFWkYtIXTJFMwG_KX_gC'
                    ];

                    $parent = $parent_folders[$form_field_name];
                    $doclink = uploadeToDrive($_FILES[$form_field_name], $parent, $filename);

                    if ($doclink) {
                        $new_value = $doclink;
                        $current_value = $current_data[$field] ?? null;

                        // Skip if no change
                        if ($new_value === $current_value) {
                            continue;
                        }

                        $field_level = getFieldLevel($field, $field_definitions, $field_access_levels);
                        $requires_approval = in_array($field, $fields_requiring_approval);

                        if ($current_user_level >= $field_level) {
                            if ($requires_approval && $current_user_level < 2) {
                                // Field requires approval AND user is not Admin
                                $pending_approval_fields[] = $field;
                            } else {
                                // Direct update allowed
                                $update_fields[] = "$field = '$new_value'";
                                $updated_fields[] = $field;
                            }
                        } else {
                            $unauthorized_updates[] = $field;
                        }
                    }
                }
                continue; // Skip to next field
            }

            // Regular field processing
            if (isset($_POST[$field])) {
                $new_value = trim($_POST[$field]) === "" ? null : pg_escape_string($con, trim($_POST[$field]));
                $current_value = $current_data[$field] ?? null;

                // Skip if no change
                if ($new_value === $current_value) {
                    continue;
                }

                $field_level = getFieldLevel($field, $field_definitions, $field_access_levels);
                $requires_approval = in_array($field, $fields_requiring_approval);

                if ($current_user_level >= $field_level) {
                    if ($requires_approval && $current_user_level < 2) {
                        // Field requires approval AND user is not Admin
                        $pending_approval_fields[] = $field;
                    } else {
                        // Direct update allowed
                        $update_fields[] = "$field = " . ($new_value === null ? "NULL" : "'$new_value'");
                        $updated_fields[] = $field;
                    }
                } elseif ($current_user_level >= 1) { // At least manager level
                    // User doesn't have field-level permission
                    $pending_approval_fields[] = $field;
                } else {
                    $unauthorized_updates[] = $field;
                }
            }
        }

        // ==============================================
        // PLAN UPDATE LOGIC (STRICT MODE – DOA SAFE + OVERLAP)
        // ==============================================

        $plan_update_fields = [
            'plan_update_type_of_admission',
            'plan_update_class',
            'plan_update_effective_from_date'
        ];

        $has_plan_update = false;
        foreach ($plan_update_fields as $field) {
            if (!empty($_POST[$field])) {
                $has_plan_update = true;
                break;
            }
        }
        if ($has_plan_update) {

            // ----------------------------------------------
            // INPUT
            // ----------------------------------------------
            $type_of_admission = $_POST['plan_update_type_of_admission'];
            $class             = $_POST['plan_update_class'];
            $remarks           = $_POST['plan_update_remarks'] ?? '';
            $updated_by        = $associatenumber;

            // NEW: location
            $location_id = !empty($_POST['plan_update_location_id'])
                ? (int)$_POST['plan_update_location_id']
                : null;

            $locationName = null;
            if ($location_id) {
                $locRow = pg_fetch_assoc(pg_query(
                    $con,
                    "SELECT name FROM office_locations WHERE id = $location_id AND is_active = TRUE"
                ));
                if (!$locRow) {
                    handlePlanUpdateError("Selected location is invalid or inactive.", $updated_fields);
                    exit;
                }
                $locationName = $locRow['name'];
            }

            // ----------------------------------------------
            // FETCH STUDENT MASTER DATA (only doa needed now)
            // ----------------------------------------------
            $studentRow = pg_fetch_assoc(pg_query(
                $con,
                "SELECT doa
                 FROM rssimyprofile_student
                 WHERE student_id = '$search_id'"
            ));

            if (empty($studentRow['doa'])) {
                handlePlanUpdateError("Date of admission not found.", $updated_fields);
                exit;
            }

            $doa = $studentRow['doa'];

            $doaMonthStart   = date('Y-m-01', strtotime($doa));
            $selectedMonth   = getFirstDayOfMonth($_POST['plan_update_effective_from_date']);
            $effective_from  = $selectedMonth;

            // ----------------------------------------------
            // FETCH CURRENT ACTIVE PLAN FROM HISTORY (source of truth)
            // ----------------------------------------------
            $currentActivePlan = pg_fetch_assoc(pg_query(
                $con,
                "SELECT category_type, class, location_id
                 FROM student_category_history
                 WHERE student_id = '$search_id'
                   AND is_valid = true
                   AND effective_from <= CURRENT_DATE
                   AND (effective_until IS NULL OR effective_until >= CURRENT_DATE)
                 ORDER BY effective_from DESC, created_at DESC
                 LIMIT 1"
            ));

            $currentPlanType   = $currentActivePlan['category_type'] ?? null;
            $currentClass      = $currentActivePlan['class'] ?? null;
            $currentLocationId = isset($currentActivePlan['location_id']) ? (int)$currentActivePlan['location_id'] : 0;

            // ----------------------------------------------
            // VALIDATION: DOA BOUNDARY
            // ----------------------------------------------
            if (strtotime($effective_from) < strtotime($doaMonthStart)) {
                handlePlanUpdateError(
                    "Plan effective date cannot be earlier than admission month.",
                    $updated_fields
                );
                exit;
            }

            // ----------------------------------------------
            // TRANSACTION START
            // ----------------------------------------------
            pg_query($con, "BEGIN");

            try {

                // ----------------------------------------------
                // FETCH PLAN HISTORY COUNT (ALL rows — so invalidated rows don't
                // cause a fresh "default plan" insert)
                // ----------------------------------------------
                $historyCount = (int) pg_fetch_result(
                    pg_query(
                        $con,
                        "SELECT COUNT(*) FROM student_category_history
                         WHERE student_id = '$search_id'"
                    ),
                    0,
                    0
                );

                // ----------------------------------------------
                // STRICT BLOCK: SAME PLAN AS CURRENTLY ACTIVE
                // ----------------------------------------------
                $newLocationId = $location_id ? (int)$location_id : 0;

                if (
                    $currentPlanType !== null &&               // a current active plan exists
                    $type_of_admission === $currentPlanType &&
                    $class === $currentClass &&
                    $newLocationId === $currentLocationId &&
                    strtotime($effective_from) >= strtotime($doaMonthStart)
                ) {
                    handlePlanUpdateError(
                        "Student is already on this plan. No plan change required. " .
                            "Plan: $type_of_admission | Class: $class | Location: " . ($locationName ?? 'N/A'),
                        $updated_fields
                    );
                    pg_query($con, "ROLLBACK");
                    exit;
                }

                // ----------------------------------------------
                // FIRST PLAN + SAME ADMISSION MONTH → USE DOA
                // ----------------------------------------------
                if ($historyCount === 0 && strtotime($selectedMonth) === strtotime($doaMonthStart)) {
                    $effective_from = date('Y-m-d', strtotime($doa));
                }

                // ----------------------------------------------
                // VALIDATION: CLOSED PLAN OVERLAP
                // ----------------------------------------------
                $closedOverlap = pg_query($con, "
        SELECT 1
        FROM student_category_history
        WHERE student_id = '$search_id'
          AND is_valid = true
          AND effective_until IS NOT NULL
          AND DATE '$effective_from' BETWEEN effective_from AND effective_until
        LIMIT 1
    ");
                if (pg_num_rows($closedOverlap) > 0) {
                    handlePlanUpdateError(
                        "This period is already covered by a finalized plan.",
                        $updated_fields
                    );
                    pg_query($con, "ROLLBACK");
                    exit;
                }

                // ----------------------------------------------
                // CREATE DEFAULT PLAN (ONLY WHEN REQUIRED)
                // ----------------------------------------------
                if ($historyCount === 0 && strtotime($selectedMonth) > strtotime($doaMonthStart)) {
                    // Fetch default plan values from the student master (needed for the initial plan row)
                    $masterForDefault = pg_fetch_assoc(pg_query(
                        $con,
                        "SELECT type_of_admission, class, preferredbranch
                        FROM rssimyprofile_student
                        WHERE student_id = '$search_id'"
                    ));

                    $defaultCategory     = $masterForDefault['type_of_admission'] ?? '';
                    $defaultClass        = $masterForDefault['class'] ?? '';
                    $defaultLocationId   = $masterForDefault['preferredbranch'] ?? null;  // already an ID

                    $defaultLocValue = $defaultLocationId ? (int)$defaultLocationId : 'NULL';
                    $doaDate         = date('Y-m-d', strtotime($doa));
                    $prevDay         = date('Y-m-d', strtotime($selectedMonth . ' -1 day'));

                    pg_query($con, "
            INSERT INTO student_category_history (
                student_id,
                category_type,
                class,
                location_id,
                effective_from,
                effective_until,
                created_by,
                is_valid,
                remarks
            ) VALUES (
                '$search_id',
                '" . pg_escape_string($con, $defaultCategory) . "',
                '" . pg_escape_string($con, $defaultClass) . "',
                $defaultLocValue,
                DATE '$doaDate',
                DATE '$prevDay',
                'System',
                true,
                'Default plan created from admission'
            )
        ");
                }

                // ----------------------------------------------
                // HANDLE OVERLAPS / INVALIDATE / CLOSE OPEN PLANS
                // ----------------------------------------------
                $overlapPlansQuery = "
        SELECT *
        FROM student_category_history
        WHERE student_id = '$search_id'
          AND is_valid = true
          AND (
                (effective_until IS NULL AND effective_from < DATE '$effective_from')
                OR effective_from = DATE '$effective_from'
          )
        ORDER BY effective_from ASC
    ";
                $overlapPlansResult = pg_query($con, $overlapPlansQuery);

                while ($plan = pg_fetch_assoc($overlapPlansResult)) {
                    if (strtotime($plan['effective_from']) === strtotime($effective_from)) {
                        // Same start date → invalidate old plan
                        pg_query($con, "
                UPDATE student_category_history
                SET is_valid = false,
                    updated_by = '$updated_by',
                    updated_on = NOW()
                WHERE id = {$plan['id']}
            ");
                    } elseif ($plan['effective_until'] === null) {
                        // Open-ended plan → close one day before new plan
                        $prevDay = date('Y-m-d', strtotime($effective_from . ' -1 day'));
                        pg_query($con, "
                UPDATE student_category_history
                SET effective_until = DATE '$prevDay',
                    updated_by = '$updated_by',
                    updated_on = NOW()
                WHERE id = {$plan['id']}
            ");
                    }
                }

                // ----------------------------------------------
                // INSERT NEW PLAN (OPEN ENDED)
                // ----------------------------------------------
                $newLocValue = $location_id ? (int)$location_id : 'NULL';

                pg_query($con, "
        INSERT INTO student_category_history (
            student_id,
            category_type,
            class,
            location_id,
            effective_from,
            created_by,
            is_valid,
            remarks
        ) VALUES (
            '$search_id',
            '" . pg_escape_string($con, $type_of_admission) . "',
            '" . pg_escape_string($con, $class) . "',
            $newLocValue,
            DATE '$effective_from',
            '$updated_by',
            true,
            '" . pg_escape_string($con, $remarks) . "'
        )
    ");

                // ----------------------------------------------
                // UPDATE STUDENT MASTER (IF CURRENT)
                // ----------------------------------------------
                if (strtotime($effective_from) <= strtotime(date('Y-m-01'))) {
                    $escapedTypeOfAdmission = pg_escape_string($con, $type_of_admission);
                    $escapedClass           = pg_escape_string($con, $class);

                    // FIX: Use location_id (integer) instead of location name (string)
                    $preferredBranchValue = $location_id ? (int)$location_id : 'NULL';

                    pg_query($con, "
        UPDATE rssimyprofile_student
        SET type_of_admission = '$escapedTypeOfAdmission',
            class = '$escapedClass',
            preferredbranch = $preferredBranchValue,
            updated_by = '$updated_by',
            updated_on = NOW()
        WHERE student_id = '$search_id'
    ");
                }

                // ----------------------------------------------
                // COMMIT
                // ----------------------------------------------
                pg_query($con, "COMMIT");
                $updated_fields[] = 'plan_history_updated';
            } catch (Exception $e) {
                pg_query($con, "ROLLBACK");
                handlePlanUpdateError($e->getMessage(), $updated_fields);
                exit;
            }

            // ==============================================
            // END PLAN UPDATE LOGIC
            // ==============================================

        }
        // Handle unauthorized updates
        if (!empty($unauthorized_updates)) {
            $unauthorized_list = implode(", ", $unauthorized_updates);
            echo "<script>
                alert('You are not authorized to update the following fields: $unauthorized_list');
                window.history.back();
            </script>";
            exit;
        }

        // Update database if there are changes
        if (!empty($update_fields)) {
            $update_sql = "UPDATE rssimyprofile_student SET " . implode(", ", $update_fields) .
                ", updated_by = '" . $associatenumber . "', updated_on = NOW() " .
                "WHERE student_id = '$search_id'";

            $update_result = pg_query($con, $update_sql);
            $cmdtuples = pg_affected_rows($update_result);
        }

        // Handle pending approval fields
        if (!empty($pending_approval_fields)) {
            foreach ($pending_approval_fields as $field) {
                $submitted_value = null;

                if (in_array($field, ['student_photo_raw', 'upload_aadhar_card', 'caste_document', 'supporting_doc'])) {
                    // Handle file upload for workflow
                    $form_field_name = str_replace('_raw', '', $field);
                    if (!empty($_FILES[$form_field_name]['name'])) {
                        $timestamp = date('Y-m-d H:i:s');
                        $filename = $form_field_name . "_" . $search_id . "_" . $timestamp;

                        $parent_folders = [
                            'student_photo' => '1R1jZmG7xUxX_oaNJaT9gu68IV77zCbg9',
                            'upload_aadhar_card' => '186KMGzX07IohJUhQ72mfHQ6NHiIKV33E',
                            'caste_document' => '186KMGzX07IohJUhQ72mfHQ6NHiIKV33E',
                            'supporting_doc' => '1h2elj3V86Y65RFWkYtIXTJFMwG_KX_gC'
                        ];

                        $parent = $parent_folders[$form_field_name];
                        $doclink = uploadeToDrive($_FILES[$form_field_name], $parent, $filename);

                        if ($doclink) {
                            $submitted_value = $doclink;
                        }
                    }
                } else {
                    // Handle regular fields
                    $submitted_value = isset($_POST[$field]) ? trim($_POST[$field]) : null;
                    if ($submitted_value === "") {
                        $submitted_value = null;
                    }
                }

                if ($submitted_value !== null) {
                    // Check if there's already a pending request for this field
                    $check_sql = "SELECT workflow_id FROM student_profile_update_workflow 
                          WHERE student_id = $1 
                          AND field_name = $2 
                          AND reviewer_status = 'Pending'";
                    $check_result = pg_query_params($con, $check_sql, [$search_id, $field]);

                    if (pg_num_rows($check_result) > 0) {
                        // Update existing pending request
                        $update_sql = "UPDATE student_profile_update_workflow 
                              SET submitted_value = $1,
                                  submitted_by = $2,
                                  submission_timestamp = NOW()
                              WHERE student_id = $3 
                              AND field_name = $4 
                              AND reviewer_status = 'Pending'";
                        pg_query_params($con, $update_sql, [
                            $submitted_value,
                            $associatenumber,
                            $search_id,
                            $field
                        ]);
                    } else {
                        // Insert new workflow request
                        $current_value = $current_data[$field] ?? null;

                        $insert_sql = "INSERT INTO student_profile_update_workflow 
                              (student_id, field_name, current_value, submitted_value, 
                               submitted_by, submission_timestamp, reviewer_status)
                              VALUES ($1, $2, $3, $4, $5, NOW(), 'Pending')";
                        pg_query_params($con, $insert_sql, [
                            $search_id,
                            $field,
                            $current_value,
                            $submitted_value,
                            $associatenumber
                        ]);
                    }
                }
            }

            $pending_fields_list = implode(", ", array_map(function ($field) use ($field_names_mapping) {
                return $field_names_mapping[$field] ?? $field;
            }, $pending_approval_fields));

            echo "<script>
        alert('Change request has been submitted for review: $pending_fields_list. An administrator will review and approve/reject these changes.');
        
        // Clear form data in history
        if (window.history.replaceState) {
            window.history.replaceState(null, null, '$redirect_url');
        }
        
        // Redirect preserving all parameters
        setTimeout(function() {
            window.location.href = '$redirect_url';
        }, 100);
    </script>";
            exit;
        }

        // Show success message
        $has_any_updates = !empty($update_fields) || in_array('plan_history_updated', $updated_fields);

        if ($has_any_updates) {
            // Use mapping array
            $updated_fields_readable = [];
            foreach ($updated_fields as $field) {
                if ($field !== 'plan_history_updated') {
                    $updated_fields_readable[] = isset($field_names_mapping[$field])
                        ? $field_names_mapping[$field]
                        : $field;
                }
            }

            $updated_list = !empty($updated_fields_readable) ? implode(", ", $updated_fields_readable) : "";

            // Check if plan was updated
            $has_plan_update_msg = in_array('plan_history_updated', $updated_fields) ?
                "\nPlan change has been recorded in history." : "";

            // Construct message
            if (!empty($updated_list) && !empty($has_plan_update_msg)) {
                $message = "The following fields were updated: " . $updated_list . "\n" . $has_plan_update_msg;
            } elseif (!empty($updated_list)) {
                $message = "The following fields were updated: " . $updated_list;
            } elseif (!empty($has_plan_update_msg)) {
                $message = "Plan change has been recorded in history.";
            } else {
                $message = "Changes have been saved.";
            }

            // Escape single quotes and newlines for JavaScript
            $js_message = str_replace(["'", "\n"], ["\\'", "\\n"], $message);

            echo "<script>
        alert('$js_message');
        
        // Clear form data in history
        if (window.history.replaceState) {
            window.history.replaceState(null, null, '$redirect_url');
        }
        
        // Redirect preserving all parameters
        setTimeout(function() {
            window.location.href = '$redirect_url';
        }, 100);
    </script>";
            exit;
        }

        if (empty($update_fields) && empty($pending_approval_fields)) {
            echo "<script>
        alert('No changes were made to the profile.');
        
        // Clear form data in history
        if (window.history.replaceState) {
            window.history.replaceState(null, null, '$redirect_url');
        }
        
        // Redirect back preserving all parameters
        setTimeout(function() {
            window.location.href = '$redirect_url';
        }, 100);
    </script>";
            exit;
        }
    }
}
?>
<?php
// Define card access levels
$card_access_levels = [
    'basic_details' => 1,          // Manager and above
    'identification' => 1,
    'guardian_info' => 1,
    'address_details' => 1,
    'contact_info' => 1,
    'social_caste' => 1,
    'education_info' => 1,
    'family_info' => 1,
    'plan_enrollment' => 1,
    'student_status' => 1,
    'misc' => 1,
    'admin_console' => 2,        // Admin only
];

// Get accessible cards for current user
$accessible_cards = [];
foreach ($card_access_levels as $card => $required_level) {
    if ($current_user_level >= $required_level) {
        $accessible_cards[] = $card;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        /* ---------- Student profile – light, calm layout (same as HRMS) ---------- */
        .hr-look { display: flex; gap: 10px; align-items: center; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 14px; margin-bottom: 14px; flex-wrap: wrap; }
        .hr-look .select2-container { width: 340px !important; max-width: 100%; }
        .select2-container .select2-selection--single { height: 34px; border: 1px solid #dee2e6; border-radius: 9px; padding: 2px 8px; }
        .select2-container--default .select2-selection--single .select2-selection__arrow { height: 32px; }
        .select2-container--default .select2-selection--single .select2-selection__rendered { line-height: 28px; padding-left: 0; }
        .hr-hero { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 20px 22px; margin-bottom: 16px; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 18px; align-items: start; }
        @media (max-width: 991px) { .hr-hero { grid-template-columns: auto minmax(0, 1fr); } .hr-hero .hr-contact { grid-column: 1 / -1; } }
        .profile-img { width: 88px; height: 88px; border-radius: 50%; background: var(--rm-brand-soft); display: flex; align-items: center; justify-content: center; overflow: hidden; border: 3px solid #fff; box-shadow: 0 0 0 1px var(--rm-line); }
        .profile-img-img { width: 100%; height: 100%; object-fit: cover; }
        .initials { font-size: 28px; font-weight: 700; color: var(--rm-brand); }
        .hr-name { font-size: 1.35rem; font-weight: 700; margin: 0; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; color: var(--rm-ink); }
        .hr-sub { color: var(--rm-sub); font-size: .9rem; margin-top: 2px; }
        .hr-facts { display: flex; flex-wrap: wrap; gap: 6px 26px; margin-top: 12px; font-size: .88rem; }
        .hr-facts div span { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); }
        .hr-contact { font-size: .88rem; display: flex; flex-direction: column; gap: 6px; min-width: 220px; }
        .hr-contact div { display: flex; gap: 8px; align-items: center; color: #374151; word-break: break-all; }
        .hr-contact i { color: #94a3b8; }

        .hr-layout { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 18px; align-items: start; }
        @media (max-width: 767px) { .hr-layout { grid-template-columns: 1fr; } }
        .sidebar_two { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 8px; position: sticky; top: 76px; }
        #sidebar_two .nav-link, #mobile-menu-items .nav-link { color: #475569; padding: 9px 12px; border-radius: 9px; font-size: .9rem; font-weight: 600; border-left: 0; }
        #sidebar_two .nav-link:hover { background: var(--rm-soft); color: var(--rm-ink); }
        #sidebar_two .nav-link.active, #mobile-menu-items .nav-link.active { background: var(--rm-brand-soft); color: var(--rm-brand); }
        #mobileAccordion { margin-bottom: 12px; }
        #mobileAccordion .accordion-item { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); overflow: hidden; }
        .accordion-body { padding: 8px; }
        .content { min-width: 0; padding: 0; background: transparent; }
        .tab-pane { display: none; }
        .tab-pane.active { display: block; }

        .content .card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); box-shadow: none; margin-bottom: 16px; overflow: visible; }
        .content .card-header { background: #fff; border-bottom: 1px solid #eef1f5; padding: 13px 18px; font-weight: 650; font-size: .98rem; color: var(--rm-ink); display: flex; align-items: center; gap: 10px; border-radius: var(--rm-radius) var(--rm-radius) 0 0; }
        .content .card.editing { border-color: #b9cdf6; box-shadow: 0 0 0 3px rgba(53, 103, 214, .08); }
        .content .card.editing .card-header { background: #f7f9ff; }
        .content .card-body { padding: 6px 18px 10px; }
        .hr-acts { margin-left: auto; display: flex; gap: 6px; align-items: center; }
        .edit-icon, .save-icon, .hr-cancel { cursor: pointer; font-size: .82rem; font-weight: 600; border-radius: 8px; padding: 4px 12px; line-height: 1.5; user-select: none; }
        .edit-icon { color: #475569; border: 1px solid var(--rm-line); background: #fff; }
        .edit-icon:hover { color: var(--rm-brand); border-color: #cfdcf8; background: var(--rm-brand-soft); }
        .save-icon { color: #fff; background: var(--rm-brand); border: 1px solid var(--rm-brand); }
        .save-icon:hover { background: var(--rm-brand-hover); }
        .hr-cancel { display: none; border: 1px solid transparent; background: none; color: var(--rm-sub); }
        .hr-cancel:hover { color: var(--rm-ink); background: var(--rm-soft); }
        .card.editing .hr-cancel { display: inline-block; }
        .info-icon { cursor: pointer; color: var(--rm-sub); width: 30px; height: 30px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; }
        .info-icon:hover { background: var(--rm-soft); color: var(--rm-brand); }

        .content .table { margin: 0; }
        .content .table > tbody > tr > td { padding: 10px 0; border-bottom: 1px solid #f1f4f8; vertical-align: top; background: transparent; }
        .content .table > tbody > tr:last-child > td { border-bottom: 0; }
        .content .table > tbody > tr > td:first-child { width: 34%; padding-right: 16px; }
        .content .table > tbody > tr > td:first-child label { color: var(--rm-sub); font-size: .84rem; font-weight: 500; margin: 0; }
        .content .table > tbody > tr > td:last-child { color: var(--rm-ink); font-size: .92rem; word-break: break-word; }
        .content .table .form-control, .content .table .form-select { max-width: 520px; }
        .content .table td > span[id$="Text"]:empty::after { content: '—'; color: #c3cbd6; }
        .content .table p { margin-bottom: .25rem; }
        .form-check { margin-bottom: 10px; }
        .input-group .select2-container { flex: 1 1 auto; width: 1% !important; }
        @media (max-width: 575px) {
            .content .table > tbody > tr > td { display: block; width: 100% !important; padding: 2px 0; border: 0; }
            .content .table > tbody > tr > td:first-child { padding-top: 10px; }
            .content .table > tbody > tr { border-bottom: 1px solid #f1f4f8; display: block; padding-bottom: 8px; }
        }
        .modal-header.bg-primary { background: #fff !important; color: var(--rm-ink) !important; border-bottom: 1px solid var(--rm-line); }
        .modal-header.bg-primary .btn-close-white { filter: none; }
    </style>
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div><!-- End Page Title -->

        <section class="section">
            <form method="GET" action="" class="hr-look">
                <label for="student_id" class="fw-semibold mb-0"><i class="bi bi-search"></i> Student</label>
                <select class="form-select" id="student_id" name="student_id" required style="width: 100%;">
                    <?php if (!empty($_GET['student_id'])): ?>
                        <option value="<?= htmlspecialchars($_GET['student_id']) ?>" selected><?= htmlspecialchars($_GET['student_id']) ?></option>
                    <?php endif; ?>
                </select>
                <button class="btn btn-primary btn-sm" type="submit">Open profile</button>
                <a href="student.php" class="btn btn-light btn-sm ms-auto"><i class="bi bi-people"></i> Student list</a>
            </form>

            <?php if ($search_id && !$resultArr): ?>
                <div class="alert alert-warning">No student found with ID <?= htmlspecialchars($search_id) ?>.</div>
            <?php elseif (!$search_id): ?>
                <div class="rm-stat rm-empty"><i class="bi bi-person-vcard"></i>Search for a student above to open their profile.</div>
            <?php endif; ?>

            <?php foreach ($resultArr as $array):
                $activePlan = $activePlanByStudent[$array['student_id']] ?? null;
                $displayClass    = $activePlan['class']         ?? null;
                $displayCategory = $activePlan['category_type'] ?? null;
                $displayLocation = $activePlan['location_name'] ?? null;
                $st = (string)($array['filterstatus'] ?? '');
                $initials = strtoupper(mb_substr((string)$array['studentname'], 0, 1) . mb_substr((string)strrchr((string)$array['studentname'], ' '), 1, 1));
            ?>
                <!-- Profile header -->
                <div class="hr-hero header_two">
                    <div class="profile-img">
                        <?php if (!empty($array['photourl'])): ?>
                            <img src="<?= htmlspecialchars($array['photourl'], ENT_QUOTES) ?>" alt="Student photo" class="profile-img-img" onerror="this.outerHTML='<span class=&quot;initials&quot;><?= htmlspecialchars($initials, ENT_QUOTES) ?></span>'">
                        <?php else: ?>
                            <span class="initials"><?= htmlspecialchars($initials) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="primary-details">
                        <h2 class="hr-name">
                            <?= htmlspecialchars($array['studentname']) ?>
                            <?php if (in_array('student_status', $accessible_cards)): ?>
                                <span class="rm-pill <?= $st === 'Active' ? 'ok' : ($st === 'Inactive' ? 'bad' : 'wait') ?>" title="<?= !empty($array['effectivefrom']) ? 'Since ' . htmlspecialchars(date('d M Y', strtotime($array['effectivefrom']))) : '' ?>"><?= htmlspecialchars($st ?: 'Pending') ?><?= !empty($array['effectivefrom']) ? ' · since ' . htmlspecialchars(date('d M Y', strtotime($array['effectivefrom']))) : '' ?></span>
                            <?php endif; ?>
                        </h2>
                        <div class="hr-sub"><?= htmlspecialchars($array['student_id']) ?><?= !empty($array['category']) ? ' · ' . htmlspecialchars($array['category']) : '' ?><?= !empty($array['gender']) ? ' · ' . htmlspecialchars($array['gender']) : '' ?><?php if (!empty($array['dateofbirth'])): ?> · <?= (new DateTime($array['dateofbirth']))->diff(new DateTime())->y ?> yrs<?php endif; ?></div>
                        <div class="hr-facts">
                            <div><span>Class</span><?= $displayClass !== null ? htmlspecialchars($displayClass) : '<span class="text-muted" style="text-transform:none;letter-spacing:0;font-size:.88rem;display:inline">Class not tagged</span>' ?></div>
                            <div><span>Plan</span><?= $displayCategory !== null ? htmlspecialchars($displayCategory) : '<span class="text-muted" style="text-transform:none;letter-spacing:0;font-size:.88rem;display:inline">No active plan</span>' ?></div>
                            <div><span>Admitted</span><?= !empty($array['doa']) ? htmlspecialchars(date('d M Y', strtotime($array['doa']))) : '—' ?></div>
                            <div><span>Location</span><?= $displayLocation !== null ? htmlspecialchars($displayLocation) : '—' ?></div>
                        </div>
                    </div>
                    <div class="contact-info hr-contact">
                        <div><i class="bi bi-telephone"></i><?= htmlspecialchars($array['contact'] ?? '') ?: 'No contact' ?></div>
                        <div><i class="bi bi-envelope"></i><?= htmlspecialchars($array['emailaddress'] ?? '') ?: 'No email' ?></div>
                        <?php require_once __DIR__ . '/../../util/student_portal.php';
                        if (srl_can_create($con, (string)$associatenumber, $role ?? null, $filterstatus ?? null)): ?>
                            <div><i class="bi bi-key"></i><a href="student_password_links.php?q=<?= urlencode((string)$array['student_id']) ?>">Password reset link</a></div>
                        <?php endif; ?>
                        <div><i class="bi bi-geo-alt"></i><?= $displayLocation !== null ? htmlspecialchars($displayLocation) : 'No location found' ?></div>
                    </div>
                </div>

                <!-- Menu for phones -->
                <div class="d-md-none accordion" id="mobileAccordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingMenu">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#menuCollapse" aria-expanded="false" aria-controls="menuCollapse">Menu</button>
                        </h2>
                        <div id="menuCollapse" class="accordion-collapse collapse" aria-labelledby="headingMenu" data-bs-parent="#mobileAccordion">
                            <div class="accordion-body">
                                <ul id="mobile-menu-items" class="nav flex-column"></ul>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="hr-layout">
                    <div class="sidebar_two d-none d-md-block" id="sidebar_two">
<ul class="nav flex-column" id="sidebar-menu">
                                                <?php if (in_array('basic_details', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link active" href="#basic_details" data-bs-toggle="tab">Basic Details</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('identification', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#identification" data-bs-toggle="tab">Identification</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('plan_enrollment', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#plan_enrollment" data-bs-toggle="tab">Plan & Enrollment</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('guardian_info', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#guardian_info" data-bs-toggle="tab">Guardian Info</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('address_details', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#address_details" data-bs-toggle="tab">Address Details</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('contact_info', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#contact_info" data-bs-toggle="tab">Contact Info</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('social_caste', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#social_caste" data-bs-toggle="tab">Social & Caste</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('education_info', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#education_info" data-bs-toggle="tab">Education Info</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('family_info', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#family_info" data-bs-toggle="tab">Family Info</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('student_status', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#student_status" data-bs-toggle="tab">Student Status</a>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if (in_array('misc', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#misc" data-bs-toggle="tab">Miscellaneous Information</a>
                                                    </li>
                                                <?php endif; ?>

                                                <?php if (in_array('admin_console', $accessible_cards)): ?>
                                                    <li class="nav-item">
                                                        <a class="nav-link" href="#admin_console" data-bs-toggle="tab">Admin console</a>
                                                    </li>
                                                <?php endif; ?>
                                            </ul>
                    </div>

                    <div class="content tab-content">
                                            <form name="studentProfileForm" id="studentProfileForm" action="#" method="post" enctype="multipart/form-data">
                                                <!-- Basic Details Tab -->
                                                <div id="basic_details" class="tab-pane active" role="tabpanel">
                                                    <div class="card" id="basic_details_card">
                                                        <div class="card-header">
                                                            Basic Details
                                                            <?php if (in_array('basic_details', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('basic_details_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('basic_details_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('basic_details_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="student_id">Student ID:</label></td>
                                                                            <td>
                                                                                <?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="studentname">Student Name:</label></td>
                                                                            <td>
                                                                                <span id="studentnameText"><?php echo htmlspecialchars((string)($array['studentname'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('studentname', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="studentname" id="studentname"
                                                                                        value="<?php echo htmlspecialchars((string)($array['studentname'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="dateofbirth">Date of Birth:</label></td>
                                                                            <td>
                                                                                <span id="dateofbirthText">
                                                                                    <?php echo !empty($array['dateofbirth']) ? date('d/m/Y', strtotime($array['dateofbirth'])) : ''; ?>
                                                                                </span>
                                                                                <?php if (in_array('dateofbirth', $user_accessible_fields)): ?>
                                                                                    <input type="date" name="dateofbirth" id="dateofbirth"
                                                                                        value="<?php echo htmlspecialchars((string)($array['dateofbirth'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="age">Age:</label></td>
                                                                            <td>
                                                                                <?php
                                                                                if (!empty($array['dateofbirth'])) {
                                                                                    $birthDate = new DateTime($array['dateofbirth']);
                                                                                    $today = new DateTime();
                                                                                    $age = $today->diff($birthDate)->y;
                                                                                    echo $age . " years";
                                                                                } else {
                                                                                    echo 'N/A';
                                                                                }
                                                                                ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="gender">Gender:</label></td>
                                                                            <td>
                                                                                <span id="genderText"><?php echo htmlspecialchars((string)($array['gender'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('gender', $user_accessible_fields)): ?>
                                                                                    <select name="gender" id="gender" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Gender</option>
                                                                                        <option value="Male" <?php echo $array['gender'] == 'Male' ? 'selected' : ''; ?>>Male</option>
                                                                                        <option value="Female" <?php echo $array['gender'] == 'Female' ? 'selected' : ''; ?>>Female</option>
                                                                                        <option value="Binary" <?php echo $array['gender'] == 'Binary' ? 'selected' : ''; ?>>Binary</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Identification Tab -->
                                                <div id="identification" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="identification_card">
                                                        <div class="card-header">
                                                            Identification
                                                            <?php if (in_array('identification', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('identification_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('identification_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('identification_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="aadhar_available">Aadhar Card Available:</label></td>
                                                                            <td>
                                                                                <span id="aadhar_availableText"><?php echo htmlspecialchars((string)($array['aadhar_available'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('aadhar_available', $user_accessible_fields)): ?>
                                                                                    <select name="aadhar_available" id="aadhar_available" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select</option>
                                                                                        <option value="Yes" <?php echo $array['aadhar_available'] == 'Yes' ? 'selected' : ''; ?>>Yes</option>
                                                                                        <option value="No" <?php echo $array['aadhar_available'] == 'No' ? 'selected' : ''; ?>>No</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="studentaadhar">Aadhar of Student:</label></td>
                                                                            <td>
                                                                                <span id="studentaadharText"><?php echo htmlspecialchars((string)($array['studentaadhar'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('studentaadhar', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="studentaadhar" id="studentaadhar"
                                                                                        value="<?php echo htmlspecialchars((string)($array['studentaadhar'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        pattern="\d{12}" title="12-digit Aadhar number">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label>Upload Student Photo:</label></td>
                                                                            <td>
                                                                                <?php if (in_array('student_photo_raw', $user_accessible_fields) && in_array('identification', $accessible_cards)): ?>
                                                                                    <input type="file" name="student_photo" id="student_photo"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        accept="image/*" onchange="compressImageBeforeUpload(this)">
                                                                                <?php endif; ?>
                                                                                <?php if (!empty($array['student_photo_raw'])): ?>
                                                                                    <a href="<?php echo htmlspecialchars((string)($array['student_photo_raw'] ?? ''), ENT_QUOTES); ?>" target="_blank">View Current Photo</a><br>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label>Upload Aadhar Card:</label></td>
                                                                            <td>
                                                                                <?php if (in_array('upload_aadhar_card', $user_accessible_fields) && in_array('identification', $accessible_cards)): ?>
                                                                                    <input type="file" name="upload_aadhar_card" id="upload_aadhar_card"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        accept=".pdf,.jpg,.jpeg,.png" onchange="compressImageBeforeUpload(this)">
                                                                                <?php endif; ?>
                                                                                <?php if (!empty($array['upload_aadhar_card'])): ?>
                                                                                    <a href="<?php echo htmlspecialchars((string)($array['upload_aadhar_card'] ?? ''), ENT_QUOTES); ?>" target="_blank">View Aadhar Card</a><br>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Plan & Enrollment Tab -->
                                                <?php if (in_array('plan_enrollment', $accessible_cards)): ?>
                                                    <div id="plan_enrollment" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="plan_enrollment_card">
                                                            <div class="card-header d-flex align-items-center gap-2">
                                                                <span class="me-auto">Plan & Enrollment Information</span>

                                                                

                                                                <span class="info-icon" role="button" tabindex="0"
                                                                    data-bs-toggle="modal"
                                                                    data-bs-target="#planUpdateGuideModal"
                                                                    title="View Plan Update Guide">
                                                                    <i class="bi bi-info-circle"></i>
                                                                </span>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label>Current Plan:</label></td>
                                                                                <td>
                                                                                    <div class="d-flex align-items-center">
                                                                                        <div class="flex-grow-1">
                                                                                            <?php
                                                                                            // No defaults from master — we want explicit "not found" states
                                                                                            $currentCategory        = null;
                                                                                            $currentClass           = null;
                                                                                            $currentLocationName    = null;
                                                                                            $effectiveDateFormatted = null;
                                                                                            $hasFuturePlan          = false;

                                                                                            if (!empty($array['student_id'])) {
                                                                                                $currentDate = date('Y-m-d');

                                                                                                // Fetch current active plan, joining location name if present
                                                                                                $currentPlanQuery = "
                                                                                                    SELECT sch.category_type,
                                                                                                        sch.class,
                                                                                                        sch.effective_from,
                                                                                                        ol.name AS location_name
                                                                                                    FROM student_category_history sch
                                                                                                    LEFT JOIN office_locations ol ON sch.location_id = ol.id
                                                                                                    WHERE sch.student_id = '" . pg_escape_string($con, $array['student_id']) . "'
                                                                                                    AND sch.is_valid = true
                                                                                                    AND sch.effective_from <= '$currentDate'
                                                                                                    AND (sch.effective_until >= '$currentDate' OR sch.effective_until IS NULL)
                                                                                                    ORDER BY sch.effective_from DESC, sch.created_at DESC
                                                                                                    LIMIT 1
                                                                                                ";

                                                                                                $currentResult = pg_query($con, $currentPlanQuery);
                                                                                                if ($currentRow = pg_fetch_assoc($currentResult)) {
                                                                                                    $currentCategory        = $currentRow['category_type'];
                                                                                                    $currentClass           = $currentRow['class'];
                                                                                                    $currentLocationName    = $currentRow['location_name'];
                                                                                                    $effectiveDateFormatted = date('F Y', strtotime($currentRow['effective_from']));
                                                                                                }

                                                                                                // Check for future plans
                                                                                                $futurePlanQuery = "
                                                                                                    SELECT 1 FROM student_category_history
                                                                                                    WHERE student_id = '" . pg_escape_string($con, $array['student_id']) . "'
                                                                                                    AND is_valid = true
                                                                                                    AND effective_from > '$currentDate'
                                                                                                    LIMIT 1
                                                                                                ";
                                                                                                $futureResult = pg_query($con, $futurePlanQuery);
                                                                                                $hasFuturePlan = (pg_num_rows($futureResult) > 0);
                                                                                                // Udaan (government-school students) needs eligibility proof: current or upcoming plan
                                                                                                $udaanRes = pg_query_params($con, "SELECT 1 FROM student_category_history WHERE student_id = $1 AND is_valid = true AND category_type ILIKE '%udaan%' AND (effective_until IS NULL OR effective_until >= CURRENT_DATE) LIMIT 1", [$array['student_id']]);
                                                                                                $isUdaan = $udaanRes && pg_num_rows($udaanRes) > 0;
                                                                                            }
                                                                                            ?>

                                                                                            <?php if ($currentCategory !== null): ?>
                                                                                                <p class="mb-1">
                                                                                                    <strong>Access Category:</strong>
                                                                                                    <span id="current-admission-display">
                                                                                                        <?php echo htmlspecialchars($currentCategory); ?>
                                                                                                    </span>
                                                                                                </p>
                                                                                                <p class="mb-1">
                                                                                                    <strong>Class:</strong>
                                                                                                    <span id="current-class-display"><?php echo htmlspecialchars($currentClass ?? 'No class found'); ?></span>
                                                                                                </p>
                                                                                                <p class="mb-1">
                                                                                                    <strong>Location:</strong>
                                                                                                    <span id="current-location-display"><?php echo htmlspecialchars($currentLocationName ?? 'No location found'); ?></span>
                                                                                                </p>
                                                                                                <p class="mb-1">
                                                                                                    <strong>Effective From:</strong>
                                                                                                    <span id="current-effective-date-display">
                                                                                                        <?php echo htmlspecialchars($effectiveDateFormatted); ?>
                                                                                                        <?php if ($hasFuturePlan): ?>
                                                                                                            <span class="badge bg-warning text-dark ms-2" title="Future plan exists">
                                                                                                                <i class="bi bi-clock"></i> Pending Change
                                                                                                            </span>
                                                                                                        <?php endif; ?>
                                                                                                    </span>
                                                                                                    <small class="text-muted">(Plan will be applied to <?php echo htmlspecialchars($effectiveDateFormatted); ?> month's feesheet)</small>
                                                                                                </p>
                                                                                            <?php else: ?>
                                                                                                <p class="mb-1 text-muted">
                                                                                                    <i class="bi bi-info-circle me-1"></i>
                                                                                                    <strong>No active plan found.</strong>
                                                                                                </p>
                                                                                            <?php endif; ?>
                                                                                        </div>
                                                                                        <div class="ms-3 d-flex flex-wrap gap-2 justify-content-end align-self-start">
                                                                                            <?php if (in_array('plan_enrollment', $accessible_cards)): ?>
                                                                                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#updatePlanModal-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">
                                                                                                    Update Plan
                                                                                                </button>
                                                                                                <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#planHistoryModal-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">
                                                                                                    View History
                                                                                                </button>
                                                                                            <?php endif; ?>
                                                                                        </div>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                            <?php
                                                                            $udaanDoc = (string)($array['supporting_doc'] ?? '');
                                                                            $isUdaan = $isUdaan ?? false;
                                                                            $canUploadProof = in_array('supporting_doc', $user_accessible_fields);
                                                                            if ($isUdaan || $udaanDoc !== ''): ?>
                                                                            <tr>
                                                                                <td><label>Udaan eligibility proof:</label><div class="rm-meta">Government school ID or admission slip</div></td>
                                                                                <td>
                                                                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                                                                        <?php if ($udaanDoc !== ''): ?>
                                                                                            <a href="<?= htmlspecialchars($udaanDoc, ENT_QUOTES) ?>" target="_blank" rel="noopener" class="btn btn-light btn-sm"><i class="bi bi-file-earmark-check"></i> View proof</a>
                                                                                        <?php elseif ($isUdaan): ?>
                                                                                            <span class="rm-pill wait"><i class="bi bi-exclamation-circle"></i> Proof missing</span>
                                                                                        <?php endif; ?>
                                                                                        <?php if ($canUploadProof): ?>
                                                                                            <button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('udaanProofFile').click()"><i class="bi bi-upload"></i> <?= $udaanDoc !== '' ? 'Replace' : 'Upload proof' ?></button>
                                                                                            <span class="rm-meta" id="udaanProofName"></span>
                                                                                            <button type="submit" form="udaanProofForm" class="btn btn-primary btn-sm" id="udaanProofSave" hidden><i class="bi bi-check2"></i> Save proof</button>
                                                                                        <?php endif; ?>
                                                                                    </div>
                                                                                    <?php if (!$isUdaan && $udaanDoc !== ''): ?><div class="rm-meta mt-1">The student is not on a Udaan plan now; this file was uploaded earlier.</div><?php endif; ?>
                                                                                    <?php if ($canUploadProof && $udaanDoc !== ''): ?><div class="rm-meta mt-1">Replacing it overwrites the saved link.</div><?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <?php endif; ?>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Guardian Information Tab -->
                                                <div id="guardian_info" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="guardian_info_card">
                                                        <div class="card-header">
                                                            Guardian / Parent Information
                                                            <?php if (in_array('guardian_info', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('guardian_info_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('guardian_info_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('guardian_info_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="guardiansname">Guardian's Name:</label></td>
                                                                            <td>
                                                                                <span id="guardiansnameText"><?php echo htmlspecialchars((string)($array['guardiansname'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('guardiansname', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="guardiansname" id="guardiansname"
                                                                                        value="<?php echo htmlspecialchars((string)($array['guardiansname'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="relationwithstudent">Relation with Student:</label></td>
                                                                            <td>
                                                                                <span id="relationwithstudentText"><?php echo htmlspecialchars((string)($array['relationwithstudent'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('relationwithstudent', $user_accessible_fields)): ?>
                                                                                    <select name="relationwithstudent" id="relationwithstudent" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Relation</option>
                                                                                        <option value="Mother" <?php echo $array['relationwithstudent'] == 'Mother' ? 'selected' : ''; ?>>Mother</option>
                                                                                        <option value="Father" <?php echo $array['relationwithstudent'] == 'Father' ? 'selected' : ''; ?>>Father</option>
                                                                                        <option value="Spouse" <?php echo $array['relationwithstudent'] == 'Spouse' ? 'selected' : ''; ?>>Spouse</option>
                                                                                        <option value="Other" <?php echo $array['relationwithstudent'] == 'Other' ? 'selected' : ''; ?>>Other</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="guardianaadhar">Aadhar of Guardian:</label></td>
                                                                            <td>
                                                                                <span id="guardianaadharText"><?php echo htmlspecialchars((string)($array['guardianaadhar'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('guardianaadhar', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="guardianaadhar" id="guardianaadhar"
                                                                                        value="<?php echo htmlspecialchars((string)($array['guardianaadhar'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        pattern="\d{12}" title="12-digit Aadhar number">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="emergency_contact_name">Emergency Contact Name:</label></td>
                                                                            <td>
                                                                                <span id="emergency_contact_nameText"><?php echo htmlspecialchars((string)($array['emergency_contact_name'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('emergency_contact_name', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="emergency_contact_name" id="emergency_contact_name"
                                                                                        value="<?php echo htmlspecialchars((string)($array['emergency_contact_name'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="emergency_contact_relation">Relation:</label></td>
                                                                            <td>
                                                                                <span id="emergency_contact_relationText"><?php echo htmlspecialchars((string)($array['emergency_contact_relation'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('emergency_contact_relation', $user_accessible_fields)): ?>
                                                                                    <select name="emergency_contact_relation" id="emergency_contact_relation" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Relation</option>
                                                                                        <option value="Father" <?php echo $array['emergency_contact_relation'] == 'Father' ? 'selected' : ''; ?>>Father</option>
                                                                                        <option value="Mother" <?php echo $array['emergency_contact_relation'] == 'Mother' ? 'selected' : ''; ?>>Mother</option>
                                                                                        <option value="Guardian" <?php echo $array['emergency_contact_relation'] == 'Guardian' ? 'selected' : ''; ?>>Guardian</option>
                                                                                        <option value="Brother" <?php echo $array['emergency_contact_relation'] == 'Brother' ? 'selected' : ''; ?>>Brother</option>
                                                                                        <option value="Sister" <?php echo $array['emergency_contact_relation'] == 'Sister' ? 'selected' : ''; ?>>Sister</option>
                                                                                        <option value="Other" <?php echo $array['emergency_contact_relation'] == 'Other' ? 'selected' : ''; ?>>Other</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="emergency_contact_number">Emergency Contact Number:</label></td>
                                                                            <td>
                                                                                <span id="emergency_contact_numberText"><?php echo htmlspecialchars((string)($array['emergency_contact_number'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('emergency_contact_number', $user_accessible_fields)): ?>
                                                                                    <input type="tel" name="emergency_contact_number" id="emergency_contact_number"
                                                                                        value="<?php echo htmlspecialchars((string)($array['emergency_contact_number'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        pattern="\d{10}" maxlength="10">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Address Details Tab -->
                                                <div id="address_details" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="address_details_card">
                                                        <div class="card-header">
                                                            Address Details
                                                            <?php if (in_array('address_details', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('address_details_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('address_details_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('address_details_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="stateofdomicile">State of Domicile:</label></td>
                                                                            <td>
                                                                                <span id="stateofdomicileText"><?php echo htmlspecialchars((string)($array['stateofdomicile'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('stateofdomicile', $user_accessible_fields)): ?>
                                                                                    <select name="stateofdomicile" id="stateofdomicile" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select State</option>
                                                                                        <option value="Uttar Pradesh" <?php echo $array['stateofdomicile'] == 'Uttar Pradesh' ? 'selected' : ''; ?>>Uttar Pradesh</option>
                                                                                        <option value="West Bengal" <?php echo $array['stateofdomicile'] == 'West Bengal' ? 'selected' : ''; ?>>West Bengal</option>
                                                                                        <!-- Add more states as needed -->
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="postaladdress">Current Address:</label></td>
                                                                            <td>
                                                                                <span id="postaladdressText"><?php echo htmlspecialchars((string)($array['postaladdress'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('postaladdress', $user_accessible_fields)): ?>
                                                                                    <textarea name="postaladdress" id="postaladdress" class="form-control"
                                                                                        rows="3" disabled style="display:none;"><?php echo htmlspecialchars((string)($array['postaladdress'] ?? ''), ENT_QUOTES); ?></textarea>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="permanentaddress">Permanent Address:</label></td>
                                                                            <td>
                                                                                <span id="permanentaddressText"><?php echo htmlspecialchars((string)($array['permanentaddress'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('permanentaddress', $user_accessible_fields)): ?>
                                                                                    <textarea name="permanentaddress" id="permanentaddress" class="form-control"
                                                                                        rows="3" disabled style="display:none;"><?php echo htmlspecialchars((string)($array['permanentaddress'] ?? ''), ENT_QUOTES); ?></textarea>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td colspan="2">
                                                                                <?php if (in_array('address_details', $accessible_cards) && in_array('postaladdress', $user_accessible_fields) && in_array('permanentaddress', $user_accessible_fields)): ?>
                                                                                    <div class="form-check" style="display:none;" id="sameAddressCheckbox">
                                                                                        <input class="form-check-input" type="checkbox" id="same_address"
                                                                                            onclick="copyAddress()">
                                                                                        <label class="form-check-label" for="same_address">
                                                                                            Same as current address
                                                                                        </label>
                                                                                    </div>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Contact Information Tab -->
                                                <div id="contact_info" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="contact_info_card">
                                                        <div class="card-header">
                                                            Contact Information
                                                            <?php if (in_array('contact_info', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('contact_info_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('contact_info_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('contact_info_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="contact">Telephone Number:</label></td>
                                                                            <td>
                                                                                <span id="contactText"><?php echo htmlspecialchars((string)($array['contact'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('contact', $user_accessible_fields)): ?>
                                                                                    <input type="tel" name="contact" id="contact"
                                                                                        value="<?php echo htmlspecialchars((string)($array['contact'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        pattern="\d{10}" maxlength="10">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="alternate_number">Alternate Number:</label></td>
                                                                            <td>
                                                                                <span id="alternate_numberText"><?php echo htmlspecialchars((string)($array['alternate_number'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('alternate_number', $user_accessible_fields)): ?>
                                                                                    <input type="tel" name="alternate_number" id="alternate_number"
                                                                                        value="<?php echo htmlspecialchars((string)($array['alternate_number'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        pattern="\d{10}" maxlength="10">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="emailaddress">Email Address:</label></td>
                                                                            <td>
                                                                                <span id="emailaddressText"><?php echo htmlspecialchars((string)($array['emailaddress'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('emailaddress', $user_accessible_fields)): ?>
                                                                                    <input type="email" name="emailaddress" id="emailaddress"
                                                                                        value="<?php echo htmlspecialchars((string)($array['emailaddress'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Social & Caste Tab -->
                                                <div id="social_caste" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="social_caste_card">
                                                        <div class="card-header">
                                                            Social & Caste Information
                                                            <?php if (in_array('social_caste', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('social_caste_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('social_caste_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('social_caste_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="caste">Caste:</label></td>
                                                                            <td>
                                                                                <span id="casteText"><?php echo htmlspecialchars((string)($array['caste'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('caste', $user_accessible_fields)): ?>
                                                                                    <select name="caste" id="caste" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Caste</option>
                                                                                        <option value="General" <?php echo $array['caste'] == 'General' ? 'selected' : ''; ?>>General</option>
                                                                                        <option value="SC" <?php echo $array['caste'] == 'SC' ? 'selected' : ''; ?>>Scheduled Caste (SC)</option>
                                                                                        <option value="ST" <?php echo $array['caste'] == 'ST' ? 'selected' : ''; ?>>Scheduled Tribe (ST)</option>
                                                                                        <option value="OBC" <?php echo $array['caste'] == 'OBC' ? 'selected' : ''; ?>>Other Backward Class (OBC)</option>
                                                                                        <option value="EWS" <?php echo $array['caste'] == 'EWS' ? 'selected' : ''; ?>>Economically Weaker Section (EWS)</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label>Caste Certificate:</label></td>
                                                                            <td>
                                                                                <?php if (in_array('caste_document', $user_accessible_fields)): ?>
                                                                                    <input type="file" name="caste_document" id="caste_document"
                                                                                        class="form-control" disabled style="display:none;"
                                                                                        accept=".pdf,.jpg,.jpeg,.png" onchange="compressImageBeforeUpload(this)">
                                                                                <?php endif; ?>
                                                                                <?php if (!empty($array['caste_document'])): ?>
                                                                                    <a href="<?php echo htmlspecialchars((string)($array['caste_document'] ?? ''), ENT_QUOTES); ?>" target="_blank">View Certificate</a><br>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Education Information Tab -->
                                                <div id="education_info" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="education_info_card">
                                                        <div class="card-header">
                                                            Education Information
                                                            <?php if (in_array('education_info', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('education_info_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('education_info_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('education_info_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="schooladmissionrequired">School Admission Required:</label></td>
                                                                            <td>
                                                                                <span id="schooladmissionrequiredText"><?php echo htmlspecialchars((string)($array['schooladmissionrequired'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('schooladmissionrequired', $user_accessible_fields)): ?>
                                                                                    <select name="schooladmissionrequired" id="schooladmissionrequired" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select</option>
                                                                                        <option value="Yes" <?php echo $array['schooladmissionrequired'] == 'Yes' ? 'selected' : ''; ?>>Yes</option>
                                                                                        <option value="No" <?php echo $array['schooladmissionrequired'] == 'No' ? 'selected' : ''; ?>>No</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="nameoftheschool">Name of the School:</label></td>
                                                                            <td>
                                                                                <span id="nameoftheschoolText"><?php echo htmlspecialchars((string)($array['nameoftheschool'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('nameoftheschool', $user_accessible_fields)): ?>
                                                                                    <input type="text" name="nameoftheschool" id="nameoftheschool"
                                                                                        value="<?php echo htmlspecialchars((string)($array['nameoftheschool'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="nameoftheboard">Name of the Board:</label></td>
                                                                            <td>
                                                                                <span id="nameoftheboardText"><?php echo htmlspecialchars((string)($array['nameoftheboard'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('nameoftheboard', $user_accessible_fields)): ?>
                                                                                    <select name="nameoftheboard" id="nameoftheboard" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Board</option>
                                                                                        <option value="CBSE" <?php echo $array['nameoftheboard'] == 'CBSE' ? 'selected' : ''; ?>>CBSE</option>
                                                                                        <option value="ICSE" <?php echo $array['nameoftheboard'] == 'ICSE' ? 'selected' : ''; ?>>ICSE</option>
                                                                                        <option value="State Board" <?php echo $array['nameoftheboard'] == 'State Board' ? 'selected' : ''; ?>>State Board</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="medium">Medium:</label></td>
                                                                            <td>
                                                                                <span id="mediumText"><?php echo htmlspecialchars((string)($array['medium'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('medium', $user_accessible_fields)): ?>
                                                                                    <select name="medium" id="medium" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Medium</option>
                                                                                        <option value="English" <?php echo $array['medium'] == 'English' ? 'selected' : ''; ?>>English</option>
                                                                                        <option value="Hindi" <?php echo $array['medium'] == 'Hindi' ? 'selected' : ''; ?>>Hindi</option>
                                                                                        <option value="Other" <?php echo $array['medium'] == 'Other' ? 'selected' : ''; ?>>Other</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <!-- <tr>
                                                                            <td><label for="preferredbranch">Preferred Branch:</label></td>
                                                                            <td>
                                                                                <span id="preferredbranchText"><?php echo htmlspecialchars((string)($array['preferredbranch'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('preferredbranch', $user_accessible_fields)): ?>
                                                                                    <select name="preferredbranch" id="preferredbranch" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Branch</option>
                                                                                        <option value="Lucknow" <?php echo $array['preferredbranch'] == 'Lucknow' ? 'selected' : ''; ?>>Lucknow</option>
                                                                                        <option value="West Bengal" <?php echo $array['preferredbranch'] == 'West Bengal' ? 'selected' : ''; ?>>West Bengal</option>
                                                                                        <option value="Gurugram" <?php echo $array['preferredbranch'] == 'Gurugram' ? 'selected' : ''; ?>>Gurugram</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr> -->
                                                                        <tr>
                                                                            <td><label for="nameofthesubjects">Select Subjects:</label></td>
                                                                            <td>
                                                                                <span id="nameofthesubjectsText"><?php echo htmlspecialchars((string)($array['nameofthesubjects'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('nameofthesubjects', $user_accessible_fields)): ?>
                                                                                    <select name="nameofthesubjects" id="nameofthesubjects" class="form-select" disabled style="display:none;">
                                                                                        <option value="">Select Subject</option>
                                                                                        <option value="ALL Subjects" <?php echo $array['nameofthesubjects'] == 'ALL Subjects' ? 'selected' : ''; ?>>ALL Subjects</option>
                                                                                        <option value="English" <?php echo $array['nameofthesubjects'] == 'English' ? 'selected' : ''; ?>>English</option>
                                                                                        <option value="Embroidery" <?php echo $array['nameofthesubjects'] == 'Embroidery' ? 'selected' : ''; ?>>Embroidery</option>
                                                                                    </select>
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Family Information Tab -->
                                                <div id="family_info" class="tab-pane" role="tabpanel">
                                                    <div class="card" id="family_info_card">
                                                        <div class="card-header">
                                                            Family Information
                                                            <?php if (in_array('family_info', $accessible_cards)): ?>
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('family_info_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('family_info_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('family_info_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="card-body">
                                                            <div class="table-responsive">
                                                                <table class="table table-borderless">
                                                                    <tbody>
                                                                        <tr>
                                                                            <td><label for="familymonthlyincome">Family Monthly Income:</label></td>
                                                                            <td>
                                                                                <span id="familymonthlyincomeText"><?php echo htmlspecialchars((string)($array['familymonthlyincome'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('familymonthlyincome', $user_accessible_fields)): ?>
                                                                                    <input type="number" name="familymonthlyincome" id="familymonthlyincome"
                                                                                        value="<?php echo htmlspecialchars((string)($array['familymonthlyincome'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                        <tr>
                                                                            <td><label for="totalnumberoffamilymembers">Total Family Members:</label></td>
                                                                            <td>
                                                                                <span id="totalnumberoffamilymembersText"><?php echo htmlspecialchars((string)($array['totalnumberoffamilymembers'] ?? ''), ENT_QUOTES); ?></span>
                                                                                <?php if (in_array('totalnumberoffamilymembers', $user_accessible_fields)): ?>
                                                                                    <input type="number" name="totalnumberoffamilymembers" id="totalnumberoffamilymembers"
                                                                                        value="<?php echo htmlspecialchars((string)($array['totalnumberoffamilymembers'] ?? ''), ENT_QUOTES); ?>"
                                                                                        class="form-control" disabled style="display:none;">
                                                                                <?php endif; ?>
                                                                            </td>
                                                                        </tr>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- Student Status Tab -->
                                                <?php if (in_array('student_status', $accessible_cards)): ?>
                                                    <div id="student_status" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="student_status_card">
                                                            <div class="card-header">
                                                                Student Status
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('student_status_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('student_status_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('student_status_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="module">Module:</label></td>
                                                                                <td>
                                                                                    <span id="moduleText"><?php echo htmlspecialchars((string)($array['module'] ?? ''), ENT_QUOTES); ?></span>
                                                                                    <?php if (in_array('module', $user_accessible_fields)): ?>
                                                                                        <select name="module" id="module" class="form-select" disabled style="display:none;">
                                                                                            <option value="">Select Module</option>
                                                                                            <option value="National" <?php echo $array['module'] == 'National' ? 'selected' : ''; ?>>National</option>
                                                                                            <option value="State" <?php echo $array['module'] == 'State' ? 'selected' : ''; ?>>State</option>
                                                                                        </select>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="category">Category:</label></td>
                                                                                <td>
                                                                                    <span id="categoryText"><?php echo htmlspecialchars((string)($array['category'] ?? ''), ENT_QUOTES); ?></span>
                                                                                    <?php if (in_array('category', $user_accessible_fields)): ?>
                                                                                        <select name="category" id="category" class="form-select" disabled style="display:none;">
                                                                                            <option value="">Select Category</option>
                                                                                            <option value="LG1" <?php echo $array['category'] == 'LG1' ? 'selected' : ''; ?>>LG1</option>
                                                                                            <option value="LG2-A" <?php echo $array['category'] == 'LG2-A' ? 'selected' : ''; ?>>LG2-A</option>
                                                                                            <option value="LG2-B" <?php echo $array['category'] == 'LG2-B' ? 'selected' : ''; ?>>LG2-B</option>
                                                                                            <option value="LG2-C" <?php echo $array['category'] == 'LG2-C' ? 'selected' : ''; ?>>LG2-C</option>
                                                                                            <option value="LG3" <?php echo $array['category'] == 'LG3' ? 'selected' : ''; ?>>LG3</option>
                                                                                            <option value="LG4" <?php echo $array['category'] == 'LG4' ? 'selected' : ''; ?>>LG4</option>
                                                                                            <option value="LGX-U" <?php echo $array['category'] == 'LGX-U' ? 'selected' : ''; ?>>LGX-U</option>
                                                                                        </select>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="payment_type">Payment Type:</label></td>
                                                                                <td>
                                                                                    <span id="payment_typeText"><?php echo htmlspecialchars((string)($array['payment_type'] ?? ''), ENT_QUOTES); ?></span>
                                                                                    <?php if (in_array('payment_type', $user_accessible_fields)): ?>
                                                                                        <select name="payment_type" id="payment_type" class="form-select" disabled style="display:none;">
                                                                                            <option value="">Select Type</option>
                                                                                            <option value="Advance" <?php echo $array['payment_type'] == 'Advance' ? 'selected' : ''; ?>>Advance</option>
                                                                                            <option value="Regular" <?php echo $array['payment_type'] == 'Regular' ? 'selected' : ''; ?>>Regular</option>
                                                                                        </select>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label>Date of Application:</label></td>
                                                                                <td>
                                                                                    <?php echo date('d/m/Y', strtotime($array['doa'])); ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="filterstatus">Status:</label></td>
                                                                                <td>
                                                                                    <span id="filterstatusText">
                                                                                        <?php echo htmlspecialchars((string)($array['filterstatus'] ?? ''), ENT_QUOTES); ?>
                                                                                    </span>
                                                                                    <?php if (in_array('filterstatus', $user_accessible_fields)): ?>
                                                                                        <select name="filterstatus" id="filterstatus" class="form-select" disabled style="display:none;"
                                                                                            onchange="handleStatusChange(this)">
                                                                                            <option value="Active" <?php echo $array['filterstatus'] == 'Active' ? 'selected' : ''; ?>>Active</option>
                                                                                            <option value="Inactive" <?php echo $array['filterstatus'] == 'Inactive' ? 'selected' : ''; ?>>Inactive</option>
                                                                                            <option value="Invalid" <?php echo $array['filterstatus'] == 'Invalid' ? 'selected' : ''; ?>>Invalid</option>
                                                                                        </select>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="effectivefrom">Effective From:</label></td>
                                                                                <td>
                                                                                    <span id="effectivefromText">
                                                                                        <?php echo !empty($array['effectivefrom']) ? date('d/m/Y', strtotime($array['effectivefrom'])) : ''; ?>
                                                                                    </span>
                                                                                    <?php if (in_array('effectivefrom', $user_accessible_fields)): ?>
                                                                                        <input type="date" name="effectivefrom" id="effectivefrom"
                                                                                            value="<?php echo htmlspecialchars((string)($array['effectivefrom'] ?? ''), ENT_QUOTES); ?>"
                                                                                            class="form-control" disabled style="display:none;">
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="remarks">Remarks:</label></td>
                                                                                <td>
                                                                                    <span id="remarksText"><?php echo htmlspecialchars((string)($array['remarks'] ?? ''), ENT_QUOTES); ?></span>
                                                                                    <?php if (in_array('remarks', $user_accessible_fields)): ?>
                                                                                        <textarea name="remarks" id="remarks" class="form-control"
                                                                                            rows="3" disabled style="display:none;"><?php echo htmlspecialchars((string)($array['remarks'] ?? ''), ENT_QUOTES); ?></textarea>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Misc Tab -->
                                                <?php if (in_array('misc', $accessible_cards)): ?>
                                                    <div id="misc" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="misc_card">
                                                            <div class="card-header">
                                                                Miscellaneous Information
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('misc_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('misc_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('misc_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td colspan="2">
                                                                                    <h6>Document Links:</h6>
                                                                                    <ul>
                                                                                        <li>
                                                                                            <a href="admission_form.php?get_id=<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" target="_blank">
                                                                                                Admission Form
                                                                                            </a>
                                                                                        </li>
                                                                                        <li>
                                                                                            <a href="pdf_application.php?student_id=<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" target="_blank">
                                                                                                Retention Form
                                                                                            </a>
                                                                                        </li>
                                                                                    </ul>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Admin Documents Tab -->
                                                <?php if (in_array('admin_console', $accessible_cards)): ?>
                                                    <div id="admin_console" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="admin_console_card">
                                                            <div class="card-header">
                                                                Admin console
                                                                <div class="hr-acts">
                                                                <button type="button" class="hr-cancel" onclick="aaCancelEdit('admin_console_card')">Cancel</button>
                                                                <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('admin_console_card')"><i class="bi bi-pencil"></i> Edit</span>
                                                                <span class="save-icon" role="button" tabindex="0" style="display:none;" onclick="saveChanges('admin_console_card')"><i class="bi bi-check2"></i> Save</span>
                                                            </div>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="photourl">Photo URL:</label></td>
                                                                                <td>
                                                                                    <?php if (in_array('photourl', $user_accessible_fields)): ?>
                                                                                        <input type="url" name="photourl" id="photourl"
                                                                                            value="<?php echo htmlspecialchars((string)($array['photourl'] ?? ''), ENT_QUOTES); ?>"
                                                                                            class="form-control" disabled style="display:none;"
                                                                                            placeholder="Enter photo URL">
                                                                                    <?php endif; ?>
                                                                                    <span id="photourlText">
                                                                                        <?php if (!empty($array['photourl'])): ?>
                                                                                            <a href="<?php echo htmlspecialchars((string)($array['photourl'] ?? ''), ENT_QUOTES); ?>" target="_blank">View Photo</a>
                                                                                        <?php else: ?>
                                                                                            No photo URL
                                                                                        <?php endif; ?>
                                                                                    </span>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="scode">Scode:</label></td>
                                                                                <td>
                                                                                    <!-- View mode -->
                                                                                    <span id="scodeText">
                                                                                        <?php
                                                                                        if (!empty($array['scode'])) {
                                                                                            echo htmlspecialchars($array['scode']);
                                                                                        } else {
                                                                                            echo '<span class="text-muted">Not generated</span>';
                                                                                        }
                                                                                        ?>
                                                                                    </span>

                                                                                    <!-- Edit mode (hidden by default) -->
                                                                                    <?php if (in_array('scode', $user_accessible_fields)): ?>
                                                                                        <div class="input-group" id="scodeInputGroup" style="display:none; width: 300px;">
                                                                                            <input type="text" name="scode" id="scodeInput"
                                                                                                value="<?= htmlspecialchars($array['scode'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                                                                                class="form-control"
                                                                                                placeholder="Enter Scode manually">
                                                                                            <button class="btn btn-outline-secondary" type="button" id="generateScodeBtn">
                                                                                                <i class="bi bi-arrow-repeat"></i> Generate
                                                                                            </button>
                                                                                        </div>
                                                                                    <?php endif; ?>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="updated_by">Updated By:</label></td>
                                                                                <td>
                                                                                    <?php echo htmlspecialchars((string)($array['updated_by'] ?? ''), ENT_QUOTES); ?> on <?php echo htmlspecialchars((string)($array['updated_on'] ?? ''), ENT_QUOTES); ?>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </form>
                                            <?php if (in_array('supporting_doc', $user_accessible_fields)): ?>
                                                <!-- Udaan proof: sent on its own, so no other card's edits go with it -->
                                                <form id="udaanProofForm" method="post" enctype="multipart/form-data" action="?<?= htmlspecialchars(http_build_query(['student_id' => $array['student_id'], 'tab' => 'plan_enrollment'])) ?>" class="d-none">
                                                    <input type="file" name="supporting_doc" id="udaanProofFile" accept=".pdf,.jpg,.jpeg,.png"
                                                        onchange="if (typeof compressImageBeforeUpload === 'function') compressImageBeforeUpload(this); var f=this.files[0]; document.getElementById('udaanProofName').textContent = f ? f.name : ''; var b=document.getElementById('udaanProofSave'); if (b) b.hidden = !f;">
                                                </form>
                                            <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <!-- Bootstrap Modal: Plan Update Guide -->
        <div class="modal fade" id="planUpdateGuideModal" tabindex="-1" aria-labelledby="planUpdateGuideModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title" id="planUpdateGuideModalLabel">Student Plan Update – User Guide</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <h6><strong>Purpose</strong></h6>
                        <p>This document explains the rules, conditions, and outcomes when applying a new plan (category/class) for a student. It helps end users understand <strong>when a plan update will succeed, fail, or adjust automatically</strong>.</p>

                        <h6><strong>1. When to Apply a Plan Update</strong></h6>
                        <ul>
                            <li>Type of Admission</li>
                            <li>Class</li>
                            <li>Effective From Date</li>
                        </ul>
                        <p>If none of these fields are provided, <strong>no plan update will occur</strong>.</p>

                        <h6><strong>2. Effective Date Rules</strong></h6>
                        <ul>
                            <li>The plan cannot start before the student's month of admission.</li>
                            <li>If the first plan is applied in the admission month, the system automatically uses the Date of Admission (DOA).</li>
                            <li>If applying a plan in a later month, the system may create a default plan from admission to the month before the new plan automatically.</li>
                        </ul>

                        <h6><strong>3. Validation & Restrictions</strong></h6>
                        <ul>
                            <li><strong>No Duplicate Plan:</strong> If the student is already on the selected plan, the update is not allowed.</li>
                            <li><strong>No Overlap with Finalized Plans:</strong> If a finalized plan already covers the effective date, the update is blocked.</li>
                            <li><strong>Handling Open Plans:</strong> Any existing open-ended plans that overlap the new plan will be closed one day before the new plan starts.</li>
                        </ul>

                        <h6><strong>4. Automatic System Actions</strong></h6>
                        <ul>
                            <li><strong>Default Plan Creation:</strong> If this is the first plan update and effective month is after admission month, a default plan is created automatically.</li>
                            <li><strong>Student Master Update:</strong> If the new plan starts in the current month or earlier, the student’s master record is updated.</li>
                        </ul>

                        <h6><strong>5. Remarks and Audit</strong></h6>
                        <ul>
                            <li>Optional remarks can be added while applying a plan.</li>
                            <li>All changes are tracked with updated by and timestamp.</li>
                            <li>Invalidated or closed plans are kept for historical records.</li>
                        </ul>

                        <h6><strong>6. Key Notes for Users</strong></h6>
                        <ul>
                            <li>Check the admission month before setting effective date.</li>
                            <li>Avoid applying the same plan as current; system will block it.</li>
                            <li>Changing plan mid-month will adjust overlaps automatically.</li>
                            <li>Remarks help in audit and tracking.</li>
                            <li>The update is transactional; either everything is updated or nothing is changed if validation fails.</li>
                        </ul>

                        <h6><strong>7. Examples</strong></h6>
                        <table class="table table-bordered table-striped">
                            <thead class="table-dark">
                                <tr>
                                    <th>Scenario</th>
                                    <th>Effective Date</th>
                                    <th>Outcome</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Plan same as admission plan</td>
                                    <td>Any</td>
                                    <td>Error: Plan already exists from admission</td>
                                </tr>
                                <tr>
                                    <td>First plan update in admission month</td>
                                    <td>DOA</td>
                                    <td>Effective date set to DOA</td>
                                </tr>
                                <tr>
                                    <td>Plan update in future month</td>
                                    <td>Month after DOA</td>
                                    <td>Default plan created from DOA to previous day</td>
                                </tr>
                                <tr>
                                    <td>Overlapping finalized plan exists</td>
                                    <td>Any</td>
                                    <td>Error: Period already covered</td>
                                </tr>
                                <tr>
                                    <td>Open-ended overlapping plan exists</td>
                                    <td>Any</td>
                                    <td>Default plan closed one day before new plan</td>
                                </tr>
                            </tbody>
                        </table>

                        <p><strong>Summary:</strong> Ensure correct admission month, effective date, and existing plans before submitting a new plan update.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit Plan History Modal -->
        <div class="modal fade" id="editHistoryModal" tabindex="-1" aria-labelledby="editHistoryModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title" id="editHistoryModalLabel">
                            <i class="bi bi-pencil-square me-2"></i>Edit Plan History Record
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form id="editHistoryForm">
                        <div class="modal-body">
                            <input type="hidden" id="editHistoryId" name="id">

                            <div class="mb-3">
                                <label class="form-label fw-semibold">Plan / Class</label>
                                <div id="editHistoryMeta" class="form-control-plaintext text-muted small"></div>
                            </div>

                            <div class="mb-3">
                                <label for="editEffectiveUntil" class="form-label">Effective Until</label>
                                <input type="date" class="form-control" id="editEffectiveUntil" name="effective_until">
                                <small class="form-text text-muted">Leave blank for an open-ended plan.</small>
                            </div>

                            <div class="mb-3">
                                <label for="editIsValid" class="form-label">Is Valid</label>
                                <select class="form-select" id="editIsValid" name="is_valid" required>
                                    <option value="1">Yes (Active)</option>
                                    <option value="0">No (Invalidated)</option>
                                </select>
                                <small class="form-text text-muted">Setting to "No" marks the plan as invalidated (soft delete).</small>
                            </div>

                            <div class="mb-3">
                                <label for="editRemarks" class="form-label">Remarks</label>
                                <textarea class="form-control" id="editRemarks" name="remarks" rows="3"
                                    placeholder="Reason for change..."></textarea>
                            </div>

                            <div id="editHistoryAlert" class="alert d-none" role="alert"></div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary back-to-history-btn">
                                <i class="bi bi-arrow-left me-1"></i>Back to History
                            </button>
                            <button type="submit" class="btn btn-primary" id="editHistorySubmitBtn">
                                <i class="bi bi-save me-1"></i>Save Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </main>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/image-compressor-200kb.js"></script>
    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        const IS_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
        // Mobile menu setup (similar to HRMS)
        document.addEventListener('DOMContentLoaded', () => {
            const desktopMenu = document.querySelector('#sidebar-menu');
            const mobileMenu = document.querySelector('#mobile-menu-items');
            const accordionButton = document.querySelector('#headingMenu button');

            if (desktopMenu) {
                const menuItems = desktopMenu.innerHTML;
                mobileMenu.innerHTML = menuItems;

                // Add click handlers for mobile menu
                mobileMenu.querySelectorAll('.nav-link').forEach(link => {
                    link.addEventListener('click', event => {
                        event.preventDefault();
                        const tabTarget = event.target.getAttribute('href');

                        // Activate the tab
                        const tabElement = document.querySelector(`[href="${tabTarget}"]`);
                        if (tabElement) {
                            const tab = new bootstrap.Tab(tabElement);
                            tab.show();
                        }

                        // Update accordion button text
                        accordionButton.innerHTML = `Menu: ${event.target.innerText}`;

                        // Collapse the accordion
                        const accordion = document.querySelector('#menuCollapse');
                        const bootstrapCollapse = new bootstrap.Collapse(accordion, {
                            toggle: true,
                        });
                    });
                });
            }
        });

        // Generate scode in format: 693ca50c910501faf5 (16-char hex)
        function generateScode() {
            const bytes = new Uint8Array(8);

            if (window.crypto && window.crypto.getRandomValues) {
                window.crypto.getRandomValues(bytes);
            } else {
                for (let i = 0; i < 8; i++) {
                    bytes[i] = Math.floor(Math.random() * 256);
                }
            }

            let hex = '';
            for (let i = 0; i < bytes.length; i++) {
                const hexByte = bytes[i].toString(16).padStart(2, '0');
                hex += hexByte;
            }

            return hex;
        }

        // Handle Generate Scode button click
        $(document).ready(function() {
            $(document).on('click', '#generateScodeBtn', function() {
                const scodeInput = document.getElementById('scodeInput');
                if (scodeInput) {
                    const newScode = generateScode();
                    scodeInput.value = newScode;

                    const toast = document.createElement('div');
                    toast.className = 'alert alert-success alert-dismissible fade show position-fixed top-0 end-0 m-3';
                    toast.style.zIndex = '9999';
                    toast.innerHTML = `
                <strong>Scode Generated!</strong> ${newScode}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
                    document.body.appendChild(toast);

                    setTimeout(() => {
                        toast.remove();
                    }, 3000);
                }
            });
        });

        // Toggle edit for a card
        function toggleEdit(cardId) {
            const card = document.getElementById(cardId);
            if (!card) {
                console.error('Card not found:', cardId);
                return;
            }

            const isEditing = card.classList.contains('editing');

            if (isEditing) {
                card.classList.remove('editing');

                card.querySelectorAll('input, select, textarea').forEach(element => {
                    element.disabled = true;
                    element.style.display = 'none';
                });

                const scodeInputGroup = document.getElementById('scodeInputGroup');
                if (scodeInputGroup) {
                    scodeInputGroup.style.display = 'none';
                }

                const scodeText = document.getElementById('scodeText');
                const scodeInput = document.getElementById('scodeInput');
                if (scodeText && scodeInput) {
                    const value = scodeInput.value.trim();
                    if (value) {
                        scodeText.innerHTML = value;
                        scodeText.className = '';
                    } else {
                        scodeText.innerHTML = '<span class="text-muted">Not generated</span>';
                    }
                    scodeText.style.display = 'inline';
                }

                card.querySelectorAll('span[id$="Text"]').forEach(span => {
                    span.style.display = 'inline';
                });

                const editIcon = card.querySelector('.edit-icon');
                const saveIcon = card.querySelector('.save-icon');
                if (editIcon) editIcon.style.display = 'inline';
                if (saveIcon) saveIcon.style.display = 'none';

            } else {
                card.classList.add('editing');

                card.querySelectorAll('input, select, textarea').forEach(element => {
                    element.disabled = false;
                    if (element.type === 'file') {
                        element.style.display = 'block';
                    } else if (element.type !== 'hidden') {
                        element.style.display = 'inline-block';
                    }
                });

                const scodeInputGroup = document.getElementById('scodeInputGroup');
                if (scodeInputGroup) {
                    scodeInputGroup.style.display = 'flex';
                }

                const scodeText = document.getElementById('scodeText');
                if (scodeText) {
                    scodeText.style.display = 'none';
                }

                card.querySelectorAll('span[id$="Text"]').forEach(span => {
                    const fieldName = span.id.replace('Text', '');
                    if (fieldName !== 'photourl') {
                        span.style.display = 'none';
                    }
                });

                const editIcon = card.querySelector('.edit-icon');
                const saveIcon = card.querySelector('.save-icon');
                if (editIcon) editIcon.style.display = 'none';
                if (saveIcon) saveIcon.style.display = 'inline';

                const sameAddressCheckbox = document.getElementById('sameAddressCheckbox');
                if (sameAddressCheckbox && cardId === 'address_details_card') {
                    sameAddressCheckbox.style.display = 'block';
                }
            }
        }

        // Cancel: put the card's fields back to what was loaded and leave edit mode
        function aaCancelEdit(cardId) {
            const card = document.getElementById(cardId);
            if (!card || !card.classList.contains('editing')) return;
            card.querySelectorAll('input, select, textarea').forEach(el => {
                if (el.type === 'hidden') return;
                if (el.type === 'checkbox' || el.type === 'radio') el.checked = el.defaultChecked;
                else if (el.type === 'file') el.value = '';
                else if (el.tagName === 'SELECT') [...el.options].forEach(o => o.selected = o.defaultSelected);
                else el.value = el.defaultValue;
            });
            toggleEdit(cardId);
        }
        document.addEventListener('keydown', e => {
            const t = e.target;
            if ((e.key === 'Enter' || e.key === ' ') && t.matches && t.matches('.edit-icon, .save-icon, .info-icon')) { e.preventDefault(); t.click(); }
        });

        // Use the PHP array
        const requiredFields = <?php echo json_encode($required_fields_with_names); ?>;

        // Save changes with validation
        function saveChanges(cardId) {
            const allCards = document.querySelectorAll('.card[id$="_card"]');
            let missingFields = [];

            allCards.forEach(card => {
                const visibleInputs = card.querySelectorAll('input:not([type="hidden"]), select, textarea');

                visibleInputs.forEach(input => {
                    if (input.style.display !== 'none' && !input.disabled) {
                        const fieldName = input.name;

                        if (requiredFields[fieldName]) {
                            const value = input.value ? input.value.trim() : '';

                            if (input.tagName === 'SELECT' && (!value || value === '')) {
                                missingFields.push(requiredFields[fieldName]);
                            } else if (!value) {
                                missingFields.push(requiredFields[fieldName]);
                            }
                        }
                    }
                });
            });

            if (missingFields.length > 0) {
                alert(`Please fill ${missingFields.length} required field(s): ${missingFields.join(', ')}`);
                return false;
            }

            document.getElementById('studentProfileForm').submit();
            return true;
        }

        // Copy address function
        function copyAddress() {
            const currentAddress = document.getElementById('postaladdress');
            const permanentAddress = document.getElementById('permanentaddress');
            const checkbox = document.getElementById('same_address');

            if (checkbox.checked) {
                permanentAddress.value = currentAddress.value;
            }
        }

        // Tab URL handling (similar to HRMS)
        document.addEventListener('DOMContentLoaded', function() {
            function activateTab(tabId) {
                document.querySelectorAll('.tab-pane').forEach(pane => {
                    pane.classList.remove('active');
                });

                const targetPane = document.getElementById(tabId);
                if (targetPane) {
                    targetPane.classList.add('active');
                }

                document.querySelectorAll('#sidebar-menu .nav-link, #mobile-menu-items .nav-link').forEach(link => {
                    link.classList.remove('active');
                    if (link.getAttribute('href') === `#${tabId}`) {
                        link.classList.add('active');
                    }
                });
            }

            document.querySelectorAll('.nav-link[data-bs-toggle="tab"]').forEach(link => {
                link.addEventListener('click', function(e) {
                    const tabId = this.getAttribute('href').substring(1);
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', tabId);
                    window.history.pushState({
                        tab: tabId
                    }, '', url);
                });
            });

            const urlParams = new URLSearchParams(window.location.search);
            const tabParam = urlParams.get('tab');

            if (tabParam) {
                activateTab(tabParam);
            }

            window.addEventListener('popstate', function(event) {
                if (event.state && event.state.tab) {
                    activateTab(event.state.tab);
                }
            });
        });
    </script>
    <script>
        function handleStatusChange(selectElement) {
            const newStatus = selectElement.value;

            const effectiveFromInput = document.getElementById('effectivefrom');
            const remarksTextarea = document.getElementById('remarks');

            const isEditMode = selectElement.style.display !== 'none';

            if (!isEditMode) {
                alert('Please click Edit first to change the status.');
                selectElement.value = selectElement.getAttribute('data-original-value') || '<?php echo htmlspecialchars((string)($array['filterstatus'] ?? ''), ENT_QUOTES); ?>';
                return;
            }

            if (!selectElement.hasAttribute('data-original-value')) {
                selectElement.setAttribute('data-original-value', selectElement.value);
            }

            const hasEffectiveFromAccess = effectiveFromInput && effectiveFromInput.style.display !== 'none';
            const hasRemarksAccess = remarksTextarea && remarksTextarea.style.display !== 'none';

            if (!hasEffectiveFromAccess && !hasRemarksAccess) {
                console.log('User does not have access to related fields');
                return;
            }

            const currentEffectiveFrom = hasEffectiveFromAccess ? effectiveFromInput.value : '';
            const currentRemarks = hasRemarksAccess ? remarksTextarea.value : '';

            const today = new Date().toISOString().split('T')[0];
            let newRemarkLine = `\n${today} - Status has been changed to ${newStatus}.`;

            if (newStatus === 'Active') {
                if (hasEffectiveFromAccess && currentEffectiveFrom) {
                    newRemarkLine = `\nPrevious Effective From: ${currentEffectiveFrom}${newRemarkLine}`;
                    effectiveFromInput.value = '';
                }
            } else if (newStatus === 'Inactive') {
                if (hasEffectiveFromAccess && !currentEffectiveFrom) {
                    effectiveFromInput.value = today;
                }
            }

            if (hasRemarksAccess) {
                remarksTextarea.value = currentRemarks + newRemarkLine;
            }
        }
    </script>

    <!-- Update Plan Modal -->
    <div class="modal fade" id="updatePlanModal-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="updatePlanModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="updatePlanModalLabel">Update Student Plan</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="planUpdateForm-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">
                        <div class="mb-3">
                            <label for="modal-division-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">Division:</label>
                            <select class="form-select" id="modal-division-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" name="plan_update_division" required>
                                <option value="">--Select Division--</option>
                                <option value="kalpana" <?php echo (!empty($array['division']) && $array['division'] == 'kalpana') ? 'selected' : '' ?>>Kalpana Buds School</option>
                                <option value="rssi" <?php echo (!empty($array['division']) && $array['division'] == 'rssi') ? 'selected' : '' ?>>RSSI NGO</option>
                                <option value="coaching" <?php echo (!empty($array['division']) && $array['division'] == 'coaching') ? 'selected' : '' ?>>Coaching</option>
                            </select>
                            <small class="form-text text-muted">Please select the division you're applying for.</small>
                        </div>

                        <!-- Class Dropdown -->
                        <div class="mb-3">
                            <label for="modal-class-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">Class:</label>
                            <select class="form-select" id="modal-class-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" name="plan_update_class" required>
                                <?php if (empty($array['class'])) { ?>
                                    <option value="" selected>--Select Class--</option>
                                <?php } else { ?>
                                    <option value="">--Select Class--</option>
                                    <option value="<?php echo htmlspecialchars((string)($array['class'] ?? ''), ENT_QUOTES); ?>" selected><?php echo htmlspecialchars((string)($array['class'] ?? ''), ENT_QUOTES); ?></option>
                                <?php } ?>
                            </select>
                            <small class="form-text text-muted" id="modal-class-help-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">Please select the class the student wants to join.</small>
                        </div>

                        <!-- Location Dropdown -->
                        <div class="mb-3">
                            <label for="modal-location-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">Location:</label>
                            <select class="form-select" id="modal-location-select-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" required>
                                <option value="">--Select Location--</option>
                                <?php foreach ($locationsList as $loc): ?>
                                    <option value="<?= (int)$loc['id'] ?>"
                                        <?= (!empty($array['preferredbranch']) && strtolower(trim($array['preferredbranch'])) === strtolower(trim($loc['name']))) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($loc['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-text text-muted">Please select the location where the student will attend.</small>
                        </div>

                        <div class="mb-3">
                            <label for="modal-type-of-admission-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">Access Category:</label>
                            <select class="form-select" id="modal-type-of-admission-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" name="plan_update_type_of_admission" required>
                                <?php if (empty($array['type_of_admission'])) { ?>
                                    <option value="" selected>--Select Access Category--</option>
                                <?php } else { ?>
                                    <option value="">--Select Access Category--</option>
                                    <option value="<?php echo htmlspecialchars((string)($array['type_of_admission'] ?? ''), ENT_QUOTES); ?>" selected><?php echo htmlspecialchars((string)($array['type_of_admission'] ?? ''), ENT_QUOTES); ?></option>
                                <?php } ?>
                            </select>
                            <small id="modal-type-of-admission-help-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-text text-muted">
                                Please select the type of access you are applying for.
                            </small>
                        </div>

                        <div class="mb-3">
                            <label for="modal-effective-from-date-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">Effective From Month:</label>
                            <input type="month" class="form-control" id="modal-effective-from-date-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" name="plan_update_effective_from_date" required>
                            <small class="form-text text-muted">
                                The selected plan will be applied to the feesheet starting from the first day of the selected month.
                            </small>
                        </div>
                        <div class="mb-3">
                            <label for="modal-remarks-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="form-label">
                                Remarks:
                            </label>
                            <textarea
                                class="form-control"
                                id="modal-remarks-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>"
                                name="plan_update_remarks"
                                rows="3"
                                required
                                placeholder="Enter reason or remarks for plan update"></textarea>
                            <small class="form-text text-muted">Remarks are mandatory for tracking plan update reasons.</small>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="save-plan-changes-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">Update Plan</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Plan History Modal -->
    <div class="modal fade" id="planHistoryModal-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="planHistoryModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="planHistoryModalLabel">Plan Change History for <?php echo htmlspecialchars($array['studentname']) ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="planHistoryLoading-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="text-center py-4">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading history...</span>
                        </div>
                        <p class="mt-2">Loading plan history...</p>
                    </div>
                    <div id="planHistoryContent-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="table-responsive" style="display: none;">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Plan Type</th>
                                    <th>Class</th>
                                    <th>Location</th>
                                    <th>Effective From</th>
                                    <th>Effective Until</th>
                                    <th>Remarks</th>
                                    <th>Changed On</th>
                                    <th>Changed By</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody id="planHistoryBody-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>">
                                <!-- History data will be loaded here via AJAX -->
                            </tbody>
                        </table>
                    </div>
                    <div id="planHistoryEmpty-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="text-center py-4" style="display: none;">
                        <p class="text-muted">No plan history found</p>
                    </div>
                    <div id="planHistoryError-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>" class="text-center py-4" style="display: none;">
                        <p class="text-danger">Failed to load plan history</p>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        $(document).ready(function() {
            // When update modal opens, populate fields with current values
            $('#updatePlanModal-<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>').on('show.bs.modal', function() {
                const studentId = '<?php echo htmlspecialchars((string)($array['student_id'] ?? ''), ENT_QUOTES); ?>';

                $('#modal-division-select-' + studentId).val('<?php echo $array["division"] ?? ""; ?>');
                $('#modal-class-select-' + studentId).val('<?php echo $array["class"] ?? ""; ?>');
                $('#modal-type-of-admission-' + studentId).val('<?php echo $array["type_of_admission"] ?? ""; ?>');

                // Pre-select location by matching the preferredbranch name against option text
                const currentLocationId = '<?php echo (int)($array["preferredbranch"] ?? 0); ?>';
                if (currentLocationId > 0) {
                    $('#modal-location-select-' + studentId).val(currentLocationId);
                }

                // Always keep Effective From blank
                $('#modal-effective-from-date-' + studentId).val('');

                // If division is selected, load classes and plans
                if ($('#modal-division-select-' + studentId).val()) {
                    loadClassesForDivision(studentId, $('#modal-division-select-' + studentId).val());
                    loadPlansForDivision(studentId, $('#modal-division-select-' + studentId).val());
                }
            });

            // When division changes, load corresponding classes and plans
            $(document).on('change', '[id^="modal-division-select-"]', function() {
                const idParts = this.id.split('-');
                const studentId = idParts[idParts.length - 1];
                const division = $(this).val();
                loadClassesForDivision(studentId, division);
                loadPlansForDivision(studentId, division);
            });

            function loadClassesForDivision(studentId, division) {
                const classSelect = $('#modal-class-select-' + studentId)[0];
                const helpText = $('#modal-class-help-' + studentId)[0];

                classSelect.innerHTML = '<option value="" selected>--Select Class--</option>';
                classSelect.disabled = !division;

                if (!division) {
                    helpText.textContent = 'Please select a division first.';
                    return;
                }

                const spinner = document.createElement('span');
                spinner.className = 'spinner-border spinner-border-sm ms-2';
                spinner.setAttribute('role', 'status');
                spinner.setAttribute('aria-hidden', 'true');
                helpText.innerHTML = 'Loading classes... ';
                helpText.appendChild(spinner);

                const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
                const apiUrl = isLocalhost ?
                    'http://localhost:8082/get_classes.php' :
                    'https://login.rssi.in/get_classes.php';

                fetch(`${apiUrl}?division=${encodeURIComponent(division)}`)
                    .then(response => {
                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }
                        return response.json();
                    })
                    .then(data => {
                        if (!data.success) {
                            throw new Error(data.error || 'Failed to load classes');
                        }

                        classSelect.innerHTML = '<option value="" selected>--Select Class--</option>';

                        if (data.data.length === 0) {
                            const noOption = document.createElement('option');
                            noOption.textContent = 'No classes available';
                            noOption.disabled = true;
                            classSelect.appendChild(noOption);
                            helpText.textContent = 'No classes available for this division.';
                            return;
                        }

                        data.data.forEach(classItem => {
                            const option = document.createElement('option');
                            option.value = classItem.value;
                            option.textContent = classItem.class_name;
                            classSelect.appendChild(option);
                        });

                        const previousSelection = '<?php echo $array["class"] ?? ""; ?>';
                        if (previousSelection) {
                            const optionExists = Array.from(classSelect.options).some(
                                option => option.value === previousSelection
                            );
                            if (optionExists) {
                                $(classSelect).val(previousSelection);
                            }
                        }

                        classSelect.disabled = false;
                        helpText.textContent = 'Please select the class the student wants to join.';
                    })
                    .catch(error => {
                        console.error('Error fetching classes:', error);
                        classSelect.innerHTML = '<option value="" selected>--Select Class--</option>';
                        const errorOption = document.createElement('option');
                        errorOption.textContent = 'Error loading classes';
                        errorOption.disabled = true;
                        classSelect.appendChild(errorOption);
                        helpText.textContent = 'Failed to load classes. Please try again.';
                    })
                    .finally(() => {
                        classSelect.disabled = false;
                        if (spinner.parentNode === helpText) {
                            helpText.removeChild(spinner);
                        }
                    });
            }

            function loadPlansForDivision(studentId, division) {
                const admissionSelect = $('#modal-type-of-admission-' + studentId)[0];
                const helpText = $('#modal-type-of-admission-help-' + studentId)[0];

                admissionSelect.innerHTML = '<option value="" selected>--Select Access Category--</option>';
                admissionSelect.disabled = !division;

                if (!division) {
                    helpText.textContent = 'Please select the type of access you are applying for.';
                    return;
                }

                const spinner = document.createElement('span');
                spinner.className = 'spinner-border spinner-border-sm ms-2';
                spinner.setAttribute('role', 'status');
                spinner.setAttribute('aria-hidden', 'true');
                helpText.innerHTML = 'Loading plans... ';
                helpText.appendChild(spinner);

                const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
                const apiUrl = isLocalhost ?
                    'http://localhost:8082/get_plans.php' :
                    'https://login.rssi.in/get_plans.php';

                fetch(`${apiUrl}?division=${division}`)
                    .then(response => {
                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }
                        return response.json();
                    })
                    .then(plans => {
                        admissionSelect.innerHTML = '<option value="" selected>--Select Access Category--</option>';

                        if (plans.length === 0) {
                            const noOption = document.createElement('option');
                            noOption.textContent = 'No plans available';
                            noOption.disabled = true;
                            admissionSelect.appendChild(noOption);
                            helpText.textContent = 'No plans available for this division.';
                            return;
                        }

                        plans.forEach(plan => {
                            const option = document.createElement('option');
                            option.value = plan.name;
                            option.textContent = plan.name;
                            admissionSelect.appendChild(option);
                        });

                        const previousSelection = '<?php echo $array["type_of_admission"] ?? ""; ?>';
                        if (previousSelection) {
                            const optionExists = Array.from(admissionSelect.options).some(
                                option => option.value === previousSelection
                            );
                            if (optionExists) {
                                $(admissionSelect).val(previousSelection);
                            }
                        }

                        admissionSelect.disabled = false;
                        helpText.textContent = 'Please select the type of access you are applying for.';
                    })
                    .catch(error => {
                        console.error('Error fetching plans:', error);
                        admissionSelect.innerHTML = '<option value="" selected>--Select Access Category--</option>';
                        const errorOption = document.createElement('option');
                        errorOption.textContent = 'Error loading plans';
                        errorOption.disabled = true;
                        admissionSelect.appendChild(errorOption);
                        helpText.textContent = 'Failed to load plans. Please try again.';
                    })
                    .finally(() => {
                        admissionSelect.disabled = false;
                        if (spinner.parentNode === helpText) {
                            helpText.removeChild(spinner);
                        }
                    });
            }

            // Save plan changes - ENHANCED CONFIRMATION
            $(document).on('click', '[id^="save-plan-changes-"]', function() {

                const studentId = this.id.split('-').pop();

                const division = $('#modal-division-select-' + studentId).val();
                const classVal = $('#modal-class-select-' + studentId).val();
                const locationId = $('#modal-location-select-' + studentId).val();
                const admissionType = $('#modal-type-of-admission-' + studentId).val();
                const effectiveMonth = $('#modal-effective-from-date-' + studentId).val();
                const remarks = $('#modal-remarks-' + studentId).val();

                // Normalization helper for comparing names robustly
                const norm = s => (s || '').trim().toLowerCase();

                // Current values from server
                const currentClass = '<?php echo $array["class"] ?? ""; ?>';
                const currentAdmissionType = '<?php echo $array["type_of_admission"] ?? ""; ?>';
                const currentLocationDisplay = '<?php echo addslashes($array["preferredbranch"] ?? ""); ?>';
                const currentLocationName = norm(currentLocationDisplay);

                // Detect changes
                const classChanged = classVal && classVal !== currentClass;
                const admissionTypeChanged = admissionType && admissionType !== currentAdmissionType;
                const dateChanged = !!effectiveMonth;

                const newLocationDisplay = locationId ?
                    $('#modal-location-select-' + studentId + ' option[value="' + locationId + '"]').text().trim() :
                    '';
                const newLocationName = norm(newLocationDisplay);
                const locationChanged = locationId && newLocationName !== currentLocationName;

                // Nothing changed — only one combined check
                if (!classChanged && !admissionTypeChanged && !dateChanged && !locationChanged) {
                    alert('No changes detected. Please modify at least one field.');
                    return;
                }

                // Mandatory checks
                if (!effectiveMonth) {
                    alert('Please select an effective month.');
                    return;
                }

                if (classChanged && !classVal) {
                    alert('Please select a class.');
                    return;
                }

                if (admissionTypeChanged && !admissionType) {
                    alert('Please select an access category.');
                    return;
                }

                if (!remarks) {
                    alert('Remarks are required for plan updates.');
                    return;
                }

                if (!locationId) {
                    alert('Please select a location.');
                    return;
                }

                // Format effective date (Month Year)
                const [year, month] = effectiveMonth.split('-');
                const dateObj = new Date(year, month - 1);
                const monthName = dateObj.toLocaleString('default', {
                    month: 'long'
                });
                const effectiveDateDisplay = `${monthName} ${year}`;

                // Resolve final values (new plan)
                const newPlanType = admissionTypeChanged ? admissionType : currentAdmissionType;
                const newClass = classChanged ? classVal : currentClass;
                const newLocation = locationChanged ? newLocationDisplay : currentLocationDisplay;

                // Build clear confirmation message
                let confirmationMessage = '';
                confirmationMessage += 'STUDENT PLAN CHANGE CONFIRMATION\n';
                confirmationMessage += '----------------------------------\n\n';

                confirmationMessage += 'CURRENT PLAN:\n';
                confirmationMessage += `• Plan Type : ${currentAdmissionType || 'N/A'}\n`;
                confirmationMessage += `• Class     : ${currentClass || 'N/A'}\n`;
                confirmationMessage += `• Location  : ${currentLocationDisplay || 'N/A'}\n\n`;

                confirmationMessage += 'NEW PLAN:\n';
                confirmationMessage += `• Plan Type : ${newPlanType}\n`;
                confirmationMessage += `• Class     : ${newClass}\n`;
                confirmationMessage += `• Location  : ${newLocation}\n`;
                confirmationMessage += `• Effective From : ${effectiveDateDisplay}\n\n`;

                confirmationMessage += 'This change will update the student’s plan history.\n';
                confirmationMessage += 'Click OK to confirm or Cancel to review changes.';

                // Final confirmation
                if (confirm(confirmationMessage)) {
                    submitPlanUpdate(
                        studentId,
                        newClass,
                        newPlanType,
                        locationId,
                        effectiveMonth + '-01',
                        remarks
                    );
                }
            });

            // Simple submit function
            function submitPlanUpdate(studentId, classVal, admissionType, locationId, effectiveFromDate, remarks) {
                const mainForm = document.getElementById('studentProfileForm');

                // Add hidden inputs
                const addHiddenInput = (name, value) => {
                    const existing = mainForm.querySelector(`input[name="${name}"]`);
                    if (existing) existing.remove();

                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value || '';
                    mainForm.appendChild(input);
                };

                addHiddenInput('plan_update_class', classVal);
                addHiddenInput('plan_update_type_of_admission', admissionType);
                addHiddenInput('plan_update_location_id', locationId);
                addHiddenInput('plan_update_effective_from_date', effectiveFromDate);
                addHiddenInput('plan_update_remarks', remarks);

                // Close modal and submit
                $('#updatePlanModal-' + studentId).modal('hide');
                setTimeout(() => mainForm.submit(), 300);
            }
        });

        // Load plan history when modal opens
        $('[id^="planHistoryModal-"]').on('show.bs.modal', function() {
            const modalId = $(this).attr('id');
            const studentId = modalId.split('-').pop();

            const loadingEl = $('#planHistoryLoading-' + studentId);
            const contentEl = $('#planHistoryContent-' + studentId);
            const emptyEl = $('#planHistoryEmpty-' + studentId);
            const errorEl = $('#planHistoryError-' + studentId);
            const bodyEl = $('#planHistoryBody-' + studentId);

            loadingEl.show();
            contentEl.hide();
            emptyEl.hide();
            errorEl.hide();
            bodyEl.empty();

            $.ajax({
                url: 'get_plan_history.php',
                type: 'GET',
                data: {
                    student_id: studentId
                },
                dataType: 'json',
                success: function(response) {
                    loadingEl.hide();

                    if (response.success && response.data.length > 0) {
                        let html = '';
                        const today = new Date().toISOString().split('T')[0];

                        response.data.forEach(function(plan) {
                            const effectiveFrom = plan.effective_from;
                            const effectiveUntil = plan.effective_until;

                            let isCurrent = false;
                            if (effectiveUntil === null) {
                                isCurrent = (today >= effectiveFrom);
                            } else {
                                isCurrent = (today >= effectiveFrom && today <= effectiveUntil);
                            }
                            if (today < effectiveFrom) {
                                isCurrent = false;
                            }

                            const rowClass = isCurrent ? 'table-primary' : '';
                            const fromDate = new Date(effectiveFrom);
                            const fromFormatted = fromDate.toLocaleDateString('en-GB', {
                                day: '2-digit',
                                month: 'short',
                                year: 'numeric'
                            });

                            let untilFormatted = '';
                            if (effectiveUntil) {
                                const untilDate = new Date(effectiveUntil);
                                untilFormatted = untilDate.toLocaleDateString('en-GB', {
                                    day: '2-digit',
                                    month: 'short',
                                    year: 'numeric'
                                });
                            }

                            const createdDate = new Date(plan.created_at);
                            const createdFormatted = createdDate.toLocaleDateString('en-GB', {
                                day: '2-digit',
                                month: '2-digit',
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit',
                                hour12: true
                            });

                            const creatorDisplay = plan.created_by_name === plan.created_by_id ?
                                plan.created_by_id :
                                `${plan.created_by_name} (${plan.created_by_id})`;

                            //     html += `<tr class="${rowClass}">
                            //     <td>${escapeHtml(plan.category_type)}</td>
                            //     <td>${escapeHtml(plan.class || '')}</td>
                            //     <td>${escapeHtml(plan.location_name || 'N/A')}</td>
                            //     <td>${fromFormatted}</td>
                            //     <td>${untilFormatted}</td>
                            //     <td>${escapeHtml(plan.remarks)}</td>
                            //     <td>${createdFormatted}</td>
                            //     <td>${escapeHtml(creatorDisplay)}</td>
                            //     <td>
                            //         <button class="btn btn-sm btn-outline-primary edit-history-btn"
                            //             data-bs-toggle="modal"
                            //             data-bs-target="#editHistoryModal"
                            //             data-history-id="${plan.id}"
                            //             data-effective-until="${plan.effective_until || ''}"
                            //             data-is-valid="${plan.is_valid ? '1' : '0'}"
                            //             data-remarks="${escapeHtml(plan.remarks || '')}"
                            //             data-plan-type="${escapeHtml(plan.category_type || '')}"
                            //             data-class="${escapeHtml(plan.class || '')}"
                            //             data-student-id="${studentId}">
                            //             <i class="bi bi-pencil"></i> Edit
                            //         </button>
                            //     </td>
                            // </tr>`;
                            const hasOpenEnd = !plan.effective_until;
                            const isActiveRow = hasOpenEnd || (plan.is_valid == 1 && !plan.effective_until);

                            // Rule:
                            //   Admin      → edit allowed on ALL rows
                            //   Non-Admin  → edit allowed ONLY on active (open-ended) rows
                            const canEdit = IS_ADMIN ? true : hasOpenEnd;

                            html += `<tr class="${rowClass}">
                            <td>${escapeHtml(plan.category_type)}</td>
                            <td>${escapeHtml(plan.class || '')}</td>
                            <td>${escapeHtml(plan.location_name || 'N/A')}</td>
                            <td>${fromFormatted}</td>
                            <td>${untilFormatted}</td>
                            <td>${escapeHtml(plan.remarks)}</td>
                            <td>${createdFormatted}</td>
                            <td>${escapeHtml(creatorDisplay)}</td>
                            <td>
                                ${canEdit ? `
                                    <button class="btn btn-sm btn-outline-primary edit-history-btn"
                                        data-bs-toggle="modal"
                                        data-bs-target="#editHistoryModal"
                                        data-history-id="${plan.id}"
                                        data-effective-until="${plan.effective_until || ''}"
                                        data-is-valid="${plan.is_valid ? '1' : '0'}"
                                        data-remarks="${escapeHtml(plan.remarks || '')}"
                                        data-plan-type="${escapeHtml(plan.category_type || '')}"
                                        data-class="${escapeHtml(plan.class || '')}"
                                        data-student-id="${studentId}">
                                        <i class="bi bi-pencil"></i> Edit
                                    </button>
                                ` : `<span class="text-muted small">Closed</span>`}
                            </td>
                        </tr>`;
                        });

                        bodyEl.html(html);
                        contentEl.show();
                    } else {
                        emptyEl.show();
                    }
                },
                error: function() {
                    loadingEl.hide();
                    errorEl.show();
                }
            });
        });

        // Populate the edit modal from the clicked button
        $('#editHistoryModal').on('show.bs.modal', function(event) {
            const $trigger = $(event.relatedTarget);

            if (!$trigger || !$trigger.hasClass('edit-history-btn')) return;

            const id = $trigger.data('history-id');
            const effectiveUntil = $trigger.data('effective-until') || '';
            const isValid = $trigger.data('is-valid') == '1';
            const remarks = $trigger.data('remarks') || '';
            const planType = $trigger.data('plan-type') || '';
            const classVal = $trigger.data('class') || '';
            const studentId = $trigger.data('student-id');

            $('#editHistoryId').val(id);
            $('#editEffectiveUntil').val(effectiveUntil ? effectiveUntil.substring(0, 10) : '');
            $('#editIsValid').val(isValid ? '1' : '0');
            $('#editRemarks').val(remarks);
            $('#editHistoryMeta').text(`${planType} / ${classVal}`);

            $('#editHistoryModal').data('student-id', studentId);

            $('#editHistoryAlert').addClass('d-none').text('');
        });

        // Back to History button
        $(document).on('click', '.back-to-history-btn', function() {
            const studentId = $('#editHistoryModal').data('student-id');
            const editModalEl = document.getElementById('editHistoryModal');
            const editModalInstance = bootstrap.Modal.getInstance(editModalEl);

            if (editModalInstance) editModalInstance.hide();

            if (studentId) {
                editModalEl.addEventListener('hidden.bs.modal', function handler() {
                    editModalEl.removeEventListener('hidden.bs.modal', handler);
                    const historyModalEl = document.getElementById('planHistoryModal-' + studentId);
                    if (historyModalEl) {
                        new bootstrap.Modal(historyModalEl).show();
                    }
                });
            }
        });

        // Helper function to escape HTML
        function escapeHtml(text) {
            if (text === null || text === undefined || text === '') {
                return '';
            }

            const stringText = String(text);

            const map = {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            };
            return stringText.replace(/[&<>"']/g, function(m) {
                return map[m];
            });
        }
    </script>
    <script>
        $(document).ready(function() {
            // Initialize Select2 for student IDs
            $('#student_id').select2({
                ajax: {
                    url: 'fetch_students.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return {
                            q: params.term
                        };
                    },
                    processResults: function(data) {
                        return {
                            results: data.results || []
                        };
                    },
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Search by Student ID or Name',
                allowClear: true,
                width: '100%',
            });

            // Pre-select if URL has student_id parameter
            <?php if (!empty($_GET['student_id'])): ?>
                var currentStudentId = '<?php echo $_GET['student_id']; ?>';

                var $studentSelect = $('#student_id');
                if ($studentSelect.find('option[value="' + currentStudentId + '"]').length === 0) {
                    $.ajax({
                        url: 'fetch_students.php',
                        data: {
                            q: currentStudentId,
                            exact: true
                        },
                        dataType: 'json',
                        success: function(data) {
                            if (data.results && data.results.length > 0) {
                                var student = data.results[0];
                                var option = new Option(
                                    student.text,
                                    student.id,
                                    true,
                                    true
                                );
                                $studentSelect.append(option).trigger('change');
                            } else {
                                var option = new Option(
                                    currentStudentId,
                                    currentStudentId,
                                    true,
                                    true
                                );
                                $studentSelect.append(option).trigger('change');
                            }
                        }
                    });
                }
            <?php endif; ?>

            // Fix for form submission - ensure select is valid
            $('form').on('submit', function(e) {
                var $select = $('#student_id');
                if (!$select.val()) {
                    e.preventDefault();
                    alert('Please select a student');
                    $select.focus();
                }
            });
        });
    </script>

    <!-- Add tooltip functionality if needed -->
    <script>
        $(document).ready(function() {
            $('.status-flag').each(function() {
                var status = $(this).data('status');
                var tooltipText = 'Student Status: ' + status;

                $(this).attr('title', tooltipText);
                $(this).attr('data-bs-toggle', 'tooltip');
                $(this).attr('data-bs-placement', 'top');
            });

            var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
            var tooltipList = tooltipTriggerList.map(function(tooltipTriggerEl) {
                return new bootstrap.Tooltip(tooltipTriggerEl);
            });

            $('.status-flag').on('click', function() {
                var status = $(this).data('status');
                navigator.clipboard.writeText(status).then(function() {
                    var originalText = $(this).find('.flag-text').text();
                    $(this).find('.flag-text').text('Copied!');

                    setTimeout(function() {
                        $('.status-flag .flag-text').text(originalText);
                    }, 1000);
                }.bind(this));
            });
        });
    </script>

    <script>
        // ============================================
        // PLAN HISTORY EDIT
        // ============================================

        // Submit the edit form
        $('#editHistoryForm').on('submit', function(e) {
            e.preventDefault();

            const $btn = $('#editHistorySubmitBtn');
            const originalBtnHtml = $btn.html();

            $btn.prop('disabled', true)
                .html('<span class="spinner-border spinner-border-sm me-1"></span>Saving...');
            $('#editHistoryAlert').addClass('d-none');

            const payload = {
                id: $('#editHistoryId').val(),
                effective_until: $('#editEffectiveUntil').val(),
                is_valid: $('#editIsValid').val() === '1' ? 'true' : 'false',
                remarks: $('#editRemarks').val()
            };

            $.ajax({
                url: 'update_plan_history.php',
                type: 'POST',
                data: payload,
                dataType: 'json',
                success: function(response) {
                    $btn.prop('disabled', false).html(originalBtnHtml);

                    if (response.success) {
                        $('#editHistoryAlert')
                            .removeClass('d-none alert-danger')
                            .addClass('alert-success')
                            .text(response.message || 'Updated successfully.');

                        const studentId = $('#editHistoryModal').data('student-id');

                        setTimeout(() => {
                            const editModalEl = document.getElementById('editHistoryModal');
                            const editModalInstance = bootstrap.Modal.getInstance(editModalEl);
                            if (editModalInstance) editModalInstance.hide();

                            if (studentId) {
                                editModalEl.addEventListener('hidden.bs.modal', function handler() {
                                    editModalEl.removeEventListener('hidden.bs.modal', handler);

                                    const historyModalEl = document.getElementById('planHistoryModal-' + studentId);
                                    if (historyModalEl) {
                                        const historyModal = new bootstrap.Modal(historyModalEl);
                                        historyModal.show();
                                    }
                                });
                            }
                        }, 700);
                    } else {
                        $('#editHistoryAlert')
                            .removeClass('d-none alert-success')
                            .addClass('alert-danger')
                            .text(response.error || 'Update failed.');
                    }
                },
                error: function(xhr, status, error) {
                    $btn.prop('disabled', false).html(originalBtnHtml);
                    $('#editHistoryAlert')
                        .removeClass('d-none alert-success')
                        .addClass('alert-danger')
                        .text('Request failed: ' + error);
                }
            });
        });
    </script>
</body>

</html>