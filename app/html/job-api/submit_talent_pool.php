<?php
// job-api/submit_talent_pool.php
require_once __DIR__ . "/../../bootstrap.php";

header('Content-Type: application/json');

try {
    // Required fields
    $name        = trim($_POST['name'] ?? '');
    $dob         = $_POST['dob'] ?? '';
    $contact     = trim($_POST['contact'] ?? '');
    $education   = $_POST['education'] ?? '';

    // Optional fields
    $email       = trim($_POST['email'] ?? '');
    $skills      = trim($_POST['skills'] ?? '');
    $preferences = trim($_POST['preferences'] ?? '');
    $address     = trim($_POST['address'] ?? '');

    // Validation
    foreach (['name' => $name, 'dob' => $dob, 'contact' => $contact, 'education' => $education] as $field => $val) {
        if ($val === '') {
            echo json_encode(['success' => false, 'message' => "Missing required field: $field"]);
            exit;
        }
    }

    if (!preg_match('/^\d{10}$/', $contact)) {
        echo json_encode(['success' => false, 'message' => 'Contact must be a 10-digit number']);
        exit;
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email format']);
        exit;
    }

    $dobDate = new DateTime($dob);
    $today   = new DateTime();
    $age     = $today->diff($dobDate)->y;
    if ($age < 18 || $age > 65) {
        echo json_encode(['success' => false, 'message' => 'Age must be between 18 and 65']);
        exit;
    }

    // ----------------------------------------------------------
    // Resume upload (optional) &ndash; same logic as submit_application.php
    // ----------------------------------------------------------
    $resume_drive_link = null;

    if (isset($_FILES['resume']) && $_FILES['resume']['error'] == UPLOAD_ERR_OK) {
        $uploadedFile = $_FILES['resume'];

        if ($uploadedFile['size'] > 5 * 1024 * 1024) {
            throw new Exception('Resume file size must be less than 5MB');
        }

        $original_name = basename($uploadedFile['name']);
        $file_type     = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
        if ($file_type !== 'pdf') {
            throw new Exception('Only PDF files are allowed for resume');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $uploadedFile['tmp_name']);
        finfo_close($finfo);
        if ($mime_type !== 'application/pdf') {
            throw new Exception('Invalid file type. Only PDF files are allowed.');
        }

        $resume_file_name = "resume_" . time() . "_" . substr($contact, -4) . "_" .
            preg_replace('/[^A-Za-z0-9_-]/', '_', strstr($original_name, '.', true) ?: $original_name);

        // Use the SAME Drive folder as job applications
        // (change this if you want a separate talent-pool folder)
        $drive_folder_id = '18uRvl5MibzbL2FBa9X9mmXqydsqbVQad';

        if (!function_exists('uploadeToDrive')) {
            include("../../util/drive.php");
        }

        $resume_drive_link = uploadeToDrive($uploadedFile, $drive_folder_id, $resume_file_name);
        if (!$resume_drive_link) {
            throw new Exception('Failed to upload resume to Google Drive. Please try again.');
        }
    } elseif (isset($_FILES['resume']) && $_FILES['resume']['error'] != UPLOAD_ERR_NO_FILE) {
        throw new Exception('Resume upload failed. Error: ' . $_FILES['resume']['error']);
    }
    // else: no file uploaded → $resume_drive_link stays null

    // ---------- Password ----------
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';
    $errors = [];
    if (strlen($password) < 8)         $errors[] = 'Password must be at least 8 characters.';
    if ($password !== $confirm)        $errors[] = 'Passwords do not match.';
    if ($errors) {
        echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    // ---------- Insert (unique index prevents duplicates at DB level) ----------
    $q = "INSERT INTO job_seeker_data
        (name, dob, email, contact, education, skills, preferences,
         address1, resume, password_hash, created_by, status, is_active, created_at)
      VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,'talent_pool','Active',TRUE,NOW())
      RETURNING id";

    $r = pg_query_params($con, $q, [
        $name,
        $dob,
        $email ?: null,
        $contact,
        $education,
        $skills,
        $preferences,
        $address,
        $resume_drive_link,
        $hash
    ]);

    if (!$r) {
        $db_error = pg_last_error($con);

        if (strpos($db_error, 'uniq_job_seeker_contact') !== false) {
            echo json_encode([
                'success'   => false,
                'duplicate' => true,
                'message'   => 'This phone number is already registered in our Talent Pool.'
            ]);
            exit;
        }

        throw new Exception($db_error);
    }

    $row = pg_fetch_assoc($r);

    if (!$row) {
        throw new Exception('Registration could not be completed. Please try again.');
    }

    echo json_encode([
        'success' => true,
        'id' => $row['id'],
        'resume_uploaded' => !empty($resume_drive_link)
    ]);
} catch (Exception $e) {
    error_log("Exception in submit_talent_pool.php: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
