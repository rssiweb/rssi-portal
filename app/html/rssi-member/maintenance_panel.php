<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/page_registry.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// These can never be put under maintenance: you would lose the way back in
const MP_NEVER = ['maintenance_panel.php', 'under_maintenance.php', 'index.php', 'logout.php'];

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

function mp_flash($kind, $text)
{
    $_SESSION['mp_flash'] = [$kind, $text];
    header('Location: maintenance_panel.php');
    exit;
}

/** datetime-local value -> 'Y-m-d H:i:s' or null; false if invalid */
function mp_when($v)
{
    $v = trim((string) $v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d\TH:i', $v) ?: DateTime::createFromFormat('Y-m-d H:i:s', $v);
    return $d ? $d->format('Y-m-d H:i:s') : false;
}

/** End maintenance for these pages: copy to the log, then remove from the active list */
function mp_end($con, array $names): int
{
    $names = array_values(array_filter($names, 'pr_valid_name'));
    if (!$names) return 0;
    $arr = '{' . implode(',', array_map(fn($n) => '"' . $n . '"', $names)) . '}';
    pg_query($con, 'BEGIN');
    pg_query_params($con, "INSERT INTO maintenance_log (page_name, start_date, end_date)
                           SELECT page_name, start_date, CURRENT_TIMESTAMP FROM active_maintenance
                           WHERE page_name = ANY($1::text[]) AND is_under_maintenance", [$arr]);
    $r = pg_query_params($con, "DELETE FROM active_maintenance WHERE page_name = ANY($1::text[])", [$arr]);
    pg_query($con, 'COMMIT');
    return $r ? pg_affected_rows($r) : 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $files = array_flip(pr_files());
    $active = [];
    $r = pg_query($con, "SELECT page_name FROM active_maintenance");
    while ($r && ($row = pg_fetch_row($r))) $active[$row[0]] = true;

    if ($action === 'start') {
        $names = array_values(array_unique(array_filter((array) ($_POST['pages'] ?? []), fn($n) => is_string($n) && pr_valid_name($n) && isset($files[$n]))));
        $blocked = array_values(array_intersect($names, MP_NEVER));
        $names = array_values(array_diff($names, MP_NEVER));
        $until = mp_when($_POST['end_date'] ?? '');
        if ($until === false) mp_flash('danger', 'The end date and time is not valid.');
        if ($until !== null && strtotime($until) <= time()) mp_flash('danger', 'The end time has already passed. Pick a time in the future, or leave it empty.');
        if (!$names) mp_flash('warning', $blocked ? implode(', ', $blocked) . ' cannot be put under maintenance.' : 'Choose at least one page.');
        $n = 0;
        foreach ($names as $name) {
            // A page already under maintenance keeps its start time; only the end time changes
            $ok = pg_query_params($con, "INSERT INTO active_maintenance (page_name, is_under_maintenance, start_date, end_date)
                                         VALUES ($1, true, CURRENT_TIMESTAMP, $2)
                                         ON CONFLICT (page_name) DO UPDATE SET is_under_maintenance = true, end_date = EXCLUDED.end_date", [$name, $until]);
            if ($ok) $n++;
        }
        $msg = "$n page" . ($n === 1 ? ' is' : 's are') . ' now under maintenance. Signed-in users opening ' . ($n === 1 ? 'it' : 'them') . ' see the maintenance page.';
        if ($blocked) $msg .= ' Skipped: ' . implode(', ', $blocked) . '.';
        mp_flash('success', $msg);
    }

    if ($action === 'update') {
        $name = (string) ($_POST['page'] ?? '');
        $until = mp_when($_POST['end_date'] ?? '');
        if (!isset($active[$name])) mp_flash('warning', 'That page is not under maintenance any more.');
        if ($until === false) mp_flash('danger', 'The end date and time is not valid.');
        pg_query_params($con, "UPDATE active_maintenance SET end_date = $2 WHERE page_name = $1", [$name, $until]);
        mp_flash('success', $until ? "$name: planned end changed to " . date('d M Y, g:i a', strtotime($until)) . '.' : "$name: end time cleared.");
    }

    if ($action === 'end') {
        $names = array_values(array_filter((array) ($_POST['pages'] ?? []), fn($n) => is_string($n) && isset($active[$n])));
        if (!$names) mp_flash('warning', 'Choose at least one page to bring back.');
        $n = mp_end($con, $names);
        mp_flash('success', ($n === 1 ? $names[0] . ' is' : "$n pages are") . ' back to normal. Saved in the history below.');
    }

    if ($action === 'end_overdue') {
        $names = [];
        $r = pg_query($con, "SELECT page_name FROM active_maintenance WHERE end_date IS NOT NULL AND end_date < CURRENT_TIMESTAMP");
        while ($r && ($row = pg_fetch_row($r))) $names[] = $row[0];
        $n = mp_end($con, $names);
        mp_flash('success', $n ? "$n overdue page" . ($n === 1 ? ' is' : 's are') . ' back to normal.' : 'Nothing was overdue.');
    }
    mp_flash('warning', 'Unknown action.');
}

$flash = $_SESSION['mp_flash'] ?? null;
unset($_SESSION['mp_flash']);

/* ---------- Load ---------- */
$titles = pr_titles();
$files = pr_files();
$active = [];
$r = pg_query($con, "SELECT page_name, start_date, end_date, (end_date IS NOT NULL AND end_date < CURRENT_TIMESTAMP) AS overdue
                     FROM active_maintenance WHERE is_under_maintenance ORDER BY start_date DESC NULLS LAST, page_name");
while ($r && ($row = pg_fetch_assoc($r))) $active[$row['page_name']] = $row;
$overdue = count(array_filter($active, fn($a) => $a['overdue'] === 't'));

$history = [];
$r = pg_query($con, "SELECT page_name, start_date, end_date FROM maintenance_log ORDER BY end_date DESC NULLS LAST LIMIT 25");
while ($r && ($row = pg_fetch_assoc($r))) $history[] = $row;
$logTotal = ($r = pg_query($con, "SELECT COUNT(*) FROM maintenance_log")) ? (int) pg_fetch_row($r)[0] : 0;

$pickList = [];
foreach ($files as $f) {
    $pickList[] = ['p' => $f, 't' => $titles[$f]['title'] ?? '', 's' => $titles[$f]['section'] ?? '', 'm' => !empty($titles[$f]['menu']), 'a' => isset($active[$f]), 'x' => in_array($f, MP_NEVER, true)];
}

$fmt = fn($d) => $d ? date('d M Y, g:i a', strtotime($d)) : '';
$dur = function ($a, $b) {
    if (!$a || !$b) return '';
    $m = max(0, (int) round((strtotime($b) - strtotime($a)) / 60));
    if ($m < 60) return $m . ' min';
    if ($m < 1440) return floor($m / 60) . ' h ' . ($m % 60 ? ($m % 60) . ' min' : '');
    return floor($m / 1440) . ' d ' . (floor(($m % 1440) / 60) ? floor(($m % 1440) / 60) . ' h' : '');
};
$label = fn($p) => !empty($titles[$p]['title']) ? $titles[$p]['title'] : '';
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
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .mp-tbl td { vertical-align: middle; font-size: .9rem; }
        .mp-tbl code, .mp-pick code { font-size: .78rem; color: var(--rm-sub); background: none; padding: 0; }
        .mp-pick { max-height: 360px; overflow: auto; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .mp-pick label { display: flex; gap: 10px; align-items: flex-start; padding: 7px 10px; border-top: 1px solid var(--rm-line); cursor: pointer; margin: 0; font-size: .9rem; }
        .mp-pick label:first-child { border-top: 0; }
        .mp-pick label:hover { background: #f7f9fc; }
        .mp-pick label.dis { opacity: .55; cursor: not-allowed; }
        .mp-pick .form-check-input { margin-top: 3px; flex: none; }
        .mp-chips { display: flex; flex-wrap: wrap; gap: 6px; min-height: 8px; }
        .mp-chips span { background: var(--rm-brand-soft); color: var(--rm-brand); border-radius: 999px; padding: 2px 4px 2px 10px; font-size: .8rem; }
        .mp-chips button { border: 0; background: none; color: inherit; padding: 0 4px; }
        .mp-edit { display: flex; gap: 6px; align-items: center; }
        .mp-edit input { max-width: 210px; }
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
            <?php if ($flash): ?>
                <div class="alert alert-<?php echo $h($flash[0]); ?> alert-dismissible"><?php echo $h($flash[1]); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat <?php echo $active ? 'hl' : ''; ?>"><i class="bi bi-cone-striped"></i><div class="k">Under maintenance</div><div class="v"><?php echo count($active); ?></div><div class="n"><?php echo $active ? 'Users see the maintenance page' : 'Every page is working normally'; ?></div></div>
                <div class="rm-stat"><i class="bi bi-alarm"></i><div class="k">Past planned end</div><div class="v"><?php echo $overdue; ?></div><div class="n">Still closed until you bring them back</div></div>
                <div class="rm-stat"><i class="bi bi-file-earmark-code"></i><div class="k">Pages</div><div class="v"><?php echo count($files); ?></div><div class="n">New pages appear here by themselves</div></div>
                <div class="rm-stat"><i class="bi bi-clock-history"></i><div class="k">Past maintenance</div><div class="v"><?php echo $logTotal; ?></div><div class="n">Recorded in the history</div></div>
            </div>

            <div class="row">
                <div class="col-xl-7">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <h5 class="card-title mb-0">Under maintenance now</h5>
                                <?php if ($overdue): ?>
                                    <form method="post" onsubmit="return confirm('Bring back every page whose planned end has passed?')">
                                        <input type="hidden" name="action" value="end_overdue">
                                        <button class="btn btn-sm btn-light"><i class="bi bi-alarm"></i> Bring back the <?php echo $overdue; ?> overdue</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if (!$active): ?>
                                <div class="rm-empty"><i class="bi bi-check2-circle"></i>No page is under maintenance.</div>
                            <?php else: ?>
                                <form method="post" id="endForm" onsubmit="return confirm('Bring the selected pages back to normal?')">
                                    <input type="hidden" name="action" value="end">
                                    <div class="table-responsive mt-2">
                                        <table class="table mp-tbl mb-2">
                                            <thead>
                                                <tr>
                                                    <th style="width:1%"><input type="checkbox" class="form-check-input" id="endAll" title="Select all"></th>
                                                    <th>Page</th>
                                                    <th>Since</th>
                                                    <th>Planned end</th>
                                                    <th class="text-end"></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($active as $name => $a): ?>
                                                    <tr>
                                                        <td><input type="checkbox" class="form-check-input mp-end" name="pages[]" value="<?php echo $h($name); ?>"></td>
                                                        <td><?php if ($label($name)): ?><b><?php echo $h($label($name)); ?></b><br><?php endif; ?><code><?php echo $h($name); ?></code></td>
                                                        <td class="text-nowrap"><?php echo $h($fmt($a['start_date'])); ?><div class="small text-muted"><?php echo $h($dur($a['start_date'], date('Y-m-d H:i:s'))); ?> so far</div></td>
                                                        <td class="text-nowrap">
                                                            <?php if ($a['end_date']): ?>
                                                                <?php echo $h($fmt($a['end_date'])); ?>
                                                                <?php if ($a['overdue'] === 't'): ?><div><span class="rm-pill wait">Time passed, still closed</span></div><?php endif; ?>
                                                            <?php else: ?>
                                                                <span class="text-muted">Not set</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end text-nowrap">
                                                            <button type="button" class="btn btn-sm btn-light" data-edit="<?php echo $h($name); ?>" data-end="<?php echo $h($a['end_date'] ? date('Y-m-d\TH:i', strtotime($a['end_date'])) : ''); ?>"><i class="bi bi-pencil"></i> End time</button>
                                                            <button type="button" class="btn btn-sm btn-outline-primary" data-one="<?php echo $h($name); ?>">Bring back</button>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <button class="btn btn-sm btn-primary" id="endSel" disabled><i class="bi bi-arrow-counterclockwise"></i> Bring back selected</button>
                                    <span class="small text-muted ms-2">The planned end is shown to users. Pages are not reopened by themselves.</span>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">History <span>· latest <?php echo count($history); ?><?php echo $logTotal > count($history) ? ' of ' . $logTotal : ''; ?></span></h5>
                            <?php if (!$history): ?>
                                <div class="rm-empty"><i class="bi bi-clock-history"></i>No maintenance recorded yet.</div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table mp-tbl mb-0">
                                        <thead><tr><th>Page</th><th>From</th><th>To</th><th>Length</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($history as $l): ?>
                                                <tr>
                                                    <td><?php if ($label($l['page_name'])): ?><b><?php echo $h($label($l['page_name'])); ?></b><br><?php endif; ?><code><?php echo $h($l['page_name']); ?></code></td>
                                                    <td class="text-nowrap"><?php echo $h($fmt($l['start_date'])); ?></td>
                                                    <td class="text-nowrap"><?php echo $h($fmt($l['end_date'])); ?></td>
                                                    <td class="text-nowrap"><?php echo $h($dur($l['start_date'], $l['end_date'])); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-xl-5">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Put pages under maintenance</h5>
                            <form method="post" id="startForm">
                                <input type="hidden" name="action" value="start">
                                <input type="search" class="form-control form-control-sm mb-2" id="pq" placeholder="Search page or title">
                                <div class="d-flex justify-content-between small text-muted mb-1">
                                    <label class="m-0"><input type="checkbox" class="form-check-input me-1" id="menuOnly"> Menu pages only</label>
                                    <span id="pn"></span>
                                </div>
                                <div class="mp-pick" id="pick"></div>
                                <div class="mp-chips my-2" id="chips"></div>
                                <label class="form-label mt-1">Planned end <span class="text-muted">(optional)</span></label>
                                <input type="datetime-local" class="form-control" name="end_date" id="startEnd" min="<?php echo date('Y-m-d\TH:i'); ?>">
                                <div class="form-text">Shown to users on the maintenance page. You still bring the page back yourself.</div>
                                <button class="btn btn-primary w-100 mt-3" id="startBtn" disabled><i class="bi bi-cone-striped"></i> Put <span id="startN">0</span> page(s) under maintenance</button>
                                <p class="small text-muted mt-2 mb-0">Admins testing on <code>localhost</code> can still open the pages. The login page and this panel can never be closed.</p>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <div class="modal fade" id="editModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="page" id="editPage">
                <div class="modal-header"><h5 class="modal-title">Planned end · <span id="editName"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="datetime-local" class="form-control" name="end_date" id="editEnd">
                    <div class="form-text">Leave empty if you don't know yet.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>
    <form method="post" id="oneForm" hidden><input type="hidden" name="action" value="end"><input type="hidden" name="pages[]" id="onePage"></form>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const PAGES = <?php echo json_encode($pickList, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const chosen = new Set();

            function draw() {
                const q = $('pq').value.trim().toLowerCase();
                const menu = $('menuOnly').checked;
                const list = PAGES.filter(p => (!q || (p.p + ' ' + p.t + ' ' + p.s).toLowerCase().includes(q)) && (!menu || p.m));
                $('pick').innerHTML = list.map(p => {
                    const note = p.x ? '<span class="rm-pill muted">Always open</span>' : p.a ? '<span class="rm-pill wait">Closed now</span>' : '';
                    return `<label class="${p.x ? 'dis' : ''}"><input type="checkbox" class="form-check-input" name="pages[]" value="${esc(p.p)}" ${chosen.has(p.p) ? 'checked' : ''} ${p.x ? 'disabled' : ''}>
                        <span class="flex-grow-1">${p.t ? `<b>${esc(p.t)}</b> ` : ''}<code>${esc(p.p)}</code>${p.s ? `<small class="text-muted"> · ${esc(p.s)}</small>` : ''}</span>${note}</label>`;
                }).join('') || '<div class="rm-empty py-4">No page matches.</div>';
                $('pn').textContent = list.length + ' pages';
                chips();
            }
            function chips() {
                $('chips').innerHTML = [...chosen].map(p => `<span>${esc(p)}<button type="button" data-x="${esc(p)}" aria-label="Remove">&times;</button></span>`).join('');
                $('startN').textContent = chosen.size;
                $('startBtn').disabled = chosen.size === 0;
            }
            $('pick').addEventListener('change', e => { if (e.target.name === 'pages[]') { e.target.checked ? chosen.add(e.target.value) : chosen.delete(e.target.value); chips(); } });
            $('chips').addEventListener('click', e => { const x = e.target.dataset.x; if (x) { chosen.delete(x); draw(); } });
            $('pq').addEventListener('input', draw);
            $('menuOnly').addEventListener('change', draw);
            $('startForm').addEventListener('submit', e => {
                // Send every chosen page, also those hidden by the search
                $('startForm').querySelectorAll('input[type=hidden][data-c]').forEach(i => i.remove());
                $('pick').querySelectorAll('input[name="pages[]"]').forEach(i => i.disabled = true);
                chosen.forEach(p => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'pages[]'; i.value = p; i.dataset.c = 1; $('startForm').appendChild(i); });
                if (!confirm(`Put ${chosen.size} page(s) under maintenance? Signed-in users will not be able to open them.`)) {
                    e.preventDefault();
                    $('pick').querySelectorAll('input[name="pages[]"]').forEach(i => { i.disabled = PAGES.find(p => p.p === i.value)?.x || false; });
                    return;
                }
                setTimeout(() => $('startBtn').disabled = true, 0);
            });
            draw();

            const ends = [...document.querySelectorAll('.mp-end')];
            const syncEnd = () => { if ($('endSel')) $('endSel').disabled = !ends.some(c => c.checked); };
            ends.forEach(c => c.addEventListener('change', syncEnd));
            if ($('endAll')) $('endAll').addEventListener('change', e => { ends.forEach(c => c.checked = e.target.checked); syncEnd(); });
            document.querySelectorAll('[data-one]').forEach(b => b.addEventListener('click', () => {
                if (!confirm('Bring ' + b.dataset.one + ' back to normal?')) return;
                $('onePage').value = b.dataset.one;
                $('oneForm').submit();
            }));
            const modal = new bootstrap.Modal($('editModal'));
            document.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => {
                $('editPage').value = b.dataset.edit;
                $('editName').textContent = b.dataset.edit;
                $('editEnd').value = b.dataset.end;
                modal.show();
            }));
        })();
    </script>
</body>

</html>
