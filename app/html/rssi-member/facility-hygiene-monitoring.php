<?php
/*
 * Facility Hygiene Monitoring – washroom cleaning records with three approvals.
 *   Anyone with access records a cleaning (one record per washroom).
 *   Level 1: Assistant Teacher  ·  Level 2: Offline Manager  ·  Level 3 (final): Admin
 * Views: Waiting for me (approvers), In progress, Done, and a month calendar.
 * Washrooms come from hygiene_washrooms (Admin adds / edits them on this page); each belongs to an office location,
 * and the page works on one location at a time (switcher at the top when more than one location has washrooms).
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

$user_id = $associatenumber;
$user_role = $role;
$user_position = $position;
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$json = function ($d) { header('Content-Type: application/json'); echo json_encode($d); exit; };

$isAdmin = ($user_role === 'Admin');
$short = fn($l) => trim(preg_replace('/^Ground Floor\s*-\s*/i', '', (string)$l));

// ---------- Washrooms and locations ----------
if (@pg_fetch_result(pg_query($con, "SELECT to_regclass('public.hygiene_washrooms') IS NOT NULL"), 0, 0) !== 't') {
    http_response_code(503);
    echo '<!DOCTYPE html><meta charset="utf-8"><title>Facility hygiene</title><div style="font:15px system-ui,sans-serif;max-width:560px;margin:60px auto;padding:22px;border:1px solid #e5e7eb;border-radius:12px;color:#1f2937">'
        . '<b>One-time database update needed</b><p style="margin:.6em 0 0">The washroom list now lives in the database. Please ask Admin to run <code>migrations/hygiene_washrooms.sql</code>, then reload this page.</p></div>';
    exit;
}
// Records saved before the update (or by an older copy of this page) are linked to their washroom by name.
@pg_query($con, "UPDATE washroom_cleaning wc SET washroom_id = h.id FROM hygiene_washrooms h WHERE wc.washroom_id IS NULL AND lower(h.name) = lower(wc.washroom_location)");
$hasWorkdayExc = @pg_fetch_result(pg_query($con, "SELECT to_regclass('public.workday_exceptions') IS NOT NULL"), 0, 0) === 't';

$offices = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE COALESCE(is_active, true) ORDER BY name")) ?: [];
$officeName = [];
foreach ($offices as $o) $officeName[(int)$o['id']] = $o['name'];

$W = [];      // every washroom, by id
$sites = [];  // locations that have washrooms: id => [id, name, active, total]
foreach (pg_fetch_all(pg_query($con, "SELECT h.id, h.name, COALESCE(h.location_id, 0) AS location_id, o.name AS site, h.is_active, h.active_from::text AS active_from, h.sort_order
        FROM hygiene_washrooms h LEFT JOIN office_locations o ON o.id = h.location_id ORDER BY o.name NULLS LAST, h.sort_order, h.name")) ?: [] as $w) {
    $w = ['id' => (int)$w['id'], 'name' => $w['name'], 'loc' => (int)$w['location_id'], 'site' => $w['site'] ?: 'No location', 'active' => $w['is_active'] === 't', 'from' => $w['active_from'], 'ord' => (int)$w['sort_order']];
    $W[$w['id']] = $w;
    $sites[$w['loc']] = $sites[$w['loc']] ?? ['id' => $w['loc'], 'name' => $w['site'], 'active' => 0, 'total' => 0];
    $sites[$w['loc']]['total']++;
    if ($w['active']) $sites[$w['loc']]['active']++;
}

// Which location this page shows: ?site= (remembered), else the user's own office, else the first with washrooms in use.
$site = null;
if (isset($_GET['site']) && isset($sites[(int)$_GET['site']])) {
    $site = (int)$_GET['site'];
    setcookie('fhm_site', (string)$site, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax']);
} elseif (isset($_COOKIE['fhm_site']) && isset($sites[(int)$_COOKIE['fhm_site']])) {
    $site = (int)$_COOKIE['fhm_site'];
} else {
    $myOffice = (int)@pg_fetch_result(pg_query_params($con, "SELECT NULLIF(regexp_replace(COALESCE(depb::text, ''), '\\D', '', 'g'), '')::int FROM rssimyaccount_members WHERE associatenumber = $1", [$user_id]), 0, 0);
    if ($myOffice && !empty($sites[$myOffice]['active'])) $site = $myOffice;
    else foreach ($sites as $sid => $si) if ($si['active']) { $site = $sid; break; }
    if ($site === null && $sites) $site = array_key_first($sites);
}
$siteName = $site !== null ? $sites[$site]['name'] : '';
$siteW = array_values(array_filter($W, fn($w) => $w['loc'] === $site && $w['active']));     // washrooms to record / count
$siteAll = array_values(array_filter($W, fn($w) => $w['loc'] === $site));                   // incl. ones no longer in use (history)
$pgArr = fn(array $ids) => '{' . implode(',', array_map('intval', $ids ?: [0])) . '}';
$siteIdsArr = $pgArr(array_column($siteAll, 'id'));
$siteKey = (string)($site ?? 0);   // holidays.location holds the office id as text
$holWhere = "COALESCE(h.is_flexi, false) = false AND (NULLIF(h.location::text, '') IS NULL OR h.location::text = %s)"
    . ($hasWorkdayExc ? " AND NOT EXISTS (SELECT 1 FROM workday_exceptions x WHERE x.exception_date = h.holiday_date AND x.is_workday AND (NULLIF(x.location_id::text, '') IS NULL OR x.location_id::text = %s))" : '');

/** Who may act at each approval level */
function hygieneCanApprove($level, $role, $position)
{
    return ($level === 'level1' && $position === 'Assistant Teacher')
        || ($level === 'level2' && $role === 'Offline Manager')
        || ($level === 'level3' && $role === 'Admin');
}

/** Approve or reject one cleaning record at a level. Only changes it if it is still waiting at that level. */
function hygieneApprove($con, $id, $level, $status, $comments, $user_id)
{
    $steps = [
        'level1' => ['level1', 'SUBMITTED', 'LEVEL1_APPROVED'],
        'level2' => ['level2', 'LEVEL1_APPROVED', 'LEVEL2_APPROVED'],
        'level3' => ['level3', 'LEVEL2_APPROVED', 'FINAL_APPROVED'],
    ];
    if (!isset($steps[$level])) return false;
    [$p, $from, $to] = $steps[$level];
    $next = ($status === 'APPROVED') ? $to : 'REJECTED';
    $r = pg_query_params($con, "UPDATE washroom_cleaning
            SET {$p}_approver = $1, {$p}_approval_date = NOW(), {$p}_approval_status = $2, {$p}_comments = $3, current_status = $4
            WHERE id = $5 AND current_status = $6 AND {$p}_approver IS NULL",
        [$user_id, $status, $comments, $next, (int)$id, $from]);
    return $r && pg_affected_rows($r) === 1;
}

// My approval level (if any)
$myLevel = null;
foreach (['level3', 'level2', 'level1'] as $lv) if (hygieneCanApprove($lv, $user_role, $user_position)) { $myLevel = $lv; break; }
$levelFrom = ['level1' => 'SUBMITTED', 'level2' => 'LEVEL1_APPROVED', 'level3' => 'LEVEL2_APPROVED'];
$levelName = ['level1' => 'Level 1 (Assistant Teacher)', 'level2' => 'Level 2 (Offline Manager)', 'level3' => 'Final (Admin)'];

$back = function () {
    $q = array_intersect_key($_GET, array_flip(['tab', 'academic_year', 'w', 'month', 'page', 'st', 'site']));
    if (isset($GLOBALS['backSite'])) $q['site'] = $GLOBALS['backSite'];
    header('Location: facility-hygiene-monitoring.php' . ($q ? '?' . http_build_query($q) : ''));
    exit;
};

// ---------- Admin: add or change a washroom ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fhm_washroom'])) {
    $wid = (int)($_POST['wid'] ?? 0);
    $name = trim(preg_replace('/\s+/', ' ', (string)($_POST['name'] ?? '')));
    $loc = (int)($_POST['location_id'] ?? 0);
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['active_from'] ?? '') ? $_POST['active_from'] : date('Y-m-d');
    $active = !empty($_POST['is_active']);
    $ord = max(0, min(999, (int)($_POST['sort_order'] ?? 0)));
    if (!$isAdmin) $_SESSION['error_message'] = 'Only Admin can change the washroom list.';
    elseif (mb_strlen($name) < 2 || mb_strlen($name) > 80) $_SESSION['error_message'] = 'Please give the washroom a name (2 to 80 characters).';
    elseif (!isset($officeName[$loc]) && !($wid && isset($W[$wid]) && $W[$wid]['loc'] === $loc)) $_SESSION['error_message'] = 'Please choose the location.';
    elseif ($wid && !isset($W[$wid])) $_SESSION['error_message'] = 'That washroom was not found.';
    else {
        $clash = pg_query_params($con, "SELECT 1 FROM hygiene_washrooms WHERE COALESCE(location_id, 0) = $1 AND lower(name) = lower($2) AND id <> $3", [$loc, $name, $wid]);
        if ($clash && pg_num_rows($clash)) $_SESSION['error_message'] = "There is already a washroom called \"$name\" at this location.";
        else {
            $ok = $wid
                ? pg_query_params($con, "UPDATE hygiene_washrooms SET name = $1, location_id = NULLIF($2, 0), is_active = $3, active_from = $4, sort_order = $5, updated_by = $6, updated_at = NOW() WHERE id = $7",
                    [$name, $loc, $active ? 't' : 'f', $from, $ord, $user_id, $wid])
                : pg_query_params($con, "INSERT INTO hygiene_washrooms (name, location_id, is_active, active_from, sort_order, created_by) VALUES ($1, NULLIF($2, 0), $3, $4, $5, $6)",
                    [$name, $loc, $active ? 't' : 'f', $from, $ord, $user_id]);
            if ($ok) {
                $_SESSION['success_message'] = ($wid ? 'Saved changes to ' : 'Added ') . $name . ($active ? '' : ' (not in use)') . ' · ' . ($officeName[$loc] ?? 'No location') . '.';
                $_SESSION['fhm_open_manage'] = 1;
                $GLOBALS['backSite'] = $loc;
            } else $_SESSION['error_message'] = 'Could not save the washroom. Please try again.';
        }
    }
    $back();
}

// ---------- Save a cleaning record ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_cleaning'])) {
    $locs = array_values(array_filter(array_unique(array_map('intval', (array)($_POST['washroom'] ?? []))), fn($i) => isset($W[$i]) && $W[$i]['active']));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['cleaning_date'] ?? '') ? $_POST['cleaning_date'] : '';
    $cleaner = trim((string)($_POST['cleaner_id'] ?? ''));
    $c = isset($_POST['is_cleaned']); $s = isset($_POST['is_sanitized']); $r = isset($_POST['is_restocked']);
    $issues = trim((string)($_POST['issues_found'] ?? ''));
    if (!$locs || !$date || $cleaner === '') $_SESSION['error_message'] = 'Please choose the washroom(s), the cleaner and the date.';
    elseif ($date > date('Y-m-d')) $_SESSION['error_message'] = 'The cleaning date cannot be in the future.';
    elseif (!$c && !$s && !$r) $_SESSION['error_message'] = 'Please tick at least one: Cleaned, Sanitized or Restocked.';
    else {
        $done = 0; $dup = [];
        foreach ($locs as $wid) {
            $ex = pg_query_params($con, "SELECT id FROM washroom_cleaning WHERE washroom_id = $1 AND cleaning_date = $2 AND current_status <> 'REJECTED' LIMIT 1", [$wid, $date]);
            $exists = $ex && pg_num_rows($ex) > 0;
            if ($exists && empty($_POST['allow_second'])) { $dup[] = $short($W[$wid]['name']); continue; }
            $ok = pg_query_params($con, "INSERT INTO washroom_cleaning (washroom_id, washroom_location, cleaner_id, cleaning_date, is_cleaned, is_sanitized, is_restocked, issues_found, submitted_by, current_status)
                                         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, 'SUBMITTED')", [$wid, $W[$wid]['name'], $cleaner, $date, $c ? 't' : 'f', $s ? 't' : 'f', $r ? 't' : 'f', $issues, $user_id]);
            if ($ok) $done++;
        }
        if ($done) $_SESSION['success_message'] = "Saved $done cleaning record" . ($done === 1 ? '' : 's') . ' for ' . date('d M Y', strtotime($date)) . '.' . ($dup ? ' Already recorded that day: ' . implode(', ', $dup) . '.' : '');
        else $_SESSION['error_message'] = 'Already recorded for ' . date('d M Y', strtotime($date)) . ': ' . implode(', ', $dup) . '. Tick "Record again" if this was a second cleaning.';
    }
    $back();
}

