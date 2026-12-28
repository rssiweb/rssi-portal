<?php
/*
 * Keeps userlog_member (every portal's login history) small: logins older than UL_KEEP_MONTHS are deleted,
 * but each person's most recent login is always kept – Faculty ("last login") and the Portal assistant read it.
 *   ul_daily($con)   at most once a day, from the first login of the day (util/auth_guard.php ag_log_login)
 *   ul_stats($con)   rows, oldest login, how many a clean-up would remove (rssi-member/userlog.php)
 *   ul_cleanup($con) the clean-up itself; returns the number of rows removed
 */
const UL_KEEP_MONTHS = 6;

if (!function_exists('ul_cleanup')) {

    /** Rows a clean-up removes: older than the cut-off, and not the newest login of that person. */
    function ul_old_where(): string
    {
        return "u.logintime < NOW() - make_interval(months => " . (int)UL_KEEP_MONTHS . ")
                AND (u.username IS NULL OR EXISTS (SELECT 1 FROM userlog_member n
                     WHERE n.username = u.username AND (n.logintime > u.logintime OR (n.logintime = u.logintime AND n.id > u.id))))";
    }

    function ul_cleanup($con): int
    {
        $r = @pg_query($con, "DELETE FROM userlog_member u WHERE " . ul_old_where());
        return $r ? pg_affected_rows($r) : 0;
    }

    function ul_stats($con): array
    {
        $r = @pg_query($con, "SELECT COUNT(*) AS total, MIN(logintime) AS oldest,
                                     (SELECT COUNT(*) FROM userlog_member u WHERE " . ul_old_where() . ") AS old
                              FROM userlog_member");
        $x = $r ? pg_fetch_assoc($r) : null;
        return ['total' => (int)($x['total'] ?? 0), 'oldest' => $x['oldest'] ?? null, 'old' => (int)($x['old'] ?? 0),
                'cutoff' => date('Y-m-d', strtotime('-' . UL_KEEP_MONTHS . ' months'))];
    }

    /** Once a day is enough: a small marker file holds the date of the last run. */
    function ul_daily($con): void
    {
        $flag = rtrim(sys_get_temp_dir(), '/\\') . '/rssi_userlog_cleanup';
        $today = date('Y-m-d');
        if (@file_get_contents($flag) === $today) return;
        @file_put_contents($flag, $today);
        ul_cleanup($con);
    }
}
