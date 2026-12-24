<?php
/**
 * Health hub – one page engine for
 *   health_portal.php   ($HUB_MODE = 'student')   – students
 *   community_care.php  ($HUB_MODE = 'community') – community beneficiaries (public_health_records)
 * Tabs: dashboard, health-records, period-tracking, pad-distribution, reports.
 * The save / view / report endpoints are shared and unchanged.
 */

$isCommunity = ($HUB_MODE ?? 'student') === 'community';
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$PAD_ITEM = 149;

$HUB = $isCommunity ? [
    'title' => 'Community Care', 'person' => 'Beneficiary', 'people' => 'Beneficiaries', 'script' => 'community_care',
    'source' => 'public_health', 'self' => 'community_care.php',
    // person table, alias p
    'join' => 'JOIN public_health_records p ON %s = p.id::varchar',
    'name' => 'p.name', 'gender' => 'p.gender', 'dob' => 'p.date_of_birth', 'extra' => "p.contact_number AS contact, ''::text AS class",
    'search' => "(p.name ILIKE \$%d OR p.id::text ILIKE \$%d OR p.contact_number ILIKE \$%d)",
] : [
    'title' => 'Student Health', 'person' => 'Student', 'people' => 'Students', 'script' => 'health_portal',
    'source' => 'student', 'self' => 'health_portal.php',
    'join' => 'JOIN rssimyprofile_student p ON %s = p.student_id',
    'name' => 'p.studentname', 'gender' => 'p.gender', 'dob' => 'p.dateofbirth', 'extra' => 'p.contact AS contact, p.class AS class',
    'search' => "(p.studentname ILIKE \$%d OR p.student_id::text ILIKE \$%d OR p.contact ILIKE \$%d)",
];

// ---------- Academic year ----------
$cy = (int)date('Y'); $cm = (int)date('n');
$currentAY = $cm >= 4 ? "$cy-" . ($cy + 1) : ($cy - 1) . "-$cy";
$ayOptions = [];
for ($i = 0; $i < 3; $i++) { $y = $cy - $i; $ayOptions[] = $cm >= 4 ? "$y-" . ($y + 1) : ($y - 1) . "-$y"; }
$selectedAY = $_GET['academic_year'] ?? $currentAY;
if (!preg_match('/^(\d{4})-(\d{4})$/', $selectedAY, $m) || (int)$m[2] !== (int)$m[1] + 1) $selectedAY = $currentAY;
[$ayStartY, $ayEndY] = array_map('intval', explode('-', $selectedAY));
$ayStart = "$ayStartY-04-01";
$ayEnd = "$ayEndY-03-31";
$ayOf = fn($d) => ((int)date('n', strtotime($d)) >= 4) ? date('Y', strtotime($d)) . '-' . (date('Y', strtotime($d)) + 1) : (date('Y', strtotime($d)) - 1) . '-' . date('Y', strtotime($d));

$TABS = [
    'dashboard' => ['Dashboard', 'bi-speedometer2'],
    'health-records' => ['Health checks', 'bi-clipboard2-pulse'],
    'period-tracking' => ['Period tracking', 'bi-calendar-heart'],
    'pad-distribution' => ['Sanitary pads', 'bi-box-seam'],
    'reports' => ['Reports', 'bi-graph-up'],
];
$tab = isset($TABS[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'dashboard';
$PER_PAGE = 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$g = fn($k) => trim((string)($_GET[$k] ?? ''));
$isDate = fn($d) => (bool)DateTime::createFromFormat('!Y-m-d', $d);

$tabUrl = function ($t, $extra = []) use ($selectedAY, $HUB) {
    return $HUB['self'] . '?' . http_build_query(array_merge(['tab' => $t, 'academic_year' => $selectedAY], $extra));
};
$pageUrl = function ($p) {
    $q = $_GET;
    $q['page'] = $p;
    return '?' . http_build_query($q);
};
$rows = fn($sql, $p = []) => ($r = pg_query_params($GLOBALS['con'], $sql, $p)) ? (pg_fetch_all($r) ?: []) : [];
$one = fn($sql, $p = []) => ($r = pg_query_params($GLOBALS['con'], $sql, $p)) ? pg_fetch_assoc($r) : null;

// ---------- Classes (student filters) ----------
$classes = $isCommunity ? [] : array_column($rows("SELECT DISTINCT class FROM rssimyprofile_student WHERE filterstatus='Active' AND class IS NOT NULL ORDER BY class"), 'class');

// ---------- Health status (screening) ----------
function hh_statuses($age, $bmi, $bp, $vl, $vr)
{
    $age = (int)$age; $bmi = (float)$bmi; $s = [];
    $child = [4 => [14.0, 16.8, 17.8], 5 => [13.8, 17.2, 18.4], 6 => [13.6, 17.6, 19.2], 7 => [13.5, 18.0, 20.0], 8 => [13.5, 18.5, 21.0],
        9 => [13.8, 19.2, 22.0], 10 => [14.2, 20.0, 23.0], 11 => [14.8, 20.8, 24.0], 12 => [15.5, 21.5, 25.0], 13 => [16.0, 22.0, 26.0],
        14 => [16.5, 22.5, 26.5], 15 => [17.0, 23.0, 27.0]];
    if ($bmi > 0 && $age >= 4 && $age <= 15 && isset($child[$age])) {
        [$thin, $over, $obese] = $child[$age];
        if ($bmi < $thin) $s[] = ['BMI', 'Underweight', 'info', 'bi-info-circle', 'Thin for age'];
        elseif ($bmi >= $obese) $s[] = ['BMI', 'Obese', 'bad', 'bi-exclamation-triangle-fill', 'Obese for age'];
        elseif ($bmi >= $over) $s[] = ['BMI', 'Overweight', 'warn', 'bi-exclamation-triangle', 'At risk of overweight'];
    } elseif ($bmi > 0 && $age >= 16 && $age <= 75) {
        if ($bmi < 18.5) $s[] = ['BMI', 'Underweight', 'info', 'bi-info-circle', 'BMI below 18.5 (adult)'];
        elseif ($bmi >= 30) $s[] = ['BMI', 'Obese', 'bad', 'bi-exclamation-triangle-fill', 'BMI 30 or more (adult)'];
        elseif ($bmi >= 25) $s[] = ['BMI', 'Overweight', 'warn', 'bi-exclamation-triangle', 'BMI 25–29.9 (adult)'];
    }
    if (preg_match('/^\s*(\d+)\s*\/\s*(\d+)\s*$/', (string)$bp, $mm)) {
        [$sys, $dia] = [(int)$mm[1], (int)$mm[2]];
        if ($sys >= 130 || $dia >= 85) $s[] = ['BP', 'High BP', 'bad', 'bi-heart-pulse', '130/85 mmHg or more'];
        elseif ($sys >= 120) $s[] = ['BP', 'Elevated BP', 'warn', 'bi-heart', '120–129 / below 85 mmHg'];
        elseif ($sys < 90 || $dia < 60) $s[] = ['BP', 'Low BP', 'info', 'bi-heart', 'Below 90/60 mmHg'];
    }
    $ratio = function ($v) { return preg_match('/^\s*(\d+)\s*\/\s*(\d+)\s*$/', (string)$v, $x) && (int)$x[1] > 0 ? (int)$x[2] / (int)$x[1] : 0; };
    if ($ratio($vl) > 2 || $ratio($vr) > 2) $s[] = ['Vision', 'Vision concern', 'warn', 'bi-eye-slash', 'One or both eyes worse than 20/40'];
    return $s ?: [['Overall', 'Normal', 'ok', 'bi-check-circle', 'All readings in the normal range']];
}

// ---------- Linked students (community), fetched once for all rows ----------
function hh_linked($con, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn($v) => $v !== '')));
    if (!$ids) return [];
    $arr = '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $ids)) . '}';
    $out = [];
    $r = pg_query_params($con, "SELECT psr.parent_id::text AS pid, s.student_id, s.studentname, s.filterstatus
        FROM parent_student_relationships psr JOIN rssimyprofile_student s ON s.student_id = psr.student_id
        WHERE psr.parent_id::text = ANY($1::text[])", [$arr]);
    foreach ($r ? (pg_fetch_all($r) ?: []) : [] as $x) $out[$x['pid']][] = $x;
    return $out;
}
function hh_badge(array $linked, $h)
{
    if (!$linked) return '';
    $active = array_filter($linked, fn($x) => $x['filterstatus'] === 'Active');
    $tip = 'Linked student' . (count($linked) > 1 ? 's' : '') . ': ' . implode(', ', array_map(fn($x) => $x['studentname'] . ' (' . $x['student_id'] . ', ' . $x['filterstatus'] . ')', $linked));
    return ' <i class="bi ' . ($active ? 'bi-patch-check-fill text-primary' : 'bi-patch-exclamation text-secondary') . '" title="' . $h($tip) . '"></i>';
}

