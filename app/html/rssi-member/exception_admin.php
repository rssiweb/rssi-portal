<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$plain = fn($v) => html_entity_decode((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role == 'Admin');

$curStart = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0);
$years = [];
for ($y = $curStart; $y > $curStart - 5; $y--) $years[] = $y . '-' . ($y + 1);

/* ------------------------------------------------------------ bulk review (Admin) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_status'])) {
    $back = 'exception_admin.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    $status = $_POST['bulk_status'];
    $ids = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['selected_ids'] ?? ''))), 'strlen'));
    if (!$isAdmin) $_SESSION['ex_flash'] = ['err', 'Only an Admin can review exceptions.'];
    elseif (!$ids || !in_array($status, ['Approved', 'Rejected'], true)) $_SESSION['ex_flash'] = ['err', 'Pick at least one request and a decision.'];
    else {
        $remarks = trim((string)($_POST['bulk_remarks'] ?? ''));
        $arr = '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $ids)) . '}';
        // Only requests that are still open get changed
        $r = pg_query_params($con, "UPDATE exception_requests SET status = $1, reviewer_id = $2, reviewer_status_updated_on = NOW(), reviewer_remarks = $3
            WHERE id::text = ANY($4::text[]) AND COALESCE(status, '') NOT IN ('Approved', 'Rejected') RETURNING id", [$status, $associatenumber, $remarks, $arr]);
        $done = $r ? array_column(pg_fetch_all($r) ?: [], 'id') : [];
        if ($done) {
            $arr2 = '{' . implode(',', array_map(fn($v) => '"' . $v . '"', $done)) . '}';
            $rows = pg_query_params($con, "SELECT e.id, e.submitted_by, e.exception_type, e.reason, e.start_date_time, e.end_date_time, e.status, e.reviewer_remarks, m.email, m.fullname
                FROM exception_requests e LEFT JOIN rssimyaccount_members m ON e.submitted_by = m.associatenumber WHERE e.id::text = ANY($1::text[])", [$arr2]);
            while ($rows && ($row = pg_fetch_assoc($rows))) {
                if (empty($row['email'])) continue;
                $dt = $row['start_date_time'] ?: $row['end_date_time'];
                sendEmail("exception_notify", [
                    "id" => $row['id'], "submitted_by" => $row['submitted_by'], "fullname" => $row['fullname'], "exception_type" => $row['exception_type'],
                    "reason" => $row['reason'], "date_time" => $dt ? date("d/m/Y g:i a", strtotime($dt)) : '', "exception_status" => strtoupper($row['status']), "reviewer_remarks" => $row['reviewer_remarks'],
                ], $row['email'], false);
            }
        }
        $skipped = count($ids) - count($done);
        $_SESSION['ex_flash'] = $done
            ? ['ok', count($done) . ' request' . (count($done) === 1 ? '' : 's') . ' ' . strtolower($status) . '. The associates have been emailed.' . ($skipped ? " $skipped " . ($skipped === 1 ? 'was' : 'were') . " already decided and left as is." : '')]
            : ['err', 'Nothing changed. Those requests already had a decision.'];
    }
    header('Location: ' . $back);
    exit;
}
$flash = $_SESSION['ex_flash'] ?? null;
unset($_SESSION['ex_flash']);

/* ------------------------------------------------------------ list */
$exId = trim((string)($_GET['exception_id'] ?? $_POST['exception_id'] ?? ''));
$appId = $isAdmin ? strtoupper(trim((string)($_GET['applicant_id'] ?? $_POST['applicant_id'] ?? ''))) : '';
$lyear = $_GET['lyear'] ?? $_POST['lyear'] ?? $years[0];
if (!preg_match('/^(\d{4})-(\d{4})$/', $lyear, $m) || (int)$m[2] !== (int)$m[1] + 1) $lyear = $years[0];
if (!in_array($lyear, $years, true)) $years[] = $lyear;

