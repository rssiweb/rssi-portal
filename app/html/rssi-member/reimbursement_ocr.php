<?php
/**
 * Reimbursement: read a bill (photo or PDF) with Google Gemini and return what is printed on it,
 * so reimbursement.php can fill in the bill number, date and amount. Logged-in associates only.
 *
 * POST multipart: doc (image or PDF), type = Reimbursement | Mediclaim
 * Returns JSON: { success, fields: { is_bill, vendor, bill_no, bill_date (YYYY-MM-DD), amount, currency, head, description } }
 * The file is only passed on to Gemini; nothing from it is stored here. claim_ocr_log keeps one row per request.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
header('Content-Type: application/json; charset=utf-8');

function rocr_out(bool $ok, array $extra = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => $ok] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn("aid")) rocr_out(false, ['message' => 'Please log in again.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rocr_out(false, ['message' => 'POST only'], 405);

$CFG = require __DIR__ . '/reimbursement_config.php';
$who = $associatenumber ?? '';

// daily limit per person (skipped if the table is missing)
$lim = @pg_query_params($con, "SELECT COUNT(*) FROM claim_ocr_log WHERE associatenumber = $1 AND created_at > NOW() - INTERVAL '1 day'", [$who]);
$logReady = (bool)$lim;
if ($lim && (int)pg_fetch_result($lim, 0, 0) >= (int)$CFG['ocr_per_day']) {
    rocr_out(false, ['message' => 'Bill reading limit reached for today. Please type the details.', 'limited' => true], 429);
}

$f = $_FILES['doc'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) rocr_out(false, ['message' => 'No file received.'], 400);
if ($f['size'] > 8 * 1024 * 1024) rocr_out(false, ['message' => 'The file is too large to read.'], 400);
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) rocr_out(false, ['message' => 'Only photos and PDFs can be read.'], 400);

$apiKey = $_ENV['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY');
if (!$apiKey) rocr_out(false, ['message' => 'Bill reading is not set up.'], 503);
$G = @include __DIR__ . '/chatbot_config.php';
$G = is_array($G) ? $G : [];
$model = $G['model'] ?? 'gemini-2.5-flash';
$apiBase = rtrim($G['api_base'] ?? 'https://generativelanguage.googleapis.com/v1beta', '/');

$medi = ($_POST['type'] ?? '') === 'Mediclaim';
$heads = $medi ? $CFG['mediclaim_bill_types'] : $CFG['heads'];
$headList = implode('; ', $heads);
$prompt = <<<TXT
You read bills, receipts and invoices for an expense claim in India. Read ONLY what is printed; never guess.
Return an empty string (or 0 for amount) for anything missing, cut off or unclear.
- is_bill: true only if this is a bill, receipt, invoice, ticket or payment confirmation.
- vendor: the shop, company, hospital or service that issued it.
- bill_no: the bill / invoice / receipt / ticket number as printed.
- bill_date: the bill date as YYYY-MM-DD.
- amount: the final total paid (grand total including taxes), as a number without currency symbols or commas.
- currency: the 3-letter code, usually INR.
- head: the best matching category from this list, or empty if none fits: $headList
- description: a short description of what was bought or paid for (max 12 words).
TXT;

$body = [
    'contents' => [['role' => 'user', 'parts' => [
        ['text' => $prompt],
        ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode(file_get_contents($f['tmp_name']))]],
    ]]],
    'generationConfig' => [
        'temperature' => 0,
        'responseMimeType' => 'application/json',
        'responseSchema' => [
            'type' => 'OBJECT',
            'properties' => [
                'is_bill' => ['type' => 'BOOLEAN'], 'vendor' => ['type' => 'STRING'], 'bill_no' => ['type' => 'STRING'],
                'bill_date' => ['type' => 'STRING'], 'amount' => ['type' => 'NUMBER'], 'currency' => ['type' => 'STRING'],
                'head' => ['type' => 'STRING'], 'description' => ['type' => 'STRING'],
            ],
            'required' => ['is_bill', 'vendor', 'bill_no', 'bill_date', 'amount', 'currency', 'head', 'description'],
        ],
        'thinkingConfig' => ['thinkingBudget' => 0],
    ],
];
$ch = curl_init("$apiBase/models/$model:generateContent");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey],
    CURLOPT_TIMEOUT => 45, CURLOPT_SSL_VERIFYPEER => (bool)($G['verify_ssl'] ?? true),
]);
$raw = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$data = is_string($raw) ? json_decode($raw, true) : null;
$text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
$x = is_string($text) ? json_decode($text, true) : null;
$ok = $code < 400 && is_array($x);
if ($logReady) @pg_query_params($con, "INSERT INTO claim_ocr_log (associatenumber, ok) VALUES ($1, $2)", [$who, $ok ? 't' : 'f']);
if (!$ok) {
    error_log('reimbursement_ocr: HTTP ' . $code . ' ' . substr((string)$raw, 0, 300));
    rocr_out(false, ['message' => 'Could not read the bill. Please type the details.'], 502);
}

$s = fn($k) => trim((string)($x[$k] ?? ''));
$date = $s('bill_date');
$date = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) && $date <= date('Y-m-d', strtotime('+1 day'))) ? $date : '';
$amount = is_numeric($x['amount'] ?? null) ? round((float)$x['amount'], 2) : 0;
$head = in_array($s('head'), $heads, true) ? $s('head') : '';
rocr_out(true, ['fields' => [
    'is_bill' => (bool)($x['is_bill'] ?? false),
    'vendor' => mb_substr($s('vendor'), 0, 120),
    'bill_no' => mb_substr($s('bill_no'), 0, 60),
    'bill_date' => $date,
    'amount' => $amount > 0 && $amount <= $CFG['max_bill_amount'] ? $amount : 0,
    'currency' => preg_match('/^[A-Z]{3}$/', $s('currency')) ? $s('currency') : 'INR',
    'head' => $head,
    'description' => mb_substr($s('description'), 0, 160),
]]);
