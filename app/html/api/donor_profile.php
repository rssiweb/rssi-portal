<?php
/*
 * Returning donors on rssi.in/donation-portal (money and items) – JSON, POST form fields:
 *   for = money | items          which details the page needs (money: name, email, PAN, postal address;
 *                                items: name, email, address, city, state, PIN)
 *   lookup       phone, cf-turnstile-response -> masked name / email, missing details, whether an email code can be sent
 *   send_code    phone           -> emails a 6-digit code to the saved email (10 minutes)
 *   verify_code  phone, code     -> full saved details + update_token (1 hour) to change them
 *   save_profile phone, fields, update_token
 *                                (money) saves the donor's details in donation_userdata. Without a token only a donor
 *                                with no email on file may add details that are missing; nothing saved is overwritten.
 * Item donations take the update_token with the form itself (api/item_donation.php). Limits and codes use
 * item_donation_guard (migrations/item_donations.sql).
 */
require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../util/item_donation.php';
require_once __DIR__ . '/../../util/turnstile.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Asia/Kolkata');

function dp_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') dp_out(['ok' => false, 'message' => 'Use POST.'], 405);
if (!idn_ready($con)) dp_out(['ok' => false, 'message' => 'This is not available right now. Please try again later.'], 503);

$ip = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]) ?: (string)($_SERVER['REMOTE_ADDR'] ?? '');
$P = fn(string $k, int $max = 300) => trim(mb_substr((string)($_POST[$k] ?? ''), 0, $max));
$hits = function (string $kind, string $key, int $minutes, string $col = 'ip') use ($con): int {
    $r = pg_query_params($con, "SELECT COUNT(*) FROM item_donation_guard WHERE kind = $1 AND $col = $2 AND created_at > now() - make_interval(mins => $3)", [$kind, $key, $minutes]);
    return $r ? (int)pg_fetch_result($r, 0, 0) : 0;
};
$hit = fn(string $kind, ?string $token = null, ?string $secret = null) =>
    pg_query_params($con, "INSERT INTO item_donation_guard (kind, ip, token, secret) VALUES ($1, $2, $3, $4)", [$kind, $ip, $token, $secret]);
$slow = fn() => dp_out(['ok' => false, 'message' => 'Too many tries. Please wait a few minutes and try again.'], 429);

$for = $P('for', 10) === 'money' ? 'money' : 'items';
$act = $P('action', 20);
$phone = idn_phone($P('phone', 20));

const DP_LABELS = ['name' => 'Full name', 'email' => 'Email', 'id_number' => 'PAN number', 'address' => 'Address', 'city' => 'City', 'state' => 'State', 'pin' => 'PIN code'];

/** Saved details for this page. Money: donation_userdata only (a money donation needs that record). */
function dp_profile($con, string $for, string $phone): ?array
{
    if ($for === 'items') return idn_saved_profile($con, $phone);
    $d = idn_money_row($con, $phone);
    if (!$d) return null;
    $v = fn($k) => trim(html_entity_decode((string)($d[$k] ?? ''), ENT_QUOTES, 'UTF-8'));
    return ['name' => $v('fullname'), 'email' => $v('email'), 'id_number' => $v('id_number'), 'address' => $v('postaladdress')];
}
function dp_missing(string $for, array $p): array
{
    if ($for === 'items') return idn_missing($p);
    $m = [];
    if ($p['name'] === '') $m[] = 'name';
    if (!filter_var($p['email'], FILTER_VALIDATE_EMAIL)) $m[] = 'email';
    if ($p['id_number'] === '') $m[] = 'id_number';
    if (mb_strlen($p['address']) < 5) $m[] = 'address';
    return $m;
}
function dp_public(string $for, array $p): array
{
    $miss = dp_missing($for, $p);
    return ['found' => true, 'name' => idn_mask_name($p['name']), 'email' => idn_mask_email($p['email']),
            'missing' => array_map(fn($k) => ['key' => $k, 'label' => $for === 'money' && $k === 'address' ? 'Postal address' : DP_LABELS[$k]], $miss),
            'has_email' => (bool)filter_var($p['email'], FILTER_VALIDATE_EMAIL)];
}

if ($act === 'lookup') {
    if ($hits('lookup', $ip, 15) >= 12) $slow();
    $hit('lookup');
    if ($phone === '') dp_out(['ok' => false, 'message' => 'Please enter a valid 10-digit contact number.'], 422);
    $ts = ts_verify($_POST['cf-turnstile-response'] ?? '', 'donor-lookup');
    if (!$ts['ok']) dp_out(['ok' => false, 'message' => $ts['message'], 'captcha' => true], 422);
    $p = dp_profile($con, $for, $phone);
    dp_out(['ok' => true] + ($p ? dp_public($for, $p) : ['found' => false]));
}

