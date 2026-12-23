<?php
/** Gives a free web address for a title or a wanted address. */
require_once __DIR__ . '/_lib.php';

need_user();
$data = input();
$wanted = text($data['slug'] ?? '', 200);
$slug = free_slug($wanted, (int)($data['post_id'] ?? 0));
ok(['slug' => $slug]);
