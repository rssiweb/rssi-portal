<?php
/*
 * HRMS worklist – profile change requests from associates (hrms_workflow) and student profile changes
 * (student_profile_update_workflow). Admin approves or rejects one or many at once; on approval the new value is
 * written to the profile. Associates get the same "hrms_review" email as before (one email per person).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/ui_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role === 'Admin');
$me = $associatenumber;

// Columns that exist in a table (so a field name from a request can be trusted as a column).
$columns = function ($table) use ($con) {
    static $cache = [];
    if (!isset($cache[$table])) {
        $r = pg_query_params($con, "SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = $1", [$table]);
        $cache[$table] = $r ? array_column(pg_fetch_all($r) ?: [], 'column_name') : [];
    }
    return $cache[$table];
};
$label = fn($f) => ucfirst(str_replace(['_', 'raw photo'], [' ', 'photo'], strtolower((string)$f)));
$isLink = fn($f, $v) => preg_match('/photo|document|file|image|url/i', (string)$f) || preg_match('~^https?://~', (string)$v);

// ---------- Review (Admin) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action_type'])) {
    $kind = $_POST['bulk_action_type'] === 'student' ? 'student' : 'hrms';
    $action = in_array($_POST['bulk_action'] ?? '', ['Approved', 'Rejected'], true) ? $_POST['bulk_action'] : '';
    $remarks = trim((string)($_POST['bulk_remarks'] ?? ''));
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['selected_ids'] ?? ''))))));
    $back = 'hrms_worklist.php?tab=' . $kind;
    if (!$isAdmin) { $_SESSION['wl_msg'] = ['bad', 'Only Admin can review these requests.']; header("Location: $back"); exit; }
    if (!$action || !$ids || $remarks === '') { $_SESSION['wl_msg'] = ['bad', 'Choose at least one request, the decision and a remark.']; header("Location: $back"); exit; }

    $done = 0; $skipped = 0; $emails = [];
    pg_query($con, 'BEGIN');
    try {
        foreach ($ids as $id) {
            if ($kind === 'hrms') {
                $r = pg_fetch_assoc(pg_query_params($con, "SELECT w.*, m.fullname, m.email FROM hrms_workflow w JOIN rssimyaccount_members m ON m.associatenumber = w.associatenumber
                    WHERE w.workflow_id = $1 AND w.reviewer_status = 'Pending' FOR UPDATE OF w", [$id]));
                if (!$r) { $skipped++; continue; }
                $col = $r['fieldname'];
                $known = in_array($col, $columns('rssimyaccount_members'), true);
                $old = $known ? pg_fetch_result(pg_query_params($con, "SELECT " . pg_escape_identifier($con, $col) . "::text FROM rssimyaccount_members WHERE associatenumber = $1", [$r['associatenumber']]), 0, 0) : null;
                if ($action === 'Approved') {
                    if (!$known) throw new Exception("Request #$id is for \"$col\", which is not a profile field.");
                    if (!pg_query_params($con, "UPDATE rssimyaccount_members SET " . pg_escape_identifier($con, $col) . " = $1 WHERE associatenumber = $2", [$r['submitted_value'], $r['associatenumber']])) throw new Exception("Could not update the profile for request #$id.");
                }
                pg_query_params($con, "UPDATE hrms_workflow SET reviewer_status = $1, reviewer_id = $2, reviewed_on = NOW(), remarks = $3 WHERE workflow_id = $4", [$action, $me, $remarks, $id]);
                if (!empty($r['email'])) {
                    $emails[$r['email']]['name'] = $r['fullname'];
                    $emails[$r['email']]['rows'][] = [$col, $old, $r['submitted_value']];
                }
            } else {
                $r = pg_fetch_assoc(pg_query_params($con, "SELECT * FROM student_profile_update_workflow WHERE workflow_id = $1 AND reviewer_status = 'Pending' FOR UPDATE", [$id]));
                if (!$r) { $skipped++; continue; }
                if ($action === 'Approved') {
                    $col = $r['field_name'];
                    if (!in_array($col, $columns('rssimyprofile_student'), true)) throw new Exception("Request #$id is for \"$col\", which is not a student field.");
                    if (!pg_query_params($con, "UPDATE rssimyprofile_student SET " . pg_escape_identifier($con, $col) . " = $1 WHERE student_id = $2", [$r['submitted_value'], $r['student_id']])) throw new Exception("Could not update the student for request #$id.");
                }
                pg_query_params($con, "UPDATE student_profile_update_workflow SET reviewer_status = $1, reviewer_id = $2, reviewed_on = NOW(), remarks = $3 WHERE workflow_id = $4", [$action, $me, $remarks, $id]);
            }
            $done++;
        }
        pg_query($con, 'COMMIT');
    } catch (Exception $e) {
        pg_query($con, 'ROLLBACK');
        $_SESSION['wl_msg'] = ['bad', $e->getMessage() . ' Nothing was saved.'];
        header("Location: $back");
        exit;
    }

    // One email per associate, same template as before.
    foreach ($emails as $to => $g) {
        $rows = '';
        foreach ($g['rows'] as [$f, $o, $n]) $rows .= "<tr><td style='border:1px solid #ddd;padding:8px;'>" . htmlspecialchars($f) . "</td><td style='border:1px solid #ddd;padding:8px;'>" . htmlspecialchars((string)$o) . "</td><td style='border:1px solid #ddd;padding:8px;'>" . htmlspecialchars((string)$n) . "</td></tr>";
        $h1 = $action === 'Approved' ? 'Previous Value' : 'Current Value';
        $h2 = $action === 'Approved' ? 'Updated Value' : 'Requested Change';
        $table = "<table style='width:100%;border-collapse:collapse;margin-top:10px;'><tr><th style='border:1px solid #ddd;padding:8px;text-align:left;'>Field Name</th><th style='border:1px solid #ddd;padding:8px;text-align:left;'>$h1</th><th style='border:1px solid #ddd;padding:8px;text-align:left;'>$h2</th></tr>$rows</table>";
        $n = count($g['rows']);
        @sendEmail("hrms_review", [
            "requested_by_name" => $g['name'], "requested_on" => date('d/m/Y h:i A'), "reviewer_status" => $action,
            "fieldname" => "Multiple Fields", "oldvalue" => "", "newvalue" => $table, "hide_approve" => 'style="display: none;"', "remarks" => $remarks,
            "email_subject" => $n > 1 ? "HRMS: $n Requests " . $action : "HRMS: Your Change Request has been " . $action,
        ], $to, false);
    }
    $_SESSION['wl_msg'] = ['ok', "$done request" . ($done === 1 ? '' : 's') . ' ' . strtolower($action) . '.' . ($skipped ? " $skipped were already reviewed by someone else and were left as they are." : '')];
    header("Location: $back");
    exit;
}

// ---------- Data ----------
$tab = ($_GET['tab'] ?? '') === 'student' ? 'student' : 'hrms';
$view = ($_GET['view'] ?? '') === 'done' ? 'done' : 'waiting';

// Associates: waiting = latest request per person + field (as before)
$hrms = pg_fetch_all(pg_query($con, $view === 'waiting' ? "
    SELECT w.*, m.fullname, m.photo AS cur_photo, m.position, m.email
    FROM hrms_workflow w
    JOIN rssimyaccount_members m ON m.associatenumber = w.associatenumber
    JOIN (SELECT associatenumber, fieldname, MAX(workflow_id) AS last_id FROM hrms_workflow GROUP BY 1, 2) ls ON ls.last_id = w.workflow_id
    WHERE w.reviewer_status = 'Pending'
    ORDER BY w.submission_timestamp" : "
    SELECT w.*, m.fullname, m.photo AS cur_photo, m.position, m.email, r.fullname AS reviewer_name
    FROM hrms_workflow w
    JOIN rssimyaccount_members m ON m.associatenumber = w.associatenumber
    LEFT JOIN rssimyaccount_members r ON r.associatenumber = w.reviewer_id
    WHERE w.reviewer_status IN ('Approved', 'Rejected')
    ORDER BY w.reviewed_on DESC NULLS LAST LIMIT 150")) ?: [];
$memberCols = $columns('rssimyaccount_members');
foreach ($hrms as &$r) {
    $col = $r['fieldname'] === 'raw_photo' ? 'photo' : $r['fieldname'];   // a new photo is compared with the approved one
    $r['current_value'] = in_array($col, $memberCols, true)
        ? @pg_fetch_result(pg_query_params($con, "SELECT " . pg_escape_identifier($con, $col) . "::text FROM rssimyaccount_members WHERE associatenumber = $1", [$r['associatenumber']]), 0, 0)
        : null;
}
unset($r);

$students = pg_fetch_all(pg_query($con, $view === 'waiting' ? "
    SELECT w.*, s.studentname, s.class, s.category, a.fullname AS submitter_name
    FROM student_profile_update_workflow w
    JOIN rssimyprofile_student s ON s.student_id = w.student_id
    LEFT JOIN rssimyaccount_members a ON a.associatenumber = w.submitted_by
    WHERE w.reviewer_status = 'Pending' ORDER BY w.submission_timestamp" : "
    SELECT w.*, s.studentname, s.class, s.category, a.fullname AS submitter_name, r.fullname AS reviewer_name
    FROM student_profile_update_workflow w
    JOIN rssimyprofile_student s ON s.student_id = w.student_id
    LEFT JOIN rssimyaccount_members a ON a.associatenumber = w.submitted_by
    LEFT JOIN rssimyaccount_members r ON r.associatenumber = w.reviewer_id
    WHERE w.reviewer_status IN ('Approved', 'Rejected') ORDER BY w.reviewed_on DESC NULLS LAST LIMIT 150")) ?: [];

$waitH = (int)pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM hrms_workflow w JOIN (SELECT MAX(workflow_id) AS id FROM hrms_workflow GROUP BY associatenumber, fieldname) l ON l.id = w.workflow_id WHERE w.reviewer_status = 'Pending'"), 0, 0);
$waitS = (int)pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM student_profile_update_workflow WHERE reviewer_status = 'Pending'"), 0, 0);
$oldest = pg_fetch_result(pg_query($con, "SELECT MIN(submission_timestamp) FROM hrms_workflow WHERE reviewer_status = 'Pending'"), 0, 0);
$doneWeek = (int)pg_fetch_result(pg_query($con, "SELECT (SELECT COUNT(*) FROM hrms_workflow WHERE reviewed_on >= NOW() - INTERVAL '7 days') + (SELECT COUNT(*) FROM student_profile_update_workflow WHERE reviewed_on >= NOW() - INTERVAL '7 days')"), 0, 0);

$msg = $_SESSION['wl_msg'] ?? null;
unset($_SESSION['wl_msg']);
$rows = $tab === 'hrms' ? $hrms : $students;
$ago = function ($d) { if (!$d) return ''; $n = (int)floor((time() - strtotime($d)) / 86400); return $n <= 0 ? 'today' : ($n === 1 ? '1 day ago' : "$n days ago"); };
$show = function ($field, $value, $cls = '') use ($h, $isLink) {
    if ($value === null || $value === '') return '<span class="ui-sub">empty</span>';
    if ($isLink($field, $value) && preg_match('~^https?://~', $value)) {
        $img = preg_match('/photo|image/i', $field);
        return '<a href="' . $h($value) . '" target="_blank" rel="noopener" class="' . $cls . '">' . ($img ? '<i class="bi bi-image"></i> View photo' : '<i class="bi bi-paperclip"></i> Open file') . '</a>';
    }
    return '<span class="' . $cls . '">' . $h($value) . '</span>';
};
?>
<!doctype html>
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
    <?= ui_css() ?>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?= ui_nav('worklist', 'hrms_worklist.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats mb-3">
                <a class="rm-stat text-decoration-none <?= $tab === 'hrms' ? 'hl' : '' ?>" href="?tab=hrms"><div class="k">Associate changes</div><div class="v"><?= $waitH ?></div><div class="n">waiting for review</div></a>
                <a class="rm-stat text-decoration-none <?= $tab === 'student' ? 'hl' : '' ?>" href="?tab=student"><div class="k">Student changes</div><div class="v"><?= $waitS ?></div><div class="n">waiting for review</div></a>
                <div class="rm-stat"><div class="k">Oldest waiting</div><div class="v" style="font-size:1.2rem"><?= $oldest ? $h($ago($oldest)) : '–' ?></div><div class="n">associate request</div></div>
                <div class="rm-stat"><div class="k">Reviewed this week</div><div class="v"><?= $doneWeek ?></div><div class="n">approved or rejected</div></div>
            </div>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="?tab=<?= $tab ?>&view=waiting" class="<?= $view === 'waiting' ? 'on' : '' ?>">Waiting<span class="cnt"><?= $tab === 'hrms' ? $waitH : $waitS ?></span></a>
                    <a href="?tab=<?= $tab ?>&view=done" class="<?= $view === 'done' ? 'on' : '' ?>">Recently reviewed</a>
                    <span class="ms-auto d-flex align-items-center gap-2 py-2">
                        <a href="?tab=hrms&view=<?= $view ?>" class="btn btn-sm <?= $tab === 'hrms' ? 'btn-primary text-white' : 'btn-light' ?>" style="border:0;padding:4px 10px;border-bottom:0">Associates</a>
                        <a href="?tab=student&view=<?= $view ?>" class="btn btn-sm <?= $tab === 'student' ? 'btn-primary text-white' : 'btn-light' ?>" style="border:0;padding:4px 10px;border-bottom:0">Students</a>
                    </span>
                </div>
                <div class="ui-bar">
                    <div class="input-group input-group-sm" style="max-width:300px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Name, ID or field"></div>
                    <?php if ($view === 'waiting' && $isAdmin && $rows): ?><label class="form-check mb-0 ms-2 ui-sub"><input class="form-check-input" type="checkbox" id="all"> Select all shown</label><?php endif; ?>
                    <span class="ui-sub ms-auto" id="shown"></span>
                </div>

                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-check2-circle"></i><?= $view === 'waiting' ? 'Nothing waiting. All caught up.' : 'Nothing reviewed yet.' ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="ui-t" id="tbl">
                            <thead><tr>
                                <?php if ($view === 'waiting' && $isAdmin): ?><th style="width:34px"></th><?php endif; ?>
                                <th><?= $tab === 'hrms' ? 'Associate' : 'Student' ?></th><th>Field</th><th>Now</th><th>Requested</th><th><?= $view === 'waiting' ? 'Asked' : 'Decision' ?></th>
                                <?php if ($view === 'waiting' && $isAdmin): ?><th></th><?php endif; ?>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    $field = $tab === 'hrms' ? $r['fieldname'] : $r['field_name'];
                                    $name = $tab === 'hrms' ? $r['fullname'] : $r['studentname'];
                                    $pid = $tab === 'hrms' ? $r['associatenumber'] : $r['student_id'];
                                    $info = $tab === 'hrms' ? $r['position'] : trim(($r['class'] ? 'Class ' . $r['class'] : '') . ($r['category'] ? ' · ' . $r['category'] : ''), ' ·');
                                ?>
                                    <tr data-id="<?= (int)$r['workflow_id'] ?>" data-q="<?= $h(strtolower($name . ' ' . $pid . ' ' . $field . ' ' . $label($field))) ?>">
                                        <?php if ($view === 'waiting' && $isAdmin): ?><td><input type="checkbox" class="form-check-input pick" value="<?= (int)$r['workflow_id'] ?>" aria-label="Select"></td><?php endif; ?>
                                        <td><div class="ui-who"><span class="ui-av"><?= $h(mb_strtoupper(mb_substr(trim((string)$name), 0, 1))) ?><?php if ($tab === 'hrms' && !empty($r['cur_photo']) && preg_match('~^https?://~', $r['cur_photo'])): ?><img src="<?= $h($r['cur_photo']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span>
                                            <div><b><?= $h($name) ?></b><div class="ui-sub"><?= $h($pid) ?><?= $info ? ' · ' . $h($info) : '' ?></div></div></div></td>
                                        <td><b><?= $h($label($field)) ?></b><div class="ui-sub">#<?= (int)$r['workflow_id'] ?></div></td>
                                        <td><?= $show($field, $r['current_value'] ?? null, 'ui-old') ?></td>
                                        <td><?= $show($field, $r['submitted_value'], 'ui-new') ?></td>
                                        <?php if ($view === 'waiting'): ?>
                                            <td class="ui-sub" style="white-space:nowrap"><?= $h($ago($r['submission_timestamp'])) ?><br><?= $h(date('d M Y, h:i A', strtotime($r['submission_timestamp']))) ?><?= $tab === 'student' && $r['submitter_name'] ? '<br>by ' . $h($r['submitter_name']) : '' ?></td>
                                        <?php else: ?>
                                            <td><span class="rm-pill <?= $r['reviewer_status'] === 'Approved' ? 'ok' : 'bad' ?>"><?= $h($r['reviewer_status']) ?></span>
                                                <div class="ui-sub"><?= $h($r['reviewer_name'] ?: $r['reviewer_id']) ?><?= $r['reviewed_on'] ? ' · ' . $h(date('d M Y', strtotime($r['reviewed_on']))) : '' ?></div>
                                                <?= $r['remarks'] ? '<div class="ui-sub">“' . $h(mb_strimwidth((string)$r['remarks'], 0, 70, '…')) . '”</div>' : '' ?></td>
                                        <?php endif; ?>
                                        <?php if ($view === 'waiting' && $isAdmin): ?>
                                            <td class="text-end" style="white-space:nowrap">
                                                <button type="button" class="btn btn-sm btn-light text-success js-one" data-a="Approved" title="Approve"><i class="bi bi-check-lg"></i></button>
                                                <button type="button" class="btn btn-sm btn-light text-danger js-one" data-a="Rejected" title="Reject"><i class="bi bi-x-lg"></i></button>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty py-4" id="noHit" hidden>Nothing matches your search.</div>
                    <?php if (!$isAdmin && $view === 'waiting'): ?><div class="ui-sub p-3 border-top">Only Admin can approve or reject these requests.</div><?php endif; ?>
                <?php endif; ?>

                <?php if ($view === 'waiting' && $isAdmin): ?>
                    <div class="ui-sel" id="selBar"><b id="selN">0 selected</b><span class="ms-auto"></span>
                        <button type="button" class="btn btn-sm btn-success js-bulk" data-a="Approved"><i class="bi bi-check-lg"></i> Approve</button>
                        <button type="button" class="btn btn-sm btn-danger js-bulk" data-a="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                        <button type="button" class="btn btn-sm btn-light" id="selClear">Clear</button></div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <div class="modal fade" id="rvModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" class="modal-content" id="rvForm">
                    <input type="hidden" name="bulk_action_type" value="<?= $tab ?>">
                    <input type="hidden" name="selected_ids" id="rvIds">
                    <input type="hidden" name="bulk_action" id="rvAction">
                    <div class="modal-header"><h5 class="modal-title" id="rvTitle">Review</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <div class="ui-sub mb-2" id="rvInfo"></div>
                        <label class="form-label small fw-semibold" for="rvRemarks">Remarks *</label>
                        <textarea class="form-control" name="bulk_remarks" id="rvRemarks" rows="3" required maxlength="500"></textarea>
                        <div class="d-flex gap-1 flex-wrap mt-2" id="rvQuick"></div>
                        <?php if ($tab === 'hrms'): ?><div class="ui-sub mt-2"><i class="bi bi-envelope"></i> Each associate gets one email with their decisions.</div><?php endif; ?>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="rvGo">Save</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const rows = [...document.querySelectorAll('#tbl tbody tr')], q = document.getElementById('q'), shown = document.getElementById('shown');
            const apply = () => {
                const t = q.value.trim().toLowerCase(); let n = 0;
                rows.forEach(r => { r.hidden = !!t && !r.dataset.q.includes(t); n += !r.hidden; });
                shown.textContent = rows.length ? (t ? `${n} of ${rows.length}` : `${rows.length} shown`) : '';
                const nh = document.getElementById('noHit'); if (nh) nh.hidden = !rows.length || n > 0;
            };
            q.addEventListener('input', apply); apply();

            const modalEl = document.getElementById('rvModal');
            if (!modalEl) return;
            const modal = new bootstrap.Modal(modalEl), bar = document.getElementById('selBar');
            const picks = () => [...document.querySelectorAll('.pick:checked')].filter(c => !c.closest('tr').hidden);
            const sync = () => { const n = picks().length; bar.classList.toggle('show', n > 0); document.getElementById('selN').textContent = n + ' selected'; };
            document.querySelectorAll('.pick').forEach(c => c.addEventListener('change', sync));
            const all = document.getElementById('all');
            all && all.addEventListener('change', () => { rows.forEach(r => { if (!r.hidden) r.querySelector('.pick').checked = all.checked; }); sync(); });
            document.getElementById('selClear').onclick = () => { document.querySelectorAll('.pick').forEach(c => c.checked = false); if (all) all.checked = false; sync(); };
            const QUICK = { Approved: ['Verified', 'Approved as requested', 'Document checked'], Rejected: ['Document not clear', 'Details do not match the records', 'Please submit again with proof'] };
            const open = (ids, a) => {
                document.getElementById('rvIds').value = ids.join(',');
                document.getElementById('rvAction').value = a;
                document.getElementById('rvTitle').textContent = (a === 'Approved' ? 'Approve ' : 'Reject ') + ids.length + ' request' + (ids.length === 1 ? '' : 's');
                document.getElementById('rvInfo').textContent = a === 'Approved' ? 'The new values will be saved to the profile.' : 'The profile stays as it is.';
                const go = document.getElementById('rvGo'); go.className = 'btn ' + (a === 'Approved' ? 'btn-success' : 'btn-danger'); go.textContent = a === 'Approved' ? 'Approve' : 'Reject';
                const rm = document.getElementById('rvRemarks'); rm.value = '';
                document.getElementById('rvQuick').innerHTML = QUICK[a].map(t => `<button type="button" class="btn btn-sm btn-light">${t}</button>`).join('');
                document.querySelectorAll('#rvQuick button').forEach(b => b.onclick = () => { rm.value = b.textContent; rm.focus(); });
                modal.show(); setTimeout(() => rm.focus(), 300);
            };
            document.querySelectorAll('.js-one').forEach(b => b.onclick = () => open([b.closest('tr').dataset.id], b.dataset.a));
            document.querySelectorAll('.js-bulk').forEach(b => b.onclick = () => { const ids = picks().map(c => c.value); if (ids.length) open(ids, b.dataset.a); });
            document.getElementById('rvForm').addEventListener('submit', () => { const g = document.getElementById('rvGo'); g.disabled = true; g.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…'; });
        })();
    </script>
</body>

</html>
