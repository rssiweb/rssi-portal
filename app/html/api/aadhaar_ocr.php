<?php
/**
 * Admission form: read the details printed on an Aadhaar card photo (front and/or back) with Google Gemini.
 * Used by rssi.in/admission (js/admission-scan.js) after it has tried the card's QR code.
 *
 * POST multipart: front (image), back (image)  - JPEG/PNG/WebP, up to 5 MB each
 * Returns JSON: { success, fields: { is_aadhaar, aadhaar_number, name, dob, gender, care_of, address, pincode, state } }
 *
 * The images are only passed on to Gemini; nothing from the card is stored. aadhaar_ocr_log keeps one
 * row per request (IP, time, ok) for the limits below. Table: migrations/admission_scan.sql
 */
require_once __DIR__ . "/../../bootstrap.php";
header('Content-Type: application/json; charset=utf-8');

const AOCR_PER_IP_PER_HOUR = 30;   // requests from one address per hour (a centre shares one address)
const AOCR_PER_DAY         = 400;  // requests from everyone per day (protects the Gemini quota)
const AOCR_MAX_BYTES       = 5 * 1024 * 1024;

function aocr_out(bool $ok, array $extra = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => $ok] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') aocr_out(false, ['message' => 'POST only'], 405);

$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';

// Limits (skipped if the table is missing, so a missing migration doesn't break the form)
$lim = @pg_query_params(
    $con,
    "SELECT COUNT(*) FILTER (WHERE ip = $1 AND created_at > NOW() - INTERVAL '1 hour'),
            COUNT(*) FILTER (WHERE created_at > NOW() - INTERVAL '1 day')
     FROM aadhaar_ocr_log WHERE created_at > NOW() - INTERVAL '1 day'",
    [$ip]
);
$logReady = (bool)$lim;
if ($lim) {
    [$ipCount, $dayCount] = array_map('intval', pg_fetch_row($lim));
    if ($ipCount >= AOCR_PER_IP_PER_HOUR || $dayCount >= AOCR_PER_DAY) {
        aocr_out(false, ['message' => 'Card reading is busy right now. Please type the details.', 'limited' => true], 429);
    }
}

// Images
$parts = [];
foreach (['front' => 'FRONT side', 'back' => 'BACK side'] as $key => $label) {
    $f = $_FILES[$key] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
    if ($f['size'] > AOCR_MAX_BYTES) aocr_out(false, ['message' => 'The photo is too large.'], 400);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) aocr_out(false, ['message' => 'Please upload a photo (JPG or PNG).'], 400);
    $parts[] = ['text' => "Image: $label of the card"];
    $parts[] = ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode(file_get_contents($f['tmp_name']))]];
}
if (!$parts) aocr_out(false, ['message' => 'No photo received.'], 400);

$apiKey = $_ENV['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY');
if (!$apiKey) aocr_out(false, ['message' => 'Card reading is not set up.'], 503);
$CFG = @include __DIR__ . '/../rssi-member/chatbot_config.php';
$CFG = is_array($CFG) ? $CFG : [];
$model   = $CFG['model'] ?? 'gemini-2.5-flash';
$apiBase = rtrim($CFG['api_base'] ?? 'https://generativelanguage.googleapis.com/v1beta', '/');

$prompt = <<<TXT
You read Indian Aadhaar cards for a school admission form. Read ONLY what is printed on the images; never guess or invent.
Return an empty string for anything that is missing, cut off or not clearly readable.
- is_aadhaar: true only if the images show an Aadhaar card or e-Aadhaar letter.
- aadhaar_number: the 12-digit Aadhaar number, digits only (not the 16-digit VID, not the enrolment number). Empty if any digit is unclear or masked (XXXX).
- name: the card holder's name in English, as printed.
- dob: date of birth as DD/MM/YYYY; if only the year of birth is printed, just YYYY.
- gender: Male, Female or Transgender.
- care_of: the relation line exactly as printed in English, e.g. "S/O: Ramesh Kumar", "D/O Sita Devi", "C/O Mohan Lal", "W/O ...".
- address: the full address in English from the back side, without the care_of part, as one line.
- pincode: the 6-digit PIN code.
- state: the state name in English.
TXT;

$body = [
    'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], $parts)]],
    'generationConfig' => [
        'temperature' => 0,
        'responseMimeType' => 'application/json',
        'responseSchema' => [
            'type' => 'OBJECT',
            'properties' => [
                'is_aadhaar' => ['type' => 'BOOLEAN'],
                'aadhaar_number' => ['type' => 'STRING'],
                'name' => ['type' => 'STRING'],
                'dob' => ['type' => 'STRING'],
                'gender' => ['type' => 'STRING'],
                'care_of' => ['type' => 'STRING'],
                'address' => ['type' => 'STRING'],
                'pincode' => ['type' => 'STRING'],
                'state' => ['type' => 'STRING'],
            ],
            'required' => ['is_aadhaar', 'aadhaar_number', 'name', 'dob', 'gender', 'care_of', 'address', 'pincode', 'state'],
        ],
        'thinkingConfig' => ['thinkingBudget' => 0],
    ],
];

$ch = curl_init("$apiBase/models/$model:generateContent");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($body),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey],
    CURLOPT_TIMEOUT => 40,
    CURLOPT_SSL_VERIFYPEER => (bool)($CFG['verify_ssl'] ?? true),
]);
$raw = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$data = is_string($raw) ? json_decode($raw, true) : null;
$text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
$fields = is_string($text) ? json_decode($text, true) : null;
$ok = $code < 400 && is_array($fields);
if ($logReady) @pg_query_params($con, "INSERT INTO aadhaar_ocr_log (ip, ok) VALUES ($1, $2)", [$ip, $ok ? 't' : 'f']);
if (!$ok) {
    error_log('aadhaar_ocr: HTTP ' . $code . ' ' . substr((string)$raw, 0, 300));
    aocr_out(false, ['message' => 'Could not read the card. Please type the details.'], 502);
}

/** Verhoeff check digit test (all real Aadhaar numbers pass it) */
function aocr_verhoeff(string $n): bool
{
    static $d = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],
                 [5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
    static $p = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
                 [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
    $c = 0;
    foreach (array_reverse(str_split($n)) as $i => $ch) $c = $d[$c][$p[$i % 8][(int)$ch]];
    return $c === 0;
}

$s = fn($k) => trim((string)($fields[$k] ?? ''));
$num = preg_replace('/\D/', '', $s('aadhaar_number'));
if (strlen($num) !== 12 || $num[0] < '2' || !aocr_verhoeff($num)) $num = '';
$pin = preg_replace('/\D/', '', $s('pincode'));

aocr_out(true, ['fields' => [
    'is_aadhaar'     => (bool)($fields['is_aadhaar'] ?? false),
    'aadhaar_number' => $num,
    'name'           => $s('name'),
    'dob'            => $s('dob'),
    'gender'         => in_array($s('gender'), ['Male', 'Female', 'Transgender'], true) ? $s('gender') : '',
    'care_of'        => $s('care_of'),
    'address'        => $s('address'),
    'pincode'        => strlen($pin) === 6 ? $pin : '',
    'state'          => $s('state'),
]]);
