<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

// Start output buffering to prevent header issues
ob_start();

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// ===== Location ID → name lookup (basebranch, depb, etc.) =====
$locationMap = [];
$locRes = pg_query($con, "SELECT id, name FROM office_locations");
if ($locRes) {
    while ($r = pg_fetch_assoc($locRes)) {
        $locationMap[(string)$r['id']] = $r['name'];
    }
    pg_free_result($locRes);
}

/**
 * Resolve a location value (ID or legacy name) to a display name.
 */
/** HTML-escape a profile value for output. */
function hrms_e($v)
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Escaped link target: only http(s) links, so a saved "javascript:" value can't run. */
function hrms_url($v)
{
    $v = trim((string)($v ?? ''));
    return preg_match('#^https?://#i', $v) ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : '#';
}

function locationName($locationMap, $value)
{
    if ($value === null || $value === '') return '';
    $key = (string)$value;
    return $locationMap[$key] ?? $value; // fall back to raw value if not found
}
?>
<?php
$search_id = ($role === 'Admin')
    ? (isset($_GET['associatenumber']) ? strtoupper($_GET['associatenumber']) : null)
    : strtoupper($associatenumber);

// Deny access if non-Admin user manipulates the URL
if ($role !== 'Admin' && isset($_GET['associatenumber']) && strtoupper($_GET['associatenumber']) !== strtoupper($associatenumber)) {
    echo "<script>
    alert('You are not authorized to view this data.');
    window.location.href = 'hrms.php?associatenumber=" . rawurlencode($associatenumber) . "';
</script>";
    exit;
}

// ===== ADD HISTORY TRACKING HELPER FUNCTIONS HERE =====
/**
 * Log employment field changes to associate_employment_history table
 * Also closes the previous "current" record by setting effective_to
 */
function logEmploymentHistory($con, $associatenumber, $fieldName, $oldValue, $newValue, $changedBy, $changeReason = null, $effectiveFrom = null)
{
    if ((string)$oldValue === (string)$newValue) {
        return;
    }

    // If effective_from is not provided, fall back to today
    if (empty($effectiveFrom) || !strtotime($effectiveFrom)) {
        $effectiveFrom = date('Y-m-d');
    }

    // Close the previous open record: effective_to = (new effective_from - 1 day)
    $closeQuery = "UPDATE associate_employment_history 
                   SET effective_to = ($1::date - INTERVAL '1 day')
                   WHERE associatenumber = $2 
                     AND field_name = $3 
                     AND effective_to IS NULL";
    pg_query_params($con, $closeQuery, [$effectiveFrom, $associatenumber, $fieldName]);

    $insertQuery = "INSERT INTO associate_employment_history 
                    (associatenumber, field_name, old_value, new_value, changed_by, 
                     effective_from, effective_to, change_reason) 
                    VALUES ($1, $2, $3, $4, $5, $6::date, NULL, $7)";

    pg_query_params($con, $insertQuery, [
        $associatenumber,
        $fieldName,
        $oldValue,
        $newValue,
        $changedBy,
        $effectiveFrom,
        $changeReason
    ]);
}
// ===== END HELPER FUNCTIONS =====

// Step 1: Fetch current associate data (this part remains the same)
$sql = "SELECT 
    m.*,
    o.security_deposit_amount,
    o.security_deposit_currency,
    o.security_deposit_transaction_id,
    ae.donate_security_deposit
FROM 
    rssimyaccount_members m
LEFT JOIN 
    onboarding o ON o.onboarding_associate_id = m.associatenumber
LEFT JOIN 
    associate_exit ae ON ae.exit_associate_id = m.associatenumber
WHERE 
    m.associatenumber = $1;
";
$result = pg_query_params($con, $sql, [(string)$search_id]);
$resultArr = pg_fetch_all($result);

// Ensure data is fetched correctly
if ($resultArr && count($resultArr) > 0) {
    $currentAssociate = $resultArr[0]; // Assuming we fetch one record
    $supervisorID = $currentAssociate['supervisor']; // Fetch the supervisor ID
}

// Step 2: Fetch active managers data
$sql_managers = "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus = 'Active'";
$result_managers = pg_query($con, $sql_managers);

// Check if there are any active managers
if ($result_managers && pg_num_rows($result_managers) > 0) {
    $managersArr = pg_fetch_all($result_managers);
} else {
    echo "No active managers found.";
    exit;
}

// Step 3: Fetch the supervisor's full name (can be inactive)
if (!empty($supervisorID)) {
    $result_supervisor = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$supervisorID]);

    if ($result_supervisor && pg_num_rows($result_supervisor) > 0) {
        $supervisor = pg_fetch_assoc($result_supervisor);
        $supervisorFullName = $supervisor['fullname'];
    }
}

// Close the result resources
pg_free_result($result);
pg_free_result($result_managers);
if (isset($result_supervisor)) {
    pg_free_result($result_supervisor);
}
?>
<?php
// SQL query to fetch active designation
$sql = "SELECT designation, grade FROM designation WHERE is_inactive = FALSE ORDER BY designation ASC";
$result = pg_query($con, $sql);

// Check if the query was successful
if ($result) {
    $roles = pg_fetch_all($result);
} else {
    echo "An error occurred while fetching roles.";
    exit;
}
?>
<?php
// Query the database to get the available roles (excluding inactive roles)
$query = "SELECT role_name FROM roles WHERE is_active = TRUE";
$result = pg_query($con, $query);

