<?php
require_once __DIR__ . '../../includes/functions.php';
?>

<title><?= htmlspecialchars(getPageTitle()) ?> - Phoenix Portal</title>
<meta name="description" content="<?= htmlspecialchars(getMetaDescription()) ?>">
<meta name="author" content="<?= htmlspecialchars(getMetaAuthor()) ?>">
<meta name="robots" content="index, follow"><?php include __DIR__ . "/theme_head.php"; // Light / Dark / System theme ?>
