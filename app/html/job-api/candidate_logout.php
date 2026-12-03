<?php
require_once __DIR__ . "/candidate_auth.php";
$_SESSION = []; session_destroy();
header('Location: candidate_login.php'); exit;