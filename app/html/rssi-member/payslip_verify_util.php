<?php
/**
 * Payslip verification: a signed code in the payslip's QR lets anyone check, without logging in,
 * that a payslip is genuine, without seeing salary details.
 * Used by payslip.php, payslip_pdf.php and the public page ../verify_payslip.php.
 *
 * Secret key: set PAYSLIP_VERIFY_KEY in the server environment (any long random text).
 * If it is not set, a key is derived from the database password, so it still works,
 * but then changing the database password makes older QR codes invalid.
 * Changing PAYSLIP_VERIFY_KEY also makes all earlier QR codes invalid, so set it once and keep it.
 */
if (!function_exists('psv_key')) {
    define('PSV_PUBLIC_URL', 'https://login.rssi.in/verify_payslip.php');

    function psv_key(): string
    {
        $k = $_ENV['PAYSLIP_VERIFY_KEY'] ?? getenv('PAYSLIP_VERIFY_KEY') ?: '';
        if ($k === '') $k = hash('sha256', 'rssi-payslip-verify|' . ($_ENV['DB_PASSWORD'] ?? '') . '|' . ($_ENV['DB_NAME'] ?? ''));
        return $k;
    }

    function psv_b64(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

    /** Raw signature over what the payslip says: reference, pay month and net pay (in paise) */
    function psv_sig(string $ref, $month, $year, float $net): string
    {
        $msg = $ref . '|' . sprintf('%04d%02d', (int)$year, (int)$month) . '|' . (int)round($net * 100);
        return hash_hmac('sha256', $msg, psv_key(), true);
    }

    /** Token carried in the QR link: <ref>.<signature> */
    function psv_token(string $ref, $month, $year, float $net): string
    {
        return $ref . '.' . psv_b64(substr(psv_sig($ref, $month, $year, $net), 0, 12));
    }

    /** Short code printed next to the QR, for typing in by hand, e.g. 7KQ2-9XHM */
    function psv_code(string $ref, $month, $year, float $net): string
    {
        $alpha = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';   // no 0/O or 1/I
        $sig = psv_sig($ref, $month, $year, $net);
        $c = '';
        for ($i = 0; $i < 8; $i++) $c .= $alpha[ord($sig[$i + 16]) % 32];
        return substr($c, 0, 4) . '-' . substr($c, 4);
    }

    function psv_url(string $ref, $month, $year, float $net): string
    {
        return PSV_PUBLIC_URL . '?t=' . rawurlencode(psv_token($ref, $month, $year, $net));
    }

    /** The payslip's facts needed for checking: month, year, issue date, person, net pay. null if not found */
    function psv_load($con, string $ref): ?array
    {
        $r = pg_query_params($con, "SELECT e.payslip_entry_id, e.paymonth, e.payyear, e.payslip_issued_on, e.employeeid, m.fullname,
                   COALESCE(SUM(c.amount) FILTER (WHERE c.components = 'Earning'), 0) - COALESCE(SUM(c.amount) FILTER (WHERE c.components = 'Deduction'), 0) AS net_pay
              FROM payslip_entry e
              LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.employeeid
              LEFT JOIN payslip_component c ON c.payslip_entry_id = e.payslip_entry_id
             WHERE LOWER(e.payslip_entry_id) = LOWER($1)   -- typed in capitals or not, the reference still matches
             GROUP BY e.payslip_entry_id, e.paymonth, e.payyear, e.payslip_issued_on, e.employeeid, m.fullname", [$ref]);
        return ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
    }

    /** "Somnath Saha" -> "S****** S***" */
    function psv_mask_name(?string $name): string
    {
        $out = [];
        foreach (preg_split('/\s+/', trim((string)$name)) as $w) {
            if ($w === '') continue;
            $out[] = mb_substr($w, 0, 1) . str_repeat('*', max(2, mb_strlen($w) - 1));
        }
        return $out ? implode(' ', $out) : '–';
    }

    /**
     * Simple attempt limit kept in small files in the temp folder (no database change).
     * Returns true if this visitor may make another attempt of this kind now.
     */
    function psv_allow(string $bucket, int $max, int $windowSec): bool
    {
        $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $ip = trim(explode(',', $ip)[0]);
        $file = sys_get_temp_dir() . '/psv_' . hash('sha256', $bucket . '|' . $ip . '|' . psv_key()) . '.json';
        $now = time();
        $hits = [];
        if (is_file($file)) $hits = array_filter((array)json_decode((string)@file_get_contents($file), true), fn($t) => $t > $now - $windowSec);
        if (count($hits) >= $max) return false;
        $hits[] = $now;
        @file_put_contents($file, json_encode(array_values($hits)), LOCK_EX);
        return true;
    }
}
