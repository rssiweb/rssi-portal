<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/../../util/auth_guard.php";

/* Student sign-in: Student ID and password only (no two-step code). Failed attempts are limited by auth_guard. */
function sp_after_login($con): void
{
    $sid = (string)$_SESSION['sid'];
    $r = pg_query_params($con, "SELECT password_updated_by, password_updated_on, default_pass_updated_on FROM rssimyprofile_student WHERE student_id = $1", [$sid]);
    $u = $r ? pg_fetch_assoc($r) : null;
    if (!$u) {
        unset($_SESSION['sid']);
        return;
    }
    if (empty($u['password_updated_by']) || (!empty($u['default_pass_updated_on']) && (string)$u['password_updated_on'] < (string)$u['default_pass_updated_on'])) {
        header('Location: defaultpasswordreset.php');
        exit;
    }
    // back to the page the student wanted, if it is a student-portal page
    $to = (string)($_SESSION['login_redirect'] ?? '');
    unset($_SESSION['login_redirect'], $_SESSION['login_redirect_params']);
    $page = basename($to);
    header('Location: ' . ($page !== '' && preg_match('/^[a-z0-9_-]+\.php$/i', $page) && is_file(__DIR__ . '/' . $page) && $page !== 'index.php' ? $page : 'home.php'));
    exit;
}

if (!empty($_SESSION['sid'])) {
    sp_after_login($con);
}

$error = '';
$sidTyped = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['login'])) {
    $sidTyped = strtoupper(trim((string)($_POST['sid'] ?? '')));
    $password = (string)($_POST['pass'] ?? '');
    $blocked = $sidTyped !== '' ? ag_login_blocked($con, 'student:' . $sidTyped) : false;
    if ($blocked) {
        $error = is_string($blocked) ? $blocked : 'Too many attempts. Please try again later.';
    } else {
        $r = pg_query_params($con, "SELECT password FROM rssimyprofile_student WHERE student_id = $1", [$sidTyped]);
        $row = $r ? pg_fetch_row($r) : false;
        $hash = $row ? (string)$row[0] : '';
        if ($sidTyped !== '' && $hash !== '' && password_verify($password, $hash)) {
            ag_clear($con, 'student:' . $sidTyped, 'password');
            session_regenerate_id(true);
            $_SESSION['sid'] = $sidTyped;
            pg_query_params($con, "INSERT INTO userlog_member VALUES (DEFAULT, $1, $2, $3)", [$sidTyped, ag_ip() ?: ($_SERVER['REMOTE_ADDR'] ?? ''), date('Y-m-d H:i:s')]);
            sp_after_login($con);
        } else {
            if ($sidTyped !== '') ag_login_failed($con, 'student:' . $sidTyped);
            $error = 'The Student ID or password is not correct. Please try again.';
        }
    }
}
/* Forgot password: students with an email address get a one-time link by email (same links as staff create).
   The answer is the same whether or not the ID exists or has an email, so nobody can find out who has an account. */