// ---------- Shared WHERE pieces ----------
function hh_filter(&$where, &$params, $sql, ...$vals)
{
    foreach ($vals as $v) $params[] = $v;
    $n = count($params);
    $nums = range($n - count($vals) + 1, $n);
    $where[] = vsprintf($sql, $nums);
}

// ---------- Dashboard numbers ----------
if ($isCommunity) {
    $stats = $one("SELECT
        (SELECT COUNT(*) FROM public_health_records WHERE created_at::date <= $2::date AND (NULLIF(effectivefrom::text, '') IS NULL OR NULLIF(effectivefrom::text, '')::date > $2::date)) AS people,
        (SELECT COUNT(*) FROM student_health_records shr JOIN public_health_records p ON p.id::varchar = shr.student_id WHERE shr.record_date BETWEEN $1::date AND $2::date) AS checks,
        (SELECT COALESCE(SUM(so.quantity_distributed),0) FROM stock_out so JOIN public_health_records p ON so.distributed_to = p.id::varchar WHERE so.date BETWEEN $1::date AND $2::date AND so.item_distributed = $3) AS pads,
        (SELECT COUNT(*) FROM student_period_records pr JOIN public_health_records p ON pr.student_id = p.id::varchar WHERE pr.cycle_start_date BETWEEN $1::date AND $2::date) AS periods",
        [$ayStart, $ayEnd, $PAD_ITEM]);
} else {
    $stats = $one("SELECT
        (SELECT COUNT(*) FROM rssimyprofile_student WHERE NULLIF(doa::text, '')::date <= $2::date AND (NULLIF(effectivefrom::text, '') IS NULL OR NULLIF(effectivefrom::text, '')::date > $2::date)) AS people,
        (SELECT COUNT(*) FROM student_health_records shr JOIN rssimyprofile_student s ON s.student_id = shr.student_id WHERE shr.record_date BETWEEN $1::date AND $2::date) AS checks,
        (SELECT COALESCE(SUM(so.quantity_distributed),0) FROM stock_out so JOIN rssimyprofile_student s ON so.distributed_to = s.student_id WHERE so.date BETWEEN $1::date AND $2::date AND so.item_distributed = $3) AS pads,
        (SELECT COUNT(*) FROM student_period_records pr JOIN rssimyprofile_student s ON pr.student_id = s.student_id WHERE s.gender = 'Female' AND pr.cycle_start_date BETWEEN $1::date AND $2::date) AS periods",
        [$ayStart, $ayEnd, $PAD_ITEM]);
}
$stats = $stats ?: ['people' => 0, 'checks' => 0, 'pads' => 0, 'periods' => 0];

// ---------- Data for the open tab ----------
$list = []; $total = 0; $linked = []; $filters = [];
$personSel = "{$HUB['name']} AS pname, {$HUB['gender']} AS pgender, {$HUB['extra']}";

