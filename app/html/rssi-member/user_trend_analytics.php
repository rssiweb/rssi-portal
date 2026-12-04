<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/* =====================================================================
   DEFINITIONS USED ON THIS PAGE
   Academic year (AY) : April to March, e.g. 2025-26 = Apr 2025 to Mar 2026
   Active user        : distinct user with at least one attendance punch-in in the month
   New student        : rssimyprofile_student.doa falls in the month
   New associate      : rssimyaccount_members.doj falls in the month
   Student left       : filterstatus = 'Inactive' and effectivefrom falls in the month
   Associate left     : filterstatus = 'Inactive' and effectivedate falls in the month
   Students enrolled  : doa <= month end AND (effectivefrom IS NULL OR effectivefrom > month end)
                        (same logic as the attrition report)
   Associates enrolled: doj <= month end, excluding those Inactive with effectivedate <= month end

   New / Left / Enrolled figures come ONLY from rssimyprofile_student and
   rssimyaccount_members. Attendance is used only for the Active-user
   charts and the Monthly Attendance View.
   ===================================================================== */

/* ------------------------------ helpers ------------------------------ */

function run_query($con, $sql, $params = [])
{
    $res = pg_query_params($con, $sql, $params);
    if (!$res) {
        error_log("user_trend_analytics query error: " . pg_last_error($con));
        return [];
    }
    return pg_fetch_all($res) ?: [];
}

function pct_change($current, $previous)
{
    if ($current === null || $previous === null || $previous <= 0) return null;
    return round((($current - $previous) / $previous) * 100, 1);
}

function fmt_pct($v)
{
    if ($v === null) return '<span class="text-muted">–</span>';
    $cls = $v > 0 ? 'text-success' : ($v < 0 ? 'text-danger' : 'text-muted');
    return '<span class="' . $cls . '">' . ($v > 0 ? '+' : '') . $v . '%</span>';
}

function fmt_signed($v)
{
    if ($v === null) return '<span class="text-muted">–</span>';
    $cls = $v > 0 ? 'text-success' : ($v < 0 ? 'text-danger' : 'text-muted');
    return '<span class="' . $cls . '">' . ($v > 0 ? '+' : '') . (int)$v . '</span>';
}

function heat_cell($value, $max, $status, $rgb = '13,110,253')
{
    if ($value === null || $status === 'future') return '<td class="text-muted text-center">–</td>';
    $alpha = $max > 0 ? round(0.08 + 0.62 * ($value / $max), 2) : 0;
    $title = $status === 'partial' ? ' title="Month in progress"' : '';
    $mark  = $status === 'partial' ? '*' : '';
    return '<td class="text-center" style="background: rgba(' . $rgb . ',' . $alpha . ');"' . $title . '>' . (int)$value . $mark . '</td>';
}

function ay_label($ay)
{
    return $ay . '-' . str_pad(($ay + 1) % 100, 2, '0', STR_PAD_LEFT);
}

function ay_of($year, $month)
{
    return $month >= 4 ? $year : $year - 1;
}

/* Monthly detail table (returned only when the user asks for it) */
function render_monthly_detail($months)
{
    ob_start();
?>
    <div class="table-responsive">
        <table class="table table-striped table-hover" id="monthlyDetailTable">
            <thead class="table-dark">
                <tr>
                    <th>Academic Year</th>
                    <th>Month</th>
                    <th>Active Students</th>
                    <th>Active Associates</th>
                    <th>Total Active</th>
                    <th>Active MoM</th>
                    <th>Active Days</th>
                    <th>New Students</th>
                    <th>New Associates</th>
                    <th>Total New</th>
                    <th>New MoM</th>
                    <th>New % of Active</th>
                    <th>Students Left</th>
                    <th>Associates Left</th>
                    <th>Total Left</th>
                    <th>Net (New - Left)</th>
                    <th>Students Enrolled</th>
                    <th>Associates Enrolled</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_reverse(array_keys($months)) as $key):
                    $r = $months[$key];
                    if ($r['status'] === 'future') continue;
                    $share = $r['active_total'] > 0 ? round(($r['new_total'] / $r['active_total']) * 100, 1) . '%' : '–';
                    $row_class = $r['status'] === 'partial' ? 'table-partial' : ($r['idx'] === 0 ? 'ay-start' : '');
                ?>
                    <tr class="<?= $row_class ?>">
                        <td><?= htmlspecialchars(ay_label($r['ay'])) ?></td>
                        <td><?= htmlspecialchars($r['label']) ?><?= $r['status'] === 'partial' ? ' (in progress)' : '' ?></td>
                        <td><?= (int)$r['active_students'] ?></td>
                        <td><?= (int)$r['active_associates'] ?></td>
                        <td><strong><?= (int)$r['active_total'] ?></strong></td>
                        <td><?= fmt_pct($r['mom_active']) ?></td>
                        <td><?= (int)$r['days_total'] ?></td>
                        <td><?= (int)$r['new_students'] ?></td>
                        <td><?= (int)$r['new_associates'] ?></td>
                        <td><strong><?= (int)$r['new_total'] ?></strong></td>
                        <td><?= fmt_pct($r['mom_new']) ?></td>
                        <td><?= $share ?></td>
                        <td><?= $r['left_students'] === null ? '–' : (int)$r['left_students'] ?></td>
                        <td><?= $r['left_associates'] === null ? '–' : (int)$r['left_associates'] ?></td>
                        <td><strong><?= (int)$r['left_total'] ?></strong></td>
                        <td><?= fmt_signed($r['net_total']) ?></td>
                        <td><?= $r['enrolled_students'] === null ? '–' : (int)$r['enrolled_students'] ?></td>
                        <td><?= $r['enrolled_associates'] === null ? '–' : (int)$r['enrolled_associates'] ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php
    return ob_get_clean();
}