// ---------- Approve / reject (one or many) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['approve_action']) || isset($_POST['bulk_action']))) {
    $bulk = isset($_POST['bulk_action']);
    $action = $bulk ? $_POST['bulk_action'] : $_POST['approve_action'];
    $approval_level = $_POST['approval_level'] ?? '';
    $comments = trim((string)($_POST['comments'] ?? ''));
    $ids = $bulk ? (array)($_POST['cleaning_ids'] ?? []) : [$_POST['cleaning_id'] ?? 0];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!in_array($action, ['approve', 'reject'], true) || !$ids) {
        $_SESSION['error_message'] = "Please choose Approve or Reject and at least one record.";
    } elseif (!hygieneCanApprove($approval_level, $user_role, $user_position)) {
        $_SESSION['error_message'] = "You don't have permission to perform this action";
    } elseif ($action === 'reject' && $comments === '') {
        $_SESSION['error_message'] = "Please add a comment explaining the rejection.";
    } else {
        $status = ($action === 'approve') ? 'APPROVED' : 'REJECTED';
        if ($comments === '') $comments = 'Approved';
        $done = 0;
        foreach ($ids as $id) if (hygieneApprove($con, $id, $approval_level, $status, $comments, $user_id)) $done++;
        $skipped = count($ids) - $done;
        if ($done > 0) $_SESSION['success_message'] = ($status === 'APPROVED' ? 'Approved' : 'Rejected') . " $done record" . ($done === 1 ? '' : 's') . '.' . ($skipped ? " $skipped skipped (already processed by someone else)." : '');
        else $_SESSION['error_message'] = "Nothing was updated. The selected records may already have been processed.";
    }
    $back();
}

$sel = "SELECT wc.*, COALESCE(hw.name, wc.washroom_location) AS wname, a.fullname AS cleaner_name, s.fullname AS submitted_by_name, l1.fullname AS l1n, l2.fullname AS l2n, l3.fullname AS l3n
        FROM washroom_cleaning wc
        LEFT JOIN hygiene_washrooms hw ON hw.id = wc.washroom_id
        LEFT JOIN rssimyaccount_members a ON wc.cleaner_id = a.associatenumber
        LEFT JOIN rssimyaccount_members s ON wc.submitted_by = s.associatenumber
        LEFT JOIN rssimyaccount_members l1 ON wc.level1_approver = l1.associatenumber
        LEFT JOIN rssimyaccount_members l2 ON wc.level2_approver = l2.associatenumber
        LEFT JOIN rssimyaccount_members l3 ON wc.level3_approver = l3.associatenumber";
$pack = function ($r) use ($short) {
    $steps = [];
    foreach ([1 => 'Level 1', 2 => 'Level 2', 3 => 'Final'] as $i => $n) {
        $st = $r["level{$i}_approval_status"] ?? null;
        $steps[] = ['n' => $n, 'st' => $st, 'by' => $r["l{$i}n"] ?: $r["level{$i}_approver"], 'on' => $r["level{$i}_approval_date"] ? date('d M, h:i A', strtotime($r["level{$i}_approval_date"])) : null, 'c' => $r["level{$i}_comments"]];
    }
    return [
        'id' => (int)$r['id'], 'wid' => (int)$r['washroom_id'], 'loc' => $r['wname'], 'short' => $short($r['wname']), 'date' => $r['cleaning_date'], 'date_label' => date('D, d M Y', strtotime($r['cleaning_date'])),
        'cleaner' => $r['cleaner_name'] ?: $r['cleaner_id'], 'by' => $r['submitted_by_name'] ?: $r['submitted_by'], 'status' => $r['current_status'],
        'c' => $r['is_cleaned'] === 't', 's' => $r['is_sanitized'] === 't', 'r' => $r['is_restocked'] === 't', 'issue' => $r['issues_found'], 'steps' => $steps,
    ];
};

// ---------- Calendar month (JSON) ----------
if (($_GET['ajax'] ?? '') === 'month') {
    $ym = preg_match('/^\d{4}-\d{2}$/', $_GET['ym'] ?? '') ? $_GET['ym'] : date('Y-m');
    $a = $ym . '-01';
    $b = date('Y-m-t', strtotime($a));
    // a few days either side so the grid's leading / trailing days are filled
    $ga = date('Y-m-d', strtotime($a . ' -7 days'));
    $gb = date('Y-m-d', strtotime($b . ' +7 days'));
    $recs = pg_fetch_all(pg_query_params($con, "$sel WHERE wc.cleaning_date BETWEEN $1 AND $2 AND wc.washroom_id = ANY($3::int[]) ORDER BY wc.cleaning_date, hw.sort_order, wc.id", [$ga, $gb, $siteIdsArr])) ?: [];
    $hr = @pg_query_params($con, "SELECT holiday_date::text d, MAX(holiday_name) n FROM holidays h WHERE holiday_date BETWEEN $1 AND $2 AND " . sprintf($holWhere, '$3::text', '$3::text') . " GROUP BY 1", [$ga, $gb, $siteKey]);
    $hol = $hr ? (pg_fetch_all($hr) ?: []) : [];
    $json(['ym' => $ym, 'today' => date('Y-m-d'), 'records' => array_map($pack, $recs), 'holidays' => $hol]);
}

