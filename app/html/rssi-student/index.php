<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
require_once __DIR__ . "/../../util/auth_guard.php";

$date = date('Y-m-d H:i:s');
$login_failed_dialog = false;

function afterlogin($con, $date)
{
    $student_id = $_SESSION['sid'];

    $result = pg_query_params($con, "select * from rssimyprofile_student WHERE student_id = $1", [$student_id]);

    $row = pg_fetch_row($result);
    $password_updated_by = $row[47];
    $password_updated_on = $row[48];
    $default_pass_updated_by = $row[52];
    $default_pass_updated_on = $row[53];

    pg_query_params($con, "INSERT INTO userlog_member VALUES (DEFAULT, $1, $2, $3)", [$student_id, ag_ip() ?: ($_SERVER['REMOTE_ADDR'] ?? ''), $date]);

    if ($password_updated_by == null || $password_updated_on < $default_pass_updated_on) {
        echo '<script type="text/javascript">';
        echo 'window.location.href = "defaultpasswordreset.php";';
        echo '</script>';
    }

    if (isset($_SESSION["login_redirect"])) {
        $params = "";
        if (isset($_SESSION["login_redirect_params"])) {
            foreach ($_SESSION["login_redirect_params"] as $key => $value) {
                $params = $params . "$key=$value&";
            }
            unset($_SESSION["login_redirect_params"]);
        }
        header("Location: " . $_SESSION["login_redirect"] . '?' . $params);
        unset($_SESSION["login_redirect"]);
    } else {
        header("Location: home.php");
    }
}

if (isLoggedIn("sid")) {
    afterlogin($con, $date);
    exit;
}

function checkLogin($con, $date)
{
    global $login_failed_dialog;
    $student_id = strtoupper(trim((string)($_POST['sid'] ?? '')));
    $password = (string)($_POST['pass'] ?? '');

    $blocked = ag_login_blocked($con, 'student:' . $student_id);
    if ($blocked) {
        $login_failed_dialog = $blocked;
        return;
    }

    $result = pg_query_params($con, "select password from rssimyprofile_student WHERE student_id = $1", [$student_id]);
    $user = $result ? pg_fetch_row($result) : false;
    $existingHashFromDb = $user ? (string)$user[0] : '';

    if ($existingHashFromDb !== '' && password_verify($password, $existingHashFromDb)) {
        ag_clear($con, 'student:' . $student_id, 'password');
        session_regenerate_id(true);
        $_SESSION['sid'] = $student_id;
        afterlogin($con, $date);
    } else {
        ag_login_failed($con, 'student:' . $student_id);
        $login_failed_dialog = true;
    }
}

if ($_POST) {
    if (isset($_POST['login'])) {
        checkLogin($con, $date);
    }
}
?>

<html>
<head lang="en">
    <meta name="description" content="">
    <meta name="author" content="">
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=Edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@3.3.7/dist/css/bootstrap.min.css" integrity="sha384-BVYiiSIFeK1dGmJRAkycuHAHRg32OmUcww7on3RYdg4Va+PmSTsz/K68vbdEjh4u" crossorigin="anonymous">
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <title>My Account</title>
    <script src="//cdnjs.cloudflare.com/ajax/libs/jquery/3.2.1/jquery.min.js"></script>
    <script src="https://kit.fontawesome.com/58c4cdb942.js" crossorigin="anonymous"></script>

    <link rel="stylesheet" href="/css/style.css">
    <link rel="stylesheet" href="/css/addstyle.css">
    <style>
        label {
            display: block;
            padding-left: 15px;
            text-indent: -15px;
        }

        .checkbox {
            padding: 0;
            margin: 0;
            vertical-align: bottom;
            position: relative;
            top: 0px;
            overflow: hidden;
        }

        .btn:focus,
        .button:focus,
        [type="submit"]:focus {
            outline: none !important;
        }
    </style>
</head>

<body>
    <div class="page-topbar">
        <div class="logo-area"> </div>
    </div>
    <div class="container">
        <div class="row">
            <div class="col-md-4 col-md-offset-4">
                <div class="login-panel panel panel-default">
                    <div class="panel-heading">
                        <b>Phoenix</b>
                    </div>
                    <div class="panel-body">
                        <form role="form" method="post" name="login" action="index.php">
                            <fieldset>
                                <div class="form-group">
                                    <input class="form-control" placeholder="Student ID" name="sid" type="text" autofocus required>
                                </div>
                                <div class="form-group">
                                    <input class="form-control" placeholder="Password" name="pass" id="pass" type="password" required>
                                    <label for="show-password" class="field__toggle" style="margin-top: 5px;font-weight: unset;">
                                        <input type="checkbox" class="checkbox" id="show-password" class="field__toggle-input" style="display: inline-block;" />&nbsp;Show
                                        password
                                    </label>
                                </div>
                                <input style="font-family:'Google Sans'; float: right;" class="btn btn-primary btn-block" type="submit" value="Sign in" name="login">
                                <br><br>
                                <p style="text-align: right;"><a id="myBtn" href="javascript:void(0)">Forgot password?</a></p>
                            </fieldset>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        if (window.history.replaceState) {
            window.history.replaceState(null, null, window.location.href);
        }
        var password = document.querySelector("#pass");
        var toggle = document.querySelector("#show-password");
        toggle.addEventListener("click", function() {
            password.type = toggle.checked ? "text" : "password";
        });
    </script>

    <?php if ($login_failed_dialog) { ?>
        <div class="container">
            <div class="row">
                <div class="col-md-4 col-md-offset-4" style="text-align: center;">
                    <span style="color:red"><?php echo is_string($login_failed_dialog) ? htmlspecialchars($login_failed_dialog) : 'Error: Login failed. Please enter valid credentials.'; ?></span>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php include("../../util/footer.php"); ?>
</body>
</html>