<?php
// recruiters/logout.php – ends the recruiter login only (other portals stay signed in)
// Same session storage as the rest of the portal (util/session_store.php), so signing out really ends the login
require_once __DIR__ . '/../../util/session_store.php';
ss_install();

session_name('recruiters-session');
session_start();
unset($_SESSION['rid']);
session_destroy();
session_write_close();

header("Location: index.php");
exit;
