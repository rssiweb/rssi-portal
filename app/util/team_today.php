<?php
/*
 * "Team today" card on the home page (rssi-member/home.php), refreshed in place by rssi-member/team_today_api.php.
 *
 * Who counts as "expected by now" follows the attendance rules (attendance_issues.php): a Schedule Hub schedule for
 * today's weekday whose reporting time has passed, joined by today, no approved leave, not a centre holiday (unless
 * made a workday), no approved missed-entry exception. Admins see all centres; Offline Managers their own centre.
 */

function tt_can_see(?string $role): bool
{
    return $role === 'Admin' || $role === 'Offline Manager';
}

/** Everything the card shows. 'failed' => true when the numbers could not be worked out (never claim "everyone is in"). */
function tt_data($con, bool $isAdmin, string $myDepb, bool $canSeeTeam): array
{
    $tz = new DateTimeZone('Asia/Kolkata');   // reporting times are India time
    $now = new DateTime('now', $tz);
    $today = $now->format('Y-m-d');
    $allCentres = $isAdmin || $myDepb === '';
    $d = ['team' => $canSeeTeam, 'scope' => $allCentres ? 'All centres' : 'Your centre', 'onLeave' => [], 'notIn' => [],
          'in' => 0, 'dueNow' => 0, 'dueNowIn' => 0, 'dueLater' => 0, 'failed' => false, 'asof' => $now->format('g:i a')];
    $fail = function (string $what) use ($con, &$d) {
        $d['failed'] = true;
        $msg = '[home] Team today could not be worked out (' . $what . '): ' . pg_last_error($con);
        if (function_exists('el_add')) el_add('warning', $msg); else error_log($msg);
    };

    // on approved leave today
    $lp = [$today]; $ls = '';
    if (!$allCentres) { $lp[] = $myDepb; $ls = ' AND m.depb::text = $2'; }
    $r = @pg_query_params($con, "SELECT DISTINCT ON (l.applicantid) l.applicantid, m.fullname, m.photo, l.halfday
        FROM leavedb_leavedb l JOIN rssimyaccount_members m ON m.associatenumber = l.applicantid
        WHERE l.status = 'Approved' AND \$1::date BETWEEN l.fromdate AND l.todate$ls
        ORDER BY l.applicantid", $lp);
    if ($r) $d['onLeave'] = pg_fetch_all($r) ?: [];
    else $fail('leave');
    if (!$canSeeTeam) return $d;   // the card for everyone else is drawn by home.php from the leave list

    $p = [$today, $now->format('H:i:s')]; $sc = '';
    if (!$allCentres) { $p[] = $myDepb; $sc = ' AND m.depb::text = $3'; }
    // everyone scheduled today, with whether their reporting time has passed and whether they punched in
    $r = @pg_query_params($con, "SELECT m.associatenumber, m.fullname, m.photo, TO_CHAR(s.reporting_time, 'HH12:MI AM') AS rt,
               (s.reporting_time <= \$2::time) AS due_now,
               EXISTS (SELECT 1 FROM attendance a WHERE a.user_id = m.associatenumber AND a.punch_in >= \$1::date AND a.punch_in < (\$1::date + 1)) AS punched
        FROM rssimyaccount_members m
        JOIN LATERAL (SELECT sc.reporting_time FROM associate_schedule_v2 sc
                      WHERE sc.associate_number = m.associatenumber
                        AND sc.workday = (ARRAY['Sun','Mon','Tue','Wed','Thu','Fri','Sat'])[EXTRACT(DOW FROM \$1::date)::int + 1]
                        AND sc.start_date <= \$1::date AND (sc.end_date IS NULL OR sc.end_date >= \$1::date)
                      ORDER BY sc.start_date DESC LIMIT 1) s ON s.reporting_time IS NOT NULL
        WHERE m.filterstatus = 'Active' AND (m.doj IS NULL OR m.doj <= \$1::date)
          AND NOT EXISTS (SELECT 1 FROM leavedb_leavedb l WHERE l.applicantid = m.associatenumber AND l.status = 'Approved' AND \$1::date BETWEEN l.fromdate AND l.todate)
          AND NOT EXISTS (SELECT 1 FROM exception_requests e WHERE e.submitted_by = m.associatenumber AND e.status = 'Approved'
                            AND e.exception_type = 'entry' AND e.sub_exception_type = 'missed-entry' AND DATE(e.start_date_time) = \$1::date)
          AND NOT (EXISTS (SELECT 1 FROM holidays h WHERE h.holiday_date = \$1::date AND h.is_flexi = false AND (h.location IS NULL OR h.location::text = m.depb::text))
                   AND NOT EXISTS (SELECT 1 FROM workday_exceptions w WHERE w.exception_date = \$1::date AND w.is_workday = TRUE AND (w.location_id IS NULL OR w.location_id::text = m.depb::text)))
          $sc
        ORDER BY s.reporting_time, m.fullname", $p);
    // who punched in today at all (also people with no schedule today)
    $ip = [$today]; $is = '';
    if (!$allCentres) { $ip[] = $myDepb; $is = ' AND m.depb::text = $2'; }
    $r2 = @pg_query_params($con, "SELECT COUNT(DISTINCT a.user_id) FROM attendance a JOIN rssimyaccount_members m ON m.associatenumber = a.user_id
                                  WHERE m.filterstatus = 'Active' AND a.punch_in >= \$1::date AND a.punch_in < (\$1::date + 1)$is", $ip);
    if (!$r || !$r2) { $fail('punches'); return $d; }
    $d['in'] = (int)pg_fetch_result($r2, 0, 0);
    foreach (pg_fetch_all($r) ?: [] as $x) {
        $in = $x['punched'] === 't';
        if ($x['due_now'] === 't') { $d['dueNow']++; if ($in) $d['dueNowIn']++; else $d['notIn'][] = $x; }
        elseif (!$in) $d['dueLater']++;
    }
    return $d;
}

/** Inside of the card (everything but the outer tile), so the page and the refresh draw it the same way. */
function tt_card_inner(array $d): string
{
    $h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
    $nL = count($d['onLeave']); $nN = count($d['notIn']);
    $sync = '<button type="button" class="yd-sync" data-tt-sync title="Refresh with the latest punches" aria-label="Refresh"><i class="bi bi-arrow-clockwise"></i></button>';
    $o = '';
    $o .= '<div class="k"><i class="bi bi-people"></i> Team today · ' . $h($d['scope']) . $sync . '</div>';
    if ($d['failed']) {
        $o .= '<div class="v">Couldn\'t check right now</div>';
        $o .= '<div class="s">Try ⟳ again in a moment, or open the In/Out tracker for who is in</div>';
        return $o . '<div class="yd-upd">Tried at ' . $h($d['asof']) . '</div>';
    }
    $btn = fn($n, $label, $list, $cls = '') => $n
        ? '<button type="button" class="yd-num ' . $cls . '" data-tt-list="' . $list . '" aria-expanded="false" title="Show names">' . $n . ' ' . $label . '</button>'
        : '<span>' . $n . ' ' . $label . '</span>';
    $o .= '<div class="v">' . $d['in'] . ' in · ' . $btn($nN, 'not in yet', 'notin', 'yd-warn') . ' · ' . $btn($nL, 'on leave', 'leave') . '</div>';
    if (!$d['dueNow']) $s = 'No one is expected yet';
    elseif ($d['dueNowIn'] === $d['dueNow']) $s = ($d['dueNow'] === 1 ? 'The 1 person' : 'All ' . $d['dueNow']) . ' expected by now ' . ($d['dueNow'] === 1 ? 'is' : 'are') . ' in';
    else $s = $d['dueNowIn'] . ' of ' . $d['dueNow'] . ' expected by now ' . ($d['dueNowIn'] === 1 ? 'is' : 'are') . ' in';
    if ($d['dueLater']) $s .= ' · ' . $d['dueLater'] . ' more expected later today';
    $o .= '<div class="s" title="Expected by now: their Schedule Hub reporting time for today has passed, and they are not on leave or on a centre holiday">' . $h($s) . '</div>';
    if ($nN) {
        $o .= '<ul class="yd-tt-list" data-tt-for="notin" hidden>';
        foreach ($d['notIn'] as $p) $o .= '<li><span>' . $h($p['fullname']) . '</span><span class="t">due ' . $h($p['rt']) . '</span></li>';
        $o .= '</ul>';
    }
    if ($nL) {
        $o .= '<ul class="yd-tt-list" data-tt-for="leave" hidden>';
        foreach ($d['onLeave'] as $p) $o .= '<li><span>' . $h($p['fullname']) . '</span><span class="t">' . ($p['halfday'] == 1 ? 'half day' : 'on leave') . '</span></li>';
        $o .= '</ul>';
    }
    return $o . '<div class="yd-upd">Updated ' . $h($d['asof']) . '</div>';
}
