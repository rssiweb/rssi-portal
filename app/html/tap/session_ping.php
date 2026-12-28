<?php
require_once __DIR__ . "/../../bootstrap.php";
require_once __DIR__ . "/../../util/session_keepalive.php";
// "Still here" from the page's inactivity timer (util/session_keepalive.php): keeps the login alive, or answers 401 once it has ended.
sk_ping('tid');
