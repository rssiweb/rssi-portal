<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

// CSRF token for every form on this page
if (empty($_SESSION['em_csrf'])) {
    $_SESSION['em_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['em_csrf'];
?>
<?php
/* =====================================================================
 * Manage Exam Groups (test_exam_groups) and Exam Masters (test_exam_master)
 *   Group  = Civil Services, Banking, SSC, IT, AI ...
 *   Master = UPSC CSE, SBI PO, SSC CGL, TCS NQT, Claude AI ...  (belongs to one group)
 * ===================================================================== */

// Save a message, go back to the same page (on the right tab) and stop
function emFlash($type, $msg, $tab = 'groups')
{
    $_SESSION['em_flash'] = ['type' => $type, 'msg' => $msg];
    $url = strtok($_SERVER['REQUEST_URI'], '#');
    // Come back to the group that was open (sent by the page as "back", e.g. g12)
    $back = (string)($_POST['back'] ?? '');
    if (preg_match('/^g\d{1,9}$/', $back)) $tab = $back;
    header("Location: " . $url . "#" . $tab);
    exit;
}

// Trim and collapse repeated spaces
function cleanName($s)
{
    $t = preg_replace('/\s+/u', ' ', trim((string)$s));
    return $t === null ? '' : $t;
}

// "one name per line" -> unique list of clean names
function parseNames($raw)
{
    $out = [];
    foreach (preg_split('/\R/u', (string)$raw) as $line) {
        $n = cleanName($line);
        if ($n !== '') {
            $out[mb_strtolower($n, 'UTF-8')] = $n;
        }
    }
    return array_values($out);
}

function countRows($con, $sql, $id)
{
    $r = pg_query_params($con, $sql, [$id]);
    return $r ? (int)pg_fetch_result($r, 0, 0) : 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['em_action'])) {
    $action = $_POST['em_action'];
    $tab = (strpos($action, 'master') !== false) ? 'masters' : 'groups';

    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        emFlash('danger', 'Your session expired. Please try again.', $tab);
    }

    $id = (int)($_POST['id'] ?? 0);

    switch ($action) {

        /* ---------------- Exam Group: add / edit ---------------- */
        case 'save_group':
            $isActive = isset($_POST['is_active']) ? 'true' : 'false';
            $names = $id ? [cleanName($_POST['name'] ?? '')] : parseNames($_POST['names'] ?? '');
            $names = array_values(array_filter($names, 'strlen'));
            if (!$names) {
                emFlash('danger', 'Please enter a group name.', 'groups');
            }

            $added = 0;
            $skipped = [];
            foreach ($names as $n) {
                if (mb_strlen($n) > 150) {
                    emFlash('danger', 'Group name is too long (max 150 characters): ' . mb_substr($n, 0, 40) . '...', 'groups');
                }
                $dup = pg_query_params(
                    $con,
                    "SELECT 1 FROM test_exam_groups WHERE lower(btrim(group_name)) = lower($1) AND id <> $2",
                    [$n, $id]
                );
                if ($dup && pg_num_rows($dup) > 0) {
                    $skipped[] = $n;
                    continue;
                }
                if ($id) {
                    $ok = pg_query_params($con, "UPDATE test_exam_groups SET group_name = $1, is_active = $2 WHERE id = $3", [$n, $isActive, $id]);
                } else {
                    $ok = pg_query_params($con, "INSERT INTO test_exam_groups (group_name, is_active) VALUES ($1, $2)", [$n, $isActive]);
                }
                if (!$ok) {
                    emFlash('danger', 'Could not save the group: ' . pg_last_error($con), 'groups');
                }
                $added++;
            }

            if ($id) {
                if ($skipped) {
                    emFlash('danger', 'A group named "' . $skipped[0] . '" already exists.', 'groups');
                }
                emFlash('success', 'Exam group updated.', 'groups');
            }
            $msg = $added . ' exam group(s) added.';
            if ($skipped) {
                $msg .= ' Skipped (already exist): ' . implode(', ', $skipped) . '.';
            }
            emFlash($added ? 'success' : 'warning', $msg, 'groups');
            break;

        /* ---------------- Exam Group: activate / deactivate ---------------- */
        case 'toggle_group':
            $ok = pg_query_params($con, "UPDATE test_exam_groups SET is_active = NOT is_active WHERE id = $1", [$id]);
            emFlash($ok ? 'success' : 'danger', $ok ? 'Group status updated.' : 'Could not update the group.', 'groups');
            break;

        /* ---------------- Exam Group: delete (only if empty) ---------------- */
        case 'delete_group':
            $m = countRows($con, "SELECT COUNT(*) FROM test_exam_master WHERE group_id = $1", $id);
            if ($m > 0) {
                emFlash('danger', "This group has $m exam master(s). Move or delete them first, or just deactivate the group.", 'groups');
            }
            $ok = pg_query_params($con, "DELETE FROM test_exam_groups WHERE id = $1", [$id]);
            emFlash($ok ? 'success' : 'danger', $ok ? 'Exam group deleted.' : 'Could not delete the group.', 'groups');
            break;

        /* ---------------- Exam Master: add / edit ---------------- */
        case 'save_master':
            $isActive = isset($_POST['is_active']) ? 'true' : 'false';
            $groupId = (int)($_POST['group_id'] ?? 0);

            $g = pg_query_params($con, "SELECT is_active FROM test_exam_groups WHERE id = $1", [$groupId]);
            $grow = $g ? pg_fetch_assoc($g) : false;
            if (!$grow) {
                emFlash('danger', 'Please select a valid exam group.', 'masters');
            }
            if ($grow['is_active'] !== 't') {
                // an inactive group is allowed only when editing a master that already belongs to it
                $same = false;
                if ($id) {
                    $cur = pg_query_params($con, "SELECT group_id FROM test_exam_master WHERE id = $1", [$id]);
                    $same = $cur && ((int)pg_fetch_result($cur, 0, 0) === $groupId);
                }
                if (!$same) {
                    emFlash('danger', 'That exam group is inactive. Please choose an active group.', 'masters');
                }
            }

            $names = $id ? [cleanName($_POST['name'] ?? '')] : parseNames($_POST['names'] ?? '');
            $names = array_values(array_filter($names, 'strlen'));
            if (!$names) {
                emFlash('danger', 'Please enter an exam master name.', 'masters');
            }

            $added = 0;
            $skipped = [];
            foreach ($names as $n) {
                if (mb_strlen($n) > 200) {
                    emFlash('danger', 'Exam master name is too long (max 200 characters): ' . mb_substr($n, 0, 40) . '...', 'masters');
                }
                $dup = pg_query_params(
                    $con,
                    "SELECT 1 FROM test_exam_master WHERE group_id = $1 AND lower(btrim(exam_name)) = lower($2) AND id <> $3",
                    [$groupId, $n, $id]
                );
                if ($dup && pg_num_rows($dup) > 0) {
                    $skipped[] = $n;
                    continue;
                }
                if ($id) {
                    $ok = pg_query_params($con, "UPDATE test_exam_master SET group_id = $1, exam_name = $2, is_active = $3 WHERE id = $4", [$groupId, $n, $isActive, $id]);
                } else {
                    $ok = pg_query_params($con, "INSERT INTO test_exam_master (group_id, exam_name, is_active) VALUES ($1, $2, $3)", [$groupId, $n, $isActive]);
                }
                if (!$ok) {
                    emFlash('danger', 'Could not save the exam master: ' . pg_last_error($con), 'masters');
                }
                $added++;
            }

            if ($id) {
                if ($skipped) {
                    emFlash('danger', 'An exam master named "' . $skipped[0] . '" already exists in that group.', 'masters');
                }
                emFlash('success', 'Exam master updated.', 'masters');
            }
            $msg = $added . ' exam master(s) added.';
            if ($skipped) {
                $msg .= ' Skipped (already exist in this group): ' . implode(', ', $skipped) . '.';
            }
            emFlash($added ? 'success' : 'warning', $msg, 'masters');
            break;

        /* ---------------- Exam Master: activate / deactivate ---------------- */
        case 'toggle_master':
            $ok = pg_query_params($con, "UPDATE test_exam_master SET is_active = NOT is_active WHERE id = $1", [$id]);
            emFlash($ok ? 'success' : 'danger', $ok ? 'Exam master status updated.' : 'Could not update the exam master.', 'masters');
            break;

        /* ---------------- Exam Master: delete (only if no exams use it) ---------------- */
        case 'delete_master':
            $e = countRows($con, "SELECT COUNT(*) FROM test_exams WHERE exam_master_id = $1", $id);
            if ($e > 0) {
                emFlash('danger', "$e exam(s) use this exam master. Move them to another master first, or just deactivate it.", 'masters');
            }
            $ok = pg_query_params($con, "DELETE FROM test_exam_master WHERE id = $1", [$id]);
            emFlash($ok ? 'success' : 'danger', $ok ? 'Exam master deleted.' : 'Could not delete the exam master.', 'masters');
            break;
    }
}

