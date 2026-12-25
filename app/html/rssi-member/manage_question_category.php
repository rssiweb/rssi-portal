<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

// CSRF token for every form on this page
if (empty($_SESSION['cat_csrf'])) {
    $_SESSION['cat_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['cat_csrf'];

/* ---------------------------------------------------------------------
 * Helpers
 * --------------------------------------------------------------------- */
function cat_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function catFlash($type, $msg)
{
    $_SESSION['cat_flash'] = ['type' => $type, 'msg' => $msg];
    header("Location: " . strtok($_SERVER['REQUEST_URI'], '#'));
    exit;
}

function catClean($s)
{
    $t = preg_replace('/\s+/u', ' ', trim((string)$s));
    return $t === null ? '' : $t;
}

function catNameExists($con, $name, $exceptId = 0)
{
    $r = pg_query_params(
        $con,
        "SELECT 1 FROM test_categories WHERE lower(btrim(name)) = lower($1) AND id <> $2",
        [$name, $exceptId]
    );
    return $r && pg_num_rows($r) > 0;
}

$colRes = pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'test_categories' AND column_name = 'created_at'");
$hasCreated = $colRes && pg_num_rows($colRes) > 0;

/* ---------------------------------------------------------------------
 * Handle add / edit / toggle status / bulk update
 * --------------------------------------------------------------------- */
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        catFlash('danger', 'Your session expired. Please try again.');
    }

    if (isset($_POST['editCategory'])) {
        $categoryId = (int)$_POST['categoryId'];
        $categoryName = catClean($_POST['categoryName'] ?? '');
        $categoryDescription = trim((string)($_POST['categoryDescription'] ?? ''));
        $categoryDescription = $categoryDescription !== '' ? $categoryDescription : null;

        if ($categoryName === '') {
            catFlash('danger', 'Category name is required.');
        }
        if (catNameExists($con, $categoryName, $categoryId)) {
            catFlash('danger', 'A category named "' . $categoryName . '" already exists.');
        }

        $result = pg_query_params(
            $con,
            "UPDATE test_categories SET name = $1, category_description = $2 WHERE id = $3",
            [$categoryName, $categoryDescription, $categoryId]
        );
        catFlash($result ? 'success' : 'danger', $result ? 'Category updated successfully!' : 'Error updating category!');
    } elseif (isset($_POST['toggleStatus'])) {
        $categoryId = (int)$_POST['categoryId'];
        $isActive = (($_POST['isActive'] ?? '') === 'true') ? 'true' : 'false';

        $result = pg_query_params($con, "UPDATE test_categories SET is_active = $1 WHERE id = $2", [$isActive, $categoryId]);
        catFlash($result ? 'success' : 'danger', $result ? 'Category status updated successfully!' : 'Error updating category status!');
    } elseif (isset($_POST['addCategory'])) {
        // Supports multiple categories, one per line
        $rawNames = (string)($_POST['newCategoryName'] ?? '');
        $newCategoryDescription = trim((string)($_POST['newCategoryDescription'] ?? ''));
        $newCategoryDescription = $newCategoryDescription !== '' ? $newCategoryDescription : null;
        $isActive = !empty($_POST['newCategoryActive']) ? 'true' : 'false';

        $lines = preg_split('/\r\n|\r|\n/', $rawNames);
        $names = [];
        $seen  = [];
        $duplicatesInForm = [];
        foreach ($lines as $line) {
            $name = catClean($line);
            if ($name === '') continue;
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                $duplicatesInForm[] = $name;
                continue;
            }
            $seen[$key] = true;
            $names[] = $name;
        }

        if (!$names) {
            catFlash('danger', 'Please enter at least one category name.');
        }

        $skipped = [];
        $inserted = 0;
        $failed = [];

        pg_query($con, "BEGIN");
        try {
            foreach ($names as $name) {
                if (catNameExists($con, $name)) {
                    $skipped[] = $name;
                    continue;
                }
                $res = pg_query_params(
                    $con,
                    "INSERT INTO test_categories (name, category_description, is_active) VALUES ($1, $2, $3)",
                    [$name, $newCategoryDescription, $isActive]
                );
                if ($res) {
                    $inserted++;
                } else {
                    $failed[] = $name . ' (' . pg_last_error($con) . ')';
                }
            }
            pg_query($con, "COMMIT");
        } catch (Throwable $e) {
            pg_query($con, "ROLLBACK");
            catFlash('danger', 'Add failed: ' . $e->getMessage());
        }

        // Build a friendly summary message
        $parts = [];
        if ($inserted) {
            $parts[] = $inserted . ' categor' . ($inserted === 1 ? 'y' : 'ies') . ' added';
        }
        if ($duplicatesInForm) {
            $parts[] = count($duplicatesInForm) . ' duplicate(s) in your text were ignored (' . implode(', ', array_map('cat_h', $duplicatesInForm)) . ')';
        }
        if ($skipped) {
            $parts[] = count($skipped) . ' skipped because they already exist in the database (' . implode(', ', array_map('cat_h', $skipped)) . ')';
        }
        if ($failed) {
            $parts[] = count($failed) . ' failed: ' . implode('; ', array_map('cat_h', $failed));
        }

        $type = $inserted && !$failed ? 'success' : ($inserted ? 'warning' : 'danger');
        catFlash($type, $parts ? implode('. ', $parts) . '.' : 'No categories were added.');
    } elseif (isset($_POST['bulkUpdate'])) {
        $ids = [];
        foreach ((array)($_POST['ids'] ?? []) as $v) {
            $v = (int)$v;
            if ($v > 0) {
                $ids[$v] = $v;
            }
        }
        $ids = array_values($ids);
        if (!$ids) {
            catFlash('danger', 'No categories were selected.');
        }

        $sets = [];
        $params = [];
        $labels = [];

        $st = $_POST['bulk_status'] ?? '';
        if ($st === 'true' || $st === 'false') {
            $params[] = $st;
            $sets[] = 'is_active = $' . count($params);
            $labels[] = 'status';
        }

        $desc = trim((string)($_POST['bulk_description'] ?? ''));
        if (!empty($_POST['bulk_clear_description'])) {
            $sets[] = 'category_description = NULL';
            $labels[] = 'description cleared';
        } elseif ($desc !== '') {
            $params[] = $desc;
            $sets[] = 'category_description = $' . count($params);
            $labels[] = 'description';
        }

        if (!$sets) {
            catFlash('warning', 'Nothing to update. Please change at least one field.');
        }

        $params[] = '{' . implode(',', $ids) . '}';
        $sql = "UPDATE test_categories SET " . implode(', ', $sets) . " WHERE id = ANY($" . count($params) . "::int[])";
        $res = pg_query_params($con, $sql, $params);
        if (!$res) {
            catFlash('danger', 'Bulk update failed: ' . pg_last_error($con));
        }
        catFlash('success', pg_affected_rows($res) . ' categor' . (pg_affected_rows($res) == 1 ? 'y' : 'ies') . ' updated (' . implode(', ', $labels) . ').');
    }
}

