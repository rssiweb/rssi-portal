<?php
/* Set a new password from a one-time link created by RSSI staff (rssi-member/student_password_links.php). */
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/../../util/student_portal.php";
require_once __DIR__ . "/../../util/auth_guard.php";

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$link = srl_find($con, $token);
$error = '';
$done = false;
if ($link && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $new = (string)($_POST['newpass'] ?? '');
    $confirm = (string)($_POST['confirmpass'] ?? '');
    if (($p = sp_password_problem($new, $confirm)) !== '') {
        $error = $p;
    } elseif (srl_use($con, $link, $new, ag_ip() ?: ($_SERVER['REMOTE_ADDR'] ?? ''))) {
        $done = true;
        ag_clear($con, 'student:' . strtoupper($link['student_id']), 'password');   // a fresh start after earlier wrong attempts
        unset($_SESSION['sid']);
    } else {
        $error = 'This link can no longer be used. Please ask for a new one.';
    }
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Set a new password - Phoenix Portal</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
</head>

<body>
    <main>
        <div class="container">
            <section class="section register min-vh-100 d-flex flex-column align-items-center justify-content-center py-4">
                <div class="col-lg-4 col-md-6 w-100" style="max-width:420px">
                    <div class="text-center py-4"><img src="../img/phoenix.png" alt="Phoenix Logo" width="40%"></div>
                    <div class="card mb-3">
                        <div class="card-body">
                            <div class="pt-4 pb-2 text-center">
                                <h5 class="card-title pb-0 fs-4">Set a new password</h5>
                            </div>
                            <?php if ($done): ?>
                                <div class="alert alert-success"><i class="bi bi-check-circle"></i> Your password has been changed. You can now sign in with it.</div>
                                <a class="btn btn-primary w-100" href="index.php">Go to sign in</a>
                            <?php elseif (!$link): ?>
                                <div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> This link is not valid. It may have been used already, replaced by a newer link, or it has expired (links work for <?php echo SRL_HOURS; ?> hours).</div>
                                <p class="small mb-3">Please ask your centre in-charge for a new link.</p>
                                <a class="btn btn-outline-primary w-100" href="index.php">Go to sign in</a>
                            <?php else: ?>
                                <p class="text-center small">For <b><?php echo $h($link['studentname']); ?></b> (<?php echo $h($link['student_id']); ?>)</p>
                                <?php if ($error): ?><div class="alert alert-danger small py-2"><?php echo $h($error); ?></div><?php endif; ?>
                                <form method="post" class="row g-3" id="pwForm" autocomplete="off">
                                    <input type="hidden" name="t" value="<?php echo $h($token); ?>">
                                    <div class="col-12">
                                        <label class="form-label" for="newpass">New password</label>
                                        <input type="password" class="form-control" id="newpass" name="newpass" autocomplete="new-password" minlength="8" required autofocus>
                                        <div class="form-text">At least 8 characters, with letters and a number.</div>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="confirmpass">New password again</label>
                                        <input type="password" class="form-control" id="confirmpass" name="confirmpass" autocomplete="new-password" minlength="8" required>
                                    </div>
                                    <div class="col-12">
                                        <div class="form-check"><input class="form-check-input" type="checkbox" id="showpw"><label class="form-check-label" for="showpw">Show passwords</label></div>
                                    </div>
                                    <div class="col-12"><button class="btn btn-primary w-100" type="submit">Save new password</button></div>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </main>
    <script>
        const sp = document.getElementById('showpw');
        if (sp) {
            const n = document.getElementById('newpass'), c = document.getElementById('confirmpass');
            sp.addEventListener('change', () => { n.type = c.type = sp.checked ? 'text' : 'password'; });
            const chk = () => c.setCustomValidity(c.value && c.value !== n.value ? 'The two passwords do not match.' : '');
            c.addEventListener('input', chk); n.addEventListener('input', chk);
        }
    </script>
</body>

</html>
