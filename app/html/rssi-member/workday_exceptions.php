<?php
/*
 * Workday exceptions – a date that is a working day although it is normally off (e.g. a Saturday make-up day),
 * or a day off although it is normally a working day. Per location, or for all locations.
 * Anyone with the page can add; Admin can change and delete (as before).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/ui_util.php");
include("../../util/ui_calendar.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role ?? '') === 'Admin';
$isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d);
$view = ($_GET['view'] ?? '') === 'list' ? 'list' : 'calendar';
$back = 'workday_exceptions.php?view=' . $view;

// ---------- Delete (Admin) ----------
if (isset($_GET['delete']) && $isAdmin) {
    $r = pg_query_params($con, "DELETE FROM workday_exceptions WHERE id = $1", [(int)$_GET['delete']]);
    $_SESSION['we_msg'] = $r ? ['ok', 'Workday exception deleted.'] : ['bad', 'Delete failed.'];
    header("Location: $back");
    exit;
}

// ---------- Add / edit ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $date = (string)($_POST['exception_date'] ?? '');
    $work = isset($_POST['is_workday']) && $_POST['is_workday'] !== '0' ? 'true' : 'false';
    $loc = (int)($_POST['location_id'] ?? 0);
    $loc = $loc > 0 ? $loc : null;
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    $editId = (int)($_POST['edit_id'] ?? 0);
    $back = 'workday_exceptions.php?view=' . (($_POST['view'] ?? '') === 'list' ? 'list' : 'calendar');
    if (!$isDate($date)) {
        $_SESSION['we_msg'] = ['bad', 'Please choose a date.'];
    } elseif ($editId) {
        if (!$isAdmin) $_SESSION['we_msg'] = ['bad', 'Only Admin can change an exception.'];
        else {
            $r = pg_query_params($con, "UPDATE workday_exceptions SET exception_date = $1, is_workday = $2, location_id = $3, remarks = $4, updated_by = $5, updated_at = NOW() WHERE id = $6",
                [$date, $work, $loc, $remarks ?: null, $associatenumber, $editId]);
            $_SESSION['we_msg'] = $r ? ['ok', 'Saved the exception for ' . date('d M Y', strtotime($date)) . '.'] : ['bad', 'Could not save (maybe this date and location already has one).'];
        }
    } else {
        $r = pg_query_params($con, "INSERT INTO workday_exceptions (exception_date, is_workday, location_id, remarks, created_by, created_at)
                VALUES ($1, $2, $3, $4, $5, NOW())
                ON CONFLICT (exception_date, COALESCE(location_id, 0))
                DO UPDATE SET is_workday = EXCLUDED.is_workday, remarks = EXCLUDED.remarks, updated_by = $5, updated_at = NOW()",
            [$date, $work, $loc, $remarks ?: null, $associatenumber]);
        $_SESSION['we_msg'] = $r ? ['ok', 'Saved: ' . date('d M Y', strtotime($date)) . ' is ' . ($work === 'true' ? 'a working day' : 'a day off') . '.'] : ['bad', 'Could not save. Please try again.'];
    }
    header("Location: $back");
    exit;
}

$base = "SELECT we.*, c.fullname AS created_by_name, u.fullname AS updated_by_name, ol.name AS location_name
    FROM workday_exceptions we
    LEFT JOIN rssimyaccount_members c ON c.associatenumber = we.created_by
    LEFT JOIN rssimyaccount_members u ON u.associatenumber = we.updated_by
    LEFT JOIN office_locations ol ON ol.id::text = we.location_id::text";
$pack = fn($r) => ['id' => (int)$r['id'], 'date' => $r['exception_date'], 'location' => $r['location_id'], 'work' => $r['is_workday'] === 't', 'remarks' => (string)$r['remarks'],
    'loc_name' => $r['location_name'] ?: 'All locations', 'by' => $r['updated_by_name'] ?: $r['created_by_name'], 'on' => ($r['updated_at'] ?: $r['created_at']) ? date('d M Y', strtotime($r['updated_at'] ?: $r['created_at'])) : ''];

// ---------- Calendar feed ----------
if (($_GET['action'] ?? '') === 'events') {
    header('Content-Type: application/json');
    $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
    $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-t');
    $loc = (int)($_GET['loc'] ?? 0);
    $r = pg_query_params($con, "$base WHERE we.exception_date BETWEEN $1 AND $2" . ($loc ? " AND (we.location_id IS NULL OR we.location_id::text = $3)" : '') . " ORDER BY we.exception_date",
        $loc ? [$from, $to, (string)$loc] : [$from, $to]);
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) {
        $p = $pack($row);
        $out[] = $p + ['time' => '', 'title' => ($p['work'] ? 'Working day' : 'Day off'), 'sub' => $p['loc_name'] . ($p['remarks'] ? ' · ' . $p['remarks'] : ''), 'kind' => $p['work'] ? 'ok' : 'bad'];
    }
    echo json_encode($out);
    exit;
}

$locations = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$rows = pg_fetch_all(pg_query($con, "$base ORDER BY we.exception_date DESC, ol.name")) ?: [];
$msg = $_SESSION['we_msg'] ?? ($_SESSION['success_message'] ?? null ? ['ok', $_SESSION['success_message']] : null);
unset($_SESSION['we_msg'], $_SESSION['success_message'], $_SESSION['error_message']);
$upcoming = array_values(array_filter($rows, fn($r) => $r['exception_date'] >= date('Y-m-d')));
usort($upcoming, fn($a, $b) => strcmp($a['exception_date'], $b['exception_date']));
?>
<!doctype html>
<html lang="en">

<head>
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
    <?= ui_cal_css() ?>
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
            <?= ui_nav('schedule', 'workday_exceptions.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="ui-card">
                <div class="ui-tabs">
                    <a href="?view=calendar" class="<?= $view === 'calendar' ? 'on' : '' ?>"><i class="bi bi-calendar3"></i> Calendar</a>
                    <a href="?view=list" class="<?= $view === 'list' ? 'on' : '' ?>"><i class="bi bi-list-ul"></i> List<span class="cnt"><?= count($rows) ?></span></a>
                    <span class="ms-auto d-flex align-items-center py-2"><button type="button" class="btn btn-sm btn-primary js-add"><i class="bi bi-plus-lg"></i> Add exception</button></span>
                </div>
                <?php if ($view === 'calendar'): ?>
                    <?php
                    $side = '<div class="side-box"><h6>Location</h6><select class="form-select form-select-sm" id="calLoc"><option value="">All locations</option>'
                        . implode('', array_map(fn($l) => '<option value="' . (int)$l['id'] . '">' . $h($l['name']) . '</option>', $locations)) . '</select></div>'
                        . '<div class="side-box"><h6>Coming up</h6>' . ($upcoming ? implode('', array_map(fn($u) => '<div class="stat"><span>' . ($u['is_workday'] === 't' ? 'Working day' : 'Day off') . '<div class="ui-sub">' . $h($u['location_name'] ?: 'All locations') . '</div></span><b>' . $h(date('d M', strtotime($u['exception_date']))) . '</b></div>', array_slice($upcoming, 0, 5))) : '<div class="ui-sub">Nothing coming up.</div>') . '</div>';
                    echo ui_cal_html(['add' => 'Add exception', 'side' => $side, 'legend' => [['ok', 'Working day (normally off)'], ['bad', 'Day off (normally working)']], 'hint' => 'Click an empty day to add an exception for it.']);
                    ?>
                <?php else: ?>
                    <div class="ui-bar"><div class="input-group input-group-sm" style="max-width:280px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span><input type="search" id="q" class="form-control" placeholder="Date, location or remarks"></div></div>
                    <?php if (!$rows): ?><div class="rm-empty py-5"><i class="bi bi-calendar-x"></i>No exceptions yet.</div><?php else: ?>
                        <div class="table-responsive"><table class="ui-t" id="tbl">
                            <thead><tr><th>Date</th><th>Location</th><th>Type</th><th>Remarks</th><th>Last change</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r): $p = $pack($r); ?>
                                    <tr data-q="<?= $h(strtolower(date('d M Y', strtotime($p['date'])) . ' ' . $p['loc_name'] . ' ' . $p['remarks'])) ?>" style="<?= $p['date'] < date('Y-m-d') ? 'opacity:.6' : '' ?>">
                                        <td style="white-space:nowrap"><b><?= date('d M Y', strtotime($p['date'])) ?></b><div class="ui-sub"><?= date('l', strtotime($p['date'])) ?></div></td>
                                        <td><?= $h($p['loc_name']) ?></td>
                                        <td><span class="rm-pill <?= $p['work'] ? 'ok' : 'bad' ?>"><?= $p['work'] ? 'Working day' : 'Day off' ?></span></td>
                                        <td><?= $h($p['remarks'] ?: '–') ?></td>
                                        <td class="ui-sub"><?= $h($p['by']) ?><br><?= $h($p['on']) ?></td>
                                        <td class="text-end" style="white-space:nowrap"><?php if ($isAdmin): ?>
                                            <button type="button" class="btn btn-sm btn-light js-edit" data-x="<?= $h(json_encode($p)) ?>" title="Edit"><i class="bi bi-pencil"></i></button>
                                            <a class="btn btn-sm btn-light text-danger" href="?view=list&delete=<?= $p['id'] ?>" onclick="return confirm('Delete this exception?')" title="Delete"><i class="bi bi-trash"></i></a><?php endif; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                        <div class="rm-empty py-4" id="noHit" hidden>Nothing matches.</div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div class="modal fade" id="wModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" autocomplete="off">
                <input type="hidden" name="edit_id" id="wId"><input type="hidden" name="view" value="<?= $h($view) ?>">
                <div class="modal-header"><h5 class="modal-title" id="wTitle">Add exception</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-6"><label class="form-label small fw-semibold" for="wDate">Date *</label><input type="date" name="exception_date" id="wDate" class="form-control" required></div>
                        <div class="col-6"><label class="form-label small fw-semibold" for="wLoc">Location</label><select name="location_id" id="wLoc" class="form-select"><option value="0">All locations</option><?php foreach ($locations as $l): ?><option value="<?= (int)$l['id'] ?>"><?= $h($l['name']) ?></option><?php endforeach; ?></select></div>
                    </div>
                    <label class="form-label small fw-semibold">This day is</label>
                    <div class="d-flex gap-2 mb-1">
                        <input type="radio" class="btn-check" name="is_workday" id="wW1" value="1"><label class="btn btn-sm btn-outline-success" for="wW1"><i class="bi bi-briefcase"></i> A working day</label>
                        <input type="radio" class="btn-check" name="is_workday" id="wW0" value="0"><label class="btn btn-sm btn-outline-danger" for="wW0"><i class="bi bi-cup-hot"></i> A day off</label>
                    </div>
                    <div class="ui-sub mb-3" id="wHint"></div>
                    <label class="form-label small fw-semibold" for="wRem">Remarks</label><input name="remarks" id="wRem" class="form-control" maxlength="200" placeholder="e.g. Make-up day for 15 Aug">
                    <?php if (!$isAdmin): ?><div class="ui-sub mt-2">If this date and location already has an exception, it is replaced.</div><?php endif; ?>
                </div>
                <div class="modal-footer">
                    <?php if ($isAdmin): ?><a class="btn btn-outline-danger me-auto" id="wDel" hidden>Delete</a><?php endif; ?>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?= ui_cal_js() ?>
    <script>
        const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
        const modal = new bootstrap.Modal('#wModal');
        const hint = () => {
            const d = document.getElementById('wDate').value; if (!d) { document.getElementById('wHint').textContent = ''; return; }
            const wd = new Date(d + 'T00:00').getDay();
            document.getElementById('wHint').textContent = new Date(d + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long' }) + (wd === 0 ? ' – usually a day off, so this is likely a working day.' : '');
            if (!document.querySelector('input[name=is_workday]:checked')) document.getElementById(wd === 0 ? 'wW1' : 'wW0').checked = true;
        };
        document.getElementById('wDate').addEventListener('change', hint);
        function openW(x, date) {
            document.getElementById('wTitle').textContent = x ? 'Edit exception' : 'Add exception';
            document.getElementById('wId').value = x ? x.id : '';
            document.getElementById('wDate').value = x ? x.date : (date || '');
            document.getElementById('wLoc').value = x ? (x.location || '0') : (document.getElementById('calLoc') ? (document.getElementById('calLoc').value || '0') : '0');
            document.querySelectorAll('input[name=is_workday]').forEach(i => i.checked = x ? (i.value === (x.work ? '1' : '0')) : false);
            document.getElementById('wRem').value = x ? x.remarks : '';
            const del = document.getElementById('wDel'); if (del) { del.hidden = !x; if (x) { del.href = '?view=<?= $h($view) ?>&delete=' + x.id; del.onclick = () => confirm('Delete this exception?'); } }
            hint(); modal.show();
        }
        document.querySelectorAll('.js-add').forEach(b => b.onclick = () => openW(null));
        document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => openW(JSON.parse(b.dataset.x)));
        (function () {
            const q = document.getElementById('q'); if (!q) return;
            const rows = [...document.querySelectorAll('#tbl tbody tr')];
            q.addEventListener('input', () => { const t = q.value.trim().toLowerCase(); let n = 0; rows.forEach(r => { r.hidden = !!t && !r.dataset.q.includes(t); n += !r.hidden; }); document.getElementById('noHit').hidden = n > 0; });
        })();
        <?php if ($view === 'calendar'): ?>
        UICal.init({
            load: (from, to) => fetch('workday_exceptions.php?action=events&from=' + from + '&to=' + to + '&loc=' + (document.getElementById('calLoc').value || '')).then(r => r.json()),
            onEvent: e => IS_ADMIN ? openW(e) : null,
            onDay: d => { if (!UICal.events().some(e => e.date === d) || IS_ADMIN) openW(UICal.events().find(e => e.date === d && IS_ADMIN) || null, d); },
            onAdd: () => openW(null),
            summary: ev => `<div class="stat"><span>Working days</span><b>${ev.filter(e => e.work).length}</b></div><div class="stat"><span>Days off</span><b>${ev.filter(e => !e.work).length}</b></div>`
        });
        document.getElementById('calLoc').onchange = () => UICal.reload();
        <?php endif; ?>
    </script>
</body>

</html>
