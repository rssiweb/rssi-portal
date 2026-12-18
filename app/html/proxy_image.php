<?php
require_once __DIR__ . '/../bootstrap.php';

const MAX_BYTES = 250 * 1024; // safely below WhatsApp's 600 KB limit

$fileId = $_GET['id'] ?? '';
$width  = max(50, min(1600, (int)($_GET['w'] ?? 800)));
$height = max(50, min(1600, (int)($_GET['h'] ?? 600)));

if (!is_string($fileId) || !preg_match('/^[A-Za-z0-9_-]{10,100}$/', $fileId)) {
    http_response_code(400);
    exit('Invalid file ID');
}

/** Resize to fit, flatten onto white, and lower quality until it is small enough. */
function toSmallJpeg(string $data, int $maxW, int $maxH, int $maxBytes): ?string
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        error_log('proxy_image: PHP GD (with JPEG support) is not enabled');
        return null;
    }
    $src = @imagecreatefromstring($data);
    if (!$src) {
        return null;
    }

    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min($maxW / $w, $maxH / $h, 1);
    $jpeg = null;

    do {
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        foreach ([85, 75, 65, 55] as $quality) {
            ob_start();
            imagejpeg($dst, null, $quality);
            $jpeg = ob_get_clean();
            if (strlen($jpeg) <= $maxBytes) {
                return $jpeg;
            }
        }
        $scale *= 0.8;
    } while ($nw > 400);

    return $jpeg;
}

$ch = curl_init();
curl_setopt_array($ch, [
    // -rj = Google converts to JPEG, -l80 = quality 80 (works without PHP GD)
    CURLOPT_URL            => 'https://lh3.googleusercontent.com/d/' . rawurlencode($fileId) . "=w{$width}-h{$height}-rj-l80",
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 10,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_USERAGENT      => 'Mozilla/5.0',
]);
$imageData = curl_exec($ch);
$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($imageData === false) {
    error_log('proxy_image: ' . curl_error($ch));
}
curl_close($ch);

// Make sure Google returned an image, not an HTML sign-in page
$info = ($httpCode === 200 && $imageData) ? @getimagesizefromstring($imageData) : false;

if ($info) {
    $jpeg = toSmallJpeg($imageData, $width, $height, MAX_BYTES);
    $body = $jpeg ?? $imageData;

    header('Content-Type: ' . ($jpeg !== null ? 'image/jpeg' : $info['mime']));
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: public, max-age=86400');
    echo $body;
    exit;
}

// Fallback
header('Cache-Control: no-store');
$placeholder = __DIR__ . '/../assets/placeholder.jpg';
if (file_exists($placeholder)) {
    header('Content-Type: image/jpeg');
    readfile($placeholder);
    exit;
}

header('Content-Type: image/svg+xml');
echo '<svg width="800" height="600" xmlns="http://www.w3.org/2000/svg">
    <rect width="100%" height="100%" fill="#f0f0f0"/>
    <text x="50%" y="50%" text-anchor="middle" dy=".3em" font-family="Arial" fill="#666">
        Image not available
    </text>
</svg>';
