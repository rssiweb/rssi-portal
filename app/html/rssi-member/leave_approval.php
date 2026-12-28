<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
require_once __DIR__ . "/../../util/leave_balance.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

/*
 * Leave Approval
 * Admin reviews every leave; a supervisor reviews the leaves of people who report to them. Nobody reviews their own leave.
 * List view: waiting requests first, approve / reject one by one or several at once, with the applicant's balance and
 * who else is off on those days. Calendar view: unchanged (get_calendar_leaves.php).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$is_admin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;

// Supervisor = someone has this person as their supervisor
$teamIds = [];
$tr = pg_query_params($con, "SELECT associatenumber FROM rssimyaccount_members WHERE supervisor = $1", [$me]);
foreach (pg_fetch_all($tr) ?: [] as $t) $teamIds[] = $t['associatenumber'];
$is_supervisor = count($teamIds) > 0;

if (!$is_admin && !$is_supervisor) {
    header("Location: access_denied.php");
    exit;
}

validation();

$academic_year = lv_current_year();
$now = date('Y-m-d H:i:s');
$pgArr = fn(array $a) => '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$v) . '"', $a)) . '}';

// Which leaves this reviewer may see / act on
$scopeSql = function (array &$p) use ($is_admin, $teamIds, $me, $pgArr) {
    $p[] = $me;
    $w = "l.applicantid <> $" . count($p);
    if (!$is_admin) { $p[] = $pgArr($teamIds); $w .= " AND l.applicantid = ANY($" . count($p) . "::text[])"; }
    return $w;
};

// ---------- Details for one leave (balance, others away the same days) ----------
if (($_GET['ajax'] ?? '') === 'detail') {
    header('Content-Type: application/json');
    $p = [(string)($_GET['id'] ?? '')];
    $w = $scopeSql($p);
    $l = pg_fetch_assoc(pg_query_params($con, "SELECT l.leaveid, l.applicantid, l.fromdate, l.todate, l.lyear, f.supervisor, f.depb
                                              FROM leavedb_leavedb l LEFT JOIN rssimyaccount_members f ON f.associatenumber = l.applicantid
                                              WHERE l.leaveid = $1 AND $w", $p));
    if (!$l) { echo json_encode(['ok' => false]); exit; }
    $bal = lv_balance($con, $l['applicantid'], $l['lyear'] ?: $academic_year);
    // Others away on any of those days: same team (supervisor's view) or same supervisor / location (Admin)
    $q = [$l['fromdate'], $l['todate'], $l['applicantid']];
    $peer = '';
    if (!$is_admin) { $q[] = $pgArr($teamIds); $peer = " AND l.applicantid = ANY($4::text[])"; }
    elseif (!empty($l['supervisor'])) { $q[] = $l['supervisor']; $peer = " AND f.supervisor = $4"; }
    elseif (!empty($l['depb'])) { $q[] = $l['depb']; $peer = " AND f.depb = $4"; }
    $others = pg_fetch_all(pg_query_params($con, "SELECT l.applicantid, COALESCE(f.fullname, s.studentname) AS name, l.fromdate, l.todate, l.status, l.typeofleave
                                                  FROM leavedb_leavedb l
                                                  LEFT JOIN rssimyaccount_members f ON f.associatenumber = l.applicantid
                                                  LEFT JOIN rssimyprofile_student s ON s.student_id = l.applicantid
                                                  WHERE l.fromdate <= $2 AND l.todate >= $1 AND l.applicantid <> $3 AND COALESCE(l.status, 'Pending') <> 'Rejected' $peer
                                                  ORDER BY l.fromdate LIMIT 12", $q)) ?: [];
    // Earlier leaves this year
    $hist = pg_fetch_assoc(pg_query_params($con, "SELECT COUNT(*) n, COALESCE(SUM(days) FILTER (WHERE status = 'Approved'), 0) appr, COUNT(*) FILTER (WHERE status = 'Rejected') rej
                                                 FROM leavedb_leavedb WHERE applicantid = $1 AND lyear = $2 AND leaveid <> $3", [$l['applicantid'], $l['lyear'], $l['leaveid']])) ?: [];
    echo json_encode([
        'ok' => true,
        'balance' => ['sl' => lv_num($bal['sl']), 'sl_credit' => lv_num($bal['sl_credit']), 'cl' => lv_num($bal['cl']), 'cl_credit' => lv_num($bal['cl_credit'])],
        'others' => array_map(fn($o) => ['name' => $o['name'] ?: $o['applicantid'], 'id' => $o['applicantid'], 'when' => lv_range($o['fromdate'], $o['todate']), 'status' => $o['status'] ?: 'Pending', 'type' => $o['typeofleave']], $others),
        'history' => ['n' => (int)($hist['n'] ?? 0), 'approved_days' => lv_num($hist['appr'] ?? 0), 'rejected' => (int)($hist['rej'] ?? 0)],
    ]);
    exit;
}

// ---------- Review (one or many) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'bulkapproval') {
    $ids = array_values(array_filter(array_map('strval', (array)($_POST['leave_ids'] ?? [])), fn($v) => $v !== ''));
    $status = in_array($_POST['bulk_status'] ?? '', ['Approved', 'Under review', 'Rejected'], true) ? $_POST['bulk_status'] : '';
    $comment = trim((string)($_POST['bulk_comment'] ?? ''));
    $back = $_POST['back'] ?? 'leave_approval.php';
    if (!preg_match('/^leave_approval\.php(\?[^\s]*)?$/', $back)) $back = 'leave_approval.php';
    if (!$ids || $status === '') {
        $_SESSION['flash_message'] = !$ids ? 'Please select at least one leave request.' : 'Please choose Approve, Under review or Reject.';
        $_SESSION['flash_message_type'] = 'danger';
        header('Location: ' . $back);
        exit;
    }
    if ($status === 'Rejected' && $comment === '') {
        $_SESSION['flash_message'] = 'Please add a remark when rejecting, so the applicant knows why.';
        $_SESSION['flash_message_type'] = 'danger';
        header('Location: ' . $back);
        exit;
    }
    $done = 0; $skipped = 0;
    foreach ($ids as $leave_id) {
        $p = [$leave_id];
        $w = $scopeSql($p);
        $leave = pg_fetch_assoc(pg_query_params($con, "SELECT l.* FROM leavedb_leavedb l WHERE l.leaveid = $1 AND $w", $p));
        if (!$leave) { $skipped++; continue; }
        $ok = pg_query_params($con, "UPDATE leavedb_leavedb SET status = $1, comment = $2, reviewer_id = $3, reviewed_on = $4 WHERE leaveid = $5",
            [$status, $comment, $me, $now, $leave_id]);
        if (!$ok) { $skipped++; continue; }
        $done++;
        // Tell the applicant
        $a = pg_fetch_assoc(pg_query_params($con, "SELECT fullname, email FROM rssimyaccount_members WHERE associatenumber = $1", [$leave['applicantid']])) ?: [];
        $s = pg_fetch_assoc(pg_query_params($con, "SELECT studentname, emailaddress FROM rssimyprofile_student WHERE student_id = $1", [$leave['applicantid']])) ?: [];
        $emails = implode(',', array_filter([$a['email'] ?? '', $s['emailaddress'] ?? '']));
        if ($emails !== '') {
            $days = round((strtotime($leave['todate']) - strtotime($leave['fromdate'])) / 86400 + 1);
            if ((int)$leave['halfday'] === 1) $days = $days / 2;
            @sendEmail("leaveconf", [
                "leaveid" => $leave_id, "applicantid" => $leave['applicantid'], "applicantname" => trim(($a['fullname'] ?? '') . ' ' . ($s['studentname'] ?? '')),
                "fromdate" => date("d/m/Y", strtotime($leave['fromdate'])), "todate" => date("d/m/Y", strtotime($leave['todate'])),
                "typeofleave" => $leave['typeofleave'], "status" => $status, "comment" => htmlspecialchars($comment, ENT_QUOTES, 'UTF-8'),
                "reviewer" => $fullname, "now" => $now, "day" => $days,
            ], $emails);
        }
    }
    $_SESSION['flash_message'] = $done ? ($done === 1 ? 'Leave ' . ($status === 'Under review' ? 'marked under review' : strtolower($status)) . '.' : "$done leave requests marked " . strtolower($status) . '.') . ($skipped ? " $skipped could not be changed." : '') : 'No leave was changed.';
    $_SESSION['flash_message_type'] = $done ? 'success' : 'warning';
    header('Location: ' . $back);
    exit;
}

$message = $_SESSION['flash_message'] ?? '';
$message_type = $_SESSION['flash_message_type'] ?? '';
unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);

// ---------- List filters (GET, so a view can be shared or bookmarked) ----------
$years = lv_year_options(5);
$tab = in_array($_GET['tab'] ?? '', ['waiting', 'Approved', 'Rejected', 'all'], true) ? $_GET['tab'] : 'waiting';
$lyear = in_array($_GET['lyear'] ?? '', $years, true) ? $_GET['lyear'] : $academic_year;
$types = ['Sick Leave', 'Casual Leave', 'Leave Without Pay', 'Adjustment Leave'];
$type_filter = in_array($_GET['type'] ?? '', $types, true) ? $_GET['type'] : '';
$q = trim((string)($_GET['q'] ?? ''));
$date_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$date_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '';

$p = [];
$w = [$scopeSql($p)];
$base = $w; $baseP = $p;      // for the tab counts
$add = function ($sql, ...$vals) use (&$w, &$p) {
    foreach ($vals as $v) { $p[] = $v; $i = strpos($sql, '?'); if ($i !== false) $sql = substr_replace($sql, '$' . count($p), $i, 1); }
    $w[] = $sql;
};
if ($q !== '') $add("(l.leaveid ILIKE ? OR l.applicantid ILIKE ? OR COALESCE(f.fullname, s.studentname) ILIKE ?)", "%$q%", "%$q%", "%$q%");
if ($type_filter) $add("l.typeofleave = ?", $type_filter);
if ($date_from) $add("l.todate >= ?", $date_from);
if ($date_to) $add("l.fromdate <= ?", $date_to);
$filterW = $w; $filterP = $p;
if ($tab === 'waiting') $w[] = "COALESCE(l.status, 'Pending') IN ('Pending', 'Under review')";
else {
    $add("l.lyear = ?", $lyear);
    if ($tab !== 'all') $add("l.status = ?", $tab);
}

$sql = "SELECT l.*, TO_CHAR(l.fromdate, 'YYYY-MM-DD') AS fromdate_formatted, TO_CHAR(l.todate, 'YYYY-MM-DD') AS todate_formatted,
               REPLACE(l.doc, 'view', 'preview') AS docp, COALESCE(f.fullname, s.studentname) AS applicant_name,
               CASE WHEN f.associatenumber IS NOT NULL THEN COALESCE(f.position, f.engagement) ELSE 'Student' || COALESCE(' · ' || s.class, '') END AS applicant_role,
               f.filterstatus, r.fullname AS reviewer_name
        FROM leavedb_leavedb l
        LEFT JOIN rssimyaccount_members f ON l.applicantid = f.associatenumber
        LEFT JOIN rssimyprofile_student s ON l.applicantid = s.student_id
        LEFT JOIN rssimyaccount_members r ON l.reviewer_id = r.associatenumber
        WHERE " . implode(' AND ', $w) . "
        ORDER BY " . ($tab === 'waiting' ? "l.fromdate ASC, l.timestamp ASC" : "l.timestamp DESC") . " LIMIT 500";
$res = pg_query_params($con, $sql, $p);
$resultArr = $res ? (pg_fetch_all($res) ?: []) : [];

// Counts (search / type / dates applied; year applies to the non-waiting tabs)
$cp = $filterP;
$cp[] = $lyear;
$yi = count($cp);
$counts = pg_fetch_assoc(pg_query_params($con, str_replace('{Y}', '$' . $yi, "SELECT
        COUNT(*) FILTER (WHERE COALESCE(l.status, 'Pending') IN ('Pending', 'Under review')) AS waiting,
        COUNT(*) FILTER (WHERE COALESCE(l.status, 'Pending') IN ('Pending', 'Under review') AND l.fromdate <= CURRENT_DATE) AS late,
        COUNT(*) FILTER (WHERE COALESCE(l.status, 'Pending') IN ('Pending', 'Under review') AND l.fromdate BETWEEN CURRENT_DATE + 1 AND CURRENT_DATE + 7) AS soon,
        COUNT(*) FILTER (WHERE l.status = 'Approved' AND l.lyear = {Y}) AS approved,
        COUNT(*) FILTER (WHERE l.status = 'Rejected' AND l.lyear = {Y}) AS rejected,
        COUNT(*) FILTER (WHERE l.lyear = {Y}) AS all_n,
        COUNT(DISTINCT l.applicantid) FILTER (WHERE l.status = 'Approved' AND CURRENT_DATE BETWEEN l.fromdate AND l.todate) AS away_today
    FROM leavedb_leavedb l
    LEFT JOIN rssimyaccount_members f ON l.applicantid = f.associatenumber
    LEFT JOIN rssimyprofile_student s ON l.applicantid = s.student_id
    WHERE " . implode(' AND ', $filterW)), $cp)) ?: [];

$selfUrl = function (array $over = []) {
    $qs = array_merge(array_intersect_key($_GET, array_flip(['tab', 'lyear', 'type', 'q', 'from', 'to'])), $over);
    $qs = array_filter($qs, fn($v) => $v !== '' && $v !== null);
    return 'leave_approval.php' . ($qs ? '?' . http_build_query($qs) : '');
};
$filtered = $q !== '' || $type_filter || $date_from || $date_to || $lyear !== $academic_year;
$initials = function ($n) { $p = preg_split('/\s+/', trim((string)$n)); return strtoupper(mb_substr($p[0] ?? '', 0, 1) . mb_substr(count($p) > 1 ? end($p) : '', 0, 1)); };
$when = function ($from, $to) {
    $t = strtotime(date('Y-m-d'));
    $a = strtotime($from); $b = strtotime($to);
    if ($b < $t) return ['past', 'already over'];
    if ($a <= $t) return ['now', 'on leave now'];
    $d = (int)round(($a - $t) / 86400);
    return [$d <= 3 ? 'soon' : '', $d === 1 ? 'starts tomorrow' : "starts in $d days"];
};
?>
<!doctype html>
<html lang="en">

<head>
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
        .la-top { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .la-seg { display: inline-flex; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 3px; }
        .la-seg label { padding: 6px 14px; border-radius: 8px; font-weight: 600; font-size: .86rem; color: #4b5563; cursor: pointer; margin: 0; }
        .la-seg input { display: none; }
        .la-seg input:checked + label { background: var(--rm-brand); color: #fff; }
        .la-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .la-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 12px 14px; border-bottom: 1px solid var(--rm-line); }
        .la-tabs { display: flex; gap: 4px; flex-wrap: wrap; }
        .la-tab { border-radius: 8px; padding: 6px 12px; font-size: .86rem; font-weight: 600; color: #4b5563; text-decoration: none; }
        .la-tab:hover { background: var(--rm-soft, #f6f8fb); color: var(--rm-brand); }
        .la-tab.on { background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); }
        .la-tab .n { font-weight: 500; margin-left: 4px; font-size: .76rem; color: var(--rm-sub); }
        .la-tab.on .n { color: var(--rm-brand); }
        .la-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .la-filters .form-control, .la-filters .form-select { width: auto; }
        .la-filters .q { min-width: 230px; }
        table.la-t { width: 100%; border-collapse: collapse; font-size: .86rem; }
        table.la-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; padding: 8px 10px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        table.la-t td { padding: 11px 10px; border-bottom: 1px solid var(--rm-line); vertical-align: top; }
        table.la-t tr:hover td { background: #fafcff; }
        table.la-t tr.sel td { background: #f3f7ff; }
        .la-who { display: flex; gap: 10px; align-items: flex-start; min-width: 190px; }
        .la-av { width: 34px; height: 34px; border-radius: 50%; background: var(--rm-brand-soft, #eef3fd); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: .78rem; flex: none; }
        .la-name { font-weight: 600; color: var(--rm-ink, #1f2937); }
        .la-sub { font-size: .76rem; color: var(--rm-sub); }
        .la-dates { white-space: nowrap; font-weight: 600; }
        .la-when { font-size: .74rem; font-weight: 600; }
        .la-when.now { color: #b42318; } .la-when.soon { color: #b45309; } .la-when.past { color: #9ca3af; } .la-when.later { color: var(--rm-sub); }
        .la-type { font-weight: 600; }
        .la-reason { color: #4b5563; max-width: 300px; }
        .la-reason .more { display: none; }
        .la-reason.open .more { display: inline; }
        .la-reason.open .dots { display: none; }
        .la-days { font-weight: 700; font-size: 1rem; }
        .la-act { display: flex; gap: 6px; justify-content: flex-end; white-space: nowrap; }
        .la-ok { border: 1px solid #b7e1c7; background: #f1faf4; color: #1e7a46; border-radius: 8px; padding: 4px 10px; font-size: .8rem; font-weight: 600; }
        .la-ok:hover { background: #e2f4e9; }
        .la-no { border: 1px solid #f3c7c7; background: #fff5f5; color: #b42318; border-radius: 8px; padding: 4px 10px; font-size: .8rem; font-weight: 600; }
        .la-no:hover { background: #fde8e8; }
        .la-ic { border: 1px solid var(--rm-line); background: #fff; border-radius: 8px; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; color: #4b5563; }
        .la-ic:hover { color: var(--rm-brand); background: var(--rm-soft, #f6f8fb); }
        .la-rev { font-size: .76rem; color: var(--rm-sub); margin-top: 4px; max-width: 220px; }
        .la-bulk { position: sticky; bottom: 12px; z-index: 30; display: none; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin-top: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .25); }
        .la-bulk.on { display: flex; }
        .la-bulk .btn { font-weight: 600; }
        .la-kv { display: grid; grid-template-columns: 130px minmax(0, 1fr); gap: 6px 12px; font-size: .88rem; }
        .la-kv .k { color: var(--rm-sub); }
        .la-box { background: var(--rm-soft, #f6f8fb); border-radius: 10px; padding: 10px 12px; margin-top: 12px; }
        .la-box h6 { font-size: .76rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin-bottom: 6px; }
        .la-bal { display: flex; gap: 10px; }
        .la-bal > div { flex: 1; background: #fff; border-radius: 8px; padding: 8px 10px; border: 1px solid var(--rm-line); }
        .la-bal b { font-size: 1.1rem; }
        .la-oth { font-size: .84rem; padding: 4px 0; display: flex; justify-content: space-between; gap: 8px; border-bottom: 1px dashed #e5e7eb; }
        .la-oth:last-child { border-bottom: 0; }
        .pdf-viewer { width: 100%; height: 60vh; border: none; }
        /* Leave calendar (same look as the interview slots calendar) */
        .lc { --c-line: #e6e9ee; --c-sub: #6b7280; --c-blue: #1a73e8; display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 20px; background: #fff; border-radius: 12px; padding: 18px; box-shadow: 0 0 20px rgba(1, 41, 112, .08); align-items: start; }
        @media (max-width: 991px) { .lc { grid-template-columns: minmax(0, 1fr); } .lc-side { order: 2; } }
        .lc-side { display: flex; flex-direction: column; gap: 14px; }
        /* mini month */
        .lc .mini-top { display: flex; align-items: center; justify-content: space-between; font-weight: 600; font-size: 14px; padding: 0 4px 6px; }
        .lc .mini-top button, .lc .cal-nav button { border: 0; background: none; width: 30px; height: 30px; border-radius: 50%; color: #3c4043; }
        .lc .mini-top button:hover, .lc .cal-nav button:hover { background: #f1f3f4; }
        .lc .mini { display: grid; grid-template-columns: repeat(7, 1fr); text-align: center; row-gap: 2px; }
        .lc .mini .dh { font-size: 11px; color: var(--c-sub); padding: 2px 0; }
        .lc .mini button { border: 0; background: none; height: 30px; width: 30px; margin: 0 auto; border-radius: 50%; font-size: 12px; color: #3c4043; position: relative; padding: 0; }
        .lc .mini button.out { color: #b0b5bd; }
        .lc .mini button:hover { background: #f1f3f4; }
        .lc .mini button.inrange { background: #e8f0fe; border-radius: 0; width: 100%; }
        .lc .mini button.today { color: #fff; background: var(--c-blue); border-radius: 50%; width: 30px; }
        .lc .mini button.sel { box-shadow: inset 0 0 0 2px var(--c-blue); }
        .lc .mini button.has { font-weight: 700; }
        .lc .mini .md { position: absolute; left: 50%; bottom: 2px; transform: translateX(-50%); display: flex; gap: 2px; pointer-events: none; }
        .lc .mini .md i { width: 5px; height: 5px; border-radius: 50%; background: var(--k); }
        .lc .mini button.today .md i { box-shadow: 0 0 0 1px #fff; }
        .lc .mini button.out .md { opacity: .45; }
        .lc .mini-key { display: flex; gap: 10px; justify-content: center; font-size: 11px; color: var(--c-sub); margin-top: 6px; }
        .lc .mini-key span { display: inline-flex; align-items: center; gap: 4px; }
        .lc .mini-key i { width: 7px; height: 7px; border-radius: 50%; background: var(--k); }
        .lc .side-box { border-top: 1px solid var(--c-line); padding-top: 12px; font-size: 13px; }
        .lc .side-box h6 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--c-sub); margin-bottom: 8px; }
        .lc .stat { display: flex; justify-content: space-between; padding: 3px 0; }
        .lc .stat b { font-weight: 600; }
        .lc .flt { display: flex; align-items: center; gap: 8px; padding: 3px 0; color: #3c4043; cursor: pointer; margin: 0; }
        .lc .flt input { accent-color: var(--k); width: 15px; height: 15px; }
        /* toolbar */
        .lc .cal-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 10px; }
        .lc .cal-bar .today { border: 1px solid #dadce0; background: #fff; border-radius: 6px; padding: 5px 14px; font-weight: 500; color: #3c4043; }
        .lc .cal-bar .today:hover { background: #f8f9fa; }
        .lc .cal-nav { display: flex; }
        .lc .cal-title { font-size: 20px; font-weight: 500; color: #3c4043; margin: 0 6px 0 2px; white-space: nowrap; }
        .lc .seg { margin-left: auto; display: inline-flex; border: 1px solid #dadce0; border-radius: 6px; overflow: hidden; }
        .lc .seg button { border: 0; background: #fff; padding: 5px 14px; font-size: 14px; color: #3c4043; }
        .lc .seg button + button { border-left: 1px solid #dadce0; }
        .lc .seg button.on { background: #e8f0fe; color: #1967d2; font-weight: 600; }
        .lc .range { display: none; align-items: center; gap: 6px; font-size: 13px; }
        .lc .range.on { display: inline-flex; }
        .lc .range input { border: 1px solid #dadce0; border-radius: 6px; padding: 4px 8px; font-size: 13px; }
        .lc .cal-main { background: #fff; border: 1px solid var(--c-line); border-radius: 12px; overflow: hidden; position: relative; min-height: 420px; }
        .lc .cal-loading { position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, transparent, var(--c-blue), transparent); background-size: 200% 100%; animation: lcld 1s linear infinite; display: none; z-index: 5; }
        .lc .cal-main.busy .cal-loading { display: block; }
        @keyframes lcld { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        .lc .empty { padding: 60px 16px; text-align: center; color: var(--c-sub); }
        /* status colours */
        .lc .st-approved, .lv-pill.st-approved { --bg: #e6f4ea; --k: #1e8e3e; --ink: #0d652d; }
        .lc .st-pending, .lv-pill.st-pending { --bg: #fef7e0; --k: #f9ab00; --ink: #7a5600; }
        .lc .st-rejected, .lv-pill.st-rejected { --bg: #fce8e6; --k: #d93025; --ink: #a50e0e; }
        .lc .st-other, .lv-pill.st-other { --bg: #f1f3f4; --k: #9aa0a6; --ink: #5f6368; }
        /* month */
        .lc .mg-head, .lc .mg { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .lc .mg-head div { text-align: center; font-size: 11px; color: var(--c-sub); text-transform: uppercase; padding: 6px 0; border-bottom: 1px solid var(--c-line); }
        .lc .mg-cell { min-height: 110px; border-right: 1px solid var(--c-line); border-bottom: 1px solid var(--c-line); padding: 4px; cursor: pointer; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
        .lc .mg-cell:nth-child(7n) { border-right: 0; }
        .lc .mg-cell:hover { background: #f8fafd; }
        .lc .mg-cell.out { background: #fafbfc; }
        .lc .mg-cell.out .dn { color: #b0b5bd; }
        .lc .mg-cell.wkend:not(.out) { background: #fcfcfd; }
        .lc .mg-cell .dn { font-size: 12px; font-weight: 500; text-align: center; width: 24px; height: 24px; line-height: 24px; border-radius: 50%; margin: 0 auto 2px; }
        .lc .mg-cell.today .dn { background: var(--c-blue); color: #fff; }
        .lc .mg-ev { font-size: 11px; border-radius: 4px; padding: 1px 5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #3c4043; }
        .lc .mg-ev::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: var(--k); margin-right: 4px; vertical-align: 0; }
        .lc .mg-ev:hover { background: #f1f3f4; }
        .lc .mg-ev.st-rejected { color: #8a9099; text-decoration: line-through; }
        .lc .mg-more { font-size: 11px; font-weight: 600; color: #3c4043; padding: 1px 5px; border-radius: 4px; }
        .lc .mg-more:hover { background: #f1f3f4; }
        .lc .mg-dots { display: none; justify-content: center; gap: 3px; flex-wrap: wrap; }
        .lc .mg-dots i { width: 6px; height: 6px; border-radius: 50%; background: var(--k); }
        @media (max-width: 575px) {
            .lc { padding: 12px; }
            .lc .mg-cell { min-height: 58px; padding: 2px; }
            .lc .mg-ev, .lc .mg-more { display: none; }
            .lc .mg-dots { display: flex; }
            .lc .seg { margin-left: 0; }
        }
        /* week: a column per day, each leave a bar across its days */
        .lc .wk-head, .lc .wk-body { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); }
        .lc .wk-head { border-bottom: 1px solid var(--c-line); }
        .lc .wk-dh { text-align: center; padding: 8px 4px 6px; border-left: 1px solid var(--c-line); cursor: pointer; }
        .lc .wk-dh:first-child { border-left: 0; }
        .lc .wk-dh .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; letter-spacing: .05em; }
        .lc .wk-dh .n { font-size: 22px; width: 40px; height: 40px; line-height: 40px; border-radius: 50%; margin: 2px auto 0; color: #3c4043; }
        .lc .wk-dh:hover .n { background: #f1f3f4; }
        .lc .wk-dh.today .w { color: var(--c-blue); }
        .lc .wk-dh.today .n { background: var(--c-blue); color: #fff; }
        .lc .wk-dh .c { font-size: 11px; color: var(--c-sub); margin-top: 2px; min-height: 16px; }
        .lc .wk-body { position: relative; grid-auto-rows: 44px; row-gap: 4px; padding: 6px 0 10px; min-height: 380px; align-content: start;
                        background-image: linear-gradient(90deg, var(--c-line) 1px, transparent 1px); background-size: calc(100% / 7) 100%; }
        .lc .wk-bar { margin: 0 3px; border-radius: 6px; padding: 4px 8px; font-size: 12px; line-height: 1.3; overflow: hidden; cursor: pointer; background: var(--bg); border-left: 3px solid var(--k); color: var(--ink); transition: box-shadow .08s, transform .08s; min-width: 0; }
        .lc .wk-bar:hover { box-shadow: 0 1px 4px rgba(0,0,0,.18); transform: translateY(-1px); }
        .lc .wk-bar .t { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .lc .wk-bar .b { opacity: .85; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 11px; }
        .lc .wk-bar.st-rejected .t { text-decoration: line-through; }
        .lc .wk-bar.cut-l { border-top-left-radius: 0; border-bottom-left-radius: 0; }
        .lc .wk-bar.cut-r { border-top-right-radius: 0; border-bottom-right-radius: 0; }
        .lc .wk-empty { grid-column: 1 / -1; padding: 60px 16px; text-align: center; color: var(--c-sub); }
        /* schedule (any date range) */
        .lc .sc-day { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 12px; padding: 10px 16px; border-bottom: 1px solid var(--c-line); }
        .lc .sc-day:last-child { border-bottom: 0; }
        .lc .sc-date { cursor: pointer; }
        .lc .sc-date .n { font-size: 22px; font-weight: 500; color: #3c4043; line-height: 1; }
        .lc .sc-date .w { font-size: 11px; color: var(--c-sub); text-transform: uppercase; }
        .lc .sc-date.today .n { color: var(--c-blue); }
        .lc .sc-row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; padding: 6px 8px; border-radius: 8px; cursor: pointer; font-size: 13px; }
        .lc .sc-row:hover { background: #f8fafd; }
        .lc .sc-row .dot { width: 9px; height: 9px; border-radius: 50%; background: var(--k); flex: none; }
        .lc .sc-row .nm { font-weight: 600; color: #3c4043; }
        .lc .sc-row .sub { color: var(--c-sub); }
        .lc .sc-row .lv-pill { margin-left: auto; }
        @media (max-width: 575px) { .lc .sc-day { grid-template-columns: 64px minmax(0, 1fr); padding: 10px; } }
        /* details modal */
        .lv-pill { display: inline-block; font-size: 11.5px; font-weight: 600; padding: 2px 9px; border-radius: 20px; background: var(--bg); color: var(--ink); white-space: nowrap; }
        .lv-item { border: 1px solid #eef0f3; border-left: 3px solid var(--k); border-radius: 10px; padding: 10px 14px; margin-bottom: 10px; }
        .lv-item:last-child { margin-bottom: 0; }
        .lv-item.st-approved { --k: #1e8e3e; } .lv-item.st-pending { --k: #f9ab00; } .lv-item.st-rejected { --k: #d93025; } .lv-item.st-other { --k: #9aa0a6; }
        .lv-item .top { display: flex; align-items: flex-start; gap: 10px; }
        .lv-item .nm { font-weight: 600; }
        .lv-item .id { font-size: 12px; color: #6b7280; }
        .lv-item .top .lv-pill { margin-left: auto; }
        .lv-item .kv { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 6px 16px; margin-top: 8px; font-size: 13px; }
        .lv-item .kv span { display: block; font-size: 11px; color: #6b7280; text-transform: uppercase; letter-spacing: .03em; }
        .lv-item .note { margin-top: 8px; font-size: 13px; background: #f8f9fb; border-radius: 8px; padding: 6px 10px; color: #3c4043; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="la-top">
            <div class="pagetitle mb-0">
                <h1>Leave Approval</h1>
                <nav>
                    <ol class="breadcrumb">
                        <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="#">Leave Management System</a></li>
                        <li class="breadcrumb-item active">Leave Approval</li>
                    </ol>
                </nav>
            </div>
            <div class="la-seg" role="group">
                <input type="radio" name="view-type" id="view-table" <?= ($_GET['view'] ?? '') !== 'calendar' ? 'checked' : '' ?>><label for="view-table"><i class="bi bi-list-check"></i> List</label>
                <input type="radio" name="view-type" id="view-calendar" <?= ($_GET['view'] ?? '') === 'calendar' ? 'checked' : '' ?>><label for="view-calendar"><i class="bi bi-calendar3"></i> Calendar</label>
            </div>
        </div>

        <section class="section">
            <?php if ($message !== ''): ?>
                <div class="alert alert-<?= $h($message_type) ?> alert-dismissible fade show" role="alert">
                    <i class="bi <?= $message_type === 'success' ? 'bi-check-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <!-- LIST VIEW -->
            <div id="table-view-section">
                <div class="rm-stats mb-3">
                    <a class="rm-stat hl text-decoration-none" href="<?= $h($selfUrl(['tab' => 'waiting'])) ?>"><i class="bi bi-hourglass-split"></i>
                        <div class="k">Waiting for you</div>
                        <div class="v"><?= (int)($counts['waiting'] ?? 0) ?></div>
                        <div class="n">pending or under review</div>
                    </a>
                    <div class="rm-stat"><i class="bi bi-exclamation-circle"></i>
                        <div class="k">Already started</div>
                        <div class="v" style="<?= !empty($counts['late']) ? 'color:#b42318' : '' ?>"><?= (int)($counts['late'] ?? 0) ?></div>
                        <div class="n">waiting, but the leave has begun</div>
                    </div>
                    <div class="rm-stat"><i class="bi bi-calendar-event"></i>
                        <div class="k">Starting this week</div>
                        <div class="v"><?= (int)($counts['soon'] ?? 0) ?></div>
                        <div class="n">waiting, starts in the next 7 days</div>
                    </div>
                    <div class="rm-stat"><i class="bi bi-person-dash"></i>
                        <div class="k">Away today</div>
                        <div class="v"><?= (int)($counts['away_today'] ?? 0) ?></div>
                        <div class="n"><?= $is_admin ? 'people' : 'of your team' ?> on approved leave</div>
                    </div>
                </div>

                <div class="la-card">
                    <div class="la-bar">
                        <div class="la-tabs">
                            <?php foreach (['waiting' => ['Waiting', 'waiting'], 'Approved' => ['Approved', 'approved'], 'Rejected' => ['Rejected', 'rejected'], 'all' => ['All', 'all_n']] as $k => [$label, $ck]): ?>
                                <a class="la-tab <?= $tab === $k ? 'on' : '' ?>" href="<?= $h($selfUrl(['tab' => $k])) ?>"><?= $label ?><span class="n"><?= (int)($counts[$ck] ?? 0) ?></span></a>
                            <?php endforeach; ?>
                        </div>
                        <form method="get" class="la-filters">
                            <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                            <input type="search" name="q" class="form-control form-control-sm q" placeholder="Name, applicant ID or leave ID" value="<?= $h($q) ?>">
                            <select name="type" class="form-select form-select-sm">
                                <option value="">All types</option>
                                <?php foreach ($types as $t): ?><option <?= $type_filter === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
                            </select>
                            <?php if ($tab !== 'waiting'): ?>
                                <select name="lyear" class="form-select form-select-sm" title="Leave year">
                                    <?php foreach ($years as $y): ?><option <?= $lyear === $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <input type="date" name="from" class="form-control form-control-sm" value="<?= $h($date_from) ?>" title="Leave on or after">
                            <input type="date" name="to" class="form-control form-control-sm" value="<?= $h($date_to) ?>" title="Leave on or before">
                            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-funnel"></i> Apply</button>
                            <?php if ($filtered): ?><a class="btn btn-light btn-sm" href="leave_approval.php?tab=<?= $h($tab) ?>">Reset</a><?php endif; ?>
                        </form>
                    </div>

                    <?php if (!$resultArr): ?>
                        <div class="rm-empty py-5"><i class="bi <?= $tab === 'waiting' ? 'bi-check2-circle' : 'bi-inbox' ?>"></i><?= $tab === 'waiting' ? 'Nothing is waiting for review.' : 'No leave requests here.' ?></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="la-t" id="table-id">
                                <thead>
                                    <tr>
                                        <th style="width:30px"><input type="checkbox" class="form-check-input" id="selAll" title="Select all waiting"></th>
                                        <th>Applicant</th>
                                        <th>Dates</th>
                                        <th class="text-center">Days</th>
                                        <th>Leave</th>
                                        <th>Status</th>
                                        <th class="text-end"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($resultArr as $a):
                                        $st = $a['status'] ?: 'Pending';
                                        $open = in_array($st, ['Pending', 'Under review'], true);
                                        [$wc, $wt] = $when($a['fromdate'], $a['todate']);
                                        $cm = (string)($a['applicantcomment'] ?? '');
                                        $d = [
                                            'id' => $a['leaveid'], 'name' => $a['applicant_name'] ?: $a['applicantid'], 'applicant' => $a['applicantid'], 'role' => $a['applicant_role'],
                                            'type' => $a['typeofleave'], 'shift' => $a['shift'], 'halfday' => (int)$a['halfday'] === 1, 'reason' => $a['creason'], 'comment' => $cm,
                                            'dates' => lv_range($a['fromdate'], $a['todate']), 'days' => lv_num($a['days']), 'applied' => date('d M Y, h:i A', strtotime($a['timestamp'])),
                                            'by' => $a['appliedby'] === $a['applicantid'] ? 'Self' : ($a['appliedby'] ? 'On behalf (' . $a['appliedby'] . ')' : 'System'),
                                            'status' => $st, 'reviewer' => trim(($a['reviewer_name'] ?: '') . ($a['reviewer_id'] ? ' (' . $a['reviewer_id'] . ')' : '')),
                                            'remark' => $a['comment'], 'doc' => $a['doc'] ? $a['docp'] : null, 'open' => $open,
                                        ]; ?>
                                        <tr data-d="<?= $h(json_encode($d)) ?>">
                                            <td><input type="checkbox" class="form-check-input leave-checkbox" value="<?= $h($a['leaveid']) ?>" <?= $open ? '' : 'disabled' ?>></td>
                                            <td>
                                                <div class="la-who">
                                                    <span class="la-av"><?= $h($initials($a['applicant_name'] ?: $a['applicantid'])) ?></span>
                                                    <div>
                                                        <div class="la-name"><?= $h($a['applicant_name'] ?: $a['applicantid']) ?></div>
                                                        <div class="la-sub"><?= $h($a['applicantid']) ?><?= $a['applicant_role'] ? ' · ' . $h($a['applicant_role']) : '' ?><?= $a['filterstatus'] && $a['filterstatus'] !== 'Active' ? ' · <span style="color:#b42318">' . $h($a['filterstatus']) . '</span>' : '' ?></div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="la-dates"><?= $h(lv_range($a['fromdate'], $a['todate'])) ?></div>
                                                <?php if ($open || $wc === 'now'): ?><div class="la-when <?= $wc ?: 'later' ?>"><?= $h($wt) ?></div><?php endif; ?>
                                                <div class="la-sub">applied <?= date('d M', strtotime($a['timestamp'])) ?> · <?= $h($d['by']) ?></div>
                                            </td>
                                            <td class="text-center"><span class="la-days"><?= $h(lv_num($a['days'])) ?></span><?= (int)$a['halfday'] === 1 ? '<div class="la-sub">half day</div>' : '' ?></td>
                                            <td>
                                                <div class="la-type"><?= $h($a['typeofleave']) ?><?= $a['shift'] ? ' <span class="la-sub">· ' . $h($a['shift']) . '</span>' : '' ?></div>
                                                <div class="la-reason"><?= $h($a['creason']) ?><?php if ($cm !== ''): ?><?= $a['creason'] ? ' – ' : '' ?><?php if (mb_strlen($cm) > 70): ?><?= $h(mb_substr($cm, 0, 70)) ?><span class="dots">… <a href="#" class="js-more">more</a></span><span class="more"><?= $h(mb_substr($cm, 70)) ?></span><?php else: ?><?= $h($cm) ?><?php endif; ?><?php endif; ?></div>
                                                <?php if ($a['doc']): ?><a href="#" class="la-sub js-doc" data-doc="<?= $h($a['docp']) ?>"><i class="bi bi-paperclip"></i> Document</a><?php endif; ?>
                                            </td>
                                            <td>
                                                <?= lv_pill($st) ?>
                                                <?php if (!$open || $a['comment']): ?>
                                                    <div class="la-rev"><?= $a['reviewer_name'] || $a['reviewer_id'] ? 'by ' . $h($a['reviewer_name'] ?: $a['reviewer_id']) : '' ?><?= $a['comment'] ? ($a['reviewer_name'] || $a['reviewer_id'] ? ': ' : '') . '“' . $h(mb_strimwidth((string)$a['comment'], 0, 80, '…')) . '”' : '' ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="la-act">
                                                    <?php if ($open): ?>
                                                        <button type="button" class="la-ok js-quick" data-st="Approved" title="Approve"><i class="bi bi-check-lg"></i> Approve</button>
                                                        <button type="button" class="la-no js-quick" data-st="Rejected" title="Reject"><i class="bi bi-x-lg"></i></button>
                                                    <?php endif; ?>
                                                    <button type="button" class="la-ic js-view" title="Details"><i class="bi bi-three-dots"></i></button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (count($resultArr) >= 500): ?><div class="la-sub p-2">Showing the first 500. Narrow the search to see more.</div><?php endif; ?>
                    <?php endif; ?>
                </div>

                <div class="la-bulk" id="bulkBar">
                    <span><b id="bulkN">0</b> selected</span>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" class="btn btn-success btn-sm js-bulk" data-st="Approved"><i class="bi bi-check-lg"></i> Approve</button>
                        <button type="button" class="btn btn-light btn-sm js-bulk" data-st="Under review">Under review</button>
                        <button type="button" class="btn btn-danger btn-sm js-bulk" data-st="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                        <button type="button" class="btn btn-link btn-sm text-white" id="bulkClear">Clear</button>
                    </div>
                </div>
            </div>

            <!-- CALENDAR VIEW (unchanged) -->
                            <div id="calendar-view-section" style="display: none;">
                                <div class="lc">
                                    <!-- Side panel -->
                                    <aside class="lc-side">
                                        <div>
                                            <div class="mini-top">
                                                <button type="button" id="miniPrev" aria-label="Previous month"><i class="bi bi-chevron-left"></i></button>
                                                <span id="miniTitle"></span>
                                                <button type="button" id="miniNext" aria-label="Next month"><i class="bi bi-chevron-right"></i></button>
                                            </div>
                                            <div class="mini" id="mini"></div>
                                            <div class="mini-key"><span class="st-approved"><i></i>Approved</span><span class="st-pending"><i></i>Pending</span><span class="st-rejected"><i></i>Rejected</span></div>
                                        </div>
                                        <div class="side-box">
                                            <h6>Show</h6>
                                            <label class="flt st-approved"><input type="checkbox" data-st="approved" checked> Approved</label>
                                            <label class="flt st-pending"><input type="checkbox" data-st="pending" checked> Pending / under review</label>
                                            <label class="flt st-rejected"><input type="checkbox" data-st="rejected" checked> Rejected</label>
                                        </div>
                                        <div class="side-box">
                                            <h6 id="statTitle">This period</h6>
                                            <div class="stat"><span>Leave days applied</span><b id="sTotal">0</b></div>
                                            <div class="stat"><span>Approved</span><b id="sApproved">0</b></div>
                                            <div class="stat"><span>Pending</span><b id="sPending">0</b></div>
                                            <div class="stat"><span>Rejected</span><b id="sRejected">0</b></div>
                                            <div class="stat"><span>People with leave</span><b id="sPeople">0</b></div>
                                        </div>
                                        <div class="small text-muted">Click a day or a leave to see its details.</div>
                                    </aside>

                                    <!-- Calendar -->
                                    <div style="min-width:0">
                                        <div class="cal-bar">
                                            <button type="button" class="today" id="todayBtn">Today</button>
                                            <div class="cal-nav">
                                                <button type="button" id="prevBtn" aria-label="Previous"><i class="bi bi-chevron-left"></i></button>
                                                <button type="button" id="nextBtn" aria-label="Next"><i class="bi bi-chevron-right"></i></button>
                                            </div>
                                            <div class="cal-title" id="calTitle"></div>
                                            <div class="range" id="rangeBox">
                                                <input type="date" id="rFrom" aria-label="From"> <span>to</span> <input type="date" id="rTo" aria-label="To">
                                            </div>
                                            <div class="seg" role="group">
                                                <button type="button" data-view="week">Week</button>
                                                <button type="button" data-view="month">Month</button>
                                                <button type="button" data-view="range">Date range</button>
                                            </div>
                                        </div>
                                        <div class="cal-main" id="calMain"><div class="cal-loading"></div><div id="calView"></div></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Leave Details Modal -->
                            <div class="modal fade" id="leaveDetailsModal" tabindex="-1" aria-labelledby="leaveDetailsModalLabel" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-scrollable modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title" id="leaveDetailsModalLabel">Leave on <span id="modal-date"></span></h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div id="leave-details-content">
                                                <!-- Leave details will be populated by JavaScript -->
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                        </div>
                                    </div>
                                </div>
        </section>
    </main>

    <!-- Review (one or many) -->
    <div class="modal fade" id="reviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" id="reviewForm">
                    <input type="hidden" name="form-type" value="bulkapproval">
                    <input type="hidden" name="back" value="<?= $h($selfUrl()) ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="reviewTitle">Review</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div id="reviewWho" class="la-box mt-0 mb-3"></div>
                        <label class="form-label fw-semibold small">Decision</label>
                        <div class="d-flex gap-2 mb-3" id="reviewSt">
                            <input type="radio" class="btn-check" name="bulk_status" id="rsA" value="Approved"><label class="btn btn-outline-success btn-sm" for="rsA"><i class="bi bi-check-lg"></i> Approve</label>
                            <input type="radio" class="btn-check" name="bulk_status" id="rsU" value="Under review"><label class="btn btn-outline-secondary btn-sm" for="rsU">Under review</label>
                            <input type="radio" class="btn-check" name="bulk_status" id="rsR" value="Rejected"><label class="btn btn-outline-danger btn-sm" for="rsR"><i class="bi bi-x-lg"></i> Reject</label>
                        </div>
                        <label class="form-label fw-semibold small" for="bulk_comment">Remark <span class="la-sub" id="remarkHint">(optional)</span></label>
                        <textarea name="bulk_comment" id="bulk_comment" class="form-control" rows="2" placeholder="The applicant sees this in the email"></textarea>
                        <div class="la-sub mt-2"><i class="bi bi-envelope"></i> The applicant gets an email with your decision.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="reviewGo">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Leave details (list) -->
    <div class="modal fade" id="detailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><span id="dmTitle"></span> <span id="dmPill"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="dmBody"></div>
                <div class="modal-footer" id="dmFoot"></div>
            </div>
        </div>
    </div>

    <!-- PDF Viewer Modal -->
    <div class="modal fade" id="pdfViewerModal" tabindex="-1" aria-labelledby="pdfViewerModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="pdfViewerModalLabel">Document</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <iframe id="pdf-viewer" class="pdf-viewer" src="" sandbox="allow-scripts allow-same-origin"></iframe>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        // ---- Calendar view (same layout as the interview slots calendar)
        let calendarInitialized = false;

        function showView(isCal) {
            document.getElementById('table-view-section').style.display = isCal ? 'none' : 'block';
            document.getElementById('calendar-view-section').style.display = isCal ? 'block' : 'none';
            if (isCal && !calendarInitialized) {
                calendarInitialized = true;
                LeaveCal.init();
            }
        }

        // Table / Calendar toggle
        document.querySelectorAll('input[name="view-type"]').forEach(radio => {
            radio.addEventListener('change', function() {
                const url = new URL(window.location);
                if (this.id === 'view-calendar') url.searchParams.set('view', 'calendar');
                else { url.searchParams.delete('view'); url.searchParams.delete('cv'); url.searchParams.delete('d'); }
                window.history.replaceState({}, '', url);
                showView(this.id === 'view-calendar');
            });
        });

        document.addEventListener('DOMContentLoaded', function() {
            if (new URLSearchParams(window.location.search).get('view') === 'calendar') {
                document.getElementById('view-calendar').checked = true;
                showView(true);
            }
        });

        const LeaveCal = (() => {
            const $ = (id) => document.getElementById(id);
            const MONTH = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            const MON = MONTH.map(m => m.slice(0, 3));
            const WD = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            const pad = (n) => String(n).padStart(2, '0');
            const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            const parse = (s) => { const [y, m, d] = String(s).split('-').map(Number); return new Date(y, m - 1, d); };
            const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
            const startOfWeek = (d) => addDays(d, -d.getDay());
            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const num = (v) => { const n = Math.round((parseFloat(v) || 0) * 10) / 10; return n % 1 === 0 ? String(n) : n.toFixed(1); };
            const fmt = (s) => { const d = parse(s); return `${d.getDate()} ${MON[d.getMonth()]} ${d.getFullYear()}`; };
            const TODAY = iso(new Date());
            const stKey = (s) => { s = String(s || '').toLowerCase(); return s === 'approved' ? 'approved' : s === 'rejected' ? 'rejected' : (s === '' || s === 'pending' || s === 'under review') ? 'pending' : 'other'; };
            const stLabel = (s) => s || 'Pending';

            const q = new URLSearchParams(location.search);
            const st = {
                view: ['week', 'month', 'range'].includes(q.get('cv')) ? q.get('cv') : (window.innerWidth < 576 ? 'range' : 'month'),
                date: q.get('d') ? parse(q.get('d')) : new Date(),
                from: q.get('from'), to: q.get('to'),
                show: { approved: true, pending: true, rejected: true, other: true },
                data: {}, loaded: null
            };
            st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1);
            if (!st.from || !st.to) { st.from = iso(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); st.to = iso(new Date(st.date.getFullYear(), st.date.getMonth() + 1, 0)); }

            function range() {
                if (st.view === 'month') { const a = startOfWeek(new Date(st.date.getFullYear(), st.date.getMonth(), 1)); return [a, addDays(a, 41)]; }
                if (st.view === 'week') { const a = startOfWeek(st.date); return [a, addDays(a, 6)]; }
                let a = parse(st.from), b = parse(st.to); if (b < a) [a, b] = [b, a]; return [a, b];
            }
            // the days that count for the side totals (month view: only that month)
            function countRange() {
                if (st.view === 'month') return [new Date(st.date.getFullYear(), st.date.getMonth(), 1), new Date(st.date.getFullYear(), st.date.getMonth() + 1, 0)];
                return range();
            }
            function title() {
                const [a, b] = range();
                if (st.view === 'month') return `${MONTH[st.date.getMonth()]} ${st.date.getFullYear()}`;
                if (st.view === 'range') return '';
                return a.getMonth() === b.getMonth() ? `${a.getDate()} – ${b.getDate()} ${MONTH[a.getMonth()]} ${a.getFullYear()}`
                    : `${a.getDate()} ${MON[a.getMonth()]}${a.getFullYear() !== b.getFullYear() ? ' ' + a.getFullYear() : ''} – ${b.getDate()} ${MON[b.getMonth()]} ${b.getFullYear()}`;
            }
            const dayList = (k) => (st.data[k] || []).filter(e => st.show[stKey(e.status)]);

            function sync() {
                const url = new URL(location);
                url.searchParams.set('view', 'calendar'); url.searchParams.set('cv', st.view);
                if (st.view === 'range') { url.searchParams.set('from', st.from); url.searchParams.set('to', st.to); url.searchParams.delete('d'); }
                else { url.searchParams.set('d', iso(st.date)); url.searchParams.delete('from'); url.searchParams.delete('to'); }
                history.replaceState({}, '', url);
                document.querySelectorAll('.lc .seg button').forEach(b => b.classList.toggle('on', b.dataset.view === st.view));
                $('rangeBox').classList.toggle('on', st.view === 'range');
                $('rFrom').value = st.from; $('rTo').value = st.to;
                $('calTitle').textContent = title();
                drawMini(); load();
            }

            function load() {
                const [a, b] = range(), key = iso(a) + iso(b);
                if (st.loaded === key) return render();
                $('calMain').classList.add('busy');
                fetch('get_calendar_leaves.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ start: iso(a), end: iso(b), month: st.date.getMonth(), year: st.date.getFullYear() })
                })
                    .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
                    .then(d => { if (iso(range()[0]) + iso(range()[1]) !== key) return; st.data = d.leaves || {}; st.loaded = key; render(); })
                    .catch(() => { $('calView').innerHTML = '<div class="empty">Could not load the calendar. Please try again.</div>'; })
                    .finally(() => $('calMain').classList.remove('busy'));
            }

            function render() {
                stats();
                if (st.view === 'month') return renderMonth();
                if (st.view === 'week') return renderWeek();
                return renderRange();
            }

            function stats() {
                const [a, b] = countRange(), from = iso(a), to = iso(b), s = { t: 0, approved: 0, pending: 0, rejected: 0 }, people = new Set();
                Object.keys(st.data).forEach(k => {
                    if (k < from || k > to) return;
                    st.data[k].forEach(e => {
                        const v = parseFloat(e.days_this_date) || 0, sk = stKey(e.status);
                        s.t += v; if (s[sk] !== undefined) s[sk] += v;
                        if (sk !== 'rejected') people.add(e.applicantid);
                    });
                });
                $('statTitle').textContent = st.view === 'month' ? `${MONTH[st.date.getMonth()]} at a glance` : st.view === 'week' ? 'This week' : 'This period';
                $('sTotal').textContent = num(s.t); $('sApproved').textContent = num(s.approved); $('sPending').textContent = num(s.pending); $('sRejected').textContent = num(s.rejected); $('sPeople').textContent = people.size;
            }

            const chipText = (e) => `${e.applicant_name || e.applicantid} · ${e.typeofleave || 'Leave'}${(parseFloat(e.days_this_date) || 1) < 1 ? ' (½)' : ''}`;

            function renderMonth() {
                const [a] = range(), m = st.date.getMonth();
                let html = '<div class="mg-head">' + WD.map(w => `<div>${w}</div>`).join('') + '</div><div class="mg">';
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d), list = dayList(k), shown = list.slice(0, 3);
                    html += `<div class="mg-cell ${d.getMonth() !== m ? 'out' : ''} ${k === TODAY ? 'today' : ''} ${d.getDay() % 6 === 0 ? 'wkend' : ''}" data-day="${k}">
                        <div class="dn">${d.getDate()}</div>
                        ${shown.map(e => `<div class="mg-ev st-${stKey(e.status)}" data-day="${k}" data-leave="${esc(e.leaveid)}" title="${esc(chipText(e) + ' – ' + stLabel(e.status))}">${esc(chipText(e))}</div>`).join('')}
                        ${list.length > 3 ? `<div class="mg-more" data-day="${k}">+${list.length - 3} more</div>` : ''}
                        ${list.length ? `<div class="mg-dots">${list.slice(0, 6).map(e => `<i class="st-${stKey(e.status)}"></i>`).join('')}</div>` : ''}
                    </div>`;
                }
                $('calView').innerHTML = html + '</div>';
            }

            function renderWeek() {
                const [a, b] = range(), from = iso(a), to = iso(b);
                // one bar per leave, clipped to this week
                const map = {};
                for (let i = 0; i < 7; i++) dayList(iso(addDays(a, i))).forEach(e => { map[e.leaveid] = e; });
                const bars = Object.values(map).map(e => {
                    const s = e.fromdate < from ? from : e.fromdate, f = e.todate > to ? to : e.todate;
                    return { e, c1: Math.round((parse(s) - a) / 864e5) + 1, c2: Math.round((parse(f) - a) / 864e5) + 2, cutL: e.fromdate < from, cutR: e.todate > to };
                }).sort((x, y) => x.c1 - y.c1 || (y.c2 - y.c1) - (x.c2 - x.c1));
                // put bars in rows so they never overlap
                const rows = [];
                bars.forEach(bar => {
                    let r = rows.findIndex(end => end <= bar.c1);
                    if (r < 0) { r = rows.length; rows.push(0); }
                    rows[r] = bar.c2; bar.row = r + 1;
                });
                let head = '';
                for (let i = 0; i < 7; i++) {
                    const d = addDays(a, i), k = iso(d), n = dayList(k).length;
                    head += `<div class="wk-dh ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="w">${WD[d.getDay()]}</div><div class="n">${d.getDate()}</div><div class="c">${n ? n + ' on leave' : ''}</div></div>`;
                }
                const body = bars.length ? bars.map(({ e, c1, c2, row, cutL, cutR }) =>
                    `<div class="wk-bar st-${stKey(e.status)} ${cutL ? 'cut-l' : ''} ${cutR ? 'cut-r' : ''}" style="grid-column:${c1} / ${c2};grid-row:${row}" data-leave="${esc(e.leaveid)}" data-day="${e.fromdate < from ? from : e.fromdate}" title="${esc(stLabel(e.status))}">
                        <div class="t">${esc(e.applicant_name || e.applicantid)}</div>
                        <div class="b">${esc(e.typeofleave || 'Leave')}${e.shift ? ' · ' + esc(e.shift) : ''} · ${num(e.days)} day${parseFloat(e.days) === 1 ? '' : 's'} · ${esc(stLabel(e.status))}</div>
                    </div>`).join('') : '<div class="wk-empty">No leave this week.</div>';
                $('calView').innerHTML = `<div class="wk-head">${head}</div><div class="wk-body">${body}</div>`;
            }

            function renderRange() {
                const [a, b] = range();
                if ((b - a) / 864e5 > 366) { $('calView').innerHTML = '<div class="empty">Please choose at most one year.</div>'; return; }
                // each leave once, under its first day in this period
                const seen = new Set();
                let html = '';
                for (let d = new Date(a); d <= b; d = addDays(d, 1)) {
                    const k = iso(d), list = dayList(k).filter(e => !seen.has(e.leaveid) && seen.add(e.leaveid));
                    if (!list.length) continue;
                    html += `<div class="sc-day"><div class="sc-date ${k === TODAY ? 'today' : ''}" data-day="${k}"><div class="n">${d.getDate()}</div><div class="w">${MON[d.getMonth()]}, ${WD[d.getDay()]}</div></div><div>
                        ${list.map(e => `<div class="sc-row st-${stKey(e.status)}" data-day="${k}" data-leave="${esc(e.leaveid)}"><span class="dot"></span>
                            <span class="nm">${esc(e.applicant_name || e.applicantid)}</span>
                            <span class="sub">${esc(e.typeofleave || 'Leave')}${e.shift ? ' · ' + esc(e.shift) : ''}</span>
                            <span class="sub">${e.fromdate === e.todate ? fmt(e.fromdate) : fmt(e.fromdate) + ' – ' + fmt(e.todate)} · ${num(e.days)} day${parseFloat(e.days) === 1 ? '' : 's'}</span>
                            <span class="lv-pill st-${stKey(e.status)}">${esc(stLabel(e.status))}</span></div>`).join('')}
                    </div></div>`;
                }
                $('calView').innerHTML = html || '<div class="empty">No leave in this period.</div>';
            }

            // ---- mini month (click a day to open it in the current view)
            // Coloured dots under each day show which kinds of leave fall on it (green approved, amber pending,
            // red rejected), following the Show filters. The mini month loads its own days, so any month can be browsed.
            const miniCache = {};
            const miniKey = (m) => m.getFullYear() + '-' + m.getMonth();
            function loadMini(m) {
                const key = miniKey(m);
                if (miniCache[key]) return;
                const a = startOfWeek(m), b = addDays(a, 41);
                miniCache[key] = 'loading';
                fetch('get_calendar_leaves.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ start: iso(a), end: iso(b), month: m.getMonth(), year: m.getFullYear() })
                })
                    .then(r => { if (!r.ok) throw new Error(r.status); return r.json(); })
                    .then(d => { miniCache[key] = d.leaves || {}; if (miniKey(st.mini) === key) drawMini(); })
                    .catch(() => { delete miniCache[key]; });
            }
            function drawMini() {
                const m = st.mini, a = startOfWeek(m), [ra, rb] = range();
                const cached = miniCache[miniKey(m)], data = (cached && cached !== 'loading') ? cached : st.data;
                if (!cached) loadMini(m);
                $('miniTitle').textContent = `${MONTH[m.getMonth()]} ${m.getFullYear()}`;
                let html = WD.map(w => `<div class="dh">${w[0]}</div>`).join('');
                for (let i = 0; i < 42; i++) {
                    const d = addDays(a, i), k = iso(d);
                    const list = (data[k] || []).filter(e => st.show[stKey(e.status)]);
                    const kinds = ['approved', 'pending', 'rejected', 'other'].filter(s => list.some(e => stKey(e.status) === s));
                    const cls = [d.getMonth() !== m.getMonth() ? 'out' : '', k === TODAY ? 'today' : '', k >= iso(ra) && k <= iso(rb) && st.view === 'week' ? 'inrange' : '', k === iso(st.date) && st.view !== 'range' ? 'sel' : '', list.length ? 'has' : ''];
                    const tip = list.length ? ` title="${list.length} leave${list.length === 1 ? '' : 's'}: ${kinds.map(s => list.filter(e => stKey(e.status) === s).length + ' ' + s).join(', ')}"` : '';
                    html += `<button type="button" class="${cls.join(' ')}" data-go="${k}"${tip}>${d.getDate()}${kinds.length ? `<span class="md">${kinds.map(s => `<i class="st-${s}"></i>`).join('')}</span>` : ''}</button>`;
                }
                $('mini').innerHTML = html;
            }

            // ---- details modal
            function openDetails(day, leaveId) {
                let list = day ? dayList(day) : [];
                if (leaveId) list = list.filter(e => String(e.leaveid) === String(leaveId)).slice(0, 1);
                const d = parse(day);
                document.getElementById('modal-date').textContent = `${WD[d.getDay()]}, ${d.getDate()} ${MONTH[d.getMonth()]} ${d.getFullYear()}`;
                document.getElementById('leave-details-content').innerHTML = list.length ? list.map(e => `
                    <div class="lv-item st-${stKey(e.status)}">
                        <div class="top"><div><div class="nm">${esc(e.applicant_name || '–')}</div><div class="id">${esc(e.applicantid)} · ${esc(e.leaveid)}</div></div>
                            <span class="lv-pill st-${stKey(e.status)}">${esc(stLabel(e.status))}</span></div>
                        <div class="kv">
                            <div><span>Leave type</span>${esc(e.typeofleave || '–')}${e.shift ? ' · ' + esc(e.shift) : ''}</div>
                            <div><span>Period</span>${e.fromdate === e.todate ? fmt(e.fromdate) : fmt(e.fromdate) + ' – ' + fmt(e.todate)}</div>
                            <div><span>Days</span>${num(e.days)}</div>
                            <div><span>Reviewed by</span>${esc(e.reviewer_name || '–')}</div>
                        </div>
                        ${e.comment ? `<div class="note">${esc(e.comment)}</div>` : ''}
                    </div>`).join('') : '<p class="text-muted mb-0">No leave on this day.</p>';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('leaveDetailsModal')).show();
            }

            function step(dir) {
                if (st.view === 'week') st.date = addDays(st.date, 7 * dir);
                else if (st.view === 'month') st.date = new Date(st.date.getFullYear(), st.date.getMonth() + dir, 1);
                else {
                    const [a, b] = range(), len = Math.round((b - a) / 864e5) + 1;
                    st.from = iso(addDays(a, len * dir)); st.to = iso(addDays(b, len * dir));
                }
                st.mini = new Date((st.view === 'range' ? parse(st.from) : st.date).getFullYear(), (st.view === 'range' ? parse(st.from) : st.date).getMonth(), 1);
                sync();
            }

            function init() {
                $('prevBtn').onclick = () => step(-1);
                $('nextBtn').onclick = () => step(1);
                $('todayBtn').onclick = () => {
                    st.date = new Date();
                    if (st.view === 'range') { const t = new Date(); st.from = iso(new Date(t.getFullYear(), t.getMonth(), 1)); st.to = iso(new Date(t.getFullYear(), t.getMonth() + 1, 0)); }
                    st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync();
                };
                $('miniPrev').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() - 1, 1); drawMini(); };
                $('miniNext').onclick = () => { st.mini = new Date(st.mini.getFullYear(), st.mini.getMonth() + 1, 1); drawMini(); };
                $('mini').addEventListener('click', (e) => {
                    const b = e.target.closest('[data-go]'); if (!b) return;
                    st.date = parse(b.dataset.go);
                    if (st.view === 'range') { st.view = 'week'; }
                    st.mini = new Date(st.date.getFullYear(), st.date.getMonth(), 1); sync();
                });
                document.querySelectorAll('.lc .seg button').forEach(b => b.onclick = () => {
                    if (b.dataset.view === 'range' && st.view !== 'range') {
                        const [a, z] = countRange(); st.from = iso(a); st.to = iso(z);
                    } else if (st.view === 'range' && b.dataset.view !== 'range') st.date = parse(st.from);
                    st.view = b.dataset.view; sync();
                });
                ['rFrom', 'rTo'].forEach(id => $(id).addEventListener('change', () => {
                    if (!$('rFrom').value || !$('rTo').value) return;
                    st.from = $('rFrom').value; st.to = $('rTo').value; sync();
                }));
                document.querySelectorAll('.lc .flt input').forEach(c => c.addEventListener('change', () => { st.show[c.dataset.st] = c.checked; render(); drawMini(); }));
                $('calView').addEventListener('click', (e) => {
                    const ev = e.target.closest('[data-leave]');
                    if (ev) return openDetails(ev.dataset.day, ev.dataset.leave);
                    const day = e.target.closest('[data-day]');
                    if (day) openDetails(day.dataset.day);
                });
                sync();
            }
            return { init };
        })();

        // ---- List view
        function showpdf(docUrl) {
            document.getElementById('pdf-viewer').src = docUrl;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('pdfViewerModal')).show();
        }
        (function() {
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const pill = s => { const c = { Approved: 'ok', Rejected: 'bad', Pending: 'wait', 'Under review': 'wait' }[s] || 'muted'; return `<span class="rm-pill ${c}">${esc(s)}</span>`; };
            const table = document.getElementById('table-id');
            const bar = document.getElementById('bulkBar');
            const reviewModal = new bootstrap.Modal(document.getElementById('reviewModal'));
            const detailModal = new bootstrap.Modal(document.getElementById('detailModal'));
            const form = document.getElementById('reviewForm');
            let target = [];

            const boxes = () => table ? [...table.querySelectorAll('.leave-checkbox:not(:disabled)')] : [];
            const picked = () => boxes().filter(b => b.checked);
            const refresh = () => {
                const n = picked().length;
                document.getElementById('bulkN').textContent = n;
                bar.classList.toggle('on', n > 0);
                boxes().forEach(b => b.closest('tr').classList.toggle('sel', b.checked));
                const all = document.getElementById('selAll');
                if (all) { all.checked = n > 0 && n === boxes().length; all.indeterminate = n > 0 && n < boxes().length; }
            };
            if (table) {
                table.addEventListener('change', e => { if (e.target.classList.contains('leave-checkbox')) refresh(); });
                const all = document.getElementById('selAll');
                if (all) all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); refresh(); });
                table.addEventListener('click', e => {
                    const tr = e.target.closest('tr[data-d]'); if (!tr) return;
                    const d = JSON.parse(tr.dataset.d);
                    if (e.target.closest('.js-more')) { e.preventDefault(); e.target.closest('.la-reason').classList.add('open'); return; }
                    if (e.target.closest('.js-doc')) { e.preventDefault(); showpdf(e.target.closest('.js-doc').dataset.doc); return; }
                    if (e.target.closest('.js-quick')) { review([d], e.target.closest('.js-quick').dataset.st); return; }
                    if (e.target.closest('.js-view')) { details(d); return; }
                    if (e.target.closest('input, a, button')) return;
                    details(d);
                });
            }
            document.getElementById('bulkClear').addEventListener('click', () => { boxes().forEach(b => b.checked = false); refresh(); });
            document.querySelectorAll('.js-bulk').forEach(b => b.addEventListener('click', () => {
                const ds = picked().map(x => JSON.parse(x.closest('tr').dataset.d));
                if (ds.length) review(ds, b.dataset.st);
            }));

            const setHint = () => {
                const st = (form.querySelector('[name=bulk_status]:checked') || {}).value;
                const rej = st === 'Rejected';
                document.getElementById('remarkHint').textContent = rej ? '(needed when rejecting)' : '(optional)';
                document.getElementById('bulk_comment').required = rej;
                const go = document.getElementById('reviewGo');
                go.className = 'btn ' + (rej ? 'btn-danger' : st === 'Approved' ? 'btn-success' : 'btn-primary');
                go.textContent = rej ? 'Reject' : st === 'Approved' ? 'Approve' : 'Save';
            };
            form.querySelectorAll('[name=bulk_status]').forEach(r => r.addEventListener('change', setHint));
            function review(ds, st) {
                target = ds;
                form.querySelectorAll('input[name="leave_ids[]"]').forEach(i => i.remove());
                ds.forEach(d => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'leave_ids[]'; i.value = d.id; form.appendChild(i); });
                document.getElementById('reviewTitle').textContent = ds.length === 1 ? 'Review leave ' + ds[0].id : 'Review ' + ds.length + ' leave requests';
                const days = ds.reduce((t, d) => t + (parseFloat(d.days) || 0), 0);
                document.getElementById('reviewWho').innerHTML = ds.length === 1
                    ? `<b>${esc(ds[0].name)}</b> <span class="la-sub">${esc(ds[0].applicant)}</span><div class="la-sub">${esc(ds[0].type)} · ${esc(ds[0].dates)} · ${esc(ds[0].days)} day${ds[0].days === '1' ? '' : 's'}</div>`
                    : `<b>${ds.length} requests</b> · ${days} days<div class="la-sub">${ds.slice(0, 4).map(d => esc(d.name)).join(', ')}${ds.length > 4 ? ' and ' + (ds.length - 4) + ' more' : ''}</div>`;
                form.querySelectorAll('[name=bulk_status]').forEach(r => r.checked = r.value === st);
                document.getElementById('bulk_comment').value = '';
                setHint();
                detailModal.hide();
                reviewModal.show();
                setTimeout(() => document.getElementById('bulk_comment').focus(), 300);
            }
            form.addEventListener('submit', () => { const b = document.getElementById('reviewGo'); setTimeout(() => { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…'; }, 0); });

            function details(d) {
                document.getElementById('dmTitle').textContent = 'Leave ' + d.id;
                document.getElementById('dmPill').innerHTML = pill(d.status);
                const rows = [['Applicant', `<b>${esc(d.name)}</b> <span class="la-sub">${esc(d.applicant)}${d.role ? ' · ' + esc(d.role) : ''}</span>`], ['Leave', esc(d.type) + (d.shift ? ' · ' + esc(d.shift) : '') + (d.halfday ? ' · half day' : '')],
                    ['Dates', esc(d.dates) + ' · <b>' + esc(d.days) + '</b> day' + (d.days === '1' ? '' : 's')], ['Reason', esc(d.reason || '—')], ['Note', d.comment ? esc(d.comment) : null],
                    ['Applied', esc(d.applied) + ' · ' + esc(d.by)], ['Document', d.doc ? `<a href="#" onclick="showpdf('${esc(d.doc)}');return false"><i class="bi bi-paperclip"></i> Open</a>` : null],
                    ['Reviewed by', d.reviewer ? esc(d.reviewer) : null], ['Remark', d.remark ? esc(d.remark) : null]].filter(r => r[1]);
                document.getElementById('dmBody').innerHTML = '<div class="la-kv">' + rows.map(r => `<span class="k">${r[0]}</span><span>${r[1]}</span>`).join('') + '</div><div id="dmMore"><div class="la-box"><span class="spinner-border spinner-border-sm text-primary"></span> Loading balance and team…</div></div>';
                document.getElementById('dmFoot').innerHTML = d.open
                    ? '<button type="button" class="btn btn-light" data-st="Under review">Under review</button><button type="button" class="btn btn-outline-danger" data-st="Rejected">Reject</button><button type="button" class="btn btn-success" data-st="Approved"><i class="bi bi-check-lg"></i> Approve</button>'
                    : '<button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>';
                document.getElementById('dmFoot').querySelectorAll('[data-st]').forEach(b => b.onclick = () => review([d], b.dataset.st));
                detailModal.show();
                fetch('leave_approval.php?ajax=detail&id=' + encodeURIComponent(d.id)).then(r => r.json()).then(x => {
                    if (!x.ok) { document.getElementById('dmMore').innerHTML = ''; return; }
                    const b = x.balance, hi = x.history;
                    let html = `<div class="la-box"><h6>Leave balance (${esc(d.type && d.type.includes('Sick') ? 'sick' : d.type && d.type.includes('Casual') ? 'casual' : 'this year')})</h6>
                        <div class="la-bal"><div><div class="la-sub">Sick leave left</div><b>${esc(b.sl)}</b> <span class="la-sub">of ${esc(b.sl_credit)}</span></div><div><div class="la-sub">Casual leave left</div><b>${esc(b.cl)}</b> <span class="la-sub">of ${esc(b.cl_credit)}</span></div></div>
                        <div class="la-sub mt-2">This year: ${hi.n} other request${hi.n === 1 ? '' : 's'} · ${esc(hi.approved_days)} days approved${hi.rejected ? ' · ' + hi.rejected + ' rejected' : ''}. Balance already counts this request unless it is rejected.</div></div>`;
                    html += '<div class="la-box"><h6>Also away on these days</h6>' + (x.others.length ? x.others.map(o => `<div class="la-oth"><span><b>${esc(o.name)}</b> <span class="la-sub">${esc(o.id)} · ${esc(o.type || '')}</span></span><span class="la-sub">${esc(o.when)} ${pill(o.status)}</span></div>`).join('') : '<div class="la-sub">Nobody else from the team.</div>') + '</div>';
                    document.getElementById('dmMore').innerHTML = html;
                }).catch(() => { document.getElementById('dmMore').innerHTML = ''; });
            }
        })();
    </script>
</body>

</html>
