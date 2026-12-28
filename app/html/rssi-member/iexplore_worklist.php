<?php
/*
 * iExplore worklist – external course scores sent by associates (external_exam_scores) for Admin review.
 * Approve → the score is added to wbt_status (as before). Reject → the associate gets the
 * "external_course_reject" email (as before). Only the latest request per associate + course is shown.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_status'])) {
    $status = $_POST['bulk_status'] === 'Approved' ? 'approved' : ($_POST['bulk_status'] === 'Rejected' ? 'rejected' : '');
    $remarks = trim((string)($_POST['bulk_remarks'] ?? ''));
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['selected_ids'] ?? ''))))));
    if (!$isAdmin) { $_SESSION['wl_msg'] = ['bad', 'Only Admin can review these requests.']; header('Location: iexplore_worklist.php'); exit; }
    if (!$status || !$ids || $remarks === '') { $_SESSION['wl_msg'] = ['bad', 'Choose at least one request, the decision and a remark.']; header('Location: iexplore_worklist.php'); exit; }

    $done = 0; $skipped = 0; $mails = [];
    pg_query($con, 'BEGIN');
    foreach ($ids as $id) {
        $r = pg_fetch_assoc(pg_query_params($con, "SELECT e.*, m.fullname, m.email, w.coursename FROM external_exam_scores e
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.associate_number LEFT JOIN wbt w ON w.courseid = e.course_id
            WHERE e.id = $1 AND (e.status IS NULL OR e.status = 'pending') FOR UPDATE OF e", [$id]));
        if (!$r) { $skipped++; continue; }
        if ($status === 'approved') {
            pg_query_params($con, "INSERT INTO wbt_status (associatenumber, courseid, timestamp, f_score, email) VALUES ($1, $2, $3, $4, $5)",
                [$r['associate_number'], $r['course_id'], $r['completion_date'], (float)$r['score'] / 100, $r['email']]);
        }
        pg_query_params($con, "UPDATE external_exam_scores SET status = $1, reviewed_by = $2, reviewed_on = NOW(), remarks = $3 WHERE id = $4", [$status, $associatenumber, $remarks, $id]);
        if ($status === 'rejected' && !empty($r['email'])) $mails[] = $r;
        $done++;
    }
    pg_query($con, 'COMMIT');
    foreach ($mails as $r) {
        @sendEmail("external_course_reject", [
            "courseId" => $r['course_id'], "coursename" => $r['coursename'], "applicantid" => $r['associate_number'], "name" => $r['fullname'],
            "date" => date('Y-m-d H:i:s'), "remarks" => $remarks, "score" => $r['score'], "doclink" => $r['supporting_file'],
        ], $r['email'], false);
    }
    $_SESSION['wl_msg'] = ['ok', "$done request" . ($done === 1 ? '' : 's') . " $status." . ($skipped ? " $skipped were already reviewed and were left as they are." : '')];
    header('Location: iexplore_worklist.php');
    exit;
}

$view = ($_GET['view'] ?? '') === 'done' ? 'done' : 'waiting';
$rows = pg_fetch_all(pg_query($con, $view === 'waiting' ? "
    WITH ranked AS (
        SELECT e.*, m.fullname, m.photo, w.coursename, w.passingmarks,
               ROW_NUMBER() OVER (PARTITION BY e.course_id, e.associate_number ORDER BY e.submission_time DESC) AS rn
        FROM external_exam_scores e
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.associate_number
        LEFT JOIN wbt w ON w.courseid = e.course_id)
    SELECT * FROM ranked WHERE rn = 1 AND (status IS NULL OR status = 'pending') ORDER BY submission_time" : "
    SELECT e.*, m.fullname, m.photo, w.coursename, w.passingmarks, r.fullname AS reviewer_name
    FROM external_exam_scores e
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = e.associate_number
    LEFT JOIN wbt w ON w.courseid = e.course_id
    LEFT JOIN rssimyaccount_members r ON r.associatenumber = e.reviewed_by
    WHERE e.status IN ('approved', 'rejected') ORDER BY e.reviewed_on DESC NULLS LAST LIMIT 150")) ?: [];
$st = pg_fetch_assoc(pg_query($con, "SELECT COUNT(*) FILTER (WHERE status IS NULL OR status = 'pending') AS waiting,
    COUNT(*) FILTER (WHERE status = 'approved' AND reviewed_on >= NOW() - INTERVAL '30 days') AS ok30,
    COUNT(*) FILTER (WHERE status = 'rejected' AND reviewed_on >= NOW() - INTERVAL '30 days') AS bad30 FROM external_exam_scores")) ?: [];
$msg = $_SESSION['wl_msg'] ?? null;
unset($_SESSION['wl_msg']);
$ago = function ($d) { if (!$d) return ''; $n = (int)floor((time() - strtotime($d)) / 86400); return $n <= 0 ? 'today' : ($n === 1 ? '1 day ago' : "$n days ago"); };
$preview = function ($url) {
    if (preg_match('~drive\.google\.com/.*?(?:/d/|[?&]id=)([A-Za-z0-9_-]+)~', (string)$url, $m)) return 'https://drive.google.com/file/d/' . $m[1] . '/preview';
    return (string)$url;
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
    <style>
        .ix-score { font-weight: 700; font-size: 1rem; }
        .ix-bar { height: 5px; width: 90px; background: #eef1f5; border-radius: 5px; overflow: hidden; margin-top: 4px; }
        .ix-bar i { display: block; height: 100%; }
        #fileFrame { width: 100%; height: 75vh; border: 0; }
    </style>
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
            <?= ui_nav('worklist', 'iexplore_worklist.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat <?= ($st['waiting'] ?? 0) ? 'hl' : '' ?>"><div class="k">Waiting for review</div><div class="v"><?= (int)($st['waiting'] ?? 0) ?></div><div class="n">external course scores</div></div>
                <div class="rm-stat"><div class="k">Approved</div><div class="v"><?= (int)($st['ok30'] ?? 0) ?></div><div class="n">last 30 days</div></div>
                <div class="rm-stat"><div class="k">Rejected</div><div class="v"><?= (int)($st['bad30'] ?? 0) ?></div><div class="n">last 30 days</div></div>
            </div>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="?view=waiting" class="<?= $view === 'waiting' ? 'on' : '' ?>">Waiting<span class="cnt"><?= (int)($st['waiting'] ?? 0) ?></span></a>
                    <a href="?view=done" class="<?= $view === 'done' ? 'on' : '' ?>">Recently reviewed</a>
                </div>
                <div class="ui-bar">
                    <div class="input-group input-group-sm" style="max-width:300px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Name, ID or course"></div>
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
                                <th>Associate</th><th>Course</th><th>Score</th><th>Completed</th><th>Proof</th><th><?= $view === 'waiting' ? 'Sent' : 'Decision' ?></th>
                                <?php if ($view === 'waiting' && $isAdmin): ?><th></th><?php endif; ?>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r): $sc = (float)$r['score']; $pass = $r['passingmarks'] !== null && $r['passingmarks'] !== '' ? (float)$r['passingmarks'] : null; $ok = $pass === null || $sc >= $pass; ?>
                                    <tr data-id="<?= (int)$r['id'] ?>" data-q="<?= $h(strtolower($r['fullname'] . ' ' . $r['associate_number'] . ' ' . $r['coursename'] . ' ' . $r['course_id'])) ?>">
                                        <?php if ($view === 'waiting' && $isAdmin): ?><td><input type="checkbox" class="form-check-input pick" value="<?= (int)$r['id'] ?>" aria-label="Select"></td><?php endif; ?>
                                        <td><div class="ui-who"><span class="ui-av"><?= $h(mb_strtoupper(mb_substr(trim((string)$r['fullname']), 0, 1))) ?><?php if (!empty($r['photo']) && preg_match('~^https?://~', $r['photo'])): ?><img src="<?= $h($r['photo']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span>
                                            <div><b><?= $h($r['fullname'] ?: $r['associate_number']) ?></b><div class="ui-sub"><?= $h($r['associate_number']) ?></div></div></div></td>
                                        <td><b><?= $h($r['coursename'] ?: $r['course_id']) ?></b><div class="ui-sub"><?= $h($r['course_id']) ?> · request #<?= (int)$r['id'] ?></div></td>
                                        <td><span class="ix-score <?= $ok ? 'text-success' : 'text-danger' ?>"><?= $h(rtrim(rtrim(number_format($sc, 2), '0'), '.')) ?>%</span>
                                            <div class="ix-bar"><i style="width:<?= max(0, min(100, $sc)) ?>%;background:<?= $ok ? '#16a34a' : '#dc2626' ?>"></i></div>
                                            <?= $pass !== null ? '<div class="ui-sub">pass mark ' . $h(rtrim(rtrim(number_format($pass, 2), '0'), '.')) . '%</div>' : '' ?></td>
                                        <td style="white-space:nowrap"><?= $r['completion_date'] ? $h(date('d M Y', strtotime($r['completion_date']))) : '–' ?></td>
                                        <td><?php if ($r['supporting_file']): ?><button type="button" class="btn btn-sm btn-light js-file" data-src="<?= $h($preview($r['supporting_file'])) ?>" data-url="<?= $h($r['supporting_file']) ?>"><i class="bi bi-file-earmark-text"></i> View</button><?php else: ?><span class="ui-sub">none</span><?php endif; ?></td>
                                        <?php if ($view === 'waiting'): ?>
                                            <td class="ui-sub" style="white-space:nowrap"><?= $h($ago($r['submission_time'])) ?><br><?= $h(date('d M Y, h:i A', strtotime($r['submission_time']))) ?></td>
                                        <?php else: ?>
                                            <td><span class="rm-pill <?= $r['status'] === 'approved' ? 'ok' : 'bad' ?>"><?= $h(ucfirst($r['status'])) ?></span>
                                                <div class="ui-sub"><?= $h($r['reviewer_name'] ?: $r['reviewed_by']) ?><?= $r['reviewed_on'] ? ' · ' . $h(date('d M Y', strtotime($r['reviewed_on']))) : '' ?></div>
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

    <div class="modal fade" id="fileModal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-centered"><div class="modal-content">
            <div class="modal-header py-2"><h6 class="modal-title">Proof</h6><a class="btn btn-sm btn-light ms-auto me-2" id="fileOpen" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open in new tab</a><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body p-0"><iframe id="fileFrame" allow="autoplay"></iframe></div>
        </div></div>
    </div>

    <?php if ($isAdmin): ?>
        <div class="modal fade" id="rvModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" class="modal-content" id="rvForm">
                    <input type="hidden" name="selected_ids" id="rvIds">
                    <input type="hidden" name="bulk_status" id="rvAction">
                    <div class="modal-header"><h5 class="modal-title" id="rvTitle">Review</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <div class="ui-sub mb-2" id="rvInfo"></div>
                        <label class="form-label small fw-semibold" for="rvRemarks">Remarks *</label>
                        <textarea class="form-control" name="bulk_remarks" id="rvRemarks" rows="3" required maxlength="500"></textarea>
                        <div class="d-flex gap-1 flex-wrap mt-2" id="rvQuick"></div>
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

            const fm = new bootstrap.Modal('#fileModal');
            document.querySelectorAll('.js-file').forEach(b => b.onclick = () => { document.getElementById('fileFrame').src = b.dataset.src; document.getElementById('fileOpen').href = b.dataset.url; fm.show(); });
            document.getElementById('fileModal').addEventListener('hidden.bs.modal', () => document.getElementById('fileFrame').src = 'about:blank');

            const modalEl = document.getElementById('rvModal');
            if (!modalEl) return;
            const modal = new bootstrap.Modal(modalEl), bar = document.getElementById('selBar');
            const picks = () => [...document.querySelectorAll('.pick:checked')].filter(c => !c.closest('tr').hidden);
            const sync = () => { const n = picks().length; bar.classList.toggle('show', n > 0); document.getElementById('selN').textContent = n + ' selected'; };
            document.querySelectorAll('.pick').forEach(c => c.addEventListener('change', sync));
            const all = document.getElementById('all');
            all && all.addEventListener('change', () => { rows.forEach(r => { if (!r.hidden) r.querySelector('.pick').checked = all.checked; }); sync(); });
            document.getElementById('selClear').onclick = () => { document.querySelectorAll('.pick').forEach(c => c.checked = false); if (all) all.checked = false; sync(); };
            const QUICK = { Approved: ['Certificate verified', 'Score matches the certificate'], Rejected: ['Certificate not clear', 'Score does not match the certificate', 'Not a valid certificate for this course'] };
            const open = (ids, a) => {
                document.getElementById('rvIds').value = ids.join(',');
                document.getElementById('rvAction').value = a;
                document.getElementById('rvTitle').textContent = (a === 'Approved' ? 'Approve ' : 'Reject ') + ids.length + ' score' + (ids.length === 1 ? '' : 's');
                document.getElementById('rvInfo').textContent = a === 'Approved' ? 'The score is added to the associate\'s iExplore record.' : 'The associate gets an email with your remarks.';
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
