<?php
/**
 * iExplore: question images and candidate feedback (shared helpers).
 * Used by rssi-member/add_question.php, question_dashboard.php, exam_attempts_certificates.php
 * and iexplore/exam.php, exam_analysis.php, save-feedback.php.
 */

// Google Drive folder for question images. It must be shared "Anyone with the link can view",
// because pictures are shown through proxy_image.php. Change it to a folder of its own if you like.
const QB_IMAGE_FOLDER = '1lhVTEMKD7ItMjPjYCow-cWboq0jOo-Ut';
const QB_IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const QB_IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

// Things a candidate can tick in the feedback form (key => label)
const FB_ISSUES = [
    'unclear'   => 'Some questions were unclear',
    'wrong_key' => 'An answer seemed wrong',
    'images'    => 'A picture did not load or was hard to read',
    'language'  => 'Language or spelling mistakes',
    'technical' => 'Technical problem (page, timer, saving)',
    'time'      => 'Not enough time',
];
const FB_DIFFICULTY = ['easy' => 'Easy', 'right' => 'About right', 'hard' => 'Hard'];

if (!function_exists('qb_has_col')) {
    /** Does a column exist? (so pages keep working before the migration is run) */
    function qb_has_col($con, string $table, string $col): bool
    {
        static $c = [];
        $k = "$table.$col";
        if (!isset($c[$k])) {
            $r = @pg_query_params($con, "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = $1 AND column_name = $2", [$table, $col]);
            $c[$k] = $r && pg_num_rows($r) > 0;
        }
        return $c[$k];
    }

    function qb_has_table($con, string $table): bool
    {
        static $c = [];
        if (!isset($c[$table])) {
            $r = @pg_query_params($con, "SELECT to_regclass($1) IS NOT NULL", [$table]);
            $c[$table] = $r && pg_fetch_result($r, 0, 0) === 't';
        }
        return $c[$table];
    }

    /** Google Drive file ID from a Drive link (or '' if none). */
    function qb_drive_id(?string $link): string
    {
        $link = (string) $link;
        if (preg_match('~/d/([A-Za-z0-9_-]{10,100})~', $link, $m)) return $m[1];
        if (preg_match('~[?&]id=([A-Za-z0-9_-]{10,100})~', $link, $m)) return $m[1];
        return '';
    }

    /** Address to show a question image; $base is the path to the site root, e.g. '../'. */
    function qb_image_url(?string $link, string $base = '../', int $w = 1200, int $h = 900): string
    {
        $id = qb_drive_id($link);
        if ($id !== '') return $base . 'proxy_image.php?id=' . rawurlencode($id) . "&w=$w&h=$h";
        return preg_match('~^https://~', (string) $link) ? (string) $link : '';
    }

    /**
     * Check an uploaded picture ($_FILES entry). Returns [ok, message-or-null, mime].
     * An empty entry (nothing chosen) returns [true, null, null].
     */
    function qb_check_image(?array $f): array
    {
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [true, null, null];
        if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) return [false, 'The picture could not be uploaded (it may be too large).', null];
        if (($f['size'] ?? 0) > QB_IMAGE_MAX_BYTES) return [false, 'The picture is larger than 5 MB.', null];
        $mime = function_exists('mime_content_type') ? (string) @mime_content_type($f['tmp_name']) : '';
        if ($mime === '' && @getimagesize($f['tmp_name'])) $mime = (string) getimagesize($f['tmp_name'])['mime'];
        if (!isset(QB_IMAGE_TYPES[$mime])) return [false, 'Only JPG, PNG, WEBP or GIF pictures can be added.', null];
        return [true, null, $mime];
    }

    /** Upload a checked picture to Drive and return the Drive link. Throws on failure. */
    function qb_upload_image(array $f, string $mime, string $name): string
    {
        if (!function_exists('uploadeToDrive')) require_once __DIR__ . '/drive.php';
        $file = ['name' => $name . '.' . QB_IMAGE_TYPES[$mime], 'type' => $mime, 'tmp_name' => $f['tmp_name']];
        $link = uploadeToDrive($file, QB_IMAGE_FOLDER, $name);
        if (!$link) throw new Exception('The picture could not be saved to Google Drive.');
        return $link;
    }
}

/* =====================================================================
 * Profile photos on iExplore
 * Order: the photo uploaded on iExplore (test_users.photo), then the staff record
 * (rssimyaccount_members.photo), then the application (signup.applicant_photo).
 * An upload here changes only iExplore, never the staff or application record, and needs no approval.
 * Only photos uploaded here (and allowed by the person) are ever shown to other learners.
 * ===================================================================== */
const IEX_PHOTO_FOLDER = QB_IMAGE_FOLDER;

if (!function_exists('iex_user_photo')) {
    /** ['url' => image address or '', 'source' => own|member|applicant|'', 'own' => bool, 'show' => bool] */
    function iex_user_photo($con, string $email, int $size = 300): array
    {
        $out = ['url' => '', 'source' => '', 'own' => false, 'show' => true];
        if ($email === '') return $out;
        if (qb_has_col($con, 'test_users', 'photo')) {
            $r = pg_query_params($con, "SELECT photo, COALESCE(show_photo, true) AS show FROM test_users WHERE lower(email) = lower($1) LIMIT 1", [$email]);
            $row = $r ? pg_fetch_assoc($r) : null;
            if ($row) $out['show'] = $row['show'] === 't';
            if ($row && !empty($row['photo'])) {
                return ['url' => qb_image_url($row['photo'], '../', $size, $size), 'source' => 'own', 'own' => true, 'show' => $out['show']];
            }
        }
        $rec = iex_record_photo($con, $email, $size);
        if ($rec['url'] !== '') return ['url' => $rec['url'], 'source' => $rec['source'], 'own' => false, 'show' => $out['show']];
        return $out;
    }

    /** The photo from RSSI records only (staff first, then application): ['url' => ..., 'source' => member|applicant|''] */
    function iex_record_photo($con, string $email, int $size = 300): array
    {
        if ($email === '') return ['url' => '', 'source' => ''];
        $r = @pg_query_params($con, "SELECT photo FROM rssimyaccount_members WHERE lower(email) = lower($1) AND COALESCE(photo, '') <> '' LIMIT 1", [$email]);
        if ($r && ($row = pg_fetch_assoc($r)) && ($u = qb_image_url($row['photo'], '../', $size, $size)) !== '') return ['url' => $u, 'source' => 'member'];
        $r = @pg_query_params($con, "SELECT applicant_photo FROM signup WHERE lower(email) = lower($1) AND COALESCE(applicant_photo, '') <> '' ORDER BY timestamp DESC NULLS LAST LIMIT 1", [$email]);
        if ($r && ($row = pg_fetch_assoc($r)) && ($u = qb_image_url($row['applicant_photo'], '../', $size, $size)) !== '') return ['url' => $u, 'source' => 'applicant'];
        return ['url' => '', 'source' => ''];
    }

    function iex_initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $i = mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1));
        if (count($parts) > 1) $i .= mb_strtoupper(mb_substr(end($parts), 0, 1));
        return $i !== '' ? $i : '?';
    }

    /** A soft colour for an initials circle, the same for the same name. */
    function iex_avatar_color(string $seed): string
    {
        $colors = ['#dbe7ff', '#e3f4ea', '#fdecd7', '#f1e4fb', '#ffe1e1', '#dff4f7', '#f3efd8'];
        return $colors[abs(crc32($seed)) % count($colors)];
    }
}
