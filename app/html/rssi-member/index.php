<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
require_once __DIR__ . "/../../util/auth_guard.php";

/*
 * Member login: email + password, then a second step:
 *   - Google Authenticator code (2fa_verification.php) when it is set up, otherwise
 *   - a 6-digit code sent by email (this page).
 * Only after the second step is the person logged in ($_SESSION['aid'], with a new session id).
 * All queries are parameterised. Failed tries are limited per email (util/auth_guard.php).
 */
$date = date('Y-m-d H:i:s');
$login_failed_dialog = "";

function afterlogin($con, $date)
{
    $r = pg_query_params($con, "SELECT password_updated_by, password_updated_on, default_pass_updated_on FROM rssimyaccount_members WHERE email = $1", [$_SESSION['aid']]);
    $row = $r ? pg_fetch_row($r) : null;
    if ($row) passwordCheck($row[0], $row[1], $row[2]);
    header("Location: " . ag_redirect_after_login());
    exit;
}

if (isLoggedIn("aid")) {
    afterlogin($con, $date);
}

function generateOTP($length = 6)
{
    return str_pad((string)random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
}

/** Send a new email code. Returns true, or a message when sending is not allowed right now. */
function sendOTPEmail($con, $username)
{
    // at most one code every 30 seconds (the page shows the same countdown) and AG_LIMITS['otp_send'] per 15 minutes
    if (time() - (int)($_SESSION['ag_otp_sent_at'] ?? 0) < 30) return 'Please wait a few seconds before asking for a new code.';
    if (ag_blocked($con, $username, 'otp_send')) return 'Too many codes were sent. Please try again in ' . ag_wait_text() . '.';

    $otp = generateOTP();
    $r = pg_query_params($con, "UPDATE rssimyaccount_members SET otp_code = $1, otp_created_at = $2, otp_attempts = 0 WHERE email = $3 RETURNING fullname",
        [password_hash($otp, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $username]);
    $user = $r ? pg_fetch_assoc($r) : null;
    if (!$user) return false;
    ag_fail($con, $username, 'otp_send');   // counts sends
    $_SESSION['ag_otp_sent_at'] = time();

    sendEmail("otp_verification", [
        "name" => $user['fullname'],
        "email" => $username,
        "otp_code" => $otp,
        "valid_time" => "10 minutes",
    ], $username, false);
    return true;
}

function verifyOTP($con, $username, $entered_otp)
{
    if (ag_blocked($con, $username, 'email_otp')) return "max_attempts";
    $r = pg_query_params($con, "SELECT otp_code, otp_created_at, otp_attempts FROM rssimyaccount_members WHERE email = $1", [$username]);
    $user = $r ? pg_fetch_assoc($r) : null;
    if (!$user || empty($user['otp_code'])) return false;
    if ((int)$user['otp_attempts'] >= 5) return "max_attempts";
    if (time() - strtotime($user['otp_created_at']) > 600) return "expired";

    if (preg_match('/^\d{6}$/', (string)$entered_otp) && password_verify((string)$entered_otp, $user['otp_code'])) {
        pg_query_params($con, "UPDATE rssimyaccount_members SET otp_code = NULL, otp_created_at = NULL, otp_attempts = 0 WHERE email = $1", [$username]);
        ag_clear($con, $username, 'email_otp');
        return true;
    }
    pg_query_params($con, "UPDATE rssimyaccount_members SET otp_attempts = otp_attempts + 1 WHERE email = $1", [$username]);
    ag_fail($con, $username, 'email_otp');
    return false;
}

function checkLogin($con, $date)
{
    global $login_failed_dialog;
    $username = strtolower(trim((string)($_POST['aid'] ?? '')));
    $password = (string)($_POST['pass'] ?? '');
    $wrong = "Incorrect email or password.";   // same message whether or not the account exists

    if (!filter_var($username, FILTER_VALIDATE_EMAIL) || $password === '') {
        $login_failed_dialog = $wrong;
        return;
    }
    if (ag_blocked($con, $username, 'password')) {
        $login_failed_dialog = "Too many failed attempts. Please wait " . ag_wait_text() . " and try again, or reset your password.";
        return;
    }
    $ipKey = ag_ip() !== '' ? 'ip:' . ag_ip() : '';   // limit per network too (one password tried on many accounts)
    if ($ipKey !== '' && ag_blocked($con, $ipKey, 'password_ip')) {
        $login_failed_dialog = "Too many failed login attempts from your network. Please wait " . ag_wait_text() . " and try again.";
        return;
    }
    $result = pg_query_params($con, "SELECT password, absconding, twofa_enabled, twofa_secret FROM rssimyaccount_members WHERE email = $1", [$username]);
    if (!$result) {
        $login_failed_dialog = "Something went wrong. Please try again.";
        return;
    }
    $user = pg_fetch_assoc($result);
    // check a hash even when there is no account, so both take about the same time
    $hash = $user['password'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    if (!password_verify($password, (string)$hash) || !$user) {
        ag_fail($con, $username, 'password');
        if ($ipKey !== '') ag_fail($con, $ipKey, 'password_ip');
        $login_failed_dialog = $wrong;
        return;
    }
    if (!empty($user['absconding'])) {
        $login_failed_dialog = "Your account has been flagged as inactive. Please contact support.";
        return;
    }
    ag_clear($con, $username, 'password');

    // password is right: new session id, then the second step
    session_regenerate_id(true);
    $_SESSION['otp_verification_user'] = $username;
    unset($_SESSION['ag_otp_sent_at']);

    if ($user['twofa_enabled'] == 't' && !empty($user['twofa_secret'])) {
        header("Location: 2fa_verification.php");
        exit;
    }
    $sent = sendOTPEmail($con, $username);
    if ($sent === true) {
        header("Location: index.php?otp_verification=1");
        exit;
    }
    $login_failed_dialog = is_string($sent) ? $sent : "Failed to send the code. Please try again.";
}

$otpError = function ($result) {
    if ($result === "expired") return "The code has expired. Please ask for a new one.";
    if ($result === "max_attempts") return "Too many wrong codes. Please ask for a new code, or wait " . ag_wait_text() . ".";
    return "Invalid code. Please try again.";
};

// ---- email code, AJAX
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    if (isset($_POST['verify_otp_ajax']) && isset($_SESSION['otp_verification_user'])) {
        $username = $_SESSION['otp_verification_user'];
        $res = verifyOTP($con, $username, $_POST['otp_code'] ?? '');
        if ($res === true) {
            ag_login($con, $username);
            echo json_encode(['success' => true, 'redirect' => ag_redirect_after_login()]);
        } else {
            echo json_encode(['success' => false, 'error' => $otpError($res)]);
        }
        exit;
    }
    if (isset($_POST['resend_otp_ajax']) && isset($_SESSION['otp_verification_user'])) {
        $sent = sendOTPEmail($con, $_SESSION['otp_verification_user']);
        echo json_encode($sent === true
            ? ['success' => true, 'message' => 'A new code has been sent to your email.']
            : ['success' => false, 'error' => is_string($sent) ? $sent : 'Failed to send a new code. Please try again.']);
        exit;
    }
    if (isset($_POST['verify_otp_ajax']) || isset($_POST['resend_otp_ajax'])) {
        echo json_encode(['success' => false, 'error' => 'Your session has expired. Please log in again.']);
        exit;
    }
}

// ---- forms without JavaScript
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['login'])) {
        checkLogin($con, $date);
    } elseif (isset($_POST['verify_otp'])) {
        if (!isset($_SESSION['otp_verification_user'])) {
            header("Location: index.php");
            exit;
        }
        $username = $_SESSION['otp_verification_user'];
        $res = verifyOTP($con, $username, $_POST['otp_code'] ?? '');
        if ($res === true) {
            ag_login($con, $username);
            afterlogin($con, $date);
        }
        $_SESSION['otp_flash'] = $otpError($res);
        header("Location: index.php?otp_verification=1&error=1");
        exit;
    } elseif (isset($_POST['resend_otp'])) {
        if (!isset($_SESSION['otp_verification_user'])) {
            header("Location: index.php");
            exit;
        }
        $sent = sendOTPEmail($con, $_SESSION['otp_verification_user']);
        if ($sent === true) {
            header("Location: index.php?otp_verification=1&resent=1");
            exit;
        }
        $_SESSION['otp_flash'] = is_string($sent) ? $sent : "Failed to send a new code. Please try again.";
        header("Location: index.php?otp_verification=1&error=1");
        exit;
    }
}
if (isset($_GET['error']) && !empty($_SESSION['otp_flash'])) {
    $login_failed_dialog = $_SESSION['otp_flash'];
}
unset($_SESSION['otp_flash']);
// the code page only makes sense right after the password step
if (isset($_GET['otp_verification']) && !isset($_SESSION['otp_verification_user'])) {
    header("Location: index.php");
    exit;
}
?>
<?php
// Check if the form is submitted with the correct identifier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_identifier']) && $_POST['form_identifier'] === 'forgot_password_form') {
    $email = $_POST['reset_username'];

    // Validate email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo "<script>alert('Invalid email address.');</script>";
        exit;
    }

    // Check if the email exists in the database
    try {
        // Query to check if the email exists and fetch the user's name
        $query = "SELECT fullname FROM rssimyaccount_members WHERE email = $1";
        $stmt = pg_prepare($con, "check_email", $query);
        $result = pg_execute($con, "check_email", array($email));

        if (pg_num_rows($result) > 0) {
            // Fetch the user's name
            $row = pg_fetch_assoc($result);
            $name = $row['fullname'];
            $reset_auth_code_timestamp = date('Y-m-d H:i:s');

            // Generate a 20-character random alphanumeric string
            $reset_auth_code = bin2hex(random_bytes(10)); // 10 bytes = 20 hexadecimal characters

            // Update the reset_auth_code column in the database
            $update_query = "UPDATE rssimyaccount_members SET reset_auth_code = $1, reset_auth_code_timestamp=$3 WHERE email = $2";
            $update_stmt = pg_prepare($con, "update_reset_auth_code", $update_query);
            $update_result = pg_execute($con, "update_reset_auth_code", array($reset_auth_code, $email, $reset_auth_code_timestamp));

            // Check if the update was successful
            if ($update_result && pg_affected_rows($update_result) > 0) {
                // Prepare email data
                $email_data = [
                    "name" => $name, // User's name fetched from the database
                    "reset_auth_code" => $reset_auth_code, // Generated reset auth code
                    "now" => date("d/m/Y g:i a", strtotime($reset_auth_code_timestamp)), // Format the future date, // Current date and time
                ];

                // Send email
                if (!empty($email)) {
                    sendEmail("forgot_pass_link", $email_data, $email, false);
                }

                echo "<script>alert('A password reset link has been sent to your email address. Please check your inbox.');</script>";
            } else {
                echo "<script>alert('Failed to update the reset auth code. Please try again.');</script>";
            }
        } else {
            echo "<script>alert('No account found with this email address. Please enter a valid username.');</script>";
        }
    } catch (Exception $e) {
        echo "<script>alert('Database error: " . addslashes($e->getMessage()) . "');</script>";
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Account - Phoenix Portal</title>
    <meta name="description" content="Phoenix Portal dashboard and internal management system.">
    <meta name="author" content="RSSI NGO">
    <meta name="robots" content="index, follow">
    <!-- Open Graph -->
    <meta property="og:title" content="My Account - Phoenix Portal">
    <meta property="og:description" content="Phoenix Portal dashboard and internal management system.">
    <meta property="og:image" content="https://rssi.in/img/og_image.png">
    <meta property="og:url" content="https://login.rssi.in/rssi-member/index.php">
    <meta property="og:type" content="website">
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        @media (max-width: 767px) {
            .logo {
                display: flex;
                flex-direction: column;
                align-items: center;
            }

            .logo span {
                margin: 5px 0;
            }
        }

        .by-line {
            background-color: #CE1212;
            padding: 1px 5px;
            border-radius: 0px;
            font-size: small !important;
            color: white !important;
            margin-left: 10%;
        }

        .otp-input {
            letter-spacing: 10px;
            font-size: 1.5rem;
            text-align: center;
            font-weight: bold;
        }

        .resend-btn {
            background: none;
            border: none;
            color: #0d6efd;
            text-decoration: underline;
            padding: 0;
            cursor: pointer;
        }

        .resend-btn:hover {
            color: #0a58ca;
        }

        .resend-btn:disabled {
            color: #6c757d;
            cursor: not-allowed;
        }

        .verify-btn {
            position: relative;
        }

        .btn-loading .btn-text {
            visibility: hidden;
        }

        .btn-loading::after {
            content: "";
            position: absolute;
            width: 20px;
            height: 20px;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            margin: auto;
            border: 3px solid transparent;
            border-top-color: #ffffff;
            border-radius: 50%;
            animation: button-loading-spinner 1s ease infinite;
        }

        @keyframes button-loading-spinner {
            from {
                transform: rotate(0turn);
            }

            to {
                transform: rotate(1turn);
            }
        }
    </style>
</head>

<body>
    <?php include 'banner.php'; ?>
    <main>
        <div class="container">
            <section class="section register min-vh-100 d-flex flex-column align-items-center justify-content-center py-4">
                <div class="container">
                    <div class="row justify-content-center">
                        <div class="col-lg-4 col-md-6 d-flex flex-column align-items-center justify-content-center">
                            <div class="container text-center py-4">
                                <div class="logo">
                                    <img src="../img/phoenix.png" alt="Phoenix Logo" width="40%">
                                </div>
                            </div>

                            <?php if (isset($_GET['otp_verification'])): ?>
                                <!-- OTP Verification Form -->
                                <div class="card mb-3">
                                    <div class="card-body">
                                        <div class="pt-4 pb-2">
                                            <h5 class="card-title text-center pb-0 fs-4">Two-Factor Authentication</h5>
                                            <p class="text-center small">Enter the OTP sent to your email</p>
                                            <?php if (isset($_GET['resent'])): ?>
                                                <div class="alert alert-success" role="alert">
                                                    New OTP has been sent to your email.
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <form class="row g-3 needs-validation" role="form" method="post" name="otp_verification" action="index.php" id="otpForm">
                                            <div class="col-12">
                                                <label for="otp_code" class="form-label">OTP Code</label>
                                                <input type="text" name="otp_code" class="form-control otp-input" id="otp_code" maxlength="6" required placeholder="000000">
                                                <div class="form-text">Check your email for the 6-digit code</div>
                                            </div>
                                            <div class="col-12">
                                                <button class="btn btn-primary w-100 verify-btn" type="submit" name="verify_otp" id="verifyBtn">
                                                    <span class="btn-text">Verify OTP</span>
                                                </button>
                                            </div>
                                            <div class="col-12 text-center">
                                                <p class="small mb-0">Didn't receive the code?
                                                    <button type="button" name="resend_otp" class="resend-btn" id="resendBtn">Resend OTP</button>
                                                    <span id="countdown" class="text-muted small"></span>
                                                </p>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            <?php else: ?>
                                <!-- Regular Login Form -->
                                <div class="card mb-3">
                                    <div class="card-body">
                                        <div class="pt-4 pb-2">
                                            <h5 class="card-title text-center pb-0 fs-4">Login to Your Account</h5>
                                            <p class="text-center small">Enter your username & password to login</p>
                                        </div>
                                        <form class="row g-3 needs-validation" role="form" method="post" name="login" action="index.php">
                                            <div class="col-12">
                                                <label for="yourUsername" class="form-label">Username</label>
                                                <div class="input-group has-validation">
                                                    <span class="input-group-text"><i class="bi bi-person"></i></span>
                                                    <input type="email" name="aid" class="form-control" placeholder="Username" required>
                                                    <div class="invalid-feedback">Please enter your username.</div>
                                                </div>
                                            </div>
                                            <div class="col-12">
                                                <label for="pass" class="form-label">Password</label>
                                                <input type="password" name="pass" class="form-control" id="pass" required>
                                                <div class="invalid-feedback">Please enter your password!</div>
                                            </div>
                                            <div class="col-12">
                                                <div class="form-check">
                                                    <input type="checkbox" class="form-check-input" id="show-password">
                                                    <label for="show-password" class="form-label">Show password</label>
                                                </div>
                                            </div>
                                            <div class="col-12">
                                                <input type="hidden" name="login" value="1"><button class="btn btn-primary w-100" type="submit" name="login" id="loginBtn">Login</button>
                                            </div>
                                            <div class="col-12">
                                                <p class="small mb-0">Forgot password? <a href="#" data-bs-toggle="modal" data-bs-target="#popup">Click here</a></p>
                                            </div>
                                        </form>
                                    </div>
                                    <script>
                                        if (window.history.replaceState) {
                                            window.history.replaceState(null, null, window.location.href);
                                        }
                                        document.addEventListener("DOMContentLoaded", function() {
                                            var password = document.querySelector("#pass");
                                            var toggle = document.querySelector("#show-password");
                                            toggle.addEventListener("click", function() {
                                                password.type = this.checked ? "text" : "password";
                                            });
                                        });
                                    </script>
                                </div>
                            <?php endif; ?>

                            <div class="credits">
                                Designed by <a href="https://www.rssi.in/">rssi.in</a>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </main>

    <?php if (!empty($login_failed_dialog) && !isset($_GET['otp_verification'])) { ?>
        <div class="modal" tabindex="-1" role="dialog" id="errorModal">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Error: Login Failed</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p><?php echo htmlspecialchars($login_failed_dialog, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>
            </div>
        </div>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                var myModal = new bootstrap.Modal(document.getElementById('errorModal'));
                myModal.show();
            });
        </script>
    <?php } ?>
    <div class="modal fade" id="popup" tabindex="-1" aria-labelledby="popupLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <!-- Modal Header -->
                <div class="modal-header">
                    <h5 class="modal-title" id="popupLabel">Forgot password?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <!-- Modal Body -->
                <div class="modal-body">
                    <!-- Form with ID and correct action -->
                    <form id="forgot-password-form" action="#" method="POST" onsubmit="showSpinner()">
                        <!-- Email Input -->
                        <div class="mb-3">
                            <label for="reset_username" class="form-label">Email Address</label>
                            <input type="email" class="form-control" id="reset_username" name="reset_username" placeholder="Enter your email address" required>
                            <div class="form-text help-text">
                                Please enter the email address associated with your account. We will send you a link to reset your password.
                            </div>
                        </div>

                        <!-- Hidden Form Identifier -->
                        <input type="hidden" name="form_identifier" value="forgot_password_form">
                    </form>
                </div>

                <!-- Modal Footer -->
                <div class="modal-footer">
                    <!-- Close Button -->
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <!-- Send Email Button with Spinner -->
                    <button type="submit" class="btn btn-primary" id="send-email-button" form="forgot-password-form">
                        <span id="button-text">Send Email</span>
                        <span id="spinner" class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="display: none;"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        function showSpinner() {
            // Disable the submit button to prevent multiple submissions
            const submitButton = document.getElementById('send-email-button');
            submitButton.disabled = true;

            // Show the spinner
            const spinner = document.getElementById('spinner');
            spinner.style.display = 'inline-block';

            // Change the button text (optional)
            const buttonText = document.getElementById('button-text');
            buttonText.textContent = 'Sending...';
        }

        // OTP Verification Handling
        document.addEventListener("DOMContentLoaded", function() {
            const otpInput = document.getElementById('otp_code');
            const verifyBtn = document.getElementById('verifyBtn');
            const resendBtn = document.getElementById('resendBtn');
            const countdownEl = document.getElementById('countdown');
            const otpForm = document.getElementById('otpForm');

            <?php if (isset($_GET['error'])): ?>
                // Show error alert if OTP verification failed
                alert(<?php echo json_encode($login_failed_dialog ?: 'Invalid code. Please try again.'); ?>);
            <?php endif; ?>

            if (otpInput) {
                otpInput.focus();

                // Auto-submit when 6 digits are entered
                otpInput.addEventListener('input', function() {
                    if (this.value.length === 6) {
                        startVerification();
                    }
                });
            }

            if (verifyBtn) {
                verifyBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    startVerification();
                });
            }

            function startVerification() {
                const otpValue = otpInput.value.trim();

                if (otpValue.length !== 6) {
                    alert('Please enter a valid 6-digit OTP code.');
                    otpInput.focus();
                    return;
                }

                // Disable inputs and show loading state
                otpInput.disabled = true;
                verifyBtn.disabled = true;
                verifyBtn.classList.add('btn-loading');

                // Submit the form via AJAX
                const formData = new FormData();
                formData.append('verify_otp_ajax', '1');
                formData.append('otp_code', otpValue);

                fetch('index.php', {
                        method: 'POST',
                        body: formData,
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            // Redirect on success
                            window.location.href = data.redirect;
                        } else {
                            // Show error message
                            alert(data.error);

                            // Re-enable inputs
                            otpInput.value = '';
                            otpInput.disabled = false;
                            verifyBtn.disabled = false;
                            verifyBtn.classList.remove('btn-loading');
                            otpInput.focus();
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('An error occurred during verification. Please try again.');

                        // Re-enable inputs
                        otpInput.disabled = false;
                        verifyBtn.disabled = false;
                        verifyBtn.classList.remove('btn-loading');
                    });
            }

            // Resend OTP countdown timer
            if (resendBtn && countdownEl) {
                let countdown = 30;
                resendBtn.disabled = true;

                const countdownInterval = setInterval(() => {
                    countdownEl.textContent = ` (${countdown}s)`;
                    countdown--;

                    if (countdown < 0) {
                        clearInterval(countdownInterval);
                        resendBtn.disabled = false;
                        countdownEl.textContent = '';
                    }
                }, 1000);

                resendBtn.addEventListener('click', function(e) {
                    e.preventDefault();

                    // Disable resend button during request
                    resendBtn.disabled = true;
                    countdownEl.textContent = ' (Sending...)';

                    // Create a form for resend request
                    const formData = new FormData();
                    formData.append('resend_otp_ajax', '1');

                    fetch('index.php', {
                            method: 'POST',
                            body: formData,
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                alert(data.message);

                                // Reset countdown
                                countdown = 30;
                                resendBtn.disabled = true;

                                const newCountdownInterval = setInterval(() => {
                                    countdownEl.textContent = ` (${countdown}s)`;
                                    countdown--;

                                    if (countdown < 0) {
                                        clearInterval(newCountdownInterval);
                                        resendBtn.disabled = false;
                                        countdownEl.textContent = '';
                                    }
                                }, 1000);
                            } else {
                                alert(data.error);
                                resendBtn.disabled = false;
                                countdownEl.textContent = '';
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            alert('An error occurred. Please try again.');
                            resendBtn.disabled = false;
                            countdownEl.textContent = '';
                        });
                });
            }
        });
    </script>
    <script>
        // Sign-in: once the form is sent, the button shows that it is working (useful on a slow connection)
        (function () {
            const form = document.querySelector('form[name="login"]'), btn = document.getElementById('loginBtn');
            if (!form || !btn) return;
            form.addEventListener('submit', function (e) {
                if (e.defaultPrevented || !form.checkValidity()) return;
                setTimeout(function () {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Signing in…';
                }, 0);
            });
            // coming back with the browser's Back button: make the button usable again
            window.addEventListener('pageshow', function () { btn.disabled = false; btn.textContent = 'Login'; });
        })();
    </script>
</body>

</html>