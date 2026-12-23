<?php
/** Uploads a photo or a short video to the blog folder in Google Drive. */
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/../../util/drive.php';

const BLOG_FOLDER = '1lhVTEMKD7ItMjPjYCow-cWboq0jOo-Ut';
const TYPES = [
    'image/jpeg' => ['jpg', 10], 'image/png' => ['png', 10], 'image/gif' => ['gif', 10], 'image/webp' => ['webp', 10],
    'video/mp4' => ['mp4', 25], 'video/webm' => ['webm', 25], 'video/quicktime' => ['mov', 25],
];

need_user();
$file = $_FILES['file'] ?? null;
if (!$file || is_array($file['error'])) {
    fail('No file arrived. It may be too large.');
}
if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    fail('This file is too large.', 413);
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    fail('The upload stopped before it finished. Please try again.');
}

// Look inside the file: the name and type sent by the browser can be wrong.
$type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
if (!isset(TYPES[$type])) {
    fail('Please use a JPG, PNG, WebP or GIF photo, or an MP4, WebM or MOV video.', 415);
}
[$extension, $limit] = TYPES[$type];
if ($file['size'] > $limit * 1024 * 1024) {
    fail("This file is too large. The limit is $limit MB.", 413);
}

$name = 'blog_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
$link = uploadeToDrive(['name' => "$name.$extension", 'type' => $type, 'tmp_name' => $file['tmp_name']], BLOG_FOLDER, $name);
if (!$link) {
    throw new RuntimeException('Drive upload returned no link');
}
ok(str_starts_with($type, 'video/')
    ? ['kind' => 'video', 'url' => str_replace('/view', '/preview', $link)]
    : ['kind' => 'image', 'url' => image_url($link, 1600)]);
