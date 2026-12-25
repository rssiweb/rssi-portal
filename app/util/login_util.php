<?php
function isLoggedIn(string $key)
{
    if (!isset($_SESSION[$key]) || !$_SESSION[$key]) {
        return false;
    }
    return true;
}
@include("member_data.php");
@include("student_data.php");

function passwordCheck($password_updated_by, $password_updated_on, $default_pass_updated_on)
{
    // Calculate the date three months ago from today
    $threeMonthsAgo = date('Y-m-d H:i:s', strtotime('-3 months'));

    // Initialize the message variable
    $message = '';

    // Check if the password has never been updated or is older than the default password update date
    if ($password_updated_by == null || $password_updated_on < $default_pass_updated_on) {
        $message = "For security reasons, you must change your default password before accessing additional features.";
    }
    // Check if the password has not been updated in the last three months
    elseif ($password_updated_on < $threeMonthsAgo) {
        $message = "It has been over three months since your last password update. Please change your password to ensure account security.";
    }

    // If a message is set, show the alert and redirect
    if ($message) {
        // Start output buffering
        ob_start();

        // Display the alert and redirect using JavaScript
        echo '<script type="text/javascript">';
        echo 'alert("' . addslashes($message) . '");';
        echo 'window.location.href = "defaultpasswordreset.php";';
        echo '</script>';

        // End output buffering and send the output
        ob_end_flush();

        // Stop further script execution
        exit();
    }
}

function checkTwoFA($twofa_enabled, $twofa_secret)
{
    // Initialize the message variable
    $message = '';

    // Check if the user has not enabled 2FA or if the secret is empty
    if ($twofa_enabled != 't' || empty($twofa_secret)) {
        $message = "For security reasons, you must set up Two-Factor Authentication (2FA) before accessing your account.";
    }

    // If a message is set, show the alert and redirect
    if ($message) {
        // Start output buffering
        ob_start();

        // Display the alert and redirect using JavaScript
        echo '<script type="text/javascript">';
        echo 'alert("' . addslashes($message) . '");';
        echo 'window.location.href = "setup_2fa.php";';
        echo '</script>';

        // End output buffering and send the output
        ob_end_flush();

        // Stop further script execution
        exit();
    }
}

function checkAbsconding($absconding)
{
    // Initialize the message variable
    $message = '';

    // Check if the user has not enabled 2FA or if the secret is empty
    if ($absconding === 'Yes') {
        $message = "Your account has been flagged as inactive. Please contact support.";
    }

    // If a message is set, show the alert and redirect
    if ($message) {
        // Start output buffering
        ob_start();

        // Display the alert and redirect using JavaScript
        echo '<script type="text/javascript">';
        echo 'alert("' . addslashes($message) . '");';
        echo 'window.location.href = "logout.php";';
        echo '</script>';

        // End output buffering and send the output
        ob_end_flush();

        // Stop further script execution
        exit();
    }
}

function checkPageAccess()
{
    global $filterstatus;
    global $role;
    $currentUrl = $_SERVER['REQUEST_URI'];

    // Extract the page name between the last "/" and ".php"
    $lastSlashPosition = strrpos($currentUrl, "/");
    $lastDotPhpPosition = strrpos($currentUrl, ".php");
    $pageName = substr($currentUrl, $lastSlashPosition + 1, $lastDotPhpPosition - $lastSlashPosition - 1);

    // Define access control rules based on user status
    $statusAccessControl = array(
        "Inactive" => array("home", "leave", "document", "my_certificate", "pay_details", "allocation", "my_appraisal", "appraisee_response", "redeem_gems", "reimbursement", "reimbursementstatus", "myprofile") // Add pages for inactive users if needed
    );

    // Fetch roles and associated pages dynamically from the database
    $roleAccessControl = array();

    // Add a default "User" role entry
    $roleAccessControl["User"] = array("");

    // Legacy db connection using pg_connect
    $servername = $_ENV["DB_HOST"];
    $username = $_ENV["DB_USER"];
    $password = $_ENV["DB_PASSWORD"];
    $dbname = $_ENV["DB_NAME"];
    $connection_string = "host=$servername user=$username password=$password dbname=$dbname";
    $con = pg_connect($connection_string);

    // SQL Query to fetch role names and associated pages
    $sql = "
        SELECT r.role_name, 
               COALESCE(array_agg(p.page_name), '{}') AS pages
        FROM roles r
        LEFT JOIN page_roles pr ON r.id = pr.role_id
        LEFT JOIN pages p ON pr.page_id = p.id
        WHERE pr.has_access = true
        GROUP BY r.role_name
    ";

    // Execute the query
    $result = pg_query($con, $sql); // Assuming $con is your PostgreSQL connection

    // Fetch the results and populate the $roleAccessControl array
    if ($result) {
        while ($row = pg_fetch_assoc($result)) {
            // Split the page string into an array, remove ".php" and add to the role access control
            $pages = explode(",", trim($row['pages'], "{}"));
            $roleAccessControl[$row['role_name']] = array_map(function ($page) {
                return preg_replace('/\.php$/', '', trim($page, '" ')); // Remove only the ".php" ending (rtrim also cut letters like p/h)
            }, $pages);
        }
    } else {
        return "Error fetching role access data.";
    }

    // // Debugging step: Print the final $roleAccessControl array to check how it looks
    // echo "<pre>"; // For better readability
    // print_r($roleAccessControl); // Print the array
    // echo "</pre>";

    // Check user status access control
    if ($filterstatus != 'Active' && !in_array($pageName, $statusAccessControl['Inactive'])) {
        return "Access Denied. Your account status is currently inactive. Please contact the administrator for assistance.";
    }

    // Check if page name is mentioned in role access control
    $pageNameExists = false;
    foreach ($roleAccessControl as $rolePages) {
        if (in_array($pageName, $rolePages)) {
            $pageNameExists = true;
            break;
        }
    }
    if (!$pageNameExists) {
        return "allow"; // No need to check further, access is allowed for all roles
    }

    // Check role access control for the current user's role
    if (($pageNameExists) && !in_array($pageName, $roleAccessControl[$role])) {
        return "Access Denied. You do not have permission to access this page.";
    }

    // If everything is fine, allow access
    return "allow";
}