// ---------- Lists ----------
$ayStart = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$academic_year = $ayStart . '-' . ($ayStart + 1);
$years = [];
for ($i = 0; $i < 4; $i++) $years[] = ($ayStart - $i) . '-' . ($ayStart - $i + 1);
$fy = in_array($_GET['academic_year'] ?? '', $years, true) ? $_GET['academic_year'] : $academic_year;
[$y1, $y2] = array_map('intval', explode('-', $fy));
$fyFrom = "$y1-04-01"; $fyTo = "$y2-03-31";
$fw = (int)($_GET['w'] ?? 0);
if (!in_array($fw, array_column($siteAll, 'id'), true)) $fw = 0;
$tab = in_array($_GET['tab'] ?? '', ['mine', 'progress', 'done', 'calendar', 'pending', 'level1', 'level2', 'completed'], true) ? $_GET['tab'] : ($myLevel ? 'mine' : 'calendar');
$tab = ['pending' => $myLevel === 'level1' ? 'mine' : 'progress', 'level1' => $myLevel === 'level2' ? 'mine' : 'progress', 'level2' => $myLevel === 'level3' ? 'mine' : 'progress', 'completed' => 'done'][$tab] ?? $tab;
if ($tab === 'mine' && !$myLevel) $tab = 'progress';