// One-time message from the previous action
$flash = $_SESSION['em_flash'] ?? null;
unset($_SESSION['em_flash']);

// ---- Data for the page ----
$groupsResult = pg_query($con, "
    SELECT g.id, g.group_name, g.is_active, g.created_at,
           COUNT(DISTINCT m.id) AS master_count,
           COUNT(DISTINCT e.id) AS exam_count
    FROM test_exam_groups g
    LEFT JOIN test_exam_master m ON m.group_id = g.id
    LEFT JOIN test_exams e ON e.exam_master_id = m.id
    GROUP BY g.id
    ORDER BY g.group_name
");
if (!$groupsResult) {
    die("Error fetching exam groups: " . pg_last_error($con));
}
$groups = [];
while ($row = pg_fetch_assoc($groupsResult)) {
    $groups[] = $row;
}

$mastersResult = pg_query($con, "
    SELECT m.id, m.group_id, m.exam_name, m.is_active, m.created_at,
           g.group_name,
           COUNT(e.id) AS exam_count
    FROM test_exam_master m
    JOIN test_exam_groups g ON g.id = m.group_id
    LEFT JOIN test_exams e ON e.exam_master_id = m.id
    GROUP BY m.id, g.id
    ORDER BY g.group_name, m.exam_name
");
if (!$mastersResult) {
    die("Error fetching exam masters: " . pg_last_error($con));
}
$masters = [];
while ($row = pg_fetch_assoc($mastersResult)) {
    $masters[] = $row;
}

// Group list for the dropdowns (JS)
$groupOptions = [];
foreach ($groups as $g) {
    $groupOptions[] = ['id' => (int)$g['id'], 'name' => $g['group_name'], 'is_active' => ($g['is_active'] === 't')];
}
?>
<?php
$J = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
$gData = array_map(fn($g) => ['id' => (int) $g['id'], 'name' => $g['group_name'], 'active' => $g['is_active'] === 't', 'masters' => (int) $g['master_count'], 'exams' => (int) $g['exam_count'], 'created' => $g['created_at'] ? date('d M Y', strtotime($g['created_at'])) : ''], $groups);
$mData = array_map(fn($m) => ['id' => (int) $m['id'], 'group_id' => (int) $m['group_id'], 'name' => $m['exam_name'], 'active' => $m['is_active'] === 't', 'exams' => (int) $m['exam_count'], 'created' => $m['created_at'] ? date('d M Y', strtotime($m['created_at'])) : ''], $masters);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .gm-flow { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: .88rem; color: var(--rm-sub); }
        .gm-flow b { color: var(--rm-ink); font-weight: 600; }
        .gm-list { max-height: 62vh; overflow: auto; margin: 0 -6px; }
        .gm-g { display: flex; align-items: center; gap: 10px; padding: 9px 10px; border-radius: 10px; cursor: pointer; margin: 0 6px 2px; }
        .gm-g:hover { background: #f7f9fc; }
        .gm-g.on { background: var(--rm-brand-soft); }
        .gm-g .nm { flex: 1; min-width: 0; }
        .gm-g .nm b { display: block; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .gm-g .nm small { color: var(--rm-sub); }
        .gm-g.off .nm b { color: var(--rm-sub); }
        .gm-tbl td { vertical-align: middle; font-size: .9rem; }
        .gm-tbl small { color: var(--rm-sub); }
        .gm-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; }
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
            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible"><?= htmlspecialchars($flash['msg']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="gm-flow mb-3">
                <span><b>Exam group</b> (Civil Services, Banking…)</span><i class="bi bi-arrow-right"></i>
                <span><b>Exam master</b> (UPSC CSE, SBI PO…)</span><i class="bi bi-arrow-right"></i>
                <span><b>Exams</b> (mock tests, in <a href="exam_management.php">Exam Management</a>)</span>
            </div>

            <div class="row">
                <div class="col-lg-4">
                    <div class="card">
                        <div class="card-body">
                            <div class="gm-head mb-2">
                                <h5 class="card-title mb-0">Exam groups <span>· <?= count($groups) ?></span></h5>
                                <button type="button" class="btn btn-sm btn-primary" id="addGroupBtn"><i class="bi bi-plus-lg"></i> Group</button>
                            </div>
                            <div class="d-flex gap-2 mb-2">
                                <input type="search" class="form-control form-control-sm" id="gq" placeholder="Find a group">
                                <select id="fGStatus" class="form-select form-select-sm" style="width:auto">
                                    <option value="">All</option>
                                    <option value="1">Active</option>
                                    <option value="0">Inactive</option>
                                </select>
                            </div>
                            <div class="gm-list" id="gList"></div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8">
                    <div class="card">
                        <div class="card-body">
                            <div class="gm-head mb-1">
                                <div>
                                    <h5 class="card-title mb-0" id="mTitle">Exam masters</h5>
                                    <div class="small text-muted" id="mSub"></div>
                                </div>
                                <div class="d-flex gap-2" id="gActions"></div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 my-2">
                                <input type="search" class="form-control form-control-sm" id="mq" placeholder="Find an exam master" style="max-width:260px">
                                <select id="fMStatus" class="form-select form-select-sm" style="width:auto">
                                    <option value="">Active and inactive</option>
                                    <option value="1">Active</option>
                                    <option value="0">Inactive</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-primary ms-auto" id="addMasterBtn"><i class="bi bi-plus-lg"></i> Exam master</button>
                            </div>
                            <div class="table-responsive">
                                <table class="table gm-tbl mb-0">
                                    <thead><tr><th>Exam master</th><th>Exams</th><th>Status</th><th class="text-end"></th></tr></thead>
                                    <tbody id="mBody"></tbody>
                                </table>
                            </div>
                            <div class="rm-empty" id="mEmpty" hidden><i class="bi bi-diagram-3"></i><span></span></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Exam group -->
    <div class="modal fade" id="groupModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="em_action" value="save_group">
                <input type="hidden" name="id" id="groupId" value="">
                <div class="modal-header"><h5 class="modal-title" id="groupModalLabel">New exam group</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div id="groupNamesWrap">
                        <label for="groupNames" class="form-label">Group names</label>
                        <textarea class="form-control" id="groupNames" name="names" rows="4" placeholder="Civil Services&#10;Banking&#10;SSC" required></textarea>
                        <div class="form-text">One per line to add several at once.</div>
                    </div>
                    <div id="groupNameWrap" hidden>
                        <label for="groupName" class="form-label">Group name</label>
                        <input type="text" class="form-control" id="groupName" name="name" maxlength="150">
                    </div>
                    <div class="form-check form-switch mt-3"><input type="checkbox" class="form-check-input" id="groupActive" name="is_active" value="1" checked><label class="form-check-label" for="groupActive">Active</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>

    <!-- Exam master -->
    <div class="modal fade" id="masterModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="em_action" value="save_master">
                <input type="hidden" name="id" id="masterId" value="">
                <div class="modal-header"><h5 class="modal-title" id="masterModalLabel">New exam master</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label for="masterGroup" class="form-label">Exam group</label>
                    <select class="form-select" id="masterGroup" name="group_id" required></select>
                    <div id="masterNamesWrap" class="mt-3">
                        <label for="masterNames" class="form-label">Exam master names</label>
                        <textarea class="form-control" id="masterNames" name="names" rows="4" placeholder="UPSC CSE&#10;UPSC CAPF&#10;State PSC" required></textarea>
                        <div class="form-text">One per line to add several at once.</div>
                    </div>
                    <div id="masterNameWrap" class="mt-3" hidden>
                        <label for="masterName" class="form-label">Exam master name</label>
                        <input type="text" class="form-control" id="masterName" name="name" maxlength="200">
                        <div class="form-text">Changing the group moves this master and all its exams to that group.</div>
                    </div>
                    <div class="form-check form-switch mt-3"><input type="checkbox" class="form-check-input" id="masterActive" name="is_active" value="1" checked><label class="form-check-label" for="masterActive">Active</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>

    <!-- Toggle / delete (one form, filled by the buttons) -->
    <form method="POST" id="actForm" hidden>
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="em_action" id="actAction">
        <input type="hidden" name="id" id="actId">
        <input type="hidden" name="back" id="actBack">
    </form>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const GROUPS = <?= json_encode($gData, $J) ?>;
            const MASTERS = <?= json_encode($mData, $J) ?>;
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            // Which group is open: from the address (#g12), else the first group
            let cur = (location.hash.match(/^#g(\d+)$/) || [])[1];
            cur = cur ? +cur : (GROUPS[0] ? GROUPS[0].id : null);
            if (location.hash === '#masters' || location.hash === '#groups') cur = GROUPS[0] ? GROUPS[0].id : null;

            function act(action, id, msg) {
                if (!confirm(msg)) return;
                $('actAction').value = action;
                $('actId').value = id;
                $('actBack').value = cur ? 'g' + cur : '';
                $('actForm').submit();
            }

            function drawGroups() {
                const q = $('gq').value.trim().toLowerCase(), s = $('fGStatus').value;
                const list = GROUPS.filter(g => (!q || g.name.toLowerCase().includes(q)) && (!s || g.active === (s === '1')));
                $('gList').innerHTML = list.map(g => `<div class="gm-g ${g.id === cur ? 'on' : ''} ${g.active ? '' : 'off'}" data-g="${g.id}">
                    <div class="nm"><b>${esc(g.name)}</b><small>${g.masters} master${g.masters === 1 ? '' : 's'} · ${g.exams} exam${g.exams === 1 ? '' : 's'}</small></div>
                    ${g.active ? '' : '<span class="rm-pill muted">Inactive</span>'}</div>`).join('') ||
                    `<div class="rm-empty py-4"><i class="bi bi-collection"></i>${GROUPS.length ? 'No group matches.' : 'No exam groups yet. Add the first one.'}</div>`;
            }

            function drawMasters() {
                const g = GROUPS.find(x => x.id === cur);
                const q = $('mq').value.trim().toLowerCase(), s = $('fMStatus').value;
                $('mTitle').textContent = g ? g.name : 'Exam masters';
                $('mSub').innerHTML = g ? `${g.active ? '<span class="rm-pill ok">Active</span>' : '<span class="rm-pill muted">Inactive</span>'} · Created ${esc(g.created)} · ${g.exams} exam${g.exams === 1 ? '' : 's'}` : '';
                $('gActions').innerHTML = g ? `<button class="btn btn-sm btn-light" data-gedit title="Rename"><i class="bi bi-pencil"></i> Edit</button>
                    <button class="btn btn-sm btn-light" data-gtoggle>${g.active ? 'Deactivate' : 'Activate'}</button>
                    <button class="btn btn-sm btn-light" data-gdel ${g.masters ? 'disabled title="Has exam masters: deactivate instead"' : 'title="Delete"'}><i class="bi bi-trash"></i></button>` : '';
                $('addMasterBtn').disabled = !GROUPS.some(x => x.active);
                const list = MASTERS.filter(m => m.group_id === cur && (!q || m.name.toLowerCase().includes(q)) && (!s || m.active === (s === '1')));
                $('mBody').innerHTML = list.map(m => `<tr>
                    <td><b>${esc(m.name)}</b><br><small>#${m.id} · Created ${esc(m.created)}</small></td>
                    <td>${m.exams ? `<a href="exam_management.php">${m.exams} exam${m.exams === 1 ? '' : 's'}</a>` : '<small>None</small>'}</td>
                    <td><span class="rm-pill ${m.active ? 'ok' : 'muted'}">${m.active ? 'Active' : 'Inactive'}</span></td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-light" data-medit="${m.id}" title="Edit"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-light" data-mtoggle="${m.id}">${m.active ? 'Deactivate' : 'Activate'}</button>
                        <button class="btn btn-sm btn-light" data-mdel="${m.id}" ${m.exams ? 'disabled title="Used by exams: deactivate instead"' : 'title="Delete"'}><i class="bi bi-trash"></i></button>
                    </td></tr>`).join('');
                const total = MASTERS.filter(m => m.group_id === cur).length;
                $('mEmpty').hidden = list.length > 0;
                $('mEmpty').querySelector('span').textContent = !g ? 'Choose or add an exam group.' : total ? 'No exam master matches.' : 'No exam masters in this group yet.';
            }
            const draw = () => { drawGroups(); drawMasters(); };

            $('gList').addEventListener('click', e => {
                const el = e.target.closest('[data-g]');
                if (!el) return;
                cur = +el.dataset.g;
                history.replaceState(null, '', '#g' + cur);
                draw();
            });
            ['gq', 'fGStatus'].forEach(id => $(id).addEventListener(id === 'gq' ? 'input' : 'change', drawGroups));
            ['mq', 'fMStatus'].forEach(id => $(id).addEventListener(id === 'mq' ? 'input' : 'change', drawMasters));

            /* ---------- Group modal ---------- */
            const groupModal = { show: () => bootstrap.Modal.getOrCreateInstance($('groupModal')).show() };
            function groupMode(edit) {
                $('groupNamesWrap').hidden = edit;
                $('groupNameWrap').hidden = !edit;
                $('groupNames').disabled = edit;
                $('groupName').disabled = !edit;
                $('groupName').required = edit;
                $('groupModalLabel').textContent = edit ? 'Edit exam group' : 'New exam groups';
            }
            $('addGroupBtn').addEventListener('click', () => {
                $('groupId').value = '';
                $('groupNames').value = '';
                $('groupActive').checked = true;
                groupMode(false);
                groupModal.show();
            });
            $('gActions').addEventListener('click', e => {
                const g = GROUPS.find(x => x.id === cur);
                if (!g) return;
                if (e.target.closest('[data-gedit]')) {
                    $('groupId').value = g.id;
                    $('groupName').value = g.name;
                    $('groupActive').checked = g.active;
                    groupMode(true);
                    groupModal.show();
                }
                if (e.target.closest('[data-gtoggle]')) act('toggle_group', g.id, g.active ? `Deactivate "${g.name}"? It will no longer be offered for new exam masters or exams.${g.exams ? ' Its ' + g.exams + ' exam(s) are not changed.' : ''}` : `Activate "${g.name}" again?`);
                if (e.target.closest('[data-gdel]')) act('delete_group', g.id, `Delete the exam group "${g.name}"? This cannot be undone.`);
            });

            /* ---------- Master modal ---------- */
            const masterModal = { show: () => bootstrap.Modal.getOrCreateInstance($('masterModal')).show() };
            function fillGroupSelect(sel) {
                $('masterGroup').innerHTML = `<option value="">${GROUPS.some(g => g.active) ? 'Choose a group' : 'Create an exam group first'}</option>` +
                    GROUPS.filter(g => g.active || String(g.id) === String(sel)).map(g => `<option value="${g.id}">${esc(g.name)}${g.active ? '' : ' (inactive)'}</option>`).join('');
                $('masterGroup').value = sel ? String(sel) : '';
            }
            function masterMode(edit) {
                $('masterNamesWrap').hidden = edit;
                $('masterNameWrap').hidden = !edit;
                $('masterNames').disabled = edit;
                $('masterName').disabled = !edit;
                $('masterName').required = edit;
                $('masterModalLabel').textContent = edit ? 'Edit exam master' : 'New exam masters';
            }
            $('addMasterBtn').addEventListener('click', () => {
                $('masterId').value = '';
                $('masterNames').value = '';
                $('masterActive').checked = true;
                const g = GROUPS.find(x => x.id === cur);
                fillGroupSelect(g && g.active ? g.id : '');
                masterMode(false);
                masterModal.show();
            });
            $('mBody').addEventListener('click', e => {
                const b = e.target.closest('[data-medit],[data-mtoggle],[data-mdel]');
                if (!b) return;
                const m = MASTERS.find(x => String(x.id) === (b.dataset.medit || b.dataset.mtoggle || b.dataset.mdel));
                if (b.dataset.medit) {
                    $('masterId').value = m.id;
                    $('masterName').value = m.name;
                    $('masterActive').checked = m.active;
                    fillGroupSelect(m.group_id);
                    masterMode(true);
                    masterModal.show();
                }
                if (b.dataset.mtoggle) act('toggle_master', m.id, m.active ? `Deactivate "${m.name}"? It will no longer be offered for new exams.${m.exams ? ' Its ' + m.exams + ' exam(s) are not changed.' : ''}` : `Activate "${m.name}" again?`);
                if (b.dataset.mdel) act('delete_master', m.id, `Delete the exam master "${m.name}"? This cannot be undone.`);
            });
            // After saving, come back to the same group
            document.querySelectorAll('#groupModal form, #masterModal form').forEach(f => f.addEventListener('submit', () => {
                const g = f.querySelector('[name=group_id]');
                let back = f.querySelector('[name=back]');
                if (!back) { back = document.createElement('input'); back.type = 'hidden'; back.name = 'back'; f.appendChild(back); }
                const gid = g && g.value ? g.value : (f.querySelector('[name=em_action]').value === 'save_group' && $('groupId').value ? $('groupId').value : cur);
                back.value = gid ? 'g' + gid : '';
            }));

            draw();
        })();
    </script>
</body>

</html>
