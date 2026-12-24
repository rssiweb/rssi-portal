<?php
/**
 * "Use your phone" uploads for the admission form (rssi.in/admission), the job/volunteer signup (rssi.in/signup)
 * and reimbursement bills (login.rssi.in/rssi-member/reimbursement.php).
 * A slot with 'multi' => true takes many files (every photo is a new bill); other slots keep one file each.
 * The computer asks for a session and shows its link as a QR code; the phone opens rssi.in/phone-upload?t=...,
 * takes the photos and sends them here; the computer checks every few seconds and attaches them to the form.
 * The random token in the link is the only key, it expires after SESSION_MINUTES, and each file is deleted
 * as soon as the computer has collected it. Tables: migrations/admission_scan.sql
 *
 *   POST ?action=create  purpose=admission|signup|reimbursement -> { token, expires_at }   (computer)
 *   GET  ?action=info&t=TOKEN                -> { title, slots, received }       (phone)
 *   POST ?action=upload  t, slot, file       -> { id }                           (phone)
 *   GET  ?action=poll&t=TOKEN                -> { files: [{id, slot, filename, mime}] }  (computer)
 *   GET  ?action=fetch&t=TOKEN&id=ID         -> the file itself, then it is deleted      (computer)
 */
require_once __DIR__ . "/../../bootstrap.php";

const PU_SESSION_MINUTES = 20;
const PU_MAX_BYTES       = 8 * 1024 * 1024;
const PU_MAX_FILES       = 12;   // per session
const PU_CREATE_PER_HOUR = 20;   // new sessions per IP address per hour
const PU_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
const PU_IMG = ['image/jpeg', 'image/png', 'image/webp'];
const PU_ANY = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
/** What each form can receive. max_kb / max_side: the phone shrinks photos to fit before sending. */
const PU_PURPOSES = [
    'admission' => [
        'title' => 'RSSI admission – upload from phone',
        'slots' => [
            'student-photo'  => ['label' => 'Student photo', 'icon' => 'bi-person-bounding-box', 'hint' => 'A recent passport-style photo: face clearly visible, plain background.', 'types' => PU_IMG, 'max_side' => 1800],
            'aadhar-front'   => ['label' => 'Aadhaar card – front', 'icon' => 'bi-person-vcard', 'hint' => 'Place the card flat, fill the frame, avoid glare. The e-Aadhaar PDF also works.', 'types' => PU_ANY, 'max_side' => 2600],
            'aadhar-back'    => ['label' => 'Aadhaar card – back', 'icon' => 'bi-qr-code', 'hint' => 'The side with the address and the large QR code.', 'types' => PU_ANY, 'max_side' => 2600],
            'caste-document' => ['label' => 'Caste certificate', 'icon' => 'bi-file-earmark-text', 'hint' => 'Photo of the certificate, or the PDF.', 'types' => PU_ANY, 'max_side' => 2200],
        ],
    ],
    'reimbursement' => [
        'title' => 'RSSI reimbursement – bills from phone',
        'max_files' => 20,
        'slots' => [
            'bill' => ['label' => 'Bills', 'icon' => 'bi-receipt', 'hint' => 'One photo per bill: lay it flat, fill the frame, make the amount and bill number readable. You can send as many bills as you need.', 'types' => PU_ANY, 'max_side' => 2200, 'multi' => true],
        ],
    ],
    'signup' => [
        'title' => 'RSSI application – upload from phone',
        'slots' => [
            'applicant-photo' => ['label' => 'Your photo', 'icon' => 'bi-person-bounding-box', 'hint' => 'Face clearly visible, neutral expression, plain background.', 'types' => ['image/jpeg', 'image/png'], 'max_side' => 1000, 'max_kb' => 300],
            'college-id'      => ['label' => 'College ID card / college letter', 'icon' => 'bi-person-vcard', 'hint' => 'Needed only if you asked for an online interview.', 'types' => PU_ANY, 'max_side' => 2200],
            'payment-photo'   => ['label' => 'Payment screenshot', 'icon' => 'bi-receipt', 'hint' => 'Only for membership: the transaction details must be visible.', 'types' => PU_ANY, 'max_side' => 2200],
        ],
    ],
];

function pu_out(bool $ok, array $extra = [], int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['success' => $ok] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';

// Clear out old sessions (their files go with them)
if (!@pg_query($con, "DELETE FROM phone_upload_sessions WHERE expires_at < NOW() - INTERVAL '1 hour'")) {
    pu_out(false, ['message' => 'Phone upload is not set up yet.'], 503);
}

/** The session for a token, or stop with an error */
function pu_session($con, string $token): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) pu_out(false, ['message' => 'This link is not valid.'], 404);
    $r = pg_query_params($con, "SELECT token, purpose, expires_at, expires_at > NOW() AS live FROM phone_upload_sessions WHERE token = $1", [$token]);
    $s = $r ? pg_fetch_assoc($r) : null;
    if (!$s) pu_out(false, ['message' => 'This link is not valid.'], 404);
    if ($s['live'] !== 't') pu_out(false, ['message' => 'This link has expired. Please scan a new QR code on the computer.', 'expired' => true], 410);
    $s['config'] = PU_PURPOSES[$s['purpose']] ?? PU_PURPOSES['admission'];
    return $s;
}