if ($tab === 'dashboard') {
    $recent = $rows("SELECT sh.id, sh.record_date, sh.student_id, $personSel, st.fullname AS recorded_by_name,
            EXTRACT(YEAR FROM AGE(sh.record_date::date, {$HUB['dob']}::date))::int AS age_at_record
        FROM student_health_records sh " . sprintf($HUB['join'], 'sh.student_id') . "
        LEFT JOIN rssimyaccount_members st ON sh.recorded_by = st.associatenumber
        WHERE sh.record_date BETWEEN $1::date AND $2::date ORDER BY sh.record_date DESC, sh.id DESC LIMIT 6", [$ayStart, $ayEnd]);
    if ($isCommunity) {
        // Beneficiary list
        $filters['bsearch'] = $g('search');
        $where = []; $params = [];
        if (isset($_GET['academic_year'])) hh_filter($where, $params, "phr.created_at::date <= \$%d::date AND (NULLIF(phr.effectivefrom::text, '') IS NULL OR NULLIF(phr.effectivefrom::text, '')::date > \$%d::date)", $ayEnd, $ayEnd);
        if ($filters['bsearch'] !== '') {
            $params[] = '%' . $filters['bsearch'] . '%';
            $n = count($params);
            $where[] = "(phr.name ILIKE \$$n OR phr.contact_number ILIKE \$$n OR phr.email ILIKE \$$n OR phr.id IN (
                SELECT psr.parent_id FROM parent_student_relationships psr JOIN rssimyprofile_student s ON psr.student_id = s.student_id
                WHERE s.student_id ILIKE \$$n OR s.studentname ILIKE \$$n))";
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int)($one("SELECT COUNT(*) AS c FROM public_health_records phr $w", $params)['c'] ?? 0);
        $BEN_PER = 10;
        $params2 = array_merge($params, [$BEN_PER, ($page - 1) * $BEN_PER]);
        $list = $rows("SELECT phr.* FROM public_health_records phr $w ORDER BY phr.created_at DESC, phr.id DESC LIMIT \$" . (count($params) + 1) . " OFFSET \$" . (count($params) + 2), $params2);
        $linked = hh_linked($con, array_column($list, 'id'));
        $pages = max(1, (int)ceil($total / $BEN_PER));
        $linkedRecent = hh_linked($con, array_column($recent, 'student_id'));
    }
} elseif (in_array($tab, ['health-records', 'period-tracking', 'pad-distribution'], true)) {
    $where = []; $params = [];
    $filters = ['class' => $g('class'), 'search' => $g('search'), 'gender' => $g('gender'), 'month' => $g('month')];
    if ($tab === 'health-records') {
        $filters['start_date'] = $isDate($g('start_date')) ? $g('start_date') : date('Y-m-d', strtotime('-1 month'));
        $filters['end_date'] = $isDate($g('end_date')) ? $g('end_date') : date('Y-m-d');
        hh_filter($where, $params, 'sh.record_date BETWEEN $%d::date AND $%d::date', $ayStart, $ayEnd);
        hh_filter($where, $params, 'sh.record_date BETWEEN $%d::date AND $%d::date', $filters['start_date'], $filters['end_date']);
        if (in_array($filters['gender'], ['Male', 'Female'], true)) hh_filter($where, $params, "{$HUB['gender']} = \$%d", $filters['gender']);
        $from = "FROM student_health_records sh " . sprintf($HUB['join'], 'sh.student_id') . " LEFT JOIN rssimyaccount_members st ON sh.recorded_by = st.associatenumber";
        $select = "sh.*, $personSel, st.fullname AS recorded_by_name, EXTRACT(YEAR FROM AGE(sh.record_date::date, {$HUB['dob']}::date))::int AS age_at_record";
        $order = 'sh.created_at DESC, sh.id DESC';
        $pidCol = 'student_id';
    } elseif ($tab === 'period-tracking') {
        hh_filter($where, $params, 'pr.cycle_start_date BETWEEN $%d::date AND $%d::date', $ayStart, $ayEnd);
        $where[] = "{$HUB['gender']} = 'Female'";
        if (preg_match('/^\d{4}-\d{2}$/', $filters['month'])) {
            hh_filter($where, $params, "pr.cycle_start_date >= \$%d::date AND pr.cycle_start_date < (\$%d::date + interval '1 month')", $filters['month'] . '-01', $filters['month'] . '-01');
        } else $filters['month'] = '';
        $from = "FROM student_period_records pr " . sprintf($HUB['join'], 'pr.student_id') . " LEFT JOIN rssimyaccount_members st ON pr.recorded_by = st.associatenumber";
        $select = "pr.*, $personSel, st.fullname AS recorded_by_name";
        $order = 'pr.cycle_start_date DESC, pr.id DESC';
        $pidCol = 'student_id';
    } else {
        hh_filter($where, $params, 'pd.date BETWEEN $%d::date AND $%d::date', $ayStart, $ayEnd);
        hh_filter($where, $params, 'pd.item_distributed = $%d', $PAD_ITEM);
        $where[] = "{$HUB['gender']} = 'Female'";
        if (ctype_digit($filters['month']) && (int)$filters['month'] >= 1 && (int)$filters['month'] <= 12) {
            hh_filter($where, $params, 'EXTRACT(MONTH FROM pd.date) = $%d', (int)$filters['month']);
        } else $filters['month'] = '';
        $from = "FROM stock_out pd " . sprintf($HUB['join'], 'pd.distributed_to') . " LEFT JOIN rssimyaccount_members st ON pd.distributed_by = st.associatenumber";
        $select = "pd.*, $personSel, st.fullname AS recorded_by_name";
        $order = 'pd.date DESC, pd.transaction_out_id DESC';
        $pidCol = 'distributed_to';
    }
    if (!$isCommunity && $filters['class'] !== '') hh_filter($where, $params, 'p.class = $%d', $filters['class']);
    if ($filters['search'] !== '') { $s = '%' . $filters['search'] . '%'; hh_filter($where, $params, $HUB['search'], $s, $s, $s); }
    $w = 'WHERE ' . implode(' AND ', $where);
    $total = (int)($one("SELECT COUNT(*) AS c $from $w", $params)['c'] ?? 0);
    $pages = max(1, (int)ceil($total / $PER_PAGE));
    $page = min($page, $pages);
    $list = $rows("SELECT $select $from $w ORDER BY $order LIMIT \$" . (count($params) + 1) . " OFFSET \$" . (count($params) + 2), array_merge($params, [$PER_PAGE, ($page - 1) * $PER_PAGE]));
    if ($isCommunity) $linked = hh_linked($con, array_column($list, $pidCol));
    if ($tab === 'health-records') {
        // status counts for the whole filtered list (not just this page)
        $statusCount = ['Normal' => 0];
        foreach ($rows("SELECT sh.bmi, sh.blood_pressure, sh.vision_left, sh.vision_right, EXTRACT(YEAR FROM AGE(sh.record_date::date, {$HUB['dob']}::date))::int AS age $from $w", $params) as $x) {
            foreach (hh_statuses($x['age'], $x['bmi'], $x['blood_pressure'], $x['vision_left'], $x['vision_right']) as $st) $statusCount[$st[1]] = ($statusCount[$st[1]] ?? 0) + 1;
        }
    }
} elseif ($tab === 'reports') {
    $gid = $g('student_id');
    $metric = in_array($g('metric'), ['height', 'weight', 'bmi'], true) ? $g('metric') : 'height';
    $growth = null;
    if ($gid !== '') {
        $who = $isCommunity
            ? $one("SELECT name AS pname, gender FROM public_health_records WHERE id::text = $1", [$gid])
            : $one("SELECT studentname AS pname, class FROM rssimyprofile_student WHERE student_id = $1", [$gid]);
        $col = ['height' => 'height_cm', 'weight' => 'weight_kg', 'bmi' => 'bmi'][$metric];
        $pts = $rows("SELECT record_date, $col AS v FROM student_health_records WHERE student_id = $1 AND record_date BETWEEN $2 AND $3 ORDER BY record_date", [$gid, $ayStart, $ayEnd]);
        $growth = ['who' => $who, 'labels' => array_map(fn($x) => date('d M Y', strtotime($x['record_date'])), $pts), 'data' => array_map(fn($x) => $x['v'] === null ? null : (float)$x['v'], $pts)];
    }
}

