<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/candidate_auth.php";

$error = '';
$flash = take_flash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone = norm_phone($_POST['contact'] ?? '');
    $pass  = $_POST['password'] ?? '';

    if (!valid_phone($phone) || $pass === '') {
        $error = 'Enter your mobile number and password.';
    } else {
        $r = pg_query_params(
            $con,
            "SELECT id, password_hash FROM job_seeker_data
             WHERE contact=$1 AND is_active=TRUE LIMIT 1",
            [$phone]
        );
        $row = $r ? pg_fetch_assoc($r) : null;

        if (!$row || empty($row['password_hash']) || !password_verify($pass, $row['password_hash'])) {
            $error = 'Invalid mobile number or password.';
        } else {
            session_regenerate_id(true);
            $_SESSION['candidate_id'] = (int)$row['id'];
            header('Location: candidate_dashboard.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Login &ndash; RSSI Talent Pool</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light">
    <div class="container py-5" style="max-width:480px">
        <h3 class="mb-4">Candidate Login</h3>
        <?php if ($flash): ?><div class="alert alert-<?= h($flash['t']) ?>"><?= h($flash['m']) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>
        <form method="post" class="card card-body">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label">Mobile Number</label>
                <input name="contact" class="form-control" pattern="\d{10}" maxlength="10"
                    required inputmode="numeric">
            </div>
            <div class="mb-3">
                <label class="form-label">Password</label>
                <input type="password" name="password" class="form-control" required autocomplete="current-password">
            </div>
            <button class="btn btn-primary w-100">Log in</button>
            <div class="text-center mt-3 small">
                <a href="candidate_forgot_password.php">Forgot password?</a>
            </div>
        </form>
    </div>
</body>

</html>