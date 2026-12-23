<?php
/**
 * Interview slots: shared helpers for api/interview_slots.php, api/signup.php, tap/application_form.php,
 * rssi-member/applicant_profile.php and rssi-member/interview_slots.php. Tables: migrations/interview_slots.sql
 */
if (!defined('ISL_MIN_NOTICE_HOURS')) {
    define('ISL_MIN_NOTICE_HOURS', 24);   // a slot can be picked until this many hours before it starts
    define('ISL_PICKS', 3);               // how many slots an applicant gives

    /** Is the feature set up (migration run)? */
    function isl_ready($con): bool
    {
        static $ok = null;
        if ($ok === null) {
            $r = @pg_query($con, "SELECT to_regclass('public.interview_slots') IS NOT NULL AND to_regclass('public.signup_interview_prefs') IS NOT NULL");
            $ok = $r && pg_fetch_result($r, 0, 0) === 't';
        }
        return $ok;
    }

    /** Is the holiday calendar there (Holiday Management: holidays table)? */
    function isl_has_holidays($con): bool
    {
        static $ok = null;
        if ($ok === null) {
            $r = @pg_query($con, "SELECT to_regclass('public.holidays') IS NOT NULL");
            $ok = $r && pg_fetch_result($r, 0, 0) === 't';
        }
        return $ok;
    }

    /**
     * SQL condition: the slot (alias $s) falls on a regular (not flexi) holiday of the branch that matters.
     * $branchExpr: the applicant's branch for an "all branches" slot.
     */
    function isl_holiday_sql($con, string $s, string $branchExpr): string
    {
        if (!isl_has_holidays($con)) return 'FALSE';
        return "EXISTS (SELECT 1 FROM holidays h WHERE h.holiday_date::date = $s.slot_start::date
                AND NOT COALESCE(h.is_flexi, FALSE) AND h.location::text = COALESCE($s.branch, $branchExpr)::text)";
    }

    /** Open slots an applicant of this branch can pick now, earliest first (not on the branch's holidays) */
    function isl_open_slots($con, ?int $branch): array
    {
        if (!isl_ready($con)) return [];
        $r = pg_query_params(
            $con,
            "SELECT s.id, s.slot_start, s.slot_end, s.branch FROM interview_slots s
             WHERE s.is_open AND s.slot_start > (NOW() AT TIME ZONE 'Asia/Kolkata') + ($1 || ' hours')::interval
               AND (s.branch IS NULL OR s.branch = $2)
               AND NOT " . isl_holiday_sql($con, 's', '$2::int') . "
             ORDER BY s.slot_start, s.id",
            [ISL_MIN_NOTICE_HOURS, $branch]
        );
        return $r ? (pg_fetch_all($r) ?: []) : [];
    }

    /**
     * Check the slot ids an applicant sent. Returns [slots in the given order, error message or null].
     * Exactly ISL_PICKS are needed, or all open ones if fewer are open; none needed when nothing is open.
     */
    function isl_check_choice($con, ?int $branch, $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
        $open = isl_open_slots($con, $branch);
        $byId = [];
        foreach ($open as $s) $byId[(int)$s['id']] = $s;
        $need = min(ISL_PICKS, count($open));
        $picked = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) return [[], 'One of the interview slots you picked is no longer available. Please pick again.'];
            $picked[] = $byId[$id];
        }
        if (count($picked) > ISL_PICKS) return [[], 'Please pick only ' . ISL_PICKS . ' interview slots.'];
        if (count($picked) < $need) return [[], "Please pick $need interview slots when you are available."];
        return [$picked, null];
    }

    /** Replace an applicant's choices */
    function isl_save_prefs($con, string $app, array $slots): void
    {
        pg_query_params($con, "DELETE FROM signup_interview_prefs WHERE application_number = $1", [$app]);
        foreach (array_values($slots) as $i => $s) {
            pg_query_params(
                $con,
                "INSERT INTO signup_interview_prefs (application_number, rank, slot_id, slot_start, slot_end) VALUES ($1, $2, $3, $4, $5)",
                [$app, $i + 1, (int)$s['id'], $s['slot_start'], $s['slot_end']]
            );
        }
    }

    /** An applicant's choices, rank order; each with 'available' (slot still open) and 'holiday' (name, if it is now a holiday) */
    function isl_get_prefs($con, string $app): array
    {
        if (!isl_ready($con)) return [];
        $hol = isl_has_holidays($con)
            ? "(SELECT h.holiday_name FROM holidays h WHERE h.holiday_date::date = p.slot_start::date AND NOT COALESCE(h.is_flexi, FALSE)
                  AND h.location::text = COALESCE(s.branch, g.branch::int)::text LIMIT 1)"
            : "NULL";
        $r = pg_query_params(
            $con,
            "SELECT p.rank, p.slot_id, p.slot_start, p.slot_end, p.updated_on, $hol AS holiday,
                    (s.id IS NOT NULL AND s.is_open AND $hol IS NULL) AS available
             FROM signup_interview_prefs p
             LEFT JOIN interview_slots s ON s.id = p.slot_id
             LEFT JOIN signup g ON g.application_number = p.application_number
             WHERE p.application_number = $1 ORDER BY p.rank",
            [$app]
        );
        return $r ? (pg_fetch_all($r) ?: []) : [];
    }

    /** "Mon, 05 Jan 2027 · 10:00 – 10:30 AM" */
    function isl_label($start, $end): string
    {
        $a = strtotime($start);
        $b = strtotime($end);
        $sameHalf = date('A', $a) === date('A', $b);
        return date('D, d M Y', $a) . ' · ' . date($sameHalf ? 'g:i' : 'g:i A', $a) . ' – ' . date('g:i A', $b);
    }
}