$where = [];
$params = [];
$add = function ($sql, $v) use (&$where, &$params) { $params[] = $v; $where[] = str_replace('?', '$' . count($params), $sql); };
if (!$isAdmin) $add('e.submitted_by = ?', $associatenumber);
if ($exId !== '') {
    $add('e.id::text = ?', $exId);                       // an ID search ignores the other filters
} else {
    if ($appId !== '') $add('e.submitted_by = ?', $appId);
    [$a, $b] = explode('-', $lyear);
    $add('e.submitted_on >= ?::date', "$a-04-01");
    $add("e.submitted_on < (?::date + 1)", "$b-03-31");
}
$r = pg_query_params($con, "SELECT e.*, COALESCE(m.fullname, s.studentname) AS person, rv.fullname AS reviewer_name
    FROM exception_requests e
    LEFT JOIN rssimyaccount_members m ON e.submitted_by = m.associatenumber
    LEFT JOIN rssimyprofile_student s ON e.submitted_by = s.student_id
    LEFT JOIN rssimyaccount_members rv ON e.reviewer_id = rv.associatenumber
    WHERE " . (implode(' AND ', $where) ?: 'TRUE') . " ORDER BY e.submitted_on DESC NULLS LAST", $params);
$rows = $r ? (pg_fetch_all($r) ?: []) : [];

$grp = fn($s) => in_array($s, ['Approved', 'Rejected'], true) ? $s : 'Pending';
$count = ['all' => count($rows), 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
foreach ($rows as $x) $count[$grp($x['status'])]++;
$pill = fn($s) => '<span class="rm-pill ' . (['Approved' => 'ok', 'Rejected' => 'bad'][$s] ?? 'wait') . '">' . htmlspecialchars($s ?: 'Pending') . '</span>';
$dt = fn($v) => $v ? date('d M Y, g:i a', strtotime($v)) : '';
$nice = fn($v) => ucfirst(str_replace(['-', '_'], ' ', (string)($v ?? '')));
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
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .ex-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .ex-bar .form-select, .ex-bar .form-control { width: auto; }
        .ex-seg { display: inline-flex; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 3px; }
        .ex-seg button { border: 0; background: none; padding: 5px 12px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: #5f6368; }
        .ex-seg button.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ex-seg button .n { color: #9aa0a6; font-weight: 500; margin-left: 3px; }
        .ex-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 6px 18px; }
        .ex-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .ex-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .ex-t td { padding: 11px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .ex-t tr:last-child td { border-bottom: 0; }
        .ex-t tr.pick { cursor: pointer; }
        .ex-t tr.sel td { background: #f5f8ff; }
        .ex-t .b { font-weight: 600; }
        .ex-reason { max-width: 320px; }
        .ex-reason.clip { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .ex-more { font-size: .78rem; border: 0; background: none; padding: 0; color: var(--rm-brand); }
        .ex-tray { position: sticky; bottom: 14px; z-index: 5; display: flex; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 14px; margin-top: 12px; box-shadow: 0 8px 24px rgba(15, 23, 42, .2); }
        .ex-tray .btn-light { background: #fff; }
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
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><i class="bi <?= $flash[0] === 'ok' ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat <?= $count['Pending'] ? 'hl' : '' ?>"><i class="bi bi-hourglass-split"></i><div class="k">Waiting for review</div><div class="v"><?= $count['Pending'] ?></div><div class="n"><?= $isAdmin ? 'Tick rows to approve or reject' : 'An Admin will review these' ?></div></div>
                <div class="rm-stat"><i class="bi bi-check2-circle"></i><div class="k">Approved</div><div class="v"><?= $count['Approved'] ?></div><div class="n">In this view</div></div>
                <div class="rm-stat"><i class="bi bi-x-circle"></i><div class="k">Rejected</div><div class="v"><?= $count['Rejected'] ?></div><div class="n">In this view</div></div>
                <div class="rm-stat"><i class="bi bi-list-ul"></i><div class="k">All requests</div><div class="v"><?= $count['all'] ?></div><div class="n"><?= $exId !== '' ? 'Exception ' . $h($exId) : 'Year ' . $h($lyear) ?></div></div>
            </div>

            <form method="GET" class="ex-bar">
                <select name="lyear" class="form-select form-select-sm" aria-label="Year" <?= $exId !== '' ? 'disabled' : '' ?>>
                    <?php foreach ($years as $y): ?><option value="<?= $h($y) ?>" <?= $y === $lyear ? 'selected' : '' ?>>Year <?= $h($y) ?></option><?php endforeach; ?>
                </select>
                <?php if ($isAdmin): ?><input name="applicant_id" class="form-control form-control-sm" placeholder="Associate ID" value="<?= $h($appId) ?>" <?= $exId !== '' ? 'disabled' : '' ?>><?php endif; ?>
                <span class="rm-meta">or</span>
                <input name="exception_id" class="form-control form-control-sm" placeholder="Exception ID" value="<?= $h($exId) ?>">
                <button class="btn btn-light btn-sm"><i class="bi bi-search"></i> Search</button>
                <?php if ($exId !== '' || $appId !== '' || $lyear !== $years[0]): ?><a href="exception_admin.php" class="btn btn-link btn-sm">Clear</a><?php endif; ?>
                <div class="ex-seg ms-auto" id="tabs">
                    <?php foreach (['all' => 'All', 'Pending' => 'Pending', 'Approved' => 'Approved', 'Rejected' => 'Rejected'] as $k => $label): ?>
                        <button type="button" data-s="<?= $k ?>" class="<?= $k === ($count['Pending'] && $isAdmin ? 'Pending' : 'all') ? 'on' : '' ?>"><?= $label ?><span class="n"><?= $count[$k] ?></span></button>
                    <?php endforeach; ?>
                </div>
            </form>

            <div class="ex-card">
                <?php if (!$rows): ?>
                    <div class="rm-empty"><i class="bi bi-inbox"></i>No exception requests found.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="ex-t">
                            <thead><tr>
                                <?php if ($isAdmin): ?><th style="width:28px"><input type="checkbox" class="form-check-input" id="pickAll" title="Select all open requests shown"></th><?php endif; ?>
                                <th>Requested by</th><th>Exception</th><th>For</th><th>Reason</th><th>Status</th><th>Review</th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($rows as $x):
                                    $g = $grp($x['status']);
                                    $open = $g === 'Pending';
                                    $reason = trim($plain($x['reason']));
                                    $when = $x['start_date_time'] ?: $x['end_date_time']; ?>
                                    <tr data-s="<?= $g ?>" class="<?= $isAdmin && $open ? 'pick' : '' ?>">
                                        <?php if ($isAdmin): ?><td><?php if ($open): ?><input type="checkbox" class="form-check-input js-pick" value="<?= $h($x['id']) ?>" aria-label="Select request <?= $h($x['id']) ?>"><?php endif; ?></td><?php endif; ?>
                                        <td><div class="b"><?= $h($x['person'] ?: $x['submitted_by']) ?></div><div class="rm-meta"><?= $h($x['submitted_by']) ?> · #<?= $h($x['id']) ?></div></td>
                                        <td><?= $h($nice($x['sub_exception_type'] ?: $x['exception_type'])) ?><?php if ($x['sub_exception_type'] && $x['exception_type']): ?><div class="rm-meta"><?= $h($nice($x['exception_type'])) ?></div><?php endif; ?></td>
                                        <td style="white-space:nowrap"><?= $when ? $h($dt($when)) : '<span class="rm-meta">—</span>' ?><div class="rm-meta">Sent <?= $h($dt($x['submitted_on'])) ?></div></td>
                                        <td><?php if ($reason !== ''): ?><div class="ex-reason <?= mb_strlen($reason) > 90 ? 'clip' : '' ?>"><?= nl2br($h($reason)) ?></div><?php if (mb_strlen($reason) > 90): ?><button type="button" class="ex-more">Show more</button><?php endif; ?><?php else: ?><span class="rm-meta">—</span><?php endif; ?></td>
                                        <td><?= $pill($x['status']) ?></td>
                                        <td>
                                            <?php if ($x['reviewer_id']): ?>
                                                <?php if ($x['reviewer_remarks']): ?><div><?= $h($plain($x['reviewer_remarks'])) ?></div><?php endif; ?>
                                                <div class="rm-meta"><?= $h($x['reviewer_name'] ?: $x['reviewer_id']) ?><?= $x['reviewer_status_updated_on'] ? ' · ' . $h(date('d M Y', strtotime($x['reviewer_status_updated_on']))) : '' ?></div>
                                            <?php else: ?><span class="rm-meta">—</span><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty" id="noneHere" hidden><i class="bi bi-funnel"></i>No requests with this status.</div>
                <?php endif; ?>
            </div>

            <?php if ($isAdmin): ?>
                <div class="ex-tray" id="tray" hidden>
                    <b id="trayN">0 selected</b>
                    <button type="button" class="btn btn-link btn-sm text-white-50" id="trayClear">Clear</button>
                    <div class="ms-auto d-flex gap-2">
                        <button type="button" class="btn btn-light btn-sm js-decide" data-s="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                        <button type="button" class="btn btn-primary btn-sm js-decide" data-s="Approved"><i class="bi bi-check2"></i> Approve</button>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <div class="modal fade" id="reviewModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" class="modal-content">
                    <div class="modal-header"><h5 class="modal-title" id="rvTitle">Review</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="selected_ids" id="rvIds">
                        <input type="hidden" name="bulk_status" id="rvStatus">
                        <p class="mb-2" id="rvText"></p>
                        <label class="form-label" for="rvRemarks">Remarks <span class="rm-meta">(sent to the associate)</span></label>
                        <textarea class="form-control" name="bulk_remarks" id="rvRemarks" rows="3"></textarea>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="rvGo">Confirm</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const q = (s) => document.querySelector(s), qa = (s) => [...document.querySelectorAll(s)];
            const rows = qa('.ex-t tbody tr');
            const pickedVisible = () => qa('.js-pick:checked').filter(c => !c.closest('tr').hidden);
            function refresh() {
                rows.forEach(tr => tr.classList.toggle('sel', !!tr.querySelector('.js-pick:checked')));
                const n = qa('.js-pick:checked').length;
                if (q('#tray')) { q('#tray').hidden = n === 0; q('#trayN').textContent = n + ' selected'; }
                const vis = qa('.js-pick').filter(c => !c.closest('tr').hidden);
                if (q('#pickAll')) { q('#pickAll').checked = vis.length > 0 && vis.every(c => c.checked); q('#pickAll').disabled = vis.length === 0; }
            }
            function setTab(s) {
                qa('#tabs button').forEach(b => b.classList.toggle('on', b.dataset.s === s));
                let shown = 0;
                rows.forEach(tr => { const ok = s === 'all' || tr.dataset.s === s; tr.hidden = !ok; if (ok) shown++; if (!ok) { const c = tr.querySelector('.js-pick'); if (c) c.checked = false; } });
                if (q('#noneHere')) q('#noneHere').hidden = shown > 0;
                refresh();
            }
            qa('#tabs button').forEach(b => b.addEventListener('click', () => setTab(b.dataset.s)));
            setTab((q('#tabs button.on') || {}).dataset?.s || 'all');

            rows.forEach(tr => tr.addEventListener('click', e => {
                const c = tr.querySelector('.js-pick');
                if (!c || e.target.closest('input, a, button')) return;
                c.checked = !c.checked; refresh();
            }));
            qa('.js-pick').forEach(c => c.addEventListener('change', refresh));
            if (q('#pickAll')) q('#pickAll').addEventListener('change', e => { qa('.js-pick').forEach(c => { if (!c.closest('tr').hidden) c.checked = e.target.checked; }); refresh(); });
            if (q('#trayClear')) q('#trayClear').addEventListener('click', () => { qa('.js-pick').forEach(c => c.checked = false); refresh(); });
            qa('.ex-more').forEach(b => b.addEventListener('click', e => { e.stopPropagation(); const open = b.previousElementSibling.classList.toggle('clip'); b.textContent = open ? 'Show more' : 'Show less'; }));

            qa('.js-decide').forEach(b => b.addEventListener('click', () => {
                const ids = qa('.js-pick:checked').map(c => c.value);
                if (!ids.length) return;
                const s = b.dataset.s;
                q('#rvIds').value = ids.join(',');
                q('#rvStatus').value = s;
                q('#rvTitle').textContent = (s === 'Approved' ? 'Approve ' : 'Reject ') + ids.length + ' request' + (ids.length === 1 ? '' : 's');
                q('#rvText').textContent = 'Each associate gets an email with your decision.';
                q('#rvGo').textContent = s === 'Approved' ? 'Approve' : 'Reject';
                q('#rvGo').className = 'btn ' + (s === 'Approved' ? 'btn-primary' : 'btn-danger');
                
                q('#rvRemarks').placeholder = s === 'Rejected' ? 'Why it was rejected' : 'Optional';
                bootstrap.Modal.getOrCreateInstance(q('#reviewModal')).show();
            }));
        })();
    </script>
</body>

</html>
