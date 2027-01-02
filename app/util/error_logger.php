<?php
/*
 * Error log for every portal (member, student, TAP, iExplore, public pages). Loaded once from bootstrap.php.
 *
 * What it records: crashes (fatal errors), uncaught exceptions, database errors (a failed pg_query raises a warning)
 * and PHP warnings. Deprecation notices and notices are left out; errors hidden on purpose with @ are left out too.
 * Each error is kept once per page per day in app_error_log (seen_count counts repeats); app_error_hits keeps who hit
 * it and when (first 50). Shown in rssi-member/error_log.php. Table: migrations/app_error_log.sql.
 *
 * Safe by design: errors are collected during the request and written at the very end on a separate database
 * connection (so a failed transaction on the page can't lose them); if the table is missing or anything goes wrong
 * here, the page carries on as before. Passwords and form values are never stored – only the names of POST fields –
 * and secrets in the query string (token, password, otp …) are masked.
 *
 * A crash shows "Something went wrong" instead of a blank HTTP 500 page (JSON for API calls); Admin users also see
 * the error itself. A page with its own error display can set $GLOBALS['el_own_output'] = true.
 *
 * Email alerts (settings: rssi-member/error_log_settings.php, tables: migrations/app_error_alerts.sql): when an error
 * is recorded for the first time (or comes back after it was marked fixed), the people chosen in the settings get an
 * email. Errors marked "not an issue" never send one; an hourly limit stops a flood.
 */
