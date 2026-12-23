<?php
/**
 * Support tickets: shared rules.
 *  - A ticket that stays Resolved for TK_AUTO_CLOSE_DAYS days is closed automatically (status row by 'system').
 *    Runs when the ticket pages are opened (ticket-dashboard.php, ticket_log.php), so no scheduled job is needed.
 *  - A Closed ticket takes no new comments until someone reopens it.
 */
if (!defined('TK_AUTO_CLOSE_DAYS')) {
    define('TK_AUTO_CLOSE_DAYS', 7);
    define('TK_SYSTEM_USER', 'system');

    /** Close every ticket that has been Resolved for more than TK_AUTO_CLOSE_DAYS days. Returns how many were closed. */
    function tk_auto_close($con): int
    {
        $r = @pg_query($con, "INSERT INTO support_ticket_status (ticket_id, status, updated_by, timestamp)
            SELECT l.ticket_id, 'Closed', '" . TK_SYSTEM_USER . "', NOW()
            FROM (SELECT DISTINCT ON (ticket_id) ticket_id, status, timestamp FROM support_ticket_status ORDER BY ticket_id, timestamp DESC) l
            WHERE l.status = 'Resolved' AND l.timestamp < NOW() - INTERVAL '" . (int)TK_AUTO_CLOSE_DAYS . " days'");
        return $r ? pg_affected_rows($r) : 0;
    }

    /** Latest status of a ticket ('Open' when none is recorded) */
    function tk_current_status($con, string $ticketId): string
    {
        $r = pg_query_params($con, "SELECT status FROM support_ticket_status WHERE ticket_id = $1 ORDER BY timestamp DESC LIMIT 1", [$ticketId]);
        $s = ($r && pg_num_rows($r)) ? pg_fetch_result($r, 0, 0) : null;
        return ($s !== null && $s !== false && $s !== '') ? (string)$s : 'Open';
    }
}
