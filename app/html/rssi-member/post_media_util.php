<?php
/**
 * Photos and video on home page posts. Used by create_post.php (checking what is saved) and home_feed_api.php (showing it).
 * Saved in events.media as [{"type":"image","url":"https://drive.google.com/file/d/ID/view"}, ..., {"type":"video","src":"<player link>"}]
 */
include_once(__DIR__ . "/../image_functions.php");

const PM_MAX_PHOTOS = 10;

/** The player link for a YouTube or Google Drive video link, or '' if it is neither. */
function pm_video_src(string $url): string
{
    $url = trim($url);
    if (preg_match('~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([\w-]{11})~', $url, $m)) {
        return "https://www.youtube-nocookie.com/embed/{$m[1]}";
    }
    if (preg_match('~drive\.google\.com/(?:file/d/|open\?id=|uc\?(?:.*&)?id=)([\w-]{20,})~', $url, $m)) {
        return "https://drive.google.com/file/d/{$m[1]}/preview";
    }
    return '';
}

/** A Google Drive photo link in the one form we save, or '' for anything else. */
function pm_photo_link(string $url): string
{
    return preg_match('~^https://drive\.google\.com/file/d/([\w-]{20,})(?:/|$)~', trim($url), $m)
        ? "https://drive.google.com/file/d/{$m[1]}/view" : '';
}

/** Checks the list the composer sends: up to 10 photos (Drive links) and at most one video. */
function pm_clean_media($in): array
{
    $photos = [];
    $video = '';
    foreach (is_array($in) ? $in : [] as $m) {
        if (!is_array($m)) continue;
        if (($m['type'] ?? '') === 'image' && count($photos) < PM_MAX_PHOTOS && ($l = pm_photo_link((string)($m['url'] ?? '')))) $photos[] = ['type' => 'image', 'url' => $l];
        if (($m['type'] ?? '') === 'video' && $video === '') $video = pm_video_src((string)($m['src'] ?? ''));
    }
    return $video !== '' ? array_merge($photos, [['type' => 'video', 'src' => $video]]) : $photos;
}

/** What the feed shows for a post: photos (small and large addresses) and a video player link. Older posts have only event_image_url. */
function pm_for_feed(?string $mediaJson, ?string $legacyImage): array
{
    $list = $mediaJson ? (json_decode($mediaJson, true) ?: []) : [];
    $photos = [];
    $video = null;
    foreach ($list as $m) {
        if (($m['type'] ?? '') === 'image' && !empty($m['url'])) $photos[] = $m['url'];
        if (($m['type'] ?? '') === 'video' && !empty($m['src']) && pm_video_src($m['src'])) $video = pm_video_src($m['src']);
    }
    if (!$photos && $legacyImage) $photos[] = $legacyImage;
    return [
        'photos' => array_map(fn($u) => ['src' => processImageUrl($u), 'large' => str_replace('w=800&h=600', 'w=1600&h=1200', (string)processImageUrl($u))], $photos),
        'video' => $video,
    ];
}