/* ------------------------------ AJAX: daily attendance for the monthly view ------------------------------ */
if (($_GET['ajax'] ?? '') === 'daily') {
    header('Content-Type: application/json');

    $loc = isset($_GET['location']) ? (int)$_GET['location'] : 0;
    $req = array_filter(explode(',', $_GET['months'] ?? ''), fn($k) => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $k));
    $req = array_slice(array_values(array_unique($req)), 0, 5);
    $cur_ym = date('Y-m');
    $out = [];

    foreach ($req as $key) {
        if ($key > $cur_ym) continue;

        $start = $key . '-01';
        $next  = date('Y-m-01', strtotime($start . ' +1 month'));
        $dim   = (int)date('t', strtotime($start));
        $last_day = ($key === $cur_ym) ? (int)date('j') : $dim;

        $params = [$start, $next];
        $loc_sql = '';
        if ($loc > 0) {
            $params[] = $loc;
            $loc_sql = " AND (s.preferredbranch = $3 OR m.basebranch = $3)";
        }

        $base = "
            FROM attendance a
            LEFT JOIN rssimyprofile_student s ON a.user_id = s.student_id
            LEFT JOIN rssimyaccount_members m ON a.user_id = m.associatenumber
            WHERE a.punch_in >= $1::date AND a.punch_in < $2::date $loc_sql";

        $daily = run_query($con, "
            SELECT EXTRACT(DAY FROM a.punch_in)::int AS d,
                   COUNT(DISTINCT CASE WHEN s.student_id IS NOT NULL THEN a.user_id END)      AS students,
                   COUNT(DISTINCT CASE WHEN m.associatenumber IS NOT NULL THEN a.user_id END) AS associates,
                   COUNT(DISTINCT a.user_id)                                                   AS total
            $base
            GROUP BY 1
        ", $params);

        $uniq = run_query($con, "
            SELECT COUNT(DISTINCT CASE WHEN s.student_id IS NOT NULL THEN a.user_id END)      AS students,
                   COUNT(DISTINCT CASE WHEN m.associatenumber IS NOT NULL THEN a.user_id END) AS associates,
                   COUNT(DISTINCT a.user_id)                                                   AS total
            $base
        ", $params);

        $series = ['students' => [], 'associates' => [], 'total' => []];
        $weekdays = [];
        for ($d = 1; $d <= $dim; $d++) {
            $weekdays[] = date('D', strtotime("$key-" . sprintf('%02d', $d)));
            foreach ($series as $k => &$arr) {
                $arr[] = $d > $last_day ? null : 0;
            }
            unset($arr);
        }
        foreach ($daily as $r) {
            $i = (int)$r['d'] - 1;
            if ($i >= 0 && $i < $dim && $series['total'][$i] !== null) {
                $series['students'][$i]   = (int)$r['students'];
                $series['associates'][$i] = (int)$r['associates'];
                $series['total'][$i]      = (int)$r['total'];
            }
        }

        $out[] = [
            'key'      => $key,
            'label'    => date('M Y', strtotime($start)),
            'dim'      => $dim,
            'partial'  => ($key === $cur_ym),
            'weekdays' => $weekdays,
            'series'   => $series,
            'unique'   => [
                'students'   => (int)($uniq[0]['students'] ?? 0),
                'associates' => (int)($uniq[0]['associates'] ?? 0),
                'total'      => (int)($uniq[0]['total'] ?? 0),
            ],
        ];
    }

    echo json_encode(['months' => $out]);
    exit;
}

/* ------------------------------ filters (academic year) ------------------------------ */

$current_ay = ay_of((int)date('Y'), (int)date('n'));
$current_ym = date('Y-m');

// Earliest date across attendance AND the master tables
$mn = run_query($con, "
    SELECT MIN(d) AS first_date,
           MIN(d) FILTER (WHERE src = 'att') AS first_att
    FROM (
        SELECT 'att' AS src, MIN(punch_in)::date AS d FROM attendance
        UNION ALL
        SELECT 'stu', MIN(doa::date) FROM rssimyprofile_student WHERE doa::date >= DATE '2000-01-01'
        UNION ALL
        SELECT 'mem', MIN(doj::date) FROM rssimyaccount_members WHERE doj::date >= DATE '2000-01-01'
    ) t
");
$first_date = $mn[0]['first_date'] ?? null;
$first_att  = $mn[0]['first_att'] ?? null;

$min_ay = $first_date
    ? ay_of((int)substr($first_date, 0, 4), (int)substr($first_date, 5, 2))
    : $current_ay;
$max_ay = $current_ay;

// Month list for the Monthly Attendance View (attendance months only), newest first
$month_options = [];
$cursor = new DateTime($first_att ? substr($first_att, 0, 7) . '-01' : date('Y-m-01'));
$end_m  = new DateTime('first day of this month');
while ($cursor <= $end_m) {
    $month_options[] = ['key' => $cursor->format('Y-m'), 'label' => $cursor->format('M Y')];
    $cursor->modify('+1 month');
}
$month_options = array_reverse($month_options);

$start_ay = isset($_GET['start_ay']) ? (int)$_GET['start_ay'] : max($min_ay, $current_ay - 2);
$end_ay   = isset($_GET['end_ay'])   ? (int)$_GET['end_ay']   : $current_ay;

$start_ay = min(max($start_ay, $min_ay), $max_ay);
$end_ay   = min(max($end_ay, $min_ay), $max_ay);
if ($start_ay > $end_ay) {
    [$start_ay, $end_ay] = [$end_ay, $start_ay];
}

$selected_location  = isset($_GET['location']) ? (int)$_GET['location'] : 0;
$selected_user_type = $_GET['user_type'] ?? '';
if (!in_array($selected_user_type, ['', 'student', 'associate'], true)) {
    $selected_user_type = '';
}

$include_students   = ($selected_user_type !== 'associate');
$include_associates = ($selected_user_type !== 'student');

$range_start = sprintf('%04d-04-01', $start_ay);
$range_end   = sprintf('%04d-04-01', $end_ay + 1);          // exclusive
$series_end  = sprintf('%04d-03-01', $end_ay + 1);          // last month start, for generate_series

$locations = run_query($con, "SELECT id, name FROM office_locations ORDER BY name");

/* ------------------------------ month skeleton (Apr..Mar per AY) ------------------------------ */

$months  = [];
$ay_keys = [];   // $ay_keys[$ay] = 12 month keys in Apr..Mar order
$ay_list = [];

for ($ay = $start_ay; $ay <= $end_ay; $ay++) {
    $ay_list[] = $ay;
    $ay_keys[$ay] = [];
    for ($i = 0; $i < 12; $i++) {
        $m = (3 + $i) % 12 + 1;
        $y = $m >= 4 ? $ay : $ay + 1;
        $key = sprintf('%04d-%02d', $y, $m);
        $status = $key < $current_ym ? 'complete' : ($key === $current_ym ? 'partial' : 'future');
        $zero = $status === 'future' ? null : 0;

        $months[$key] = [
            'ay'                  => $ay,
            'idx'                 => $i,
            'year'                => $y,
            'month'               => $m,
            'label'               => date('M Y', mktime(0, 0, 0, $m, 1, $y)),
            'status'              => $status,
            'active_students'     => $zero,
            'active_associates'   => $zero,
            'active_total'        => $zero,
            'days_total'          => $zero,
            'new_students'        => $zero,
            'new_associates'      => $zero,
            'new_total'           => $zero,
            'left_students'       => $include_students ? $zero : null,
            'left_associates'     => $include_associates ? $zero : null,
            'left_total'          => $zero,
            'enrolled_students'   => null,
            'enrolled_associates' => null,
            'enrolled_total'      => null,
            'net_total'           => null,
            'mom_active'          => null,
            'mom_new'             => null,
        ];
        $ay_keys[$ay][] = $key;
    }
}

/* ------------------------------ 1. unique active users per month (attendance) ------------------------------ */

$params = [$range_start, $range_end];
$where  = "a.punch_in >= $1::date AND a.punch_in < $2::date";

if ($selected_user_type === 'student') {
    $where .= " AND s.student_id IS NOT NULL";
} elseif ($selected_user_type === 'associate') {
    $where .= " AND m.associatenumber IS NOT NULL";
}

if ($selected_location > 0) {
    $params[] = $selected_location;
    $p = '$' . count($params);
    if ($selected_user_type === 'student') {
        $where .= " AND s.preferredbranch = $p";
    } elseif ($selected_user_type === 'associate') {
        $where .= " AND m.basebranch = $p";
    } else {
        $where .= " AND (s.preferredbranch = $p OR m.basebranch = $p)";
    }
}

$rows = run_query($con, "
    SELECT TO_CHAR(a.punch_in, 'YYYY-MM') AS ym,
           COUNT(DISTINCT CASE WHEN s.student_id IS NOT NULL THEN a.user_id END)      AS students,
           COUNT(DISTINCT CASE WHEN m.associatenumber IS NOT NULL THEN a.user_id END) AS associates,
           COUNT(DISTINCT a.user_id)                                                   AS total,
           COUNT(DISTINCT DATE(a.punch_in))                                            AS days
    FROM attendance a
    LEFT JOIN rssimyprofile_student s ON a.user_id = s.student_id
    LEFT JOIN rssimyaccount_members m ON a.user_id = m.associatenumber
    WHERE $where
    GROUP BY 1
", $params);

foreach ($rows as $r) {
    if (isset($months[$r['ym']])) {
        $months[$r['ym']]['active_students']   = (int)$r['students'];
        $months[$r['ym']]['active_associates'] = (int)$r['associates'];
        $months[$r['ym']]['active_total']      = (int)$r['total'];
        $months[$r['ym']]['days_total']        = (int)$r['days'];
    }
}

/* ------------------------------ 2. students: new, left, enrolled (master table only) ------------------------------ */

if ($include_students) {
    // New admissions
    $params = [$range_start, $range_end];
    $where  = "s.doa::date >= $1::date AND s.doa::date < $2::date";
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $where .= " AND s.preferredbranch = $" . count($params);
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(s.doa::date, 'YYYY-MM') AS ym, COUNT(*) AS c
        FROM rssimyprofile_student s
        WHERE $where
        GROUP BY 1
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']]['new_students'] = (int)$r['c'];
    }

    // Students who left
    $params = [$range_start, $range_end];
    $where  = "s.filterstatus = 'Inactive' AND s.effectivefrom::date >= $1::date AND s.effectivefrom::date < $2::date";
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $where .= " AND s.preferredbranch = $" . count($params);
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(s.effectivefrom::date, 'YYYY-MM') AS ym, COUNT(*) AS c
        FROM rssimyprofile_student s
        WHERE $where
        GROUP BY 1
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']]['left_students'] = (int)$r['c'];
    }

    // Students enrolled at each month end
    $params  = [$range_start, $series_end];
    $loc_sql = '';
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $loc_sql = " AND s.preferredbranch = $3";
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(gs, 'YYYY-MM') AS ym, COUNT(s.student_id) AS c
        FROM generate_series($1::date, $2::date, interval '1 month') gs
        LEFT JOIN rssimyprofile_student s
               ON s.doa::date <= (gs + interval '1 month' - interval '1 day')::date
              AND (s.effectivefrom IS NULL OR s.effectivefrom::date > (gs + interval '1 month' - interval '1 day')::date)
              $loc_sql
        GROUP BY gs
        ORDER BY gs
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']]) && $months[$r['ym']]['status'] !== 'future') {
            $months[$r['ym']]['enrolled_students'] = (int)$r['c'];
        }
    }
}

