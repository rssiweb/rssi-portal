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

// Pages that must stay open to Admin, so nobody locks themselves out
const AP_KEEP_ADMIN = ['access_panel.php', 'maintenance_panel.php', 'admin_role_management.php'];

function ap_roles($con): array
{
    $out = [];
    $r = pg_query($con, "SELECT id, role_name FROM roles ORDER BY (role_name = 'Admin') DESC, role_name");
    while ($r && ($row = pg_fetch_assoc($r))) $out[(int) $row['id']] = $row['role_name'];
    return $out;
}

/* ---------- Save (JSON, only the pages that changed) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in) || ($in['action'] ?? '') !== 'save' || !is_array($in['changes'] ?? null)) {
        echo json_encode(['ok' => false, 'error' => 'Nothing to save.']);
        exit;
    }
    if (count($in['changes']) > 1000) {
        echo json_encode(['ok' => false, 'error' => 'Too many pages in one save. Save in smaller groups.']);
        exit;
    }

    $roles = ap_roles($con);
    $adminId = array_search('Admin', $roles, true);
    $files = array_flip(pr_files());
    $known = [];
    $r = pg_query($con, "SELECT page_name FROM pages");
    while ($r && ($row = pg_fetch_row($r))) $known[$row[0]] = true;

    $errors = [];
    $clean = [];
    foreach ($in['changes'] as $c) {
        $name = (string) ($c['p'] ?? '');
        if (!pr_valid_name($name) || (!isset($files[$name]) && !isset($known[$name]))) {
            $errors[] = "$name: unknown page";
            continue;
        }
        $ids = [];
        foreach ((array) ($c['r'] ?? []) as $id) {
            $id = (int) $id;
            if (isset($roles[$id])) $ids[$id] = $id;
        }
        if (in_array($name, AP_KEEP_ADMIN, true) && $adminId !== false && !isset($ids[$adminId])) {
            $errors[] = "$name must stay open to Admin, otherwise nobody can manage it.";
            continue;
        }
        $cat = trim((string) ($c['c'] ?? ''));
        $clean[] = [$name, mb_substr($cat, 0, 60), !empty($c['pc']) ? 't' : 'f', '{' . implode(',', $ids) . '}'];
    }
    if ($errors) {
        echo json_encode(['ok' => false, 'error' => implode("\n", $errors)]);
        exit;
    }

    pg_query($con, 'BEGIN');
    $ok = true;
    foreach ($clean as [$name, $cat, $pc, $ids]) {
        $res = pg_query_params(
            $con,
            "INSERT INTO pages (page_name, page_category, profile_check) VALUES ($1, NULLIF($2, ''), $3)
             ON CONFLICT (page_name) DO UPDATE SET page_category = EXCLUDED.page_category, profile_check = EXCLUDED.profile_check
             RETURNING id",
            [$name, $cat, $pc]
        );
        $pid = $res ? pg_fetch_row($res)[0] ?? null : null;
        if (!$pid) { $ok = false; break; }
        // One row per role: ticked roles get access, the rest do not
        $res = pg_query_params(
            $con,
            "INSERT INTO page_roles (page_id, role_id, has_access)
             SELECT $1, r.id, r.id = ANY($2::int[]) FROM roles r
             ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = EXCLUDED.has_access",
            [$pid, $ids]
        );
        if (!$res) { $ok = false; break; }
    }
    if ($ok) {
        pg_query($con, 'COMMIT');
        echo json_encode(['ok' => true, 'saved' => count($clean)]);
    } else {
        $err = pg_last_error($con);
        pg_query($con, 'ROLLBACK');
        error_log("access_panel save failed: $err");
        echo json_encode(['ok' => false, 'error' => 'Could not save. Nothing was changed. Please try again.']);
    }
    exit;
}

/* ---------- Load: one query for every page ---------- */
$roles = ap_roles($con);
$holders = [];
$r = pg_query($con, "SELECT role, COUNT(*) FROM rssimyaccount_members WHERE filterstatus = 'Active' AND role IS NOT NULL GROUP BY role");
while ($r && ($row = pg_fetch_row($r))) $holders[$row[0]] = (int) $row[1];