if (!function_exists('el_register')) {

    function el_portal(): string
    {
        $p = (string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '');
        foreach (['/rssi-member/' => 'member', '/rssi-student/' => 'student', '/tap/' => 'tap', '/iexplore/' => 'iexplore'] as $k => $v) {
            if (strpos($p, $k) !== false) return $v;
        }
        return PHP_SAPI === 'cli' ? 'cli' : 'public';
    }

    function el_page(): string
    {
        $p = (string)($_SERVER['SCRIPT_NAME'] ?? ($_SERVER['argv'][0] ?? ''));
        return ltrim($p, '/') ?: 'unknown';
    }

    /** [id, name, role] of whoever is signed in (staff, student, applicant …), best effort. */
    function el_user(): array
    {
        $g = $GLOBALS;
        $s = $_SESSION ?? [];
        if (!empty($g['associatenumber'])) return [(string)$g['associatenumber'], (string)($g['fullname'] ?? ''), (string)($g['role'] ?? '')];
        foreach (['sid' => 'Student', 'aid' => '', 'tid' => 'Teacher', 'eid' => ''] as $k => $r) {
            if (!empty($s[$k]) && is_scalar($s[$k])) return [(string)$s[$k], '', $r ?: (string)($s['user_type'] ?? '')];
        }
        return ['', '', ''];
    }

    /** Request URL with secrets in the query string masked. */
    function el_url(): string
    {
        $u = (string)($_SERVER['REQUEST_URI'] ?? '');
        $u = preg_replace('/([?&](?:[^=&]*(?:token|pass|pwd|otp|secret|auth|key|code|sig)[^=&]*)=)[^&#]*/i', '$1***', $u);
        return mb_substr($u, 0, 1000);
    }

    function el_add(string $kind, string $msg, ?string $file = null, ?int $line = null, string $trace = ''): void
    {
        try {
            $buf = &$GLOBALS['__el_buf'];
            if (!is_array($buf)) $buf = [];
            if (count($buf) >= 20) return;                         // one broken loop must not flood the log
            $msg = mb_substr(trim(html_entity_decode(strip_tags($msg), ENT_QUOTES, 'UTF-8')), 0, 4000);   // html_errors adds markup
            $root = dirname(__DIR__);                                // app/
            $f = $file ? str_replace('\\', '/', (string)$file) : null;
            if ($f && strpos($f, $root) === 0) $f = ltrim(substr($f, strlen($root)), '/');
            $norm = preg_replace('/\d+/', '#', $msg);              // ids and numbers don't make a new error
            $fp = md5($kind . '|' . $f . '|' . $line . '|' . el_page() . '|' . $norm);
            if (isset($buf[$fp])) return;
            $buf[$fp] = ['kind' => $kind, 'msg' => $msg, 'file' => $f, 'line' => $line, 'trace' => mb_substr($trace, 0, 6000), 'fp' => $fp];
        } catch (Throwable $e) {
        }
    }

    function el_trace(int $skip = 1): string
    {
        $out = [];
        foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12), $skip) as $i => $t) {
            $out[] = '#' . $i . ' ' . (isset($t['file']) ? basename($t['file']) . ':' . ($t['line'] ?? '?') . ' ' : '') . ($t['class'] ?? '') . ($t['type'] ?? '') . ($t['function'] ?? '') . '()';
        }
        return implode("\n", $out);
    }

    /** Write what was collected (called once, at the end of the request). */
    function el_flush(): void
    {
        $buf = $GLOBALS['__el_buf'] ?? [];
        if (!$buf) return;
        $GLOBALS['__el_buf'] = [];
        try {
            $cs = $GLOBALS['connection_string'] ?? null;
            $c = $cs ? @pg_connect($cs, PGSQL_CONNECT_FORCE_NEW) : null;
            if (!$c) return;
            @pg_query($c, "SET timezone TO 'Asia/Kolkata'");
            $t = @pg_query($c, "SELECT to_regclass('app_error_log') IS NOT NULL");
            if (!$t || pg_fetch_result($t, 0, 0) !== 't') { @pg_close($c); return; }
            [$uid, $uname, $urole] = el_user();
            $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? mb_substr(implode(', ', array_map('strval', array_keys($_POST ?? []))), 0, 1000) : null;
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) { $l = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])); $ip = (string)end($l); }
            $url = el_url(); $method = (string)($_SERVER['REQUEST_METHOD'] ?? (PHP_SAPI === 'cli' ? 'CLI' : ''));
            $new = [];
            foreach ($buf as $e) {
                $was = @pg_query_params($c, "SELECT status FROM app_error_log WHERE fingerprint = $1 AND day = CURRENT_DATE", [$e['fp']]);
                $wasFixed = $was && pg_num_rows($was) && pg_fetch_result($was, 0, 0) === 'fixed';   // marked fixed earlier today and back again
                $r = @pg_query_params($c, "INSERT INTO app_error_log (day, fingerprint, portal, page, kind, message, file, line, trace, url, method, post_fields, user_id, user_name, user_role, reopened)
                        VALUES (CURRENT_DATE, $1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14,
                                EXISTS (SELECT 1 FROM app_error_log WHERE fingerprint = $1 AND status = 'fixed'))
                        ON CONFLICT (fingerprint, day) DO UPDATE SET seen_count = app_error_log.seen_count + 1, last_seen = NOW(),
                            url = EXCLUDED.url, method = EXCLUDED.method, post_fields = EXCLUDED.post_fields,
                            user_id = EXCLUDED.user_id, user_name = EXCLUDED.user_name, user_role = EXCLUDED.user_role,
                            reopened = app_error_log.reopened OR app_error_log.status = 'fixed',
                            status = CASE WHEN app_error_log.status = 'fixed' THEN 'open' ELSE app_error_log.status END
                        RETURNING id, seen_count, (xmax = 0) AS inserted, reopened",
                    [$e['fp'], el_portal(), mb_substr(el_page(), 0, 300), $e['kind'], $e['msg'], $e['file'], $e['line'], $e['trace'] ?: null,
                     $url, $method, $post, $uid ?: null, $uname ?: null, $urole ?: null]);
                if (!$r) continue;
                [$id, $n, $ins, $reo] = pg_fetch_row($r);
                if ($ins === 't' || $wasFixed) $new[] = $e + ['id' => (int)$id, 'reopened' => $reo === 't' || $wasFixed];   // first time today, or back after a fix: may send an alert
                if ((int)$n <= 50) {
                    @pg_query_params($c, "INSERT INTO app_error_hits (error_id, user_id, user_name, url, method, ip) VALUES ($1, $2, $3, $4, $5, $6)",
                        [$id, $uid ?: null, $uname ?: null, $url, $method, $ip ?: null]);
                }
            }
            if (mt_rand(1, 200) === 1) @pg_query($c, "DELETE FROM app_error_log WHERE day < CURRENT_DATE - 90");   // keep 90 days
            if ($new) el_notify($c, $new, ['user' => $uname ?: $uid, 'user_id' => $uid, 'url' => $url, 'method' => $method]);
            @pg_close($c);
        } catch (Throwable $e) {
            error_log('error_logger: could not save: ' . $e->getMessage());
        }
    }

    /** Alert settings with defaults (app_error_settings; edited on rssi-member/error_log_settings.php). */
    function el_alert_defaults(): array
    {
        return ['enabled' => false, 'recipients' => [], 'extra_emails' => [], 'kinds' => ['fatal', 'exception', 'database'],
                'portals' => ['member', 'student', 'tap', 'iexplore', 'public', 'cli'], 'repeat' => 'new', 'max_per_hour' => 20];
    }

    function el_alert_settings($c): ?array
    {
        $t = @pg_query($c, "SELECT to_regclass('app_error_settings') IS NOT NULL AND to_regclass('app_error_mails') IS NOT NULL");
        if (!$t || pg_fetch_result($t, 0, 0) !== 't') return null;
        $r = @pg_query($c, "SELECT settings FROM app_error_settings WHERE id = 1");
        $s = ($r && pg_num_rows($r)) ? (json_decode((string)pg_fetch_result($r, 0, 0), true) ?: []) : [];
        $d = el_alert_defaults();
        return array_merge($d, array_intersect_key($s, $d));
    }

    /** Email addresses of the chosen associates (active only) and the extra addresses. */
    function el_alert_emails($c, array $s): array
    {
        $to = [];
        if ($s['recipients']) {
            $r = @pg_query_params($c, "SELECT email FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[]) AND filterstatus = 'Active' AND COALESCE(email, '') <> ''",
                ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], '', (string)$v) . '"', $s['recipients'])) . '}']);
            while ($r && ($x = pg_fetch_row($r))) $to[] = strtolower(trim($x[0]));
        }
        foreach ($s['extra_emails'] as $e) $to[] = strtolower(trim((string)$e));
        return array_values(array_unique(array_filter($to, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    /** Email the people in the settings about errors recorded for the first time today (one email per request). */
    function el_notify($c, array $new, array $ctx, bool $test = false): array
    {
        try {
            $s = el_alert_settings($c);
            if ($s === null || (!$s['enabled'] && !$test)) return ['sent' => false, 'why' => 'off'];
            $send = [];
            foreach ($new as $e) {
                if (!$test) {
                    if (!in_array($e['kind'], $s['kinds'], true) || !in_array(el_portal(), $s['portals'], true)) continue;
                    // earlier days of the same error: "not an issue" never alerts; "new only" skips known errors unless they came back after a fix
                    $r = @pg_query_params($c, "SELECT COUNT(*) FILTER (WHERE status = 'ignored'), COUNT(*) FROM app_error_log WHERE fingerprint = $1 AND id <> $2", [$e['fp'], $e['id']]);
                    [$ign, $earlier] = $r ? array_map('intval', pg_fetch_row($r)) : [0, 0];
                    if ($ign > 0) continue;
                    if ($s['repeat'] === 'new' && $earlier > 0 && empty($e['reopened'])) continue;
                }
                $send[] = $e;
            }
            if (!$send) return ['sent' => false, 'why' => 'nothing'];
            $to = el_alert_emails($c, $s);
            if (!$to) return ['sent' => false, 'why' => 'no one'];
            $ids = '{' . implode(',', array_map(fn($e) => (int)($e['id'] ?? 0), $send)) . '}';
            if (!$test) {
                $r = @pg_query($c, "SELECT COUNT(*) FROM app_error_mails WHERE NOT skipped AND sent_at > NOW() - interval '1 hour'");
                if ($r && (int)pg_fetch_result($r, 0, 0) >= max(1, (int)$s['max_per_hour'])) {
                    @pg_query_params($c, "INSERT INTO app_error_mails (error_ids, recipients, skipped) VALUES ($1::bigint[], $2, true)", [$ids, count($to)]);
                    return ['sent' => false, 'why' => 'limit'];
                }
            }
            $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            $names = ['fatal' => 'Crash', 'exception' => 'Exception', 'database' => 'Database error', 'warning' => 'Warning'];
            $base = 'https://login.rssi.in/rssi-member/error_log.php';
            $rows = '';
            foreach ($send as $e) {
                $link = $base . '?id=' . (int)($e['id'] ?? 0);
                $rows .= '<div style="border:1px solid #e6e9ef;border-radius:10px;padding:12px 14px;margin:0 0 12px">'
                    . '<div style="font-size:12px;color:#b3261e;font-weight:700;text-transform:uppercase;letter-spacing:.03em">' . $h($names[$e['kind']] ?? $e['kind']) . (!empty($e['reopened']) ? ' · seen again after it was marked fixed' : '') . '</div>'
                    . '<div style="font:13px/1.45 Consolas,Menlo,monospace;white-space:pre-wrap;margin:6px 0;color:#1f2937">' . $h(mb_substr($e['msg'], 0, 700)) . '</div>'
                    . '<table style="font-size:13px;color:#374151;border-collapse:collapse">'
                    . '<tr><td style="padding:2px 12px 2px 0;color:#6b7280">Page</td><td>' . $h(el_page()) . '</td></tr>'
                    . ($e['file'] ? '<tr><td style="padding:2px 12px 2px 0;color:#6b7280">Where</td><td>' . $h($e['file'] . ':' . $e['line']) . '</td></tr>' : '')
                    . '<tr><td style="padding:2px 12px 2px 0;color:#6b7280">URL</td><td>' . $h(trim($ctx['method'] . ' ' . $ctx['url'])) . '</td></tr>'
                    . '<tr><td style="padding:2px 12px 2px 0;color:#6b7280">Who</td><td>' . $h($ctx['user'] !== '' ? $ctx['user'] . ($ctx['user_id'] && $ctx['user_id'] !== $ctx['user'] ? ' (' . $ctx['user_id'] . ')' : '') : 'Not signed in') . '</td></tr>'
                    . '<tr><td style="padding:2px 12px 2px 0;color:#6b7280">When</td><td>' . $h(date('j M Y, g:i:s a')) . '</td></tr>'
                    . '</table>'
                    . (!empty($e['id']) ? '<div style="margin-top:8px"><a href="' . $h($link) . '" style="color:#1d4ab0">Open in the error log</a></div>' : '') . '</div>';
            }
            $first = $send[0];
            $subject = ($test ? 'Test: ' : '') . (count($send) > 1 ? count($send) . ' new errors' : 'New ' . strtolower($names[$first['kind']] ?? 'error')) . ' on ' . el_page();
            require_once __DIR__ . '/email.php';
            sendEmail('error_alert', ['subject' => $h($subject), 'summary' => $h(mb_substr($first['msg'], 0, 150)), 'rows' => $rows,
                'link' => $h($base), 'settings' => $h('https://login.rssi.in/rssi-member/error_log_settings.php')], implode(',', $to), false);
            @pg_query_params($c, "INSERT INTO app_error_mails (error_ids, recipients, skipped, test) VALUES ($1::bigint[], $2, false, $3)", [$ids, count($to), $test ? 't' : 'f']);
            return ['sent' => true, 'to' => count($to)];
        } catch (Throwable $x) {
            error_log('error_logger: alert email failed: ' . $x->getMessage());
            return ['sent' => false, 'why' => 'error'];
        }
    }

    /** "Something went wrong" for the person (JSON for API calls); Admin also sees the error. */
    function el_friendly(string $msg, string $where): void
    {
        if (!empty($GLOBALS['el_own_output']) || PHP_SAPI === 'cli') return;
        $isAdmin = (($GLOBALS['role'] ?? '') === 'Admin');
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $json = strpos($accept, 'application/json') !== false || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || preg_match('/(_api|api_|ajax|fetch_|get_|process_)[^\/]*\.php$/i', el_page());
        $text = 'Something went wrong on this page. It has been reported to the admin team. Please try again.';
        $fresh = !headers_sent();
        if ($fresh) {
            http_response_code(500);
            header('Content-Type: ' . ($json ? 'application/json' : 'text/html') . '; charset=utf-8');
        }
        if ($json) {
            // only when nothing was sent yet – otherwise extra text would break the response the page already started
            if ($fresh) echo json_encode(['success' => false, 'ok' => false, 'status' => 'error', 'message' => $isAdmin ? $text . ' (' . $msg . ' – ' . $where . ')' : $text]);
            return;
        }
        $h = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        echo '<div style="max-width:560px;margin:40px auto;padding:18px 20px;border:1px solid #f3d1cd;background:#fef6f5;border-radius:12px;font:14px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#3c4043">'
            . '<div style="font-weight:700;color:#b3261e;margin-bottom:4px">Something went wrong</div>' . $h($text)
            . ($isAdmin ? '<div style="margin-top:10px;font:12px/1.45 ui-monospace,Consolas,monospace;white-space:pre-wrap;color:#5f6368">' . $h($msg . "\n" . $where) . '</div>' : '')
            . '</div>';
    }

    function el_register(): void
    {
        if (!empty($GLOBALS['__el_on'])) return;
        $GLOBALS['__el_on'] = true;
        set_error_handler(function (int $no, string $str, string $file = '', int $line = 0) {
            if (!(error_reporting() & $no)) return false;           // hidden with @, or not reported
            $kind = preg_match('/^(pg_|PDO)/', $str) || stripos($str, 'SQLSTATE') !== false ? 'database' : 'warning';
            el_add($kind, $str, $file, $line, el_trace(2));
            return false;                                            // PHP still logs it as before
        }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE);
        set_exception_handler(function (Throwable $e) {
            $kind = ($e instanceof PDOException || stripos(get_class($e), 'Doctrine\\DBAL') !== false) ? 'database' : 'exception';
            el_add($kind, get_class($e) . ': ' . $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
            error_log('PHP Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            el_friendly(get_class($e) . ': ' . $e->getMessage(), basename($e->getFile()) . ':' . $e->getLine());
        });
        register_shutdown_function(function () {
            $er = error_get_last();
            if ($er && in_array($er['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)
                && !in_array($er['message'], array_column($GLOBALS['__el_buf'] ?? [], 'msg'), true)) {
                el_add('fatal', $er['message'], $er['file'], $er['line']);
                el_friendly($er['message'], basename($er['file']) . ':' . $er['line']);
            }
            el_flush();
        });
    }
}
