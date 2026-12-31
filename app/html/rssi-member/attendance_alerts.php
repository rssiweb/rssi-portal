<?php
/**
 * An associate's own attendance items that need attention this month (same rules as attendance_followup.php,
 * from attendance_issues.php). Shown on the home page (attendance_alert_widget.php) and in the notification bell.
 *
 * Days that already have a leave or exception request waiting for approval are left out: the associate has acted.
 * Exceptions can be raised for today or the last ATT_EXCEPTION_WINDOW days, so each item says until when.
 */
require_once __DIR__ . '/attendance_issues.php';

if (!defined('ATT_EXCEPTION_WINDOW')) define('ATT_EXCEPTION_WINDOW', 3);   // days back an exception can be raised (exception-portal.php rule)

if (!function_exists('att_my_open_items')) {

    /** What the associate can do, per issue type: [text, exception sub-type or null, leave link?] */
    function att_self_actions(): array
    {
        return [
            'missout'  => ['Raise a missed-exit exception with your actual exit time.', 'Missed exit', false],
            'absent'   => ['Apply for leave, or raise a missed-entry exception if you were working.', 'Missed entry', true],
            'halfmiss' => ['Half-day leave is applied but no punch is recorded. Raise a missed-entry or missed-exit exception for the hours you worked.', 'Missed entry / exit', false],
            'latehalf' => ['You punched in more than 1 hour late, so this counts as a half day. Apply for half-day leave, or raise a late-entry exception with a valid reason.', 'Late entry', true],
            'late'     => ['Raise a late-entry exception with the reason, if it was justified.', 'Late entry', false],
            'early'    => ['Raise an early-exit exception with the reason, if it was justified.', 'Early exit', false],
        ];
    }

    /**
     * Open items for one associate in the current month, soonest deadline first. In the first days of a month the last
     * days of the previous month are checked too, while their exception window is still open.
     * Each item: date, key, label, sev, action, exc_type, leave, deadline (Y-m-d|null), days_left (int|null), open (bool)
     */
    function att_my_open_items($con, string $aid): array
    {
        static $cache = [];
        if (isset($cache[$aid])) return $cache[$aid];
        $issues = att_issue_defs();
        $acts = att_self_actions();
        $today = date('Y-m-d');
        $items = [];
        $prevFrom = date('Y-m-d', strtotime($today . ' -' . ATT_EXCEPTION_WINDOW . ' days'));   // oldest day still fixable
        $months = substr($prevFrom, 0, 7) < date('Y-m') ? [substr($prevFrom, 0, 7), date('Y-m')] : [date('Y-m')];

        $days = [];
        foreach ($months as $month) {
            $res = @pg_query($con, att_month_query($con, $month, 'Active', '', [$aid]));
            if (!$res) {
                error_log('[attendance_alerts] ' . pg_last_error($con));
                return $cache[$aid] = [];
            }
            while ($r = pg_fetch_assoc($res)) {
                if ($month !== date('Y-m') && $r['attendance_date'] < $prevFrom) continue;   // last month: only days still fixable
                foreach (classifyDay($r, $today) as $key) $days[] = [$r['attendance_date'], $key];
            }
        }
        if (!$days) return $cache[$aid] = [];

        // Days with a request already waiting for approval
        $start = min(date('Y-m-01'), $prevFrom);
        $end = date('Y-m-t');
        $pending = [];
        $lr = @pg_query_params($con, "SELECT fromdate, todate FROM leavedb_leavedb
            WHERE applicantid = $1 AND COALESCE(status, 'Pending') IN ('Pending', 'Under review') AND fromdate <= $3::date AND todate >= $2::date", [$aid, $start, $end]);
        if ($lr) while ($l = pg_fetch_assoc($lr)) {
            for ($d = max($l['fromdate'], $start); $d <= min($l['todate'], $end); $d = date('Y-m-d', strtotime($d . ' +1 day'))) $pending[$d] = true;
        }
        $er = @pg_query_params($con, "SELECT DATE(COALESCE(start_date_time, end_date_time)) AS d FROM exception_requests
            WHERE submitted_by = $1 AND status IN ('Pending', 'Under review')
              AND COALESCE(start_date_time, end_date_time) >= $2::date AND COALESCE(start_date_time, end_date_time) < ($3::date + INTERVAL '1 day')", [$aid, $start, $end]);
        if ($er) while ($e = pg_fetch_assoc($er)) $pending[$e['d']] = true;

        foreach ($days as [$date, $key]) {
            if (isset($pending[$date])) continue;
            $deadline = date('Y-m-d', strtotime($date . ' +' . ATT_EXCEPTION_WINDOW . ' days'));
            $left = (int)floor((strtotime($deadline) - strtotime($today)) / 86400);
            $items[] = [
                'date'      => $date,
                'key'       => $key,
                'label'     => $issues[$key]['label'],
                'sev'       => $issues[$key]['sev'],
                'color'     => $issues[$key]['color'],
                'action'    => $acts[$key][0] ?? $issues[$key]['action'],
                'exc_type'  => $acts[$key][1] ?? null,
                'leave'     => $acts[$key][2] ?? false,
                'deadline'  => $deadline,
                'days_left' => $left,
                'open'      => $left >= 0,      // exception window still open
            ];
        }
        // Still fixable first, soonest deadline first; then the closed ones, latest first
        usort($items, function ($a, $b) {
            if ($a['open'] !== $b['open']) return $a['open'] ? -1 : 1;
            return $a['open'] ? strcmp($a['deadline'], $b['deadline']) : strcmp($b['date'], $a['date']);
        });
        return $cache[$aid] = $items;
    }

    /** "today", "1 day left", "3 days left" */
    function att_left_text(int $left): string
    {
        return $left === 0 ? 'last day today' : ($left === 1 ? '1 day left' : "$left days left");
    }
}
