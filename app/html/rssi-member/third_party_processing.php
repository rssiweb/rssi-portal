<?php
/*
 * Third party payment processing now lives on third_party_submission.php (Process payments tab).
 * This page stays so old links, bookmarks and the bell keep working, and so the Access Panel entry for
 * third_party_processing.php still decides who can process payments.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$q = ['tab' => 'process'];
if (!empty($_GET['academic_year'])) $q['academic_year'] = (string)$_GET['academic_year'];
if (!empty($_GET['status'])) $q['status'] = (string)$_GET['status'];
if (!empty($_GET['request_number'])) { $q['q'] = (string)$_GET['request_number']; $q['open'] = (string)$_GET['request_number']; }
elseif (!empty($_GET['vendor_name'])) $q['q'] = (string)$_GET['vendor_name'];
header('Location: third_party_submission.php?' . http_build_query($q));
exit;
