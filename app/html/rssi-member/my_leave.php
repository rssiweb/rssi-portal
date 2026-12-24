<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/leave_balance.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$years = lv_year_options(5);
$lyear = $_GET['year'] ?? $_POST['adj_academicyear'] ?? lv_current_year();
if (!preg_match('/^\d{4}-\d{4}$/', $lyear)) $lyear = lv_current_year();
if (!in_array($lyear, $years, true)) $years[] = $lyear;

$r = pg_query_params($con, "SELECT l.*, REPLACE(l.doc, 'view', 'preview') AS docp, r.fullname AS reviewer_fullname
    FROM leavedb_leavedb l
    LEFT JOIN rssimyaccount_members r ON l.reviewer_id = r.associatenumber
    WHERE l.applicantid = $1 AND l.lyear = $2
    ORDER BY l.timestamp DESC NULLS LAST", [$associatenumber, $lyear]);
$rows = $r ? (pg_fetch_all($r) ?: []) : [];

$bal = lv_balance($con, $associatenumber, $lyear);
$count = ['all' => count($rows), 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
$daysTaken = 0;
foreach ($rows as $x) {
    $s = $x['status'] ?: 'Pending';
    $k = $s === 'Under review' ? 'Pending' : $s;
    if (isset($count[$k])) $count[$k]++;
    if ($s !== 'Rejected') $daysTaken += (float)$x['days'];
}
// Comments were saved HTML-escaped; decode once so they don't show as &amp;
$plain = fn($v) => html_entity_decode((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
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
        .ml-bar { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
        .ml-seg { display: inline-flex; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 3px; }
        .ml-seg button { border: 0; background: none; padding: 5px 12px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: #5f6368; }
        .ml-seg button.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .ml-seg button .n { color: #9aa0a6; font-weight: 500; margin-left: 3px; }
        .ml-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 6px 18px; }
        .ml-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .ml-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .ml-t td { padding: 11px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .ml-t tr:last-child td { border-bottom: 0; }
        .ml-t .d { font-weight: 600; white-space: nowrap; }
        .ml-note { max-width: 300px; color: #374151; }
        .ml-note.clip { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .ml-more { font-size: .78rem; border: 0; background: none; padding: 0; color: var(--rm-brand); }
        .ml-doc { border: 1px solid var(--rm-line); background: #fff; border-radius: 8px; padding: 3px 9px; font-size: .78rem; color: #374151; white-space: nowrap; }
        .ml-doc:hover { background: var(--rm-brand-soft); color: var(--rm-brand); border-color: #cfdcf8; }
        @media (max-width: 767px) {
            .ml-t thead { display: none; }
            .ml-t tr { display: block; padding: 10px 0; border-bottom: 1px solid #eef1f5; }
            .ml-t td { display: block; border: 0; padding: 2px 0; }
        }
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
            <div class="rm-stats">
                <?php foreach ([['Sick leave left', 'sl', 'bi-thermometer-half'], ['Casual leave left', 'cl', 'bi-sun']] as [$label, $k, $icon]): ?>
                    <div class="rm-stat">
                        <i class="bi <?= $icon ?>"></i>
                        <div class="k"><?= $label ?></div>
                        <div class="v"><?= lv_num($bal[$k]) ?></div>
                        <div class="n"><?= lv_num($bal[$k . '_used']) ?> used of <?= lv_num($bal[$k . '_credit']) ?> credited</div>
                    </div>
                <?php endforeach; ?>
                <div class="rm-stat">
                    <i class="bi bi-calendar-check"></i>
                    <div class="k">Days taken</div>
                    <div class="v"><?= lv_num($daysTaken) ?></div>
                    <div class="n">All leave types, not counting rejected</div>
                </div>
                <div class="rm-stat <?= $count['Pending'] ? 'hl' : '' ?>">
                    <i class="bi bi-hourglass-split"></i>
                    <div class="k">Waiting for decision</div>
                    <div class="v"><?= $count['Pending'] ?></div>
                    <div class="n"><?= $count['Pending'] ? 'Your supervisor will review these' : 'Nothing pending' ?></div>
                </div>
            </div>

            <div class="ml-bar">
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <form method="GET" class="m-0">
                        <select name="year" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Leave year">
                            <?php foreach ($years as $y): ?><option value="<?= $h($y) ?>" <?= $y === $lyear ? 'selected' : '' ?>>Leave year <?= $h($y) ?></option><?php endforeach; ?>
                        </select>
                    </form>
                    <div class="ml-seg" id="statusTabs">
                        <?php foreach (['all' => 'All', 'Pending' => 'Pending', 'Approved' => 'Approved', 'Rejected' => 'Rejected'] as $k => $label): ?>
                            <button type="button" data-s="<?= $k ?>" class="<?= $k === 'all' ? 'on' : '' ?>"><?= $label ?><span class="n"><?= $count[$k] ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <a href="leave.php" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg"></i> Apply for leave</a>
            </div>

            <div class="ml-card">
                <?php if (!$rows): ?>
                    <div class="rm-empty"><i class="bi bi-calendar2-x"></i>No leave requests in <?= $h($lyear) ?>.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="ml-t">
                            <thead><tr><th>Dates</th><th>Type</th><th>Your note</th><th>Status</th><th>Reviewer remarks</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $x):
                                    $s = $x['status'] ?: 'Pending';
                                    $grp = $s === 'Under review' ? 'Pending' : $s;
                                    $note = trim($plain($x['applicantcomment']));
                                    $days = (float)$x['days'];
                                    $reviewer = $x['reviewer_fullname'] ?: ($x['reviewer_name'] ?? '');
                                    $by = ($x['appliedby'] ?? '') !== '' && $x['appliedby'] !== $x['applicantid'] ? 'Added by HR/system' : ''; ?>
                                    <tr data-s="<?= $h($grp) ?>">
                                        <td>
                                            <div class="d"><?= $h(lv_range($x['fromdate'], $x['todate'])) ?></div>
                                            <div class="rm-meta"><?= lv_num($days) ?> day<?= $days == 1 ? '' : 's' ?><?= $x['shift'] ? ' · ' . $h($x['shift']) . ' half' : '' ?> · <?= $h($x['leaveid']) ?></div>
                                        </td>
                                        <td>
                                            <?= $h($x['typeofleave']) ?>
                                            <?php if (!empty($x['creason'])): ?><div class="rm-meta"><?= $h($x['creason']) ?></div><?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($note !== ''): ?>
                                                <div class="ml-note <?= mb_strlen($note) > 80 ? 'clip' : '' ?>"><?= nl2br($h($note)) ?></div>
                                                <?php if (mb_strlen($note) > 80): ?><button type="button" class="ml-more">Show more</button><?php endif; ?>
                                            <?php else: ?><span class="rm-meta">—</span><?php endif; ?>
                                            <div class="rm-meta">Applied <?= $x['timestamp'] ? $h(date('d M Y, g:i a', strtotime($x['timestamp']))) : '' ?><?= $by ? ' · ' . $by : '' ?></div>
                                        </td>
                                        <td><?= lv_pill($s) ?></td>
                                        <td>
                                            <?php if (!empty($x['comment'])): ?><div class="ml-note"><?= $h($plain($x['comment'])) ?></div><?php endif; ?>
                                            <?php if ($reviewer || $x['reviewer_id']): ?><div class="rm-meta"><?= $h($reviewer ?: $x['reviewer_id']) ?><?= $x['reviewer_status_updated_on'] ?? null ? ' · ' . $h(date('d M Y', strtotime($x['reviewer_status_updated_on']))) : '' ?></div><?php endif; ?>
                                            <?php if (empty($x['comment']) && !$reviewer && !$x['reviewer_id']): ?><span class="rm-meta">—</span><?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <?php if (preg_match('#^https://#i', (string)$x['docp'])): ?>
                                                <button type="button" class="ml-doc" data-doc="<?= $h($x['docp']) ?>" data-id="<?= $h($x['leaveid']) ?>"><i class="bi bi-paperclip"></i> Document</button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty" id="noneHere" hidden><i class="bi bi-funnel"></i>No requests with this status.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div class="modal fade" id="docModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Supporting document · <span id="docId"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-0"><iframe id="docFrame" src="about:blank" style="width:100%;height:70vh;border:0" title="Supporting document"></iframe></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        document.querySelectorAll('#statusTabs button').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('#statusTabs button').forEach(x => x.classList.toggle('on', x === b));
            let shown = 0;
            document.querySelectorAll('.ml-t tbody tr').forEach(tr => {
                const ok = b.dataset.s === 'all' || tr.dataset.s === b.dataset.s;
                tr.hidden = !ok;
                if (ok) shown++;
            });
            const none = document.getElementById('noneHere');
            if (none) none.hidden = shown > 0;
        }));
        document.querySelectorAll('.ml-more').forEach(b => b.addEventListener('click', () => {
            const n = b.previousElementSibling;
            const open = n.classList.toggle('clip');
            b.textContent = open ? 'Show more' : 'Show less';
        }));
        const docModal = document.getElementById('docModal');
        document.querySelectorAll('.ml-doc').forEach(b => b.addEventListener('click', () => {
            document.getElementById('docId').textContent = b.dataset.id;
            document.getElementById('docFrame').src = b.dataset.doc;
            bootstrap.Modal.getOrCreateInstance(docModal).show();
        }));
        docModal.addEventListener('hidden.bs.modal', () => document.getElementById('docFrame').src = 'about:blank');
    </script>
</body>

</html>