$db = [];
$r = pg_query(
    $con,
    "SELECT p.page_name, p.page_category, p.profile_check,
            COALESCE(array_to_string(array_agg(pr.role_id ORDER BY pr.role_id) FILTER (WHERE pr.has_access), ','), '') AS roles
     FROM pages p LEFT JOIN page_roles pr ON pr.page_id = p.id
     GROUP BY p.id, p.page_name, p.page_category, p.profile_check"
);
while ($r && ($row = pg_fetch_assoc($r))) $db[$row['page_name']] = $row;

$titles = pr_titles();
$files = pr_files();
$pages = [];
foreach (array_unique(array_merge($files, array_keys($db))) as $name) {
    $d = $db[$name] ?? null;
    $t = $titles[$name] ?? null;
    $pages[] = [
        'p' => $name,
        't' => $t['title'] ?? '',
        's' => $t['section'] ?? '',
        'm' => $t ? $t['menu'] : false,
        'c' => (string) ($d['page_category'] ?? ''),
        'pc' => ($d['profile_check'] ?? 'f') === 't',
        'r' => $d && $d['roles'] !== '' ? array_map('intval', explode(',', $d['roles'])) : [],
        'f' => in_array($name, $files, true),
    ];
}
usort($pages, fn($a, $b) => strnatcasecmp($a['p'], $b['p']));

$roleList = [];
foreach ($roles as $id => $name) $roleList[] = ['id' => $id, 'n' => $name, 'h' => $holders[$name] ?? 0];