$lp = [$fyFrom, $fyTo, $siteIdsArr];
$lw = "wc.cleaning_date BETWEEN $1 AND $2 AND wc.washroom_id = ANY($3::int[])";
if ($fw) { $lp[] = $fw; $lw .= " AND wc.washroom_id = $" . count($lp); }
$mineRows = $myLevel ? (pg_fetch_all(pg_query_params($con, "$sel WHERE $lw AND wc.current_status = '" . $levelFrom[$myLevel] . "' AND wc.{$myLevel}_approver IS NULL ORDER BY wc.cleaning_date, hw.sort_order", $lp)) ?: []) : [];
$progRows = $tab === 'progress' ? (pg_fetch_all(pg_query_params($con, "$sel WHERE $lw AND wc.current_status IN ('SUBMITTED', 'LEVEL1_APPROVED', 'LEVEL2_APPROVED') ORDER BY wc.cleaning_date DESC, hw.sort_order", $lp)) ?: []) : [];
$otherWaiting = [];
if ($myLevel) foreach (pg_fetch_all(pg_query_params($con, "SELECT COALESCE(hw.location_id, 0) AS loc, COUNT(*) AS n FROM washroom_cleaning wc JOIN hygiene_washrooms hw ON hw.id = wc.washroom_id
        WHERE wc.cleaning_date BETWEEN $1 AND $2 AND wc.current_status = '" . $levelFrom[$myLevel] . "' AND wc.{$myLevel}_approver IS NULL GROUP BY 1", [$fyFrom, $fyTo])) ?: [] as $o) {
    if ((int)$o['loc'] !== $site) $otherWaiting[(int)$o['loc']] = (int)$o['n'];
}
$dst = in_array($_GET['st'] ?? '', ['FINAL_APPROVED', 'REJECTED'], true) ? $_GET['st'] : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$PER = 30;
$doneRows = []; $doneTotal = 0;
if ($tab === 'done') {
    $dp = $lp;
    $dw = $lw . ($dst ? " AND wc.current_status = '" . $dst . "'" : " AND wc.current_status IN ('FINAL_APPROVED', 'REJECTED')");
    $doneTotal = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM washroom_cleaning wc WHERE $dw", $dp), 0, 0);
    $doneRows = pg_fetch_all(pg_query_params($con, "$sel WHERE $dw ORDER BY wc.cleaning_date DESC, hw.sort_order LIMIT $PER OFFSET " . (($page - 1) * $PER), $dp)) ?: [];
}
$counts = pg_fetch_assoc(pg_query_params($con, "SELECT
        COUNT(*) FILTER (WHERE current_status IN ('SUBMITTED', 'LEVEL1_APPROVED', 'LEVEL2_APPROVED')) AS progress,
        COUNT(*) FILTER (WHERE current_status IN ('FINAL_APPROVED', 'REJECTED')) AS done
    FROM washroom_cleaning wc WHERE $lw", $lp)) ?: [];

// Cards: today, this month (this location's washrooms in use)
$activeIdsArr = $pgArr(array_column($siteW, 'id'));
$todayDone = array_map('intval', array_column(pg_fetch_all(pg_query_params($con, "SELECT DISTINCT washroom_id FROM washroom_cleaning WHERE cleaning_date = CURRENT_DATE AND current_status <> 'REJECTED' AND washroom_id = ANY($1::int[])", [$activeIdsArr])) ?: [], 'washroom_id'));
$m1 = date('Y-m-01');
$monthStats = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE current_status <> 'REJECTED') AS n, COUNT(*) FILTER (WHERE COALESCE(issues_found, '') <> '') AS issues,
        COUNT(*) FILTER (WHERE current_status = 'REJECTED') AS rejected FROM washroom_cleaning WHERE cleaning_date BETWEEN $1 AND CURRENT_DATE AND washroom_id = ANY($2::int[])", [$m1, $siteIdsArr])) ?: [];
// Working days so far this month (not Sunday, not a holiday here), counted per washroom from the day it came into use
$hr = @pg_query_params($con, "SELECT DISTINCT holiday_date::text d FROM holidays h WHERE holiday_date BETWEEN $1 AND CURRENT_DATE AND " . sprintf($holWhere, '$2::text', '$2::text'), [$m1, $siteKey]);
$holi = $hr ? array_column(pg_fetch_all($hr) ?: [], 'd') : [];
$expected = 0;
foreach ($siteW as $w) for ($t = strtotime(max($m1, $w['from'])); $t <= strtotime(date('Y-m-d')); $t += 86400) if (date('w', $t) !== '0' && !in_array(date('Y-m-d', $t), $holi, true)) $expected++;
$covered = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(DISTINCT (wc.cleaning_date, wc.washroom_id)) FROM washroom_cleaning wc JOIN hygiene_washrooms hw ON hw.id = wc.washroom_id AND wc.cleaning_date >= hw.active_from
    WHERE wc.cleaning_date BETWEEN $1 AND CURRENT_DATE AND wc.current_status <> 'REJECTED' AND EXTRACT(DOW FROM wc.cleaning_date) <> 0 AND wc.washroom_id = ANY($2::int[])
    AND NOT (wc.cleaning_date::text = ANY($3::text[]))", [$m1, $activeIdsArr, '{' . implode(',', $holi) . '}']), 0, 0);
$coverPct = $expected ? min(100, round(100 * $covered / $expected)) : null;

$cleaners = [];
foreach (pg_fetch_all(pg_query($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE position = 'Housekeeping Attendant' AND COALESCE(filterstatus, 'Active') = 'Active' ORDER BY fullname")) ?: [] as $c) $cleaners[$c['associatenumber']] = $c['fullname'];
$lastCleaner = (string)@pg_fetch_result(pg_query_params($con, "SELECT cleaner_id FROM washroom_cleaning WHERE submitted_by = $1 ORDER BY id DESC LIMIT 1", [$user_id]), 0, 0);

$success_message = $_SESSION['success_message'] ?? null;
$error_message = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);
$openManage = !empty($_SESSION['fhm_open_manage']);
unset($_SESSION['fhm_open_manage']);
$url = fn(array $o) => 'facility-hygiene-monitoring.php?' . http_build_query(array_filter(array_merge(['tab' => $tab, 'academic_year' => $fy === $academic_year ? '' : $fy, 'w' => $fw ?: '', 'site' => count($sites) > 1 ? $site : ''], $o), fn($v) => $v !== '' && $v !== null));
$stText = ['SUBMITTED' => ['Waiting · Level 1', 'wait'], 'LEVEL1_APPROVED' => ['Waiting · Level 2', 'wait'], 'LEVEL2_APPROVED' => ['Waiting · final', 'info'], 'FINAL_APPROVED' => ['Approved', 'ok'], 'REJECTED' => ['Rejected', 'bad']];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <style>
        .fh-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .fh-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .fh-grid { display: grid; grid-template-columns: 320px minmax(0, 1fr); gap: 14px; align-items: start; }
        @media (max-width: 1100px) { .fh-grid { grid-template-columns: 1fr; } }
        .fh-form { padding: 16px; position: sticky; top: 76px; }
        .fh-form h6 { font-weight: 700; margin-bottom: 12px; }
        .fh-form .form-label { font-size: .78rem; font-weight: 600; margin-bottom: 4px; }
        .fh-pick { display: flex; flex-wrap: wrap; gap: 6px; }
        .fh-pick .btn { font-size: .82rem; }
        .fh-today { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 4px; }
        .fh-dot { display: inline-flex; align-items: center; gap: 4px; font-size: .78rem; border-radius: 20px; padding: 1px 9px; }
        .fh-dot.ok { background: #e3f4ea; color: #1e7a46; } .fh-dot.no { background: #fde8e8; color: #b42318; }
        .fh-tabs { display: flex; gap: 4px; padding: 10px 14px 0; border-bottom: 1px solid var(--rm-line); flex-wrap: wrap; }
        .fh-tab { padding: 8px 12px; font-weight: 600; font-size: .88rem; color: var(--rm-sub); border-bottom: 2px solid transparent; margin-bottom: -1px; text-decoration: none; }
        .fh-tab.on { color: var(--rm-brand); border-bottom-color: var(--rm-brand); }
        .fh-tab .n { font-weight: 500; background: #f1f3f7; border-radius: 10px; padding: 0 7px; font-size: .74rem; margin-left: 4px; color: var(--rm-sub); }
        .fh-tab.on .n { background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); }
        .fh-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 14px; border-bottom: 1px solid var(--rm-line); }
        .fh-bar .form-select { width: auto; }
        table.fh-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.fh-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.fh-t td { padding: 10px; border-bottom: 1px solid var(--rm-line); vertical-align: middle; }
        table.fh-t tr.sel td { background: #f3f7ff; }
        .fh-sub { font-size: .76rem; color: var(--rm-sub); }
        table.fh-t td.tasks { min-width: 190px; }
        .fh-task { display: inline-block; font-size: .72rem; border-radius: 6px; padding: 0 6px; margin: 0 3px 2px 0; background: #eef3fd; color: #1d4ab0; }
        .fh-task.off { background: #f1f3f7; color: #9ca3af; text-decoration: line-through; }
        .fh-steps { display: flex; gap: 3px; align-items: center; }
        .fh-steps i { width: 22px; height: 6px; border-radius: 4px; background: #e5e7eb; display: inline-block; }
        .fh-steps i.ok { background: #2e9b5f; } .fh-steps i.bad { background: #d14343; }
        .fh-issue { color: #b45309; font-size: .8rem; }
        .fh-bulk { position: sticky; bottom: 12px; z-index: 30; display: none; justify-content: space-between; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin: 12px 14px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); }
        .fh-bulk.on { display: flex; }

        /* Calendar (Google style) */
        .gc-bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 14px; }
        .gc-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 8px; padding: 5px 14px; font-weight: 600; font-size: .86rem; }
        .gc-bar .nav button { border: 0; background: none; width: 32px; height: 32px; border-radius: 50%; color: #3c4043; }
        .gc-bar .nav button:hover { background: #f1f3f4; }
        .gc-title { font-size: 1.2rem; font-weight: 500; color: #3c4043; min-width: 170px; }
        .gc-seg { display: inline-flex; border: 1px solid #dadce0; border-radius: 8px; overflow: hidden; margin-left: auto; }
        .gc-seg button { border: 0; background: #fff; padding: 5px 12px; font-size: .82rem; color: #3c4043; }
        .gc-seg button + button { border-left: 1px solid #dadce0; }
        .gc-seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
        .gc { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border-top: 1px solid #e6e9ee; }
        .gc .wd { font-size: .7rem; font-weight: 600; color: #70757a; text-align: center; padding: 6px 0; border-left: 1px solid #e6e9ee; text-transform: uppercase; }
        .gc .wd:first-child, .gc .day:nth-child(7n+1) { border-left: 0; }
        .gc .day { min-height: 118px; border-left: 1px solid #e6e9ee; border-bottom: 1px solid #e6e9ee; padding: 4px 4px 6px; cursor: pointer; position: relative; }
        .gc .day:hover { background: #f8fafd; }
        .gc .day.out { background: #fafbfc; }
        .gc .day.out .num { color: #b0b5bb; }
        .gc .day.sun { background: #fbfbfc; }
        .gc .num { font-size: .76rem; font-weight: 600; color: #3c4043; width: 24px; height: 24px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 3px; }
        .gc .day.today .num { background: #1a73e8; color: #fff; }
        .gc .hol { font-size: .66rem; color: #7c3aed; text-align: center; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .gc .ev { display: flex; align-items: center; gap: 4px; font-size: .7rem; border-radius: 4px; padding: 1px 5px; margin-bottom: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .gc .ev.ok { background: #e3f4ea; color: #145c33; } .gc .ev.wait { background: #fff4d6; color: #7a5600; } .gc .ev.info { background: #e8f0fe; color: #1a4fb0; }
        .gc .ev.bad { background: #fde8e8; color: #a61b1b; } .gc .ev.miss { background: transparent; color: #b42318; border: 1px dashed #f3b4b4; }
        .gc .ev .bi { font-size: .7rem; }
        .gc .ev.iss::after { content: '!'; margin-left: auto; font-weight: 800; color: #b45309; }
        .gc-foot { display: flex; flex-wrap: wrap; gap: 14px; align-items: center; padding: 10px 14px; border-top: 1px solid var(--rm-line); font-size: .76rem; color: var(--rm-sub); }
        .gc-foot span i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 4px; vertical-align: -1px; }
        .gc-sum { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; padding: 0 14px 14px; }
        .gc-sum div { border: 1px solid var(--rm-line); border-radius: 10px; padding: 8px 10px; font-size: .8rem; }
        .gc-sum b { display: block; font-size: .86rem; color: var(--rm-ink, #1f2937); }
        .gc-week .day { min-height: 260px; }
        .gc-week .ev { white-space: normal; }
        @media (max-width: 700px) { .gc .day { min-height: 76px; } .gc .ev span.t { display: none; } }
        .fh-site { display: flex; align-items: center; gap: 6px; color: var(--rm-sub); }
        .fh-site .form-select { width: auto; max-width: 320px; }
        .mw-loc { font-weight: 700; font-size: .88rem; margin: 12px 0 6px; }
        .mw-head + .mw-loc { margin-top: 4px; }
        .mw-row, .mw-head { display: grid; grid-template-columns: minmax(0, 2.2fr) minmax(0, 1.6fr) 140px 70px 84px 74px; gap: 6px; align-items: center; margin-bottom: 6px; }
        .mw-row.off input[name="name"] { color: #9ca3af; text-decoration: line-through; }
        .mw-head { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; margin: 0 0 4px; }
        .mw-new { background: var(--rm-soft, #f6f8fb); border-radius: 10px; padding: 6px; }
        @media (max-width: 760px) { .mw-row, .mw-head { grid-template-columns: 1fr 1fr; } .mw-head { display: none; } }
        .dm-rec { border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px; margin-bottom: 10px; }
        .dm-rec .tl { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; margin-top: 8px; }
        .dm-rec .tl div { background: var(--rm-soft, #f6f8fb); border-radius: 8px; padding: 6px 8px; font-size: .76rem; }
        .dm-rec .tl div.ok { background: #e9f7ee; } .dm-rec .tl div.bad { background: #fdecec; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="fh-top">
            <div class="pagetitle mb-0">
                <h1><?php echo getPageTitle(); ?></h1>
                <?php echo generateDynamicBreadcrumb(); ?>
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <?php if (count($sites) > 1): ?>
                    <form method="get" class="fh-site"><i class="bi bi-geo-alt"></i>
                        <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                        <select name="site" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Location">
                            <?php foreach ($sites as $si): ?><option value="<?= (int)$si['id'] ?>" <?= $si['id'] === $site ? 'selected' : '' ?>><?= $h($si['name']) ?> · <?= (int)$si['active'] ?> washroom<?= $si['active'] === 1 ? '' : 's' ?><?= !empty($otherWaiting[$si['id']]) ? ' · ' . $otherWaiting[$si['id']] . ' waiting for you' : '' ?></option><?php endforeach; ?>
                        </select>
                    </form>
                <?php elseif ($siteName): ?>
                    <span class="fh-sub"><i class="bi bi-geo-alt"></i> <?= $h($siteName) ?></span>
                <?php endif; ?>
                <?php if ($isAdmin): ?><button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#manageModal"><i class="bi bi-gear"></i> Washrooms</button><?php endif; ?>
                <button type="button" class="btn btn-light btn-sm" data-bs-toggle="modal" data-bs-target="#helpModal"><i class="bi bi-question-circle"></i> How it works</button>
            </div>
        </div>

        <section class="section">
            <?php if ($success_message): ?><div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check2-circle"></i> <?= $h($success_message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($error_message): ?><div class="alert alert-danger alert-dismissible fade show"><?= $h($error_message) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($otherWaiting): ?>
                <div class="alert alert-warning py-2 d-flex flex-wrap gap-2 align-items-center"><i class="bi bi-bell"></i> Also waiting for your approval:
                    <?php foreach ($otherWaiting as $oid => $on): if (!isset($sites[$oid])) continue; ?><a class="rm-pill wait text-decoration-none" href="<?= $h('facility-hygiene-monitoring.php?tab=mine&site=' . $oid) ?>"><?= $h($sites[$oid]['name']) ?> · <?= $on ?></a><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!$siteW): ?>
                <div class="fh-card rm-empty py-5 mb-3"><i class="bi bi-door-closed"></i>No washrooms are set up<?= $siteName ? ' for ' . $h($siteName) : '' ?> yet.
                    <?php if ($isAdmin): ?><div class="mt-2"><button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#manageModal"><i class="bi bi-plus-lg"></i> Add a washroom</button></div><?php else: ?><div class="fh-sub mt-1">Please ask Admin to add them.</div><?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat hl"><i class="bi bi-droplet"></i>
                    <div class="k">Today</div>
                    <div class="v"><?= count($todayDone) ?> <small class="text-muted fw-normal" style="font-size:.9rem">/ <?= count($siteW) ?></small></div>
                    <div class="fh-today"><?php foreach ($siteW as $w): $ok = in_array($w['id'], $todayDone, true); ?><span class="fh-dot <?= $ok ? 'ok' : 'no' ?>"><i class="bi <?= $ok ? 'bi-check2' : 'bi-x' ?>"></i><?= $h($short($w['name'])) ?></span><?php endforeach; ?></div>
                </div>
                <div class="rm-stat"><i class="bi bi-calendar2-check"></i>
                    <div class="k">This month</div>
                    <div class="v"><?= $coverPct === null ? '–' : $coverPct . '%' ?></div>
                    <div class="n"><?= $covered ?> of <?= $expected ?> washroom-days recorded (Sundays and holidays left out)</div>
                </div>
                <?php if ($myLevel): ?>
                    <a class="rm-stat text-decoration-none" href="<?= $h($url(['tab' => 'mine'])) ?>"><i class="bi bi-person-check"></i>
                        <div class="k">Waiting for you</div>
                        <div class="v" style="<?= $mineRows ? 'color:#b45309' : '' ?>"><?= count($mineRows) ?></div>
                        <div class="n"><?= $h($levelName[$myLevel]) ?></div>
                    </a>
                <?php else: ?>
                    <a class="rm-stat text-decoration-none" href="<?= $h($url(['tab' => 'progress'])) ?>"><i class="bi bi-hourglass-split"></i>
                        <div class="k">In approval</div>
                        <div class="v"><?= (int)($counts['progress'] ?? 0) ?></div>
                        <div class="n">records waiting for approvals</div>
                    </a>
                <?php endif; ?>
                <div class="rm-stat"><i class="bi bi-exclamation-triangle"></i>
                    <div class="k">Issues this month</div>
                    <div class="v" style="<?= !empty($monthStats['issues']) ? 'color:#b45309' : '' ?>"><?= (int)($monthStats['issues'] ?? 0) ?></div>
                    <div class="n"><?= (int)($monthStats['rejected'] ?? 0) ?> records rejected</div>
                </div>
            </div>

            <div class="fh-grid">
                <form method="post" class="fh-card fh-form" id="cleaningForm" autocomplete="off">
                    <input type="hidden" name="submit_cleaning" value="1">
                    <h6><i class="bi bi-plus-circle text-primary"></i> Record a cleaning</h6>
                    <label class="form-label mb-0">Washroom(s) *</label>
                    <div class="fh-sub mb-2" id="wrHint"></div>
                    <div class="fh-pick mb-3">
                        <?php foreach ($siteW as $w): ?>
                            <input type="checkbox" class="btn-check" name="washroom[]" id="wr<?= $w['id'] ?>" value="<?= $w['id'] ?>" <?= in_array($w['id'], $todayDone, true) ? '' : 'checked' ?>>
                            <label class="btn btn-outline-primary btn-sm" for="wr<?= $w['id'] ?>"><?= $h($short($w['name'])) ?></label>
                        <?php endforeach; ?>
                        <?php if (!$siteW): ?><span class="fh-sub">No washrooms set up here yet.</span><?php endif; ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="cleaning_date">Date *</label>
                        <input type="date" class="form-control form-control-sm" id="cleaning_date" name="cleaning_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="cleaner_id">Cleaned by *</label>
                        <select class="form-select form-select-sm" id="cleaner_id" name="cleaner_id" required>
                            <option value="">Choose</option>
                            <?php foreach ($cleaners as $id => $name): ?><option value="<?= $h($id) ?>" <?= (count($cleaners) === 1 || $id === $lastCleaner) ? 'selected' : '' ?>><?= $h($name) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <label class="form-label">What was done? *</label>
                    <div class="fh-pick mb-3">
                        <input type="checkbox" class="btn-check" name="is_cleaned" id="is_cleaned" checked><label class="btn btn-outline-success btn-sm" for="is_cleaned"><i class="bi bi-stars"></i> Cleaned</label>
                        <input type="checkbox" class="btn-check" name="is_sanitized" id="is_sanitized"><label class="btn btn-outline-success btn-sm" for="is_sanitized"><i class="bi bi-shield-plus"></i> Sanitized</label>
                        <input type="checkbox" class="btn-check" name="is_restocked" id="is_restocked"><label class="btn btn-outline-success btn-sm" for="is_restocked"><i class="bi bi-box2"></i> Restocked</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="issues_found">Anything wrong? <span class="fh-sub">(optional)</span></label>
                        <textarea class="form-control form-control-sm" id="issues_found" name="issues_found" rows="2" placeholder="e.g. tap leaking, soap finished"></textarea>
                    </div>
                    <label class="form-check mb-3 fh-sub"><input type="checkbox" class="form-check-input" name="allow_second" value="1"> Record again even if this washroom is already recorded that day</label>
                    <button type="submit" class="btn btn-primary w-100" id="saveBtn"><i class="bi bi-check2"></i> Save</button>
                </form>

                <div class="fh-card">
                    <div class="fh-tabs">
                        <?php if ($myLevel): ?><a class="fh-tab <?= $tab === 'mine' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'mine', 'page' => '', 'st' => ''])) ?>"><i class="bi bi-person-check"></i> Waiting for me<span class="n"><?= count($mineRows) ?></span></a><?php endif; ?>
                        <a class="fh-tab <?= $tab === 'calendar' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'calendar'])) ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                        <a class="fh-tab <?= $tab === 'progress' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'progress'])) ?>">In approval<span class="n"><?= (int)($counts['progress'] ?? 0) ?></span></a>
                        <a class="fh-tab <?= $tab === 'done' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'done'])) ?>">Done<span class="n"><?= (int)($counts['done'] ?? 0) ?></span></a>
                    </div>

                    <?php if ($tab === 'calendar'): ?>
                        <div class="gc-bar">
                            <button type="button" class="today" id="gcToday">Today</button>
                            <span class="nav"><button type="button" id="gcPrev" aria-label="Previous"><i class="bi bi-chevron-left"></i></button><button type="button" id="gcNext" aria-label="Next"><i class="bi bi-chevron-right"></i></button></span>
                            <span class="gc-title" id="gcTitle"></span>
                            <select class="form-select form-select-sm" id="gcLoc" style="width:auto">
                                <option value="">All washrooms</option>
                                <?php foreach ($siteAll as $w): ?><option value="<?= $w['id'] ?>"><?= $h($short($w['name'])) ?><?= $w['active'] ? '' : ' (not in use)' ?></option><?php endforeach; ?>
                            </select>
                            <span class="gc-seg"><button type="button" data-v="month" class="on">Month</button><button type="button" data-v="week">Week</button></span>
                        </div>
                        <div id="gc"></div>
                        <div class="gc-sum" id="gcSum"></div>
                        <div class="gc-foot">
                            <span><i style="background:#cdebd8"></i>Approved</span><span><i style="background:#ffe7a8"></i>Waiting for approval</span><span><i style="background:#f8c9c9"></i>Rejected</span>
                            <span><i style="border:1px dashed #f3b4b4"></i>Not recorded (working day)</span><span><b style="color:#b45309">!</b> issue noted</span>
                            <span class="ms-auto">Click a day to see details or add a record</span>
                        </div>
                    <?php else:
                        $list = $tab === 'mine' ? $mineRows : ($tab === 'progress' ? $progRows : $doneRows);
                        $canAct = $tab === 'mine'; ?>
                        <form method="get" class="fh-bar">
                            <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                            <select name="academic_year" class="form-select form-select-sm" onchange="this.form.submit()"><?php foreach ($years as $y): ?><option <?= $fy === $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
                            <?php if (count($sites) > 1): ?><input type="hidden" name="site" value="<?= (int)$site ?>"><?php endif; ?>
                            <select name="w" class="form-select form-select-sm" onchange="this.form.submit()"><option value="">All washrooms</option><?php foreach ($siteAll as $w): ?><option value="<?= $w['id'] ?>" <?= $fw === $w['id'] ? 'selected' : '' ?>><?= $h($short($w['name'])) ?><?= $w['active'] ? '' : ' (not in use)' ?></option><?php endforeach; ?></select>
                            <?php if ($tab === 'done'): ?>
                                <select name="st" class="form-select form-select-sm" onchange="this.form.submit()"><option value="">Approved & rejected</option><option value="FINAL_APPROVED" <?= $dst === 'FINAL_APPROVED' ? 'selected' : '' ?>>Approved</option><option value="REJECTED" <?= $dst === 'REJECTED' ? 'selected' : '' ?>>Rejected</option></select>
                            <?php endif; ?>
                            <?php if ($canAct && $list): ?><span class="fh-sub ms-auto">You approve at <?= $h($levelName[$myLevel]) ?>. Oldest first.</span><?php endif; ?>
                        </form>
                        <?php if (!$list): ?>
                            <div class="rm-empty py-5"><i class="bi <?= $canAct ? 'bi-check2-circle' : 'bi-inbox' ?>"></i><?= $canAct ? 'Nothing is waiting for your approval.' : 'No records here.' ?></div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="fh-t" id="fhTable">
                                    <thead><tr><?php if ($canAct): ?><th style="width:30px"><input type="checkbox" class="form-check-input" id="selAll"></th><?php endif; ?><th>Date</th><th>Washroom</th><th>Done</th><th>Approvals</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                        <?php foreach ($list as $r): $d = $pack($r); [$stl, $stt] = $stText[$r['current_status']] ?? [$r['current_status'], 'muted']; ?>
                                            <tr data-d="<?= $h(json_encode($d)) ?>">
                                                <?php if ($canAct): ?><td><input type="checkbox" class="form-check-input pick" value="<?= (int)$r['id'] ?>"></td><?php endif; ?>
                                                <td style="white-space:nowrap"><b><?= date('d M', strtotime($r['cleaning_date'])) ?></b><div class="fh-sub"><?= date('D, Y', strtotime($r['cleaning_date'])) ?></div></td>
                                                <td><div class="fw-semibold"><?= $h($d['short']) ?></div><div class="fh-sub">by <?= $h($d['cleaner']) ?> · entered by <?= $h($d['by']) ?></div></td>
                                                <td class="tasks"><span class="fh-task <?= $d['c'] ? '' : 'off' ?>">Cleaned</span><span class="fh-task <?= $d['s'] ? '' : 'off' ?>">Sanitized</span><span class="fh-task <?= $d['r'] ? '' : 'off' ?>">Restocked</span>
                                                    <?php if ($d['issue']): ?><div class="fh-issue"><i class="bi bi-exclamation-triangle"></i> <?= $h(mb_strimwidth($d['issue'], 0, 60, '…')) ?></div><?php endif; ?></td>
                                                <td><div class="fh-steps"><?php foreach ($d['steps'] as $s): ?><i class="<?= $s['st'] === 'APPROVED' ? 'ok' : ($s['st'] === 'REJECTED' ? 'bad' : '') ?>" title="<?= $h($s['n'] . ($s['by'] ? ': ' . $s['by'] . ($s['on'] ? ', ' . $s['on'] : '') : ': waiting')) ?>"></i><?php endforeach; ?></div></td>
                                                <td><span class="rm-pill <?= $stt ?>"><?= $h($stl) ?></span></td>
                                                <td class="text-end" style="white-space:nowrap">
                                                    <?php if ($canAct): ?>
                                                        <button type="button" class="btn btn-sm btn-success js-one" data-a="approve"><i class="bi bi-check-lg"></i></button>
                                                        <button type="button" class="btn btn-sm btn-outline-danger js-one" data-a="reject"><i class="bi bi-x-lg"></i></button>
                                                    <?php endif; ?>
                                                    <button type="button" class="btn btn-sm btn-light js-view"><i class="bi bi-three-dots"></i></button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($tab === 'done' && $doneTotal > $PER): $pages = (int)ceil($doneTotal / $PER); ?>
                                <div class="d-flex justify-content-between align-items-center p-3">
                                    <span class="fh-sub"><?= ($page - 1) * $PER + 1 ?>–<?= min($doneTotal, $page * $PER) ?> of <?= $doneTotal ?></span>
                                    <span class="d-flex gap-1">
                                        <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page - 1, 'st' => $dst])) ?>">‹ Newer</a><?php endif; ?>
                                        <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= $h($url(['page' => $page + 1, 'st' => $dst])) ?>">Older ›</a><?php endif; ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                            <?php if ($canAct): ?>
                                <div class="fh-bulk" id="bulkBar"><span><b id="bulkN">0</b> selected</span><span class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-light js-bulk" data-a="reject">Reject</button><button type="button" class="btn btn-sm btn-success js-bulk" data-a="approve"><i class="bi bi-check2-all"></i> Approve</button></span></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <!-- Approve / reject -->
    <div class="modal fade" id="actModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" id="actForm" action="<?= $h($_SERVER['REQUEST_URI']) ?>">
                    <input type="hidden" name="approval_level" value="<?= $h($myLevel) ?>">
                    <div class="modal-header"><h5 class="modal-title" id="actTitle">Approve</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <div id="actWhat" class="fh-sub mb-2"></div>
                        <label class="form-label small fw-semibold" for="actComments">Comment <span id="actReq" class="fh-sub">(optional)</span></label>
                        <textarea class="form-control" name="comments" id="actComments" rows="2"></textarea>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="actGo" type="submit">Approve</button></div>
                </form>
            </div>
        </div>
    </div>

    <!-- Day / record details -->
    <div class="modal fade" id="dayModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="dayTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body" id="dayBody"></div>
                <div class="modal-footer" id="dayFoot"></div>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
    <!-- Admin: washrooms -->
    <div class="modal fade" id="manageModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><div><h5 class="modal-title">Washrooms</h5><div class="fh-sub">Add washrooms for any location. A washroom that is no longer cleaned can be marked <b>not in use</b>; its history stays.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mw-head"><span>Name</span><span>Location</span><span>Counted from</span><span>Order</span><span>In use</span><span></span></div>
                    <?php
                    $byLoc = [];
                    foreach ($W as $w) $byLoc[$w['loc']][] = $w;
                    foreach ($offices as $o) $byLoc[(int)$o['id']] = $byLoc[(int)$o['id']] ?? [];
                    uksort($byLoc, fn($a, $b) => strcasecmp($officeName[$a] ?? 'zz', $officeName[$b] ?? 'zz'));
                    foreach ($byLoc as $lid => $ws): if (!$ws && $lid !== $site) continue; ?>
                        <div class="mw-loc"><i class="bi bi-geo-alt"></i> <?= $h($officeName[$lid] ?? 'No location') ?> <span class="fh-sub"><?= count(array_filter($ws, fn($w) => $w['active'])) ?> in use</span></div>
                        <?php foreach ($ws as $w): ?>
                            <form method="post" class="mw-row <?= $w['active'] ? '' : 'off' ?>">
                                <input type="hidden" name="fhm_washroom" value="1"><input type="hidden" name="wid" value="<?= $w['id'] ?>">
                                <input class="form-control form-control-sm" name="name" value="<?= $h($w['name']) ?>" maxlength="80" required aria-label="Name">
                                <select class="form-select form-select-sm" name="location_id" aria-label="Location">
                                    <?php if (!isset($officeName[$w['loc']])): ?><option value="<?= $w['loc'] ?>" selected><?= $h($w['site']) ?></option><?php endif; ?>
                                    <?php foreach ($offices as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$o['id'] === $w['loc'] ? 'selected' : '' ?>><?= $h($o['name']) ?></option><?php endforeach; ?>
                                </select>
                                <input type="date" class="form-control form-control-sm" name="active_from" value="<?= $h($w['from']) ?>" title="Counted from (days before this are not counted as missed)">
                                <input type="number" class="form-control form-control-sm" name="sort_order" value="<?= $w['ord'] ?>" min="0" max="999" title="Order on the page">
                                <label class="form-check form-switch m-0" title="In use"><input class="form-check-input" type="checkbox" name="is_active" value="1" <?= $w['active'] ? 'checked' : '' ?>><span class="fh-sub">In use</span></label>
                                <button class="btn btn-sm btn-light" type="submit">Save</button>
                            </form>
                        <?php endforeach; ?>
                        <?php if (!$ws): ?><div class="fh-sub mb-2">No washrooms here yet.</div><?php endif; ?>
                    <?php endforeach; ?>
                    <div class="mw-loc mt-3 pt-3 border-top"><i class="bi bi-plus-circle text-primary"></i> Add a washroom</div>
                    <form method="post" class="mw-row mw-new">
                        <input type="hidden" name="fhm_washroom" value="1"><input type="hidden" name="wid" value="0"><input type="hidden" name="is_active" value="1">
                        <input class="form-control form-control-sm" name="name" placeholder="e.g. First Floor - Girls Washroom" maxlength="80" required aria-label="New washroom name">
                        <select class="form-select form-select-sm" name="location_id" required aria-label="Location">
                            <?php foreach ($offices as $o): ?><option value="<?= (int)$o['id'] ?>" <?= (int)$o['id'] === $site ? 'selected' : '' ?>><?= $h($o['name']) ?></option><?php endforeach; ?>
                        </select>
                        <input type="date" class="form-control form-control-sm" name="active_from" value="<?= date('Y-m-d') ?>" title="Counted from">
                        <input type="number" class="form-control form-control-sm" name="sort_order" value="<?= count($W) + 1 ?>" min="0" max="999" title="Order">
                        <span></span>
                        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-plus-lg"></i> Add</button>
                    </form>
                    <div class="fh-sub mt-2">Locations come from the office locations list. <b>Counted from</b> is the first day a missing record counts as missed, so a new washroom does not show old days as missed.</div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Help -->
    <div class="modal fade" id="helpModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">How it works</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body" style="font-size:.9rem">
                    <ol class="ps-3 mb-3">
                        <li class="mb-2"><b>Record</b> each cleaning on the left: pick the washroom(s), who cleaned, and what was done. One record is made per washroom.</li>
                        <li class="mb-2"><b>Level 1</b> – an Assistant Teacher checks it and approves.</li>
                        <li class="mb-2"><b>Level 2</b> – the Offline Manager approves.</li>
                        <li class="mb-2"><b>Final</b> – Admin approves. A rejection at any level stops the record; it needs a comment.</li>
                    </ol>
                    <p class="fh-sub">The page shows one location at a time<?= count($sites) > 1 ? ' – switch at the top; your choice is remembered' : '' ?>. Admin adds or changes washrooms with the <b>Washrooms</b> button.</p>
                    <div class="fh-sub">The calendar shows every day at a glance: green approved, yellow waiting, red rejected, and a dashed red box for a working day with no record. Sundays and holidays are not counted as missed.</div>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const WASH = <?= json_encode(array_map(fn($w) => ['id' => $w['id'], 'name' => $w['name'], 'from' => $w['from']], $siteW)) ?>;
            const LOCS = WASH.map(w => w.id);
            const WNAME = Object.fromEntries(<?= json_encode(array_map(fn($w) => [$w['id'], $w['name']], $siteAll)) ?>);
            const FROM_DAY = Object.fromEntries(WASH.map(w => [w.id, w.from]));
            const SITE = <?= json_encode($site) ?>;
            const SHORT = l => String(WNAME[l] ?? l).replace(/^Ground Floor\s*-\s*/i, '');
            const TINY = l => SHORT(l).replace(/\s*Washroom$/i, '');
            const LEVEL = <?= json_encode($myLevel) ?>;
            const STAT = <?= json_encode($stText) ?>;
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const pill = s => { const x = STAT[s] || [s, 'muted']; return `<span class="rm-pill ${x[1]}">${esc(x[0])}</span>`; };
            const actModal = new bootstrap.Modal(document.getElementById('actModal'));
            const dayModal = new bootstrap.Modal(document.getElementById('dayModal'));
            const form = document.getElementById('cleaningForm');
            <?php if ($openManage && $isAdmin): ?>bootstrap.Modal.getOrCreateInstance(document.getElementById('manageModal')).show();<?php endif; ?>

            const wrHint = () => {
                const el = document.getElementById('wrHint'), all = form.querySelectorAll('[name="washroom[]"]');
                if (!el || !all.length) return;
                const n = form.querySelectorAll('[name="washroom[]"]:checked').length;
                el.textContent = n === 0 ? 'None selected · tap a washroom to select'
                    : n === 1 ? '1 selected · tap to select or unselect'
                    : n + ' selected · tap a washroom to unselect';
            };
            form.addEventListener('change', e => { if (e.target.name === 'washroom[]') wrHint(); });
            wrHint();
            form.addEventListener('submit', e => {
                if (!form.querySelector('[name="washroom[]"]:checked')) { e.preventDefault(); alert('Choose at least one washroom.'); return; }
                if (!['is_cleaned', 'is_sanitized', 'is_restocked'].some(n => form[n].checked)) { e.preventDefault(); alert('Tick at least one: Cleaned, Sanitized or Restocked.'); return; }
                const b = document.getElementById('saveBtn'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            });

            // ---------- Approve / reject ----------
            const actForm = document.getElementById('actForm');
            function act(ids, kind, what) {
                actForm.querySelectorAll('.tmp').forEach(i => i.remove());
                const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; i.className = 'tmp'; actForm.appendChild(i); };
                if (ids.length === 1) { add('cleaning_id', ids[0]); add('approve_action', kind); } else { ids.forEach(id => add('cleaning_ids[]', id)); add('bulk_action', kind); }
                const rej = kind === 'reject';
                document.getElementById('actTitle').textContent = (rej ? 'Reject ' : 'Approve ') + (ids.length === 1 ? 'record' : ids.length + ' records');
                document.getElementById('actWhat').innerHTML = what;
                document.getElementById('actReq').textContent = rej ? '(needed)' : '(optional)';
                document.getElementById('actComments').required = rej;
                document.getElementById('actComments').value = '';
                const g = document.getElementById('actGo'); g.className = 'btn ' + (rej ? 'btn-danger' : 'btn-success'); g.textContent = rej ? 'Reject' : 'Approve';
                dayModal.hide(); actModal.show();
                setTimeout(() => document.getElementById('actComments').focus(), 300);
            }
            const table = document.getElementById('fhTable');
            const picks = () => table ? [...table.querySelectorAll('.pick')] : [];
            const sync = () => {
                const on = picks().filter(p => p.checked), bar = document.getElementById('bulkBar');
                if (!bar) return;
                bar.classList.toggle('on', on.length > 0);
                document.getElementById('bulkN').textContent = on.length;
                picks().forEach(p => p.closest('tr').classList.toggle('sel', p.checked));
            };
            if (table) {
                document.getElementById('selAll')?.addEventListener('change', e => { picks().forEach(p => p.checked = e.target.checked); sync(); });
                table.addEventListener('change', e => { if (e.target.classList.contains('pick')) sync(); });
                table.addEventListener('click', e => {
                    const tr = e.target.closest('tr[data-d]'); if (!tr) return;
                    const d = JSON.parse(tr.dataset.d);
                    const one = e.target.closest('.js-one');
                    if (one) return act([d.id], one.dataset.a, `${esc(d.short)} · ${esc(d.date_label)} · cleaned by ${esc(d.cleaner)}`);
                    if (e.target.closest('.js-view')) return showDay(d.date, [d]);
                });
                document.querySelectorAll('.js-bulk').forEach(b => b.addEventListener('click', () => {
                    const on = picks().filter(p => p.checked).map(p => +p.value);
                    if (on.length) act(on, b.dataset.a, on.length + ' records selected');
                }));
            }

            // ---------- Day / record details ----------
            const recHtml = r => `<div class="dm-rec"><div class="d-flex justify-content-between gap-2 flex-wrap"><div><b>${esc(r.short)}</b> <span class="fh-sub">cleaned by ${esc(r.cleaner)} · entered by ${esc(r.by)}</span></div>${pill(r.status)}</div>
                <div class="mt-1"><span class="fh-task ${r.c ? '' : 'off'}">Cleaned</span><span class="fh-task ${r.s ? '' : 'off'}">Sanitized</span><span class="fh-task ${r.r ? '' : 'off'}">Restocked</span></div>
                ${r.issue ? `<div class="fh-issue mt-1"><i class="bi bi-exclamation-triangle"></i> ${esc(r.issue)}</div>` : ''}
                <div class="tl">${r.steps.map(s => `<div class="${s.st === 'APPROVED' ? 'ok' : s.st === 'REJECTED' ? 'bad' : ''}"><b>${esc(s.n)}</b><br>${s.by ? esc(s.by) + (s.on ? '<br>' + esc(s.on) : '') : '<span class="fh-sub">waiting</span>'}${s.c && s.c !== 'Approved' ? '<br><i>“' + esc(s.c) + '”</i>' : ''}</div>`).join('')}</div>
                ${LEVEL && canAct(r) ? `<div class="d-flex justify-content-end gap-2 mt-2"><button class="btn btn-sm btn-outline-danger" data-act="reject" data-id="${r.id}">Reject</button><button class="btn btn-sm btn-success" data-act="approve" data-id="${r.id}"><i class="bi bi-check-lg"></i> Approve</button></div>` : ''}</div>`;
            const FROM = { level1: 'SUBMITTED', level2: 'LEVEL1_APPROVED', level3: 'LEVEL2_APPROVED' };
            const canAct = r => r.status === FROM[LEVEL] && !r.steps[{ level1: 0, level2: 1, level3: 2 }[LEVEL]].by;
            function showDay(date, recs, holiday) {
                const d = new Date(date + 'T00:00:00');
                document.getElementById('dayTitle').textContent = d.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
                const missing = LOCS.filter(l => date >= FROM_DAY[l] && !recs.some(r => r.wid === l && r.status !== 'REJECTED'));
                let html = holiday ? `<div class="alert alert-light py-2"><i class="bi bi-calendar-heart"></i> ${esc(holiday)}</div>` : '';
                html += recs.length ? recs.map(recHtml).join('') : '<div class="rm-empty py-4"><i class="bi bi-calendar-x"></i>Nothing recorded on this day.</div>';
                const future = date > '<?= date('Y-m-d') ?>';
                if (missing.length && !future && d.getDay() !== 0) html += `<div class="fh-sub">Not recorded: ${missing.map(m => esc(SHORT(m))).join(', ')}</div>`;
                document.getElementById('dayBody').innerHTML = html;
                document.getElementById('dayFoot').innerHTML = future ? '<button class="btn btn-light" data-bs-dismiss="modal">Close</button>' : `<button class="btn btn-light" data-bs-dismiss="modal">Close</button><button class="btn btn-primary" id="addForDay"><i class="bi bi-plus-lg"></i> Record for this day</button>`;
                document.getElementById('dayBody').querySelectorAll('[data-act]').forEach(b => b.onclick = () => { const r = recs.find(x => x.id === +b.dataset.id); act([r.id], b.dataset.act, `${esc(r.short)} · ${esc(r.date_label)} · cleaned by ${esc(r.cleaner)}`); });
                const add = document.getElementById('addForDay');
                if (add) add.onclick = () => {
                    form.cleaning_date.value = date;
                    form.querySelectorAll('[name="washroom[]"]').forEach(c => c.checked = missing.includes(+c.value));
                    wrHint();
                    dayModal.hide(); form.scrollIntoView({ behavior: 'smooth' }); form.cleaning_date.focus();
                };
                dayModal.show();
            }

            // ---------- Calendar ----------
            const gc = document.getElementById('gc');
            if (!gc) return;
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            const st = { cur: new Date(), view: 'month', loc: '', data: {}, hol: {}, today: '' };
            try { const p = new URLSearchParams(location.search); if (p.get('month')) st.cur = new Date(p.get('month') + '-01T00:00:00'); if (p.get('cv') === 'week') st.view = 'week'; } catch (e) {}
            const cache = {};
            const tone = s => ({ FINAL_APPROVED: 'ok', REJECTED: 'bad', LEVEL2_APPROVED: 'info' }[s] || 'wait');
            function load(ym) {
                if (cache[ym]) return Promise.resolve(cache[ym]);
                return fetch('facility-hygiene-monitoring.php?ajax=month&ym=' + ym + (SITE !== null ? '&site=' + SITE : '')).then(r => r.json()).then(d => (cache[ym] = d));
            }
            function calSync() {
                const ym = iso(st.cur).slice(0, 7);
                const need = [ym];
                if (st.view === 'week') { const s = weekStart(st.cur), e = new Date(s); e.setDate(e.getDate() + 6); need.push(iso(s).slice(0, 7), iso(e).slice(0, 7)); }
                gc.innerHTML = '<div class="text-center py-5"><span class="spinner-border text-primary"></span></div>';
                Promise.all([...new Set(need)].map(load)).then(all => {
                    st.data = {}; st.hol = {};
                    all.forEach(d => { st.today = d.today; d.records.forEach(r => (st.data[r.date] = st.data[r.date] || []).some(x => x.id === r.id) || st.data[r.date].push(r)); d.holidays.forEach(h => st.hol[h.d] = h.n || 'Holiday'); });
                    draw();
                    const u = new URL(location.href); u.searchParams.set('tab', 'calendar'); u.searchParams.set('month', ym); if (st.view === 'week') u.searchParams.set('cv', 'week'); else u.searchParams.delete('cv'); history.replaceState(null, '', u);
                }).catch(() => gc.innerHTML = '<div class="rm-empty py-5"><i class="bi bi-wifi-off"></i>Could not load the calendar.</div>');
            }
            const weekStart = d => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() - x.getDay()); return x; };
            function dayCell(d, inMonth) {
                const k = iso(d), recs = (st.data[k] || []).filter(r => !st.loc || r.wid === st.loc), hol = st.hol[k];
                const locs = st.loc ? [st.loc] : LOCS;
                const past = k <= st.today, sun = d.getDay() === 0;
                let ev = '';
                locs.forEach(l => {
                    const rs = recs.filter(r => r.wid === l);
                    if (rs.length) rs.forEach(r => { const tasks = [r.c && 'Cleaned', r.s && 'Sanitized', r.r && 'Restocked'].filter(Boolean).join(' · ');
                        ev += `<div class="ev ${tone(r.status)} ${r.issue ? 'iss' : ''}" title="${esc(SHORT(l) + ' – ' + (STAT[r.status] || [r.status])[0] + (tasks ? ' – ' + tasks : '') + (r.issue ? ' – ' + r.issue : ''))}"><i class="bi ${r.status === 'FINAL_APPROVED' ? 'bi-check2' : r.status === 'REJECTED' ? 'bi-x' : 'bi-hourglass-split'}"></i><span class="t">${esc(st.view === 'week' ? SHORT(l) : TINY(l))}</span>${st.view === 'week' ? `<span class="fh-sub ms-1">${esc(tasks)}</span>` : ''}</div>`; });
                    else if (past && !sun && !hol && inMonth && (!FROM_DAY[l] || k >= FROM_DAY[l])) ev += `<div class="ev miss" title="${esc(SHORT(l))} – not recorded"><i class="bi bi-dash-circle"></i><span class="t">${esc(TINY(l))} – missed</span></div>`;
                });
                recs.filter(r => !locs.includes(r.wid)).forEach(r => ev += `<div class="ev ${tone(r.status)}"><span class="t">${esc(SHORT(r.loc))}</span></div>`);
                return `<div class="day ${inMonth ? '' : 'out'} ${sun ? 'sun' : ''} ${k === st.today ? 'today' : ''}" data-day="${k}"><div class="num">${d.getDate()}</div>${hol ? `<div class="hol" title="${esc(hol)}">${esc(hol)}</div>` : ''}${ev}</div>`;
            }
            function draw() {
                const y = st.cur.getFullYear(), m = st.cur.getMonth();
                let html = '<div class="gc ' + (st.view === 'week' ? 'gc-week' : '') + '">' + WD.map(w => `<div class="wd">${w}</div>`).join('');
                if (st.view === 'month') {
                    document.getElementById('gcTitle').textContent = st.cur.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
                    const first = new Date(y, m, 1), start = new Date(first); start.setDate(1 - first.getDay());
                    const last = new Date(y, m + 1, 0), cells = Math.ceil((first.getDay() + last.getDate()) / 7) * 7;
                    for (let i = 0; i < cells; i++) { const d = new Date(start); d.setDate(start.getDate() + i); html += dayCell(d, d.getMonth() === m); }
                } else {
                    const s = weekStart(st.cur), e = new Date(s); e.setDate(s.getDate() + 6);
                    document.getElementById('gcTitle').textContent = s.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) + ' – ' + e.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
                    for (let i = 0; i < 7; i++) { const d = new Date(s); d.setDate(s.getDate() + i); html += dayCell(d, true); }
                }
                gc.innerHTML = html + '</div>';
                summary();
            }
            function summary() {
                const y = st.cur.getFullYear(), m = st.cur.getMonth(), last = new Date(y, m + 1, 0).getDate();
                const box = document.getElementById('gcSum');
                const locs = st.loc ? [st.loc] : LOCS;
                box.innerHTML = locs.map(l => {
                    let work = 0, done = 0, issues = 0, wait = 0;
                    for (let i = 1; i <= last; i++) {
                        const k = iso(new Date(y, m, i));
                        if (k > st.today) break;
                        const rs = (st.data[k] || []).filter(r => r.wid === l && r.status !== 'REJECTED');
                        if (new Date(y, m, i).getDay() !== 0 && !st.hol[k] && (!FROM_DAY[l] || k >= FROM_DAY[l])) { work++; if (rs.length) done++; }
                        issues += rs.filter(r => r.issue).length; wait += rs.filter(r => r.status !== 'FINAL_APPROVED').length;
                    }
                    return `<div><b>${esc(SHORT(l))}</b>${done} of ${work} working days recorded${work - done > 0 ? ` · <span style="color:#b42318">${work - done} missed</span>` : ''}<br><span class="fh-sub">${wait} waiting for approval · ${issues} issue${issues === 1 ? '' : 's'}</span></div>`;
                }).join('');
                box.style.display = st.view === 'month' ? '' : 'none';
            }
            gc.addEventListener('click', e => { const d = e.target.closest('[data-day]'); if (!d) return; showDay(d.dataset.day, (st.data[d.dataset.day] || []).filter(r => !st.loc || r.wid === st.loc), st.hol[d.dataset.day]); });
            const step = n => { if (st.view === 'month') st.cur = new Date(st.cur.getFullYear(), st.cur.getMonth() + n, 1); else st.cur.setDate(st.cur.getDate() + 7 * n); calSync(); };
            document.getElementById('gcPrev').onclick = () => step(-1);
            document.getElementById('gcNext').onclick = () => step(1);
            document.getElementById('gcToday').onclick = () => { st.cur = new Date(); calSync(); };
            document.getElementById('gcLoc').onchange = e => { st.loc = e.target.value ? +e.target.value : ''; draw(); };
            document.querySelectorAll('.gc-seg button').forEach(b => b.onclick = () => { document.querySelectorAll('.gc-seg button').forEach(x => x.classList.toggle('on', x === b)); st.view = b.dataset.v; if (st.view === 'week' && st.cur.getMonth() !== new Date().getMonth()) st.cur = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1); calSync(); });
            if (st.view === 'week') document.querySelectorAll('.gc-seg button').forEach(x => x.classList.toggle('on', x.dataset.v === 'week'));
            calSync();
        })();
    </script>
</body>

</html>