if ($act === 'send_code') {
    if ($phone === '' || $hits('code', $phone, 15, 'token') >= 3 || $hits('code', $ip, 15) >= 8) $slow();
    $p = dp_profile($con, $for, $phone);
    if (!$p || !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) dp_out(['ok' => false, 'message' => 'We have no email for this number, so a code cannot be sent.'], 422);
    $code = (string)random_int(100000, 999999);
    $hit('code', $phone, password_hash($code, PASSWORD_DEFAULT));
    require_once __DIR__ . '/../../util/email.php';
    sendEmail('item_donation_code', ['name' => htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'), 'code' => $code], $p['email'], false);
    dp_out(['ok' => true, 'email' => idn_mask_email($p['email'])]);
}

if ($act === 'verify_code') {
    $code = preg_replace('/\D/', '', $P('code', 10));
    if ($phone === '' || $hits('code_try', $phone, 15, 'token') >= 6) $slow();
    $hit('code_try', $phone);
    $r = pg_query_params($con, "SELECT id, secret FROM item_donation_guard WHERE kind = 'code' AND token = $1 AND NOT used AND created_at > now() - interval '10 minutes' ORDER BY id DESC LIMIT 1", [$phone]);
    $row = $r ? pg_fetch_assoc($r) : null;
    if (!$row || !password_verify($code, (string)$row['secret'])) dp_out(['ok' => false, 'message' => 'That code is not right or has expired. Please check the email or send a new code.'], 422);
    pg_query_params($con, "UPDATE item_donation_guard SET used = true WHERE id = $1", [$row['id']]);
    $tok = idn_token();
    $hit('update', $tok, $phone);
    dp_out(['ok' => true, 'update_token' => $tok, 'profile' => (dp_profile($con, $for, $phone) ?: []) + ['phone' => $phone]]);
}

if ($act === 'save_profile') {
    if ($for !== 'money') dp_out(['ok' => false, 'message' => 'Invalid request.'], 400);
    if ($phone === '' || $hits('save', $ip, 15) >= 10) $slow();
    $hit('save');
    $d = idn_money_row($con, $phone);
    $p = dp_profile($con, 'money', $phone);
    if (!$d || !$p) dp_out(['ok' => false, 'message' => 'We could not find your details.'], 404);
    $in = ['name' => $P('name', 100), 'email' => mb_strtolower($P('email', 120)), 'id_number' => strtoupper(preg_replace('/\s+/', '', $P('id_number', 20))), 'address' => $P('address', 400)];
    $ut = $P('update_token', 64);
    $ok = $ut !== '' && ($u = pg_query_params($con, "UPDATE item_donation_guard SET used = true WHERE kind = 'update' AND token = $1 AND secret = $2 AND NOT used AND created_at > now() - interval '1 hour' RETURNING id", [$ut, $phone])) && pg_num_rows($u);
    if ($ok) {
        $new = $in;                                                  // verified: everything can change
        $need = ['name', 'email', 'address'];
    } else {
        if ($ut !== '') dp_out(['ok' => false, 'message' => 'Your verification has expired. Please get a new code by email.', 'verify' => true], 422);
        if (filter_var($p['email'], FILTER_VALIDATE_EMAIL)) dp_out(['ok' => false, 'message' => 'Please get the code by email to update your details.', 'verify' => true], 422);
        $new = $p; $need = [];
        foreach (dp_missing('money', $p) as $k) { $new[$k] = $in[$k]; if ($k !== 'id_number') $need[] = $k; }
    }
    foreach ($need as $k) {
        $bad = $k === 'email' ? !filter_var($new['email'], FILTER_VALIDATE_EMAIL) : ($k === 'address' ? mb_strlen($new['address']) < 5 : $new[$k] === '');
        if ($bad) dp_out(['ok' => false, 'message' => 'Please enter ' . strtolower(DP_LABELS[$k] === 'Email' ? 'a valid email' : DP_LABELS[$k]) . '.'], 422);
    }
    if ($new['id_number'] !== '' && !preg_match('/^[A-Z0-9]{5,20}$/', $new['id_number'])) dp_out(['ok' => false, 'message' => 'Please check the PAN number.'], 422);
    // postal address is stored escaped, as the donation form stores it
    $r = pg_query_params($con, "UPDATE donation_userdata SET fullname = $2, email = $3, id_number = NULLIF($4, ''), postaladdress = NULLIF($5, '') WHERE tel = $1",
        [$d['tel'], $new['name'], $new['email'], $new['id_number'], htmlspecialchars($new['address'], ENT_QUOTES, 'UTF-8')]);
    if (!$r) { error_log('[donor_profile] ' . pg_last_error($con)); dp_out(['ok' => false, 'message' => 'Could not save your details. Please try again.'], 500); }
    dp_out(['ok' => true, 'message' => 'Your details are saved.'] + dp_public('money', dp_profile($con, 'money', $phone)));
}

dp_out(['ok' => false, 'message' => 'Invalid request.'], 400);
