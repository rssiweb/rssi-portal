<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/candidate_auth.php";
include("../../util/email.php");

$info = '';
$error = '';

$neutralMsg = 'If the mobile number is registered with an email, a reset link has been sent. Check your inbox and spam.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $phone = norm_phone($_POST['contact'] ?? '');

    if (!valid_phone($phone)) {
        $error = 'Enter a valid 10-digit mobile number.';
    } else {
        $r = pg_query_params(
            $con,
            "SELECT id, name, email FROM job_seeker_data
             WHERE contact=$1 AND is_active=TRUE LIMIT 1",
            [$phone]
        );
        $row = $r ? pg_fetch_assoc($r) : null;

        if ($row && !empty(trim($row['email'] ?? ''))) {
            // Has email -> create token and send a reset link
            $raw  = bin2hex(random_bytes(32));
            $hash = password_hash($raw, PASSWORD_DEFAULT);
            $exp  = date('Y-m-d H:i:s', time() + 1800);

            pg_query_params(
                $con,
                "INSERT INTO candidate_reset_tokens (seeker_id, token_hash, expires_at, created_by)
                 VALUES ($1,$2,$3,'self')",
                [$row['id'], $hash, $exp]
            );

            $link = reset_url($raw);

            try {
                $sent = sendEmail("candidate_reset_password", [
                    "name"     => $row['name'],
                    "link"     => $link,
                    "validity" => "30 minutes",
                ], trim($row['email']), true);

                if (!$sent) {
                    error_log("candidate reset email failed for seeker_id " . $row['id']);
                }
            } catch (Throwable $e) {
                error_log("candidate reset email error for seeker_id " . $row['id'] . ": " . $e->getMessage());
            }

            $info = $neutralMsg;
        } elseif ($row) {
            // No email on file -> tell user to contact support, and notify RSSI
            try {
                sendEmail("candidate_reset_no_email", [
                    "name"   => $row['name'],
                    "mobile" => $phone,
                ], 'info@rssi.in', true);
            } catch (Throwable $e) {
                error_log("candidate reset (no email) notify error for seeker_id " . $row['id'] . ": " . $e->getMessage());
            }

            $info = 'There is no email address associated with your profile. ' .
                'Please contact RSSI support: <a href="mailto:info@rssi.in">info@rssi.in</a> ' .
                'and they will help you reset your password.';
        } else {
            // Unknown number: same neutral message (no leak)
            $info = $neutralMsg;
        }
    }
}
?>
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>Forgot Password &ndash; RSSI Talent Pool</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>

<body class="bg-light">
    <div class="container py-5" style="max-width:520px">
        <h3 class="mb-4">Forgot Password</h3>
        <?php if ($info): ?><div class="alert alert-info"><?= $info /* already safe: contains <a> */ ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>
        <form method="post" class="card card-body">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label">Registered Mobile Number</label>
                <input name="contact" class="form-control" pattern="\d{10}" maxlength="10"
                    required inputmode="numeric">
                <div class="form-text">If your profile has an email, we'll send a reset link there.</div>
            </div>
            <button class="btn btn-primary w-100">Send Reset Link</button>
        </form>
        <a href="candidate_login.php" class="btn btn-link mt-3">Back to login</a>
    </div>
</body>

</html>