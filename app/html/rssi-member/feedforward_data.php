<?php

/**
 * Feedforward – data layer
 * ------------------------------------------------------------------
 * getFeedforwardData($con, $associatenumber, $startDate, $endDate)
 * returns every metric for ONE associate (the appraisee) for the
 * appraisal period. All queries are parameterised.
 *
 * Each metric is computed independently: if one query fails (e.g. a
 * column name differs in your DB) only that tile shows an error, the
 * rest of the screen still loads.
 */

/* ===================== CONFIG – adjust to your schema ===================== */
$FEEDFORWARD_CONFIG = [
    // wbt.is_mandatory = true  -> mandatory course ("Mark as Mandatory Course" on the WBT admin page)
    'wbt_mandatory_condition' => "COALESCE(w.is_mandatory, false) = true",

    // wbt.type = Internal / External. Mandatory courses are excluded here because they
    // already have their own tile. Remove the "AND NOT ..." part to count them as well.
    'wbt_internal_condition'  => "w.type = 'Internal' AND COALESCE(w.is_mandatory, false) = false",
    'wbt_external_condition'  => "w.type = 'External' AND COALESCE(w.is_mandatory, false) = false",

    // certificate.badge_name values counted as Appreciations / Awards
    'appreciation_badges' => ['Certificate Of Appreciation', 'Certificate Of Appreciation (Smile)'],
    'award_badges'        => ['Learning Achievement Award', 'Service & Commitment Award'],

    // archive.verification_status values NOT counted as a certification
    'certification_excluded_status' => ['Rejected'],

    // Blog portal: blog_users.email = rssimyaccount_members.email, blog_posts.author_id = blog_users.id
    'blog' => [
        'title_col'   => 'title',        // column in blog_posts
        'date_col'    => 'created_at',   // column in blog_posts used for the date range
        'status_ok'   => 'published',
    ],

    // Allocation index colour thresholds (%)
    'allocation_green'  => 90,
    'allocation_orange' => 75,
];
/* ========================================================================= */

/**
 * Split a date range into 4-month periods: Apr-Jul, Aug-Nov, Dec-Mar (clipped to the range).
 * Returns [['key' => 'YYYY-MM-DD', 'label' => 'Apr-Jul 2025', 'start' => ..., 'end' => ...], ...]
 */
function ff_periods($start, $end)
{
    $y = (int)date('Y', strtotime($start));
    $m = (int)date('n', strtotime($start));
    if ($m >= 4 && $m <= 7)      $bs = "$y-04-01";
    elseif ($m >= 8 && $m <= 11) $bs = "$y-08-01";
    elseif ($m == 12)            $bs = "$y-12-01";
    else                         $bs = ($y - 1) . "-12-01";

    $out = [];
    while ($bs <= $end) {
        $be   = date('Y-m-t', strtotime($bs . ' +3 months'));
        $from = max($bs, $start);
        $to   = min($be, $end);
        if (date('Y-m', strtotime($from)) === date('Y-m', strtotime($to))) {
            $label = date('M Y', strtotime($from));
        } elseif (date('Y', strtotime($from)) === date('Y', strtotime($to))) {
            $label = date('M', strtotime($from)) . '-' . date('M Y', strtotime($to));
        } else {
            $label = date('M Y', strtotime($from)) . '-' . date('M Y', strtotime($to));
        }
        $out[] = ['key' => $bs, 'label' => $label, 'start' => $from, 'end' => $to];
        $bs = date('Y-m-d', strtotime($bs . ' +4 months'));
    }
    return $out;
}

function ff_query($con, $sql, $params)
{
    $res = @pg_query_params($con, $sql, $params);
    if ($res === false) {
        error_log('[feedforward] ' . pg_last_error($con));
        throw new RuntimeException('Query failed');
    }
    return pg_fetch_all($res) ?: [];
}

function ff_date($v, $withTime = false)
{
    if (empty($v)) return '-';
    return strtoupper(date($withTime ? 'd-M-y h:i A' : 'd-M-y', strtotime($v)));
}