$monthNames = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
$fmt = fn($d) => $d ? date('d M Y', strtotime($d)) : '';
$avatar = fn($name) => 'https://ui-avatars.com/api/?name=' . urlencode((string)$name) . '&background=random&size=64';
$initials = function ($name) use ($h) {
    $parts = preg_split('/\s+/', trim((string)$name));
    $t = mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
    $hue = abs(crc32((string)$name)) % 360;
    return '<span class="hh-av" style="background:hsl(' . $hue . ',60%,92%);color:hsl(' . $hue . ',45%,32%)">' . $h($t) . '</span>';
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include __DIR__ . '/meta.php' ?>
    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <style>
        .hh, .hh-modal { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; --green: #1e8e3e; --red: #c5463c; }
        .hh-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .hh-top { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .hh-tabs { display: flex; gap: 4px; background: #fff; border-radius: 12px; padding: 4px; box-shadow: 0 1px 2px rgba(15, 23, 42, .05); flex-wrap: wrap; }
        .hh-tabs a { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 9px; font-size: 14px; font-weight: 600; color: #5f6368; text-decoration: none; }
        .hh-tabs a:hover { background: var(--soft); color: #202124; }
        .hh-tabs a.on { background: #e8f0fe; color: #1a56c4; }
        .hh-btn { border: 0; border-radius: 9px; padding: 7px 14px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; cursor: pointer; }
        .hh-btn.soft { background: var(--soft); color: #374151; }
        .hh-btn.soft:hover { background: #eceff4; color: #111827; }
        .hh-btn.blue { background: var(--blue); color: #fff; }
        .hh-btn.blue:hover { background: #1557b0; color: #fff; }
        .hh-btn.sm { padding: 4px 10px; font-size: 12px; }
        .hh-icon { width: 32px; height: 32px; border-radius: 8px; border: 0; background: var(--soft); color: #5f6368; display: inline-flex; align-items: center; justify-content: center; }
        .hh-icon:hover { background: #e8f0fe; color: var(--blue); }
        .hh-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 1px 9px; white-space: nowrap; }
        .hh-chip.ok { background: #e6f4ea; color: #137333; }
        .hh-chip.warn { background: #fef7e0; color: #8a5a00; }
        .hh-chip.bad { background: #fdecea; color: #b3261e; }
        .hh-chip.info { background: #e8f0fe; color: #1a56c4; }
        .hh-chip.grey { background: #f1f3f4; color: #5f6368; }
        .hh-sub { color: var(--sub); font-size: 13px; }
        .hh-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
        .hh-kpi { background: #fff; border-radius: 14px; padding: 14px 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); display: flex; gap: 12px; align-items: center; }
        .hh-kpi .ic { width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 20px; }
        .hh-kpi .k { font-size: 12px; color: var(--sub); font-weight: 600; }
        .hh-kpi .v { font-size: 24px; font-weight: 700; color: #111827; line-height: 1.2; }
        .hh-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 18px; align-items: start; }
        .hh-title { font-size: 15px; font-weight: 700; color: #111827; margin: 0; }
        .hh-filters { display: flex; gap: 10px; flex-wrap: wrap; align-items: end; margin-bottom: 14px; }
        .hh-filters label { display: block; font-size: 12px; font-weight: 600; color: var(--sub); margin-bottom: 4px; }
        .hh-filters .form-control, .hh-filters .form-select { font-size: 14px; }
        .hh-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .hh-table th { color: var(--sub); font-weight: 600; font-size: 11.5px; text-transform: uppercase; letter-spacing: .03em; padding: 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .hh-table td { padding: 9px 8px; border-bottom: 1px solid var(--line); vertical-align: middle; white-space: nowrap; }
        .hh-table tbody tr:hover { background: #fafbfd; }
        .hh-table .num { text-align: right; white-space: nowrap; }
        .hh-person { display: flex; align-items: center; gap: 10px; }
        .hh-person img { width: 34px; height: 34px; border-radius: 50%; object-fit: cover; flex: none; }
        .hh-av { width: 34px; height: 34px; border-radius: 50%; flex: none; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; background: #e8f0fe; color: #1a56c4; }
        .hh-person b { font-weight: 600; color: #111827; }
        .hh-person small { display: block; color: var(--sub); font-size: 12px; }
        .hh-acts { display: flex; gap: 4px; justify-content: flex-end; }
        .hh-empty { text-align: center; color: var(--sub); padding: 36px 10px; }
        .hh-empty i { font-size: 30px; display: block; margin-bottom: 6px; color: #c3cfe2; }
        .hh-recent { list-style: none; padding: 0; margin: 0; }
        .hh-recent li { display: flex; justify-content: space-between; gap: 8px; padding: 8px 0; border-bottom: 1px solid var(--line); font-size: 13px; }
        .hh-recent li:last-child { border-bottom: 0; }
        .hh-pager { display: flex; justify-content: space-between; align-items: center; margin-top: 12px; font-size: 13px; color: var(--sub); flex-wrap: wrap; gap: 8px; }
        .hh-pager .pg { display: flex; gap: 4px; }
        .hh-pager a, .hh-pager span.cur { min-width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; text-decoration: none; color: #374151; padding: 0 8px; }
        .hh-pager a:hover { background: var(--soft); }
        .hh-pager span.cur { background: #e8f0fe; color: #1a56c4; font-weight: 700; }
        .hh-reports { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
        .hh-report { border: 1px solid var(--line); border-radius: 14px; padding: 16px; display: flex; flex-direction: column; gap: 8px; }
        .hh-report i.big { font-size: 22px; color: var(--blue); }
        .hh-statusbar { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 10px; }
        .hh-modal .modal-content { border: 0; border-radius: 16px; }
        .hh-modal .modal-header, .hh-modal .modal-footer { border-color: var(--line); }
        .hh-modal label.form-label { font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 4px; }
        .select2-container .select2-selection--single { height: 38px; border-color: #dee2e6; border-radius: 6px; }
        .select2-container .select2-selection--single .select2-selection__rendered { line-height: 36px; }
        .select2-container .select2-selection--single .select2-selection__arrow { height: 36px; }
        .select2-container--default .select2-selection--multiple { border-color: #dee2e6; border-radius: 6px; min-height: 38px; }
        @media (max-width: 1100px) { .hh-grid { grid-template-columns: 1fr; } .hh-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 760px) { .hh-reports { grid-template-columns: 1fr; } }
    </style>
</head>

<body>
    <?php include __DIR__ . '/header.php'; ?>
    <?php include __DIR__ . '/../inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section hh">
            <?php foreach (['success_message' => 'success', 'error_message' => 'danger'] as $k => $c): if (!empty($_SESSION[$k])): ?>
                    <div class="alert alert-<?= $c ?> alert-dismissible fade show"><?= $h($_SESSION[$k]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php unset($_SESSION[$k]); endif; endforeach; ?>

            <div class="hh-top">
                <nav class="hh-tabs">
                    <?php foreach ($TABS as $k => [$label, $icon]): ?>
                        <a href="<?= $h($tabUrl($k)) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><i class="bi <?= $icon ?>"></i> <?= $label ?></a>
                    <?php endforeach; ?>
                </nav>
                <div class="d-flex gap-2 align-items-center">
                    <div class="dropdown">
                        <button class="hh-btn soft dropdown-toggle" type="button" data-bs-toggle="dropdown"><i class="bi bi-calendar3"></i> <?= $h($selectedAY) ?></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><h6 class="dropdown-header">Academic year</h6></li>
                            <?php foreach ($ayOptions as $ay): ?>
                                <li><a class="dropdown-item <?= $ay === $selectedAY ? 'active' : '' ?>" href="<?= $h($HUB['self'] . '?' . http_build_query(['tab' => $tab, 'academic_year' => $ay])) ?>"><?= $h($ay) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php if ($tab === 'health-records' || $tab === 'dashboard'): ?>
                        <button class="hh-btn blue" data-bs-toggle="modal" data-bs-target="#addHealthRecordModal"><i class="bi bi-plus-lg"></i> Health check</button>
                    <?php elseif ($tab === 'period-tracking'): ?>
                        <button class="hh-btn blue" data-bs-toggle="modal" data-bs-target="#addPeriodRecordModal"><i class="bi bi-plus-lg"></i> Period record</button>
                    <?php elseif ($tab === 'pad-distribution'): ?>
                        <button class="hh-btn blue" id="openPad"><i class="bi bi-plus-lg"></i> Distribute pads</button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($tab === 'dashboard'): ?>
                <div class="hh-kpis">
                    <div class="hh-kpi"><span class="ic" style="background:#e6f4ea;color:#137333"><i class="bi bi-people-fill"></i></span>
                        <div><div class="k"><?= $isCommunity ? 'Beneficiaries' : 'Students' ?></div><div class="v"><?= number_format((int)$stats['people']) ?></div></div>
                    </div>
                    <div class="hh-kpi"><span class="ic" style="background:#e8f0fe;color:#1a56c4"><i class="bi bi-clipboard2-pulse-fill"></i></span>
                        <div><div class="k">Health checks · <?= $h($selectedAY) ?></div><div class="v"><?= number_format((int)$stats['checks']) ?></div></div>
                    </div>
                    <div class="hh-kpi"><span class="ic" style="background:#fce8f3;color:#b31e6f"><i class="bi bi-calendar-heart-fill"></i></span>
                        <div><div class="k">Period records · <?= $h($selectedAY) ?></div><div class="v"><?= number_format((int)$stats['periods']) ?></div></div>
                    </div>
                    <div class="hh-kpi"><span class="ic" style="background:#fef7e0;color:#8a5a00"><i class="bi bi-box-seam-fill"></i></span>
                        <div><div class="k">Pads distributed · <?= $h($selectedAY) ?></div><div class="v"><?= number_format((int)$stats['pads']) ?></div></div>
                    </div>
                </div>

                <div class="hh-grid">
                    <?php if ($isCommunity): ?>
                        <div class="hh-card mb-0">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <p class="hh-title">Beneficiaries <span class="hh-sub fw-normal">· <?= number_format($total) ?></span></p>
                                <div class="d-flex gap-2 flex-wrap">
                                    <form method="get" class="d-flex gap-2">
                                        <input type="hidden" name="tab" value="dashboard">
                                        <?php if (isset($_GET['academic_year'])): ?><input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>"><?php endif; ?>
                                        <input type="search" name="search" class="form-control form-control-sm" style="width:240px" placeholder="Name, mobile, email or linked student" value="<?= $h($filters['bsearch']) ?>">
                                        <button class="hh-btn soft sm"><i class="bi bi-search"></i></button>
                                    </form>
                                    <a class="hh-btn soft sm" href="export_beneficiaries.php?<?= $h(http_build_query(array_filter(['academic_year' => $_GET['academic_year'] ?? null, 'search' => $filters['bsearch']]))) ?>"><i class="bi bi-download"></i> Export CSV</a>
                                    <a class="hh-btn blue sm" href="register_beneficiary.php" target="_blank"><i class="bi bi-person-plus"></i> New registration</a>
                                </div>
                            </div>
                            <?php if (!$list): ?>
                                <div class="hh-empty"><i class="bi bi-person-x"></i><?= $filters['bsearch'] !== '' ? 'No beneficiary matches this search.' : 'No beneficiaries registered yet.' ?></div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="hh-table">
                                        <thead><tr><th>Beneficiary</th><th>Mobile / email</th><th>Age · gender</th><th>Linked student</th><th>Registered</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($list as $b):
                                                $photo = !empty($b['profile_photo']) && function_exists('processImageUrl') ? processImageUrl($b['profile_photo']) : null;
                                                $lk = $linked[(string)$b['id']] ?? [];
                                                $age = $b['date_of_birth'] ? (new DateTime($b['date_of_birth']))->diff(new DateTime())->y : '';
                                            ?>
                                                <tr>
                                                    <td>
                                                        <div class="hh-person">
                                                            <?php if ($photo): ?><img src="<?= $h($photo) ?>" alt="" loading="lazy" style="cursor:zoom-in" class="hh-photo" data-src="<?= $h($photo) ?>" onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'hh-av',textContent:<?= $h(json_encode(mb_strtoupper(mb_substr($b['name'], 0, 1)))) ?>}))"><?php else: ?><?= $initials($b['name']) ?><?php endif; ?>
                                                            <div><b><?= $h($b['name']) ?></b><?= hh_badge($lk, $h) ?><small>ID <?= $h($b['id']) ?></small></div>
                                                        </div>
                                                    </td>
                                                    <td><?= $h($b['contact_number']) ?><?php if (!empty($b['email'])): ?><small class="d-block hh-sub"><?= $h($b['email']) ?></small><?php endif; ?></td>
                                                    <td><?= $h($age) ?> · <?= $h($b['gender']) ?></td>
                                                    <td>
                                                        <?php if (!$lk): ?><span class="hh-sub">—</span><?php endif; ?>
                                                        <?php foreach ($lk as $s): ?>
                                                            <div><?= $h($s['studentname']) ?> <span class="hh-chip <?= $s['filterstatus'] === 'Active' ? 'ok' : 'grey' ?>"><?= $h($s['filterstatus'] === 'Active' ? 'Active' : 'Inactive') ?></span><small class="d-block hh-sub"><?= $h($s['student_id']) ?></small></div>
                                                        <?php endforeach; ?>
                                                    </td>
                                                    <td><?= $h($fmt($b['created_at'])) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php include __DIR__ . '/health_hub_pager.php'; ?>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="hh-card mb-0">
                            <p class="hh-title mb-2">Growth trend <span class="hh-sub fw-normal">· average height and weight by month, <?= $h($selectedAY) ?></span></p>
                            <div style="position:relative;height:300px"><canvas id="growthChart"></canvas></div>
                            <div class="hh-sub d-none" id="growthEmpty">No health checks recorded in this academic year yet.</div>
                        </div>
                    <?php endif; ?>
                    <div class="hh-card mb-0">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <p class="hh-title">Recent health checks</p>
                            <a href="<?= $h($tabUrl('health-records')) ?>" class="hh-sub text-decoration-none">See all →</a>
                        </div>
                        <?php if (!$recent): ?>
                            <div class="hh-empty py-3"><i class="bi bi-clipboard2"></i>No health checks in <?= $h($selectedAY) ?>.</div>
                        <?php else: ?>
                            <ul class="hh-recent">
                                <?php foreach ($recent as $r): ?>
                                    <li>
                                        <span><b><?= $h($r['pname']) ?></b><?= $isCommunity ? hh_badge($linkedRecent[(string)$r['student_id']] ?? [], $h) : '' ?>
                                            <small class="d-block hh-sub"><?= $isCommunity ? 'Age ' . $h($r['age_at_record']) : 'Class ' . $h($r['class']) ?> · by <?= $h($r['recorded_by_name']) ?></small></span>
                                        <span class="d-flex align-items-center gap-2"><span class="hh-sub"><?= $h(date('d M', strtotime($r['record_date']))) ?></span>
                                            <button class="hh-icon view-record" data-type="health" data-id="<?= $h($r['id']) ?>" title="View"><i class="bi bi-eye"></i></button></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif (in_array($tab, ['health-records', 'period-tracking', 'pad-distribution'], true)): ?>
                <div class="hh-card">
                    <form method="get" class="hh-filters">
                        <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                        <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>">
                        <div><label>Search</label><input type="search" name="search" class="form-control" style="width:220px" placeholder="Name, ID or mobile" value="<?= $h($filters['search']) ?>"></div>
                        <?php if (!$isCommunity): ?>
                            <div><label>Class</label><select name="class" class="form-select" style="width:150px">
                                    <option value="">All classes</option>
                                    <?php foreach ($classes as $c): ?><option value="<?= $h($c) ?>" <?= $filters['class'] === (string)$c ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?>
                                </select></div>
                        <?php endif; ?>
                        <?php if ($tab === 'health-records'): ?>
                            <?php if ($isCommunity): ?>
                                <div><label>Gender</label><select name="gender" class="form-select" style="width:130px">
                                        <option value="">All</option><option <?= $filters['gender'] === 'Female' ? 'selected' : '' ?>>Female</option><option <?= $filters['gender'] === 'Male' ? 'selected' : '' ?>>Male</option>
                                    </select></div>
                            <?php endif; ?>
                            <div><label>From</label><input type="date" name="start_date" class="form-control" value="<?= $h($filters['start_date']) ?>"></div>
                            <div><label>To</label><input type="date" name="end_date" class="form-control" value="<?= $h($filters['end_date']) ?>"></div>
                        <?php elseif ($tab === 'period-tracking'): ?>
                            <div><label>Cycle month</label><input type="month" name="month" class="form-control" value="<?= $h($filters['month']) ?>"></div>
                        <?php else: ?>
                            <div><label>Month</label><select name="month" class="form-select" style="width:150px">
                                    <option value="">All months</option>
                                    <?php foreach ($monthNames as $n => $mn): ?><option value="<?= $n ?>" <?= $filters['month'] === (string)$n ? 'selected' : '' ?>><?= $mn ?></option><?php endforeach; ?>
                                </select></div>
                        <?php endif; ?>
                        <div class="d-flex gap-2"><button class="hh-btn blue" style="height:38px"><i class="bi bi-funnel"></i> Show</button>
                            <a href="<?= $h($tabUrl($tab)) ?>" class="hh-btn soft" style="height:38px">Reset</a></div>
                    </form>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <span class="hh-sub"><b style="color:#111827"><?= number_format($total) ?></b> record<?= $total === 1 ? '' : 's' ?>
                            <?= $tab === 'health-records' ? 'from ' . $h($fmt($filters['start_date'])) . ' to ' . $h($fmt($filters['end_date'])) : 'in ' . $h($selectedAY) ?>
                            <?= $tab !== 'health-records' ? ' · female ' . strtolower($HUB['people']) . ' only' : '' ?></span>
                        <?php if ($tab === 'health-records'): ?>
                            <button type="button" class="hh-btn soft sm" data-bs-toggle="modal" data-bs-target="#healthStatusModal"><i class="bi bi-info-circle"></i> How status is worked out</button>
                        <?php endif; ?>
                    </div>
                    <?php if ($tab === 'health-records' && $total): ?>
                        <div class="hh-statusbar">
                            <?php foreach ($statusCount as $sn => $sc): if (!$sc) continue;
                                $cl = ['Normal' => 'ok', 'Underweight' => 'info', 'Low BP' => 'info', 'Obese' => 'bad', 'High BP' => 'bad'][$sn] ?? 'warn'; ?>
                                <span class="hh-chip <?= $cl ?>"><?= $h($sn) ?> · <?= $sc ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!$list): ?>
                        <div class="hh-empty"><i class="bi bi-search"></i>No records match these filters.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="hh-table">
                                <?php if ($tab === 'health-records'): ?>
                                    <thead><tr><th><?= $HUB['person'] ?></th><th>Date</th><th class="num">Age</th><th class="num">Height</th><th class="num">Weight</th><th class="num">BMI</th><th>BP</th><th>Vision L / R</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($list as $r): ?>
                                            <tr>
                                                <td><div class="hh-person"><?= $initials($r['pname']) ?>
                                                        <div><b><?= $h($r['pname']) ?></b><?= $isCommunity ? hh_badge($linked[(string)$r['student_id']] ?? [], $h) : '' ?><small><?= $isCommunity ? $h($r['contact']) : 'Class ' . $h($r['class']) ?> · <?= $h($r['student_id']) ?></small></div>
                                                    </div></td>
                                                <td style="white-space:nowrap"><?= $h($fmt($r['record_date'])) ?></td>
                                                <td class="num"><?= $h($r['age_at_record']) ?></td>
                                                <td class="num"><?= $r['height_cm'] !== null ? $h($r['height_cm']) . ' cm' : '—' ?></td>
                                                <td class="num"><?= $r['weight_kg'] !== null ? $h($r['weight_kg']) . ' kg' : '—' ?></td>
                                                <td class="num"><?= $r['bmi'] !== null ? number_format((float)$r['bmi'], 1) : '—' ?></td>
                                                <td><?= $h($r['blood_pressure']) ?: '—' ?></td>
                                                <td><?= $h($r['vision_left']) ?: '—' ?> / <?= $h($r['vision_right']) ?: '—' ?></td>
                                                <td><div class="d-flex flex-wrap gap-1">
                                                        <?php foreach (hh_statuses($r['age_at_record'], $r['bmi'], $r['blood_pressure'], $r['vision_left'], $r['vision_right']) as [$typ, $label, $cl, $ic, $desc]): ?>
                                                            <span class="hh-chip <?= $cl ?>" title="<?= $h($typ . ': ' . $desc) ?>"><i class="bi <?= $ic ?>"></i> <?= $h($label) ?></span>
                                                        <?php endforeach; ?>
                                                    </div></td>
                                                <td><div class="hh-acts"><button class="hh-icon view-record" data-type="health" data-id="<?= $h($r['id']) ?>" title="View / print"><i class="bi bi-eye"></i></button></div></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                <?php elseif ($tab === 'period-tracking'): ?>
                                    <thead><tr><th><?= $HUB['person'] ?></th><th>Cycle start</th><th>Cycle end</th><th>Days</th><th>Symptoms</th><th>Recorded by</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($list as $r):
                                            $days = $r['cycle_end_date'] ? (int)((strtotime($r['cycle_end_date']) - strtotime($r['cycle_start_date'])) / 86400) + 1 : null; ?>
                                            <tr>
                                                <td><div class="hh-person"><?= $initials($r['pname']) ?>
                                                        <div><b><?= $h($r['pname']) ?></b><?= $isCommunity ? hh_badge($linked[(string)$r['student_id']] ?? [], $h) : '' ?><small><?= $isCommunity ? $h($r['contact']) : 'Class ' . $h($r['class']) ?></small></div>
                                                    </div></td>
                                                <td style="white-space:nowrap"><?= $h($fmt($r['cycle_start_date'])) ?></td>
                                                <td style="white-space:nowrap"><?= $r['cycle_end_date'] ? $h($fmt($r['cycle_end_date'])) : '<span class="hh-chip info">Ongoing</span>' ?></td>
                                                <td><?= $days ? $days : '—' ?></td>
                                                <td style="max-width:260px"><span class="d-inline-block text-truncate" style="max-width:260px" title="<?= $h($r['symptoms']) ?>"><?= $h($r['symptoms']) ?: '<span class="hh-sub">—</span>' ?></span></td>
                                                <td class="hh-sub"><?= $h($r['recorded_by_name']) ?></td>
                                                <td><div class="hh-acts">
                                                        <button class="hh-icon view-record" data-type="period" data-id="<?= $h($r['id']) ?>" title="View / print"><i class="bi bi-eye"></i></button>
                                                        <button class="hh-icon add-symptoms" data-id="<?= $h($r['id']) ?>" title="Add symptoms"><i class="bi bi-plus-circle"></i></button>
                                                        <button class="hh-icon edit-record" data-type="period" data-id="<?= $h($r['id']) ?>" title="Edit"><i class="bi bi-pencil"></i></button>
                                                    </div></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                <?php else: ?>
                                    <thead><tr><th><?= $HUB['person'] ?></th><th>Date</th><th class="num">Quantity</th><th>Academic year</th><th>Recorded by</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($list as $r): ?>
                                            <tr>
                                                <td><div class="hh-person"><?= $initials($r['pname']) ?>
                                                        <div><b><?= $h($r['pname']) ?></b><?= $isCommunity ? hh_badge($linked[(string)$r['distributed_to']] ?? [], $h) : '' ?><small><?= $isCommunity ? $h($r['contact']) : 'Class ' . $h($r['class']) ?></small></div>
                                                    </div></td>
                                                <td style="white-space:nowrap"><?= $h($fmt($r['date'])) ?></td>
                                                <td class="num"><b><?= $h($r['quantity_distributed']) ?></b></td>
                                                <td><?= $h($ayOf($r['date'])) ?></td>
                                                <td class="hh-sub"><?= $h($r['recorded_by_name']) ?></td>
                                                <td><div class="hh-acts">
                                                        <button class="hh-icon view-record" data-type="pad" data-id="<?= $h($r['transaction_out_id']) ?>" title="View / print"><i class="bi bi-eye"></i></button>
                                                        <button class="hh-icon distribute-again" data-id="<?= $h($r['distributed_to']) ?>" data-name="<?= $h($r['pname']) ?>" title="Distribute again"><i class="bi bi-box-seam"></i></button>
                                                    </div></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                <?php endif; ?>
                            </table>
                        </div>
                        <?php $BEN_PER = $PER_PAGE; include __DIR__ . '/health_hub_pager.php'; ?>
                    <?php endif; ?>
                </div>

            <?php else: /* reports */ ?>
                <div class="hh-reports">
                    <div class="hh-report"><i class="bi bi-graph-up-arrow big"></i><b>Growth comparison</b><span class="hh-sub">Height, weight or BMI over time<?= $isCommunity ? '' : ', by class' ?>.</span>
                        <button class="hh-btn soft align-self-start" data-bs-toggle="modal" data-bs-target="#growthReportModal">Create report</button></div>
                    <div class="hh-report"><i class="bi bi-calendar-heart big"></i><b>Period tracking summary</b><span class="hh-sub">Cycles, patterns and irregularities.</span>
                        <button class="hh-btn soft align-self-start" data-bs-toggle="modal" data-bs-target="#periodReportModal">Create report</button></div>
                    <div class="hh-report"><i class="bi bi-box-seam big"></i><b>Pad distribution</b><span class="hh-sub">Monthly, yearly or per <?= strtolower($HUB['person']) ?>.</span>
                        <button class="hh-btn soft align-self-start" data-bs-toggle="modal" data-bs-target="#padReportModal">Create report</button></div>
                </div>
                <div class="hh-card">
                    <p class="hh-title mb-3"><?= $HUB['person'] ?> growth chart</p>
                    <form method="get" class="hh-filters">
                        <input type="hidden" name="tab" value="reports">
                        <input type="hidden" name="academic_year" value="<?= $h($selectedAY) ?>">
                        <div style="min-width:300px"><label><?= $HUB['person'] ?></label>
                            <select class="form-select" id="studentGrowth" name="student_id" required>
                                <?php if ($gid !== '' && !empty($growth['who'])): ?><option value="<?= $h($gid) ?>" selected><?= $h($growth['who']['pname'] . ' (' . $gid . ')') ?></option><?php endif; ?>
                            </select></div>
                        <div><label>Measure</label><select class="form-select" name="metric" style="width:140px">
                                <?php foreach (['height' => 'Height', 'weight' => 'Weight', 'bmi' => 'BMI'] as $k => $v): ?><option value="<?= $k ?>" <?= $metric === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?>
                            </select></div>
                        <button class="hh-btn blue" style="height:38px"><i class="bi bi-graph-up"></i> Show chart</button>
                    </form>
                    <?php if ($gid !== ''): ?>
                        <?php if (!$growth['data']): ?>
                            <div class="hh-empty"><i class="bi bi-graph-down"></i>No health checks for this <?= strtolower($HUB['person']) ?> in <?= $h($selectedAY) ?>.</div>
                        <?php else: ?>
                            <div style="position:relative;height:320px"><canvas id="studentGrowthChart"></canvas></div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="hh-sub">Pick a <?= strtolower($HUB['person']) ?> to see how their <?= 'height, weight or BMI' ?> changed during <?= $h($selectedAY) ?>.</div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <?php include __DIR__ . '/health_hub_modals.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const HUB = {
            source: <?= json_encode($HUB['source']) ?>,
            person: <?= json_encode($HUB['person']) ?>,
            ay: <?= json_encode($selectedAY) ?>,
            tab: <?= json_encode($tab) ?>
        };
    </script>
    <?php include __DIR__ . '/health_hub_js.php'; ?>
    <?php if ($tab === 'reports' && !empty($growth['data'])): ?>
        <script>
            new Chart(document.getElementById('studentGrowthChart'), {
                type: 'line',
                data: {
                    labels: <?= json_encode($growth['labels']) ?>,
                    datasets: [{
                        label: <?= json_encode(['height' => 'Height (cm)', 'weight' => 'Weight (kg)', 'bmi' => 'BMI'][$metric]) ?>,
                        data: <?= json_encode($growth['data']) ?>,
                        borderColor: '#1a73e8',
                        backgroundColor: 'rgba(26,115,232,.08)',
                        fill: true,
                        tension: .3,
                        pointRadius: 4
                    }]
                },
                options: {
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: false, grid: { color: '#f1f3f4' } }, x: { grid: { display: false } } }
                }
            });
        </script>
    <?php endif; ?>
</body>

</html>
