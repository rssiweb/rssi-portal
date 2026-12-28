<?php
// Groups are now created and edited on group_management.php (side panel). Old links land there.
$id = isset($_GET['group_id']) ? (int)$_GET['group_id'] : 0;
header('Location: group_management.php' . ($id ? '?edit=' . $id : ''), true, 302);
exit;
