<?php
/*
 * Courses are now added and edited on iexplore_admin.php (admin only, with safe queries).
 * This old address only sends people there.
 */
require_once __DIR__ . "/../../bootstrap.php";
header('Location: iexplore_admin.php', true, 303);
exit;
