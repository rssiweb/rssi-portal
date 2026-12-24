<?php
/**
 * Uploads one photo or one short video for a home page post to Google Drive (same folder as post photos).
 * The composer sends each file on its own as soon as it is chosen; create_post.php then saves the list of links.
 *
 *   POST file  (+ header X-Requested-With: fetch)  ->  {success, kind: image|video, url: <Drive link>, view: <link to show>}
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");
include_once(__DIR__ . "/../image_functions.php");

header('Content-Type: application/json');
header('Cache-Control: no-store');

const PM_FOLDER = '1UXkDUMIVcr_XxNKimhFQTNuhlu_ek_AE';   // same folder create_post.php uses for post photos
const PM_TYPES = [   // type => [extension, limit in MB]
    'image/jpeg' => ['jpg', 1], 'image/png' => ['png', 1], 'image/webp' => ['webp', 1], 'image/gif' => ['gif', 1],
    'video/mp4' => ['mp4', 25], 'video/webm' => ['webm', 25], 'video/quicktime' => ['mov', 25],
];

$fail = function (string $m, int $code = 400) {
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $m]);
    exit;
};
if (!isLoggedIn("aid") || empty($associatenumber)) $fail('Please sign in again.', 401);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') $fail('Bad request.');

$file = $_FILES['file'] ?? null;
if (!$file || is_array($file['error'])) $fail('No file arrived. It may be too large.');
if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) $fail('This file is too large.', 413);
if ($file['error'] !== UPLOAD_ERR_OK) $fail('The upload stopped before it finished. Please try again.');

// Look inside the file: the name and type sent by the browser can be wrong
$type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
if (!isset(PM_TYPES[$type])) $fail('Please use a JPG, PNG, WebP or GIF photo, or an MP4, WebM or MOV video.', 415);
[$ext, $limit] = PM_TYPES[$type];
if ($file['size'] > $limit * 1024 * 1024) $fail("This file is too large. The limit is $limit MB.", 413);

$isVideo = strpos($type, 'video/') === 0;
$name = 'post_' . ($isVideo ? 'video' : 'photo') . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
try {
    $link = uploadeToDrive(['name' => "$name.$ext", 'type' => $type, 'tmp_name' => $file['tmp_name']], PM_FOLDER, $name);
} catch (Throwable $e) {
    error_log('[post_media_upload] ' . $e->getMessage());
    $fail('Could not save the file to Google Drive. Please try again.', 500);
}
if (!$link) $fail('Could not save the file to Google Drive. Please try again.', 500);

echo json_encode($isVideo
    ? ['success' => true, 'kind' => 'video', 'url' => $link, 'view' => str_replace('/view', '/preview', $link)]
    : ['success' => true, 'kind' => 'image', 'url' => $link, 'view' => processImageUrl($link)]);
