<?php
/* Change password. Also used by defaultpasswordreset.php (a password set by RSSI must be changed before anything else). */
require_once __DIR__ . '/includes/sp_core.php';
$forced = defined('SP_FORCED_PASSWORD');
sp_start(null, false);
$s = $SP['student'];
$mustChange = empty($s['password_updated_by']) || (!empty($s['default_pass_updated_on']) && (string)$s['password_updated_on'] < (string)$s['default_pass_updated_on']);
if ($forced && !$mustChange) {
    header('Location: home.php');
    exit;
}

$error = '';
$done = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $current = (string)($_POST['currentpass'] ?? '');
    $new = (string)($_POST['newpass'] ?? '');
    $confirm = (string)($_POST['confirmpass'] ?? '');
    $r = pg_query_params($con, "SELECT password FROM rssimyprofile_student WHERE student_id = $1", [$s['student_id']]);
    $row = $r ? pg_fetch_row($r) : false;
    if (!$row || !password_verify($current, (string)$row[0])) {
        $error = 'Your current password is not correct.';
    } elseif (($p = sp_password_problem($new, $confirm)) !== '') {
        $error = $p;
    } elseif (password_verify($new, (string)$row[0])) {
        $error = 'Please choose a password different from your current one.';
    } else {
        $u = pg_query_params($con, "UPDATE rssimyprofile_student SET password = $1, password_updated_by = $2, password_updated_on = NOW() WHERE student_id = $2",
            [password_hash($new, PASSWORD_DEFAULT), $s['student_id']]);
        $done = $u && pg_affected_rows($u) === 1;
        if (!$done) $error = 'Your password could not be changed. Please try again.';
    }
}
if ($done && $forced) {
    header('Location: home.php');
    exit;
}

if ($forced) $SP['student'] = null;   // no menu until the password is changed
sp_header('Change password', 'password');
?>
<div class="sp-title mb-3">
    <h1><?php echo $forced ? 'Set your own password' : 'Change password'; ?></h1>
    <p><?php echo $forced ? 'For your safety, please replace the password you were given with one only you know.' : 'Choose a new password for your account.'; ?></p>
</div>
<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-body pt-4">
                <?php if ($done): ?>
                    <div class="sp-note ok mb-3"><i class="bi bi-check-circle-fill ic"></i>
                        <div><h3>Password changed</h3><p>Use your new password next time you sign in.</p></div>
                    </div>
                <?php elseif ($error): ?>
                    <div class="alert alert-danger small py-2"><i class="bi bi-exclamation-circle"></i> <?php echo sp_e($error); ?></div>
                <?php endif; ?>
                <form method="post" class="row g-3" id="pwForm" autocomplete="off">
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="currentpass"><?php echo $forced ? 'Password you were given' : 'Current password'; ?></label>
                        <input type="password" class="form-control" id="currentpass" name="currentpass" autocomplete="current-password" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="newpass">New password</label>
                        <input type="password" class="form-control pw" id="newpass" name="newpass" autocomplete="new-password" minlength="8" required>
                        <div class="form-text">At least 8 characters, with letters and a number.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" for="confirmpass">New password again</label>
                        <input type="password" class="form-control pw" id="confirmpass" name="confirmpass" autocomplete="new-password" minlength="8" required>
                    </div>
                    <div class="col-12">
                        <div class="form-check"><input class="form-check-input" type="checkbox" id="showpw"><label class="form-check-label" for="showpw">Show passwords</label></div>
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i> <?php echo $forced ? 'Save and continue' : 'Change password'; ?></button>
                        <?php if ($forced): ?><a class="btn btn-outline-secondary" href="logout.php">Sign out</a><?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php
sp_footer('<script>document.getElementById("showpw").addEventListener("change", function () { document.querySelectorAll("#pwForm input[type=password], #pwForm input.pw, #currentpass").forEach(i => i.type = this.checked ? "text" : "password"); });
const c = document.getElementById("confirmpass"), n = document.getElementById("newpass");
const chk = () => c.setCustomValidity(c.value && c.value !== n.value ? "The two passwords do not match." : ""); c.addEventListener("input", chk); n.addEventListener("input", chk);</script>');