function ff_num($n)
{
    $n = round((float)$n, 2);
    return (floor($n) == $n) ? (string)(int)$n : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

/** Wraps a metric builder so one failure doesn't kill the whole screen */
function ff_safe($key, $label, callable $fn)
{
    try {
        $tile = $fn();
        $tile['key'] = $key;
        $tile['label'] = $label;
        return $tile;
    } catch (Throwable $e) {
        return [
            'key' => $key,
            'label' => $label,
            'type' => 'count',
            'display' => '!',
            'status' => 'secondary',
            'description' => 'This metric could not be loaded. Please contact support.',
            'error' => true,
        ];
    }
}

function ff_count_tile($count, $description, $details)
{
    return [
        'type'        => 'count',
        'value'       => $count,
        'display'     => $count > 0 ? ff_num($count) : '-',
        'status'      => 'info',
        'description' => $description,
        'details'     => $count > 0 ? $details : null,
    ];
}

function getFeedforwardData($con, $assoc, $startDate, $endDate)
{
    global $FEEDFORWARD_CONFIG;
    $cfg = $FEEDFORWARD_CONFIG;

    // Data can't exist beyond today – use this for "as of" checks
    $asOf = min($endDate, date('Y-m-d'));
    $base = [$assoc, $startDate, $endDate];

    /* ---------------- COMPLIANCE ---------------- */

    $mandatory = ff_safe('mandatory_training', 'Compliance to Mandatory Trainings', function () use ($con, $assoc, $asOf, $cfg) {
        $sql = "
            WITH mand AS (
                SELECT w.courseid, w.coursename, w.validity, w.passingmarks
                FROM wbt w
                WHERE {$cfg['wbt_mandatory_condition']}
            ),
            passes AS (
                SELECT ws.courseid, MAX(ws.timestamp) AS last_pass
                FROM wbt_status ws
                JOIN wbt w ON w.courseid = ws.courseid
                WHERE ws.associatenumber = $1
                  AND ROUND(ws.f_score * 100, 2) >= w.passingmarks
                  AND ws.timestamp::date <= $2::date
                GROUP BY ws.courseid
            )
            SELECT m.courseid, m.coursename, p.last_pass,
                   CASE WHEN p.last_pass IS NOT NULL AND m.validity IS NOT NULL
                        THEN p.last_pass + (m.validity || ' years')::interval END AS valid_upto,
                   CASE
                       WHEN p.last_pass IS NULL THEN 'Not completed'
                       WHEN m.validity IS NOT NULL
                        AND (p.last_pass + (m.validity || ' years')::interval)::date < $2::date THEN 'Expired'
                       ELSE 'Completed'
                   END AS status
            FROM mand m
            LEFT JOIN passes p ON p.courseid = m.courseid
            ORDER BY m.coursename";
        $rows = ff_query($con, $sql, [$assoc, $asOf]);

        $total = count($rows);
        $done  = count(array_filter($rows, fn($r) => $r['status'] === 'Completed'));
        $pct   = $total > 0 ? round($done / $total * 100) : null;

        $detailRows = [];
        foreach ($rows as $i => $r) {
            $detailRows[] = [$i + 1, $r['coursename'] . ' (' . $r['courseid'] . ')', ff_date($r['last_pass']), ff_date($r['valid_upto']), $r['status']];
        }

        return [
            'type'        => 'percent',
            'value'       => $pct,
            'display'     => $pct === null ? '-' : $pct . '%',
            'status'      => $pct === null ? 'secondary' : ($pct >= 100 ? 'success' : ($pct > 0 ? 'warning' : 'danger')),
            'description' => "This indicates % completion of assigned mandatory trainings ($done of $total) that are valid as of " . ff_date($asOf) . '.',
            'details'     => $total ? [
                'title'    => 'Mandatory Trainings',
                'subtitle' => 'Status of each mandatory training as of ' . ff_date($asOf),
                'columns'  => ['Sr. No.', 'Course Name(ID)', 'Last Completed On', 'Valid Upto', 'Status'],
                'rows'     => $detailRows,
            ] : null,
        ];
    });

    $allocation = ff_safe('allocation_index', 'Allocation Index', function () use ($con, $base, $cfg) {
        // Same logic as the Timesheet report (attendance % of scheduled working days),
        // limited to the appraisal period. Only completed days are counted (today excluded).
        $sql = "
            WITH p AS (
                SELECT $1::text AS assoc, $2::date AS d_from,
                       LEAST($3::date, CURRENT_DATE - 1) AS d_to
            ),
            m AS (
                SELECT r.associatenumber, r.doj, r.effectivedate, r.depb, r.engagement
                FROM rssimyaccount_members r, p
                WHERE r.associatenumber = p.assoc
            ),
            -- day grid limited to the member's active window (DOJ .. effective date)
            grid AS (
                SELECT gs::date AS d,
                       CASE EXTRACT(DOW FROM gs)
                           WHEN 1 THEN 'Mon' WHEN 2 THEN 'Tue' WHEN 3 THEN 'Wed'
                           WHEN 4 THEN 'Thu' WHEN 5 THEN 'Fri' WHEN 6 THEN 'Sat'
                           WHEN 0 THEN 'Sun' END AS wd
                FROM p, m, generate_series(
                    GREATEST(p.d_from, m.doj),
                    LEAST(p.d_to, COALESCE(m.effectivedate, p.d_to)),
                    INTERVAL '1 day') gs
            ),
            -- first schedule version of the associate (used for dates before any schedule existed)
            first_ver AS (
                SELECT MIN(s.start_date) AS fv
                FROM associate_schedule_v2 s, p
                WHERE s.associate_number = p.assoc
            ),
            -- schedule in force on each date = latest version for that weekday;
            -- dates before the first schedule use the first schedule, so the whole period is covered
            day_sched AS (
                SELECT DISTINCT ON (g.d) g.d, s.reporting_time
                FROM grid g
                JOIN p ON TRUE
                CROSS JOIN first_ver f
                JOIN associate_schedule_v2 s
                  ON s.associate_number = p.assoc
                 AND s.workday = g.wd
                 AND (
                       (s.start_date <= g.d AND (s.end_date IS NULL OR s.end_date >= g.d))
                    OR (g.d < f.fv AND s.start_date = f.fv)
                 )
                ORDER BY g.d, s.start_date DESC
            ),
            punch AS (
                SELECT DATE(a.punch_in) AS d, MIN(a.punch_in) AS pin,
                       CASE WHEN COUNT(*) = 1 THEN NULL ELSE MAX(a.punch_in) END AS pout
                FROM attendance a, p
                WHERE a.user_id = p.assoc AND a.punch_in >= p.d_from AND a.punch_in < p.d_to + 1
                GROUP BY DATE(a.punch_in)
            ),
            ent AS (
                SELECT DATE(e.start_date_time) AS d,
                       MIN(e.start_date_time) FILTER (WHERE e.sub_exception_type = 'missed-entry') AS missed
                FROM exception_requests e, p
                WHERE e.submitted_by = p.assoc AND e.status = 'Approved' AND e.exception_type = 'entry'
                  AND e.start_date_time >= p.d_from AND e.start_date_time < p.d_to + 1
                GROUP BY DATE(e.start_date_time)
            ),
            ext AS (
                SELECT DATE(e.end_date_time) AS d, MIN(e.end_date_time) AS exit_time
                FROM exception_requests e, p
                WHERE e.submitted_by = p.assoc AND e.status = 'Approved' AND e.exception_type = 'exit'
                  AND e.end_date_time >= p.d_from AND e.end_date_time < p.d_to + 1
                GROUP BY DATE(e.end_date_time)
            ),
            lv AS (
                SELECT g.d,
                       MAX(CASE WHEN l.halfday = 0 THEN 1 ELSE 0 END) AS full_lv,
                       MAX(CASE WHEN l.halfday = 1 THEN 1 ELSE 0 END) AS half_lv
                FROM leavedb_leavedb l
                JOIN p ON l.applicantid = p.assoc
                JOIN grid g ON g.d BETWEEN l.fromdate AND l.todate
                WHERE l.status = 'Approved'
                GROUP BY g.d
            ),
            day AS (
                SELECT g.d,
                       COALESCE(ent.missed, punch.pin)     AS eff_in,
                       COALESCE(ext.exit_time, punch.pout) AS eff_out,
                       COALESCE(lv.full_lv, 0)             AS full_lv,
                       COALESCE(lv.half_lv, 0)             AS half_lv,
                       (ds.reporting_time IS NOT NULL
                        AND NOT (
                            EXISTS (SELECT 1 FROM holidays h, m
                                     WHERE h.is_flexi = false AND h.holiday_date = g.d
                                       AND (h.location IS NULL OR h.location = m.depb))
                            AND NOT EXISTS (SELECT 1 FROM workday_exceptions w, m
                                     WHERE w.is_workday = TRUE AND w.exception_date = g.d
                                       AND (w.location_id IS NULL OR w.location_id = m.depb))
                        )) AS scheduled
                FROM grid g
                LEFT JOIN day_sched ds ON ds.d = g.d
                LEFT JOIN punch ON punch.d = g.d
                LEFT JOIN ent   ON ent.d   = g.d
                LEFT JOIN ext   ON ext.d   = g.d
                LEFT JOIN lv    ON lv.d    = g.d
            )
            SELECT (SELECT engagement FROM m) AS engagement,
                   (SELECT d_to FROM p) AS counted_upto,
                   MIN(d) FILTER (WHERE scheduled) AS sched_start,
                   MAX(d) FILTER (WHERE scheduled) AS sched_end,
                   COUNT(*) FILTER (WHERE scheduled) AS scheduled_days,
                   COALESCE(SUM(CASE WHEN scheduled AND full_lv = 0
                                      AND eff_in IS NOT NULL AND eff_out IS NOT NULL
                                     THEN CASE WHEN half_lv = 1 THEN 0.5 ELSE 1 END
                                     ELSE 0 END), 0) AS days_worked,
                   COALESCE(SUM(CASE WHEN scheduled AND full_lv = 1 THEN 1
                                     WHEN scheduled AND half_lv = 1 THEN 0.5
                                     ELSE 0 END), 0) AS leave_taken,
                   COALESCE(SUM(CASE WHEN scheduled AND eff_in IS NULL AND full_lv = 0
                                     THEN CASE WHEN half_lv = 1 THEN 0.5 ELSE 1 END
                                     ELSE 0 END), 0) AS absent_days,
                   COUNT(*) FILTER (WHERE scheduled AND full_lv = 0
                                      AND eff_in IS NOT NULL AND eff_out IS NULL) AS missing_punch_out
            FROM day";
        // Run the same calculation for each 4-month period (Apr-Jul, Aug-Nov, Dec-Mar);
        // the tile value is the total of all periods = the whole appraisal period.
        [$assoc, $start, $end] = $base;
        $rows  = [];
        $total = ['scheduled' => 0, 'worked' => 0.0, 'leave' => 0.0, 'absent' => 0.0, 'missing' => 0, 'starts' => [], 'ends' => []];
        $isMember = false;
        $upto = null;
        foreach (ff_periods($start, $end) as $p) {
            $r = ff_query($con, $sql, [$assoc, $p['start'], $p['end']])[0] ?? [];
            $isMember  = $isMember || (($r['engagement'] ?? '') === 'Member');
            $scheduled = (int)($r['scheduled_days'] ?? 0);
            $worked    = (float)($r['days_worked'] ?? 0);
            $pPct      = $scheduled > 0 ? round($worked / $scheduled * 100, 2) : null;
            $rows[] = [
                ff_date($r['sched_start'] ?? null),
                ff_date($r['sched_end'] ?? null),
                $scheduled,
                ff_num($worked),
                ff_num($r['leave_taken'] ?? 0),
                ff_num($r['absent_days'] ?? 0),
                (int)($r['missing_punch_out'] ?? 0),
                $pPct === null ? '-' : ff_num($pPct) . '%',
            ];
            $total['scheduled'] += $scheduled;
            $total['worked']    += $worked;
            $total['leave']     += (float)($r['leave_taken'] ?? 0);
            $total['absent']    += (float)($r['absent_days'] ?? 0);
            $total['missing']   += (int)($r['missing_punch_out'] ?? 0);
            if (!empty($r['sched_start'])) $total['starts'][] = $r['sched_start'];
            if (!empty($r['sched_end']))   $total['ends'][]   = $r['sched_end'];
            if ($p['start'] <= date('Y-m-d', strtotime('-1 day')) && !empty($r['counted_upto'])) $upto = $r['counted_upto'];
        }

        $scheduled = $isMember ? 0 : $total['scheduled'];
        $pct       = $scheduled > 0 ? round($total['worked'] / $scheduled * 100, 2) : null;
        if ($isMember) $rows = [];
        $hasTotal = count($rows) > 1 || $isMember;
        if ($hasTotal) {
            $rows[] = [
                ff_date($total['starts'] ? min($total['starts']) : null),
                ff_date($total['ends'] ? max($total['ends']) : null),
                $scheduled,
                ff_num($total['worked']),
                ff_num($total['leave']),
                ff_num($total['absent']),
                $total['missing'],
                $pct === null ? '-' : ff_num($pct) . '%',
            ];
        }

        return [
            'type'        => 'percent',
            'value'       => $pct,
            'display'     => $pct === null ? '-' : ff_num($pct) . '%',
            'status'      => $pct === null ? 'secondary'
                : ($pct >= $cfg['allocation_green'] ? 'success' : ($pct >= $cfg['allocation_orange'] ? 'warning' : 'danger')),
            'description' => 'Days worked as a % of scheduled workdays in the appraisal period'
                . ($upto ? ' (counted up to ' . ff_date($upto) . ')' : '')
                . '.',
            'details'     => [
                'title'    => 'Allocation Index',
                'subtitle' => 'Attendance against scheduled workdays, by 4-month period',
                'columns'  => ['Start Date', 'End Date', 'Scheduled Workdays', 'Days Worked', 'Leave Taken', 'Absent', 'Missing Punch-Out', 'Allocation Index'],
                // "Allocation Period" heading over Start Date + End Date (same as the Timesheet report)
                'header_group' => ['label' => 'Allocation Period', 'from' => 0, 'span' => 2],
                'rows'     => $rows,
                'total_last_row' => $hasTotal,
            ],
        ];
    });

    $lwp = ff_safe('lwp', 'Leave Without Pay (LWP)', function () use ($con, $base) {
        $sql = "
            SELECT l.leaveid, l.fromdate, l.todate, l.days, l.status,
                   ROUND(l.days::numeric
                         * (LEAST(l.todate, $3::date) - GREATEST(l.fromdate, $2::date) + 1)
                         / NULLIF(l.todate - l.fromdate + 1, 0), 2) AS days_in_period
            FROM leavedb_leavedb l
            WHERE l.applicantid = $1
              AND l.typeofleave = 'Leave Without Pay'
              AND l.status IN ('Approved', 'Pending', 'Under review')
              AND l.fromdate <= $3::date AND l.todate >= $2::date
            ORDER BY l.fromdate";
        $rows = ff_query($con, $sql, $base);

        $approved = 0;
        $detail = [];
        foreach ($rows as $i => $r) {
            if ($r['status'] === 'Approved') $approved += (float)$r['days_in_period'];
            $detail[] = [$i + 1, $r['leaveid'], ff_date($r['fromdate']), ff_date($r['todate']), ff_num($r['days_in_period']), $r['status']];
        }
        $details = [
            'title'    => 'Leave Without Pay',
            'subtitle' => 'LWP applications overlapping the appraisal period',
            'columns'  => ['Sr. No.', 'Leave ID', 'From', 'To', 'Days in Period', 'Status'],
            'rows'     => $detail,
        ];
        $tile = ff_count_tile($approved, 'Approved LWP days falling inside the appraisal period (multi-day leaves are pro-rated). Pending requests are listed in details but not counted.', $details);
        $tile['details'] = $detail ? $details : null; // show pending ones even when approved = 0
        return $tile;
    });

    /* ---------------- DEVELOPMENT ---------------- */

    $wbtTile = function ($condition, $label, $desc) use ($con, $base) {
        return function () use ($con, $base, $condition, $label, $desc) {
            $sql = "
                SELECT w.courseid, w.coursename,
                       MAX(ws.timestamp) AS completed_on,
                       MAX(ROUND(ws.f_score * 100, 2)) AS best_score
                FROM wbt_status ws
                JOIN wbt w ON w.courseid = ws.courseid
                WHERE ws.associatenumber = $1
                  AND ROUND(ws.f_score * 100, 2) >= w.passingmarks
                  AND ws.timestamp::date BETWEEN $2::date AND $3::date
                  AND $condition
                GROUP BY w.courseid, w.coursename
                ORDER BY completed_on DESC";
            $rows = ff_query($con, $sql, $base);
            $detail = [];
            foreach ($rows as $i => $r) {
                $detail[] = [$i + 1, $r['coursename'] . ' (' . $r['courseid'] . ')', ff_num($r['best_score']) . '%', ff_date($r['completed_on'])];
            }
            return ff_count_tile(count($rows), $desc, [
                'title'    => $label,
                'subtitle' => 'Courses passed during the appraisal period',
                'columns'  => ['Sr. No.', 'Course Name(ID)', 'Score', 'Completed On'],
                'rows'     => $detail,
            ]);
        };
    };
    $internal = ff_safe(
        'internal_courses',
        'Internal Courses Completed',
        $wbtTile($cfg['wbt_internal_condition'], 'Internal Courses Completed', 'Count of internal (non-mandatory) courses passed during the appraisal period.')
    );
    $external = ff_safe(
        'external_courses',
        'External Courses Completed',
        $wbtTile($cfg['wbt_external_condition'], 'External Courses Completed', 'Count of external (non-mandatory) courses passed during the appraisal period.')
    );

    $certs = ff_safe('certifications', 'Certifications', function () use ($con, $base, $cfg) {
        $excluded = $cfg['certification_excluded_status'];
        $ph = [];
        $params = $base;
        foreach ($excluded as $s) {
            $params[] = $s;
            $ph[] = '$' . count($params);
        }
        $excludeSql = $ph ? 'AND (a.verification_status IS NULL OR a.verification_status NOT IN (' . implode(',', $ph) . '))' : '';
        $sql = "
            SELECT a.doc_id, a.certificate_name, a.file_path, a.uploaded_on, a.verification_status
            FROM archive a
            JOIN rssimyaccount_members rm
              ON (a.uploaded_for = rm.associatenumber OR a.uploaded_for = rm.applicationnumber)
            WHERE rm.associatenumber = $1
              AND a.file_name = 'additional_certificate'
              AND a.uploaded_on::date BETWEEN $2::date AND $3::date
              $excludeSql
            ORDER BY a.uploaded_on DESC";
        $rows = ff_query($con, $sql, $params);
        $detail = [];
        foreach ($rows as $i => $r) {
            $detail[] = [$i + 1, $r['certificate_name'] ?: 'Unnamed Certificate', ff_date($r['uploaded_on']), $r['verification_status'] ?: 'Pending verification', ['link' => $r['file_path'], 'text' => 'View']];
        }
        return ff_count_tile(count($rows), 'Count of certification documents uploaded during the appraisal period (rejected uploads are excluded).', [
            'title'    => 'Certifications',
            'subtitle' => 'Certificates uploaded during the appraisal period',
            'columns'  => ['Sr. No.', 'Certificate Name', 'Uploaded On', 'Verification', 'Document'],
            'rows'     => $detail,
        ]);
    });

    /* ---------------- ENGAGEMENT ---------------- */

    $posts = ff_safe('posts', 'Posts Created (Internal Blog)', function () use ($con, $base) {
        $sql = "
            SELECT e.event_id, e.event_name_id, e.event_date, e.created_at,
                   COALESCE(ie.event_name, e.event_name_id::text) AS post_title,
                   (SELECT COUNT(*) FROM likes lk WHERE lk.event_id = e.event_id) AS like_count
            FROM events e
            LEFT JOIN internal_events ie ON ie.id = e.event_name_id
            WHERE e.created_by = $1
              AND e.review_status = 'Approved'
              AND e.created_at::date BETWEEN $2::date AND $3::date
            ORDER BY e.created_at DESC";
        $rows = ff_query($con, $sql, $base);
        $detail = [];
        foreach ($rows as $i => $r) {
            $detail[] = [$i + 1, $r['post_title'], ff_date($r['event_date']), ff_date($r['created_at']), (int)$r['like_count']];
        }
        return ff_count_tile(count($rows), 'Count of approved posts created during the appraisal period.', [
            'title'    => 'Posts Created',
            'subtitle' => 'Approved posts created during the appraisal period',
            'columns'  => ['Sr. No.', 'Post', 'Event Date', 'Posted On', 'Likes'],
            'rows'     => $detail,
        ]);
    });

    $blogs = ff_safe('blogs', 'Blogs Published', function () use ($con, $base, $cfg) {
        $b = $cfg['blog'];
        $sql = "
            SELECT bp.{$b['title_col']} AS title, bp.{$b['date_col']} AS dt
            FROM blog_posts bp
            JOIN blog_users bu ON bu.id = bp.author_id
            JOIN rssimyaccount_members m
              ON LOWER(TRIM(m.email)) = LOWER(TRIM(bu.email))
            WHERE m.associatenumber = $1
              AND bp.status = $4
              AND bp.{$b['date_col']}::date BETWEEN $2::date AND $3::date
            ORDER BY bp.{$b['date_col']} DESC";
        $rows = ff_query($con, $sql, array_merge($base, [$b['status_ok']]));
        $detail = [];
        foreach ($rows as $i => $r) $detail[] = [$i + 1, $r['title'], ff_date($r['dt'])];
        return ff_count_tile(count($rows), 'Count of blogs published on the blog portal during the appraisal period.', [
            'title' => 'Blogs Published',
            'subtitle' => 'Published blogs during the appraisal period',
            'columns' => ['Sr. No.', 'Title', 'Published On'],
            'rows' => $detail,
        ]);
    });

    /* ---------------- FEEDBACK ---------------- */

    $badgeTile = function ($badges, $label, $desc) use ($con, $base) {
        return function () use ($con, $base, $badges, $label, $desc) {
            $params = $base;
            $ph = [];
            foreach ($badges as $bn) {
                $params[] = $bn;
                $ph[] = '$' . count($params);
            }
            $sql = "
                SELECT c.certificate_no, c.badge_name, c.issuedon, c.comment, c.gems,
                       n.fullname AS nominated_by
                FROM certificate c
                LEFT JOIN rssimyaccount_members n ON n.associatenumber = c.nominatedby
                WHERE c.awarded_to_id = $1
                  AND c.issuedon::date BETWEEN $2::date AND $3::date
                  AND c.badge_name IN (" . implode(',', $ph) . ")
                ORDER BY c.issuedon DESC";
            $rows = ff_query($con, $sql, $params);
            $detail = [];
            foreach ($rows as $i => $r) {
                $detail[] = [$i + 1, $r['badge_name'], $r['nominated_by'] ?: '-', html_entity_decode($r['comment'] ?? '', ENT_QUOTES), $r['gems'] ?: '-', ff_date($r['issuedon'])];
            }
            return ff_count_tile(count($rows), $desc, [
                'title' => $label,
                'subtitle' => $label . ' received during the appraisal period',
                'columns' => ['Sr. No.', 'Badge', 'Nominated By', 'Comment', 'Gems', 'Issued On'],
                'rows' => $detail,
            ]);
        };
    };

    $appreciations = ff_safe('appreciations', 'Appreciations', $badgeTile($cfg['appreciation_badges'], 'Appreciations', 'Count of appreciation certificates received during the appraisal period.'));
    $awards        = ff_safe('awards', 'Awards', $badgeTile($cfg['award_badges'], 'Awards', 'Count of awards received during the appraisal period.'));

    return [
        [
            'key' => 'compliance',
            'title' => 'Compliance',
            'info' => 'Mandatory training compliance, attendance allocation and LWP for the appraisal period.',
            'tiles' => [$mandatory, $allocation, $lwp],
        ],
        [
            'key' => 'development',
            'title' => 'Development',
            'info' => 'Learning completed during the appraisal period.',
            'tiles' => [$internal, $external, $certs],
        ],
        [
            'key' => 'engagement',
            'title' => 'Engagement',
            'info' => 'Contribution to the community through posts and blogs.',
            'tiles' => [$posts, $blogs],
        ],
        [
            'key' => 'feedback',
            'title' => 'Feedback',
            'info' => 'Recognition received during the appraisal period.',
            'tiles' => [$appreciations, $awards],
        ],
    ];
}
