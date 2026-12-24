<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include(__DIR__ . "/../image_functions.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

// The page itself is shared with health_portal.php – see includes/health_hub.php
$HUB_MODE = 'community';
include __DIR__ . '/includes/health_hub.php';
