<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/candidate_auth.php";

$seeker = require_candidate();
$error = ''; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $cur = $_POST['current'] ?? '';
    $new = $_POST['new'] ?? '';
    $con2= $_POST['confirm'] ?? '';
    if (!password_verify($cur, $seeker['password_hash']))     $error = 'Current password wrong.';
    elseif (strlen($new) < 8)                                 $error = 'New password must be 8+ chars.';
    elseif ($new !== $con2)                                   $error = 'New passwords do not match.';
    else {
        pg_query_params($con,
            "UPDATE job_seeker_data SET password_hash=$1, updated_at=NOW() WHERE id=$2",
            [password_hash($new, PASSWORD_DEFAULT), $seeker['id']]);
        $success = 'Password updated.';
    }
}
?>
<!DOCTYPE html><html><head>
<meta charset="utf-8"><title>Change Password</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head><body class="bg-light">
<div class="container py-5" style="max-width:480px">
  <h3>Change Password</h3>
  <?php if ($error): ?><div class="alert alert-danger"><?=h($error)?></div><?php endif; ?>
  <?php if ($success): ?><div class="alert alert-success"><?=h($success)?></div><?php endif; ?>
  <form method="post" class="card card-body">
    <?= csrf_field() ?>
    <div class="mb-3"><label class="form-label">Current password</label>
      <input type="password" name="current" class="form-control" required></div>
    <div class="mb-3"><label class="form-label">New password</label>
      <input type="password" name="new" class="form-control" minlength="8" required></div>
    <div class="mb-3"><label class="form-label">Confirm new password</label>
      <input type="password" name="confirm" class="form-control" minlength="8" required></div>
    <button class="btn btn-primary w-100">Update</button>
    <a href="candidate_dashboard.php" class="btn btn-link">Back</a>
  </form>
</div></body></html>