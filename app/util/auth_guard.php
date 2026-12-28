<?php
/**
 * Login protection for rssi-member (index.php password + email code, 2fa_verification.php Authenticator code).
 *
 *   ag_blocked()       too many failed tries for this email recently?
 *   ag_fail()          record a failed try
 *   ag_clear()         forget failed tries after a success
 *   ag_totp_fresh()    an Authenticator code can be used only once (no replay inside its 30-second window)
 *   ag_login()         finish a login: new session id, then mark the session as logged in
 *
 * Tries are kept in auth_attempts / twofa_used_codes (migrations/login_security.sql).
 * Until that migration has been run, the same limits are kept in the session instead, so login keeps working.
 */

if (!function_exists('ag_blocked')) {

    define('AG_WINDOW_MIN', 15);                 // minutes a failed try counts for
    define('AG_LIMITS', [
        'password'  => 5,                        // wrong passwords per email
        'totp'      => 5,                        // wrong Authenticator codes per email
        'email_otp' => 10,                       // wrong email codes per email (each code also allows 5)
        'otp_send'  => 5,                        // email codes sent per email
        'password_ip' => 30,                     // wrong passwords from one IP address, across all accounts
    ]);

    function ag_key(string $email): string
    {
        return strtolower(trim($email));
    }

    /** Does the table exist? Checked once per request. */
    function ag_db($con): bool
    {
        static $ok = null;
        if ($ok === null) {
            $r = @pg_query($con, "SELECT to_regclass('public.auth_attempts') IS NOT NULL AND to_regclass('public.twofa_used_codes') IS NOT NULL");
            $ok = $r && pg_fetch_result($r, 0, 0) === 't';
        }
        return $ok;
    }

    function ag_count($con, string $email, string $kind): int
    {
        $k = ag_key($email);
        if (ag_db($con)) {
            $r = @pg_query_params($con, "SELECT COUNT(*) FROM auth_attempts WHERE email = $1 AND kind = $2 AND at > NOW() - ($3 || ' minutes')::interval",
                [$k, $kind, AG_WINDOW_MIN]);
            if ($r) return (int)pg_fetch_result($r, 0, 0);
        }
        $list = array_filter($_SESSION['ag'][$kind][$k] ?? [], fn($t) => $t > time() - AG_WINDOW_MIN * 60);
        $_SESSION['ag'][$kind][$k] = array_values($list);
        return count($list);
    }

    function ag_blocked($con, string $email, string $kind): bool
    {
        return ag_count($con, $email, $kind) >= (AG_LIMITS[$kind] ?? 5);
    }

    function ag_fail($con, string $email, string $kind): void
    {
        $k = ag_key($email);
        if (ag_db($con) && @pg_query_params($con, "INSERT INTO auth_attempts (email, kind, ip) VALUES ($1, $2, $3)", [$k, $kind, ag_ip() ?: ($_SERVER['REMOTE_ADDR'] ?? '')])) return;
        $_SESSION['ag'][$kind][$k][] = time();
    }

    function ag_clear($con, string $email, string $kind): void
    {
        $k = ag_key($email);
        if (ag_db($con)) @pg_query_params($con, "DELETE FROM auth_attempts WHERE email = $1 AND kind = $2", [$k, $kind]);
        unset($_SESSION['ag'][$kind][$k]);
    }

    /** true the first time a code's 30-second step is used for this email, false if it was used already */
    function ag_totp_fresh($con, string $email, int $step): bool
    {
        $k = ag_key($email);
        if (ag_db($con)) {
            @pg_query_params($con, "DELETE FROM twofa_used_codes WHERE used_at < NOW() - INTERVAL '1 day'", []);
            $r = @pg_query_params($con, "INSERT INTO twofa_used_codes (email, timestep) VALUES ($1, $2) ON CONFLICT DO NOTHING RETURNING 1", [$k, $step]);
            if ($r) return pg_num_rows($r) === 1;
        }
        if (($_SESSION['ag_totp_step'][$k] ?? -1) >= $step) return false;
        $_SESSION['ag_totp_step'][$k] = $step;
        return true;
    }

    /** How long to wait, for messages */
    function ag_wait_text(): string
    {
        return AG_WINDOW_MIN . ' minutes';
    }

    /**
     * For the other portals' login pages (student, TAP, iExplore, recruiters): returns a message when this account,
     * or this network, has too many recent wrong passwords; null when the visitor may try.
     * $account is prefixed per portal (e.g. 'tap:') except member emails, which share the member portal's counter.
     */
    function ag_login_blocked($con, string $account): ?string
    {
        if (ag_blocked($con, $account, 'password')) return 'Too many failed attempts. Please wait ' . ag_wait_text() . ' and try again, or reset your password.';
        $ip = ag_ip();
        if ($ip !== '' && ag_blocked($con, 'ip:' . $ip, 'password_ip')) return 'Too many failed login attempts from your network. Please wait ' . ag_wait_text() . ' and try again.';
        return null;
    }

    /** Count one wrong password for this account and this network. */
    function ag_login_failed($con, string $account): void
    {
        ag_fail($con, $account, 'password');
        $ip = ag_ip();
        if ($ip !== '') ag_fail($con, 'ip:' . $ip, 'password_ip');
    }

    /**
     * The visitor's IP address, or '' when it cannot be trusted.
     * The portal runs behind the server's own proxy (Docker network), so REMOTE_ADDR is a private address and the proxy
     * appends the visitor's address as the LAST entry of X-Forwarded-For (earlier entries can be faked by the visitor).
     * A request that reaches the container directly has a public REMOTE_ADDR, which is used as it is.
     */
    function ag_ip(): string
    {
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $public = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($public) return $remote;
        $xff = array_values(array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')))));
        $last = end($xff);
        return ($last && filter_var($last, FILTER_VALIDATE_IP)) ? $last : '';
    }

    /** Record the login in userlog_member (same columns as before, now as a safe query). */
    function ag_log_login($con, string $email): void
    {
        @pg_query_params($con, "INSERT INTO userlog_member VALUES (DEFAULT, $1, $2, $3)", [$email, ag_ip() ?: ($_SERVER['REMOTE_ADDR'] ?? ''), date('Y-m-d H:i:s')]);
        // once a day: drop logins older than 6 months, keeping each person's latest (util/userlog_cleanup.php)
        require_once __DIR__ . '/userlog_cleanup.php';
        ul_daily($con);
    }

    /** Finish a login: a new session id (so a session id known before login is useless), then log the person in. */
    function ag_login($con, string $email): void
    {
        $keep = [];
        foreach (['login_redirect', 'login_redirect_params'] as $k) if (isset($_SESSION[$k])) $keep[$k] = $_SESSION[$k];
        session_regenerate_id(true);
        unset($_SESSION['otp_verification_user'], $_SESSION['ag'], $_SESSION['ag_totp_step'], $_SESSION['ag_otp_sent_at']);
        foreach ($keep as $k => $v) $_SESSION[$k] = $v;
        $_SESSION['aid'] = $email;
        ag_log_login($con, $email);
    }

    /** Where to go after login: only a page of this site, with its query string built safely. */
    function ag_redirect_after_login(): string
    {
        $to = 'home.php';
        $path = (string)($_SESSION['login_redirect'] ?? '');
        if ($path !== '' && preg_match('~^/[A-Za-z0-9_\-./]*\.php$~', $path) && strpos($path, '//') === false && strpos($path, '..') === false) {
            $params = is_array($_SESSION['login_redirect_params'] ?? null) ? $_SESSION['login_redirect_params'] : [];
            $to = $path . ($params ? '?' . http_build_query($params) : '');
        }
        unset($_SESSION['login_redirect'], $_SESSION['login_redirect_params']);
        return $to;
    }
}