function checkMaintenanceStatus($pageName)
{
    global $con; // Ensure the database connection is available

    // Query the active_maintenance table to check if the page is under maintenance
    $query = "SELECT is_under_maintenance FROM active_maintenance WHERE page_name = $1;";
    $result = pg_query_params($con, $query, [$pageName]);

    if ($result && pg_num_rows($result) > 0) {
        $row = pg_fetch_assoc($result);
        if ($row['is_under_maintenance'] === 't' && strpos($_SERVER['HTTP_HOST'], 'localhost') === false) {
            // Redirect to under_maintenance.php with the original page name as a query parameter
            header("Location: under_maintenance.php?page=" . urlencode($pageName));
            exit;
        }
    }
}
// Automatically check maintenance status for the current page
$currentPage = basename($_SERVER['PHP_SELF']); // Get the current page name
checkMaintenanceStatus($currentPage);

function checkHRMSValidation($associatenumber, $currentPage)
{
    global $con;

    // First check if the current page requires profile completion validation
    $query = "SELECT profile_check FROM pages WHERE page_name = $1";
    $result = pg_query_params($con, $query, [$currentPage]);

    $requiresValidation = false;
    if ($result && pg_num_rows($result) > 0) {
        $row = pg_fetch_assoc($result);
        $requiresValidation = ($row['profile_check'] === 't');
    }

    // Skip validation if not required for this page
    if (!$requiresValidation) {
        return;
    }

    $mandatoryFields = [
        'currentaddress',
        'permanentaddress',
        'religion',
        'caste',
        'father_name',
        'mother_name',
        'blood_group',
        'emergency_contact1',
        'contact_person1'
    ];

    $conditionalFields = [
        'workexperience',
        'eduq',
        'mjorsub',
        'phone',
        'email',
        'panno',
        'college_name',
        //'enrollment_number'
    ];

    $missingMandatory = [];
    $missingConditional = [];

    // Check mandatory fields
    foreach ($mandatoryFields as $field) {
        $query = "SELECT $field FROM rssimyaccount_members WHERE associatenumber = $1";
        $result = pg_query_params($con, $query, [$associatenumber]);
        if ($result && pg_num_rows($result) > 0) {
            $row = pg_fetch_assoc($result);
            if (empty($row[$field])) {
                $missingMandatory[] = $field;
            }
        }
    }

    // Check conditional fields
    foreach ($conditionalFields as $field) {
        $query = "SELECT $field FROM rssimyaccount_members WHERE associatenumber = $1";
        $result = pg_query_params($con, $query, [$associatenumber]);
        $isEmpty = false;

        if ($result && pg_num_rows($result) > 0) {
            $row = pg_fetch_assoc($result);
            $isEmpty = empty($row[$field]);
        }

        if ($isEmpty) {
            $query = "SELECT reviewer_status FROM hrms_workflow 
                     WHERE associatenumber = $1 AND fieldname = $2 
                     ORDER BY submission_timestamp DESC LIMIT 1";
            $result = pg_query_params($con, $query, [$associatenumber, $field]);

            $hasPending = false;
            if ($result && pg_num_rows($result) > 0) {
                $row = pg_fetch_assoc($result);
                $hasPending = ($row['reviewer_status'] === 'Pending');
            }

            if (!$hasPending) {
                $missingConditional[] = $field;
            }
        }
    }

    // If any fields are missing, show combined alert
    if (!empty($missingMandatory) || !empty($missingConditional)) {
        $allMissingFields = array_merge($missingMandatory, $missingConditional);
        $message = "Please update these fields: " . implode(", ", $allMissingFields);

        echo '<script type="text/javascript">
            alert(' . json_encode($message) . ');
            window.location.href = "hrms.php";
          </script>';
        exit();
    }
}

