<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/drive.php");
include("../../util/email.php");
include_once(__DIR__ . "/post_media_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Creates a home page post. Every post goes to admin review (post_worklist.php) before it is published.
 *   post_kind = event   linked to an internal event (event_name = internal_events.id); date and centre come from the event
 *   post_kind = update  a general update, not linked to an event
 *   media      = JSON list of photos (Drive links from post_media_upload.php) and at most one video (YouTube or Drive link)
 * The home page sends  X-Requested-With: fetch  and gets JSON back; other callers get the old alert script.
 */
$wantsJson = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');
$reply = function (bool $ok, string $message) use ($wantsJson) {
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['success' => $ok, 'message' => $message]);
    } elseif ($ok) {
        echo "<script>
            alert(" . json_encode($message) . ");
            if (window.history.replaceState) { window.history.replaceState(null, null, window.location.href); }
            window.location.href = 'home.php';
        </script>";
    } else {
        echo "<script>alert(" . json_encode($message) . ");</script>";
    }
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $kind = ($_POST['post_kind'] ?? 'event') === 'update' ? 'update' : 'event';

    // ---- 1. Linked event: the ONLY trusted source of the post's date and centre ----
    $event_id = null;
    $event_location = null;
    $event_date = date('Y-m-d');
    if ($kind === 'event') {
        $event_id = !empty($_POST['event_name']) ? (int)$_POST['event_name'] : null;
        if (!$event_id) $reply(false, 'Please choose the event this post is about.');

        $evRes = pg_query_params($con, "SELECT location, event_date FROM internal_events WHERE id = \$1", [$event_id]);
        if (!$evRes || pg_num_rows($evRes) === 0) $reply(false, 'Invalid event selected.');
        $ev = pg_fetch_assoc($evRes);
        $event_location = $ev['location'];        // ID or null
        if (!empty($ev['event_date'])) $event_date = date('Y-m-d', strtotime($ev['event_date']));
    }
    // the older form sent its own date
    if (!empty($_POST['event_date']) && strtotime($_POST['event_date'])) $event_date = date('Y-m-d', strtotime($_POST['event_date']));

    // ---- 2. Text (rich text, cleaned) ----
    $cfg = HTMLPurifier_Config::createDefault();
    // keep HTMLPurifier's cache out of vendor/ (not writable on the server), same as blog-api/_lib.php
    $cacheDir = sys_get_temp_dir() . '/rssi-htmlpurifier';
    if (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true)) $cfg->set('Cache.SerializerPath', $cacheDir);
    else $cfg->set('Cache.DefinitionImpl', null);
    $purifier = new HTMLPurifier($cfg);
    $event_description = $purifier->purify((string)($_POST['event_description'] ?? ''));
    $plain = trim(html_entity_decode(strip_tags($event_description), ENT_QUOTES, 'UTF-8'));
    $media = pm_clean_media(json_decode((string)($_POST['media'] ?? ''), true));
    if ($plain === '' && !$media && empty($_FILES['event_image']['name'])) $reply(false, 'Please write something or add a photo or video before posting.');
    if ($plain === '') $event_description = '';
    if (mb_strlen($plain) > 5000) $reply(false, 'Please keep the post under 5000 characters.');

    $created_by = $associatenumber;

    // ---- 3. Photos: the first one is also kept in event_image_url for older pages ----
    $event_image_url = null;
    foreach ($media as $m) if ($m['type'] === 'image') { $event_image_url = $m['url']; break; }
    // the older form sends one photo file with the post
    if (!$media && !empty($_FILES['event_image']['name'])) {
        $event_image = $_FILES['event_image'];
        if ($event_image['error'] !== UPLOAD_ERR_OK) $reply(false, 'The photo could not be uploaded. Please try again.');
        if ($event_image['size'] > 300 * 1024) $reply(false, 'Image size should not exceed 300 KB.');
        $mime = function_exists('mime_content_type') ? (string)mime_content_type($event_image['tmp_name']) : '';
        if ($mime !== '' && strpos($mime, 'image/') !== 0) $reply(false, 'Please attach a photo (JPG, PNG or WebP).');

        $filename          = ($event_id ? "event{$event_id}" : 'update') . "_image_" . time();
        $parent_folder_id  = '1UXkDUMIVcr_XxNKimhFQTNuhlu_ek_AE';
        try {
            $event_image_url = uploadeToDrive($event_image, $parent_folder_id, $filename);
        } catch (Exception $e) {
            $reply(false, 'Error uploading image: ' . $e->getMessage());
        }
        if ($event_image_url) $media = [['type' => 'image', 'url' => $event_image_url]];
    }

    // ---- 4. Insert ----
    $sql = "INSERT INTO events
                (event_name_id, event_description, event_date, event_location, event_image_url, created_by, media)
            VALUES ($1, $2, $3, $4, $5, $6, $7)";
    // errors go to the log, not into the reply (a warning printed here would break the JSON the home page reads)
    $result = @pg_query_params($con, $sql, [
        $event_id !== null ? (string)$event_id : null,
        $event_description,
        $event_date,
        $event_location,
        $event_image_url,
        $created_by,
        $media ? json_encode($media) : null
    ]);

    if ($result) {
        // the email shows names, not ids: the event's name, and the author's name with their associate number
        $who = pg_fetch_assoc(pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = \$1", [(string)$created_by])) ?: [];
        $title = 'General update';
        if ($event_id !== null) {
            $ev = pg_fetch_assoc(pg_query_params($con, "SELECT event_name FROM internal_events WHERE id = \$1", [$event_id])) ?: [];
            $title = trim((string)($ev['event_name'] ?? '')) ?: 'Event #' . $event_id;
        }
        $authorName = trim((string)($who['fullname'] ?? ''));
        sendEmail("new_post", [
            "posttitle" => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            "author"    => htmlspecialchars($authorName !== '' ? "$authorName ($created_by)" : (string)$created_by, ENT_QUOTES, 'UTF-8'),
            "now"       => date("d/m/Y g:i a"),
        ], 'info@rssi.in');
        $reply(true, 'Post sent for review. It will appear on the home page once an admin approves it.');
    }
    error_log('[create_post] ' . pg_last_error($con));
    $reply(false, 'Failed to create the post. Please try again.');
}
