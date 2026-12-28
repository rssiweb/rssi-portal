<?php
/*
 * Automatic fee collection lock.
 * Once per month, the first time any fee page is opened in a new month:
 *   - the new (current) month is opened for collection, and
 *   - every earlier month that is still open is locked.
 * Each change is written to the month's history as "Auto-opened" / "Auto-locked".
 * Manual changes on fee_lock_management.php still work and stay as they are until the next month starts
 * (e.g. reopen March in April for late fees; it is locked again automatically when May starts).
 */
if (!function_exists('fl_auto_sync')) {
    function fl_auto_sync($con): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $month = date('F');
        $year = date('Y');
        $cur = @pg_fetch_assoc(pg_query_params($con, "SELECT action_history FROM fee_collection_lock WHERE month = $1 AND year::text = $2", [$month, $year]));
        if ($cur && strpos((string)$cur['action_history'], 'Auto-opened') !== false) return;   // already done this month

        $now = date('Y-m-d H:i:s');
        pg_query($con, 'BEGIN');
        // Only one request does the change, even if several pages open at the same moment.
        $got = @pg_fetch_result(pg_query($con, "SELECT pg_try_advisory_xact_lock(482101)"), 0, 0) === 't';
        if (!$got) { pg_query($con, 'ROLLBACK'); return; }
        $cur = @pg_fetch_assoc(pg_query_params($con, "SELECT action_history FROM fee_collection_lock WHERE month = $1 AND year::text = $2", [$month, $year]));
        if ($cur && strpos((string)$cur['action_history'], 'Auto-opened') !== false) { pg_query($con, 'COMMIT'); return; }

        $ok = pg_query_params($con, "INSERT INTO fee_collection_lock (month, year, is_locked, locked_by, locked_by_name, locked_at, last_action, action_history)
                VALUES ($1, $2, FALSE, 'system', 'Auto', NULL, NOW(), $3)
                ON CONFLICT (month, year) DO UPDATE SET is_locked = FALSE, locked_by = 'system', locked_by_name = 'Auto', last_action = NOW(),
                    action_history = COALESCE(fee_collection_lock.action_history || '\n', '') || $3",
            [$month, $year, "Auto-opened (new month) on $now"]);
        $ok = $ok && pg_query_params($con, "UPDATE fee_collection_lock SET is_locked = TRUE, locked_by = 'system', locked_by_name = 'Auto', locked_at = NOW(), last_action = NOW(),
                    action_history = COALESCE(action_history || '\n', '') || $1
                WHERE is_locked = FALSE
                  AND (year::int * 12 + EXTRACT(MONTH FROM to_date(month, 'Month'))::int) < ($2::int * 12 + $3::int)",
            ["Auto-locked (month over) on $now", (int)$year, (int)date('n')]);
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    }
}