$forgotSent = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['forgot'])) {
    require_once __DIR__ . "/../../util/student_portal.php";
    $fid = strtoupper(trim((string)($_POST['forgot_sid'] ?? '')));
    $forgotSent = true;
    $r = $fid !== '' ? pg_query_params($con, "SELECT student_id, studentname, emailaddress FROM rssimyprofile_student WHERE student_id = $1", [$fid]) : false;
    $st = $r ? pg_fetch_assoc($r) : null;
    $email = trim((string)($st['emailaddress'] ?? ''));
    if ($st && filter_var($email, FILTER_VALIDATE_EMAIL) && srl_ready($con)) {
        // at most one emailed link every 10 minutes per student
        $recent = pg_query_params($con, "SELECT 1 FROM student_reset_links WHERE student_id = $1 AND created_by = $2 AND created_on > NOW() - INTERVAL '10 minutes'", [$st['student_id'], SRL_SELF]);
        if (!$recent || pg_num_rows($recent) === 0) {
            $made = srl_create($con, $st['student_id'], SRL_SELF);
            if ($made) {
                try {
                    require_once __DIR__ . "/../../util/email.php";
                    sendEmail('student_password_reset', [
                        'studentname' => htmlspecialchars((string)$st['studentname'], ENT_QUOTES, 'UTF-8'),
                        'student_id' => htmlspecialchars((string)$st['student_id'], ENT_QUOTES, 'UTF-8'),
                        'link' => srl_base() . 'reset.php?t=' . $made[0],
                        'expires' => date('d M Y, g:i A', strtotime($made[1])),
                    ], $email, false);
                } catch (Throwable $e) {
                    error_log('[student forgot password] ' . $e->getMessage());
                }
            }
        }
    }
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Sign In - Phoenix Portal</title>
    <meta name="description" content="RSSI student portal: fees, exams, results, library and more.">
    <meta name="author" content="RSSI NGO">
    <meta property="og:title" content="Student Sign In - Phoenix Portal">
    <meta property="og:image" content="https://rssi.in/img/og_image.png">
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .credits { font-size: 13px; color: #6c757d; }
    </style>
</head>

<body>
    <main>
        <div class="container">
            <section class="section register min-vh-100 d-flex flex-column align-items-center justify-content-center py-4">
                <div class="container">
                    <div class="row justify-content-center">
                        <div class="col-lg-4 col-md-6 d-flex flex-column align-items-center justify-content-center">
                            <div class="container text-center py-4">
                                <div class="logo"><img src="../img/phoenix.png" alt="Phoenix Logo" width="40%"></div>
                            </div>
                            <div class="card mb-3 w-100">
                                <div class="card-body">
                                    <div class="pt-4 pb-2">
                                        <h5 class="card-title text-center pb-0 fs-4">Student Sign In</h5>
                                        <p class="text-center small">Enter your Student ID and password</p>
                                    </div>
                                    <?php if ($error): ?>
                                        <div class="alert alert-danger small py-2" role="alert"><i class="bi bi-exclamation-circle"></i> <?php echo $h($error); ?></div>
                                    <?php endif; ?>
                                    <form class="row g-3" method="post" action="index.php" id="loginForm">
                                        <div class="col-12">
                                            <label for="sid" class="form-label">Student ID</label>
                                            <div class="input-group">
                                                <span class="input-group-text"><i class="bi bi-person"></i></span>
                                                <input type="text" name="sid" id="sid" class="form-control" placeholder="Student ID" value="<?php echo $h($sidTyped); ?>" autocomplete="username" autocapitalize="characters" required <?php echo $sidTyped === '' ? 'autofocus' : ''; ?>>
                                            </div>
                                        </div>
                                        <div class="col-12">
                                            <label for="pass" class="form-label">Password</label>
                                            <input type="password" name="pass" class="form-control" id="pass" autocomplete="current-password" required <?php echo $sidTyped !== '' ? 'autofocus' : ''; ?>>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-check">
                                                <input type="checkbox" class="form-check-input" id="show-password">
                                                <label for="show-password" class="form-label">Show password</label>
                                            </div>
                                        </div>
                                        <div class="col-12">
                                            <input type="hidden" name="login" value="1"><button class="btn btn-primary w-100" type="submit" name="login" id="loginBtn">Sign in</button>
                                        </div>
                                        <div class="col-12">
                                            <p class="small mb-0">Forgot password? <a href="#" data-bs-toggle="modal" data-bs-target="#forgot">Click here</a></p>
                                        </div>
                                    </form>
                                </div>
                            </div>
                            <div class="credits">Designed by <a href="https://www.rssi.in/">rssi.in</a></div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </main>

    <div class="modal fade" id="forgot" tabindex="-1" aria-labelledby="forgotLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="forgotLabel">Forgot your password?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($forgotSent): ?>
                        <div class="alert alert-success small"><i class="bi bi-envelope-check"></i> If your account has an email address, we have sent a link to it. Check your inbox (and spam folder). The link works once, for 24 hours.</div>
                    <?php endif; ?>
                    <p class="mb-2"><b>Have an email address on your account?</b> Enter your Student ID and we will email you a link to set a new password.</p>
                    <form method="post" action="index.php" id="forgotForm" class="d-flex gap-2 mb-3">
                        <input type="hidden" name="forgot" value="1">
                        <input type="text" class="form-control" name="forgot_sid" placeholder="Student ID" autocapitalize="characters" required>
                        <button class="btn btn-primary text-nowrap" id="forgotBtn">Send link</button>
                    </form>
                    <p class="mb-0"><b>No email on your account?</b> Ask your centre in-charge or teacher for a link to set a new password.</p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script>
        if (window.history.replaceState) window.history.replaceState(null, null, window.location.href);
        document.getElementById('show-password').addEventListener('change', function() {
            document.getElementById('pass').type = this.checked ? 'text' : 'password';
        });
        // the button shows that it is working (useful on a slow connection)
        const busy = (formId, btnId, text) => document.getElementById(formId).addEventListener('submit', function (e) {
            if (e.defaultPrevented || !this.checkValidity()) return;
            const b = document.getElementById(btnId);
            setTimeout(() => { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> ' + text; }, 0);
        });
        busy('loginForm', 'loginBtn', 'Signing in…');
        busy('forgotForm', 'forgotBtn', 'Sending…');
        window.addEventListener('pageshow', () => { const b = document.getElementById('loginBtn'); b.disabled = false; b.textContent = 'Sign in'; });
        <?php if ($forgotSent): ?>new bootstrap.Modal(document.getElementById('forgot')).show();<?php endif; ?>
    </script>
</body>

</html>
