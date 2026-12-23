<?php
/**
 * Interview slots (Admin): open the times when interviews can happen. Applicants pick 3 of the open slots
 * on rssi.in/signup or in the applicant portal; their picks show here and on applicant_profile.php.
 * Tables: migrations/interview_slots.sql. Access: Access Panel (Admin by default).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . "/../../util/interview_slots_util.php";

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$ready = isl_ready($con);

// branches
$branches = [];
$br = @pg_query($con, "SELECT id, name FROM office_locations ORDER BY id");
if ($br) foreach (pg_fetch_all($br) ?: [] as $b) $branches[(int)$b['id']] = $b['name'];
$branchName = fn($id) => $id === null || $id === '' ? 'All branches' : ($branches[(int)$id] ?? "Branch $id");

/** Holidays from Holiday Management between two dates: [date => [[name, location, flexi], ...]] */
function isl_holidays_between($con, string $from, string $to): array
{
    if (!isl_has_holidays($con)) return [];
    $r = pg_query_params($con, "SELECT holiday_date::date AS d, holiday_name, location, COALESCE(is_flexi, FALSE) AS flexi
                                FROM holidays WHERE holiday_date::date BETWEEN $1 AND $2 ORDER BY holiday_date, location", [$from, $to]);
    $out = [];
    foreach (($r ? pg_fetch_all($r) : []) ?: [] as $h) {
        $out[$h['d']][] = ['name' => $h['holiday_name'], 'location' => (int)$h['location'], 'flexi' => $h['flexi'] === 't'];
    }
    return $out;
}
/** Regular (not flexi) holiday that stops slots on $day for $branch (null = all branches: only if every branch is off) */
function isl_day_blocked(array $hol, string $day, ?int $branch, array $branches): ?string
{
    $regular = array_values(array_filter($hol[$day] ?? [], fn($h) => !$h['flexi']));
    if (!$regular) return null;
    if ($branch !== null) {
        foreach ($regular as $h) if ($h['location'] === $branch) return $h['name'];
        return null;
    }
    $off = array_unique(array_map(fn($h) => $h['location'], $regular));
    return $branches && !array_diff(array_keys($branches), $off) ? $regular[0]['name'] : null;
}

/* ---------------------------------------------------------------- calendar data (AJAX, JSON) */
if (($_GET['ajax'] ?? '') === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    $from = $_GET['from'] ?? '';
    $to = $_GET['to'] ?? '';
    if (!$ready || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) {
        echo json_encode(['success' => false, 'slots' => [], 'holidays' => []]);
        exit;
    }
    if ((strtotime($to) - strtotime($from)) / 86400 > 400) $to = date('Y-m-d', strtotime($from) + 400 * 86400);
    $bf = isset($_GET['branch']) && $_GET['branch'] !== '' ? (int)$_GET['branch'] : null;
    $sql = "SELECT s.id, s.slot_start, s.slot_end, s.branch, s.is_open,
                   COALESCE(json_agg(json_build_object('rank', p.rank, 'app', p.application_number, 'name', g.applicant_name,
                        'status', g.application_status, 'assoc', g.association, 'tech', g.tech_interview_schedule) ORDER BY p.rank)
                        FILTER (WHERE p.application_number IS NOT NULL), '[]') AS picks
            FROM interview_slots s
            LEFT JOIN signup_interview_prefs p ON p.slot_id = s.id
            LEFT JOIN signup g ON g.application_number = p.application_number
            WHERE s.slot_start >= $1 AND s.slot_start < ($2::date + 1)" . ($bf !== null ? " AND (s.branch = $3 OR s.branch IS NULL)" : "") . "
            GROUP BY s.id ORDER BY s.slot_start, s.branch NULLS FIRST";
    $params = [$from, $to];
    if ($bf !== null) $params[] = $bf;
    $r = pg_query_params($con, $sql, $params);
    $hol = isl_holidays_between($con, $from, $to);
    $slots = [];
    foreach (($r ? pg_fetch_all($r) : []) ?: [] as $s) {
        $day = date('Y-m-d', strtotime($s['slot_start']));
        $hfor = [];
        foreach ($hol[$day] ?? [] as $h) {
            if (!$h['flexi'] && ($s['branch'] === null || $s['branch'] === '' || (int)$s['branch'] === $h['location'])) $hfor[] = $branches[$h['location']] ?? 'Branch ' . $h['location'];
        }
        $slots[] = [
            'id' => (int)$s['id'], 'start' => date('Y-m-d H:i', strtotime($s['slot_start'])), 'end' => date('Y-m-d H:i', strtotime($s['slot_end'])),
            'branch' => $branchName($s['branch']), 'open' => $s['is_open'] === 't', 'picks' => json_decode($s['picks'], true) ?: [],
            'holiday_for' => array_values(array_unique($hfor)), 'label' => isl_label($s['slot_start'], $s['slot_end']),
        ];
    }
    $holOut = [];
    foreach ($hol as $d => $list) foreach ($list as $h) {
        if ($bf !== null && $h['location'] !== $bf) continue;
        $holOut[$d][] = ['name' => $h['name'], 'branch' => $branches[$h['location']] ?? 'Branch ' . $h['location'], 'flexi' => $h['flexi']];
    }
    echo json_encode(['success' => true, 'slots' => $slots, 'holidays' => (object)$holOut, 'now' => date('Y-m-d H:i')]);
    exit;
}

/* ---------------------------------------------------------------- actions (AJAX, JSON) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $out = function ($ok, $extra = []) { echo json_encode(['success' => $ok] + $extra); exit; };
    if (!$ready) $out(false, ['message' => 'Please run migrations/interview_slots.sql first.']);
    $act = $_POST['action'];
    $id = (int)($_POST['id'] ?? 0);

    if ($act === 'add') {
        $branch = ($_POST['branch'] ?? '') === '' ? null : (int)$_POST['branch'];
        $from = $_POST['from'] ?? '';
        $to = $_POST['to'] ?? $from;
        $days = array_map('intval', (array)($_POST['days'] ?? []));        // 1 = Monday ... 7 = Sunday
        $t1 = $_POST['start_time'] ?? '';
        $t2 = $_POST['end_time'] ?? '';
        $len = max(5, (int)($_POST['length'] ?? 30));
        $gap = max(0, (int)($_POST['gap'] ?? 0));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) $out(false, ['message' => 'Please choose valid dates.']);
        if (!preg_match('/^\d{2}:\d{2}$/', $t1) || !preg_match('/^\d{2}:\d{2}$/', $t2) || $t2 <= $t1) $out(false, ['message' => 'The end time must be after the start time.']);
        if (!$days) $out(false, ['message' => 'Please tick at least one day of the week.']);
        if ((strtotime($to) - strtotime($from)) / 86400 > 92) $out(false, ['message' => 'Please add at most 3 months at a time.']);
        $added = $skipped = 0;
        $holidaySkipped = [];
        $hol = isl_holidays_between($con, $from, $to);
        for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) {
            if (!in_array((int)date('N', $d), $days, true)) continue;
            $day = date('Y-m-d', $d);
            if ($hn = isl_day_blocked($hol, $day, $branch, $branches)) { $holidaySkipped[] = date('d M', $d) . " ($hn)"; continue; }
            for ($s = strtotime("$day $t1"); $s + $len * 60 <= strtotime("$day $t2"); $s += ($len + $gap) * 60) {
                if ($s <= time()) { $skipped++; continue; }
                if (!empty($_POST['dry_run'])) { $added++; continue; }      // preview only
                $r = pg_query_params(
                    $con,
                    "INSERT INTO interview_slots (slot_start, slot_end, branch, created_by) VALUES ($1, $2, $3, $4)
                     ON CONFLICT DO NOTHING",
                    [date('Y-m-d H:i:s', $s), date('Y-m-d H:i:s', $s + $len * 60), $branch, $associatenumber ?? null]
                );
                if ($r && pg_affected_rows($r)) $added++; else $skipped++;
            }
        }
        $out(true, ['added' => $added, 'skipped' => $skipped, 'holidays' => $holidaySkipped, 'dry_run' => !empty($_POST['dry_run'])]);
    }
    if ($act === 'toggle') {
        $r = pg_query_params($con, "UPDATE interview_slots SET is_open = NOT is_open WHERE id = $1 RETURNING is_open", [$id]);
        $out((bool)($r && pg_num_rows($r)), ['is_open' => $r && pg_num_rows($r) ? pg_fetch_result($r, 0, 0) === 't' : null]);
    }
    if ($act === 'delete') {
        $c = pg_query_params($con, "SELECT COUNT(*) FROM signup_interview_prefs WHERE slot_id = $1", [$id]);
        if ((int)pg_fetch_result($c, 0, 0) > 0) $out(false, ['message' => 'Applicants have picked this slot, so it can\'t be deleted. Close it instead – it will be hidden from new applicants.']);
        pg_query_params($con, "DELETE FROM interview_slots WHERE id = $1", [$id]);
        $out(true);
    }
    if ($act === 'close_day' || $act === 'open_day') {
        $day = $_POST['day'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $out(false, ['message' => 'Bad date']);
        $fb = $_POST['branch_filter'] ?? '';
        $sql = "UPDATE interview_slots SET is_open = $1 WHERE slot_start::date = $2 AND slot_start > (NOW() AT TIME ZONE 'Asia/Kolkata')";
        $params = [$act === 'open_day' ? 't' : 'f', $day];
        if ($fb !== '') { $sql .= " AND (branch = $3 OR branch IS NULL)"; $params[] = (int)$fb; }
        $r = pg_query_params($con, $sql, $params);
        $out(true, ['changed' => $r ? pg_affected_rows($r) : 0]);
    }
    if ($act === 'delete_empty_day') {
        $day = $_POST['day'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $out(false, ['message' => 'Bad date']);
        $fb = $_POST['branch_filter'] ?? '';
        $sql = "DELETE FROM interview_slots s WHERE slot_start::date = $1
                AND NOT EXISTS (SELECT 1 FROM signup_interview_prefs p WHERE p.slot_id = s.id)";
        $params = [$day];
        if ($fb !== '') { $sql .= " AND (branch = $2 OR branch IS NULL)"; $params[] = (int)$fb; }
        $r = pg_query_params($con, $sql, $params);
        $out(true, ['deleted' => $r ? pg_affected_rows($r) : 0]);
    }
    $out(false, ['message' => 'Unknown action']);
}

/* ---------------------------------------------------------------- page */
$summary = ['open' => 0, 'picked' => 0, 'applicants' => 0];
if ($ready) {
    $r = pg_query($con, "SELECT COUNT(DISTINCT s.id) FILTER (WHERE s.is_open), COUNT(DISTINCT s.id) FILTER (WHERE p.slot_id IS NOT NULL), COUNT(DISTINCT p.application_number)
          FROM interview_slots s LEFT JOIN signup_interview_prefs p ON p.slot_id = s.id
          WHERE s.slot_start > (NOW() AT TIME ZONE 'Asia/Kolkata')");
    if ($r) [$summary['open'], $summary['picked'], $summary['applicants']] = array_map('intval', pg_fetch_row($r));
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; --c-hour: 52px; }
        .cal { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; background: #fff; border-radius: 12px; padding: 18px; box-shadow: 0 0 20px rgba(1, 41, 112, .08); align-items: start; }
        @media (max-width: 991px) { .cal { grid-template-columns: minmax(0, 1fr); } }
        .cal-side { display: flex; flex-direction: column; gap: 14px; }
        .cal-add { border-radius: 24px; padding: 10px 18px; font-weight: 600; box-shadow: 0 1px 3px rgba(60,64,67,.3); background: #fff; border: 0; display: inline-flex; align-items: center; gap: 8px; color: #3c4043; width: fit-content; }
        .cal-add:hover { box-shadow: 0 2px 6px rgba(60,64,67,.35); background: #f8fafd; }
        .cal-add i { color: var(--c-blue); font-size: 22px; line-height: 1; }
        /* mini month */
        .mini-top { display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 14px; padding: 0 4px 6px; }
        .mini-top button, .cal-nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
        .mini-top button:hover, .cal-nav button:hover { background: #f1f3f4; }
        .mini { display: grid; grid-template-columns: repeat(7, 1fr); text-align: center; row-gap: 2px; }
        .mini .dh { font-size: 11px; color: var(--c-sub); padding: 2px 0; }
        .mini button { border: 0; background: none; height: 30px; width: 30px; margin: 0 auto; border-radius: 50%; font-size: 12px; color: #3c4043; position: relative; padding: 0; }
        .mini button.out { color: #b0b5bd; }
        .mini button:hover { background: #f1f3f4; }
        .mini button.inrange { background: #e8f0fe; border-radius: 0; width: 100%; }
        .mini button.today { color: #fff; background: var(--c-blue); border-radius: 50%; width: 30px; }
        .mini button.sel { box-shadow: inset 0 0 0 2px var(--c-blue); }
        .mini button .d { position: absolute; bottom: 2px; left: 50%; transform: translateX(-50%); width: 4px; height: 4px; border-radius: 50%; background: #1e8e3e; }
        .mini button.hol .d { background: #d93025; }
        .side-box { border-top: 1px solid var(--c-line); padding-top: 12px; font-size: 13px; }
        .side-box h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 8px; }
        .stat { display: flex; justify-content: space-between; padding: 3px 0; }
        .stat b { font-weight: 600; }
        .lg { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; }
        .lg i { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
        /* toolbar */
        .cal-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 10px; }
        .cal-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 5px 14px; font-weight: 500; color: #3c4043; }
        .cal-bar .today:hover { background: #f8f9fa; }
        .cal-nav { display: flex; }
        .cal-title { font-size: 20px; font-weight: 500; color: #3c4043; margin: 0 6px 0 2px; white-space: nowrap; }
        .seg { margin-left: auto; display: inline-flex; border: 1px solid #dadce0; border-radius: 6px; overflow: hidden; }
        .seg button { border: 0; background: #fff; padding: 5px 14px; font-size: 14px; color: #3c4043; }
        .seg button + button { border-left: 1px solid #dadce0; }
        .seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
        .range { display: none; align-items: center; gap: 6px; font-size: 13px; }
        .range.on { display: inline-flex; }
        .range input { border: 1px solid #dadce0; border-radius: 6px; padding: 4px 8px; font-size: 13px; }
        .cal-main { background: #fff; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; position: relative; min-height: 420px; }
        .cal-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: ld 1s linear infinite; display: none; }
        .cal-main.busy .cal-loading { display: block; }
        @keyframes ld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        /* time grid (day / week) */
        .tg-head { display: grid; border-bottom: 1px solid var(--c-line); }
        .tg-head .gut { border-right: 1px solid var(--c-line); }
        .tg-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; position: relative; }
        .tg-dh:first-of-type { border-left: 0; }
        .tg-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
        .tg-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
        .tg-dh:hover .n { background: #f1f3f4; }
        .tg-dh.today .w { color: var(--c-blue); }
        .tg-dh.today .n { background: var(--c-blue); color: #fff; }
        .tg-dh .menu { position: absolute; top: 4px; right: 4px; opacity: 0; }
        .tg-dh:hover .menu, .tg-dh .menu.show { opacity: 1; }
        .tg-dh .menu > button { border: 0; background: none; border-radius: 50%; width: 26px; height: 26px; color: var(--c-sub); }
        .tg-dh .menu > button:hover { background: #f1f3f4; }
        .tg-hol { padding: 2px 4px 4px; display: flex; flex-direction: column; gap: 2px; border-left: 1px solid var(--c-line); }
        .hol-chip { font-size: 11px; border-radius: 4px; padding: 1px 6px; background: #fce8e6; color: #a50e0e; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: left; }
        .hol-chip.flexi { background: #fef7e0; color: #7a5600; }
        .tg-body { display: grid; overflow-y: auto; max-height: calc(100vh - 250px); min-height: 380px; position: relative; }
        .tg-hours { border-right: 1px solid var(--c-line); }
        .tg-hours div { height: var(--c-hour); font-size: 10.5px; color: var(--c-sub); text-align: right; padding-right: 6px; transform: translateY(-7px); }
        .tg-col { position: relative; border-left: 1px solid var(--c-line); background-image: linear-gradient(var(--c-line) 1px, transparent 1px); background-size: 100% var(--c-hour); cursor: cell; }
        .tg-col:first-of-type { border-left: 0; }
        .tg-col.past { background-color: #fafbfc; }
        .tg-col.holiday { background-color: #fff7f6; }
        .ev { position: absolute; left: 2px; right: 2px; border-radius: 6px; padding: 3px 6px; font-size: 11.5px; line-height: 1.25; overflow: hidden; cursor: pointer;
              background: #e6f4ea; border-left: 3px solid #1e8e3e; color: #0d652d; box-shadow: 0 0 0 1px #fff; transition: transform .08s, box-shadow .08s; }
        .ev:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); z-index: 3; }
        .ev .t { font-weight: 600; }
        .ev .b { opacity: .8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ev .n { position: absolute; top: 3px; right: 4px; background: var(--c-blue); color: #fff; border-radius: 9px; font-size: 10px; font-weight: 700; padding: 0 6px; }
        .ev.closed { background: repeating-linear-gradient(45deg, #f1f3f4, #f1f3f4 6px, #e8eaed 6px, #e8eaed 12px); border-left-color: #9aa0a6; color: #5f6368; }
        .ev.closed .t { text-decoration: line-through; }
        .ev.hol { background: #fce8e6; border-left-color: #d93025; color: #a50e0e; }
        .ev.past { opacity: .55; }
        .now-line { position: absolute; left: 0; right: 0; height: 2px; background: #d93025; z-index: 4; pointer-events: none; }
        .now-line::before { content: ''; position: absolute; left: -5px; top: -4px; width: 10px; height: 10px; border-radius: 50%; background: #d93025; }
        /* month */
        .mg-head, .mg { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .mg-head div { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
        .mg-cell { min-height: 110px; border-right: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); padding: 4px; cursor: pointer; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .mg-cell:nth-child(7n) { border-right: 0; }
        .mg-cell:hover { background: #f8fafd; }
        .mg-cell.out { background: #fafbfc; }
        .mg-cell.out .dn { color: #b0b5bd; }
        .mg-cell .dn { font-size: 12px; font-weight: 500; text-align: center; width: 24px; height: 24px; line-height: 24px; border-radius: 50%; margin: 0 auto 2px; }
        .mg-cell.today .dn { background: var(--c-blue); color: #fff; }
        .mg-ev { font-size: 11px; border-radius: 4px; padding: 1px 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #3c4043; }
        .mg-ev::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #1e8e3e; margin-right: 4px; vertical-align: 0; }
        .mg-ev.closed::before { background: #9aa0a6; } .mg-ev.hol::before { background: #d93025; }
        .mg-ev:hover { background: #f1f3f4; }
        .mg-ev b { color: var(--c-blue); }
        .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
        .mg-more:hover { background: #f1f3f4; }
        /* schedule (any date range) */
        .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
        .sc-day:last-child { border-bottom: 0; }
        .sc-date { cursor: pointer; }
        .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
        .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
        .sc-date.today .n { color: var(--c-blue); }
        .sc-list { display: flex; flex-direction: column; gap: 2px; }
        .sc-ev { display: flex; align-items: center; gap: 10px; padding: 5px 8px; border-radius: 6px; cursor: pointer; font-size: 13.5px; }
        .sc-ev:hover { background: #f1f3f4; }
        .sc-ev .dot { width: 9px; height: 9px; border-radius: 50%; background: #1e8e3e; flex: 0 0 auto; }
        .sc-ev.closed .dot { background: #9aa0a6; } .sc-ev.hol .dot { background: #d93025; }
        .sc-ev .tm { width: 150px; flex: 0 0 auto; color: #3c4043; }
        .sc-ev .br { color: var(--c-sub); flex: 1; min-width: 0; }
        .sc-ev .pk { font-size: 12px; color: var(--c-blue); font-weight: 600; }
        .empty { text-align: center; color: var(--c-sub); padding: 60px 20px; }
        .empty i { font-size: 36px; display: block; margin-bottom: 6px; color: #c4c8ce; }
        /* add modal */
        .wd .btn-check + .btn { min-width: 44px; }
        .add-preview { font-size: 13px; background: #f6f8fa; border-radius: 8px; padding: 8px 10px; min-height: 38px; }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Interview Slots</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                    <li class="breadcrumb-item"><a href="talent_pool.php">Talent Pool</a></li>
                    <li class="breadcrumb-item active">Interview Slots</li>
                </ol>
            </nav>
        </div>

        <section class="section">
            <?php if (!$ready): ?>
                <div class="alert alert-warning">Interview slots are not set up yet. Please run <code>migrations/interview_slots.sql</code>.</div>
            <?php else: ?>
                <div class="cal">
                    <!-- Side panel -->
                    <aside class="cal-side">
                        <button type="button" class="cal-add" id="addBtn"><i class="bi bi-plus-lg"></i> Add slots</button>
                        <div>
                            <div class="mini-top">
                                <button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                                <span id="miniTitle"></span>
                                <button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
                            </div>
                            <div class="mini" id="mini"></div>
                        </div>
                        <div class="side-box">
                            <h6>Branch</h6>
                            <select class="form-select form-select-sm" id="branchSel">
                                <option value="">All branches</option>
                                <?php foreach ($branches as $id => $n): ?>
                                    <option value="<?= $id ?>"><?= $h("$id - $n") ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="side-box">
                            <h6>Upcoming</h6>
                            <div class="stat"><span>Open slots</span><b><?= $summary['open'] ?></b></div>
                            <div class="stat"><span>Slots picked by applicants</span><b><?= $summary['picked'] ?></b></div>
                            <div class="stat"><span>Applicants with picks</span><b><?= $summary['applicants'] ?></b></div>
                        </div>
                        <div class="side-box">
                            <h6>Legend</h6>
                            <div class="lg"><i style="background:#e6f4ea;border-left:3px solid #1e8e3e"></i> Open – applicants can pick it</div>
                            <div class="lg"><i style="background:#e8eaed;border-left:3px solid #9aa0a6"></i> Closed – hidden from applicants</div>
                            <div class="lg"><i style="background:#fce8e6;border-left:3px solid #d93025"></i> Holiday – hidden for that branch</div>
                            <div class="lg"><span class="badge rounded-pill" style="background:#1a73e8">2</span> applicants picked it</div>
                            <div class="small text-muted mt-1">Click an empty time to add slots there. Click a slot for details.</div>
                        </div>
                    </aside>

                    <!-- Calendar -->
                    <div>
                        <div class="cal-bar">
                            <button type="button" class="today" id="todayBtn">Today</button>
                            <div class="cal-nav">
                                <button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button>
                                <button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button>
                            </div>
                            <div class="cal-title" id="title"></div>
                            <div class="range" id="rangeBox">
                                <input type="date" id="rFrom" aria-label="From"> <span>to</span> <input type="date" id="rTo" aria-label="To">
                            </div>
                            <div class="seg" role="group">
                                <button type="button" data-view="day">Day</button>
                                <button type="button" data-view="week">Week</button>
                                <button type="button" data-view="month">Month</button>
                                <button type="button" data-view="range">Date range</button>
                            </div>
                        </div>
                        <div class="cal-main" id="calMain"><div class="cal-loading"></div><div id="view"></div></div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Slot details -->
    <div class="modal fade" id="slotModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="slotTitle"></h5>
                        <div class="small text-muted" id="slotSub"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="slotBody"></div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-outline-danger btn-sm" id="slotDelete"><i class="bi bi-trash"></i> Delete</button>
                    <button type="button" class="btn btn-sm" id="slotToggle"></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Add slots -->
    <div class="modal fade" id="addModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form class="modal-content" id="addForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-calendar-plus"></i> Add interview slots</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">Branch</label>
                            <select class="form-select" name="branch">
                                <option value="">All branches</option>
                                <?php foreach ($branches as $id => $n): ?>
                                    <option value="<?= $id ?>"><?= $h("$id - $n") ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label">From date</label>
                            <input type="date" class="form-control" name="from" required>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label">To date</label>
                            <input type="date" class="form-control" name="to" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label d-block">On these days</label>
                            <div class="btn-group flex-wrap wd" role="group">
                                <?php foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $n => $d): ?>
                                    <input type="checkbox" class="btn-check" name="days[]" value="<?= $n ?>" id="d<?= $n ?>" <?= $n <= 5 ? 'checked' : '' ?>>
                                    <label class="btn btn-outline-primary btn-sm" for="d<?= $n ?>"><?= $d ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label">From</label>
                            <input type="time" class="form-control" name="start_time" value="10:00" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label">Until</label>
                            <input type="time" class="form-control" name="end_time" value="13:00" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label">Each interview</label>
                            <select class="form-select" name="length">
                                <?php foreach ([15, 20, 30, 45, 60, 90, 120] as $m): ?>
                                    <option value="<?= $m ?>" <?= $m === 30 ? 'selected' : '' ?>><?= $m < 60 ? "$m min" : ($m / 60) . ' hour' . ($m > 60 ? 's' : '') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label">Break between</label>
                            <select class="form-select" name="gap">
                                <?php foreach ([0, 5, 10, 15, 30] as $m): ?>
                                    <option value="<?= $m ?>"><?= $m ? "$m min" : 'None' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12"><div class="add-preview" id="addPreview"></div></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Add slots</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($ready): ?>
    <script>
        (function () {
            'use strict';
            const $ = (id) => document.getElementById(id);
            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const pad = (n) => String(n).padStart(2, '0');
            const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const MONTH = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            const parse = (s) => { const [a, b] = s.split(' '); const [y, m, d] = a.split('-').map(Number); const [hh, mm] = (b || '0:0').split(':').map(Number); return new Date(y, m - 1, d, hh, mm); };
            const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
            const startOfWeek = (d) => addDays(d, -((d.getDay() + 6) % 7));        // weeks start on Monday
            const hm = (d) => `${(d.getHours() % 12) || 12}:${pad(d.getMinutes())}`;
            const hmA = (d) => `${hm(d)} ${d.getHours() < 12 ? 'AM' : 'PM'}`;
            const TODAY = iso(new Date());

            // ---- state (kept in the address bar, so a refresh or a shared link opens the same view)
            const q = new URLSearchParams(location.hash.slice(1));
            const st = {
                view: ['day', 'week', 'month', 'range'].includes(q.get('view')) ? q.get('view') : (window.innerWidth < 768 ? 'day' : 'week'),
                date: q.get('date') ? parse(q.get('date')) : new Date(),
                from: q.get('from') ? parse(q.get('from')) : new Date(),
                to: q.get('to') ? parse(q.get('to')) : addDays(new Date(), 30),
                branch: q.get('branch') || '',
                mini: null, data: { slots: [], holidays: {} }, req: 0,
            };
            st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
            $('branchSel').value = st.branch;

            function range() {
                if (st.view === 'day') return [st.date, st.date];
                if (st.view === 'week') { const a = startOfWeek(st.date); return [a, addDays(a, 6)]; }
                if (st.view === 'month') { const a = startOfWeek(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); return [a, addDays(a, 41)]; }
                return st.from <= st.to ? [st.from, st.to] : [st.to, st.from];
            }
            function title() {
                const [a, b] = range();
                if (st.view === 'day') return `${WD[a.getDay()]}, ${a.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`;
                if (st.view === 'month') return `${MONTH[st.date.getMonth()]} ${st.date.getFullYear()}`;
                if (st.view === 'range') return '';
                return a.getMonth() === b.getMonth() ? `${a.getDate()} – ${b.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`
                    : `${a.getDate()} ${MON[a.getMonth()]}${a.getFullYear() !== b.getFullYear() ? ' ' + a.getFullYear() : ''} – ${b.getDate()} ${MON[b.getMonth()]} ${b.getFullYear()}`;
            }

            async function load() {
                const [a, b] = range();
                const id = ++st.req;
                $('calMain').classList.add('busy');
                const p = new URLSearchParams({ ajax: 'list', from: iso(a), to: iso(b), branch: st.branch });
                try {
                    const j = await (await fetch(location.pathname + '?' + p, { cache: 'no-store' })).json();
                    if (id !== st.req) return;
                    st.data = { slots: j.slots || [], holidays: j.holidays || {} };
                } catch (e) { if (id === st.req) st.data = { slots: [], holidays: {} }; }
                if (id === st.req) { $('calMain').classList.remove('busy'); render(); drawMini(); }
            }

            function sync() {
                const h = new URLSearchParams({ view: st.view, date: iso(st.date) });
                if (st.view === 'range') { h.set('from', iso(st.from)); h.set('to', iso(st.to)); }
                if (st.branch) h.set('branch', st.branch);
                history.replaceState(null, '', '#' + h);
                document.querySelectorAll('.seg button').forEach((b) => b.classList.toggle('on', b.dataset.view === st.view));
                $('rangeBox').classList.toggle('on', st.view === 'range');
                $('title').textContent = title();
                $('rFrom').value = iso(st.from); $('rTo').value = iso(st.to);
                drawMini();
                load();
            }

            // ---- mini month (the one date picker: click any day to open it in the current view)
            function drawMini() {
                const m = st.mini, [a, b] = range();
                $('miniTitle').textContent = `${MONTH[m.getMonth()]} ${m.getFullYear()}`;
                const start = startOfWeek(m);
                let html = ['M', 'T', 'W', 'T', 'F', 'S', 'S'].map((d) => `<div class="dh">${d}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = addDays(start, i), k = iso(d);
                    const cls = [d.getMonth() !== m.getMonth() ? 'out' : '', k === TODAY ? 'today' : '', k >= iso(a) && k <= iso(b) && st.view !== 'month' ? 'inrange' : '', k === iso(st.date) ? 'sel' : ''];
                    html += `<button type="button" data-day="${k}" class="${cls.join(' ')}">${d.getDate()}</button>`;
                }
                $('mini').innerHTML = html;
                markMini();
            }
            function markMini() {
                const days = new Set(st.data.slots.map((s) => s.start.slice(0, 10)));
                document.querySelectorAll('#mini [data-day]').forEach((b) => {
                    const k = b.dataset.day, hol = (st.data.holidays[k] || []).some((h) => !h.flexi);
                    if (days.has(k) || hol) { b.insertAdjacentHTML('beforeend', '<span class="d"></span>'); if (hol && !days.has(k)) b.classList.add('hol'); }
                });
            }
            $('miniPrev').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() - 1, 1); drawMini(); };
            $('miniNext').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() + 1, 1); drawMini(); };
            $('mini').addEventListener('click', (e) => {
                const b = e.target.closest('[data-day]'); if (!b) return;
                st.date = parse(b.dataset.day);
                if (st.view === 'range') { const n = Math.round((st.to - st.from) / 864e5); st.from = st.date; st.to = addDays(st.date, n); }
                sync();
            });

            // ---- toolbar
            document.querySelectorAll('.seg button').forEach((b) => b.onclick = () => {
                st.view = b.dataset.view;
                if (st.view === 'range' && !q.get('from')) { st.from = startOfWeek(st.date); st.to = addDays(st.from, 27); }
                sync();
            });
            const step = (dir) => {
                if (st.view === 'day') st.date = addDays(st.date, dir);
                else if (st.view === 'week') st.date = addDays(st.date, 7 * dir);
                else if (st.view === 'month') st.date = new Date(st.date.getFullYear(), st.date.getMonth() + dir, 1);
                else { const n = Math.round((st.to - st.from) / 864e5) + 1; st.from = addDays(st.from, n * dir); st.to = addDays(st.to, n * dir); st.date = st.from; }
                st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
                sync();
            };
            $('prevBtn').onclick = () => step(-1);
            $('nextBtn').onclick = () => step(1);
            $('todayBtn').onclick = () => {
                st.date = new Date();
                if (st.view === 'range') { const n = Math.round((st.to - st.from) / 864e5); st.from = new Date(); st.to = addDays(st.from, n); }
                st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync();
            };
            $('rFrom').onchange = () => { if ($('rFrom').value) { st.from = parse($('rFrom').value); if (st.to < st.from) st.to = st.from; st.date = st.from; sync(); } };
            $('rTo').onchange = () => { if ($('rTo').value) { st.to = parse($('rTo').value); if (st.to < st.from) st.from = st.to; sync(); } };
            $('branchSel').onchange = () => { st.branch = $('branchSel').value; sync(); };
            document.addEventListener('keydown', (e) => {
                if (e.target.closest('input, select, textarea, .modal')) return;
                if (e.key === 'ArrowLeft') step(-1); else if (e.key === 'ArrowRight') step(1);
                else if (e.key === 't') $('todayBtn').click();
                else if ({ d: 'day', w: 'week', m: 'month' }[e.key]) { st.view = { d: 'day', w: 'week', m: 'month' }[e.key]; sync(); }
            });

            // ---- rendering
            const cls = (s) => [s.open ? '' : 'closed', s.holiday_for.length ? 'hol' : '', parse(s.start) < new Date() ? 'past' : ''].join(' ');
            const byDay = () => { const m = {}; st.data.slots.forEach((s) => (m[s.start.slice(0, 10)] = m[s.start.slice(0, 10)] || []).push(s)); return m; };
            const holChips = (k) => (st.data.holidays[k] || []).map((x) => `<div class="hol-chip ${x.flexi ? 'flexi' : ''}" title="${esc(x.name)} · ${esc(x.branch)}${x.flexi ? ' · flexi holiday (slots stay open)' : ''}">${esc(x.name)} · ${esc(x.branch)}</div>`).join('');

            function render() {
                if (st.view === 'month') return renderMonth();
                if (st.view === 'range') return renderRange();
                renderGrid();
            }

            function renderGrid() {
                const [a] = range(), n = st.view === 'day' ? 1 : 7;
                const days = Array.from({ length: n }, (_, i) => addDays(a, i));
                const map = byDay();
                // hours shown: 8 AM – 7 PM, widened to fit any slot
                let h1 = 8, h2 = 19;
                st.data.slots.forEach((s) => { const x = parse(s.start), y = parse(s.end); h1 = Math.min(h1, x.getHours()); h2 = Math.max(h2, y.getHours() + (y.getMinutes() ? 1 : 0)); });
                const H = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--c-hour')) || 52;
                const cols = `56px repeat(${n}, minmax(0, 1fr))`;
                let head = `<div class="tg-head" style="grid-template-columns:${cols}"><div class="gut"></div>` + days.map((d) => {
                    const k = iso(d);
                    return `<div class="tg-dh ${k === TODAY ? 'today' : ''}" data-open-day="${k}">
                        <div class="w">${WD[d.getDay()]}</div><div class="n">${d.getDate()}</div>
                        ${k >= TODAY && map[k] ? `<div class="menu dropdown"><button type="button" data-bs-toggle="dropdown" title="Day options"><i class="bi bi-three-dots-vertical"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><button class="dropdown-item" data-day-action="close_day" data-day="${k}"><i class="bi bi-eye-slash"></i> Close all slots</button></li>
                                <li><button class="dropdown-item" data-day-action="open_day" data-day="${k}"><i class="bi bi-eye"></i> Reopen all slots</button></li>
                                <li><button class="dropdown-item text-danger" data-day-action="delete_empty_day" data-day="${k}"><i class="bi bi-trash"></i> Delete slots nobody picked</button></li>
                            </ul></div>` : ''}
                    </div>`;
                }).join('') + '</div>';
                const anyHol = days.some((d) => (st.data.holidays[iso(d)] || []).length);
                if (anyHol) head += `<div class="tg-head" style="grid-template-columns:${cols}"><div class="gut"></div>` + days.map((d) => `<div class="tg-hol">${holChips(iso(d))}</div>`).join('') + '</div>';
                let body = `<div class="tg-body" id="tgBody" style="grid-template-columns:${cols}"><div class="tg-hours">`;
                for (let h = h1; h < h2; h++) body += `<div>${h === h1 ? '' : ((h % 12) || 12) + ' ' + (h < 12 ? 'AM' : 'PM')}</div>`;
                body += '</div>';
                days.forEach((d) => {
                    const k = iso(d), list = (map[k] || []).slice().sort((x, y) => x.start.localeCompare(y.start));
                    const hol = (st.data.holidays[k] || []).some((x) => !x.flexi);
                    body += `<div class="tg-col ${k < TODAY ? 'past' : ''} ${hol ? 'holiday' : ''}" data-col="${k}" style="height:${(h2 - h1) * H}px">`;
                    // side by side when slots overlap (e.g. two branches at the same time)
                    const lanes = []; const placed = [];
                    list.forEach((s) => {
                        const x = parse(s.start), y = parse(s.end);
                        let lane = lanes.findIndex((end) => end <= x);
                        if (lane < 0) { lane = lanes.length; lanes.push(y); } else lanes[lane] = y;
                        placed.push({ s, x, y, lane });
                    });
                    placed.forEach((p) => {
                        const group = placed.filter((o) => o.x < p.y && o.y > p.x);
                        const w = Math.max(...group.map((o) => o.lane)) + 1;
                        const top = ((p.x.getHours() - h1) * 60 + p.x.getMinutes()) / 60 * H;
                        const ht = Math.max(20, (p.y - p.x) / 36e5 * H - 2);
                        body += `<div class="ev ${cls(p.s)}" data-slot="${p.s.id}" style="top:${top}px;height:${ht}px;left:calc(${p.lane / w * 100}% + 2px);width:calc(${100 / w}% - 4px);right:auto"
                            title="${esc(p.s.label)} · ${esc(p.s.branch)}">
                            ${p.s.picks.length ? `<span class="n">${p.s.picks.length}</span>` : ''}
                            <div class="t">${hm(p.x)} – ${hmA(p.y)}</div>${ht > 30 ? `<div class="b">${esc(p.s.branch)}${p.s.holiday_for.length ? ' · holiday' : ''}</div>` : ''}</div>`;
                    });
                    if (k === TODAY) { const now = new Date(); const t = ((now.getHours() - h1) * 60 + now.getMinutes()) / 60 * H; if (t > 0 && t < (h2 - h1) * H) body += `<div class="now-line" style="top:${t}px"></div>`; }
                    body += '</div>';
                });
                body += '</div>';
                $('view').innerHTML = head + body + (st.data.slots.length ? '' : `<div class="text-center small text-muted py-2">No slots ${st.view === 'day' ? 'on this day' : 'this week'} – click an empty time or <a href="#" data-add>add slots</a>.</div>`);
                const tb = $('tgBody'), first = st.data.slots[0];
                if (tb && first) { const x = parse(first.start); tb.scrollTop = Math.max(0, ((x.getHours() - h1) * 60 + x.getMinutes()) / 60 * H - 20); }
                // click an empty time: add slots there
                document.querySelectorAll('.tg-col').forEach((c) => c.addEventListener('click', (e) => {
                    if (e.target.closest('.ev')) return;
                    const y = e.clientY - c.getBoundingClientRect().top;
                    const mins = Math.max(0, Math.floor(y / H * 2) * 30) + h1 * 60;
                    openAdd(c.dataset.col, mins);
                }));
                bindDayHeads();
            }

            function renderMonth() {
                const [a] = range(), map = byDay(), m = st.date.getMonth();
                let html = '<div class="mg-head">' + ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d) => `<div>${d}</div>`).join('') + '</div><div class="mg">';
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d), list = map[k] || [];
                    const show = list.slice(0, 3);
                    html += `<div class="mg-cell ${d.getMonth() !== m ? 'out' : ''} ${k === TODAY ? 'today' : ''}" data-open-day="${k}">
                        <div class="dn">${d.getDate()}</div>${holChips(k)}
                        ${show.map((s) => `<div class="mg-ev ${cls(s)}" data-slot="${s.id}">${hmA(parse(s.start))} ${esc(s.branch === 'All branches' ? '' : s.branch)}${s.picks.length ? ` <b>${s.picks.length}</b>` : ''}</div>`).join('')}
                        ${list.length > 3 ? `<div class="mg-more">+${list.length - 3} more</div>` : ''}</div>`;
                }
                $('view').innerHTML = html + '</div>';
                bindDayHeads();
            }

            function renderRange() {
                const map = byDay(), keys = Object.keys(map).sort();
                const holOnly = Object.keys(st.data.holidays).filter((k) => !map[k]);
                const all = [...new Set([...keys, ...holOnly])].sort();
                if (!all.length) { $('view').innerHTML = `<div class="empty"><i class="bi bi-calendar4"></i>No slots between these dates.<div class="mt-2"><a href="#" data-add>Add slots</a></div></div>`; return; }
                $('view').innerHTML = all.map((k) => {
                    const d = parse(k), list = map[k] || [];
                    return `<div class="sc-day"><div class="sc-date ${k === TODAY ? 'today' : ''}" data-open-day="${k}"><div class="n">${d.getDate()}</div><div class="w">${MON[d.getMonth()]}, ${WD[d.getDay()]}</div></div>
                        <div class="sc-list">${holChips(k)}${list.map((s) => `<div class="sc-ev ${cls(s)}" data-slot="${s.id}"><span class="dot"></span>
                            <span class="tm">${hm(parse(s.start))} – ${hmA(parse(s.end))}</span><span class="br">${esc(s.branch)}${s.holiday_for.length ? ' · holiday for ' + esc(s.holiday_for.join(', ')) : ''}${s.open ? '' : ' · closed'}</span>
                            ${s.picks.length ? `<span class="pk">${s.picks.length} picked</span>` : ''}</div>`).join('')}</div></div>`;
                }).join('');
                bindDayHeads();
            }

            function bindDayHeads() {
                document.querySelectorAll('[data-open-day]').forEach((el) => el.addEventListener('click', (e) => {
                    if (e.target.closest('[data-slot], .menu')) return;
                    st.date = parse(el.dataset.openDay); st.view = 'day'; sync();
                }));
            }

            // ---- slot details
            const slotModal = new bootstrap.Modal($('slotModal'));
            let cur = null;
            $('view').addEventListener('click', (e) => {
                const ev = e.target.closest('[data-slot]');
                if (ev) { e.stopPropagation(); showSlot(+ev.dataset.slot); return; }
                if (e.target.closest('[data-add]')) { e.preventDefault(); openAdd(iso(st.date)); }
                const da = e.target.closest('[data-day-action]');
                if (da) dayAction(da.dataset.dayAction, da.dataset.day);
            });
            function showSlot(id) {
                const s = st.data.slots.find((x) => x.id === id); if (!s) return;
                cur = s;
                const past = parse(s.start) < new Date();
                $('slotTitle').textContent = s.label;
                $('slotSub').innerHTML = `${esc(s.branch)} · ${past ? 'Past' : s.open ? '<span class="text-success">Open</span>' : '<span class="text-secondary">Closed</span>'}`;
                const rank = ['', '1st', '2nd', '3rd'];
                const hol = s.holiday_for.length ? `<div class="alert alert-danger py-2 small"><i class="bi bi-calendar-x"></i> This day is a holiday for <b>${esc(s.holiday_for.join(', '))}</b>, so applicants of ${s.holiday_for.length > 1 ? 'these branches' : 'this branch'} don't see this slot.${s.picks.length ? ' Applicants below picked it before – please schedule them at another time.' : ''}</div>` : '';
                $('slotBody').innerHTML = hol + (s.picks.length
                    ? `<div class="small text-muted mb-2">${s.picks.length} applicant${s.picks.length > 1 ? 's' : ''} picked this slot:</div><ul class="list-group">` +
                    s.picks.map((p) => `<li class="list-group-item d-flex justify-content-between align-items-center">
                        <div><a href="applicant_profile.php?application_number=${encodeURIComponent(p.app)}" target="_blank">${esc(p.name || p.app)}</a>
                        <div class="small text-muted">${esc(p.app)} · ${esc(p.assoc || '')} · ${esc(p.status || '')}${p.tech ? ' · <b>interview set</b>' : ''}</div></div>
                        <span class="badge bg-light text-dark border">${rank[p.rank] || p.rank} choice</span></li>`).join('') + '</ul>'
                    : '<div class="text-muted">Nobody has picked this slot yet.</div>');
                const t = $('slotToggle');
                t.className = 'btn btn-sm ' + (s.open ? 'btn-outline-secondary' : 'btn-success');
                t.innerHTML = s.open ? '<i class="bi bi-eye-slash"></i> Close slot' : '<i class="bi bi-eye"></i> Reopen slot';
                t.disabled = past;
                $('slotDelete').disabled = s.picks.length > 0;
                $('slotDelete').title = s.picks.length ? 'Applicants picked it – close it instead' : '';
                slotModal.show();
            }
            async function post(data) {
                const fd = new FormData();
                Object.entries(data).forEach(([k, v]) => Array.isArray(v) ? v.forEach((x) => fd.append(k + '[]', x)) : fd.append(k, v));
                return (await fetch(location.pathname, { method: 'POST', body: fd })).json();
            }
            const toast = (icon, title) => Swal.fire({ icon, title, toast: true, position: 'bottom-start', timer: 2200, showConfirmButton: false });
            $('slotToggle').onclick = async () => {
                const j = await post({ action: 'toggle', id: cur.id });
                if (!j.success) { Swal.fire({ icon: 'error', title: j.message || 'Failed' }); return; }
                slotModal.hide(); toast('success', j.is_open ? 'Slot reopened' : 'Slot closed'); load();
            };
            $('slotDelete').onclick = async () => {
                const c = await Swal.fire({ icon: 'warning', title: 'Delete this slot?', showCancelButton: true, confirmButtonText: 'Delete', confirmButtonColor: '#d93025' });
                if (!c.isConfirmed) return;
                const j = await post({ action: 'delete', id: cur.id });
                if (!j.success) { Swal.fire({ icon: 'error', title: 'Not deleted', text: j.message }); return; }
                slotModal.hide(); toast('success', 'Slot deleted'); load();
            };
            async function dayAction(act, day) {
                const text = { close_day: 'Close all upcoming slots on this day? Applicants will no longer see them.', open_day: 'Reopen all upcoming slots on this day?', delete_empty_day: 'Delete the slots on this day that nobody has picked?' }[act];
                const c = await Swal.fire({ icon: 'question', title: 'Are you sure?', text, showCancelButton: true, confirmButtonText: 'Yes' });
                if (!c.isConfirmed) return;
                const j = await post({ action: act, day, branch_filter: st.branch });
                if (!j.success) { Swal.fire({ icon: 'error', title: j.message }); return; }
                toast('success', 'Done'); load();
            }

            // ---- add slots (preview is worked out by the server, holidays included)
            const addModal = new bootstrap.Modal($('addModal')), form = $('addForm');
            function openAdd(day, mins) {
                form.from.value = form.to.value = day && day >= TODAY ? day : addDays(new Date(), 1).toISOString().slice(0, 10);
                if (mins !== undefined) {
                    form.start_time.value = `${pad(Math.floor(mins / 60))}:${pad(mins % 60)}`;
                    form.end_time.value = `${pad(Math.min(23, Math.floor(mins / 60) + 1))}:${pad(mins % 60)}`;
                    const wd = (parse(day).getDay() || 7);
                    form.querySelectorAll('[name="days[]"]').forEach((c) => c.checked = +c.value === wd);
                } else form.querySelectorAll('[name="days[]"]').forEach((c) => c.checked = +c.value <= 5);
                form.branch.value = st.branch;
                addModal.show(); preview();
            }
            $('addBtn').onclick = () => openAdd(iso(st.view === 'range' ? st.from : st.date) > TODAY ? iso(st.date) : '');
            let pt = null;
            function preview() {
                clearTimeout(pt);
                pt = setTimeout(async () => {
                    const f = new FormData(form); f.append('action', 'add'); f.append('dry_run', '1');
                    const j = await (await fetch(location.pathname, { method: 'POST', body: f })).json();
                    const hol = j.holidays && j.holidays.length ? `<div class="text-danger mt-1"><i class="bi bi-calendar-x"></i> Holidays skipped: ${j.holidays.map(esc).join(', ')}</div>` : '';
                    $('addPreview').innerHTML = !j.success ? `<span class="text-danger">${esc(j.message)}</span>`
                        : (j.added ? `This adds <b>${j.added} slot${j.added > 1 ? 's' : ''}</b>.` : '<span class="text-danger">No new slots fit these settings.</span>') +
                          (j.skipped ? ` ${j.skipped} already exist or are in the past and will be skipped.` : '') + hol;
                }, 200);
            }
            form.addEventListener('input', preview); form.addEventListener('change', preview);
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                const btn = form.querySelector('[type=submit]'); btn.disabled = true;
                try {
                    const f = new FormData(form); f.append('action', 'add');
                    const j = await (await fetch(location.pathname, { method: 'POST', body: f })).json();
                    if (!j.success) { Swal.fire({ icon: 'error', title: 'Could not add slots', text: j.message }); return; }
                    addModal.hide();
                    toast('success', `${j.added} slot${j.added === 1 ? '' : 's'} added`);
                    st.date = parse(form.from.value); st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
                    if (st.view === 'range') { st.from = st.date; st.to = parse(form.to.value); }
                    sync();
                } finally { btn.disabled = false; }
            });

            sync();
        })();
    </script>
    <?php endif; ?>
</body>

</html>
