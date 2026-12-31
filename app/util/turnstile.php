<?php
/*
 * Cloudflare Turnstile – the security check on public forms (one widget for rssi.in, www.rssi.in and login.rssi.in).
 *   ts_site_key()                 public key for the page (Cloudflare's test key when the secret is the test secret)
 *   ts_verify($token, $action)    ['ok' => bool, 'message' => text for the visitor]
 * The secret comes from the environment: TURNSTILE_SECRET_KEY (GitHub secret on the live server, services/.env locally).
 * Locally use Cloudflare's test secret 1x0000000000000000000000000000000AA, which always passes with the test site key.
 * Pages send the token as the form field "cf-turnstile-response" (the widget adds it inside the form).
 */

const TS_SITE_KEY = '0x4AAAAAAHKtjUNJVkGz0_6Z';
const TS_TEST_SITE_KEY = '1x00000000000000000000AA';

function ts_secret(): string
{
    return trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));
}

function ts_site_key(): string
{
    return str_starts_with(ts_secret(), '1x0000') ? TS_TEST_SITE_KEY : TS_SITE_KEY;
}

function ts_ip(): string
{
    $ip = trim(explode(',', (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/** POST to Cloudflare's siteverify; returns the decoded answer or null. */
if (!function_exists('ts_post')) {
    function ts_post(array $fields): ?array
    {
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
        $body = http_build_query($fields);
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                                   CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10]);
            $out = curl_exec($c);
            curl_close($c);
        } else {
            $out = @file_get_contents($url, false, stream_context_create(['http' => [
                'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $body, 'timeout' => 10]]));
        }
        $j = is_string($out) ? json_decode($out, true) : null;
        return is_array($j) ? $j : null;
    }
}

function ts_verify(?string $token, string $action = ''): array
{
    $token = trim((string)$token);
    if ($token === '') return ['ok' => false, 'message' => 'Please complete the security check.'];
    $secret = ts_secret();
    if ($secret === '') {
        error_log('[turnstile] TURNSTILE_SECRET_KEY is not set');
        return ['ok' => false, 'message' => 'The security check is not set up yet. Please try again later.'];
    }
    $r = ts_post(['secret' => $secret, 'response' => mb_substr($token, 0, 2048), 'remoteip' => ts_ip(), 'idempotency_key' => bin2hex(random_bytes(16))]);
    if ($r === null) {
        error_log('[turnstile] could not reach Cloudflare');
        return ['ok' => false, 'message' => 'We could not check the security check just now. Please try again.'];
    }
    if (empty($r['success'])) {
        $codes = implode(',', (array)($r['error-codes'] ?? []));
        if ($codes !== '' && !str_contains($codes, 'timeout-or-duplicate') && !str_contains($codes, 'invalid-input-response')) error_log('[turnstile] ' . $codes);
        return ['ok' => false, 'message' => str_contains($codes, 'timeout-or-duplicate')
            ? 'The security check expired. Please try again.' : 'The security check failed. Please try again.'];
    }
    // the widget's action must match the form (skipped for the test key, which does not return one)
    if ($action !== '' && !empty($r['action']) && $r['action'] !== $action) return ['ok' => false, 'message' => 'The security check failed. Please try again.'];
    return ['ok' => true, 'message' => ''];
}
