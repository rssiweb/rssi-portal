<?php
require_once __DIR__ . '/vendor/autoload.php';

// Determine the session name dynamically based on the URL or script path
$sessionName = 'default_session'; // Default session name if no match is found

if (strpos($_SERVER['REQUEST_URI'], '/rssi-student/') !== false) {
    $sessionName = 'rssi-student-session';
} elseif (strpos($_SERVER['REQUEST_URI'], '/rssi-member/') !== false) {
    $sessionName = 'rssi-member-session';
} elseif (strpos($_SERVER['REQUEST_URI'], '/tap/') !== false) {
    $sessionName = 'tap-session';
}elseif (strpos($_SERVER['REQUEST_URI'], '/iexplore/') !== false) {
    $sessionName = 'iexplore-session';
}elseif (strpos($_SERVER['REQUEST_URI'], '/recruiters/') !== false) {
    $sessionName = 'recruiters-session';
}

// Set the session name
session_name($sessionName);
// Member portal: the session cookie is not readable by scripts, is sent only over HTTPS when the site is on HTTPS,
// and is not sent with requests started by other sites. Session ids the server did not create are refused.
if ($sessionName === 'rssi-member-session') {
    $httpsOn = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $httpsOn, 'httponly' => true, 'samesite' => 'Lax']);
}
// Logins last SS_LIFETIME (60 min) without a request and are kept in the database once migrations/app_sessions.sql has run,
// so a deploy or restart doesn't sign everyone out (util/session_store.php)
require_once __DIR__ . "/util/session_store.php";
ss_install();
session_start(); // Start the session after assigning the name
date_default_timezone_set('Asia/Kolkata');

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;

$config = ORMSetup::createAnnotationMetadataConfiguration(
    paths: array(__DIR__ . "/models"),
    isDevMode: true,
);

// database configuration parameters
$dbParams = array(
    'driver'   => 'pdo_pgsql',
    'host'     => $_ENV["DB_HOST"],
    'user'     => $_ENV["DB_USER"],
    'password' => $_ENV["DB_PASSWORD"],
    'dbname'   => $_ENV["DB_NAME"],
);
// obtaining the entity manager
$entityManager = EntityManager::create($dbParams, $config);


// legacy db connection object
$servername = $_ENV["DB_HOST"];
$username = $_ENV["DB_USER"];
$password = $_ENV["DB_PASSWORD"];
$dbname = $_ENV["DB_NAME"];
$connection_string = "host = $servername user = $username password = $password dbname = $dbname";
$con = pg_connect($connection_string);

pg_query($con, "SET timezone TO 'Asia/Kolkata'");

// Error log for every portal: records crashes, database errors and warnings (util/error_logger.php,
// table migrations/app_error_log.sql, page rssi-member/error_log.php). If the table is missing it does nothing.
require_once __DIR__ . "/util/error_logger.php";
el_register();
