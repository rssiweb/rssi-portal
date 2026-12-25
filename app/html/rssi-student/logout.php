<?php
require_once __DIR__ . "/../../bootstrap.php";   // opens the student portal session (rssi-student-session)
unset($_SESSION['sid']);
$_SESSION = [];
session_destroy();
header("Location: index.php");
exit;