$restricted = count(array_filter($pages, fn($p) => $p['r']));
$profile = count(array_filter($pages, fn($p) => $p['pc']));
$missing = count(array_filter($pages, fn($p) => !$p['f']));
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
        .ap-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
        .ap-bar .form-control, .ap-bar .form-select { width: auto; min-width: 150px; }
        .ap-bar .ap-q { flex: 1 1 220px; }
        .ap-wrap { max-height: 70vh; overflow: auto; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ap-tbl { margin: 0; font-size: .9rem; }
        .ap-tbl thead th { position: sticky; top: 0; z-index: 2; background: #f7f9fc; font-size: .76rem; text-transform: uppercase; letter-spacing: .03em; color: var(--rm-sub); white-space: nowrap; vertical-align: bottom; }
        .ap-tbl thead th small { display: block; text-transform: none; letter-spacing: 0; font-weight: 400; }
        .ap-tbl td { vertical-align: middle; padding-top: 6px; padding-bottom: 6px; }
        .ap-tbl .rc { text-align: center; width: 1%; }
        .ap-tbl .rc .form-check-input { margin: 0; cursor: pointer; }
        .ap-name b { font-weight: 600; }
        .ap-name code { font-size: .78rem; color: var(--rm-sub); background: none; padding: 0; }
        .rm .ap-cat { min-width: 120px; max-width: 170px; padding: 2px 8px; font-size: .85rem; border-color: transparent; background: transparent; }
        .rm .ap-cat:hover, .rm .ap-cat:focus { border-color: var(--rm-line); background: #fff; }
        tr.ap-dirty td { background: #fff8e6; }
        tr.ap-sel td { background: var(--rm-brand-soft); }
        .ap-save { position: sticky; bottom: 0; z-index: 5; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); box-shadow: 0 -4px 16px rgba(20, 40, 80, .08); padding: 10px 14px; margin-top: 12px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .ap-bulk { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; padding: 8px 10px; border-radius: var(--rm-radius); background: var(--rm-brand-soft); margin-bottom: 10px; }
        .ap-bulk .form-select, .ap-bulk .form-control { width: auto; }
        .ap-cols label { display: flex; gap: 8px; align-items: center; padding: 3px 4px; cursor: pointer; }
        .ap-help li { margin-bottom: 4px; }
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
                <div class="rm-stat"><i class="bi bi-file-earmark-code"></i><div class="k">Pages</div><div class="v"><?php echo count($pages); ?></div><div class="n"><?php echo $missing ? $missing . ' saved here but the file is gone' : 'New pages appear here by themselves'; ?></div></div>
                <div class="rm-stat"><i class="bi bi-shield-lock"></i><div class="k">Restricted</div><div class="v"><?php echo $restricted; ?></div><div class="n">Only the ticked roles can open</div></div>
                <div class="rm-stat"><i class="bi bi-globe2"></i><div class="k">Open to everyone</div><div class="v"><?php echo count($pages) - $restricted; ?></div><div class="n">No role ticked</div></div>
                <div class="rm-stat"><i class="bi bi-person-vcard"></i><div class="k">Profile check</div><div class="v"><?php echo $profile; ?></div><div class="n">Need a complete HR profile</div></div>
            </div>

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h5 class="card-title mb-0">Who can open each page</h5>
                        <div class="d-flex gap-2">
                            <a class="btn btn-sm btn-light" data-bs-toggle="collapse" href="#apHelp"><i class="bi bi-question-circle"></i> How access works</a>
                            <a class="btn btn-sm btn-light" href="admin_role_management.php"><i class="bi bi-person-gear"></i> Roles</a>
                        </div>
                    </div>
                    <div class="collapse" id="apHelp">
                        <ul class="ap-help small text-muted mt-3 mb-2">
                            <li><b>No role ticked</b>: everyone who is signed in can open the page.</li>
                            <li><b>One or more roles ticked</b>: only people whose current role is ticked can open it. Everyone else sees "Access Denied".</li>
                            <li>A role column appears here as soon as the role exists. Create roles and give them to people in <a href="admin_role_management.php">Role Management</a>.</li>
                            <li><b>Profile check</b>: the person must finish their HR profile before the page opens.</li>
                            <li>Inactive associates can only open a fixed set of pages (home, leave, documents, certificates and similar), whatever is ticked here.</li>
                            <li>Access Panel, Maintenance Panel and Role Management always stay open to Admin.</li>
                        </ul>
                    </div>

                    <div class="ap-bar mt-3">
                        <input type="search" class="form-control form-control-sm ap-q" id="q" placeholder="Search page, title or category">
                        <select class="form-select form-select-sm" id="fCat"><option value="">All categories</option></select>
                        <select class="form-select form-select-sm" id="fAccess">
                            <option value="">All pages</option>
                            <option value="open">Open to everyone</option>
                            <option value="restricted">Restricted</option>
                            <option value="profile">Profile check on</option>
                            <option value="menu">In the menu</option>
                            <option value="missing">File not found</option>
                            <option value="dirty">Changed, not saved</option>
                        </select>
                        <select class="form-select form-select-sm" id="fRole"><option value="">Any role</option></select>
                        <div class="dropdown">
                            <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside"><i class="bi bi-layout-three-columns"></i> Role columns</button>
                            <div class="dropdown-menu p-2 ap-cols" id="cols" style="max-height:320px;overflow:auto"></div>
                        </div>
                        <span class="small text-muted ms-auto" id="count"></span>
                    </div>

                    <div class="ap-bulk" id="bulk" hidden>
                        <b><span id="selN">0</span> selected</b>
                        <select class="form-select form-select-sm" id="bRole"></select>
                        <button class="btn btn-sm btn-light" data-bulk="give"><i class="bi bi-check2"></i> Give access</button>
                        <button class="btn btn-sm btn-light" data-bulk="take"><i class="bi bi-x"></i> Remove access</button>
                        <button class="btn btn-sm btn-light" data-bulk="open"><i class="bi bi-globe2"></i> Open to everyone</button>
                        <input class="form-control form-control-sm" id="bCat" list="catList" placeholder="Category" style="max-width:150px">
                        <button class="btn btn-sm btn-light" data-bulk="cat">Set category</button>
                        <button class="btn btn-sm btn-light" data-bulk="pc1">Profile check on</button>
                        <button class="btn btn-sm btn-light" data-bulk="pc0">Profile check off</button>
                        <button class="btn btn-sm btn-link ms-auto" data-bulk="clear">Clear selection</button>
                    </div>

                    <div class="ap-wrap">
                        <table class="table ap-tbl">
                            <thead id="thead"></thead>
                            <tbody id="tbody"></tbody>
                        </table>
                        <div class="rm-empty" id="empty" hidden><i class="bi bi-search"></i>No page matches these filters.</div>
                    </div>
                    <datalist id="catList"></datalist>

                    <div class="ap-save" id="saveBar" hidden>
                        <i class="bi bi-pencil-square text-warning"></i>
                        <span><b id="dirtyN">0</b> page(s) changed and not saved yet.</span>
                        <button class="btn btn-sm btn-link" id="showDirty">Show them</button>
                        <div class="ms-auto d-flex gap-2">
                            <button class="btn btn-sm btn-light" id="undo">Undo changes</button>
                            <button class="btn btn-sm btn-primary" id="save"><i class="bi bi-check2-circle"></i> Save changes</button>
                        </div>
                    </div>
                    <div id="msg" class="mt-2"></div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const ROLES = <?php echo json_encode($roleList, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            const PAGES = <?php echo json_encode($pages, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            const KEEP_ADMIN = <?php echo json_encode(AP_KEEP_ADMIN); ?>;
            const ADMIN = (ROLES.find(r => r.n === 'Admin') || {}).id;
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const byName = {};
            const orig = {};
            PAGES.forEach(p => { p.r = p.r.slice().sort((a, b) => a - b); byName[p.p] = p; orig[p.p] = JSON.stringify([p.c, p.pc, p.r]); });
            const isDirty = p => JSON.stringify([p.c, p.pc, p.r]) !== orig[p.p];
            const sel = new Set();

            // Role columns the viewer chose to see (kept in this browser)
            let shown;
            try { shown = JSON.parse(localStorage.getItem('apCols') || 'null'); } catch (e) { shown = null; }
            if (!Array.isArray(shown)) shown = ROLES.map(r => r.id);
            const visibleRoles = () => ROLES.filter(r => shown.includes(r.id));

            // Filters
            const cats = () => [...new Set(PAGES.map(p => p.c).filter(Boolean))].sort((a, b) => a.localeCompare(b));
            function fillCats() {
                const cur = $('fCat').value;
                $('fCat').innerHTML = '<option value="">All categories</option><option value="-">No category</option>' + cats().map(c => `<option>${esc(c)}</option>`).join('');
                $('fCat').value = cur;
                $('catList').innerHTML = cats().map(c => `<option value="${esc(c)}">`).join('');
            }
            $('fRole').innerHTML = '<option value="">Any role</option>' + ROLES.map(r => `<option value="${r.id}">${esc(r.n)} can open</option>`).join('');
            $('bRole').innerHTML = ROLES.map(r => `<option value="${r.id}">${esc(r.n)}</option>`).join('');
            $('cols').innerHTML = ROLES.map(r => `<label><input type="checkbox" class="form-check-input m-0" value="${r.id}" ${shown.includes(r.id) ? 'checked' : ''}> ${esc(r.n)}</label>`).join('') || '<div class="small text-muted p-2">No roles yet.</div>';

            const who = p => {
                if (!p.r.length) return '<span class="rm-pill muted">Everyone</span>';
                const names = p.r.map(id => (ROLES.find(r => r.id === id) || {}).n).filter(Boolean);
                return `<span class="rm-pill info" title="${esc(names.join(', '))}">${names.length === 1 ? esc(names[0]) + ' only' : names.length + ' roles'}</span>`;
            };

            function head() {
                $('thead').innerHTML = '<tr><th class="rc"><input type="checkbox" class="form-check-input" id="selAll" title="Select all shown"></th><th>Page</th><th>Category</th><th class="rc">Profile<small>check</small></th>' +
                    visibleRoles().map(r => `<th class="rc">${esc(r.n)}<small>${r.h} active</small></th>`).join('') + '<th>Who can open</th></tr>';
            }

            function rowHtml(p) {
                const roleCells = visibleRoles().map(r => `<td class="rc"><input type="checkbox" class="form-check-input" data-role="${r.id}" ${p.r.includes(r.id) ? 'checked' : ''} aria-label="${esc(r.n)}"></td>`).join('');
                const extra = [];
                if (!p.f) extra.push('<span class="rm-pill bad">File not found</span>');
                if (p.s) extra.push(esc(p.s));
                return `<td class="rc"><input type="checkbox" class="form-check-input" data-sel ${sel.has(p.p) ? 'checked' : ''}></td>
                    <td class="ap-name">${p.t ? `<b>${esc(p.t)}</b><br>` : ''}<code>${esc(p.p)}</code>${extra.length ? ' <small class="text-muted">· ' + extra.join(' · ') + '</small>' : ''}</td>
                    <td><input class="form-control ap-cat" data-cat list="catList" value="${esc(p.c)}" placeholder="—"></td>
                    <td class="rc"><div class="form-check form-switch d-inline-block m-0"><input class="form-check-input" type="checkbox" data-pc ${p.pc ? 'checked' : ''}></div></td>
                    ${roleCells}<td data-who>${who(p)}</td>`;
            }

            function matches(p) {
                const q = $('q').value.trim().toLowerCase();
                if (q && !(p.p + ' ' + p.t + ' ' + p.c + ' ' + p.s).toLowerCase().includes(q)) return false;
                const c = $('fCat').value;
                if (c === '-' ? p.c : (c && p.c !== c)) return false;
                const a = $('fAccess').value;
                if (a === 'open' && p.r.length) return false;
                if (a === 'restricted' && !p.r.length) return false;
                if (a === 'profile' && !p.pc) return false;
                if (a === 'menu' && !p.m) return false;
                if (a === 'missing' && p.f) return false;
                if (a === 'dirty' && !isDirty(p)) return false;
                const r = +$('fRole').value;
                if (r && p.r.length && !p.r.includes(r)) return false; // "can open": restricted to that role, or open to everyone
                return true;
            }

            function render() {
                head();
                const list = PAGES.filter(matches);
                const tb = $('tbody');
                const frag = document.createDocumentFragment();
                list.forEach(p => {
                    const tr = document.createElement('tr');
                    tr.dataset.p = p.p;
                    tr.className = (isDirty(p) ? 'ap-dirty ' : '') + (sel.has(p.p) ? 'ap-sel' : '');
                    tr.innerHTML = rowHtml(p);
                    frag.appendChild(tr);
                });
                tb.replaceChildren(frag);
                $('empty').hidden = list.length > 0;
                $('count').textContent = list.length + ' of ' + PAGES.length + ' pages';
                state();
            }

            function refreshRow(p) {
                const tr = $('tbody').querySelector(`tr[data-p="${CSS.escape(p.p)}"]`);
                if (!tr) return;
                tr.classList.toggle('ap-dirty', isDirty(p));
                tr.querySelector('[data-who]').innerHTML = who(p);
                tr.querySelectorAll('[data-role]').forEach(cb => cb.checked = p.r.includes(+cb.dataset.role));
                tr.querySelector('[data-pc]').checked = p.pc;
                const ci = tr.querySelector('[data-cat]');
                if (document.activeElement !== ci) ci.value = p.c;
            }

            function state() {
                const n = PAGES.filter(isDirty).length;
                $('dirtyN').textContent = n;
                $('saveBar').hidden = n === 0;
                $('selN').textContent = sel.size;
                $('bulk').hidden = sel.size === 0;
                const all = $('selAll');
                if (all) {
                    const rows = [...$('tbody').rows];
                    all.checked = rows.length > 0 && rows.every(tr => sel.has(tr.dataset.p));
                }
            }

            const setRoles = (p, ids) => { p.r = [...new Set(ids)].sort((a, b) => a - b); };

            // Edits in the table (one listener for every row)
            $('tbody').addEventListener('change', e => {
                const tr = e.target.closest('tr');
                if (!tr) return;
                const p = byName[tr.dataset.p];
                const t = e.target;
                if (t.hasAttribute('data-sel')) {
                    t.checked ? sel.add(p.p) : sel.delete(p.p);
                    tr.classList.toggle('ap-sel', t.checked);
                } else if (t.dataset.role) {
                    const id = +t.dataset.role;
                    setRoles(p, t.checked ? [...p.r, id] : p.r.filter(x => x !== id));
                } else if (t.hasAttribute('data-pc')) {
                    p.pc = t.checked;
                } else if (t.hasAttribute('data-cat')) {
                    p.c = t.value.trim();
                    fillCats();
                }
                refreshRow(p);
                state();
            });
            $('tbody').addEventListener('input', e => {
                if (!e.target.hasAttribute('data-cat')) return;
                const p = byName[e.target.closest('tr').dataset.p];
                p.c = e.target.value.trim();
                refreshRow(p);
                state();
            });
            $('thead').addEventListener('change', e => {
                if (e.target.id !== 'selAll') return;
                [...$('tbody').rows].forEach(tr => e.target.checked ? sel.add(tr.dataset.p) : sel.delete(tr.dataset.p));
                render();
            });

            // Bulk actions on the selected pages
            $('bulk').addEventListener('click', e => {
                const b = e.target.closest('[data-bulk]');
                if (!b) return;
                const act = b.dataset.bulk;
                if (act === 'clear') { sel.clear(); render(); return; }
                const id = +$('bRole').value;
                const cat = $('bCat').value.trim();
                sel.forEach(name => {
                    const p = byName[name];
                    if (act === 'give') setRoles(p, [...p.r, id]);
                    if (act === 'take') setRoles(p, p.r.filter(x => x !== id));
                    if (act === 'open') setRoles(p, []);
                    if (act === 'cat') p.c = cat;
                    if (act === 'pc1') p.pc = true;
                    if (act === 'pc0') p.pc = false;
                });
                fillCats();
                render();
            });

            ['q', 'fCat', 'fAccess', 'fRole'].forEach(id => $(id).addEventListener(id === 'q' ? 'input' : 'change', render));
            $('cols').addEventListener('change', () => {
                shown = [...$('cols').querySelectorAll('input:checked')].map(i => +i.value);
                try { localStorage.setItem('apCols', JSON.stringify(shown)); } catch (e) {}
                render();
            });
            $('showDirty').addEventListener('click', () => { $('fAccess').value = 'dirty'; render(); });
            $('undo').addEventListener('click', () => {
                PAGES.forEach(p => { [p.c, p.pc, p.r] = JSON.parse(orig[p.p]); });
                fillCats();
                render();
            });

            function note(kind, text) {
                $('msg').innerHTML = `<div class="alert alert-${kind} alert-dismissible mb-0" style="white-space:pre-line">${esc(text)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`;
            }

            $('save').addEventListener('click', async () => {
                const changed = PAGES.filter(isDirty);
                const bad = changed.filter(p => KEEP_ADMIN.includes(p.p) && ADMIN && !p.r.includes(ADMIN));
                if (bad.length) { note('warning', bad.map(p => p.p).join(', ') + ' must stay open to Admin.'); return; }
                const btn = $('save');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                try {
                    const res = await fetch('access_panel.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'fetch' },
                        body: JSON.stringify({ action: 'save', changes: changed.map(p => ({ p: p.p, c: p.c, pc: p.pc, r: p.r })) })
                    });
                    const out = await res.json();
                    if (!out.ok) throw new Error(out.error || 'Could not save.');
                    changed.forEach(p => { orig[p.p] = JSON.stringify([p.c, p.pc, p.r]); });
                    if ($('fAccess').value === 'dirty') $('fAccess').value = '';
                    render();
                    note('success', `Saved ${out.saved} page${out.saved === 1 ? '' : 's'}. The change applies the next time someone opens the page.`);
                } catch (err) {
                    note('danger', err.message || 'Could not save. Please try again.');
                } finally {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check2-circle"></i> Save changes';
                }
            });

            window.addEventListener('beforeunload', e => { if (PAGES.some(isDirty)) { e.preventDefault(); e.returnValue = ''; } });

            fillCats();
            render();
        })();
    </script>
</body>

</html>