function isRoleActive($associatenumber, $current_role)
{
    global $con;

    if (empty($current_role)) {
        return [
            'is_active' => false,
            'has_active_roles' => false,
            'message' => 'No role assigned'
        ];
    }

    // Check if current role is still active
    $query = "
        SELECT COUNT(*) as count
        FROM associate_roles ar
        JOIN roles r ON r.id = ar.role_id
        WHERE ar.associatenumber = $1
          AND r.role_name = $2
          AND ar.effective_from <= CURRENT_DATE
          AND (ar.effective_to IS NULL OR ar.effective_to >= CURRENT_DATE)
    ";

    $result = pg_query_params($con, $query, [$associatenumber, $current_role]);

    if ($result && pg_num_rows($result) > 0) {
        $row = pg_fetch_assoc($result);
        $is_active = ($row['count'] > 0);

        return [
            'is_active' => $is_active,
            'message' => $is_active ? 'Role is active' : 'Role is no longer active'
        ];
    }

    return [
        'is_active' => false,
        'message' => 'Unable to verify role'
    ];
}

function getUserActiveRoles($associatenumber)
{
    global $con;

    $query = "
        SELECT r.id, r.role_name
        FROM associate_roles ar
        JOIN roles r ON r.id = ar.role_id
        WHERE ar.associatenumber = $1
          AND ar.effective_from <= CURRENT_DATE
          AND (ar.effective_to IS NULL OR ar.effective_to >= CURRENT_DATE)
        ORDER BY r.role_name ASC
    ";

    $result = pg_query_params($con, $query, [$associatenumber]);
    $active_roles = [];

    if ($result) {
        while ($row = pg_fetch_assoc($result)) {
            $active_roles[] = [
                'id' => $row['id'],
                'role_name' => $row['role_name']
            ];
        }
    }

    return $active_roles;
}

function checkAndRedirectRoleValidity()
{
    global $associatenumber, $role;
    
    if (!isset($associatenumber)) {
        return; // Nothing to check
    }
    
    // Get user's active roles
    $active_roles = getUserActiveRoles($associatenumber);
    
    if (empty($active_roles)) {
        // No active roles at all - show alert and redirect
        echo '<script type="text/javascript">';
        echo 'alert("Your account has no active roles assigned. Please contact support to assign a role.");';
        echo 'window.location.href = "logout.php";';
        echo '</script>';
        exit();
    } else {
        // User has active roles, check if current role is valid
        
        // If $role is null/empty, they need to select a role
        if (empty($role)) {
            header("Location: force_role_update.php");
            exit();
        }
        
        // Check if current role is active
        $role_check = isRoleActive($associatenumber, $role);
        
        if (!$role_check['is_active']) {
            // Current role is not active, but they have other active roles
            header("Location: force_role_update.php");
            exit();
        }
        
        // Role is valid, do nothing
    }
}

function validation()
{
    global $password_updated_by;
    global $password_updated_on;
    global $default_pass_updated_on;
    global $associatenumber; // added to check HRMS validation
    global $twofa_enabled; // added to check 2FA setup
    global $twofa_secret; // added to check 2FA setup
    global $absconding; // added to check absconding status
    global $role;
    // Check default password
    passwordCheck($password_updated_by, $password_updated_on, $default_pass_updated_on);
    checkTwoFA($twofa_enabled, $twofa_secret);
    checkAbsconding($absconding);

    // Check role validity (NEW ADDITION - add this line)
    checkAndRedirectRoleValidity();

    $checkPageAccessResult = checkPageAccess();
    if ($checkPageAccessResult != "allow") {
        echo '<script type="text/javascript">';
        echo 'alert("' . $checkPageAccessResult . '");';
        echo 'window.location.href = "home.php";';
        echo '</script>';
        exit; // Exit to prevent further execution
    }

    // Check HRMS validation if user is logged in
    if (isset($associatenumber)) {
        $currentPage = basename($_SERVER['PHP_SELF']);
        checkHRMSValidation($associatenumber, $currentPage);
    }
}
