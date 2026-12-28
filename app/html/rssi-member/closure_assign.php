<?php
/*
 * Closing duty roster – who closes the centre on each day. Admin clicks a day to assign (or change / remove);
 * the associate gets the "closingduty" email (as before). Everyone else sees the roster and their own next duties.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");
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
$isAdmin = ($role === 'Admin');
$isDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d);

// ---------- Feed for the calendar ----------
if (($_GET['action'] ?? '') === 'events') {
    header('Content-Type: application/json');
    $from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
    $to = $isDate($_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-t');
    $r = pg_query_params($con, "SELECT DISTINCT ON (c.date) c.date, c.assigned_to, m.fullname, c.timestamp, b.fullname AS by_name
        FROM closure_assign c LEFT JOIN rssimyaccount_members m ON m.associatenumber = c.assigned_to LEFT JOIN rssimyaccount_members b ON b.associatenumber = c.assigned_by
        WHERE c.date BETWEEN $1 AND $2 ORDER BY c.date, c.timestamp DESC", [$from, $to]);
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) {
        $mine = $row['assigned_to'] === $associatenumber;
        $out[] = ['date' => $row['date'], 'time' => '', 'title' => $row['fullname'] ?: $row['assigned_to'], 'sub' => $row['assigned_to'], 'who' => $row['assigned_to'],
            'kind' => $mine ? 'ok' : ($row['date'] < date('Y-m-d') ? 'muted' : 'info'), 'by' => $row['by_name'], 'on' => $row['timestamp'] ? date('d M Y, h:i A', strtotime($row['timestamp'])) : ''];
    }
    echo json_encode($out);
    exit;
}

// ---------- Assign / change / remove (Admin) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $date = (string)($_POST['selectedDate'] ?? '');
    $who = trim((string)($_POST['associateId'] ?? ''));
    if (!$isAdmin) { echo json_encode(['success' => false, 'error' => 'Only Admin can assign closing duty.']); exit; }
    if (!$isDate($date)) { echo json_encode(['success' => false, 'error' => 'Choose a date.']); exit; }
    if (($_POST['remove'] ?? '') === '1') {
        pg_query_params($con, "DELETE FROM closure_assign WHERE date = $1", [$date]);
        echo json_encode(['success' => true, 'message' => 'Removed the closing duty for ' . date('d M Y', strtotime($date)) . '.']);
        exit;
    }
    $p = pg_fetch_assoc(pg_query_params($con, "SELECT email, fullname FROM rssimyaccount_members WHERE associatenumber = $1 AND filterstatus = 'Active'", [$who]));
    if (!$p) { echo json_encode(['success' => false, 'error' => 'Choose an active associate.']); exit; }
    $now = date('Y-m-d H:i:s');
    $prev = pg_fetch_assoc(pg_query_params($con, "SELECT assigned_to FROM closure_assign WHERE date = $1 ORDER BY timestamp DESC LIMIT 1", [$date]));
    if ($prev && $prev['assigned_to'] === $who) { echo json_encode(['success' => true, 'message' => 'No change: ' . $p['fullname'] . ' already has this day.']); exit; }
    pg_query($con, 'BEGIN');
    pg_query_params($con, "DELETE FROM closure_assign WHERE date = $1", [$date]);   // one person per day
    $ok = pg_query_params($con, "INSERT INTO closure_assign (id, date, assigned_to, assigned_by, timestamp) VALUES ($1, $2, $3, $4, $5)", [uniqid(), $date, $who, $associatenumber, $now]);
    pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
    if (!$ok) { echo json_encode(['success' => false, 'error' => 'Could not save. Please try again.']); exit; }
    if (!empty($p['email'])) @sendEmail("closingduty", ["name" => $p['fullname'], "date" => date("d/m/Y", strtotime($date)), "timestamp" => date("d/m/Y g:i a", strtotime($now))], $p['email']);
    echo json_encode(['success' => true, 'message' => $p['fullname'] . ' will close the centre on ' . date('d M Y', strtotime($date)) . '.' . (!empty($p['email']) ? ' Email sent.' : '')]);
    exit;
}

$associates = pg_fetch_all(pg_query($con, "SELECT associatenumber AS id, fullname AS name FROM rssimyaccount_members WHERE filterstatus = 'Active' ORDER BY fullname")) ?: [];
$myNext = pg_fetch_all(pg_query_params($con, "SELECT DISTINCT date FROM closure_assign WHERE assigned_to = $1 AND date >= CURRENT_DATE ORDER BY date LIMIT 5", [$associatenumber])) ?: [];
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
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
            <?= ui_nav('schedule', 'closure_assign.php') ?>
            <div id="msg"></div>
            <div class="ui-card">
                <?php
                $side = '<div class="side-box"><h6>My next closing duties</h6>' . ($myNext ? implode('', array_map(fn($d) => '<div class="stat"><span>' . $h(date('D, d M Y', strtotime($d['date']))) . '</span>' . ($d['date'] === date('Y-m-d') ? '<b class="text-primary">Today</b>' : '') . '</div>', $myNext)) : '<div class="ui-sub">None coming up.</div>') . '</div>';
                echo ui_cal_html(['add' => $isAdmin ? 'Assign closing duty' : '', 'side' => $side, 'legend' => [['ok', 'You'], ['info', 'Someone else'], ['muted', 'Past day']], 'hint' => $isAdmin ? 'Click a day to assign, change or remove the closing duty.' : 'Only Admin can change the roster.']);
                ?>
            </div>
        </section>
    </main>

    <div class="modal fade" id="asModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="asForm" autocomplete="off">
                <div class="modal-header"><div><h5 class="modal-title mb-0">Closing duty</h5><div class="ui-sub" id="asSub"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-2"><label class="form-label small fw-semibold" for="asDate">Date</label><input type="date" class="form-control" name="selectedDate" id="asDate" required></div>
                    <label class="form-label small fw-semibold" for="asWho">Associate</label>
                    <select class="form-select" name="associateId" id="asWho" required>
                        <option value="">Choose</option>
                        <?php foreach ($associates as $a): ?><option value="<?= $h($a['id']) ?>"><?= $h($a['name'] . ' – ' . $a['id']) ?></option><?php endforeach; ?>
                    </select>
                    <div class="ui-sub mt-2" id="asNow"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="asRemove" hidden>Remove</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary" id="asSave">Save and email</button>
                </div>
            </form>
        </div>
    </div>
    <div class="modal fade" id="viewModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
            <div class="modal-body" id="viewBody"></div>
            <div class="modal-footer py-2"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Close</button></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <?= ui_cal_js() ?>
    <script>
        const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const nice = d => new Date(d + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
        const modal = new bootstrap.Modal('#asModal');
        $('#asWho').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#asModal'), placeholder: 'Type a name' });
        function openAssign(date) {
            const cur = UICal.events().find(e => e.date === date);
            document.getElementById('asDate').value = date || new Date().toISOString().slice(0, 10);
            document.getElementById('asSub').textContent = date ? nice(date) : '';
            $('#asWho').val(cur ? cur.who : '').trigger('change');
            document.getElementById('asNow').textContent = cur ? `Now: ${cur.title}${cur.by ? ' (set by ' + cur.by + ', ' + cur.on + ')' : ''}` : 'Nobody assigned yet.';
            document.getElementById('asRemove').hidden = !cur;
            modal.show();
        }
        async function post(data) {
            const r = await fetch('closure_assign.php', { method: 'POST', body: new URLSearchParams(data) });
            return r.json();
        }
        const flash = (t, ok) => { document.getElementById('msg').innerHTML = `<div class="alert alert-${ok ? 'success' : 'danger'} alert-dismissible fade show">${esc(t)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`; };
        document.getElementById('asForm').addEventListener('submit', async e => {
            e.preventDefault();
            const b = document.getElementById('asSave'); b.disabled = true;
            const d = await post({ selectedDate: document.getElementById('asDate').value, associateId: $('#asWho').val() || '' }).catch(() => ({ success: false, error: 'Network error.' }));
            b.disabled = false;
            if (!d.success) return alert(d.error);
            modal.hide(); flash(d.message, true); UICal.reload();
        });
        document.getElementById('asRemove').onclick = async () => {
            const date = document.getElementById('asDate').value;
            if (!confirm('Remove the closing duty for ' + nice(date) + '?')) return;
            const d = await post({ selectedDate: date, remove: '1' });
            if (!d.success) return alert(d.error);
            modal.hide(); flash(d.message, true); UICal.reload();
        };
        UICal.init({
            load: (from, to) => fetch('closure_assign.php?action=events&from=' + from + '&to=' + to).then(r => r.json()),
            onEvent: e => {
                if (IS_ADMIN) return openAssign(e.date);
                document.getElementById('viewBody').innerHTML = `<div class="ui-sub">${esc(nice(e.date))}</div><div class="fw-bold fs-5">${esc(e.title)}</div><div class="ui-sub">${esc(e.who)}</div>${e.by ? `<div class="ui-sub mt-2">Set by ${esc(e.by)}, ${esc(e.on)}</div>` : ''}`;
                bootstrap.Modal.getOrCreateInstance('#viewModal').show();
            },
            onDay: d => { if (IS_ADMIN) openAssign(d); },
            onAdd: () => openAssign(''),
            summary: ev => {
                if (!ev.length) return '<div class="ui-sub">No duties assigned.</div>';
                const c = {}; ev.forEach(e => c[e.title] = (c[e.title] || 0) + 1);
                const days = new Set(ev.map(e => e.date)).size;
                return `<div class="stat"><span>Days covered</span><b>${days}</b></div>` + Object.entries(c).sort((a, b) => b[1] - a[1]).map(([n, k]) => `<div class="stat"><span>${esc(n)}</span><b>${k}</b></div>`).join('');
            }
        });
    </script>
</body>

</html>