// Generate the role options
$role_options = [];
if ($result && pg_num_rows($result) > 0) {
    while ($row = pg_fetch_assoc($result)) {
        $role_options[] = $row['role_name'];
    }
}
?>
<?php
/* =====================================================================
 * SAVE HANDLER
 * - Every changed field is normalised and validated on the server (hrms_profile_rules.php),
 *   so bad data can't be saved even if the browser checks are bypassed.
 * - Only fields actually posted are considered (cards not in edit mode post nothing).
 * - Values are compared un-escaped, so text with apostrophes isn't treated as "changed".
 * - All SQL uses parameters.
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/hrms_profile_rules.php';

    // Small helper: show a message and go back without saving anything
    $hrmsAlertBack = function ($msg) {
        echo '<script>alert(' . json_encode($msg) . '); window.history.back();</script>';
        exit;
    };
    $hrmsAlertReload = function ($msg) {
        echo '<script>alert(' . json_encode($msg) . ');
            if (window.history.replaceState) { window.history.replaceState(null, null, window.location.href); }
            window.location.reload();</script>';
        exit;
    };

    $result = pg_query_params($con, "SELECT * FROM rssimyaccount_members WHERE associatenumber = $1", [$search_id]);

    if ($result && pg_num_rows($result) > 0) {
        $current_data = pg_fetch_assoc($result);
        $fullname = $current_data['fullname'];
        $requestedby_email = $current_data['email'];
        $isOwnRecord = ($search_id === strtoupper($associatenumber));

        // Field groups (unchanged)
        $admin_only_fields = [
            'doj',
            'basebranch',
            'depb',
            'engagement',
            'job_type',
            'external_organisation',
            'position',
            'class',
            'role',
            'supervisor',
            'filterstatus',
            'salary',
            'absconding',
            'shift',
            'effectivedate',
            'remarks',
            'scode',
            'photo',
            'security_deposit',
            'is_paid_membership',
            'mandatory_training_pending',
            'project'
        ];
        $user_editable_fields = [
            'workexperience',
            'eduq',
            'mjorsub',
            'phone',
            'alt_phone',
            'email',
            'alt_email',
            'currentaddress',
            'permanentaddress',
            'panno',
            'linkedin',
            'religion',
            'caste',
            'father_name',
            'mother_name',
            'blood_group',
            'emergency_contact1',
            'emergency_contact2',
            'contact_person1',
            'contact_person2',
            'college_name',
            'enrollment_number'
        ];
        $fields_requiring_approval = [
            'workexperience',
            'eduq',
            'mjorsub',
            'phone',
            'alt_phone',
            'email',
            'alt_email',
            'panno',
            'raw_photo',
            'college_name',
            'enrollment_number'
        ];
        $history_tracked_fields = ['engagement', 'job_type', 'external_organisation', 'position', 'class', 'shift', 'grade'];

        // ---- 1. Collect the posted values that really changed ----
        $changes = [];   // field => new value (null = clear)
        foreach (array_merge($admin_only_fields, $user_editable_fields) as $field) {
            if (!array_key_exists($field, $_POST)) continue;   // card not in edit mode -> nothing posted
            $raw = $_POST[$field];
            if (is_array($raw)) $raw = end($raw);
            if ($field === 'absconding') {
                $new_value = ($raw === 'Yes') ? 'Yes' : null;
            } elseif ($field === 'is_paid_membership' || $field === 'mandatory_training_pending') {
                $new_value = ($raw === 't') ? 't' : 'f';
            } else {
                $new_value = hrms_normalise($field, $raw);
            }
            $current_value = $current_data[$field] ?? null;
            if ($current_value === '') $current_value = null;
            if ((string)$new_value === (string)$current_value && ($new_value === null) === ($current_value === null)) continue;
            $changes[$field] = $new_value;
        }

        // External Associate: the organisation name belongs only to that job type
        $jobTypeAfter = array_key_exists('job_type', $changes) ? $changes['job_type'] : ($current_data['job_type'] ?? null);
        if ($jobTypeAfter !== 'External Associate') {
            if (array_key_exists('job_type', $changes) && !empty($current_data['external_organisation'])) {
                $changes['external_organisation'] = null;          // job type changed away from External: clear it
            } elseif (array_key_exists('external_organisation', $changes)) {
                unset($changes['external_organisation']);          // not external: nothing to save
            }
        }

        // ---- 2. Who may change what ----
        $update_values = [];            // field => value, saved straight away
        $pending_approval_fields = [];  // field => value, sent for approval
        $unauthorized_updates = [];
        foreach ($changes as $field => $new_value) {
            if ($role === 'Admin' && in_array($field, $admin_only_fields, true)) {
                if ($isOwnRecord) $unauthorized_updates[] = $field;   // Admins can't change their own employment data
                else $update_values[$field] = $new_value;
            } elseif ($isOwnRecord && in_array($field, $user_editable_fields, true)) {
                if (in_array($field, $fields_requiring_approval, true)) $pending_approval_fields[$field] = $new_value;
                else $update_values[$field] = $new_value;
            } else {
                $unauthorized_updates[] = $field;
            }
        }
        if ($unauthorized_updates) {
            $hrmsAlertBack('You are not authorized to update the following fields: ' . implode(', ', array_map('hrms_label', $unauthorized_updates)));
        }
        if (!$changes) {
            $hrmsAlertBack('No changes were made to your profile.');
        }

        // ---- 3. Validate (only the values being saved / requested) ----
        $locationsForCheck = $locationMap;
        $ctx = [
            'locations'    => $locationsForCheck,
            'designations' => array_column($roles ?: [], 'designation'),
            'roles'        => $role_options,
            'managers'     => array_map('strtoupper', array_column($managersArr ?: [], 'associatenumber')),
            'self'         => $search_id,
        ];
        $errors = [];
        foreach ($changes as $field => $value) {
            if ($msg = hrms_validate_field($field, $value, $ctx)) $errors[] = $msg;
        }
        $finalValues = array_merge($current_data, $changes);
        // Checked only when the job type or organisation is being changed, so older records don't block other edits
        if ((array_key_exists('job_type', $changes) || array_key_exists('external_organisation', $changes))
            && ($finalValues['job_type'] ?? '') === 'External Associate'
            && trim((string)($finalValues['external_organisation'] ?? '')) === '') {
            $errors[] = 'External Organisation Name is required for an External Associate.';
        }
        $errors = array_merge($errors, hrms_validate_pairs($finalValues, array_keys($changes)));
        if ($errors) {
            $hrmsAlertBack("Please correct the following and try again:\n\n- " . implode("\n- ", $errors));
        }

        // Supporting-document confirmations (same rules as before)
        if ((array_key_exists('eduq', $changes) || array_key_exists('mjorsub', $changes)) && !isset($_POST['markSheetCheckbox'])) {
            $hrmsAlertBack('Please confirm that you have uploaded the mark sheet by checking the checkbox.');
        }
        if (array_key_exists('workexperience', $changes) && !isset($_POST['workexperienceDocumentCheckbox'])) {
            $hrmsAlertBack('Please confirm that you have uploaded the supporting document for Relevant Previous Experience by checking the checkbox.');
        }
        if (
            array_key_exists('caste', $changes) && $changes['caste'] !== null && strtolower($changes['caste']) !== 'general'
            && $changes['caste'] !== 'Prefer not to disclose' && !isset($_POST['casteCertificateCheckbox'])
        ) {
            $hrmsAlertBack('If you have selected a caste other than General, please confirm that you have uploaded a valid caste certificate by checking the checkbox.');
        }

        // Designation decides the grade
        $old_values_for_history = [];
        foreach ($history_tracked_fields as $f) $old_values_for_history[$f] = $current_data[$f] ?? null;
        if (array_key_exists('position', $update_values)) {
            $g = pg_query_params($con, "SELECT grade FROM designation WHERE designation = $1 AND is_inactive = FALSE", [$update_values['position']]);
            if ($g && pg_num_rows($g) > 0) {
                $grade = pg_fetch_result($g, 0, 0);
                if ($grade !== $current_data['grade']) $update_values['grade'] = $grade;
            }
        }

        // ---- 4. Save direct updates ----
        $cmdtuples = null;
        if ($update_values) {
            $set = [];
            $params = [];
            foreach ($update_values as $field => $value) {
                $params[] = $value;
                $set[] = pg_escape_identifier($con, $field) . ' = $' . count($params);
            }
            $params[] = $search_id;
            $update_result = pg_query_params($con, "UPDATE rssimyaccount_members SET " . implode(', ', $set) . " WHERE associatenumber = $" . count($params), $params);
            $cmdtuples = $update_result ? pg_affected_rows($update_result) : 0;
            if ($cmdtuples !== 1) {
                error_log('hrms.php update failed for ' . $search_id . ': ' . pg_last_error($con));
                $hrmsAlertBack('Error: We encountered an error while updating the record. Nothing was saved. Please try again.');
            }

            // Access role changed -> keep associate_roles in step (only after the save succeeded)
            if (array_key_exists('role', $update_values)) {
                $rr = pg_query_params($con, "SELECT id FROM roles WHERE role_name = $1 AND is_active = true", [$update_values['role']]);
                if ($rr && pg_num_rows($rr) > 0) {
                    $role_id = pg_fetch_result($rr, 0, 0);
                    pg_query_params($con, "UPDATE associate_roles SET effective_to = CURRENT_DATE - INTERVAL '1 day' WHERE associatenumber = $1 AND effective_to IS NULL", [$search_id]);
                    if (!pg_query_params($con, "INSERT INTO associate_roles (associatenumber, role_id, assigned_by, effective_from) VALUES ($1, $2, $3, CURRENT_DATE)", [$search_id, $role_id, $associatenumber])) {
                        error_log("Failed to insert associate_role for $search_id: " . pg_last_error($con));
                    }
                }
            }

            // Employment history for tracked fields
            $changeReason = mb_substr(trim($_POST['change_reason'] ?? ''), 0, 200) ?: null;
            $effectiveFrom = trim($_POST['effective_from'] ?? '') ?: null;
            if ($effectiveFrom && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) $effectiveFrom = null;
            foreach ($history_tracked_fields as $tracked_field) {
                if (array_key_exists($tracked_field, $update_values)) {
                    logEmploymentHistory(
                        $con,
                        $search_id,
                        $tracked_field,
                        $old_values_for_history[$tracked_field] ?? null,
                        $update_values[$tracked_field],
                        $associatenumber,
                        $changeReason,
                        $effectiveFrom
                    );
                }
            }
        }

        // ---- 5. Change requests that need approval ----
        $already_pending = [];
        $submitted = [];
        foreach ($pending_approval_fields as $field => $value) {
            $chk = pg_query_params($con, "SELECT reviewer_status FROM hrms_workflow WHERE associatenumber = $1 AND fieldname = $2 ORDER BY submission_timestamp DESC LIMIT 1", [$search_id, $field]);
            if ($chk && pg_num_rows($chk) > 0 && pg_fetch_result($chk, 0, 0) === 'Pending') {
                $already_pending[] = hrms_label($field);
                continue;
            }
            // Stored escaped: the HRMS Worklist puts this value into its approval UPDATE as text
            $ok = pg_query_params(
                $con,
                "INSERT INTO hrms_workflow (associatenumber, fieldname, submitted_value, submission_timestamp, reviewer_status) VALUES ($1, $2, $3, NOW(), 'Pending')",
                [$search_id, $field, $value === null ? '' : pg_escape_string($con, $value)]
            );
            if (!$ok) {
                error_log('hrms_workflow insert failed: ' . pg_last_error($con));
                $hrmsAlertBack('An error occurred while submitting the change request for ' . hrms_label($field) . '.');
            }
            $submitted[] = hrms_label($field);
        }
        if ($submitted && !empty($requestedby_email)) {
            sendEmail("hrms_workflow", [
                "associatenumber" => $search_id,
                "fullname" => $fullname,
                "pending_fields_list" => implode(', ', $submitted),
                "now" => date("d/m/Y g:i a"),
            ], $requestedby_email);
        }

        // ---- 6. Tell the user what happened ----
        $msg = [];
        $savedLabels = array_map('hrms_label', array_keys($update_values));
        if ($savedLabels) $msg[] = 'Updated: ' . implode(', ', $savedLabels) . '.';
        if ($submitted) $msg[] = 'Sent for approval: ' . implode(', ', $submitted) . '. These will change once approved.';
        if ($already_pending) $msg[] = 'Not sent (you already have a pending request): ' . implode(', ', $already_pending) . '. Please wait for approval or rejection.';
        if ($savedLabels || $submitted) $hrmsAlertReload(implode("\n\n", $msg));
        $hrmsAlertBack(implode("\n\n", $msg) ?: 'No changes were made to your profile.');
    }
}
ob_end_flush();
?>

<?php
// Define card access based on role
$card_access = [
    'Admin' => ['current-location', 'current_project', 'roles', 'compensation', 'employee_status', 'admin_console', 'miscellaneous'], // Admin can edit these cards
];

// Determine accessible cards for Admin
$accessible_cards = isset($card_access[$role]) ? $card_access[$role] : [];

// Non-Admin specific logic
if ($search_id === $associatenumber) {
    $accessible_cards = ['address_details', 'national_identifier', 'religion-caste', 'qualification', 'experience', 'social', 'emergency_contacts']; // Non-Admin can edit these cards only for their own data
}
?>
<?php
// Query to get the latest submission status for each fieldname per associatenumber, excluding older 'Pending' requests
$query = "
    SELECT workflow.fieldname, workflow.reviewer_status
    FROM hrms_workflow AS workflow
    WHERE workflow.reviewer_status = 'Pending'
      AND workflow.associatenumber = $1
      AND workflow.workflow_id = (
          SELECT workflow_id
          FROM hrms_workflow
          WHERE associatenumber = workflow.associatenumber 
            AND fieldname = workflow.fieldname
          ORDER BY submission_timestamp DESC
          LIMIT 1
      )
    ORDER BY workflow.fieldname
";

$result = pg_query_params($con, $query, [$search_id]);

$pendingFields = [];
if ($result) {
    while ($row = pg_fetch_assoc($result)) {
        $pendingFields[] = [
            'fieldname' => $row['fieldname'],
            'status' => $row['reviewer_status']
        ];
    }
}

// Pass filtered pendingFields to JavaScript
echo "<script>
    var pendingFields = " . json_encode($pendingFields) . ";
</script>";
?>

<script>
    // Pass the PHP array of pending fields to JavaScript
    var pendingFields = <?php echo json_encode($pendingFields); ?>;
</script>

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
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        /* ---------- HRMS profile – light, calm layout (rm design) ---------- */
        .hr-look { display: flex; gap: 10px; align-items: center; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 14px; margin-bottom: 14px; flex-wrap: wrap; }
        .hr-look .select2-container { width: 340px !important; max-width: 100%; }
        .hr-hero { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 20px 22px; margin-bottom: 16px; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 18px; align-items: start; }
        @media (max-width: 991px) { .hr-hero { grid-template-columns: auto minmax(0, 1fr); } .hr-hero .hr-contact { grid-column: 1 / -1; } }
        .profile-img { width: 88px; height: 88px; border-radius: 50%; background: var(--rm-brand-soft); display: flex; align-items: center; justify-content: center; overflow: hidden; border: 3px solid #fff; box-shadow: 0 0 0 1px var(--rm-line); }
        .profile-img-img { width: 100%; height: 100%; object-fit: cover; }
        .initials { font-size: 28px; font-weight: 700; color: var(--rm-brand); }
        .hr-name { font-size: 1.35rem; font-weight: 700; margin: 0; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; color: var(--rm-ink); }
        .hr-sub { color: var(--rm-sub); font-size: .9rem; margin-top: 2px; }
        .hr-facts { display: flex; flex-wrap: wrap; gap: 6px 26px; margin-top: 12px; font-size: .88rem; }
        .hr-facts div span { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); }
        .hr-links { display: flex; gap: 8px; margin-top: 14px; flex-wrap: wrap; }
        .hr-links .dropdown-container { position: relative; }
        .hr-links .dropdown-container > span { display: inline-flex; align-items: center; gap: 4px; border: 1px solid var(--rm-line); border-radius: 99px; padding: 4px 12px; font-size: .82rem; font-weight: 600; color: #475569; background: #fff; user-select: none; }
        .hr-links .dropdown-container > span:hover { background: var(--rm-soft); }
        .hr-links .down-arrow { font-size: 12px !important; margin-left: 2px !important; }
        .hr-contact { font-size: .88rem; display: flex; flex-direction: column; gap: 6px; min-width: 220px; }
        .hr-contact div { display: flex; gap: 8px; align-items: center; color: #374151; word-break: break-all; }
        .hr-contact i { color: #94a3b8; }
        .hr-pending { display: flex; gap: 10px; align-items: flex-start; background: var(--rm-warn-soft); color: var(--rm-warn); border-radius: 12px; padding: 10px 14px; margin-bottom: 16px; font-size: .88rem; }

        .floating-dropdown { position: absolute; top: calc(100% + 6px); left: 0; background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .12); padding: 8px 10px; min-width: 260px; max-width: 320px; z-index: 1000; overflow-y: auto; max-height: 400px; font-size: .85rem; }
        .hierarchy-item { display: flex; align-items: center; padding: 6px 0; gap: 8px; }
        .icon-container img { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; }
        .hierarchy-item .profile-pic { width: 36px; height: 36px; flex: none; border-radius: 50%; display: flex; justify-content: center; align-items: center; background: #eef1f5; font-size: 13px; font-weight: 700; text-transform: uppercase; color: #475569; margin-right: 0; }

        /* Layout: side menu + content */
        .hr-layout { display: grid; grid-template-columns: 230px minmax(0, 1fr); gap: 18px; align-items: start; }
        @media (max-width: 767px) { .hr-layout { grid-template-columns: 1fr; } }
        .sidebar_two { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 8px; position: sticky; top: 76px; }
        #sidebar_two .nav-link, #mobile-menu-items .nav-link { color: #475569; padding: 9px 12px; border-radius: 9px; font-size: .9rem; font-weight: 600; border-left: 0; }
        #sidebar_two .nav-link:hover { background: var(--rm-soft); color: var(--rm-ink); }
        #sidebar_two .nav-link.active, #mobile-menu-items .nav-link.active { background: var(--rm-brand-soft); color: var(--rm-brand); }
        #sidebar_two .nav-link i, #mobile-menu-items .nav-link i { pointer-events: none; } /* taps land on the link, not the icon */
        #mobileAccordion { margin-bottom: 12px; }
        #mobileAccordion .accordion-item { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); overflow: hidden; }
        .content { min-width: 0; padding: 0; background: transparent; }

        .tab-pane { display: none; }
        .tab-pane.active { display: block; }

        /* Section cards */
        .content .card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); box-shadow: none; margin-bottom: 16px; overflow: visible; }
        .content .card-header { background: #fff; border-bottom: 1px solid #eef1f5; padding: 13px 18px; font-weight: 650; font-size: .98rem; color: var(--rm-ink); display: flex; align-items: center; gap: 10px; border-radius: var(--rm-radius) var(--rm-radius) 0 0; }
        .content .card.editing { border-color: #b9cdf6; box-shadow: 0 0 0 3px rgba(53, 103, 214, .08); }
        .content .card.editing .card-header { background: #f7f9ff; }
        .content .card-body { padding: 6px 18px 10px; }
        .hr-acts { margin-left: auto; display: flex; gap: 6px; align-items: center; }
        .hr-hist { margin-left: auto; font-size: .8rem; font-weight: 600; color: var(--rm-sub); text-decoration: none; }
        .hr-hist:hover { color: var(--rm-brand); }
        .hr-hist + .hr-acts { margin-left: 8px; }
        .edit-icon, .save-icon, .hr-cancel { cursor: pointer; font-size: .82rem; font-weight: 600; border-radius: 8px; padding: 4px 12px; line-height: 1.5; user-select: none; }
        .edit-icon { color: #475569; border: 1px solid var(--rm-line); background: #fff; }
        .edit-icon:hover { color: var(--rm-brand); border-color: #cfdcf8; background: var(--rm-brand-soft); }
        .save-icon { color: #fff; background: var(--rm-brand); border: 1px solid var(--rm-brand); }
        .save-icon:hover { background: var(--rm-brand-hover); }
        .hr-cancel { display: none; border: 1px solid transparent; background: none; color: var(--rm-sub); }
        .hr-cancel:hover { color: var(--rm-ink); background: var(--rm-soft); }
        .card.editing .hr-cancel { display: inline-block; }

        /* Label / value rows */
        .content .table { margin: 0; }
        .content .table > tbody > tr > td { padding: 10px 0; border-bottom: 1px solid #f1f4f8; vertical-align: top; background: transparent; }
        .content .table > tbody > tr:last-child > td { border-bottom: 0; }
        .content .table > tbody > tr > td:first-child { width: 34%; padding-right: 16px; }
        .content .table > tbody > tr > td:first-child label { color: var(--rm-sub); font-size: .84rem; font-weight: 500; margin: 0; }
        .content .table > tbody > tr > td:last-child { color: var(--rm-ink); font-size: .92rem; word-break: break-word; }
        .content .table td.d-flex { display: table-cell !important; }
        .content .table .form-control, .content .table .form-select { max-width: 520px; }
        .content .table .badge.bg-warning { background: var(--rm-warn-soft) !important; color: var(--rm-warn) !important; font-weight: 600; border-radius: 99px; }
        @media (max-width: 575px) {
            .content .table > tbody > tr > td { display: block; width: 100% !important; padding: 2px 0; border: 0; }
            .content .table > tbody > tr > td:first-child { padding-top: 10px; }
            .content .table > tbody > tr { border-bottom: 1px solid #f1f4f8; display: block; padding-bottom: 8px; }
        }
        .content .table td > span[id]:empty::after { content: '—'; color: #c3cbd6; }
        /* History pop-up filters */
        #employmentHistoryModal [data-filter] { border-radius: 99px; border: 1px solid var(--rm-line); background: #fff; color: #475569; font-weight: 600; padding: 4px 12px; }
        #employmentHistoryModal [data-filter]:hover { background: var(--rm-soft); color: var(--rm-ink); }
        #employmentHistoryModal [data-filter].active { background: var(--rm-brand-soft); border-color: #cfdcf8; color: var(--rm-brand); }
        #photo_card #photoPreviewWrapper { border-color: #cbd5e1 !important; }
    </style>
    <style>
        /* Button initially hidden but layout reserved */
        #generateButton { visibility: hidden; }
        #generateButton.visible { visibility: visible; }
    </style>
    <!-- Select2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <style>
        .select2-container .select2-selection--single { height: 34px; border: 1px solid #dee2e6; border-radius: 9px; padding: 2px 8px; }
        .select2-container--default .select2-selection--single .select2-selection__arrow { height: 32px; }
        .select2-container--default .select2-selection--single .select2-selection__rendered { line-height: 28px; padding-left: 0; }
    </style>
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <!-- Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script>
        $(document).ready(function() {
            // Initialize Select2
            $('#associatenumber').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return {
                            q: params.term // Search term
                        };
                    },
                    processResults: function(data) {
                        return {
                            results: data.results
                        };
                    },
                    cache: true
                },
                minimumInputLength: 2, // Require at least 1 character to start searching
                placeholder: "Enter Associate Number", // Placeholder text
                allowClear: true // Allow clearing the selection
            });

            // Make Select2 look like an input field
            $('#associatenumber').on('select2:open', function() {
                document.querySelector('.select2-search__field').focus();
            });
        });
    </script>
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
            <?php require_once __DIR__ . '/hrms_profile_rules.php'; ?>
            <?php if ($role === 'Admin'): ?>
                <form method="GET" action="" class="hr-look">
                    <label for="associatenumber" class="fw-semibold mb-0"><i class="bi bi-search"></i> Associate</label>
                    <select class="form-control select2" id="associatenumber" name="associatenumber" required>
                        <option value="">Search by name or number</option>
                        <?php if ($search_id): ?><option value="<?= hrms_e($search_id) ?>" selected><?= hrms_e($search_id) ?></option><?php endif; ?>
                    </select>
                    <button class="btn btn-primary btn-sm" type="submit">Open profile</button>
                    <?php if ($search_id && !$resultArr): ?><span class="text-danger small">No associate found with number <?= hrms_e($search_id) ?>.</span><?php endif; ?>
                </form>
                <?php if (!$search_id): ?>
                    <div class="rm-stat rm-empty"><i class="bi bi-person-vcard"></i>Search for an associate above to open their profile.</div>
                <?php endif; ?>
            <?php endif; ?>

            <?php foreach (($resultArr ?: []) as $array) {
                $initials = strtoupper(mb_substr((string)$array['fullname'], 0, 1) . mb_substr((string)strrchr((string)$array['fullname'], ' '), 1, 1));
                $isActive = ($array['filterstatus'] ?? '') === 'Active';
                $supervisorLabel = !empty($array['supervisor']) ? (!empty($supervisorFullName) ? $supervisorFullName . ' (' . $array['supervisor'] . ')' : $array['supervisor']) : '';
            ?>
                <!-- Profile header -->
                <div class="hr-hero header_two">
                    <div class="profile-img">
                        <?php if (!empty($array['photo'])): ?>
                            <img src="<?= hrms_url($array['photo']) ?>" alt="Profile photo" class="profile-img-img" onerror="this.outerHTML='<span class=&quot;initials&quot;><?= hrms_e($initials) ?></span>'">
                        <?php else: ?>
                            <span class="initials"><?= hrms_e($initials) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="primary-details">
                        <h2 class="hr-name">
                            <?= hrms_e($array['fullname']) ?>
                            <span class="rm-pill <?= $isActive ? 'ok' : 'muted' ?>"><?= hrms_e($array['filterstatus'] ?: '—') ?></span>
                            <?php if (($array['absconding'] ?? '') === 'Yes'): ?><span class="rm-pill bad">Absconding</span><?php endif; ?>
                        </h2>
                        <div class="hr-sub"><?= hrms_e($array['associatenumber']) ?> · <?= hrms_e($array['position'] ?: 'No designation') ?><?= $array['engagement'] ? ' · ' . hrms_e($array['engagement']) : '' ?></div>
                        <div class="hr-facts">
                            <div><span>Joined</span><?= !empty($array['doj']) ? hrms_e(date('d M Y', strtotime($array['doj']))) : '—' ?></div>
                            <div><span>Base branch</span><?= hrms_e(locationName($locationMap, $array['basebranch']) ?: '—') ?></div>
                            <div><span>Supervisor</span><?= hrms_e($supervisorLabel ?: '—') ?></div>
                            <div><span>Grade</span><?= hrms_e($array['grade'] ?: '—') ?></div>
                            <?php if (!empty($array['effectivedate'])): ?><div><span>Last working day</span><?= hrms_e(date('d M Y', strtotime($array['effectivedate']))) ?></div><?php endif; ?>
                        </div>
                        <div class="hr-links dropdowns-container">
                            <div class="dropdown-container" id="viewHierarchyContainer">
                                <span id="viewHierarchyBtn" data-associate="<?= hrms_e($array['associatenumber']) ?>" style="cursor: pointer;" role="button" tabindex="0">
                                    Hierarchy
                                    <span class="down-arrow"><i class="bi bi-chevron-down"></i></span>
                                </span>
                                <div id="hierarchyDropdown" class="floating-dropdown" style="display: none;"></div>
                            </div>
                            <div class="dropdown-container" id="viewReporteesContainer">
                                <span id="viewReporteesBtn" data-associate="<?= hrms_e($array['associatenumber']) ?>" style="cursor: pointer;" role="button" tabindex="0">
                                    Reportees
                                    <span class="down-arrow"><i class="bi bi-chevron-down"></i></span>
                                </span>
                                <div id="reporteesDropdown" class="floating-dropdown" style="display: none;"></div>
                            </div>
                        </div>
                    </div>

                    <div class="contact-info hr-contact">
                        <div><i class="bi bi-telephone"></i><?= hrms_e($array['phone'] ?: '—') ?></div>
                        <div><i class="bi bi-envelope"></i><?= hrms_e($array['email'] ?: '—') ?></div>
                        <div><i class="bi bi-geo-alt"></i><?= hrms_e(locationName($locationMap, $array['depb']) ?: locationName($locationMap, $array['basebranch']) ?: '—') ?></div>
                    </div>
                </div>

                <?php if ($pendingFields): ?>
                    <div class="hr-pending"><i class="bi bi-hourglass-split mt-1"></i>
                        <div><b>Waiting for approval:</b> <?= hrms_e(implode(', ', array_map(fn($f) => hrms_label($f['fieldname']), $pendingFields))) ?>.
                            <?= $search_id === $associatenumber ? 'These will change on your profile once an Admin approves them.' : '' ?></div>
                    </div>
                <?php endif; ?>

                <!-- Menu for phones -->
                <div class="d-md-none accordion" id="mobileAccordion">
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="headingMenu">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#menuCollapse" aria-expanded="false" aria-controls="menuCollapse">Menu</button>
                        </h2>
                        <div id="menuCollapse" class="accordion-collapse collapse" aria-labelledby="headingMenu" data-bs-parent="#mobileAccordion">
                            <div class="accordion-body p-2">
                                <ul id="mobile-menu-items" class="nav flex-column"></ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Menu items (written once, copied into the side menu and the phone menu) -->
                <ul id="menu-items" class="d-none">
                    <li class="nav-item"><a class="nav-link active" href="#employee-details" data-bs-toggle="tab"><i class="bi bi-person me-2"></i>Employee Details</a></li>
                    <li class="nav-item"><a class="nav-link" href="#work-details" data-bs-toggle="tab"><i class="bi bi-briefcase me-2"></i>Work Details</a></li>
                    <li class="nav-item"><a class="nav-link" href="#qualifications_experience" data-bs-toggle="tab"><i class="bi bi-mortarboard me-2"></i>Qualifications and Experience</a></li>
                    <li class="nav-item"><a class="nav-link" href="#status_compensation" data-bs-toggle="tab"><i class="bi bi-wallet2 me-2"></i>Status & Compensation</a></li>
                    <li class="nav-item"><a class="nav-link" href="#social" data-bs-toggle="tab"><i class="bi bi-linkedin me-2"></i>Social</a></li>
                    <?php if ($role === 'Admin'): ?>
                        <li class="nav-item"><a class="nav-link" href="#admin_console" data-bs-toggle="tab"><i class="bi bi-shield-lock me-2"></i>Admin console</a></li>
                    <?php endif; ?>
                </ul>

                <div class="hr-layout">
                    <div class="sidebar_two d-none d-md-block" id="sidebar_two">
                        <ul class="nav flex-column" id="sidebar-menu"></ul>
                    </div>

                    <div class="content tab-content">
                                            <form name="signup" id="signup" action="#" method="post" enctype="multipart/form-data">
                                                <fieldset>
                                                    <!-- Employee Details Tab -->
                                                    <div id="employee-details" class="tab-pane active" role="tabpanel">

                                                        <!-- Profile Photo Card (User-editable) -->
                                                        <?php if ($search_id === $associatenumber): ?>
                                                            <div class="card" id="photo_card">
                                                                <div class="card-header">
                                                                    Profile Photo
                                                                    <span class="text-muted small ms-auto">JPG, PNG · Max 2 MB</span>
                                                                </div>
                                                                <div class="card-body">
                                                                    <div class="d-flex align-items-center gap-4 flex-wrap">
                                                                        <!-- Preview circle: HIDDEN by default. Only appears when a file is picked -->
                                                                        <div id="photoPreviewWrapper"
                                                                            style="width:120px;height:120px;border-radius:50%;overflow:hidden;background:#e9ecef;display:none;align-items:center;justify-content:center;border:3px dashed #ced4da;">
                                                                            <img id="photoPreview" src="" alt="Preview"
                                                                                style="width:100%;height:100%;object-fit:cover;">
                                                                        </div>

                                                                        <!-- Upload controls -->
                                                                        <div class="flex-grow-1">
                                                                            <input type="file"
                                                                                id="photoFileInput"
                                                                                class="form-control"
                                                                                accept="image/jpeg,image/jpg,image/png"
                                                                                onchange="previewPhotoFile(this)">

                                                                            <div class="d-flex gap-2 mt-2 flex-wrap">
                                                                                <button type="button"
                                                                                    class="btn btn-primary btn-sm"
                                                                                    id="uploadPhotoBtn"
                                                                                    onclick="uploadProfilePhoto()"
                                                                                    disabled>
                                                                                    <i class="bi bi-cloud-upload"></i> Upload Photo
                                                                                </button>
                                                                                <button type="button"
                                                                                    class="btn btn-outline-secondary btn-sm"
                                                                                    id="clearPhotoBtn"
                                                                                    onclick="resetPhotoInput()"
                                                                                    style="display:none;">
                                                                                    <i class="bi bi-x-circle"></i> Clear
                                                                                </button>
                                                                                <button type="button"
                                                                                    class="btn btn-outline-danger btn-sm"
                                                                                    id="withdrawPhotoBtn"
                                                                                    onclick="withdrawPhotoRequest()"
                                                                                    style="display:none;">
                                                                                    <i class="bi bi-arrow-counterclockwise"></i> Withdraw request
                                                                                </button>
                                                                            </div>

                                                                            <div id="photoUploadStatus" class="small mt-2"></div>
                                                                            <div class="small text-muted mt-2">
                                                                                Select a JPG or PNG (max 2 MB), check the preview, then click Upload Photo. You will be asked to confirm before it is sent. An Admin reviews it before it appears on your profile.
                                                                            </div>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        <?php endif; ?>

                                                        <div class="card" id="address_details">
                                                            <div class="card-header">
                                                                Communication Details
                                                                <?php if (in_array('address_details', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('address_details')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('address_details')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="phone">Telephone Number:</label></td>
                                                                                <td>
                                                                                    <span id="phoneText"><?php echo hrms_e($array['phone']); ?></span>
                                                                                    <input class="form-control" type="text" name="phone" id="phone"
                                                                                        value="<?php echo hrms_e($array['phone']); ?>" disabled style="display:none;"
                                                                                        maxlength="10" pattern="[6-9][0-9]{9}" inputmode="numeric" required title="Enter a valid 10-digit mobile number starting with 6, 7, 8 or 9"
                                                                                        oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="alt_phone">Telephone Number (Alt):</label></td>
                                                                                <td>
                                                                                    <span id="alt_phoneText"><?php echo hrms_e($array['alt_phone']); ?></span>
                                                                                    <input class="form-control" type="text" name="alt_phone" id="alt_phone"
                                                                                        value="<?php echo hrms_e($array['alt_phone']); ?>" disabled style="display:none;"
                                                                                        maxlength="10" pattern="[6-9][0-9]{9}" inputmode="numeric" title="Enter a valid 10-digit mobile number starting with 6, 7, 8 or 9 (different from your main number)"
                                                                                        oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="email">Email Address:</label></td>
                                                                                <td>
                                                                                    <span id="emailText"><?php echo hrms_e($array['email']); ?></span>
                                                                                    <input class="form-control" type="email" maxlength="100" required name="email" id="email" value="<?php echo hrms_e($array['email']); ?>" disabled style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="alt_email">Email Address (Alt):</label></td>
                                                                                <td>
                                                                                    <span id="alt_emailText"><?php echo hrms_e($array['alt_email']); ?></span>
                                                                                    <input class="form-control" type="email" maxlength="100" name="alt_email" id="alt_email" value="<?php echo hrms_e($array['alt_email']); ?>" disabled style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="currentaddress">Current Address:</label></td>
                                                                                <td>
                                                                                    <span id="currentAddressText"><?php echo hrms_e($array['currentaddress']); ?></span>
                                                                                    <textarea name="currentaddress" id="currentaddress" class="form-control" rows="3" minlength="10" maxlength="500" disabled style="display: none;"><?php echo hrms_e($array['currentaddress']); ?></textarea>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="permanentaddress">Permanent Address:</label></td>
                                                                                <td>
                                                                                    <span id="permanentAddressText"><?php echo hrms_e($array['permanentaddress']); ?></span>
                                                                                    <textarea name="permanentaddress" id="permanentaddress" class="form-control" rows="3" minlength="10" maxlength="500" disabled style="display: none;"><?php echo hrms_e($array['permanentaddress']); ?></textarea>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="card" id="national_identifier">
                                                            <div class="card-header">
                                                                Personal Details
                                                                <?php if (in_array('national_identifier', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('national_identifier')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('national_identifier')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="dateofbirth">Date of Birth:</label></td>
                                                                                <td>
                                                                                    <?php echo !empty($array["dateofbirth"]) ? (new DateTime($array["dateofbirth"]))->format("d/m/Y") : ''; ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="nationalidentifier">National Identifier Number:</label></td>
                                                                                <td>
                                                                                    <?php echo hrms_e($array['nationalidentifier']); ?><br>
                                                                                    <?php echo hrms_e($array['identifier']); ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- PAN Number -->
                                                                            <tr>
                                                                                <td><label for="panno">PAN Number:</label></td>
                                                                                <td>
                                                                                    <span id="pannoText"><?php echo hrms_e($array['panno']); ?></span>
                                                                                    <input type="text" name="panno" id="panno" placeholder="e.g. ABCDE1234F" maxlength="10" pattern="[A-Za-z]{5}[0-9]{4}[A-Za-z]" title="PAN must look like ABCDE1234F" oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '')" value="<?php echo hrms_e($array['panno']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Father's Name -->
                                                                            <tr>
                                                                                <td><label for="father_name">Father's Name:</label></td>
                                                                                <td>
                                                                                    <span id="fatherNameText"><?php echo hrms_e($array['father_name']); ?></span>
                                                                                    <input type="text" maxlength="80" pattern="[\p{L}][\p{L} .'\-]{1,79}" title="Letters, spaces, dots, apostrophes or hyphens only" name="father_name" id="father_name" placeholder="Enter your Father's Name" value="<?php echo hrms_e($array['father_name']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Mother's Name -->
                                                                            <tr>
                                                                                <td><label for="mother_name">Mother's Name:</label></td>
                                                                                <td>
                                                                                    <span id="motherNameText"><?php echo hrms_e($array['mother_name']); ?></span>
                                                                                    <input type="text" maxlength="80" pattern="[\p{L}][\p{L} .'\-]{1,79}" title="Letters, spaces, dots, apostrophes or hyphens only" name="mother_name" id="mother_name" placeholder="Enter your Mother's Name" value="<?php echo hrms_e($array['mother_name']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Blood Group -->
                                                                            <tr>
                                                                                <td><label for="blood_group">Blood Group:</label></td>
                                                                                <td>
                                                                                    <span id="bloodGroupText"><?php echo hrms_e($array['blood_group']); ?></span>
                                                                                    <select name="blood_group" id="blood_group" class="form-select" style="display:none;" disabled>
                                                                                        <option value="">Select Blood Group</option>
                                                                                        <?php
                                                                                        $bloodGroups = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
                                                                                        foreach ($bloodGroups as $group) {
                                                                                            $selected = ($array['blood_group'] == $group) ? 'selected' : '';
                                                                                            echo "<option value=\"$group\" $selected>$group</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>

                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>


                                                        <div class="card" id="emergency_contacts">
                                                            <div class="card-header">
                                                                Emergency Contact Details
                                                                <?php if (in_array('emergency_contacts', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('emergency_contacts')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('emergency_contacts')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <!-- Emergency Contact Set 1 -->
                                                                            <tr>
                                                                                <td><label for="contact_person1">Emergency Contact Person 1:</label></td>
                                                                                <td>
                                                                                    <span id="contactPerson1Text"><?php echo hrms_e($array['contact_person1']); ?></span>
                                                                                    <input type="text" maxlength="80" pattern="[\p{L}][\p{L} .'\-]{1,79}" title="Letters, spaces, dots, apostrophes or hyphens only" name="contact_person1" id="contact_person1"
                                                                                        placeholder="Name of Contact Person 1"
                                                                                        value="<?php echo hrms_e($array['contact_person1']); ?>"
                                                                                        disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="emergency_contact1">Emergency Contact Number 1:</label></td>
                                                                                <td>
                                                                                    <span id="emergencyContact1Text"><?php echo hrms_e($array['emergency_contact1']); ?></span>
                                                                                    <input type="text" name="emergency_contact1" id="emergency_contact1"
                                                                                        placeholder="Contact Number 1"
                                                                                        value="<?php echo hrms_e($array['emergency_contact1']); ?>"
                                                                                        disabled class="form-control" style="display:none;"
                                                                                        maxlength="10" pattern="[6-9][0-9]{9}" inputmode="numeric" title="Enter a valid 10-digit mobile number starting with 6, 7, 8 or 9"
                                                                                        oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);">
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Toggle Button to Show/Hide Second Emergency Contact (only shown when contact2 is empty in view mode) -->
                                                                            <tr id="toggleSecondContactRow" <?php echo (!empty($array['contact_person2'])) ? 'style="display:none;"' : ''; ?>>
                                                                                <td colspan="2">
                                                                                    <button type="button" class="btn btn-link" id="addSecondContact" onclick="showSecondEmergencyContact()">
                                                                                        <i class="bi bi-plus-circle"></i> Show Second Emergency Contact
                                                                                    </button>
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Emergency Contact Set 2 (shown if data exists or in edit mode) -->
                                                                            <tr id="secondContactRow1"
                                                                                <?php echo (empty($array['contact_person2'])) ? 'style="display:none;"' : '' ?>>
                                                                                <td><label for="contact_person2">Emergency Contact Person 2:</label></td>
                                                                                <td>
                                                                                    <span id="contactPerson2Text"><?php echo hrms_e($array['contact_person2']); ?></span>
                                                                                    <input type="text" maxlength="80" pattern="[\p{L}][\p{L} .'\-]{1,79}" title="Letters, spaces, dots, apostrophes or hyphens only" name="contact_person2" id="contact_person2"
                                                                                        placeholder="Name of Contact Person 2"
                                                                                        value="<?php echo hrms_e($array['contact_person2']); ?>"
                                                                                        disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr id="secondContactRow2"
                                                                                <?php echo (empty($array['contact_person2'])) ? 'style="display:none;"' : '' ?>>
                                                                                <td><label for="emergency_contact2">Emergency Contact Number 2:</label></td>
                                                                                <td>
                                                                                    <span id="emergencyContact2Text"><?php echo hrms_e($array['emergency_contact2']); ?></span>
                                                                                    <input type="text" name="emergency_contact2" id="emergency_contact2"
                                                                                        placeholder="Contact Number 2"
                                                                                        value="<?php echo hrms_e($array['emergency_contact2']); ?>"
                                                                                        disabled class="form-control" style="display:none;"
                                                                                        maxlength="10" pattern="[6-9][0-9]{9}" inputmode="numeric" title="Enter a valid 10-digit mobile number starting with 6, 7, 8 or 9"
                                                                                        oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0, 10);">
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>

                                                        <div class="card" id="religion-caste">
                                                            <div class="card-header">
                                                                Religion and Caste Details
                                                                <?php if (in_array('religion-caste', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('religion-caste')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('religion-caste')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="religion">Religion:</label></td>
                                                                                <td>
                                                                                    <span id="religionText"><?php echo hrms_e($array['religion']); ?></span>
                                                                                    <select name="religion" id="religion" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Religion</option>
                                                                                        <?php
                                                                                        // List of Religions
                                                                                        $religion_select = [
                                                                                            "Hinduism",
                                                                                            "Islam",
                                                                                            "Christianity",
                                                                                            "Sikhism",
                                                                                            "Buddhism",
                                                                                            "Jainism",
                                                                                            "Zoroastrianism",
                                                                                            "Judaism",
                                                                                            "Bahá'í Faith",
                                                                                            "Others"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically for Religion
                                                                                        foreach ($religion_select as $religion) {
                                                                                            // Compare $array["religion"] with $religion (not $branch)
                                                                                            $selected = ($array["religion"] == $religion) ? "selected" : "";
                                                                                            echo "<option value=\"$religion\" $selected>$religion</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>

                                                                            <tr>
                                                                                <td><label for="caste">Caste:</label></td>
                                                                                <td>
                                                                                    <span id="casteText"><?php echo hrms_e($array['caste']); ?></span>
                                                                                    <select name="caste" id="caste" disabled class="form-select" style="display:none;">
                                                                                        <option value="" disabled selected>Select Caste</option>
                                                                                        <?php
                                                                                        // List of castes with value as key and display name as value
                                                                                        $caste_select = [
                                                                                            "General" => "General",
                                                                                            "SC" => "Scheduled Caste (SC)",
                                                                                            "ST" => "Scheduled Tribe (ST)",
                                                                                            "OBC" => "Other Backward Class (OBC)",
                                                                                            "EWS" => "Economically Weaker Section (EWS)",
                                                                                            "Prefer not to disclose" => "Prefer not to disclose"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($caste_select as $value => $display) {
                                                                                            $selected = (isset($array["caste"]) && $array["caste"] == $value) ? "selected" : "";
                                                                                            echo "<option value=\"$value\" $selected>$display</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Checkbox for Caste Certificate -->
                                                                            <tr id="casteCertificateRow" style="display: none;">
                                                                                <td></td>
                                                                                <td>
                                                                                    <div id="casteCertificateSection" style="display: none;">
                                                                                        <div class="form-check" style="display: none;">
                                                                                            <input class="form-check-input doc-confirm" type="checkbox" value="1" id="casteCertificateCheckbox" name="casteCertificateCheckbox" disabled>
                                                                                            <label class="form-check-label" for="casteCertificateCheckbox">
                                                                                                I have uploaded a valid caste certificate.
                                                                                            </label>
                                                                                        </div>
                                                                                        <!-- Help text with link -->
                                                                                        <div class="form-text mt-2">
                                                                                            If you have not uploaded the caste certificate yet, <a href="digital_archive.php" target="_blank">click here to upload</a>.
                                                                                        </div>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <!-- Work Details Tab -->
                                                    <div id="work-details" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="current-location">
                                                            <div class="card-header">
                                                                Current Location
                                                                <?php if (in_array('current-location', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('current-location')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('current-location')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="basebranch">Base Branch:</label></td>
                                                                                <td>
                                                                                    <span id="baseBranchText"><?php echo htmlspecialchars(locationName($locationMap, $array['basebranch'])); ?></span>
                                                                                    <select name="basebranch" id="basebranch" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Base Branch</option>
                                                                                        <?php
                                                                                        foreach ($locationMap as $locId => $locName) {
                                                                                            $selected = ((string)$array['basebranch'] === (string)$locId) ? "selected" : "";
                                                                                            echo '<option value="' . htmlspecialchars($locId) . '" ' . $selected . '>'
                                                                                                . htmlspecialchars($locName) . '</option>';
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>

                                                                            <tr>
                                                                                <td><label for="depb">Deputed Branch:</label></td>
                                                                                <td>
                                                                                    <span id="deputedBranchText"><?php echo htmlspecialchars(locationName($locationMap, $array['depb'])); ?></span>
                                                                                    <select name="depb" id="depb" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Deputed Branch</option>
                                                                                        <?php
                                                                                        foreach ($locationMap as $locId => $locName) {
                                                                                            $selected = ((string)$array['depb'] === (string)$locId) ? "selected" : "";
                                                                                            echo '<option value="' . htmlspecialchars($locId) . '" ' . $selected . '>'
                                                                                                . htmlspecialchars($locName) . '</option>';
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="card" id="current_project">
                                                            <div class="card-header">
                                                                Current Project
                                                                <?php if (in_array('current_project', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('current_project')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('current_project')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <!-- Date of Join -->
                                                                            <tr>
                                                                                <td><label for="doj">Date of Join:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="doj"><?php echo !empty($array["doj"]) ? (new DateTime($array["doj"]))->format("d/m/Y") : ''; ?></span>
                                                                                    <input type="date" name="doj" id="doj" value="<?php echo hrms_e($array['doj']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Work Mode -->
                                                                            <tr>
                                                                                <td><label for="class">Work Mode:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="class"><?php echo hrms_e($array['class']); ?></span>
                                                                                    <!-- Work Mode Dropdown -->
                                                                                    <select name="class" id="class" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Work Mode</option>
                                                                                        <?php
                                                                                        // List of Work Mode Options
                                                                                        $work_modes = [
                                                                                            "Online",
                                                                                            "Offline",
                                                                                            "Hybrid"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($work_modes as $mode) {
                                                                                            $selected = ($array["class"] == $mode) ? "selected" : "";
                                                                                            echo "<option value=\"$mode\" $selected>$mode</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Shift -->
                                                                            <tr>
                                                                                <td><label for="shift">Shift:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="shift"><?php echo hrms_e($array['shift']); ?></span>
                                                                                    <!-- Shift Dropdown -->
                                                                                    <select name="shift" id="shift" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Shift</option>
                                                                                        <?php
                                                                                        // List of Shift
                                                                                        $shift = [
                                                                                            "Morning",
                                                                                            "Afternoon",
                                                                                        ];
                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($shift as $type) {
                                                                                            $selected = ($array["shift"] == $type) ? "selected" : "";
                                                                                            echo "<option value=\"$type\" $selected>$type</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- HTML for Supervisor -->
                                                                            <tr>
                                                                                <td><label for="immediate_manager">Supervisor:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="supervisorText"><?php echo !empty($array['supervisor']) ? hrms_e(!empty($supervisorFullName) ? "$supervisorFullName ({$array['supervisor']})" : $array['supervisor']) : "Supervisor not assigned"; ?></span>
                                                                                    <select name="supervisor" id="supervisor" class="form-select" disabled style="display:none;">
                                                                                        <option disabled selected>Select Supervisor</option>
                                                                                        <?php
                                                                                        // Populate dropdown with active managers
                                                                                        foreach ($managersArr as $manager) {
                                                                                            $selected = ($manager['associatenumber'] == @$array['supervisor']) ? "selected" : "";
                                                                                            echo "<option value=\"{$manager['associatenumber']}\" $selected>{$manager['fullname']} - {$manager['associatenumber']}</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Work Experience -->
                                                                            <tr>
                                                                                <td><label for="duration_of_service">Duration of Service:</label></td>
                                                                                <td>
                                                                                    <?php
                                                                                    // Example input dates
                                                                                    $doj = $array["doj"]; // Date of Joining
                                                                                    $effectiveFrom = $array["effectivedate"]; // Effective End Date, could be null
                                                                                    // Check if DOJ is available and valid
                                                                                    if (empty($doj) || !strtotime($doj)) {
                                                                                        echo "DOJ not available or invalid";
                                                                                    } else {
                                                                                        // Parse dates
                                                                                        $dojDate = new DateTime($doj);
                                                                                        $currentDate = new DateTime(); // Current date
                                                                                        $endDate = $effectiveFrom ? new DateTime($effectiveFrom) : $currentDate; // Use effective date if set, otherwise use today

                                                                                        // Check if DOJ is in the future
                                                                                        if ($dojDate > $currentDate) {
                                                                                            // If the DOJ is in the future, display a message
                                                                                            echo "Not yet commenced";
                                                                                        } else {
                                                                                            // Calculate the difference
                                                                                            $interval = $dojDate->diff($endDate);

                                                                                            // Extract years, months, and days
                                                                                            $years = $interval->y;
                                                                                            $months = $interval->m;
                                                                                            $days = $interval->d;

                                                                                            // Determine the format to display
                                                                                            if ($years > 0) {
                                                                                                $experience = number_format($years + ($months / 12), 2) . " year(s)";
                                                                                            } elseif ($months > 0) {
                                                                                                $experience = number_format($months + ($days / 30), 2) . " month(s)";
                                                                                            } else {
                                                                                                $experience = number_format($days, 2) . " day(s)";
                                                                                            }

                                                                                            // Output the result
                                                                                            echo (new DateTime($doj))->format("d M, Y") . " to " . ($effectiveFrom ? (new DateTime($effectiveFrom))->format("d M, Y") : "Today") . ": " . $experience;
                                                                                        }
                                                                                    }
                                                                                    ?>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="card" id="roles">
                                                            <div class="card-header">
                                                                Roles
                                                                <a href="#" class="hr-hist" onclick="showEmploymentHistory('<?php echo hrms_e($search_id); ?>'); return false;"
                                                                    title="Change history of Type of Association, Job Type, Designation and Grade"><i class="bi bi-clock-history"></i> History</a>
                                                                <?php if (in_array('current_project', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('roles')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('roles')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <!-- Type of Association -->
                                                                            <tr>
                                                                                <td><label for="engagement">Type of Association:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="engagement"><?php echo hrms_e($array['engagement']); ?></span>
                                                                                    <!-- Type of Association Dropdown -->
                                                                                    <select name="engagement" id="engagement" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Type of Association</option>
                                                                                        <?php
                                                                                        // List of Engagement Types
                                                                                        $engagement_types = [
                                                                                            "Employee",
                                                                                            "Volunteer",
                                                                                            "Intern",
                                                                                            "Member"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($engagement_types as $type) {
                                                                                            $selected = ($array["engagement"] == $type) ? "selected" : "";
                                                                                            echo "<option value=\"$type\" $selected>$type</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Job Type -->
                                                                            <tr>
                                                                                <td><label for="job_type">Job Type:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="job_type"><?php echo hrms_e($array['job_type']); ?></span>
                                                                                    <!-- Job Type Dropdown -->
                                                                                    <select name="job_type" id="job_type" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Job Type</option>
                                                                                        <?php
                                                                                        // List of Job Types
                                                                                        $job_types = [
                                                                                            "Full-time",
                                                                                            "Part-time",
                                                                                            "Contractual",
                                                                                            "Voluntary",
                                                                                            "External Associate"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($job_types as $type) {
                                                                                            $selected = ($array["job_type"] == $type) ? "selected" : "";
                                                                                            echo "<option value=\"$type\" $selected>$type</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- External Organisation Name -->
                                                                            <tr id="externalOrganisationRow"
                                                                                style="<?php echo (($array['job_type'] ?? '') === 'External Associate') ? '' : 'display:none;'; ?>">
                                                                                <td>
                                                                                    <label for="external_organisation">External Organisation Name:</label>
                                                                                </td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="external_organisation_display"><?php echo hrms_e($array['external_organisation'] ?? ''); ?></span>

                                                                                    <input
                                                                                        type="text"
                                                                                        name="external_organisation"
                                                                                        id="external_organisation"
                                                                                        class="form-control"
                                                                                        minlength="2"
                                                                                        maxlength="200"
                                                                                        value="<?php echo hrms_e($array['external_organisation'] ?? ''); ?>"
                                                                                        disabled
                                                                                        style="display:none;"
                                                                                        placeholder="Enter organisation name">
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Designation and Grade -->
                                                                            <tr>
                                                                                <td><label for="position">Designation:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <!-- Position Dropdown -->
                                                                                    <span id="position"><?php echo hrms_e($array['position']); ?></span>
                                                                                    <select name="position" id="position" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Designation</option>
                                                                                        <?php
                                                                                        if ($roles) {
                                                                                            foreach ($roles as $position_list) {
                                                                                                $selected = ($array["position"] == $position_list['designation']) ? "selected" : "";
                                                                                                echo "<option value=\"{$position_list['designation']}\" $selected>{$position_list['designation']}</option>";
                                                                                            }
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Grade -->
                                                                            <tr>
                                                                                <td><label for="grade">Grade:</label></td>
                                                                                <td>
                                                                                    <?php echo hrms_e($array['grade']); ?>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Access Role -->
                                                                            <tr>
                                                                                <td><label for="role">Access Role:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <!-- Access Role Dropdown -->
                                                                                    <span id="role"><?php echo hrms_e($array['role']); ?></span>
                                                                                    <select name="role" id="role" disabled style="display:none;" class="form-select">
                                                                                        <option disabled selected>Select Access Role</option>
                                                                                        <?php
                                                                                        // Generate <option> elements dynamically from the roles fetched from the database
                                                                                        foreach ($role_options as $access_role) {
                                                                                            $selected = ($array["role"] == $access_role) ? "selected" : "";
                                                                                            echo "<option value=\"$access_role\" $selected>$access_role</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Reason for change (edit mode only) -->
                                                                            <tr id="change_reason_row" style="display:none;">
                                                                                <td><label for="change_reason">Reason for change:</label></td>
                                                                                <td>
                                                                                    <input type="text" name="change_reason" id="change_reason"
                                                                                        class="form-control"
                                                                                        placeholder="e.g., Promotion, Correction, Transfer"
                                                                                        maxlength="200">
                                                                                </td>
                                                                            </tr>

                                                                            <!-- Effective From (edit mode only) -->
                                                                            <tr id="effective_from_row" style="display:none;">
                                                                                <td><label for="effective_from">Effective From:</label></td>
                                                                                <td>
                                                                                    <input type="date" name="effective_from" id="effective_from"
                                                                                        class="form-control">
                                                                                    <div class="form-text">
                                                                                        The date from which this change takes effect. Leave blank to use today.
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <!-- Qualifications and Experience Tab -->
                                                    <div id="qualifications_experience" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="qualification">
                                                            <div class="card-header">
                                                                Qualification Details
                                                                <?php if (in_array('qualification', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('qualification')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('qualification')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>

                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="college_name">College name:</label></td>
                                                                                <td>
                                                                                    <span id="college_nameText"><?php echo is_null($array['college_name']) ? 'N/A' : hrms_e($array['college_name']); ?></span>
                                                                                    <input type="text" minlength="3" maxlength="150" name="college_name" id="college_name" value="<?php echo hrms_e($array['college_name']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="enrollment_number">Enrolment Number:</label></td>
                                                                                <td>
                                                                                    <span id="enrollment_numberText"><?php echo is_null($array['enrollment_number']) ? 'N/A' : hrms_e($array['enrollment_number']); ?></span>
                                                                                    <input type="text" maxlength="40" pattern="[A-Za-z0-9/.\- ]{1,40}" title="Letters, digits, / - . only" name="enrollment_number" id="enrollment_number" value="<?php echo hrms_e($array['enrollment_number']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="eduq">Educational Qualification:</label></td>
                                                                                <td>
                                                                                    <span id="eduqText"><?php echo hrms_e($array['eduq']); ?></span>
                                                                                    <select name="eduq" id="eduq" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Status</option>
                                                                                        <?php
                                                                                        // List of Status Options
                                                                                        $eduq_options = [
                                                                                            "Bachelor Degree Regular",
                                                                                            "Bachelor Degree Correspondence",
                                                                                            "Master Degree",
                                                                                            "PhD (Doctorate Degree)",
                                                                                            "Post Doctorate or 5 years experience",
                                                                                            "Culture, Art & Sports etc.",
                                                                                            "Class 12th Pass"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($eduq_options as $status) {
                                                                                            $selected = ($array["eduq"] == $status) ? "selected" : "";
                                                                                            echo "<option value=\"$status\" $selected>$status</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Area of Specialization -->
                                                                            <tr>
                                                                                <td><label for="mjorsub">Area of Specialization:</label></td>
                                                                                <td>
                                                                                    <span id="mjorsubText"><?php echo hrms_e($array['mjorsub']); ?></span>
                                                                                    <input type="text" minlength="2" maxlength="100" name="mjorsub" id="mjorsub" value="<?php echo hrms_e($array['mjorsub']); ?>" placeholder="e.g., Computer Science, Physics, Fine Arts" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td></td>
                                                                                <td>
                                                                                    <!-- Checkbox with required attribute -->
                                                                                    <div id="upload_marksheet" style="display: none;">
                                                                                        <div class="form-check" style="display:none;">
                                                                                            <input class="form-check-input doc-confirm" type="checkbox" value="1" id="markSheetCheckbox" name="markSheetCheckbox" disabled>
                                                                                            <label class="form-check-label" for="markSheetCheckbox">
                                                                                                I have uploaded the mark sheet as supporting documentation for the changes in qualification details.
                                                                                            </label>
                                                                                        </div>
                                                                                        <!-- Help text with link -->
                                                                                        <div class="form-text mt-2">
                                                                                            If you have not uploaded the document yet, <a href="digital_archive.php" target="_blank">click here to upload</a>.
                                                                                        </div>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="card" id="experience">
                                                            <div class="card-header">
                                                                Experience
                                                                <?php if (in_array('experience', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('experience')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('experience')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="workexperience">Relevant Previous Experience:</label></td>
                                                                                <td>
                                                                                    <span id="workexperienceText"><?php echo hrms_e($array['workexperience']); ?></span>
                                                                                    <textarea name="workexperience" id="workexperience" class="form-control" rows="3" maxlength="2000" disabled style="display: none;"><?php echo hrms_e($array['workexperience']); ?></textarea>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Checkbox for Relevant Previous Experience -->
                                                                            <tr>
                                                                                <td></td>
                                                                                <td>
                                                                                    <div id="workexperienceDocumentSection" style="display: none;">
                                                                                        <div class="form-check" style="display: none;">
                                                                                            <input class="form-check-input doc-confirm" type="checkbox" value="1" id="workexperienceDocumentCheckbox" name="workexperienceDocumentCheckbox" disabled>
                                                                                            <label class="form-check-label" for="workexperienceDocumentCheckbox">
                                                                                                I have uploaded the supporting document for Relevant Previous Experience.
                                                                                            </label>
                                                                                        </div>
                                                                                        <!-- Help text with link -->
                                                                                        <div class="form-text mt-2">
                                                                                            If you have not uploaded the document yet, <a href="digital_archive.php" target="_blank">click here to upload</a>.
                                                                                        </div>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <!-- Status & Compensation -->
                                                    <div id="status_compensation" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="compensation">
                                                            <div class="card-header">
                                                                Compensation
                                                                <?php if (in_array('compensation', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('compensation')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('compensation')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="salary">CTC per Annum:</label></td>
                                                                                <td>
                                                                                    <span id="salary"><?php echo hrms_e($array['salary']); ?></span>
                                                                                    <input type="number" min="0" max="100000000" step="any" name="salary" id="salary" value="<?php echo hrms_e($array['salary']); ?>" disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="card" id="employee_status">
                                                            <div class="card-header">
                                                                Employee Status
                                                                <?php if (in_array('employee_status', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('employee_status')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('employee_status')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="filterstatus">Status:</label></td>
                                                                                <td>
                                                                                    <span id="filterstatus"><?php echo hrms_e($array['filterstatus']); ?></span>
                                                                                    <select name="filterstatus" id="filterstatus" disabled class="form-select" style="display:none;">
                                                                                        <option disabled selected>Select Status</option>
                                                                                        <?php
                                                                                        // List of Status Options
                                                                                        $status_options = [
                                                                                            "Active",
                                                                                            "Inactive",
                                                                                            "In Progress"
                                                                                        ];

                                                                                        // Generate <option> elements dynamically
                                                                                        foreach ($status_options as $status) {
                                                                                            $selected = ($array["filterstatus"] == $status) ? "selected" : "";
                                                                                            echo "<option value=\"$status\" $selected>$status</option>";
                                                                                        }
                                                                                        ?>
                                                                                    </select>
                                                                                </td>
                                                                            </tr>
                                                                            <!-- Last Working Day -->
                                                                            <tr>
                                                                                <td><label for="effectivedate">Last Working Day:</label></td>
                                                                                <td class="d-flex align-items-center">
                                                                                    <span id="effectivedateText"><?php echo !empty($array["effectivedate"]) ? (new DateTime($array["effectivedate"]))->format("d/m/Y") : ''; ?></span>
                                                                                    <input type="date" name="effectivedate" id="effectivedate"
                                                                                        value="<?php echo hrms_e($array['effectivedate']); ?>"
                                                                                        disabled class="form-control" style="display:none;">
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="remarks">Remarks:</label></td>
                                                                                <td>
                                                                                    <span id="remarks"><?php echo hrms_e($array['remarks']); ?></span>
                                                                                    <textarea name="remarks" id="remarks" class="form-control" rows="3" maxlength="1000" disabled style="display: none;"><?php echo hrms_e($array['remarks']); ?></textarea>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="scode">Scode:</label></td>
                                                                                <td>
                                                                                    <span id="scodeText"><?php echo hrms_e($array['scode']); ?></span>
                                                                                    <div class="form-group">
                                                                                        <fieldset <?php echo !empty($array['scode']) ? 'disabled' : ''; ?>>
                                                                                            <div class="input-group">
                                                                                                <input type="text" pattern="[A-Za-z0-9]{6,50}" maxlength="50" name="scode" id="scode" value="<?php echo hrms_e($array['scode']); ?>" disabled class="form-control" style="display:none;">
                                                                                                <button type="button" id="generateButton" class="btn btn-primary">Generate Code</button>
                                                                                            </div>
                                                                                        </fieldset>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                            <tr>
                                                                                <td><label for="absconding">Abscond:</label></td>
                                                                                <td>
                                                                                    <span id="abscondingText"><?php echo htmlspecialchars($array['absconding'] ?? ''); ?></span>

                                                                                    <div id="absconding-container" style="display: none;">
                                                                                        <!-- Hidden field to send NULL if checkbox is unchecked -->
                                                                                        <input type="hidden" class="cb-fallback" name="absconding" value="" disabled>
                                                                                        <input class="form-check-input" type="checkbox" name="absconding" id="absconding" value="Yes"
                                                                                            <?php echo ($array["absconding"] == "Yes") ? "checked" : ""; ?>>
                                                                                        <label class="form-check-label ms-2" for="absconding">Yes</label>
                                                                                    </div>
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <!-- Social -->
                                                    <div id="social" class="tab-pane" role="tabpanel">
                                                        <div class="card" id="social">
                                                            <div class="card-header">
                                                                Social
                                                                <?php if (in_array('social', $accessible_cards)) : ?>
                                                                    <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('social')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('social')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="card-body">
                                                                <div class="table-responsive">
                                                                    <table class="table table-borderless">
                                                                        <tbody>
                                                                            <tr>
                                                                                <td><label for="linkedin">LinkedIn:</label></td>
                                                                                <td>
                                                                                    <span id="linkedinText"><a href="<?php echo hrms_url($array['linkedin']); ?>" id="linkedinText" target="_blank"><?php echo hrms_e($array['linkedin']); ?></a></span>
                                                                                    <input type="url" maxlength="200" pattern="https://([a-zA-Z]{2,3}\.)?linkedin\.com/.+" title="A linkedin.com profile link starting with https://" name="linkedin" id="linkedin" value="<?php echo hrms_e($array['linkedin']); ?>" disabled class="form-control" style="display:none;" placeholder="Enter LinkedIn profile URL">
                                                                                </td>
                                                                            </tr>
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <!-- Admin -->
                                                    <?php if ($role === 'Admin'): ?>
                                                        <div id="admin_console" class="tab-pane" role="tabpanel">
                                                            <div class="card" id="admin_console">
                                                                <div class="card-header">
                                                                    Photo Approval
                                                                    <?php if (in_array('admin_console', $accessible_cards)) : ?>
                                                                        <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('admin_console')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('admin_console')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                    <?php endif; ?>
                                                                </div>
                                                                <div class="card-body">
                                                                    <div class="table-responsive">
                                                                        <table class="table table-borderless">
                                                                            <tbody>
                                                                                <tr>
                                                                                    <td><label for="raw_photo">Uploaded photo:</label></td>
                                                                                    <td>
                                                                                        <?php echo !empty($array['raw_photo']) ? '<a href="' . htmlspecialchars($array['raw_photo'], ENT_QUOTES, 'UTF-8') . '" target="_blank">View</a>' : 'Photo not uploaded yet'; ?>
                                                                                    </td>
                                                                                </tr>
                                                                                <tr>
                                                                                    <td><label for="photo">Photo:</label></td>
                                                                                    <td>
                                                                                        <span id="photoText"><a href="<?php echo hrms_url($array['photo']); ?>" id="photoText" target="_blank"><?php echo hrms_e($array['photo']); ?></a></span>
                                                                                        <input type="url" maxlength="500" pattern="https://.+" title="An https:// link" name="photo" id="photo" value="<?php echo hrms_e($array['photo']); ?>" disabled class="form-control" style="display:none;" placeholder="Enter Photo URL">
                                                                                    </td>
                                                                                </tr>
                                                                            </tbody>
                                                                        </table>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="card" id="miscellaneous">
                                                                <div class="card-header">
                                                                    Miscellaneous
                                                                    <?php if (in_array('miscellaneous', $accessible_cards)) : ?>
                                                                        <div class="hr-acts">
                                                                    <button type="button" class="hr-cancel" onclick="hrmsCancelEdit('miscellaneous')">Cancel</button>
                                                                    <span class="edit-icon" role="button" tabindex="0" onclick="toggleEdit('miscellaneous')"><i class="bi bi-pencil"></i> Edit</span>
                                                                    <span class="save-icon" id="saveIcon" role="button" tabindex="0" style="display:none;" onclick="saveChanges()"><i class="bi bi-check2"></i> Save</span>
                                                                </div>
                                                                    <?php endif; ?>
                                                                </div>
                                                                <div class="card-body">
                                                                    <div class="table-responsive">
                                                                        <table class="table table-borderless">
                                                                            <tbody>
                                                                                <tr>
                                                                                    <td><label for="security_deposit">Security Deposit:</label></td>
                                                                                    <td>
                                                                                        <p id="security_depositText" class="mb-1">
                                                                                            <?php
                                                                                            echo is_null($array['security_deposit_amount']) ?
                                                                                                'No security deposit has been made.' : hrms_e($array['security_deposit_currency'] . ' ' . $array['security_deposit_amount']);
                                                                                            ?>
                                                                                        </p>
                                                                                        <p id="security_deposit_transaction_idText" class="mb-1">
                                                                                            Transaction ID:
                                                                                            <?php
                                                                                            echo is_null($array['security_deposit_transaction_id']) ?
                                                                                                'N/A' :
                                                                                                hrms_e($array['security_deposit_transaction_id']);
                                                                                            ?>
                                                                                        </p>
                                                                                        <p id="refund_statusText" class="mb-0">
                                                                                            Refund:
                                                                                            <?php
                                                                                            echo is_null($array['donate_security_deposit']) ?
                                                                                                'N/A' : ($array['donate_security_deposit'] == 'no' ? 'Yes' : 'No');
                                                                                            ?>
                                                                                        </p>
                                                                                    </td>
                                                                                </tr>
                                                                                <tr>
                                                                                    <td><label for="is_paid_membership">Paid Membership:</label></td>
                                                                                    <td>
                                                                                        <span id="is_paid_membershipText">
                                                                                            <?php echo (isset($array['is_paid_membership']) && $array['is_paid_membership'] === 't') ? 'Yes' : ''; ?>
                                                                                        </span>

                                                                                        <div id="is_paid_membership-container" style="display: none;">
                                                                                            <!-- Hidden field to send f if checkbox is unchecked -->
                                                                                            <input type="hidden" class="cb-fallback" name="is_paid_membership" value="f" disabled>
                                                                                            <input class="form-check-input" type="checkbox" name="is_paid_membership" id="is_paid_membership" value="t"
                                                                                                <?php echo ($array["is_paid_membership"] == 't') ? "checked" : ""; ?>>
                                                                                            <label class="form-check-label ms-2" for="is_paid_membership">Yes</label>
                                                                                        </div>
                                                                                    </td>
                                                                                </tr>
                                                                                <tr>
                                                                                    <td><label for="mandatory_training_pending">Mandatory Training Pending:</label></td>
                                                                                    <td>
                                                                                        <span id="mandatory_training_pendingText">
                                                                                            <?php echo (isset($array['mandatory_training_pending']) && $array['mandatory_training_pending'] === 't') ? 'Yes' : ''; ?>
                                                                                        </span>

                                                                                        <div id="mandatory_training_pending-container" style="display: none;">
                                                                                            <!-- Hidden field to send f if checkbox is unchecked -->
                                                                                            <input type="hidden" class="cb-fallback" name="mandatory_training_pending" value="f" disabled>
                                                                                            <input class="form-check-input" type="checkbox" name="mandatory_training_pending" id="mandatory_training_pending" value="t"
                                                                                                <?php echo ($array["mandatory_training_pending"] == 't') ? "checked" : ""; ?>>
                                                                                            <label class="form-check-label ms-2" for="mandatory_training_pending">Yes</label>
                                                                                        </div>
                                                                                    </td>
                                                                                </tr>
                                                                                <tr>
                                                                                    <td><label for="project">Project:</label></td>
                                                                                    <td>
                                                                                        <span id="projectText"><?php echo hrms_e($array['project']); ?></span>
                                                                                        <select name="project" id="project" disabled class="form-select" style="display:none;">
                                                                                            <option disabled selected>Select Project</option>
                                                                                            <?php
                                                                                            // List of Projects
                                                                                            $projects = ["hvco_1_month", "hvco_3_month", "srijan"];

                                                                                            foreach ($projects as $project) {
                                                                                                $selected = ($array["project"] == $project) ? "selected" : "";
                                                                                                echo "<option value=\"$project\" $selected>" . strtoupper($project) . "</option>";
                                                                                            }
                                                                                            ?>
                                                                                        </select>
                                                                                    </td>
                                                                                </tr>
                                                                            </tbody>
                                                                        </table>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>
                                                </fieldset>
                                            </form>

                    </div>
                </div>
            <?php } ?>
        </section>

    </main><!-- End #main -->

    <!-- Employment Field History Modal -->
    <div class="modal fade" id="employmentHistoryModal" tabindex="-1" aria-labelledby="employmentHistoryModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="employmentHistoryModalLabel">
                        <i class="bi bi-clock-history"></i> Employment Change History
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <!-- Optional: Filter chips -->
                <div class="modal-header border-top-0 pt-2 pb-2">
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary active"
                            data-filter="all" onclick="filterEmploymentHistory('all', this)">All</button>
                        <button type="button" class="btn btn-sm btn-outline-primary"
                            data-filter="engagement" onclick="filterEmploymentHistory('engagement', this)">Type of Association</button>
                        <button type="button" class="btn btn-sm btn-outline-primary"
                            data-filter="job_type" onclick="filterEmploymentHistory('job_type', this)">Job Type</button>
                        <button type="button" class="btn btn-sm btn-outline-primary"
                            data-filter="position" onclick="filterEmploymentHistory('position', this)">Designation</button>
                        <button type="button" class="btn btn-sm btn-outline-primary"
                            data-filter="grade" onclick="filterEmploymentHistory('grade', this)">Grade</button>
                    </div>
                </div>

                <div class="modal-body">
                    <div id="employmentHistoryContent">
                        <div class="text-center py-4">
                            <div class="spinner-border text-primary" role="status">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <p class="mt-2 text-muted">Loading history...</p>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const menuItems = document.querySelector('#menu-items');
            const desktopMenu = document.querySelector('#sidebar-menu');
            const mobileMenu = document.querySelector('#mobile-menu-items');
            const accordionButton = document.querySelector('#headingMenu button');

            // Clone menu items for desktop and mobile
            menuItems.querySelectorAll('.nav-item').forEach(item => {
                // Clone the item for desktop sidebar
                const desktopItem = item.cloneNode(true);
                desktopMenu.appendChild(desktopItem);

                // Clone the item for mobile accordion
                const mobileItem = item.cloneNode(true);
                mobileMenu.appendChild(mobileItem);

                // Add click event listener to activate the respective tab and change button text
                mobileItem.querySelector('a').addEventListener('click', event => {
                    event.preventDefault();
                    const tabTarget = event.target.getAttribute('href'); // e.g., "#employee-details"

                    // Activate the tab using Bootstrap's default behavior
                    const tabElement = document.querySelector(`[href="${tabTarget}"]`);
                    if (tabElement) {
                        const tab = new bootstrap.Tab(tabElement);
                        tab.show();
                    }

                    // Update the accordion button text to reflect the selected menu
                    accordionButton.innerHTML = `Menu: ${event.target.innerText}`;

                    // Collapse the accordion after selection
                    const accordion = document.querySelector('#menuCollapse');
                    const bootstrapCollapse = new bootstrap.Collapse(accordion, {
                        toggle: true,
                    });
                });
            });
        });
    </script>
    <script>
        function toggleEdit(sectionId) {
            const section = document.getElementById(sectionId);
            if (!section) return;

            // Determine next mode: if currently editing -> go to view; otherwise go to edit
            const currentlyEditing = section.classList.contains('editing');
            const toEdit = !currentlyEditing;

            // mark section
            section.classList.toggle('editing', toEdit);

            // Show/hide the reason + effective_from rows only in the Roles card
            if (sectionId === 'roles') {
                const reasonRow = section.querySelector('#change_reason_row');
                if (reasonRow) {
                    reasonRow.style.display = toEdit ? '' : 'none';
                    const reasonInput = section.querySelector('#change_reason');
                    if (reasonInput && !toEdit) {
                        reasonInput.value = ''; // clear when leaving edit mode
                    }
                }

                const effRow = section.querySelector('#effective_from_row');
                if (effRow) {
                    effRow.style.display = toEdit ? '' : 'none';
                    const effInput = section.querySelector('#effective_from');
                    if (effInput && !toEdit) {
                        effInput.value = ''; // clear when leaving edit mode
                    }
                }
            }

            // Handle all inputs/selects/textareas (skip hidden inputs)
            const inputs = section.querySelectorAll('input, select, textarea');
            inputs.forEach(input => {
                // Hidden fallback of an admin checkbox: only sent while its card is being edited
                if (input.type === 'hidden') {
                    if (input.classList.contains('cb-fallback')) input.disabled = !toEdit;
                    return;
                }
                // Supporting-document confirmations are shown only when the related field changes (see hrmsDocConfirm)
                if (input.classList.contains('doc-confirm')) return;

                // Checkbox special handling: show/hide its container if present
                if (input.type === 'checkbox') {
                    const containerById = section.querySelector('#' + input.id + '-container');
                    const container = containerById || input.closest('div') || input.parentElement;

                    // enable/disable checkbox
                    input.disabled = !toEdit;

                    // show checkbox container in edit mode, hide in view mode
                    if (container) {
                        container.style.display = toEdit ? 'inline-block' : 'none';
                    } else {
                        input.style.display = toEdit ? 'inline-block' : 'none';
                    }
                    return;
                }

                // textarea: block vs none; other inputs: inline-block vs none
                input.disabled = !toEdit;
                if (input.tagName.toLowerCase() === 'textarea') {
                    input.style.display = toEdit ? 'block' : 'none';
                } else {
                    input.style.display = toEdit ? 'inline-block' : 'none';
                }
            });

            // Toggle view-only spans. We treat spans with an id as "view spans" (e.g. #abscondingText).
            section.querySelectorAll('span').forEach(span => {
                if (!span.id) return; // skip plain spans (labels etc.)
                span.style.display = toEdit ? 'none' : 'inline';
            });

            // Update view-texts from inputs when leaving edit mode
            if (!toEdit) {
                // absconding checkbox -> #abscondingText
                const absCheckbox = section.querySelector('#absconding');
                const absText = section.querySelector('#abscondingText');
                if (absCheckbox && absText) {
                    absText.textContent = absCheckbox.checked ? 'Yes' : '';
                }
                // is_paid_membership checkbox -> #is_paid_membershipText
                const paidCheckbox = section.querySelector('#is_paid_membership');
                const paidText = section.querySelector('#is_paid_membershipText');
                if (paidCheckbox && paidText) {
                    paidText.textContent = paidCheckbox.checked ? 't' : '';
                }
            }

            // Toggle icons if present (pencil/edit vs save)
            const editIcon = section.querySelector('.edit-icon');
            const saveIcon = section.querySelector('.save-icon');
            if (editIcon) editIcon.style.display = toEdit ? 'none' : 'inline';
            if (saveIcon) saveIcon.style.display = toEdit ? 'inline' : 'none';

            // Supporting-document confirmations follow the field values
            if (window.hrmsDocConfirm) window.hrmsDocConfirm.refresh();
        }

        // Cancel: put the card's fields back to what was loaded and leave edit mode
        function hrmsCancelEdit(sectionId) {
            const section = document.getElementById(sectionId);
            if (!section || !section.classList.contains('editing')) return;
            section.querySelectorAll('input, select, textarea').forEach(el => {
                if (el.type === 'hidden') return;
                if (el.type === 'checkbox' || el.type === 'radio') el.checked = el.defaultChecked;
                else if (el.tagName === 'SELECT') [...el.options].forEach(o => o.selected = o.defaultSelected);
                else el.value = el.defaultValue;
                el.dispatchEvent(new Event('change', { bubbles: true }));
            });
            toggleEdit(sectionId);
        }

        // Checks the browser can't express with patterns (same rules as the server)
        function hrmsCrossChecks() {
            const v = id => {
                const el = document.getElementById(id);
                return el && !el.disabled ? el.value.trim() : null;
            };
            const val = id => {
                const el = document.getElementById(id);
                return el ? el.value.trim() : '';
            };
            const errs = [];
            const phone = val('phone');
            if (v('alt_phone') && v('alt_phone') === phone) errs.push('Telephone Number (Alt) must be different from your main number.');
            if (v('alt_email') && v('alt_email').toLowerCase() === val('email').toLowerCase()) errs.push('Email Address (Alt) must be different from your main email.');
            [1, 2].forEach(i => {
                const p = v('contact_person' + i),
                    n = v('emergency_contact' + i);
                if (p === null && n === null) return;
                if (p && !n) errs.push('Please enter Emergency Contact Number ' + i + '.');
                if (n && !p) errs.push('Please enter the name of Emergency Contact Person ' + i + '.');
                if (n && n === phone) errs.push('Emergency Contact Number ' + i + ' cannot be your own number.');
            });
            if (v('emergency_contact1') && v('emergency_contact1') === v('emergency_contact2')) errs.push('The two emergency contact numbers are the same.');
            return errs;
        }

        document.addEventListener('keydown', e => {
            const t = e.target;
            if ((e.key === 'Enter' || e.key === ' ') && t.matches && t.matches('.edit-icon, .save-icon, #viewHierarchyBtn, #viewReporteesBtn')) { e.preventDefault(); t.click(); }
        });

        function saveChanges() {
            const form = document.getElementById('signup');
            if (form.dataset.saving) return; // ignore double clicks
            if (window.hrmsDocConfirm) window.hrmsDocConfirm.refresh();
            if (!form.reportValidity()) return; // browser checks: patterns, required, email, lengths
            const errs = hrmsCrossChecks();
            if (errs.length) {
                alert('Please correct the following:\n\n- ' + errs.join('\n- '));
                return;
            }
            form.dataset.saving = '1';
            document.querySelectorAll('.save-icon').forEach(i => {
                i.style.pointerEvents = 'none';
                i.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
            });
            form.submit();
        }
    </script>

    <script>
        document.addEventListener("DOMContentLoaded", function() {
            // Loop through the pendingFields array and check which fields have 'Pending' status
            pendingFields.forEach(function(field) {
                var fieldname = field.fieldname;

                // Find the label element for the field (assuming the label 'for' attribute matches fieldname)
                var label = document.querySelector('label[for="' + fieldname + '"]');

                if (label) {
                    // Create a badge element
                    var badge = document.createElement("span");
                    badge.classList.add("badge", "bg-warning", "text-dark", "ms-2");
                    badge.textContent = "Under Review";

                    // Append the badge next to the label
                    label.appendChild(badge);
                }

            });
        });
    </script>
    <script>
        // Function to extract initials from the full name
        function getInitials(fullname) {
            return fullname
                .split(' ')
                .map(name => name.charAt(0).toUpperCase())
                .join('');
        }
        // Function to extract initials from the full name
        function getInitials(fullname) {
            return fullname
                .split(' ')
                .map(name => name.charAt(0).toUpperCase())
                .join('');
        }

        document.getElementById('viewHierarchyBtn').addEventListener('click', function() {
            const associatenumber = this.getAttribute('data-associate');
            const dropdown = document.getElementById('hierarchyDropdown');
            const arrowIcon = this.querySelector('i'); // Get the icon element

            // Check if the dropdown is already visible
            const isVisible = dropdown.style.display === 'block';

            // Toggle the dropdown visibility
            if (isVisible) {
                dropdown.style.display = 'none';
                // Change the icon to down chevron when closed
                arrowIcon.classList.remove('bi-chevron-up');
                arrowIcon.classList.add('bi-chevron-down');
            } else {
                dropdown.style.display = 'block';
                // Change the icon to up chevron when expanded
                arrowIcon.classList.remove('bi-chevron-down');
                arrowIcon.classList.add('bi-chevron-up');

                // Show loading state
                dropdown.innerHTML = 'Loading...';

                // Fetch hierarchy via AJAX
                fetch('payment-api.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded'
                        },
                        body: new URLSearchParams({
                            'form-type': 'hierarchy',
                            'associatenumber': associatenumber
                        })
                    })
                    .then(response => {
                        if (!response.ok) throw new Error('Network response was not ok');
                        return response.json();
                    })
                    .then(data => {
                        if (data.length > 0) {
                            dropdown.innerHTML = data.map(item => {
                                const profilePic = item.photo ?
                                    `<div class="icon-container">
                          <img src="${item.photo}" class="rounded-circle me-2" alt="${item.fullname}" width="40" height="40" />
                      </div>` :
                                    `<div class="profile-pic initials">${getInitials(item.fullname)}</div>`;

                                return `
                    <div class="hierarchy-item">
                        ${profilePic}
                        <span>${item.fullname} (${item.associatenumber}) - ${item.position}</span>
                    </div>
                `;
                            }).join('');
                        } else {
                            dropdown.innerHTML = 'No hierarchy data found.';
                        }
                    })
                    .catch(error => {
                        console.error('Error fetching hierarchy:', error);
                        dropdown.innerHTML = 'An error occurred. Please try again.';
                    });
            }
        });

        // Close the dropdown when clicked outside of it
        document.addEventListener('click', function(event) {
            const dropdown = document.getElementById('hierarchyDropdown');
            const viewHierarchyBtn = document.getElementById('viewHierarchyBtn');

            // If the click is outside the dropdown and the button, close the dropdown
            if (!viewHierarchyBtn.contains(event.target) && !dropdown.contains(event.target)) {
                dropdown.style.display = 'none';
                // Change the icon to down chevron when closed
                const arrowIcon = viewHierarchyBtn.querySelector('i');
                arrowIcon.classList.remove('bi-chevron-up');
                arrowIcon.classList.add('bi-chevron-down');
            }
        });
    </script>
    <script>
        // Function to extract initials from the full name
        function getInitials(fullname) {
            return fullname
                .split(' ')
                .map(name => name.charAt(0).toUpperCase())
                .join('');
        }

        // Handle the "View Reportees" button click
        document.getElementById('viewReporteesBtn').addEventListener('click', function() {
            const associatenumber = this.getAttribute('data-associate');
            const dropdown = document.getElementById('reporteesDropdown');
            const arrowIcon = this.querySelector('i'); // Get the icon element

            // Check if the dropdown is already visible
            const isVisible = dropdown.style.display === 'block';

            // Toggle the dropdown visibility
            if (isVisible) {
                dropdown.style.display = 'none';
                // Change the icon to down chevron when closed
                arrowIcon.classList.remove('bi-chevron-up');
                arrowIcon.classList.add('bi-chevron-down');
            } else {
                dropdown.style.display = 'block';
                // Change the icon to up chevron when expanded
                arrowIcon.classList.remove('bi-chevron-down');
                arrowIcon.classList.add('bi-chevron-up');

                // Show loading state
                dropdown.innerHTML = 'Loading...';

                // Fetch reportees via AJAX
                fetch('payment-api.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded'
                        },
                        body: new URLSearchParams({
                            'form-type': 'reportees',
                            'associatenumber': associatenumber
                        })
                    })
                    .then(response => {
                        if (!response.ok) throw new Error('Network response was not ok');
                        return response.json();
                    })
                    .then(data => {
                        if (data.length > 0) {
                            dropdown.innerHTML = data.map(item => {
                                const profilePic = item.photo ?
                                    `<div class="icon-container">
                          <img src="${item.photo}" class="rounded-circle me-2" alt="${item.fullname}" width="40" height="40" />
                      </div>` :
                                    `<div class="profile-pic initials">${getInitials(item.fullname)}</div>`;

                                return `
                    <div class="hierarchy-item">
                        ${profilePic}
                        <span>${item.fullname} (${item.associatenumber}) - ${item.position}</span>
                    </div>
                `;
                            }).join('');
                        } else {
                            dropdown.innerHTML = 'No reportees found.';
                        }
                    })
                    .catch(error => {
                        console.error('Error fetching reportees:', error);
                        dropdown.innerHTML = 'An error occurred. Please try again.';
                    });
            }
        });

        // Close the dropdown when clicked outside of it
        document.addEventListener('click', function(event) {
            const dropdown = document.getElementById('reporteesDropdown');
            const viewReporteesBtn = document.getElementById('viewReporteesBtn');

            // If the click is outside the dropdown and the button, close the dropdown
            if (!viewReporteesBtn.contains(event.target) && !dropdown.contains(event.target)) {
                dropdown.style.display = 'none';
                // Change the icon to down chevron when closed
                const arrowIcon = viewReporteesBtn.querySelector('i');
                arrowIcon.classList.remove('bi-chevron-up');
                arrowIcon.classList.add('bi-chevron-down');
            }
        });
    </script>
    <script>
        function syncVisibility() {
            const scodeInput = document.getElementById('scode');
            const generateButton = document.getElementById('generateButton');

            // If the input field is hidden, hide the button; otherwise, show it
            const isVisible = scodeInput.style.display !== 'none';
            generateButton.style.visibility = isVisible ? 'visible' : 'hidden';
        }

        // Generate code logic and visibility toggle
        document.getElementById('generateButton').addEventListener('click', function() {
            // Generate a random 20-character string
            const characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
            const randomString = Array.from({
                    length: 20
                }, () =>
                characters.charAt(Math.floor(Math.random() * characters.length))
            ).join('');

            // Set the generated string in the input and show the input field
            const scodeInput = document.getElementById('scode');
            scodeInput.value = randomString;
            scodeInput.style.display = 'block';

            // Sync visibility after showing the input
            syncVisibility();
        });

        // Monitor changes to the input field's style and sync visibility
        const scodeInput = document.getElementById('scode');
        const observer = new MutationObserver(syncVisibility);
        observer.observe(scodeInput, {
            attributes: true,
            attributeFilter: ['style']
        });

        // Initial sync to ensure visibility consistency
        syncVisibility();
    </script>
    <!-- Supporting-document confirmations: shown (and required) only when the related field is actually changed -->
    <script>
        window.hrmsDocConfirm = (function() {
            const original = el => {
                if (!el) return '';
                if (el.tagName === 'SELECT') {
                    const o = Array.from(el.options).filter(x => x.defaultSelected && !x.disabled).pop();
                    return o ? o.value : '';
                }
                return el.defaultValue;
            };
            const changed = id => {
                const el = document.getElementById(id);
                return !!el && !el.disabled && el.value.trim() !== original(el).trim();
            };
            const groups = [{
                    box: 'casteCertificateRow',
                    inner: 'casteCertificateSection',
                    cb: 'casteCertificateCheckbox',
                    need: () => {
                        const c = document.getElementById('caste');
                        return changed('caste') && c && !['', 'General', 'Prefer not to disclose'].includes(c.value);
                    }
                },
                {
                    box: 'upload_marksheet',
                    inner: null,
                    cb: 'markSheetCheckbox',
                    need: () => changed('eduq') || changed('mjorsub')
                },
                {
                    box: 'workexperienceDocumentSection',
                    inner: null,
                    cb: 'workexperienceDocumentCheckbox',
                    need: () => changed('workexperience')
                }
            ];

            function refresh() {
                groups.forEach(g => {
                    const show = g.need();
                    const box = document.getElementById(g.box),
                        inner = g.inner && document.getElementById(g.inner),
                        cb = document.getElementById(g.cb);
                    if (!cb) return;
                    if (box) box.style.display = show ? (box.tagName === 'TR' ? 'table-row' : 'block') : 'none';
                    if (inner) inner.style.display = show ? 'block' : 'none';
                    const fc = cb.closest('.form-check');
                    if (fc) fc.style.display = show ? 'block' : 'none';
                    cb.style.display = '';
                    cb.disabled = !show;
                    cb.required = show;
                    if (!show) cb.checked = false;
                });
            }
            document.addEventListener('DOMContentLoaded', () => {
                ['caste', 'eduq', 'mjorsub', 'workexperience'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) {
                        el.addEventListener('change', refresh);
                        el.addEventListener('input', refresh);
                    }
                });
                refresh();
            });
            return {
                refresh
            };
        })();
    </script>
    <script>
        // Tab URL handling
        document.addEventListener('DOMContentLoaded', function() {
            // Function to activate a tab by its ID
            function activateTab(tabId) {
                // Hide all tab panes
                document.querySelectorAll('.tab-pane').forEach(pane => {
                    pane.classList.remove('active');
                });

                // Show the selected tab pane
                const targetPane = document.getElementById(tabId);
                if (targetPane) {
                    targetPane.classList.add('active');
                }

                // Update the active state in the sidebar
                document.querySelectorAll('#sidebar-menu .nav-link, #mobile-menu-items .nav-link').forEach(link => {
                    link.classList.remove('active');
                    if (link.getAttribute('href') === `#${tabId}`) {
                        link.classList.add('active');
                    }
                });
            }

            // Function to clean up URL parameters (keep only one tab parameter)
            function cleanUrlParams(activeTab) {
                const url = new URL(window.location.href);
                const params = new URLSearchParams(url.search);

                // Remove all tab parameters
                params.delete('tab');

                // Add only the active tab parameter
                if (activeTab) {
                    params.append('tab', activeTab);
                }

                // Build new URL
                url.search = params.toString();
                return url.toString();
            }

            // Handle tab clicks - update URL
            document.querySelectorAll('.nav-link[data-bs-toggle="tab"]').forEach(link => {
                link.addEventListener('click', function(e) {
                    const tabId = this.getAttribute('href').substring(1);
                    const cleanUrl = cleanUrlParams(tabId);
                    window.history.pushState({
                        tab: tabId
                    }, '', cleanUrl);
                });
            });

            // Check for tab parameter on page load
            const urlParams = new URLSearchParams(window.location.search);
            const tabParam = urlParams.get('tab');

            if (tabParam) {
                activateTab(tabParam);
                // Clean up URL if multiple tab parameters exist
                const cleanUrl = cleanUrlParams(tabParam);
                if (cleanUrl !== window.location.href) {
                    window.history.replaceState({
                        tab: tabParam
                    }, '', cleanUrl);
                }
            }

            // Handle browser back/forward navigation
            window.addEventListener('popstate', function(event) {
                if (event.state && event.state.tab) {
                    activateTab(event.state.tab);
                } else {
                    const urlParams = new URLSearchParams(window.location.search);
                    const tabParam = urlParams.get('tab');
                    if (tabParam) {
                        activateTab(tabParam);
                    }
                }
            });
        });
    </script>
    <script>
        let isSecondContactVisible = false;

        function showSecondEmergencyContact() {
            const row1 = document.getElementById('secondContactRow1');
            const row2 = document.getElementById('secondContactRow2');
            const btn = document.getElementById('addSecondContact');

            if (!isSecondContactVisible) {
                // Show second contact fields
                row1.style.display = '';
                row2.style.display = '';
                btn.innerHTML = '<i class="bi bi-x-circle"></i> Hide Second Emergency Contact';
                isSecondContactVisible = true;
            } else {
                // Hide second contact fields
                row1.style.display = 'none';
                row2.style.display = 'none';
                btn.innerHTML = '<i class="bi bi-plus-circle"></i> Show Second Emergency Contact';
                isSecondContactVisible = false;
            }
        }
    </script>
    <script>
        // ===== Employment Field History Modal =====
        let empHistoryOffset = 0;
        const EMP_HISTORY_LIMIT = 10;
        let currentEmpHistoryAssociate = null;
        let currentEmpHistoryFilter = 'all';
        let empHistoryModal = null;
        let empHistoryRecords = []; // cache loaded records

        // Field display labels and colors
        const FIELD_LABELS = {
            'engagement': {
                label: 'Type of Association',
                color: 'bg-primary'
            },
            'job_type': {
                label: 'Job Type',
                color: 'bg-info text-dark'
            },
            'external_organisation': {
                label: 'External Organisation',
                color: 'bg-info text-dark'
            },
            'position': {
                label: 'Designation',
                color: 'bg-success'
            },
            'grade': {
                label: 'Grade',
                color: 'bg-warning text-dark'
            },
            'class': {
                label: 'Work Mode',
                color: 'bg-secondary'
            },
            'shift': {
                label: 'Shift',
                color: 'bg-dark'
            },
            'role': {
                label: 'Access Role',
                color: 'bg-danger'
            }
        };

        function showEmploymentHistory(associatenumber) {
            currentEmpHistoryAssociate = associatenumber;
            currentEmpHistoryFilter = 'all';
            empHistoryOffset = 0;
            empHistoryRecords = [];

            // Reset filter buttons
            document.querySelectorAll('#employmentHistoryModal [data-filter]').forEach(btn => {
                btn.classList.toggle('active', btn.dataset.filter === 'all');
            });

            // Reset content
            document.getElementById('employmentHistoryContent').innerHTML = `
        <div class="text-center py-4">
            <div class="spinner-border text-primary" role="status"></div>
            <p class="mt-2 text-muted">Loading history...</p>
        </div>`;

            if (!empHistoryModal) {
                empHistoryModal = new bootstrap.Modal(document.getElementById('employmentHistoryModal'));
            }
            empHistoryModal.show();

            loadEmploymentHistory(associatenumber, 0, true);
        }

        function loadEmploymentHistory(associatenumber, offset, isFirstLoad) {
            const limit = EMP_HISTORY_LIMIT;
            const url = `get_employment_history.php?associatenumber=${encodeURIComponent(associatenumber)}&offset=${offset}&limit=${limit}`;

            fetch(url)
                .then(r => {
                    if (!r.ok) throw new Error('Network error');
                    return r.json();
                })
                .then(data => {
                    const container = document.getElementById('employmentHistoryContent');

                    if (isFirstLoad) {
                        container.innerHTML = '';
                        empHistoryRecords = [];
                    } else {
                        // Remove previous "Load More" / end-of-list blocks
                        const existing = document.getElementById('loadMoreEmpBtn');
                        if (existing) existing.closest('div').remove();
                        const endMsg = document.getElementById('empHistoryEnd');
                        if (endMsg) endMsg.remove();
                    }

                    if (isFirstLoad && data.records.length === 0) {
                        container.innerHTML = `
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle"></i> No change history found for this associate.
                    </div>`;
                        return;
                    }

                    // Cache records
                    empHistoryRecords = empHistoryRecords.concat(data.records);

                    // Re-render based on active filter
                    renderEmploymentHistory();

                    // Show "Load More" if more available
                    if (data.has_more) {
                        const loadMoreHtml = `
                    <div class="text-center mt-3">
                        <button type="button" class="btn btn-outline-primary btn-sm"
                                id="loadMoreEmpBtn"
                                onclick="loadMoreEmploymentHistory()">
                            <i class="bi bi-arrow-down-circle"></i> Load 10 More
                        </button>
                        <div class="small text-muted mt-1">
                            Showing ${empHistoryRecords.length} record(s)
                        </div>
                    </div>`;
                        document.getElementById('employmentHistoryContent')
                            .insertAdjacentHTML('beforeend', loadMoreHtml);
                    } else if (!isFirstLoad) {
                        document.getElementById('employmentHistoryContent')
                            .insertAdjacentHTML('beforeend',
                                `<div id="empHistoryEnd" class="text-center text-muted small mt-3">
                            <i class="bi bi-check-circle"></i> No more records
                        </div>`);
                    }

                    empHistoryOffset += data.records.length;
                })
                .catch(error => {
                    console.error('Error loading employment history:', error);
                    document.getElementById('employmentHistoryContent').innerHTML = `
                <div class="alert alert-danger mb-0">
                    <i class="bi bi-exclamation-triangle"></i> Failed to load history. Please try again.
                </div>`;
                });
        }

        function loadMoreEmploymentHistory() {
            if (!currentEmpHistoryAssociate) return;
            const btn = document.getElementById('loadMoreEmpBtn');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = `<span class="spinner-border spinner-border-sm"></span> Loading...`;
            }
            loadEmploymentHistory(currentEmpHistoryAssociate, empHistoryOffset, false);
        }

        function filterEmploymentHistory(field, btnEl) {
            currentEmpHistoryFilter = field;
            // Update active state on buttons
            document.querySelectorAll('#employmentHistoryModal [data-filter]').forEach(btn => {
                btn.classList.toggle('active', btn === btnEl);
            });
            renderEmploymentHistory();
        }

        function renderEmploymentHistory() {
            const container = document.getElementById('employmentHistoryContent');

            // Remove existing rendered records (keep any trailing Load More, so clear all and rebuild)
            // We'll rebuild from cache and re-append the Load More button if present.
            const loadMoreBtn = document.getElementById('loadMoreEmpBtn');
            const hasMore = !!loadMoreBtn;

            // Filter records
            const filtered = currentEmpHistoryFilter === 'all' ?
                empHistoryRecords :
                empHistoryRecords.filter(r => r.field_name === currentEmpHistoryFilter ||
                    (currentEmpHistoryFilter === 'job_type' && r.field_name === 'external_organisation'));

            if (filtered.length === 0) {
                container.innerHTML = `
            <div class="alert alert-info mb-0">
                <i class="bi bi-info-circle"></i> No records to display for this filter.
            </div>`;
                // Re-append Load More button if there are more pages
                if (hasMore) {
                    document.getElementById('employmentHistoryContent').insertAdjacentHTML('beforeend', buildLoadMoreHtml());
                }
                return;
            }

            const listHtml = filtered.map(row => {
                const meta = FIELD_LABELS[row.field_name] || {
                    label: row.field_name,
                    color: 'bg-secondary'
                };
                const fromDate = formatDate(row.effective_from);
                const toDate = row.effective_to ? formatDate(row.effective_to) : 'Present';
                const changedAt = row.changed_at ? new Date(row.changed_at).toLocaleString('en-IN', {
                    day: '2-digit',
                    month: 'short',
                    year: 'numeric',
                    hour: '2-digit',
                    minute: '2-digit'
                }) : '';

                return `
            <div class="card mb-2 shadow-sm border-0">
                <div class="card-body py-2 px-3">
                    <div class="d-flex justify-content-between align-items-start">
                        <div class="flex-grow-1">
                            <div class="mb-1">
                                <span class="badge ${meta.color} me-2">${escapeHtml(meta.label)}</span>
                                <span class="text-muted">${escapeHtml(row.old_value || '—')}</span>
                                <i class="bi bi-arrow-right mx-1 text-muted"></i>
                                <strong class="text-success">${escapeHtml(row.new_value || '—')}</strong>
                            </div>
                            <div class="small text-muted">
                                <i class="bi bi-calendar-range"></i>
                                Effective: <strong>${fromDate}</strong> → <strong>${toDate}</strong>
                            </div>
                                                        ${row.changed_by ? `<div class="small text-muted"><i class="bi bi-person"></i> Changed by: ${escapeHtml(row.changed_by)}</div>` : ''}
                            ${row.change_reason ? `<div class="small text-muted"><i class="bi bi-chat-left-text"></i> Reason: ${escapeHtml(row.change_reason)}</div>` : ''}
                        </div>
                                                <div class="text-end small text-muted ms-2" style="min-width: 150px;">
                            <div><i class="bi bi-clock"></i> Updated on:</div>
                            <div>${changedAt}</div>
                        </div>
                    </div>
                </div>
            </div>`;
            }).join('');

            // Rebuild content
            container.innerHTML = listHtml;

            // Re-append Load More button if more pages available
            if (hasMore) {
                container.insertAdjacentHTML('beforeend', buildLoadMoreHtml());
            } else if (empHistoryOffset > 0) {
                container.insertAdjacentHTML('beforeend',
                    `<div id="empHistoryEnd" class="text-center text-muted small mt-3">
                <i class="bi bi-check-circle"></i> No more records
            </div>`);
            }
        }

        function buildLoadMoreHtml() {
            return `
        <div class="text-center mt-3">
            <button type="button" class="btn btn-outline-primary btn-sm"
                    id="loadMoreEmpBtn"
                    onclick="loadMoreEmploymentHistory()">
                <i class="bi bi-arrow-down-circle"></i> Load 10 More
            </button>
            <div class="small text-muted mt-1">
                Showing ${empHistoryRecords.length} record(s)
            </div>
        </div>`;
        }

        function formatDate(dateStr) {
            if (!dateStr) return '—';
            const d = new Date(dateStr);
            if (isNaN(d)) return dateStr;
            return d.toLocaleDateString('en-IN', {
                day: '2-digit',
                month: 'short',
                year: 'numeric'
            });
        }

        function escapeHtml(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        // Reset on modal close
        document.addEventListener('DOMContentLoaded', function() {
            const modalEl = document.getElementById('employmentHistoryModal');
            if (modalEl) {
                modalEl.addEventListener('hidden.bs.modal', function() {
                    empHistoryOffset = 0;
                    currentEmpHistoryAssociate = null;
                    empHistoryRecords = [];
                    currentEmpHistoryFilter = 'all';
                });
            }
        });
    </script>
    <script>
        // ===== Profile Photo Upload (Google Drive) =====
        // Behaviour:
        //   - Preview circle stays HIDDEN until user picks a file
        //   - After successful upload → preview disappears again (clean page)
        //   - Upload uses the same Google Drive helper as elsewhere in the app

        // ===== On page load: if raw_photo already has a pending request,
        // disable the upload UI and show a warning =====
        document.addEventListener('DOMContentLoaded', function() {
            const rawPhotoPending = Array.isArray(pendingFields) &&
                pendingFields.some(f => f.fieldname === 'raw_photo' && f.status === 'Pending');

            if (!rawPhotoPending) return;

            const input = document.getElementById('photoFileInput');
            const uploadBtn = document.getElementById('uploadPhotoBtn');
            const clearBtn = document.getElementById('clearPhotoBtn');
            const status = document.getElementById('photoUploadStatus');
            const card = document.getElementById('photo_card');

            if (input) input.disabled = true;
            if (uploadBtn) uploadBtn.disabled = true;
            if (clearBtn) clearBtn.style.display = 'none';
            const withdrawBtn = document.getElementById('withdrawPhotoBtn');
            if (withdrawBtn) withdrawBtn.style.display = 'inline-block';

            if (status) {
                status.innerHTML = '<span class="text-warning"><i class="bi bi-hourglass-split"></i> Your new photo is waiting for Admin approval. Sent by mistake? Click Withdraw request.</span>';
            }

            // Optional: grey out the card header to reinforce the state
            if (card) card.classList.add('border', 'border-warning');
        });

        function previewPhotoFile(input) {
            const status = document.getElementById('photoUploadStatus');
            const wrapper = document.getElementById('photoPreviewWrapper');
            const preview = document.getElementById('photoPreview');
            const uploadBtn = document.getElementById('uploadPhotoBtn');
            const clearBtn = document.getElementById('clearPhotoBtn');

            // Guard: if raw_photo is pending, refuse to even preview
            const rawPhotoPending = Array.isArray(pendingFields) &&
                pendingFields.some(f => f.fieldname === 'raw_photo' && f.status === 'Pending');

            if (rawPhotoPending) {
                status.innerHTML = '<span class="text-warning"><i class="bi bi-hourglass-split"></i> You already have a pending photo change request. Please wait for approval or rejection.</span>';
                input.value = '';
                wrapper.style.display = 'none';
                uploadBtn.disabled = true;
                clearBtn.style.display = 'none';
                return;
            }

            const file = input.files[0];
            if (!file) {
                resetPhotoInput();
                return;
            } // picker cancelled

            // Client-side validation
            const allowed = ['image/jpeg', 'image/jpg', 'image/png'];
            if (!allowed.includes(file.type)) {
                status.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle"></i> Only JPG and PNG are allowed.</span>';
                input.value = '';
                wrapper.style.display = 'none';
                uploadBtn.disabled = true;
                clearBtn.style.display = 'none';
                return;
            }
            if (file.size > 2 * 1024 * 1024) {
                status.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle"></i> File too large. Max 2 MB.</span>';
                input.value = '';
                wrapper.style.display = 'none';
                uploadBtn.disabled = true;
                clearBtn.style.display = 'none';
                return;
            }

            // Show circular preview
            const reader = new FileReader();
            reader.onload = function(e) {
                preview.src = e.target.result;
                wrapper.style.display = 'flex';
                uploadBtn.disabled = false;
                clearBtn.style.display = 'inline-block';
            };
            reader.readAsDataURL(file);

            status.innerHTML = `<span class="text-muted"><i class="bi bi-file-earmark-image"></i> Ready to upload: ${escapeHtmlJs(file.name)}</span>`;
        }

        function resetPhotoInput() {
            const input = document.getElementById('photoFileInput');
            const wrapper = document.getElementById('photoPreviewWrapper');
            const preview = document.getElementById('photoPreview');
            const status = document.getElementById('photoUploadStatus');
            const uploadBtn = document.getElementById('uploadPhotoBtn');
            const clearBtn = document.getElementById('clearPhotoBtn');

            input.value = '';
            preview.src = '';
            wrapper.style.display = 'none';
            status.innerHTML = '';
            uploadBtn.disabled = true;
            clearBtn.style.display = 'none';
        }

        // Ask before sending: shows the picked photo so nothing is submitted by mistake
        function confirmPhotoUpload(previewSrc) {
            return new Promise(resolve => {
                let el = document.getElementById('photoConfirmModal');
                if (!el) {
                    el = document.createElement('div');
                    el.className = 'modal fade';
                    el.id = 'photoConfirmModal';
                    el.tabIndex = -1;
                    el.innerHTML = `<div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Send this photo for approval?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                        <div class="modal-body text-center">
                            <img id="photoConfirmImg" alt="New photo" style="width:140px;height:140px;border-radius:50%;object-fit:cover;border:3px solid #e9ecef;">
                            <p class="small text-muted mt-3 mb-0">An Admin will review it. Until then you can't upload another photo, but you can withdraw this request.</p>
                        </div>
                        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="photoConfirmYes"><i class="bi bi-cloud-upload"></i> Yes, send</button></div>
                    </div></div>`;
                    document.body.appendChild(el);
                }
                el.querySelector('#photoConfirmImg').src = previewSrc;
                const modal = bootstrap.Modal.getOrCreateInstance(el);
                let answered = false;
                const yes = el.querySelector('#photoConfirmYes');
                const onYes = () => {
                    answered = true;
                    modal.hide();
                };
                yes.addEventListener('click', onYes, {
                    once: true
                });
                el.addEventListener('hidden.bs.modal', () => {
                    yes.removeEventListener('click', onYes);
                    resolve(answered);
                }, {
                    once: true
                });
                modal.show();
            });
        }

        function withdrawPhotoRequest() {
            if (!confirm('Withdraw your pending photo request? Your current profile photo stays as it is.')) return;
            const btn = document.getElementById('withdrawPhotoBtn');
            const status = document.getElementById('photoUploadStatus');
            btn.disabled = true;
            const fd = new FormData();
            fd.append('action', 'withdraw_raw_photo');
            fetch('upload_profile_photo.php', {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message);
                        location.reload();
                    } else {
                        status.innerHTML = `<span class="text-danger"><i class="bi bi-x-circle"></i> ${escapeHtmlJs(data.message || 'Could not withdraw.')}</span>`;
                        btn.disabled = false;
                    }
                })
                .catch(() => {
                    status.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle"></i> Network error. Please try again.</span>';
                    btn.disabled = false;
                });
        }

        async function uploadProfilePhoto() {
            const input = document.getElementById('photoFileInput');
            const status = document.getElementById('photoUploadStatus');
            const btn = document.getElementById('uploadPhotoBtn');

            if (!input.files || !input.files[0]) {
                status.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-circle"></i> Please choose a file first.</span>';
                return;
            }
            if (btn.dataset.busy) return;

            const file = input.files[0];
            if (!(await confirmPhotoUpload(document.getElementById('photoPreview').src))) {
                status.innerHTML = '<span class="text-muted"><i class="bi bi-info-circle"></i> Not sent. You can choose another photo or click Clear.</span>';
                return;
            }
            btn.dataset.busy = '1';

            const fd = new FormData();
            fd.append('action', 'upload_raw_photo');
            fd.append('photo', file);

            // UI: loading state
            const originalBtnHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Uploading...';
            status.innerHTML = '<span class="text-muted">Uploading to Google Drive, please wait...</span>';

            fetch('upload_profile_photo.php', {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        status.innerHTML = `<span class="text-success"><i class="bi bi-check-circle"></i> ${escapeHtmlJs(data.message || 'Photo uploaded successfully.')}</span>`;

                        // After successful upload: hide preview + reset file input → clean page
                        setTimeout(() => {
                            resetPhotoInput();
                            input.disabled = true;
                            btn.disabled = true;
                            const w = document.getElementById('withdrawPhotoBtn');
                            if (w) w.style.display = 'inline-block';
                            if (Array.isArray(pendingFields)) pendingFields.push({
                                fieldname: 'raw_photo',
                                status: 'Pending'
                            });
                            status.innerHTML = '<span class="text-success"><i class="bi bi-check-circle"></i> Photo sent. Awaiting Admin approval. Sent by mistake? Click Withdraw request.</span>';
                        }, 600);
                    } else {
                        status.innerHTML = `<span class="text-danger"><i class="bi bi-x-circle"></i> ${escapeHtmlJs(data.message || 'Upload failed.')}</span>`;
                        // Error: re-enable so user can retry
                        btn.disabled = false;
                        btn.innerHTML = originalBtnHtml;
                    }
                })
                .catch(err => {
                    console.error(err);
                    status.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle"></i> Network error. Please try again.</span>';
                    // Network error: re-enable so user can retry
                    btn.disabled = false;
                    btn.innerHTML = originalBtnHtml;
                })
                .finally(() => {
                    // Always restore the button TEXT. The disabled state is handled
                    // per-branch above (disabled on success, enabled on error).
                    btn.innerHTML = originalBtnHtml;
                    delete btn.dataset.busy;
                });
        }

        function escapeHtmlJs(str) {
            if (str === null || str === undefined) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }
    </script>
    <script>
        // External Associate: show and require the organisation name only for that job type.
        // Note: the view span and the dropdown both use id="job_type", so the dropdown is found by its name.
        document.addEventListener('DOMContentLoaded', function() {
            const jobType = document.querySelector('select[name="job_type"]');
            const organisationRow = document.getElementById('externalOrganisationRow');
            const organisationInput = document.getElementById('external_organisation');

            if (!jobType || !organisationRow || !organisationInput) return;
            const savedName = organisationInput.defaultValue;

            function toggleExternalOrganisation() {
                const isExternal = jobType.value === 'External Associate';
                organisationRow.style.display = isExternal ? '' : 'none';
                organisationInput.required = isExternal;
                if (!isExternal) {
                    organisationInput.value = '';
                } else if (organisationInput.value === '' && savedName) {
                    organisationInput.value = savedName;     // switched back to External: restore the saved name
                }
            }

            jobType.addEventListener('change', toggleExternalOrganisation);
            toggleExternalOrganisation();
        });
    </script>
</body>

</html>