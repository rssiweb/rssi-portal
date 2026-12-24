<?php
// Shared leave helpers for my_leave.php and leaveallo.php.
// Balance = allocated + adjusted − taken (rejected requests don't count), same rule as leave.php.

if (!function_exists('lv_balance')) {
    function lv_balance($con, string $who, string $lyear): array
    {
        $r = pg_query_params($con, "SELECT
                (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Sick Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS sl_used,
                (SELECT COALESCE(SUM(days), 0) FROM leavedb_leavedb WHERE applicantid = $1 AND typeofleave = 'Casual Leave' AND lyear = $2 AND (status IS NULL OR status <> 'Rejected')) AS cl_used,
                (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Sick Leave' AND adj_academicyear = $2) AS sl_adj,
                (SELECT COALESCE(SUM(adj_day), 0) FROM leaveadjustment WHERE adj_applicantid = $1 AND adj_leavetype = 'Casual Leave' AND adj_academicyear = $2) AS cl_adj,
                (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Sick Leave' AND allo_academicyear = $2) AS sl_allo,
                (SELECT COALESCE(SUM(allo_daycount), 0) FROM leaveallocation WHERE allo_applicantid = $1 AND allo_leavetype = 'Casual Leave' AND allo_academicyear = $2) AS cl_allo", [$who, $lyear]);
        $b = $r ? pg_fetch_assoc($r) : [];
        $f = fn($k) => (float)($b[$k] ?? 0);
        return [
            'sl_credit' => $f('sl_allo') + $f('sl_adj'), 'sl_used' => $f('sl_used'), 'sl' => $f('sl_allo') + $f('sl_adj') - $f('sl_used'),
            'cl_credit' => $f('cl_allo') + $f('cl_adj'), 'cl_used' => $f('cl_used'), 'cl' => $f('cl_allo') + $f('cl_adj') - $f('cl_used'),
        ];
    }

    // Leave year runs April to March, e.g. "2026-2027".
    function lv_current_year(): string
    {
        $y = (int)date('Y') - ((int)date('m') <= 3 ? 1 : 0);
        return $y . '-' . ($y + 1);
    }

    function lv_year_options(int $count = 5): array
    {
        $y = (int)explode('-', lv_current_year())[0];
        $out = [];
        for ($i = 0; $i < $count; $i++, $y--) $out[] = $y . '-' . ($y + 1);
        return $out;
    }

    function lv_num($n): string
    {
        return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    }

    function lv_range($a, $b): string
    {
        $a = strtotime((string)$a); $b = strtotime((string)$b);
        if (!$a) return '';
        if (!$b || $a === $b) return date('d M Y', $a);
        return date('Y', $a) === date('Y', $b) ? date('d M', $a) . ' – ' . date('d M Y', $b) : date('d M Y', $a) . ' – ' . date('d M Y', $b);
    }

    function lv_pill($s): string
    {
        $s = $s ?: 'Pending';
        $cls = ['Approved' => 'ok', 'Rejected' => 'bad', 'Pending' => 'wait', 'Under review' => 'wait'][$s] ?? 'muted';
        return '<span class="rm-pill ' . $cls . '">' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
