<?php
/** All categories, for the list in the editor. */
require_once __DIR__ . '/_lib.php';
ok(['categories' => rows('SELECT id, name, slug, description FROM blog_categories ORDER BY name')]);
