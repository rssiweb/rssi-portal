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

// Which location this page shows.
//   Admin: ?site= (remembered), else their own office, else the first location with washrooms in use.
//   Everyone else (approvers too): always their deputed location (depb on their profile) – no switching.
$myOffice = (int)@pg_fetch_result(pg_query_params($con, "SELECT NULLIF(regexp_replace(COALESCE(depb::text, ''), '\\D', '', 'g'), '')::int FROM rssimyaccount_members WHERE associatenumber = $1", [$user_id]), 0, 0);
$site = null;
if (!$isAdmin) {
    $site = $myOffice ?: null;
} elseif (isset($_GET['site']) && isset($sites[(int)$_GET['site']])) {
    $site = (int)$_GET['site'];
    setcookie('fhm_site', (string)$site, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax']);
} elseif (isset($_COOKIE['fhm_site']) && isset($sites[(int)$_COOKIE['fhm_site']])) {
    $site = (int)$_COOKIE['fhm_site'];
} else {
    if ($myOffice && !empty($sites[$myOffice]['active'])) $site = $myOffice;
    else foreach ($sites as $sid => $si) if ($si['active']) { $site = $sid; break; }
    if ($site === null && $sites) $site = array_key_first($sites);
}
$siteName = $site === null ? '' : ($sites[$site]['name'] ?? $officeName[$site] ?? '');
$canSwitch = $isAdmin && count($sites) > 1;
$multiSite = count($sites) > 1;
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
    $q = array_intersect_key($_GET, array_flip(['tab', 'academic_year', 'w', 'month', 'page', 'st', 'site', 'cv', 'd', 'rf', 'rt']));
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
    $locs = array_values(array_filter(array_unique(array_map('intval', (array)($_POST['washroom'] ?? []))), fn($i) => isset($W[$i]) && $W[$i]['active'] && ($isAdmin || $W[$i]['loc'] === $site)));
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
        if (!$isAdmin) {   // approvers act only on records of their own location
            $ok = pg_fetch_all(pg_query_params($con, "SELECT id FROM washroom_cleaning WHERE id = ANY($1::int[]) AND washroom_id = ANY($2::int[])", [$pgArr($ids), $siteIdsArr])) ?: [];
            $ids = array_map('intval', array_column($ok, 'id'));
        }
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
if ($myLevel && $isAdmin) foreach (pg_fetch_all(pg_query_params($con, "SELECT COALESCE(hw.location_id, 0) AS loc, COUNT(*) AS n FROM washroom_cleaning wc JOIN hygiene_washrooms hw ON hw.id = wc.washroom_id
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
// This month: on how many days each washroom was cleaned (records not rejected), and the last day
$mDays = [];
foreach (pg_fetch_all(pg_query_params($con, "SELECT washroom_id, COUNT(DISTINCT cleaning_date) AS d, MAX(cleaning_date)::text AS last FROM washroom_cleaning
        WHERE cleaning_date BETWEEN $1 AND CURRENT_DATE AND current_status <> 'REJECTED' AND washroom_id = ANY($2::int[]) GROUP BY 1", [$m1, $siteIdsArr])) ?: [] as $r) $mDays[(int)$r['washroom_id']] = $r;
$mAny = (int)pg_fetch_result(pg_query_params($con, "SELECT COUNT(DISTINCT cleaning_date) FROM washroom_cleaning WHERE cleaning_date BETWEEN $1 AND CURRENT_DATE AND current_status <> 'REJECTED' AND washroom_id = ANY($2::int[])", [$m1, $siteIdsArr]), 0, 0);
$mLast = $mDays ? max(array_column($mDays, 'last')) : null;

$cleaners = [];
foreach (pg_fetch_all(pg_query($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE position = 'Housekeeping Attendant' AND COALESCE(filterstatus, 'Active') = 'Active' ORDER BY fullname")) ?: [] as $c) $cleaners[$c['associatenumber']] = $c['fullname'];
$lastCleaner = (string)@pg_fetch_result(pg_query_params($con, "SELECT cleaner_id FROM washroom_cleaning WHERE submitted_by = $1 ORDER BY id DESC LIMIT 1", [$user_id]), 0, 0);

$success_message = $_SESSION['success_message'] ?? null;
$error_message = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);
$openManage = !empty($_SESSION['fhm_open_manage']);
unset($_SESSION['fhm_open_manage']);
$url = fn(array $o) => 'facility-hygiene-monitoring.php?' . http_build_query(array_filter(array_merge(['tab' => $tab, 'academic_year' => $fy === $academic_year ? '' : $fy, 'w' => $fw ?: '', 'site' => $canSwitch ? $site : ''], $o), fn($v) => $v !== '' && $v !== null));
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
        .fh-form .modal-body { padding: 16px 18px; }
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

        /* Calendar – same layout as interview_slots.php */
        :root { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; }
        .cal { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; padding: 18px; align-items: start; }
        @media (max-width: 991px) { .cal { grid-template-columns: minmax(0, 1fr); } }
        .cal-side { display: flex; flex-direction: column; gap: 14px; }
        .cal-add { border-radius: 24px; padding: 10px 18px; font-weight: 600; box-shadow: 0 1px 3px rgba(60,64,67,.3); background: #fff; border: 0; display: inline-flex; align-items: center; gap: 8px; color: #3c4043; width: fit-content; }
        .cal-add:hover { box-shadow: 0 2px 6px rgba(60,64,67,.35); background: #f8fafd; }
        .cal-add i { color: var(--c-blue); font-size: 22px; line-height: 1; }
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
        .stat { display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; }
        .stat b { font-weight: 600; white-space: nowrap; }
        .stat-sub { font-size: 11.5px; color: var(--c-sub); margin: -2px 0 4px; }
        .lg { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; }
        .lg i { width: 12px; height: 12px; border-radius: 3px; display: inline-block; }
        .st-ok { background: #e6f4ea; border-left: 3px solid #1e8e3e; } .st-wait { background: #fef7e0; border-left: 3px solid #f9ab00; }
        .st-info { background: #e8f0fe; border-left: 3px solid #1a73e8; } .st-bad { background: #fce8e6; border-left: 3px solid #d93025; }
        .iss-mark { color: #b45309; width: 12px; text-align: center; }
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
        .hol-chip { font-size: 11px; border-radius: 4px; padding: 1px 6px; background: #fce8e6; color: #a50e0e; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: left; }
        /* status colours for a record */
        .k-ok { --bg: #e6f4ea; --bd: #1e8e3e; --fg: #0d652d; } .k-wait { --bg: #fef7e0; --bd: #f9ab00; --fg: #7a5600; }
        .k-info { --bg: #e8f0fe; --bd: #1a73e8; --fg: #174ea6; } .k-bad { --bg: #fce8e6; --bd: #d93025; --fg: #a50e0e; }
        /* day / week columns */
        .tg-head { display: grid; border-bottom: 1px solid var(--c-line); }
        .tg-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; }
        .tg-dh:first-child { border-left: 0; }
        .tg-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
        .tg-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
        .tg-dh:hover .n { background: #f1f3f4; }
        .tg-dh.today .w { color: var(--c-blue); }
        .tg-dh.today .n { background: var(--c-blue); color: #fff; }
        .tg-hol { padding: 2px 4px 4px; display: flex; flex-direction: column; gap: 2px; border-left: 1px solid var(--c-line); }
        .tg-hol:first-child { border-left: 0; }
        .wk { display: grid; min-height: 380px; }
        .wk-col { border-left: 1px solid var(--c-line); padding: 6px 4px; display: flex; flex-direction: column; gap: 4px; cursor: cell; min-width: 0; }
        .wk-col:first-child { border-left: 0; }
        .wk-col.future { background: #fafbfc; cursor: default; }
        .wk-col.holiday { background: #fff7f6; }
        .ev { border-radius: 6px; padding: 4px 6px; font-size: 11.5px; line-height: 1.3; cursor: pointer; background: var(--bg); border-left: 3px solid var(--bd); color: var(--fg); position: relative; transition: transform .08s, box-shadow .08s; }
        .ev:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); }
        .ev .t { font-weight: 600; }
        .ev .b { opacity: .85; overflow: hidden; text-overflow: ellipsis; }
        .ev .iss { position: absolute; top: 3px; right: 6px; font-weight: 800; color: #b45309; }
        .day-list { padding: 14px 16px; }
        .day-list .dm-rec { cursor: default; }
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
        .mg-ev::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: var(--bd); margin-right: 4px; vertical-align: 0; }
        .mg-ev:hover { background: #f1f3f4; }
        .mg-ev .iss { color: #b45309; font-weight: 800; margin-left: 3px; }
        .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
        .mg-more:hover { background: #f1f3f4; }
        /* date range (schedule) */
        .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
        .sc-day:last-child { border-bottom: 0; }
        .sc-date { cursor: pointer; }
        .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
        .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
        .sc-date.today .n { color: var(--c-blue); }
        .sc-list { display: flex; flex-direction: column; gap: 2px; }
        .sc-ev { display: flex; align-items: center; gap: 10px; padding: 5px 8px; border-radius: 6px; cursor: pointer; font-size: 13.5px; }
        .sc-ev:hover { background: #f1f3f4; }
        .sc-ev .dot { width: 9px; height: 9px; border-radius: 50%; background: var(--bd); flex: 0 0 auto; }
        .sc-ev .tm { width: 170px; flex: 0 0 auto; color: #3c4043; font-weight: 600; }
        .sc-ev .br { color: var(--c-sub); flex: 1; min-width: 0; }
        .sc-ev .pk { font-size: 12px; color: var(--fg); font-weight: 600; white-space: nowrap; }
        .cal-empty { text-align: center; color: var(--c-sub); padding: 60px 20px; }
        .cal-empty i { font-size: 36px; display: block; margin-bottom: 6px; color: #c4c8ce; }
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
                <?php if ($canSwitch): ?>
                    <form method="get" class="fh-site"><i class="bi bi-geo-alt"></i>
                        <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                        <select name="site" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Location">
                            <?php foreach ($sites as $si): ?><option value="<?= (int)$si['id'] ?>" <?= $si['id'] === $site ? 'selected' : '' ?>><?= $h($si['name']) ?> · <?= (int)$si['active'] ?> washroom<?= $si['active'] === 1 ? '' : 's' ?><?= !empty($otherWaiting[$si['id']]) ? ' · ' . $otherWaiting[$si['id']] . ' waiting for you' : '' ?></option><?php endforeach; ?>
                        </select>
                    </form>
                <?php elseif ($siteName): ?>
                    <span class="fh-sub"><i class="bi bi-geo-alt"></i> <?= $h($siteName) ?></span>
                <?php endif; ?>
                <?php if ($siteW): ?><button type="button" class="btn btn-primary btn-sm js-rec"><i class="bi bi-plus-lg"></i> Record a cleaning</button><?php endif; ?>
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
                <div class="fh-card rm-empty py-5 mb-3"><i class="bi bi-door-closed"></i><?= $isAdmin ? 'No washrooms are set up' . ($siteName ? ' for ' . $h($siteName) : '') . ' yet.' : ($site === null ? 'Your deputed location is not set on your profile, so there is nothing to record here.' : 'No washrooms are set up for your location' . ($siteName ? ' (' . $h($siteName) . ')' : '') . ' yet.') ?>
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
                    <div class="v"><?= $mAny ?> <small class="text-muted fw-normal" style="font-size:.9rem">day<?= $mAny === 1 ? '' : 's' ?> cleaned</small></div>
                    <?php if (!$mAny): ?>
                        <div class="n">No cleaning recorded yet this month</div>
                    <?php else: ?>
                        <div class="n"><?= implode(' · ', array_map(fn($w) => $h($short($w['name'])) . ' ' . (int)($mDays[$w['id']]['d'] ?? 0) . ' day' . ((int)($mDays[$w['id']]['d'] ?? 0) === 1 ? '' : 's'), array_values(array_filter($siteAll, fn($w) => $w['active'] || isset($mDays[$w['id']]))))) ?></div>
                        <div class="n">Last cleaned: <?= $h(date('D, d M', strtotime($mLast))) ?></div>
                    <?php endif; ?>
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

            <div class="fh-card">
                    <div class="fh-tabs">
                        <?php if ($myLevel): ?><a class="fh-tab <?= $tab === 'mine' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'mine', 'page' => '', 'st' => ''])) ?>"><i class="bi bi-person-check"></i> Waiting for me<span class="n"><?= count($mineRows) ?></span></a><?php endif; ?>
                        <a class="fh-tab <?= $tab === 'calendar' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'calendar'])) ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                        <a class="fh-tab <?= $tab === 'progress' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'progress'])) ?>">In approval<span class="n"><?= (int)($counts['progress'] ?? 0) ?></span></a>
                        <a class="fh-tab <?= $tab === 'done' ? 'on' : '' ?>" href="<?= $h($url(['tab' => 'done'])) ?>">Done<span class="n"><?= (int)($counts['done'] ?? 0) ?></span></a>
                    </div>

                    <?php if ($tab === 'calendar'): ?>
                        <div class="cal">
                            <aside class="cal-side">
                                <?php if ($siteW): ?><button type="button" class="cal-add js-rec"><i class="bi bi-plus-lg"></i> Record a cleaning</button><?php endif; ?>
                                <div>
                                    <div class="mini-top"><button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button><span id="miniTitle"></span><button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button></div>
                                    <div class="mini" id="mini"></div>
                                </div>
                                <div class="side-box">
                                    <h6>Washroom</h6>
                                    <select class="form-select form-select-sm" id="gcLoc">
                                        <option value="">All washrooms</option>
                                        <?php foreach ($siteAll as $w): ?><option value="<?= $w['id'] ?>"><?= $h($short($w['name'])) ?><?= $w['active'] ? '' : ' (not in use)' ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="side-box"><h6 id="sumTitle">This month</h6><div id="gcSum"></div></div>
                                <div class="side-box">
                                    <h6>Legend</h6>
                                    <div class="lg"><i class="st-ok"></i> Approved</div>
                                    <div class="lg"><i class="st-wait"></i> Waiting for approval</div>
                                    <div class="lg"><i class="st-info"></i> Waiting for final approval</div>
                                    <div class="lg"><i class="st-bad"></i> Rejected</div>
                                    <div class="lg"><b class="iss-mark">!</b> Issue noted</div>
                                    <div class="small text-muted mt-1">Click a record for details. Click an empty day to record a cleaning for it.</div>
                                </div>
                            </aside>
                            <div>
                                <div class="cal-bar">
                                    <button type="button" class="today" id="todayBtn">Today</button>
                                    <div class="cal-nav"><button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button><button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button></div>
                                    <div class="cal-title" id="title"></div>
                                    <div class="range" id="rangeBox"><input type="date" id="rFrom" aria-label="From"> <span>to</span> <input type="date" id="rTo" aria-label="To"></div>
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
                    <?php else:
                        $list = $tab === 'mine' ? $mineRows : ($tab === 'progress' ? $progRows : $doneRows);
                        $canAct = $tab === 'mine'; ?>
                        <form method="get" class="fh-bar">
                            <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                            <select name="academic_year" class="form-select form-select-sm" onchange="this.form.submit()"><?php foreach ($years as $y): ?><option <?= $fy === $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
                            <?php if ($canSwitch): ?><input type="hidden" name="site" value="<?= (int)$site ?>"><?php endif; ?>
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
        </section>
    </main>

    <!-- Record a cleaning -->
    <div class="modal fade" id="recModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" id="cleaningForm" autocomplete="off" class="fh-form">
                    <input type="hidden" name="submit_cleaning" value="1">
                    <div class="modal-header"><h5 class="modal-title"><i class="bi bi-plus-circle text-primary"></i> Record a cleaning<?= $multiSite && $siteName ? ' <small class="fh-sub fw-normal">· ' . $h($siteName) . '</small>' : '' ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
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
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="saveBtn"><i class="bi bi-check2"></i> Save</button></div>
                </form>
            </div>
        </div>
    </div>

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
                        <li class="mb-2"><b>Record</b> each cleaning with <b>Record a cleaning</b>: pick the washroom(s), who cleaned, and what was done. One record is made per washroom.</li>
                        <li class="mb-2"><b>Level 1</b> – an Assistant Teacher checks it and approves.</li>
                        <li class="mb-2"><b>Level 2</b> – the Offline Manager approves.</li>
                        <li class="mb-2"><b>Final</b> – Admin approves. A rejection at any level stops the record; it needs a comment.</li>
                    </ol>
                    <p class="fh-sub"><?= $isAdmin ? 'The page shows one location at a time' . ($canSwitch ? ' – switch at the top; your choice is remembered' : '') . '.' : 'You see and record the washrooms of your deputed location' . ($siteName ? ' (' . $h($siteName) . ')' : '') . '.' ?> Admin adds or changes washrooms with the <b>Washrooms</b> button.</p>
                    <div class="fh-sub">The calendar shows what was recorded on each day: green approved, yellow waiting, blue waiting for final approval, red rejected. Switch between Day, Week, Month or any date range.</div>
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
                    if (e.target.closest('.js-view')) return showDay(d.date, [d], null, false);
                });
                document.querySelectorAll('.js-bulk').forEach(b => b.addEventListener('click', () => {
                    const on = picks().filter(p => p.checked).map(p => +p.value);
                    if (on.length) act(on, b.dataset.a, on.length + ' records selected');
                }));
            }

            // ---------- Record a cleaning (pop-up) ----------
            const recModalEl = document.getElementById('recModal');
            const recModal = recModalEl ? new bootstrap.Modal(recModalEl) : null;
            const TODAY = <?= json_encode(date('Y-m-d')) ?>;
            const TODAY_DONE = <?= json_encode(array_values($todayDone)) ?>;
            function openRecord(date, ids) {
                if (!recModal) return;
                form.cleaning_date.value = date || TODAY;
                const pick = ids || LOCS.filter(l => !TODAY_DONE.includes(l));
                form.querySelectorAll('[name="washroom[]"]').forEach(c => c.checked = pick.includes(+c.value));
                wrHint();
                dayModal.hide();
                recModal.show();
            }
            document.querySelectorAll('.js-rec').forEach(b => b.addEventListener('click', () => openRecord(TODAY)));

            // ---------- Day / record details ----------
            const recHtml = r => `<div class="dm-rec"><div class="d-flex justify-content-between gap-2 flex-wrap"><div><b>${esc(r.short)}</b> <span class="fh-sub">cleaned by ${esc(r.cleaner)} · entered by ${esc(r.by)}</span></div>${pill(r.status)}</div>
                <div class="mt-1"><span class="fh-task ${r.c ? '' : 'off'}">Cleaned</span><span class="fh-task ${r.s ? '' : 'off'}">Sanitized</span><span class="fh-task ${r.r ? '' : 'off'}">Restocked</span></div>
                ${r.issue ? `<div class="fh-issue mt-1"><i class="bi bi-exclamation-triangle"></i> ${esc(r.issue)}</div>` : ''}
                <div class="tl">${r.steps.map(s => `<div class="${s.st === 'APPROVED' ? 'ok' : s.st === 'REJECTED' ? 'bad' : ''}"><b>${esc(s.n)}</b><br>${s.by ? esc(s.by) + (s.on ? '<br>' + esc(s.on) : '') : '<span class="fh-sub">waiting</span>'}${s.c && s.c !== 'Approved' ? '<br><i>“' + esc(s.c) + '”</i>' : ''}</div>`).join('')}</div>
                ${LEVEL && canAct(r) ? `<div class="d-flex justify-content-end gap-2 mt-2"><button class="btn btn-sm btn-outline-danger" data-act="reject" data-id="${r.id}">Reject</button><button class="btn btn-sm btn-success" data-act="approve" data-id="${r.id}"><i class="bi bi-check-lg"></i> Approve</button></div>` : ''}</div>`;
            const FROM = { level1: 'SUBMITTED', level2: 'LEVEL1_APPROVED', level3: 'LEVEL2_APPROVED' };
            const canAct = r => r.status === FROM[LEVEL] && !r.steps[{ level1: 0, level2: 1, level3: 2 }[LEVEL]].by;
            // washrooms in use on that day that have no (non-rejected) record yet
            const missingOn = (date, recs) => LOCS.filter(l => date >= FROM_DAY[l] && !recs.some(r => r.wid === l && r.status !== 'REJECTED'));
            // fromCalendar: only then is "Record for this day" offered (today or earlier, and something still to record)
            function showDay(date, recs, holiday, fromCalendar) {
                const d = new Date(date + 'T00:00:00');
                document.getElementById('dayTitle').textContent = d.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
                const missing = missingOn(date, recs);
                let html = holiday ? `<div class="alert alert-light py-2"><i class="bi bi-calendar-heart"></i> ${esc(holiday)}</div>` : '';
                html += recs.length ? recs.map(recHtml).join('') : '<div class="rm-empty py-4"><i class="bi bi-calendar"></i>Nothing recorded on this day.</div>';
                document.getElementById('dayBody').innerHTML = html;
                const canAdd = fromCalendar && recModal && date <= TODAY && missing.length;
                document.getElementById('dayFoot').innerHTML = '<button class="btn btn-light" data-bs-dismiss="modal">Close</button>' + (canAdd ? '<button class="btn btn-primary" id="addForDay"><i class="bi bi-plus-lg"></i> Record for this day</button>' : '');
                document.getElementById('dayBody').querySelectorAll('[data-act]').forEach(b => b.onclick = () => { const r = recs.find(x => x.id === +b.dataset.id); act([r.id], b.dataset.act, `${esc(r.short)} · ${esc(r.date_label)} · cleaned by ${esc(r.cleaner)}`); });
                const add = document.getElementById('addForDay');
                if (add) add.onclick = () => openRecord(date, missing);
                dayModal.show();
            }

            // ---------- Calendar (same layout as interview_slots.php) ----------
            const view = document.getElementById('view');
            if (!view) return;
            const $ = id => document.getElementById(id);
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const pad = n => String(n).padStart(2, '0');
            const iso = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
            const parse = k => new Date(k + 'T00:00:00');
            const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
            const weekStart = d => addDays(new Date(d.getFullYear(), d.getMonth(), d.getDate()), -d.getDay());
            const kind = s => ({ FINAL_APPROVED: 'k-ok', REJECTED: 'k-bad', LEVEL2_APPROVED: 'k-info' }[s] || 'k-wait');
            const tasks = r => [r.c && 'Cleaned', r.s && 'Sanitized', r.r && 'Restocked'].filter(Boolean).join(' · ');
            const tip = r => `${SHORT(r.loc)} – ${(STAT[r.status] || [r.status])[0]}${tasks(r) ? ' – ' + tasks(r) : ''}${r.issue ? ' – ' + r.issue : ''}`;

            const st = { view: 'month', cur: new Date(), from: null, to: null, loc: '', data: {}, hol: {}, mini: null };
            try {
                const p = new URLSearchParams(location.search);
                if (['day', 'week', 'month', 'range'].includes(p.get('cv'))) st.view = p.get('cv');
                if (/^\d{4}-\d{2}-\d{2}$/.test(p.get('d') || '')) st.cur = parse(p.get('d'));
                else if (/^\d{4}-\d{2}$/.test(p.get('month') || '')) st.cur = parse(p.get('month') + '-01');
                if (/^\d{4}-\d{2}-\d{2}$/.test(p.get('rf') || '') && /^\d{4}-\d{2}-\d{2}$/.test(p.get('rt') || '')) { st.from = parse(p.get('rf')); st.to = parse(p.get('rt')); }
            } catch (e) {}
            if (!st.from) { st.from = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1); st.to = parse(TODAY) < addDays(st.from, 31) && parse(TODAY) >= st.from ? parse(TODAY) : new Date(st.cur.getFullYear(), st.cur.getMonth() + 1, 0); }
            st.mini = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1);

            // data: one request per month (each also carries a week either side)
            const cache = {};
            const load = ym => cache[ym] ? Promise.resolve(cache[ym]) : fetch('facility-hygiene-monitoring.php?ajax=month&ym=' + ym + (SITE !== null ? '&site=' + SITE : '')).then(r => r.json()).then(d => (cache[ym] = d));
            const monthsBetween = (a, b) => { const out = []; let x = new Date(a.getFullYear(), a.getMonth(), 1); while (x <= b) { out.push(iso(x).slice(0, 7)); x = new Date(x.getFullYear(), x.getMonth() + 1, 1); } return out; };
            function span() {
                if (st.view === 'day') return [st.cur, st.cur];
                if (st.view === 'week') { const s = weekStart(st.cur); return [s, addDays(s, 6)]; }
                if (st.view === 'range') return [st.from, st.to];
                const f = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1), s = addDays(f, -f.getDay());
                const last = new Date(st.cur.getFullYear(), st.cur.getMonth() + 1, 0);
                return [s, addDays(s, Math.ceil((f.getDay() + last.getDate()) / 7) * 7 - 1)];
            }
            const recsOn = k => (st.data[k] || []).filter(r => !st.loc || r.wid === st.loc);
            function refresh() {
                const [a, b] = span();
                const need = new Set([...monthsBetween(a, b), iso(st.mini).slice(0, 7)]);
                $('calMain').classList.add('busy');
                Promise.all([...need].map(load)).then(all => {
                    all.forEach(d => {
                        d.records.forEach(r => { const l = (st.data[r.date] = st.data[r.date] || []); if (!l.some(x => x.id === r.id)) l.push(r); });
                        d.holidays.forEach(h => st.hol[h.d] = h.n || 'Holiday');
                    });
                    $('calMain').classList.remove('busy');
                    draw();
                    const u = new URL(location.href);
                    u.searchParams.set('tab', 'calendar'); u.searchParams.set('cv', st.view); u.searchParams.set('d', iso(st.cur)); u.searchParams.delete('month');
                    if (st.view === 'range') { u.searchParams.set('rf', iso(st.from)); u.searchParams.set('rt', iso(st.to)); } else { u.searchParams.delete('rf'); u.searchParams.delete('rt'); }
                    history.replaceState(null, '', u);
                }).catch(() => { $('calMain').classList.remove('busy'); view.innerHTML = '<div class="cal-empty"><i class="bi bi-wifi-off"></i>Could not load the calendar.</div>'; });
            }

            function draw() {
                document.querySelectorAll('.seg button').forEach(b => b.classList.toggle('on', b.dataset.view === st.view));
                $('rangeBox').classList.toggle('on', st.view === 'range');
                $('rFrom').value = iso(st.from); $('rTo').value = iso(st.to);
                const fmt = (d, o) => d.toLocaleDateString('en-GB', o);
                if (st.view === 'day') { $('title').textContent = fmt(st.cur, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }); drawDay(); }
                else if (st.view === 'week') { const s = weekStart(st.cur), e = addDays(s, 6); $('title').textContent = (s.getMonth() === e.getMonth() ? s.getDate() : fmt(s, { day: 'numeric', month: 'short' })) + ' – ' + fmt(e, { day: 'numeric', month: 'short', year: 'numeric' }); drawWeek(); }
                else if (st.view === 'range') { $('title').textContent = fmt(st.from, { day: 'numeric', month: 'short' }) + ' – ' + fmt(st.to, { day: 'numeric', month: 'short', year: 'numeric' }); drawRange(); }
                else { $('title').textContent = fmt(st.cur, { month: 'long', year: 'numeric' }); drawMonth(); }
                drawMini(); summary();
            }
            const holChip = k => st.hol[k] ? `<div class="hol-chip" title="${esc(st.hol[k])}">${esc(st.hol[k])}</div>` : '';
            const evCard = r => `<div class="ev ${kind(r.status)}" data-rec="${r.id}" data-day="${r.date}" title="${esc(tip(r))}">${r.issue ? '<span class="iss">!</span>' : ''}<div class="t">${esc(SHORT(r.loc))}</div><div class="b">${esc(tasks(r) || '—')}</div><div class="b">${esc(r.cleaner)}</div></div>`;

            function drawMonth() {
                const y = st.cur.getFullYear(), m = st.cur.getMonth(), [s, e] = span();
                let html = '<div class="mg-head">' + WD.map(w => `<div>${w}</div>`).join('') + '</div><div class="mg">';
                for (let d = new Date(s); d <= e; d = addDays(d, 1)) {
                    const k = iso(d), rs = recsOn(k), more = rs.length > 3 ? rs.length - 2 : 0;
                    html += `<div class="mg-cell ${d.getMonth() !== m ? 'out' : ''} ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="dn">${d.getDate()}</div>${holChip(k)}`
                        + (more ? rs.slice(0, 2) : rs).map(r => `<div class="mg-ev ${kind(r.status)}" data-rec="${r.id}" data-day="${k}" title="${esc(tip(r))}">${esc(TINY(r.loc))}${r.issue ? '<span class="iss">!</span>' : ''}</div>`).join('')
                        + (more ? `<div class="mg-more" data-day="${k}">${more} more</div>` : '') + '</div>';
                }
                view.innerHTML = html + '</div>';
            }
            function drawCols(days) {
                const cols = `repeat(${days.length}, minmax(0, 1fr))`;
                let html = `<div class="tg-head" style="grid-template-columns:${cols}">` + days.map(d => { const k = iso(d); return `<div class="tg-dh ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="w">${WD[d.getDay()]}</div><div class="n">${d.getDate()}</div></div>`; }).join('') + '</div>';
                if (days.some(d => st.hol[iso(d)])) html += `<div class="tg-head" style="grid-template-columns:${cols}">` + days.map(d => `<div class="tg-hol">${holChip(iso(d))}</div>`).join('') + '</div>';
                html += `<div class="wk" style="grid-template-columns:${cols}">` + days.map(d => { const k = iso(d), rs = recsOn(k);
                    return `<div class="wk-col ${k > TODAY ? 'future' : ''} ${st.hol[k] ? 'holiday' : ''}" data-day="${k}">${rs.map(evCard).join('')}</div>`; }).join('') + '</div>';
                return html;
            }
            function drawWeek() { const s = weekStart(st.cur); view.innerHTML = drawCols([0, 1, 2, 3, 4, 5, 6].map(i => addDays(s, i))); }
            function drawDay() {
                const k = iso(st.cur), rs = recsOn(k), missing = missingOn(k, st.data[k] || []);
                const add = recModal && k <= TODAY && missing.length ? `<div class="text-end mb-2"><button type="button" class="btn btn-sm btn-primary" data-add="${k}"><i class="bi bi-plus-lg"></i> Record for this day</button></div>` : '';
                view.innerHTML = `<div class="day-list">${st.hol[k] ? `<div class="alert alert-light py-2"><i class="bi bi-calendar-heart"></i> ${esc(st.hol[k])}</div>` : ''}${add}`
                    + (rs.length ? rs.map(recHtml).join('') : '<div class="cal-empty"><i class="bi bi-calendar"></i>Nothing recorded on this day.</div>') + '</div>';
                view.querySelectorAll('[data-act]').forEach(b => b.onclick = () => { const r = rs.find(x => x.id === +b.dataset.id); act([r.id], b.dataset.act, `${esc(r.short)} · ${esc(r.date_label)} · cleaned by ${esc(r.cleaner)}`); });
            }
            function drawRange() {
                let html = '';
                for (let d = new Date(st.from); d <= st.to; d = addDays(d, 1)) {
                    const k = iso(d), rs = recsOn(k);
                    if (!rs.length && !st.hol[k]) continue;
                    html += `<div class="sc-day"><div class="sc-date ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="n">${d.getDate()}</div><div class="w">${d.toLocaleDateString('en-GB', { weekday: 'short', month: 'short' })}</div></div><div class="sc-list">${st.hol[k] ? holChip(k) : ''}`
                        + rs.map(r => `<div class="sc-ev ${kind(r.status)}" data-rec="${r.id}" data-day="${k}"><span class="dot"></span><span class="tm">${esc(SHORT(r.loc))}</span><span class="br">${esc(tasks(r) || '—')} · ${esc(r.cleaner)}${r.issue ? ' · <span style="color:#b45309">' + esc(r.issue) + '</span>' : ''}</span><span class="pk">${esc((STAT[r.status] || [r.status])[0])}</span></div>`).join('') + '</div></div>';
                }
                view.innerHTML = html || '<div class="cal-empty"><i class="bi bi-calendar4"></i>Nothing recorded between these dates.</div>';
            }
            function drawMini() {
                const y = st.mini.getFullYear(), m = st.mini.getMonth(), f = new Date(y, m, 1), s = addDays(f, -f.getDay());
                $('miniTitle').textContent = st.mini.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
                const [a, b] = st.view === 'month' ? [new Date(st.cur.getFullYear(), st.cur.getMonth(), 1), new Date(st.cur.getFullYear(), st.cur.getMonth() + 1, 0)] : span();
                let html = WD.map(w => `<div class="dh">${w[0]}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = addDays(s, i), k = iso(d), has = recsOn(k).some(r => r.status !== 'REJECTED');
                    const cls = [d.getMonth() !== m && 'out', k === TODAY && 'today', st.view !== 'month' && st.view !== 'day' && d >= a && d <= b && k !== TODAY && 'inrange', st.view === 'day' && k === iso(st.cur) && 'sel', st.hol[k] && !has && 'hol'].filter(Boolean).join(' ');
                    html += `<button type="button" class="${cls}" data-mini="${k}">${d.getDate()}${has || st.hol[k] ? '<span class="d"></span>' : ''}</button>`;
                }
                $('mini').innerHTML = html;
            }
            // side panel: what was done in the month shown (or the date range)
            function summary() {
                let a, b, label;
                if (st.view === 'range') { a = st.from; b = st.to; label = 'These dates'; }
                else { a = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1); b = new Date(st.cur.getFullYear(), st.cur.getMonth() + 1, 0); label = a.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }); }
                $('sumTitle').textContent = label;
                const ids = st.loc ? [st.loc] : [...new Set([...LOCS, ...Object.values(st.data).flat().filter(r => WNAME[r.wid] !== undefined).map(r => r.wid)])];
                const anyDays = new Set(); let html = '';
                ids.forEach(l => {
                    const days = new Set(); let wait = 0, iss = 0, last = '';
                    for (let d = new Date(a); d <= b; d = addDays(d, 1)) {
                        const k = iso(d), rs = (st.data[k] || []).filter(r => r.wid === l && r.status !== 'REJECTED');
                        if (rs.length) { days.add(k); anyDays.add(k); last = k; }
                        wait += rs.filter(r => r.status !== 'FINAL_APPROVED').length; iss += rs.filter(r => r.issue).length;
                    }
                    if (!days.size && !LOCS.includes(l)) return;
                    html += `<div class="stat"><span>${esc(SHORT(l))}</span><b>${days.size} day${days.size === 1 ? '' : 's'}</b></div>`
                        + `<div class="stat-sub">${days.size ? 'Last ' + parse(last).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) : 'Nothing recorded'}${wait ? ' · ' + wait + ' waiting' : ''}${iss ? ' · ' + iss + ' issue' + (iss === 1 ? '' : 's') : ''}</div>`;
                });
                $('gcSum').innerHTML = (ids.length > 1 ? `<div class="stat"><span>Any washroom</span><b>${anyDays.size} day${anyDays.size === 1 ? '' : 's'}</b></div>` : '') + (html || '<div class="text-muted">Nothing recorded.</div>');
            }

            // clicks
            view.addEventListener('click', e => {
                const add = e.target.closest('[data-add]'); if (add) return openRecord(add.dataset.add, missingOn(add.dataset.add, st.data[add.dataset.add] || []));
                if (e.target.closest('[data-act]')) return;
                const rec = e.target.closest('[data-rec]'), day = e.target.closest('[data-day]');
                if (!day) return;
                const k = day.dataset.day, all = st.data[k] || [];
                if (rec) return showDay(k, recsOn(k), st.hol[k], true);
                if (day.classList.contains('tg-dh') || day.classList.contains('sc-date')) { st.cur = parse(k); st.view = 'day'; return refresh(); }
                if (day.classList.contains('mg-more') || recsOn(k).length) return showDay(k, recsOn(k), st.hol[k], true);
                if (k <= TODAY && recModal && missingOn(k, all).length) return openRecord(k, missingOn(k, all));
                showDay(k, [], st.hol[k], true);
            });
            const step = n => {
                if (st.view === 'day') st.cur = addDays(st.cur, n);
                else if (st.view === 'week') st.cur = addDays(st.cur, 7 * n);
                else if (st.view === 'range') { const len = Math.round((st.to - st.from) / 864e5) + 1; st.from = addDays(st.from, len * n); st.to = addDays(st.to, len * n); st.cur = new Date(st.from); }
                else st.cur = new Date(st.cur.getFullYear(), st.cur.getMonth() + n, 1);
                st.mini = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1);
                refresh();
            };
            $('prevBtn').onclick = () => step(-1);
            $('nextBtn').onclick = () => step(1);
            $('todayBtn').onclick = () => { st.cur = parse(TODAY); if (st.view === 'range') { const len = Math.round((st.to - st.from) / 864e5); st.to = parse(TODAY); st.from = addDays(st.to, -len); } st.mini = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1); refresh(); };
            document.querySelectorAll('.seg button').forEach(b => b.onclick = () => { st.view = b.dataset.view; if (st.view === 'range') { st.from = new Date(st.cur.getFullYear(), st.cur.getMonth(), 1); st.to = new Date(st.cur.getFullYear(), st.cur.getMonth() + 1, 0); } refresh(); });
            const setRange = () => {
                let f = $('rFrom').value, t = $('rTo').value;
                if (!f || !t) return;
                if (f > t) [f, t] = [t, f];
                if ((parse(t) - parse(f)) / 864e5 > 366) { alert('Please choose up to one year.'); return draw(); }
                st.from = parse(f); st.to = parse(t); st.cur = new Date(st.from); st.mini = new Date(st.from.getFullYear(), st.from.getMonth(), 1); refresh();
            };
            $('rFrom').onchange = setRange; $('rTo').onchange = setRange;
            $('miniPrev').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() - 1, 1); refresh(); };
            $('miniNext').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() + 1, 1); refresh(); };
            $('mini').addEventListener('click', e => {
                const b = e.target.closest('[data-mini]'); if (!b) return;
                const d = parse(b.dataset.mini);
                if (st.view === 'range') { const len = Math.round((st.to - st.from) / 864e5); st.from = d; st.to = addDays(d, len); }
                st.cur = d; st.mini = new Date(d.getFullYear(), d.getMonth(), 1); refresh();
            });
            $('gcLoc').onchange = e => { st.loc = e.target.value ? +e.target.value : ''; draw(); };
            refresh();
        })();
    </script>
</body>

</html>