$flash = $_SESSION['cat_flash'] ?? null;
unset($_SESSION['cat_flash']);

/* ---------------------------------------------------------------------
 * Fetch the categories
 * --------------------------------------------------------------------- */
$orderBy = $hasCreated ? "c.created_at DESC NULLS LAST, c.id DESC" : "c.id DESC";
$query = "
    SELECT c.*,
           COALESCE(q.active_cnt, 0) AS active_questions,
           COALESCE(q.total_cnt, 0)  AS total_questions,
           COALESCE(e.cnt, 0)        AS exam_count
    FROM test_categories c
    LEFT JOIN (
        SELECT category_id,
               COUNT(*) FILTER (WHERE is_active = true) AS active_cnt,
               COUNT(*) AS total_cnt
        FROM test_questions
        GROUP BY category_id
    ) q ON q.category_id = c.id
    LEFT JOIN (
        SELECT category_id, COUNT(DISTINCT exam_id) AS cnt
        FROM test_exam_categories
        GROUP BY category_id
    ) e ON e.category_id = c.id
    ORDER BY $orderBy
";
$result = pg_query($con, $query);
if (!$result) {
    die("Error fetching categories: " . pg_last_error($con));
}
?>
<?php
$cats = [];
while ($row = pg_fetch_assoc($result)) {
    $ts = ($hasCreated && !empty($row['created_at'])) ? strtotime($row['created_at']) : 0;
    $cats[] = [
        'id' => (int) $row['id'], 'name' => $row['name'], 'desc' => (string) $row['category_description'],
        'active' => $row['is_active'] === 't', 'aq' => (int) $row['active_questions'], 'tq' => (int) $row['total_questions'],
        'ex' => (int) $row['exam_count'], 'ts' => $ts, 'created' => $ts ? date('d M Y', $ts) : '',
    ];
}
$nActive = count(array_filter($cats, fn($c) => $c['active']));
$nEmpty = count(array_filter($cats, fn($c) => $c['active'] && $c['aq'] === 0));
$nUnused = count(array_filter($cats, fn($c) => $c['active'] && $c['ex'] === 0));
$J = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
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
        .qc-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .qc-bar .form-select, .qc-bar .form-control { width: auto; min-width: 150px; }
        .qc-bar .qc-q { flex: 1 1 220px; }
        .qc-desc { color: var(--rm-sub); font-size: .82rem; max-width: 420px; white-space: normal; }
        .qc-n { font-weight: 600; }
        .qc-n small { display: block; font-weight: 400; color: var(--rm-sub); font-size: .76rem; }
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
                <div class="alert alert-<?= cat_h($flash['type']) ?> alert-dismissible"><?= cat_h($flash['msg']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-tags"></i><div class="k">Categories</div><div class="v"><?= count($cats) ?></div><div class="n"><?= $nActive ?> active · <?= count($cats) - $nActive ?> inactive</div></div>
                <div class="rm-stat"><i class="bi bi-question-circle"></i><div class="k">Active questions</div><div class="v"><?= array_sum(array_column($cats, 'aq')) ?></div><div class="n">Across all categories</div></div>
                <div class="rm-stat"><i class="bi bi-inbox"></i><div class="k">Active, no questions</div><div class="v"><?= $nEmpty ?></div><div class="n"><a href="add_question.php">Add questions</a></div></div>
                <div class="rm-stat"><i class="bi bi-journal-x"></i><div class="k">Active, in no exam</div><div class="v"><?= $nUnused ?></div><div class="n">Not used by any exam yet</div></div>
            </div>

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h5 class="card-title mb-0">Question categories</h5>
                        <div class="d-flex flex-wrap gap-2">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-download"></i> Export</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" href="#" id="expAll">CSV: all that match the filters</a></li>
                                    <li><a class="dropdown-item" href="#" id="expSel">CSV: selected only</a></li>
                                </ul>
                            </div>
                            <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal"><i class="bi bi-plus-lg"></i> New categories</button>
                        </div>
                    </div>

                    <div class="qc-bar mb-2">
                        <input type="search" class="form-control form-control-sm qc-q" id="q" placeholder="Search name, description or ID">
                        <select id="fStatus" class="form-select form-select-sm">
                            <option value="">Active and inactive</option>
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                        <select id="fUsage" class="form-select form-select-sm">
                            <option value="">Any use</option>
                            <option value="hasq">Has active questions</option>
                            <option value="noq">No active questions</option>
                            <option value="inexam">Used in exams</option>
                            <option value="noexam">In no exam</option>
                        </select>
                        <?php if ($hasCreated) : ?>
                            <input type="date" id="fFrom" class="form-control form-control-sm" title="Created from">
                            <input type="date" id="fTo" class="form-control form-control-sm" title="Created to">
                        <?php endif; ?>
                        <button class="btn btn-sm btn-link" id="clearFilters">Clear</button>
                    </div>

                    <div class="d-flex flex-wrap gap-2 align-items-center p-2 rounded mb-2" id="selBar" style="background:var(--rm-brand-soft)" hidden>
                        <b><span id="selN">0</span> selected</b>
                        <button class="btn btn-sm btn-primary" id="bulkBtn"><i class="bi bi-pencil-square"></i> Change selected</button>
                        <button class="btn btn-sm btn-link ms-auto" id="clearSel">Clear selection</button>
                    </div>

                    <div id="grid"></div>
                </div>
            </div>
        </section>
    </main>

    <!-- Edit -->
    <div class="modal fade" id="editCategoryModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="categoryId" id="editCategoryId">
                <div class="modal-header"><h5 class="modal-title">Edit category</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label for="categoryName" class="form-label">Name</label>
                    <input type="text" class="form-control" id="categoryName" name="categoryName" required>
                    <label for="categoryDescription" class="form-label mt-3">Description <span class="text-muted">(optional)</span></label>
                    <textarea class="form-control" id="categoryDescription" name="categoryDescription" rows="3"></textarea>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" name="editCategory" class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>

    <!-- Add (one per line) -->
    <div class="modal fade" id="addCategoryModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" class="modal-content" id="addCategoryForm" novalidate>
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="addCategory" value="1">
                <div class="modal-header"><h5 class="modal-title">New categories</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label for="newCategoryName" class="form-label">Category names</label>
                    <textarea class="form-control" id="newCategoryName" name="newCategoryName" rows="5" placeholder="Assessment&#10;Remediation&#10;Reasoning"></textarea>
                    <div class="form-text" id="addHint">One per line to add several at once. Names that already exist are skipped.</div>
                    <div class="invalid-feedback" id="addErr"></div>
                    <label for="newCategoryDescription" class="form-label mt-3">Description <span class="text-muted">(optional, used for all of them)</span></label>
                    <textarea class="form-control" id="newCategoryDescription" name="newCategoryDescription" rows="2"></textarea>
                    <div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" id="newCategoryActive" name="newCategoryActive" value="1" checked><label class="form-check-label" for="newCategoryActive">Active</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="addSave">Add</button></div>
            </form>
        </div>
    </div>

    <!-- Bulk -->
    <div class="modal fade" id="bulkModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-dialog-scrollable">
            <form id="bulkForm" method="POST" class="modal-content">
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="bulkUpdate" value="1">
                <div id="bulkIds"></div>
                <div class="modal-header"><h5 class="modal-title">Change <span id="bulkN">0</span> categories</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <p class="small text-muted">Only what you change here is updated.</p>
                    <details class="mb-3"><summary class="small">Show the selected categories</summary><ul id="bulkList" class="small mb-0 mt-2" style="max-height:140px;overflow:auto"></ul></details>
                    <label class="form-label" for="bulkStatus">Status</label>
                    <select id="bulkStatus" name="bulk_status" class="form-select"><option value="">No change</option><option value="true">Active</option><option value="false">Inactive</option></select>
                    <label class="form-label mt-3" for="bulkDescription">Description</label>
                    <textarea id="bulkDescription" name="bulk_description" class="form-control" rows="3" placeholder="No change"></textarea>
                    <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="bulkClearDesc" name="bulk_clear_description" value="1"><label class="form-check-label small" for="bulkClearDesc">Remove the description</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="bulkSubmit">Apply to selected</button></div>
            </form>
        </div>
    </div>

    <form method="POST" id="toggleForm" hidden>
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <input type="hidden" name="toggleStatus" value="1">
        <input type="hidden" name="categoryId" id="tId">
        <input type="hidden" name="isActive" id="tActive">
    </form>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/rm-grid.js?v=1"></script>
    <script>
        (function() {
            const CATS = <?= json_encode($cats, $J) ?>;
            const HAS_CREATED = <?= $hasCreated ? 'true' : 'false' ?>;
            const esc = RMGrid.esc, $ = id => document.getElementById(id);
            const dayTs = (v, end) => v ? Math.floor(new Date(v + (end ? 'T23:59:59' : 'T00:00:00')).getTime() / 1000) : null;

            function match(c) {
                const s = $('fStatus').value, u = $('fUsage').value;
                if (s && c.active !== (s === '1')) return false;
                if (u === 'hasq' && !c.aq) return false;
                if (u === 'noq' && c.aq) return false;
                if (u === 'inexam' && !c.ex) return false;
                if (u === 'noexam' && c.ex) return false;
                if (HAS_CREATED) {
                    const f = dayTs($('fFrom').value), t = dayTs($('fTo').value, true);
                    if (f && c.ts < f) return false;
                    if (t && c.ts > t) return false;
                }
                return true;
            }
            const cols = [
                { label: 'Category', sort: c => c.name, html: c => `<b>${esc(c.name)}</b> <small class="text-muted">#${c.id}</small>${c.desc ? `<div class="qc-desc">${esc(c.desc)}</div>` : ''}` },
                { label: 'Questions', sort: c => c.aq, desc: true, title: 'Active questions (all questions)', html: c => `<div class="qc-n">${c.aq}<small>${c.tq} in total</small></div>` },
                { label: 'Exams', sort: c => c.ex, desc: true, html: c => c.ex ? `<a href="exam_management.php">${c.ex}</a>` : '<span class="text-muted">0</span>' },
                { label: 'Status', sort: c => c.active ? 0 : 1, html: c => `<span class="rm-pill ${c.active ? 'ok' : 'muted'}">${c.active ? 'Active' : 'Inactive'}</span>` }
            ];
            if (HAS_CREATED) cols.push({ label: 'Created', sort: c => c.ts, desc: true, cls: 'text-nowrap small', html: c => esc(c.created || '—') });
            cols.push({ label: '', cls: 'text-end text-nowrap', html: c => `<button class="btn btn-sm btn-light" data-edit="${c.id}" title="Edit"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-light" data-toggle="${c.id}">${c.active ? 'Deactivate' : 'Activate'}</button>` });

            const grid = RMGrid({
                el: '#grid', rows: CATS, key: 'id', select: true, search: '#q', filter: match, pageSize: 50,
                text: c => c.id + ' ' + c.name + ' ' + c.desc, columns: cols, empty: 'No category matches these filters.',
                csv: [['ID', c => c.id], ['Category Name', c => c.name], ['Category Description', c => c.desc], ['Active Questions', c => c.aq], ['All Questions', c => c.tq], ['Exams', c => c.ex], ['Status', c => c.active ? 'Active' : 'Inactive'], ['Created At', c => c.created]].map(([label, value]) => ({ label, value })),
                onChange: g => { $('selN').textContent = g.selected.size; $('selBar').hidden = g.selected.size === 0; }
            });
            ['fStatus', 'fUsage', 'fFrom', 'fTo'].forEach(id => $(id) && $(id).addEventListener('change', () => grid.refresh()));
            $('clearFilters').addEventListener('click', () => { ['q', 'fStatus', 'fUsage', 'fFrom', 'fTo'].forEach(id => $(id) && ($(id).value = '')); grid.refresh(); });
            $('clearSel').addEventListener('click', () => grid.clearSelection());
            $('expAll').addEventListener('click', e => { e.preventDefault(); grid.exportCsv('question_categories', false); });
            $('expSel').addEventListener('click', e => { e.preventDefault(); grid.exportCsv('question_categories', true); });

            $('grid').addEventListener('click', e => {
                const ed = e.target.closest('[data-edit]'), tg = e.target.closest('[data-toggle]');
                if (ed) {
                    const c = grid.row(ed.dataset.edit);
                    $('editCategoryId').value = c.id;
                    $('categoryName').value = c.name;
                    $('categoryDescription').value = c.desc;
                    bootstrap.Modal.getOrCreateInstance($('editCategoryModal')).show();
                }
                if (tg) {
                    const c = grid.row(tg.dataset.toggle);
                    const msg = c.active ? `Deactivate "${c.name}"?` + (c.aq || c.ex ? ` It has ${c.aq} active question(s) and is used in ${c.ex} exam(s); they are not changed.` : '') : `Activate "${c.name}" again?`;
                    if (!confirm(msg)) return;
                    $('tId').value = c.id;
                    $('tActive').value = c.active ? 'false' : 'true';
                    $('toggleForm').submit();
                }
            });

            // Add: show how many new names and which already exist, before saving
            const existing = new Set(CATS.map(c => c.name.trim().toLowerCase()));
            function names() {
                const seen = new Set(), out = [];
                $('newCategoryName').value.split(/\r?\n/).map(s => s.replace(/\s+/g, ' ').trim()).filter(Boolean).forEach(n => { const k = n.toLowerCase(); if (!seen.has(k)) { seen.add(k); out.push(n); } });
                return out;
            }
            $('newCategoryName').addEventListener('input', () => {
                const n = names(), dup = n.filter(x => existing.has(x.toLowerCase()));
                $('addHint').textContent = n.length ? `${n.length - dup.length} new` + (dup.length ? ` · ${dup.length} already exist and will be skipped (${dup.slice(0, 3).join(', ')}${dup.length > 3 ? '…' : ''})` : '') : 'One per line to add several at once. Names that already exist are skipped.';
                $('newCategoryName').classList.remove('is-invalid');
            });
            $('addCategoryForm').addEventListener('submit', e => {
                if (!names().length) { e.preventDefault(); $('newCategoryName').classList.add('is-invalid'); $('addErr').textContent = 'Enter at least one name.'; return; }
                setTimeout(() => { $('addSave').disabled = true; $('addSave').textContent = 'Adding…'; }, 0);
            });
            $('addCategoryModal').addEventListener('shown.bs.modal', () => $('newCategoryName').focus());

            // Bulk
            $('bulkClearDesc').addEventListener('change', e => { $('bulkDescription').disabled = e.target.checked; if (e.target.checked) $('bulkDescription').value = ''; });
            $('bulkBtn').addEventListener('click', () => {
                $('bulkForm').reset();
                $('bulkDescription').disabled = false;
                const rows = grid.chosen();
                $('bulkN').textContent = rows.length;
                $('bulkList').innerHTML = rows.map(r => `<li>#${r.id} ${esc(r.name)}</li>`).join('');
                $('bulkSubmit').disabled = false;
                bootstrap.Modal.getOrCreateInstance($('bulkModal')).show();
            });
            $('bulkForm').addEventListener('submit', e => {
                const ch = [];
                if ($('bulkStatus').value) ch.push('Status: ' + $('bulkStatus').options[$('bulkStatus').selectedIndex].text);
                if ($('bulkClearDesc').checked) ch.push('Description: removed');
                else if ($('bulkDescription').value.trim()) ch.push('Description: new text');
                if (!ch.length) { e.preventDefault(); alert('Change at least one field.'); return; }
                if (!confirm(`Update ${grid.selected.size} categories?\n\n${ch.join('\n')}`)) { e.preventDefault(); return; }
                $('bulkIds').innerHTML = [...grid.selected].map(id => `<input type="hidden" name="ids[]" value="${esc(id)}">`).join('');
                setTimeout(() => { $('bulkSubmit').disabled = true; $('bulkSubmit').textContent = 'Updating…'; }, 0);
            });
        })();
    </script>
</body>

</html>