/* ------------------------------ 3. associates: new, left, enrolled (master table only) ------------------------------ */

if ($include_associates) {
    // New joinees
    $params = [$range_start, $range_end];
    $where  = "m.doj::date >= $1::date AND m.doj::date < $2::date";
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $where .= " AND m.basebranch = $" . count($params);
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(m.doj::date, 'YYYY-MM') AS ym, COUNT(*) AS c
        FROM rssimyaccount_members m
        WHERE $where
        GROUP BY 1
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']]['new_associates'] = (int)$r['c'];
    }

    // Associates who left
    $params = [$range_start, $range_end];
    $where  = "m.filterstatus = 'Inactive' AND m.effectivedate::date >= $1::date AND m.effectivedate::date < $2::date";
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $where .= " AND m.basebranch = $" . count($params);
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(m.effectivedate::date, 'YYYY-MM') AS ym, COUNT(*) AS c
        FROM rssimyaccount_members m
        WHERE $where
        GROUP BY 1
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']]['left_associates'] = (int)$r['c'];
    }

    // Associates enrolled at each month end
    $params  = [$range_start, $series_end];
    $loc_sql = '';
    if ($selected_location > 0) {
        $params[] = $selected_location;
        $loc_sql = " AND m.basebranch = $3";
    }
    $rows = run_query($con, "
        SELECT TO_CHAR(gs, 'YYYY-MM') AS ym, COUNT(m.associatenumber) AS c
        FROM generate_series($1::date, $2::date, interval '1 month') gs
        LEFT JOIN rssimyaccount_members m
               ON m.doj::date <= (gs + interval '1 month' - interval '1 day')::date
              AND NOT (
                    COALESCE(m.filterstatus, '') = 'Inactive'
                    AND COALESCE(m.effectivedate::date <= (gs + interval '1 month' - interval '1 day')::date, false)
              )
              $loc_sql
        GROUP BY gs
        ORDER BY gs
    ", $params);
    foreach ($rows as $r) {
        if (isset($months[$r['ym']]) && $months[$r['ym']]['status'] !== 'future') {
            $months[$r['ym']]['enrolled_associates'] = (int)$r['c'];
        }
    }
}

/* ------------------------------ derived values ------------------------------ */

$prev_active = null;
$prev_new    = null;

foreach ($months as $key => &$mrow) {
    if ($mrow['status'] === 'future') continue;

    $mrow['new_total']  = $mrow['new_students'] + $mrow['new_associates'];
    $mrow['left_total'] = (int)$mrow['left_students'] + (int)$mrow['left_associates'];
    $mrow['net_total']  = $mrow['new_total'] - $mrow['left_total'];

    if ($mrow['enrolled_students'] !== null || $mrow['enrolled_associates'] !== null) {
        $mrow['enrolled_total'] = (int)$mrow['enrolled_students'] + (int)$mrow['enrolled_associates'];
    }

    // Month-over-month change only between two completed months (runs across AY boundaries)
    if ($mrow['status'] === 'complete') {
        $mrow['mom_active'] = pct_change($mrow['active_total'], $prev_active);
        $mrow['mom_new']    = pct_change($mrow['new_total'], $prev_new);
        $prev_active = $mrow['active_total'];
        $prev_new    = $mrow['new_total'];
    }
}
unset($mrow);

/* ------------------------------ AJAX: monthly detail table (only on request) ------------------------------ */
if (($_GET['ajax'] ?? '') === 'detail') {
    header('Content-Type: text/html; charset=utf-8');
    echo render_monthly_detail($months);
    exit;
}

$complete = array_filter($months, fn($r) => $r['status'] === 'complete');
$complete_with_activity = array_filter($complete, fn($r) => $r['active_total'] > 0);

$avg_active = $complete_with_activity
    ? round(array_sum(array_column($complete_with_activity, 'active_total')) / count($complete_with_activity), 1)
    : 0;

$peak_active_key = null;
$peak_new_key = null;
foreach ($complete as $key => $r) {
    if ($peak_active_key === null || $r['active_total'] > $complete[$peak_active_key]['active_total']) $peak_active_key = $key;
    if ($peak_new_key === null || $r['new_total'] > $complete[$peak_new_key]['new_total']) $peak_new_key = $key;
}

$total_new_students   = array_sum(array_column($months, 'new_students'));
$total_new_associates = array_sum(array_column($months, 'new_associates'));
$total_new            = $total_new_students + $total_new_associates;
$total_left           = array_sum(array_column($months, 'left_total'));

$latest_key = $complete ? array_key_last($complete) : null;
$latest = $latest_key ? $complete[$latest_key] : null;
$latest_new_share = ($latest && $latest['active_total'] > 0)
    ? round(($latest['new_total'] / $latest['active_total']) * 100, 1)
    : null;

/* Seasonality in Apr..Mar order (completed months only) */
$ay_month_nums  = [4, 5, 6, 7, 8, 9, 10, 11, 12, 1, 2, 3];
$ay_month_names = ['Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar'];

$season_active_sum = array_fill(0, 12, 0);
$season_active_cnt = array_fill(0, 12, 0);
$season_new_sum    = array_fill(0, 12, 0);
$season_new_cnt    = array_fill(0, 12, 0);

foreach ($complete as $r) {
    $i = $r['idx'];
    if ($r['active_total'] > 0) {
        $season_active_sum[$i] += $r['active_total'];
        $season_active_cnt[$i]++;
    }
    $season_new_sum[$i] += $r['new_total'];
    $season_new_cnt[$i]++;
}

$season_active_avg = [];
$season_new_avg = [];
$best_active_season = null;
$best_new_season = null;
for ($i = 0; $i < 12; $i++) {
    $season_active_avg[$i] = $season_active_cnt[$i] ? round($season_active_sum[$i] / $season_active_cnt[$i], 1) : null;
    $season_new_avg[$i]    = $season_new_cnt[$i] ? round($season_new_sum[$i] / $season_new_cnt[$i], 1) : null;
    if ($season_active_avg[$i] !== null && ($best_active_season === null || $season_active_avg[$i] > $season_active_avg[$best_active_season])) $best_active_season = $i;
    if ($season_new_avg[$i] !== null && ($best_new_season === null || $season_new_avg[$i] > $season_new_avg[$best_new_season])) $best_new_season = $i;
}

/* Series for the AY-comparison charts: $ay_series[metric][ay] = 12 values (Apr..Mar) */
$metric_names = [
    'active_total',
    'active_students',
    'active_associates',
    'days_total',
    'new_total',
    'new_students',
    'new_associates',
    'left_total',
    'left_students',
    'left_associates',
    'enrolled_total',
    'enrolled_students',
    'enrolled_associates',
];
$ay_series = [];
foreach ($metric_names as $mname) {
    $ay_series[$mname] = [];
    foreach ($ay_list as $ay) {
        $vals = [];
        foreach ($ay_keys[$ay] as $key) {
            $row = $months[$key];
            $vals[] = ($row['status'] === 'future') ? null : $row[$mname];
        }
        $ay_series[$mname][(string)$ay] = $vals;
    }
}

$ay_labels = [];
foreach ($ay_list as $ay) $ay_labels[(string)$ay] = ay_label($ay);

/* Academic-year summary */
$ay_summary = [];
$prev_ay_new_total = null;
foreach ($ay_list as $ay) {
    $active_vals = [];
    $days_vals = [];
    $peak_a_key = null;
    $peak_n_key = null;
    $sum_ns = $sum_na = $sum_ls = $sum_la = 0;

    foreach ($ay_keys[$ay] as $key) {
        $r = $months[$key];
        if ($r['status'] === 'future') continue;

        if ($r['status'] === 'complete' && $r['active_total'] > 0) $active_vals[] = $r['active_total'];
        if ($r['status'] === 'complete' && $r['days_total'] > 0) $days_vals[] = $r['days_total'];
        if ($peak_a_key === null || $r['active_total'] > $months[$peak_a_key]['active_total']) $peak_a_key = $key;
        if ($peak_n_key === null || $r['new_total'] > $months[$peak_n_key]['new_total']) $peak_n_key = $key;

        $sum_ns += $r['new_students'];
        $sum_na += $r['new_associates'];
        $sum_ls += (int)$r['left_students'];
        $sum_la += (int)$r['left_associates'];
    }

    $new_total = $sum_ns + $sum_na;
    $ay_summary[$ay] = [
        'label'          => ay_label($ay),
        'in_progress'    => ($ay === $current_ay),
        'avg_active'     => $active_vals ? round(array_sum($active_vals) / count($active_vals), 1) : 0,
        'avg_days'       => $days_vals ? round(array_sum($days_vals) / count($days_vals), 1) : 0,
        'peak_active'    => ($peak_a_key && $months[$peak_a_key]['active_total'] > 0) ? $months[$peak_a_key]['label'] . ' (' . $months[$peak_a_key]['active_total'] . ')' : '–',
        'new_students'   => $sum_ns,
        'new_associates' => $sum_na,
        'new_total'      => $new_total,
        'peak_new'       => ($peak_n_key && $months[$peak_n_key]['new_total'] > 0) ? $months[$peak_n_key]['label'] . ' (' . $months[$peak_n_key]['new_total'] . ')' : '–',
        'left_students'  => $sum_ls,
        'left_associates' => $sum_la,
        'left_total'     => $sum_ls + $sum_la,
        'net'            => $new_total - ($sum_ls + $sum_la),
        'new_vs_prev'    => ($ay === $current_ay) ? null : pct_change($new_total, $prev_ay_new_total),
    ];
    $prev_ay_new_total = $new_total;
}