switch ($action) {
    case 'create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') pu_out(false, ['message' => 'POST only'], 405);
        $r = pg_query_params($con, "SELECT COUNT(*) FROM phone_upload_sessions WHERE ip = $1 AND created_at > NOW() - INTERVAL '1 hour'", [$ip]);
        if ((int)pg_fetch_result($r, 0, 0) >= PU_CREATE_PER_HOUR) pu_out(false, ['message' => 'Too many requests. Please try again later.'], 429);
        $purpose = $_POST['purpose'] ?? $_GET['purpose'] ?? 'admission';
        if (!isset(PU_PURPOSES[$purpose])) pu_out(false, ['message' => 'Unknown form.'], 400);
        $token = bin2hex(random_bytes(16));
        $r = pg_query_params(
            $con,
            "INSERT INTO phone_upload_sessions (token, purpose, ip, expires_at) VALUES ($1, $2, $3, NOW() + ($4 || ' minutes')::interval) RETURNING expires_at",
            [$token, $purpose, $ip, PU_SESSION_MINUTES]
        );
        pu_out(true, ['token' => $token, 'expires_at' => date('c', strtotime(pg_fetch_result($r, 0, 0))), 'minutes' => PU_SESSION_MINUTES]);

    case 'info':
        $s = pu_session($con, $_GET['t'] ?? '');
        $r = pg_query_params($con, "SELECT slot FROM phone_upload_files WHERE token = $1", [$s['token']]);
        $got = [];
        $counts = [];
        while ($row = pg_fetch_assoc($r)) { $got[$row['slot']] = true; $counts[$row['slot']] = ($counts[$row['slot']] ?? 0) + 1; }
        $slots = [];
        foreach ($s['config']['slots'] as $k => $c) {
            $slots[$k] = ['label' => $c['label'], 'icon' => $c['icon'], 'hint' => $c['hint'], 'max_side' => $c['max_side'],
                'max_kb' => $c['max_kb'] ?? null, 'pdf' => in_array('application/pdf', $c['types'], true), 'multi' => !empty($c['multi'])];
        }
        pu_out(true, ['title' => $s['config']['title'], 'slots' => $slots, 'received' => array_keys($got), 'counts' => $counts, 'expires_at' => date('c', strtotime($s['expires_at']))]);

    case 'upload':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') pu_out(false, ['message' => 'POST only'], 405);
        $s = pu_session($con, $_POST['t'] ?? '');
        $slot = $_POST['slot'] ?? '';
        $cfg = $s['config']['slots'][$slot] ?? null;
        if (!$cfg) pu_out(false, ['message' => 'Unknown document.'], 400);
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) pu_out(false, ['message' => 'No file received. Please try again.'], 400);
        $maxBytes = isset($cfg['max_kb']) ? $cfg['max_kb'] * 1024 : PU_MAX_BYTES;
        if ($f['size'] > $maxBytes) pu_out(false, ['message' => 'The file is too large (' . (isset($cfg['max_kb']) ? $cfg['max_kb'] . ' KB' : '8 MB') . ' at most).'], 400);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!in_array($mime, $cfg['types'], true)) pu_out(false, ['message' => in_array('application/pdf', $cfg['types'], true) ? 'Please send a photo or a PDF.' : 'Please send a photo (JPG or PNG).'], 400);
        $r = pg_query_params($con, "SELECT COUNT(*) FROM phone_upload_files WHERE token = $1", [$s['token']]);
        $sent = (int)pg_fetch_result($r, 0, 0);
        if ($sent >= ($s['config']['max_files'] ?? PU_MAX_FILES)) pu_out(false, ['message' => 'Too many files for this link. Please scan a new QR code.'], 429);
        if (!empty($cfg['multi'])) {
            // every file is kept (e.g. one photo per bill)
            $name = $slot . '-' . ($sent + 1) . '.' . PU_TYPES[$mime];
        } else {
            // a new photo for the same document replaces one the computer hasn't collected yet
            pg_query_params($con, "DELETE FROM phone_upload_files WHERE token = $1 AND slot = $2 AND picked_up_at IS NULL", [$s['token'], $slot]);
            $name = $slot . '.' . PU_TYPES[$mime];
        }
        $r = pg_query_params(
            $con,
            "INSERT INTO phone_upload_files (token, slot, filename, mime, data) VALUES ($1, $2, $3, $4, $5) RETURNING id",
            [$s['token'], $slot, $name, $mime, pg_escape_bytea($con, file_get_contents($f['tmp_name']))]
        );
        pu_out(true, ['id' => (int)pg_fetch_result($r, 0, 0), 'label' => $cfg['label'], 'n' => $sent + 1]);

    case 'poll':
        $s = pu_session($con, $_GET['t'] ?? '');
        $r = pg_query_params($con, "SELECT id, slot, filename, mime FROM phone_upload_files WHERE token = $1 AND picked_up_at IS NULL ORDER BY id", [$s['token']]);
        $files = [];
        while ($row = pg_fetch_assoc($r)) $files[] = ['id' => (int)$row['id'], 'slot' => $row['slot'], 'filename' => $row['filename'], 'mime' => $row['mime']];
        pu_out(true, ['files' => $files]);

    case 'fetch':
        $s = pu_session($con, $_GET['t'] ?? '');
        $r = pg_query_params($con, "SELECT mime, filename, data FROM phone_upload_files WHERE token = $1 AND id = $2 AND picked_up_at IS NULL", [$s['token'], (int)($_GET['id'] ?? 0)]);
        $f = $r ? pg_fetch_assoc($r) : null;
        if (!$f) pu_out(false, ['message' => 'File not found.'], 404);
        // collected: keep only the fact that it arrived (the phone shows it as sent), drop the file itself
        pg_query_params($con, "UPDATE phone_upload_files SET picked_up_at = NOW(), data = ''::bytea WHERE token = $1 AND id = $2", [$s['token'], (int)$_GET['id']]);
        header('Content-Type: ' . $f['mime']);
        header('Content-Disposition: inline; filename="' . $f['filename'] . '"');
        header('Cache-Control: no-store');
        echo pg_unescape_bytea($f['data']);
        exit;

    default:
        pu_out(false, ['message' => 'Unknown action'], 400);
}
