<?php
/**
 * Gems: one balance for everything people can spend gems on.
 *
 *   earned   = certificate.gems awarded to the person
 *   voucher  = voucher / bank requests in `gems` (redeem_gems.php), not rejected
 *   mart     = Gems Mart orders in orders + order_items (gems-mart.php), not refunded
 *   balance  = earned - voucher - mart
 *
 * Used by gems-mart.php, redeem_gems.php and the portal assistant (chatbot_actions.php, chatbot_tools.php),
 * so a gem can only be spent once.
 */
if (!defined('GEMS_MIN_TO_REDEEM')) define('GEMS_MIN_TO_REDEEM', 1000);   // balance needed before anything can be redeemed
if (!defined('GEMS_MIN_SERVICE_YEARS')) define('GEMS_MIN_SERVICE_YEARS', 1); // years since joining, for Gems Mart orders

if (!function_exists('gems_balance')) {
    /** ['earned' => float, 'voucher' => float, 'mart' => float, 'spent' => float, 'balance' => float]; $who = null for everyone */
    function gems_balance($con, ?string $who): array
    {
        $one = function (string $sql, array $p) use ($con) {
            $r = @pg_query_params($con, $sql, $p);
            return $r ? (float)pg_fetch_result($r, 0, 0) : 0.0;
        };
        $all = ($who === null || $who === '');
        $p = $all ? [] : [$who];
        $earned = $one("SELECT COALESCE(SUM(gems), 0) FROM certificate" . ($all ? '' : " WHERE awarded_to_id = $1"), $p);
        $voucher = $one("SELECT COALESCE(SUM(redeem_gems_point), 0) FROM gems WHERE (reviewer_status IS NULL OR reviewer_status <> 'Rejected')" . ($all ? '' : " AND user_id = $1"), $p);
        $mart = gems_mart_spent($con, $who);
        return ['earned' => $earned, 'voucher' => $voucher, 'mart' => $mart, 'spent' => $voucher + $mart, 'balance' => $earned - $voucher - $mart];
    }

    /** Gems spent in Gems Mart (refunded items excluded); $who = null for everyone */
    function gems_mart_spent($con, ?string $who): float
    {
        $all = ($who === null || $who === '');
        $r = @pg_query_params($con, "SELECT COALESCE(SUM(oi.product_points), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                                     WHERE (oi.status IS NULL OR oi.status <> 'Refunded')" . ($all ? '' : " AND o.order_by = $1"), $all ? [] : [$who]);
        return $r ? (float)pg_fetch_result($r, 0, 0) : 0.0;
    }
}