/* Like-for-like comparison: current AY so far vs the previous AY over the same months */
$ytd = null;
if ($end_ay === $current_ay && $start_ay < $end_ay) {
    $n = 0;
    foreach ($ay_keys[$current_ay] as $key) {
        if ($months[$key]['status'] === 'complete') $n++;
    }
    if ($n > 0) {
        $calc = function ($ay) use ($months, $ay_keys, $n) {
            $new = 0;
            $left = 0;
            $act = [];
            for ($i = 0; $i < $n; $i++) {
                $r = $months[$ay_keys[$ay][$i]];
                $new += $r['new_total'];
                $left += $r['left_total'];
                if ($r['active_total'] > 0) $act[] = $r['active_total'];
            }
            return [
                'new' => $new,
                'left' => $left,
                'avg_active' => $act ? round(array_sum($act) / count($act), 1) : 0,
            ];
        };
        $cur = $calc($current_ay);
        $prev = $calc($current_ay - 1);
        $ytd = [
            'months'     => $ay_month_names[0] . ' to ' . $ay_month_names[$n - 1],
            'cur_label'  => ay_label($current_ay),
            'prev_label' => ay_label($current_ay - 1),
            'cur'        => $cur,
            'prev'       => $prev,
        ];
    }
}

$heat_max_active = $heat_max_new = $heat_max_left = 0;
foreach ($months as $r) {
    if ($r['status'] === 'future') continue;
    $heat_max_active = max($heat_max_active, $r['active_total']);
    $heat_max_new    = max($heat_max_new, $r['new_total']);
    $heat_max_left   = max($heat_max_left, $r['left_total']);
}

$year_colors = ['#0d6efd', '#dc3545', '#198754', '#fd7e14', '#6f42c1', '#20c997', '#0dcaf0', '#6c757d'];
$default_which = $selected_user_type === 'student' ? 'students' : ($selected_user_type === 'associate' ? 'associates' : 'total');

$selected_location_name = '';
foreach ($locations as $loc) {
    if ((int)$loc['id'] === $selected_location) {
        $selected_location_name = $loc['name'];
        break;
    }
}

$has_data = $complete_with_activity || $total_new > 0 || $total_left > 0
    || max(array_map(fn($r) => (int)$r['enrolled_total'], $months)) > 0
    || (isset($months[$current_ym]) && $months[$current_ym]['active_total'] > 0);

