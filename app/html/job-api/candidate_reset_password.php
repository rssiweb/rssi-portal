<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/candidate_auth.php";

$raw = $_GET['token'] ?? $_POST['token'] ?? '';
$validRow = null;
$error = '';

// Find a matching unused/unexpired token (hash is bcrypt; must loop)
if ($raw !== '') {
    $now = date('Y-m-d H:i:s');
    $q = pg_query_params($con,
        "SELECT id, seeker_id, token_hash FROM candidate_reset_tokens
         WHERE used_at IS NULL AND expires_at > $1
         ORDER BY id DESC", [$now]);
    while ($row = pg_fetch_assoc($q)) {
        if (password_verify($raw, $row['token_hash'])) { $validRow = $row; break; }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$validRow) {
        $error = 'This link is invalid, expired, or already used.';
    } else {
        $new = $_POST['password'] ?? '';
        $con2= $_POST['confirm'] ?? '';
        if (strlen($new) < 8)  $error = 'Password must be 8+ characters.';
        elseif ($new !== $con2) $error = 'Passwords do not match.';
        else {
            pg_query($con, "BEGIN");
            pg_query_params($con,
                "UPDATE job_seeker_data SET password_hash=$1, updated_at=NOW() WHERE id=$2",
                [password_hash($new, PASSWORD_DEFAULT), $validRow['seeker_id']]);
            pg_query_params($con,
                "UPDATE candidate_reset_tokens SET used_at=NOW() WHERE id=$1",
                [$validRow['id']]);
            pg_query($con, "COMMIT");
            flash('success', 'Password updated. Please log in.');
            header('Location: candidate_login.php'); exit;
        }
    }
}
?>
<!DOCTYPE html><html><head>
<meta charset="utf-8"><title>Reset Password &ndash; RSSI Talent Pool</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head><body class="bg-light">
<div class="container py-5" style="max-width:480px">
  <h3 class="mb-3">Set New Password</h3>
  <?php if ($error): ?><div class="alert alert-danger"><?=h($error)?></div><?php endif; ?>
  <?php if ($validRow): ?>
    <form method="post" class="card card-body">
      <?= csrf_field() ?>
      <input type="hidden" name="token" value="<?=h($raw)?>">
      <div class="mb-3"><label class="form-label">New Password</label>
        <input type="password" name="password" class="form-control" minlength="8" required></div>
      <div class="mb-3"><label class="form-label">Confirm Password</label>
        <input type="password" name="confirm" class="form-control" minlength="8" required></div>
      <button class="btn btn-primary w-100">Update Password</button>
    </form>
  <?php else: ?>
    <div class="alert alert-warning">
      This reset link is invalid or has expired.
      <a href="candidate_forgot_password.php">Request a new link</a> or
      contact <a href="mailto:info@rssi.in">info@rssi.in</a>.
    </div>
  <?php endif; ?>
</div></body></html>