/* Small renderer for the metric selector shown on charts */
function metric_select($id, $show)
{
    if (!$show) return '';
    return '<select class="form-select form-select-sm w-auto" id="' . $id . '">'
        . '<option value="total">All users</option>'
        . '<option value="students">Students</option>'
        . '<option value="associates">Associates</option>'
        . '</select>';
}
$show_selector = ($selected_user_type === '');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>

    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .card {
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }

        .filter-section {
            background-color: #f8f9fa;
            padding: 20px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .stats-card {
            text-align: center;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
            height: calc(100% - 15px);
        }

        .stats-value {
            font-size: 1.7rem;
            font-weight: bold;
        }

        .stats-label {
            font-size: 0.9rem;
            color: #6c757d;
        }

        .stats-sub {
            font-size: 0.8rem;
            color: #6c757d;
        }

        .chart-container {
            position: relative;
            height: 360px;
            width: 100%;
        }

        .definition-box {
            font-size: 0.85rem;
            background: #eef6ff;
            border-left: 4px solid #0d6efd;
            padding: 12px 15px;
            border-radius: 4px;
        }

        .insight-list li {
            margin-bottom: 6px;
        }

        .heat-table td,
        .heat-table th {
            padding: 0.35rem 0.5rem;
            font-size: 0.85rem;
        }

        .table-partial {
            background: #fff8e1;
        }

        .ay-start td {
            border-top: 2px solid #343a40;
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <br>
                            <div class="container-fluid py-4">

                                <!-- Filters -->
                                <div class="filter-section">
                                    <form method="get" class="row g-3 align-items-end">
                                        <div class="col-md-2">
                                            <label for="start_ay" class="form-label">From Academic Year</label>
                                            <select class="form-select" id="start_ay" name="start_ay">
                                                <?php for ($a = $min_ay; $a <= $max_ay; $a++): ?>
                                                    <option value="<?= $a ?>" <?= $a === $start_ay ? 'selected' : '' ?>><?= ay_label($a) ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <label for="end_ay" class="form-label">To Academic Year</label>
                                            <select class="form-select" id="end_ay" name="end_ay">
                                                <?php for ($a = $min_ay; $a <= $max_ay; $a++): ?>
                                                    <option value="<?= $a ?>" <?= $a === $end_ay ? 'selected' : '' ?>><?= ay_label($a) ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label for="location" class="form-label">Location</label>
                                            <select class="form-select" id="location" name="location">
                                                <option value="">All Locations</option>
                                                <?php foreach ($locations as $location): ?>
                                                    <option value="<?= (int)$location['id'] ?>" <?= (int)$location['id'] === $selected_location ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($location['name']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label for="user_type" class="form-label">User Type</label>
                                            <select class="form-select" id="user_type" name="user_type">
                                                <option value="">All Users</option>
                                                <option value="student" <?= $selected_user_type === 'student' ? 'selected' : '' ?>>Student</option>
                                                <option value="associate" <?= $selected_user_type === 'associate' ? 'selected' : '' ?>>Associate</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <button type="submit" class="btn btn-primary w-100"><i class="bi bi-filter"></i> Apply</button>
                                        </div>
                                    </form>
                                </div>

                                <div class="definition-box mb-4">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <strong>How the numbers are counted</strong>
                                        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#analysisGuideModal">
                                            <i class="bi bi-question-circle"></i> How to analyze this data
                                        </button>
                                    </div>
                                    <ul class="mb-0 mt-1">
                                        <li><strong>Academic year</strong> runs April to March. Every chart compares academic years on the same Apr to Mar axis, one line or bar colour per year.</li>
                                        <li><strong>Active users</strong>: distinct users with at least one attendance punch-in in that month.</li>
                                        <li><strong>New</strong>: students by date of admission, associates by date of joining. <strong>Left</strong>: status Inactive, by effective date. <strong>Enrolled</strong>: headcount on the rolls at month end. These three come from the student and associate records only and do not depend on attendance.</li>
                                        <li>Averages, peaks and growth rates use <strong>completed months only</strong>. The current month (marked *) is still in progress, so compare the current academic year with earlier ones over the same months (see the like-for-like cards).</li>
                                    </ul>
                                </div>

                                <?php if (!$has_data): ?>
                                    <div class="alert alert-warning">
                                        <i class="bi bi-exclamation-triangle"></i> No data found for the selected filters.
                                    </div>
                                <?php else: ?>

                                    <!-- KPI cards -->
                                    <div class="row">
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-primary"><?= $avg_active ?></div>
                                                <div class="stats-label">Avg Monthly Active Users</div>
                                                <div class="stats-sub">completed months with activity</div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-success"><?= $peak_active_key ? (int)$complete[$peak_active_key]['active_total'] : 0 ?></div>
                                                <div class="stats-label">Peak Active Month</div>
                                                <div class="stats-sub"><?= $peak_active_key ? htmlspecialchars($complete[$peak_active_key]['label']) : '–' ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-info"><?= (int)$total_new ?></div>
                                                <div class="stats-label">New Users in Range</div>
                                                <div class="stats-sub"><?= (int)$total_new_students ?> students, <?= (int)$total_new_associates ?> associates</div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-danger"><?= (int)$total_left ?></div>
                                                <div class="stats-label">Users Left in Range</div>
                                                <div class="stats-sub">net change <?= fmt_signed($total_new - $total_left) ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-warning"><?= $peak_new_key ? (int)$complete[$peak_new_key]['new_total'] : 0 ?></div>
                                                <div class="stats-label">Peak New-User Month</div>
                                                <div class="stats-sub"><?= $peak_new_key ? htmlspecialchars($complete[$peak_new_key]['label']) : '–' ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value"><?= $latest ? fmt_pct($latest['mom_active']) : '–' ?></div>
                                                <div class="stats-label">Active Users, Month over Month</div>
                                                <div class="stats-sub"><?= $latest ? htmlspecialchars($latest['label']) : '' ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value"><?= $latest ? fmt_pct($latest['mom_new']) : '–' ?></div>
                                                <div class="stats-label">New Users, Month over Month</div>
                                                <div class="stats-sub"><?= $latest ? htmlspecialchars($latest['label']) : '' ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-3 col-6">
                                            <div class="stats-card bg-light">
                                                <div class="stats-value text-primary"><?= $latest_new_share !== null ? $latest_new_share . '%' : '–' ?></div>
                                                <div class="stats-label">New Users as % of Active</div>
                                                <div class="stats-sub"><?= $latest ? htmlspecialchars($latest['label']) : '' ?></div>
                                            </div>
                                        </div>
                                    </div>

                                    <?php if ($ytd): ?>
                                        <!-- Like-for-like: current AY so far vs previous AY, same months -->
                                        <h6 class="mt-2 mb-2">
                                            <i class="bi bi-arrow-left-right"></i>
                                            <?= htmlspecialchars($ytd['cur_label']) ?> so far vs <?= htmlspecialchars($ytd['prev_label']) ?>
                                            <span class="text-muted">(same months: <?= htmlspecialchars($ytd['months']) ?>)</span>
                                        </h6>
                                        <div class="row">
                                            <div class="col-md-4">
                                                <div class="stats-card bg-light">
                                                    <div class="stats-value text-primary"><?= $ytd['cur']['avg_active'] ?></div>
                                                    <div class="stats-label">Avg Monthly Active Users</div>
                                                    <div class="stats-sub">
                                                        <?= htmlspecialchars($ytd['prev_label']) ?>: <?= $ytd['prev']['avg_active'] ?>
                                                        (<?= fmt_pct(pct_change($ytd['cur']['avg_active'], $ytd['prev']['avg_active'])) ?>)
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="stats-card bg-light">
                                                    <div class="stats-value text-info"><?= (int)$ytd['cur']['new'] ?></div>
                                                    <div class="stats-label">New Users</div>
                                                    <div class="stats-sub">
                                                        <?= htmlspecialchars($ytd['prev_label']) ?>: <?= (int)$ytd['prev']['new'] ?>
                                                        (<?= fmt_pct(pct_change($ytd['cur']['new'], $ytd['prev']['new'])) ?>)
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="stats-card bg-light">
                                                    <div class="stats-value text-danger"><?= (int)$ytd['cur']['left'] ?></div>
                                                    <div class="stats-label">Users Left</div>
                                                    <div class="stats-sub">
                                                        <?= htmlspecialchars($ytd['prev_label']) ?>: <?= (int)$ytd['prev']['left'] ?>
                                                        (<?= fmt_pct(pct_change($ytd['cur']['left'], $ytd['prev']['left'])) ?>)
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <!-- Auto insights -->
                                    <div class="card mt-2">
                                        <div class="card-header">
                                            <h5 class="mb-0"><i class="bi bi-lightbulb"></i> Key Insights</h5>
                                        </div>
                                        <div class="card-body">
                                            <ul class="insight-list mb-0">
                                                <?php if ($peak_active_key): ?>
                                                    <li>Highest unique active users: <strong><?= (int)$complete[$peak_active_key]['active_total'] ?></strong> in <strong><?= htmlspecialchars($complete[$peak_active_key]['label']) ?></strong>.</li>
                                                <?php endif; ?>
                                                <?php if ($best_active_season !== null): ?>
                                                    <li>Across academic years, <strong><?= $ay_month_names[$best_active_season] ?></strong> is typically the busiest month (<?= $season_active_avg[$best_active_season] ?> active users on average).</li>
                                                <?php endif; ?>
                                                <?php if ($best_new_season !== null && $season_new_avg[$best_new_season] > 0): ?>
                                                    <li>New users usually arrive in <strong><?= $ay_month_names[$best_new_season] ?></strong> (<?= $season_new_avg[$best_new_season] ?> per academic year on average).</li>
                                                <?php endif; ?>
                                                <?php if ($ytd): ?>
                                                    <li>Over <?= htmlspecialchars($ytd['months']) ?>, <?= htmlspecialchars($ytd['cur_label']) ?> has <strong><?= (int)$ytd['cur']['new'] ?></strong> new users versus <?= (int)$ytd['prev']['new'] ?> in <?= htmlspecialchars($ytd['prev_label']) ?> (<?= fmt_pct(pct_change($ytd['cur']['new'], $ytd['prev']['new'])) ?>).</li>
                                                <?php endif; ?>
                                                <?php if ($latest): ?>
                                                    <li>In <strong><?= htmlspecialchars($latest['label']) ?></strong>, active users changed by <?= fmt_pct($latest['mom_active']) ?> and new users by <?= fmt_pct($latest['mom_new']) ?> compared with the previous month.</li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </div>

                                    <!-- Monthly attendance view -->
                                    <div class="card mt-4" id="monthlyViewCard">
                                        <div class="card-header">
                                            <h5 class="mb-0"><i class="bi bi-calendar3"></i> Monthly Attendance View
                                                <small class="text-muted fs-6">(unique users per day; days with no attendance are skipped)</small>
                                            </h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="row g-2 align-items-end mb-2">
                                                <div class="col-md-3 col-6">
                                                    <label class="form-label mb-0 small">Month</label>
                                                    <select class="form-select form-select-sm" id="mv_month">
                                                        <?php foreach ($month_options as $mo): ?>
                                                            <option value="<?= $mo['key'] ?>"><?= $mo['label'] ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="col-md-4 col-12">
                                                    <label class="form-label mb-0 small">Compare with</label>
                                                    <div class="input-group input-group-sm">
                                                        <select class="form-select" id="mv_compare">
                                                            <?php foreach ($month_options as $mo): ?>
                                                                <option value="<?= $mo['key'] ?>"><?= $mo['label'] ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button class="btn btn-outline-primary" type="button" id="mv_add"><i class="bi bi-plus-lg"></i> Add</button>
                                                    </div>
                                                </div>
                                                <div class="col-md-2 col-6">
                                                    <label class="form-label mb-0 small">Show</label>
                                                    <select class="form-select form-select-sm" id="mv_who">
                                                        <option value="total">All users</option>
                                                        <option value="students">Students</option>
                                                        <option value="associates">Associates</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-2 col-6">
                                                    <label class="form-label mb-0 small">Chart</label>
                                                    <select class="form-select form-select-sm" id="mv_type">
                                                        <option value="line">Line</option>
                                                        <option value="bar">Bar</option>
                                                    </select>
                                                </div>
                                            </div>

                                            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                                <button type="button" class="btn btn-sm btn-light border" id="mv_prev">vs previous month</button>
                                                <button type="button" class="btn btn-sm btn-light border" id="mv_lastyear">vs same month last year</button>
                                                <span id="mv_chips"></span>
                                                <span id="mv_msg" class="small text-muted"></span>
                                            </div>

                                            <div class="chart-container"><canvas id="monthlyChart"></canvas></div>

                                            <div class="table-responsive mt-3">
                                                <table class="table table-sm table-striped mb-0">
                                                    <thead class="table-dark">
                                                        <tr>
                                                            <th>Month</th>
                                                            <th>Unique Users</th>
                                                            <th>Active Days</th>
                                                            <th>Avg Users / Active Day</th>
                                                            <th>Avg vs First Month</th>
                                                            <th>Peak Day</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="mv_summary"></tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Chart 1: active users by AY -->
                                    <div class="card mt-4">
                                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                            <h5 class="mb-0">Unique Active Users per Month, by Academic Year
                                                <?php if ($selected_location_name): ?><span class="badge bg-primary ms-2"><?= htmlspecialchars($selected_location_name) ?></span><?php endif; ?>
                                                <?php if ($selected_user_type): ?><span class="badge bg-success ms-2"><?= htmlspecialchars(ucfirst($selected_user_type)) ?></span><?php endif; ?>
                                            </h5>
                                            <?= metric_select('sel_active', $show_selector) ?>
                                        </div>
                                        <div class="card-body">
                                            <div class="chart-container"><canvas id="activeChart"></canvas></div>
                                        </div>
                                    </div>

                                    <!-- Chart: active days per month by AY -->
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Active Days per Month, by Academic Year
                                                <small class="text-muted fs-6">(days with at least one punch-in)</small>
                                            </h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="chart-container"><canvas id="daysChart"></canvas></div>
                                        </div>
                                    </div>

                                    <!-- Chart 2: new users by AY -->
                                    <div class="card">
                                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                            <h5 class="mb-0">New Admissions and Joinees per Month, by Academic Year</h5>
                                            <?= metric_select('sel_new', $show_selector) ?>
                                        </div>
                                        <div class="card-body">
                                            <div class="chart-container"><canvas id="newChart"></canvas></div>
                                        </div>
                                    </div>

                                    <div class="row">
                                        <!-- Chart 3: left by AY -->
                                        <div class="col-lg-6">
                                            <div class="card">
                                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                                    <h5 class="mb-0">Users Who Left, by Academic Year</h5>
                                                    <?= metric_select('sel_left', $show_selector) ?>
                                                </div>
                                                <div class="card-body">
                                                    <div class="chart-container"><canvas id="leftChart"></canvas></div>
                                                </div>
                                            </div>
                                        </div>
                                        <!-- Chart 4: headcount by AY -->
                                        <div class="col-lg-6">
                                            <div class="card">
                                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                                    <h5 class="mb-0">Enrolled at Month End, by Academic Year</h5>
                                                    <?= metric_select('sel_enrolled', $show_selector) ?>
                                                </div>
                                                <div class="card-body">
                                                    <div class="chart-container"><canvas id="enrolledChart"></canvas></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Seasonality -->
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Seasonality: Average by Month Across Academic Years (completed months)</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="chart-container"><canvas id="seasonChart"></canvas></div>
                                        </div>
                                    </div>

                                    <!-- Heatmaps (rows = academic year, columns = Apr..Mar) -->
                                    <?php
                                    $heatmaps = [
                                        ['title' => 'Heatmap: Active Users', 'field' => 'active_total', 'max' => $heat_max_active, 'rgb' => '13,110,253', 'col' => 'col-lg-6'],
                                        ['title' => 'Heatmap: New Users', 'field' => 'new_total', 'max' => $heat_max_new, 'rgb' => '25,135,84', 'col' => 'col-lg-6'],
                                        ['title' => 'Heatmap: Users Who Left', 'field' => 'left_total', 'max' => $heat_max_left, 'rgb' => '220,53,69', 'col' => 'col-12'],
                                    ];
                                    ?>
                                    <div class="row">
                                        <?php foreach ($heatmaps as $hm): ?>
                                            <div class="<?= $hm['col'] ?>">
                                                <div class="card">
                                                    <div class="card-header">
                                                        <h5 class="mb-0"><?= $hm['title'] ?> (academic year by month)</h5>
                                                    </div>
                                                    <div class="card-body">
                                                        <div class="table-responsive">
                                                            <table class="table table-bordered heat-table mb-0">
                                                                <thead class="table-dark">
                                                                    <tr>
                                                                        <th>AY</th>
                                                                        <?php foreach ($ay_month_names as $mname): ?><th class="text-center"><?= $mname ?></th><?php endforeach; ?>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php for ($ayi = $end_ay; $ayi >= $start_ay; $ayi--): ?>
                                                                        <tr>
                                                                            <th><?= ay_label($ayi) ?></th>
                                                                            <?php foreach ($ay_keys[$ayi] as $key):
                                                                                $r = $months[$key];
                                                                                echo heat_cell($r[$hm['field']], $hm['max'], $r['status'], $hm['rgb']);
                                                                            endforeach; ?>
                                                                        </tr>
                                                                    <?php endfor; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <!-- Academic year summary -->
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Academic Year Summary</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="table-responsive">
                                                <table class="table table-striped table-hover">
                                                    <thead class="table-dark">
                                                        <tr>
                                                            <th>Academic Year</th>
                                                            <th>Avg Monthly Active</th>
                                                            <th>Peak Active Month</th>
                                                            <th>Avg Active Days / Month</th>
                                                            <th>New Students</th>
                                                            <th>New Associates</th>
                                                            <th>Total New</th>
                                                            <th>New vs Previous AY</th>
                                                            <th>Peak New-User Month</th>
                                                            <th>Students Left</th>
                                                            <th>Associates Left</th>
                                                            <th>Total Left</th>
                                                            <th>Net (New - Left)</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php for ($ayi = $end_ay; $ayi >= $start_ay; $ayi--): $ys = $ay_summary[$ayi]; ?>
                                                            <tr class="<?= $ys['in_progress'] ? 'table-partial' : '' ?>">
                                                                <td><strong><?= htmlspecialchars($ys['label']) ?></strong><?= $ys['in_progress'] ? ' <span class="badge bg-warning text-dark">in progress</span>' : '' ?></td>
                                                                <td><?= $ys['avg_active'] ?></td>
                                                                <td><?= htmlspecialchars($ys['peak_active']) ?></td>
                                                                <td><?= $ys['avg_days'] ?></td>
                                                                <td><?= (int)$ys['new_students'] ?></td>
                                                                <td><?= (int)$ys['new_associates'] ?></td>
                                                                <td><strong><?= (int)$ys['new_total'] ?></strong></td>
                                                                <td><?= $ys['in_progress'] ? '<span class="text-muted">see like-for-like</span>' : fmt_pct($ys['new_vs_prev']) ?></td>
                                                                <td><?= htmlspecialchars($ys['peak_new']) ?></td>
                                                                <td><?= $include_students ? (int)$ys['left_students'] : '–' ?></td>
                                                                <td><?= $include_associates ? (int)$ys['left_associates'] : '–' ?></td>
                                                                <td><strong><?= (int)$ys['left_total'] ?></strong></td>
                                                                <td><?= fmt_signed($ys['net']) ?></td>
                                                            </tr>
                                                        <?php endfor; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Monthly detail (loaded only when the user asks for it) -->
                                    <div class="card">
                                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                            <h5 class="mb-0">Monthly Detail</h5>
                                            <button class="btn btn-sm btn-outline-primary d-none" id="detailExportBtn" onclick="exportToExcel()">
                                                <i class="bi bi-download"></i> Export to Excel
                                            </button>
                                        </div>
                                        <div class="card-body">
                                            <div id="detailPrompt" class="text-center py-3">
                                                <p class="text-muted mb-2">The full month-by-month numbers behind the charts. Load them only if you need the detail.</p>
                                                <button type="button" class="btn btn-primary btn-sm" id="detailLoadBtn" onclick="loadMonthlyDetail()">
                                                    <i class="bi bi-table"></i> Show monthly detail
                                                </button>
                                            </div>
                                            <div id="detailContent"></div>
                                        </div>
                                    </div>

                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- ===== How to analyze this data ===== -->
    <div class="modal fade" id="analysisGuideModal" tabindex="-1" aria-labelledby="analysisGuideModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="analysisGuideModalLabel">
                        <i class="bi bi-graph-up"></i> How to Analyze This Data
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-light border">
                        <strong>The main idea:</strong> every yearly chart shows one line per academic year (April to March) on the same
                        Apr to Mar axis. To compare years, read <em>one month at a time, from line to line</em>, instead of following a single line from left to right.
                        The <strong>Monthly Attendance View</strong> works the same way for days: pick a month, add other months to compare, and read day by day.
                    </div>

                    <p class="fw-bold mb-1">Suggested order of reading</p>
                    <ol class="mb-3">
                        <li><strong>Monthly Attendance View</strong>: how did attendance move day by day within a month, and how does it compare with other months?</li>
                        <li><strong>Active Days</strong>: were we open on the same number of days?</li>
                        <li><strong>Active Users</strong>: did attendance go up or down?</li>
                        <li><strong>New vs Left</strong>: did we gain or lose people?</li>
                        <li><strong>Enrolled at Month End</strong>: what is the net result?</li>
                        <li><strong>Seasonality and heatmaps</strong>: which months repeat every year?</li>
                    </ol>

                    <div class="accordion" id="analysisGuideAccordion">

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#agMonthly">
                                    <i class="bi bi-calendar3 me-2"></i> Monthly Attendance View
                                </button>
                            </h2>
                            <div id="agMonthly" class="accordion-collapse collapse show" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-2">
                                        <li>Each point is the number of different people who punched in on that day of the month.</li>
                                        <li>Add up to 4 months with <em>Compare with</em>, or use the quick buttons for the previous month and the same month last year.</li>
                                        <li>Days line up by date. Hover over a point to see the weekday, which helps when one month has more weekends than another.</li>
                                        <li>The summary table shows unique users, active days, average users per active day, and the change in that average against the first month.</li>
                                        <li>Days with no attendance (holidays, closures) and days still to come are not plotted. The line simply continues to the next day with data.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agDays">
                                    <i class="bi bi-calendar-check me-2"></i> Active Days per Month
                                </button>
                            </h2>
                            <div id="agDays" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <p>Counts the calendar days in the month on which at least one person punched in. It is a good measure of working days.</p>
                                    <table class="table table-sm table-bordered">
                                        <thead class="table-light">
                                            <tr>
                                                <th>If you see</th>
                                                <th>It usually means</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td>Active days and active users both fall</td>
                                                <td>Fewer working days (holidays, closures, exams). Not necessarily a real drop in engagement.</td>
                                            </tr>
                                            <tr>
                                                <td>Active days stay the same but active users fall</td>
                                                <td>A genuine drop in participation. Look at the Users Who Left chart next.</td>
                                            </tr>
                                            <tr>
                                                <td>Active days rise but active users stay flat</td>
                                                <td>Same people attending on more days, or a longer working month.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <p class="mb-0 small text-muted">Always read this chart before judging a dip in active users.</p>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agActive">
                                    <i class="bi bi-people me-2"></i> Unique Active Users
                                </button>
                            </h2>
                            <div id="agActive" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-2">
                                        <li>Each point is the number of <strong>different</strong> people who attended at least once in that month.</li>
                                        <li>A line sitting above last year's line in the same months means more people are attending than before.</li>
                                        <li>A gap that opens and keeps widening is a trend. A single dip that recovers next month is usually seasonal.</li>
                                        <li>Use the dropdown on the chart to split students from associates and find out which group is driving a change.</li>
                                    </ul>
                                    <p class="mb-0 small text-muted">Monthly unique counts cannot be added together, because the same person appears in many months.</p>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agNew">
                                    <i class="bi bi-person-plus me-2"></i> New Admissions and Joinees
                                </button>
                            </h2>
                            <div id="agNew" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0">
                                        <li>Students are counted by <strong>date of admission</strong>, associates by <strong>date of joining</strong>. Attendance plays no part in these numbers.</li>
                                        <li>Peaks show when admission drives or recruitment happen. If the peak month is the same every year, plan campaigns and onboarding ahead of it.</li>
                                        <li>If one year's peak is much lower than the others, check what was different in that year, such as timing of the campaign or capacity limits.</li>
                                        <li><em>New Users as % of Active</em> shows how much of the current activity comes from newcomers. A very high share means the base depends heavily on new joiners.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agLeft">
                                    <i class="bi bi-person-dash me-2"></i> Users Who Left
                                </button>
                            </h2>
                            <div id="agLeft" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-2">
                                        <li>Counts people whose status is <strong>Inactive</strong>, placed in the month of their effective date.</li>
                                        <li>Look for months where the line spikes every year. These are your risk months, often around the end of a session or exams.</li>
                                        <li>Compare with the New Users chart for the same month. If Left is above New, the base is shrinking in that month.</li>
                                        <li>For the reasons behind student exits, open the Student Attrition report and read the remarks.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agEnrolled">
                                    <i class="bi bi-bar-chart-steps me-2"></i> Enrolled at Month End
                                </button>
                            </h2>
                            <div id="agEnrolled" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0">
                                        <li>The headcount still on the rolls at the end of each month. This is the net result of New minus Left.</li>
                                        <li>A line that climbs through the year means growth. A flat line means joiners and leavers are balancing out. A line that falls means exits are outpacing intake.</li>
                                        <li>Enrolled counts people on the rolls, while Active counts people who actually attended. A large gap between the two means many enrolled people are not attending.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agHeat">
                                    <i class="bi bi-grid-3x3 me-2"></i> Seasonality, Heatmaps and Summary
                                </button>
                            </h2>
                            <div id="agHeat" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0">
                                        <li><strong>Seasonality chart</strong>: the average for each month across all academic years. The tallest bars are the usual busy months.</li>
                                        <li><strong>Heatmaps</strong>: darker cells mean higher numbers. Scan a column from top to bottom. A column that is dark in every row is a reliable seasonal pattern.</li>
                                        <li><strong>Academic Year Summary</strong>: one row per year. Use <em>New vs Previous AY</em> and <em>Net (New - Left)</em> for the quick verdict on each year.</li>
                                        <li><strong>Monthly Detail</strong>: the full numbers behind every chart. It loads only when you click <em>Show monthly detail</em>. Export it to Excel for your own analysis.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#agCaution">
                                    <i class="bi bi-exclamation-triangle me-2"></i> Things to Keep in Mind
                                </button>
                            </h2>
                            <div id="agCaution" class="accordion-collapse collapse" data-bs-parent="#analysisGuideAccordion">
                                <div class="accordion-body">
                                    <ul class="mb-0">
                                        <li><strong>The current month is incomplete.</strong> It is marked with * and drawn on the chart, so its line may look like a sudden drop. Ignore it for trends.</li>
                                        <li><strong>The current academic year is in progress.</strong> Use the like-for-like cards, which compare it with the previous year over the same months, instead of comparing full-year totals.</li>
                                        <li><strong>Active numbers depend on attendance being marked.</strong> A missing punch-in is counted as absence.</li>
                                        <li><strong>Location filter</strong> uses the preferred branch for students and the base branch for associates.</li>
                                        <li><strong>Status changes use the effective date.</strong> If an effective date is entered late or wrongly, the exit appears in the wrong month.</li>
                                        <li>Percentages on small numbers swing a lot. Before reacting to +50%, check whether it is 2 people becoming 3.</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <!-- ===== /How to analyze this data ===== -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        function exportToExcel() {
            const table = document.getElementById('monthlyDetailTable');
            if (!table) return;
            const ws = XLSX.utils.table_to_sheet(table);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, 'UserTrends');
            XLSX.writeFile(wb, 'User_Trend_Analytics_AcademicYear.xlsx');
        }

        // Monthly Detail is fetched only when the user clicks "Show monthly detail"
        async function loadMonthlyDetail() {
            const btn = document.getElementById('detailLoadBtn');
            const box = document.getElementById('detailContent');
            if (!btn || !box) return;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Loading...';
            try {
                const params = new URLSearchParams(window.location.search);
                params.set('ajax', 'detail');
                const res = await fetch('?' + params.toString(), {
                    credentials: 'same-origin'
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                box.innerHTML = await res.text();
                document.getElementById('detailPrompt').classList.add('d-none');
                document.getElementById('detailExportBtn').classList.remove('d-none');
            } catch (e) {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Retry';
                box.innerHTML = '<div class="alert alert-danger mb-0">Could not load the monthly detail.</div>';
            }
        }

        // Keep the academic-year range valid
        document.getElementById('start_ay')?.addEventListener('change', function() {
            const end = document.getElementById('end_ay');
            if (parseInt(this.value) > parseInt(end.value)) end.value = this.value;
        });
        document.getElementById('end_ay')?.addEventListener('change', function() {
            const start = document.getElementById('start_ay');
            if (parseInt(this.value) < parseInt(start.value)) start.value = this.value;
        });

        <?php if ($has_data): ?>
            const AY_MONTHS = <?= json_encode($ay_month_names) ?>;
            const yearColors = <?= json_encode($year_colors) ?>;
            const ayLabels = <?= json_encode($ay_labels) ?>;
            const chartData = <?= json_encode($ay_series) ?>;
            const defaultWhich = <?= json_encode($default_which) ?>;

            // One line (or bar group) per academic year on a shared Apr..Mar axis
            function makeAyChart(canvasId, prefix, type, yTitle, selectId, fixedWhich) {
                const canvas = document.getElementById(canvasId);
                if (!canvas) return;
                const select = selectId ? document.getElementById(selectId) : null;
                const ays = Object.keys(chartData[prefix + '_total']);

                const build = (which) => ays.map((ay, i) => {
                    const color = yearColors[i % yearColors.length];
                    const ds = {
                        label: ayLabels[ay],
                        data: chartData[prefix + '_' + which][ay]
                    };
                    if (type === 'bar') {
                        ds.backgroundColor = color;
                    } else {
                        ds.borderColor = color;
                        ds.backgroundColor = color;
                        ds.borderWidth = 2;
                        ds.tension = 0.2;
                        ds.fill = false;
                    }
                    return ds;
                });

                const chart = new Chart(canvas, {
                    type: type,
                    data: {
                        labels: AY_MONTHS,
                        datasets: build(select ? select.value : (fixedWhich || defaultWhich))
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        plugins: {
                            legend: {
                                position: 'top'
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                title: {
                                    display: true,
                                    text: yTitle
                                }
                            }
                        }
                    }
                });

                if (select) {
                    select.addEventListener('change', () => {
                        chart.data.datasets = build(select.value);
                        chart.update();
                    });
                }
            }

            makeAyChart('activeChart', 'active', 'line', 'Unique active users', 'sel_active');
            makeAyChart('daysChart', 'days', 'line', 'Days with attendance', null, 'total');
            makeAyChart('newChart', 'new', 'line', 'New users', 'sel_new');
            makeAyChart('leftChart', 'left', 'line', 'Users who left', 'sel_left');
            makeAyChart('enrolledChart', 'enrolled', 'line', 'Enrolled at month end', 'sel_enrolled');

            // ---------- Monthly attendance view ----------
            (function() {
                const MV_LOCATION = <?= (int)$selected_location ?>;
                const MV_OPTIONS = <?= json_encode(array_column($month_options, 'label', 'key')) ?>;
                const MAX_COMPARE = 4;

                const el = id => document.getElementById(id);
                const monthSel = el('mv_month'),
                    cmpSel = el('mv_compare'),
                    whoSel = el('mv_who'),
                    typeSel = el('mv_type');
                if (!monthSel || !monthSel.options.length) return;

                whoSel.value = defaultWhich;
                // Default the "compare with" picker to the month before the newest one
                if (cmpSel.options.length > 1) cmpSel.selectedIndex = 1;

                let compare = [];
                const cache = {};
                let chart = null;
                let renderToken = 0;

                const shift = (key, delta) => {
                    const [y, m] = key.split('-').map(Number);
                    const d = new Date(y, m - 1 + delta, 1);
                    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
                };
                const say = t => el('mv_msg').textContent = t || '';

                async function getMonths(keys) {
                    const missing = keys.filter(k => !cache[k]);
                    if (missing.length) {
                        try {
                            const res = await fetch('?ajax=daily&location=' + MV_LOCATION + '&months=' + missing.join(','));
                            const json = await res.json();
                            (json.months || []).forEach(m => cache[m.key] = m);
                        } catch (e) {
                            say('Could not load attendance data.');
                        }
                    }
                    return keys.map(k => cache[k]).filter(Boolean);
                }

                function addCompare(key) {
                    say('');
                    if (!MV_OPTIONS[key]) return say('No attendance data exists for that month.');
                    if (key === monthSel.value || compare.includes(key)) return say('That month is already shown.');
                    if (compare.length >= MAX_COMPARE) return say('You can compare up to ' + MAX_COMPARE + ' months.');
                    compare.push(key);
                    render();
                }

                function renderChips() {
                    el('mv_chips').innerHTML = compare.map(k =>
                        '<span class="badge bg-secondary me-1">' + MV_OPTIONS[k] +
                        ' <button type="button" class="btn-close btn-close-white ms-1" style="font-size:.6rem" data-k="' + k + '"></button></span>'
                    ).join('');
                }

                async function render() {
                    const token = ++renderToken;
                    compare = compare.filter(k => k !== monthSel.value);
                    renderChips();
                    const keys = [monthSel.value, ...compare];
                    const months = await getMonths(keys);
                    if (token !== renderToken) return; // a newer render superseded this one

                    const who = whoSel.value,
                        type = typeSel.value;
                    const maxDays = Math.max(...months.map(m => m.dim), 28);

                    const datasets = months.map((m, i) => {
                        const color = yearColors[i % yearColors.length];
                        const ds = {
                            label: m.label + (m.partial ? ' (in progress)' : ''),
                            // Days with zero users are not plotted (null = skipped)
                            data: m.series[who].map(v => (v === 0 ? null : v)),
                            weekdays: m.weekdays
                        };
                        if (type === 'bar') {
                            ds.backgroundColor = color;
                        } else {
                            ds.borderColor = color;
                            ds.backgroundColor = color;
                            ds.borderWidth = i === 0 ? 3 : 2;
                            ds.tension = 0.2;
                            ds.pointRadius = 3;
                            ds.spanGaps = true; // continue the line to the next day with data
                        }
                        return ds;
                    });

                    if (chart) chart.destroy();
                    chart = new Chart(el('monthlyChart'), {
                        type: type,
                        data: {
                            labels: Array.from({
                                length: maxDays
                            }, (_, i) => i + 1),
                            datasets: datasets
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            plugins: {
                                legend: {
                                    position: 'top'
                                },
                                tooltip: {
                                    callbacks: {
                                        title: items => 'Day ' + items[0].label,
                                        label: ctx => {
                                            const wd = ctx.dataset.weekdays ? ctx.dataset.weekdays[ctx.dataIndex] : '';
                                            return ctx.dataset.label + ': ' + ctx.formattedValue + (wd ? ' (' + wd + ')' : '');
                                        }
                                    }
                                }
                            },
                            scales: {
                                x: {
                                    title: {
                                        display: true,
                                        text: 'Day of month'
                                    }
                                },
                                y: {
                                    beginAtZero: true,
                                    title: {
                                        display: true,
                                        text: 'Unique users'
                                    },
                                    ticks: {
                                        precision: 0
                                    }
                                }
                            }
                        }
                    });

                    // Summary table
                    let baseAvg = null;
                    el('mv_summary').innerHTML = months.map((m, i) => {
                        const s = m.series[who].filter(v => v !== null);
                        const activeDays = s.filter(v => v > 0).length;
                        const sum = s.reduce((a, b) => a + b, 0);
                        const avg = activeDays ? +(sum / activeDays).toFixed(1) : 0;
                        if (i === 0) baseAvg = avg;
                        let peakV = -1,
                            peakD = 0;
                        m.series[who].forEach((v, d) => {
                            if (v !== null && v > peakV) {
                                peakV = v;
                                peakD = d + 1;
                            }
                        });
                        let vs = '–';
                        if (i > 0 && baseAvg > 0) {
                            const p = ((avg - baseAvg) / baseAvg * 100).toFixed(1);
                            vs = '<span class="' + (p > 0 ? 'text-success' : p < 0 ? 'text-danger' : 'text-muted') + '">' + (p > 0 ? '+' : '') + p + '%</span>';
                        }
                        return '<tr><td><strong>' + m.label + '</strong>' + (m.partial ? ' <span class="badge bg-warning text-dark">in progress</span>' : '') + '</td>' +
                            '<td>' + m.unique[who] + '</td><td>' + activeDays + '</td><td>' + avg + '</td><td>' + vs + '</td>' +
                            '<td>' + (peakV > 0 ? 'Day ' + peakD + ' (' + peakV + ')' : '–') + '</td></tr>';
                    }).join('');
                }

                monthSel.addEventListener('change', () => {
                    say('');
                    render();
                });
                whoSel.addEventListener('change', render);
                typeSel.addEventListener('change', render);
                el('mv_add').addEventListener('click', () => addCompare(cmpSel.value));
                el('mv_prev').addEventListener('click', () => addCompare(shift(monthSel.value, -1)));
                el('mv_lastyear').addEventListener('click', () => addCompare(shift(monthSel.value, -12)));
                el('mv_chips').addEventListener('click', e => {
                    const k = e.target.dataset && e.target.dataset.k;
                    if (k) {
                        compare = compare.filter(x => x !== k);
                        render();
                    }
                });

                render();
            })();

            // Seasonality (Apr..Mar)
            new Chart(document.getElementById('seasonChart'), {
                data: {
                    labels: AY_MONTHS,
                    datasets: [{
                            type: 'bar',
                            label: 'Avg active users',
                            data: <?= json_encode(array_values($season_active_avg)) ?>,
                            backgroundColor: 'rgba(13,110,253,0.6)',
                            yAxisID: 'y'
                        },
                        {
                            type: 'line',
                            label: 'Avg new users',
                            data: <?= json_encode(array_values($season_new_avg)) ?>,
                            borderColor: '#198754',
                            backgroundColor: '#198754',
                            borderWidth: 3,
                            tension: 0.2,
                            yAxisID: 'y1'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        mode: 'index',
                        intersect: false
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            position: 'left',
                            title: {
                                display: true,
                                text: 'Avg active users'
                            }
                        },
                        y1: {
                            beginAtZero: true,
                            position: 'right',
                            grid: {
                                drawOnChartArea: false
                            },
                            title: {
                                display: true,
                                text: 'Avg new users'
                            }
                        }
                    }
                }
            });
        <?php endif; ?>
    </script>
</body>

</html>