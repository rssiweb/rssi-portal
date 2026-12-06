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
<!DOCTYPE html>
<html lang="en">

<head>
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>

    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>

    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <style>
        .filter-bar .form-label {
            font-size: .8rem;
            margin-bottom: .15rem;
            color: #6c757d;
        }

        .desc-cell {
            max-width: 320px;
            white-space: normal;
            word-break: break-word;
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <br>

                            <?php if ($flash) : ?>
                                <div class="alert alert-<?= cat_h($flash['type']) ?> alert-dismissible fade show" role="alert">
                                    <?= cat_h($flash['msg']) ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                            <?php endif; ?>

                            <!-- Filters -->
                            <div class="card card-body bg-light mb-3 filter-bar">
                                <div class="row g-2 align-items-end">
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fStatus">Status</label>
                                        <select id="fStatus" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="true">Active</option>
                                            <option value="false">Inactive</option>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label" for="fUsage">Usage</label>
                                        <select id="fUsage" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="hasq">Has active questions</option>
                                            <option value="noq">No active questions</option>
                                            <option value="inexam">Used in exams</option>
                                            <option value="noexam">Not used in any exam</option>
                                        </select>
                                    </div>
                                    <?php if ($hasCreated) : ?>
                                        <div class="col-6 col-md-2">
                                            <label class="form-label" for="fFrom">Created from</label>
                                            <input type="date" id="fFrom" class="form-control form-control-sm">
                                        </div>
                                        <div class="col-6 col-md-2">
                                            <label class="form-label" for="fTo">Created to</label>
                                            <input type="date" id="fTo" class="form-control form-control-sm">
                                        </div>
                                    <?php endif; ?>
                                    <div class="col-12 col-md-2 text-md-end">
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="clearFiltersBtn">Clear filters</button>
                                    </div>
                                </div>
                            </div>

                            <!-- Toolbar -->
                            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <span class="badge bg-secondary" id="selectedBadge">0 selected</span>
                                    <button type="button" class="btn btn-outline-primary btn-sm" id="bulkUpdateBtn" disabled>
                                        <i class="bi bi-pencil-square"></i> Bulk Update
                                    </button>
                                    <button type="button" class="btn btn-link btn-sm" id="clearSelectionBtn" style="display:none;">Clear selection</button>
                                </div>
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <select id="sortSelect" class="form-select form-select-sm" style="width:auto;" aria-label="Sort categories">
                                        <option value="new">Newest first</option>
                                        <option value="old">Oldest first</option>
                                        <option value="name">Name A - Z</option>
                                        <option value="qs">Most questions</option>
                                    </select>
                                    <div class="dropdown">
                                        <button class="btn btn-outline-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                            <i class="bi bi-download"></i> Export
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end">
                                            <li><a class="dropdown-item" href="#" id="exportFilteredBtn">CSV - all rows matching filters</a></li>
                                            <li><a class="dropdown-item" href="#" id="exportSelectedBtn">CSV - selected rows only</a></li>
                                        </ul>
                                    </div>
                                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addCategoryModal">Add New Category</button>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table" id="table-id">
                                    <thead>
                                        <tr>
                                            <th data-col="check"><input type="checkbox" class="form-check-input" id="selectAll" title="Select all rows matching the filters"></th>
                                            <th data-col="id">#</th>
                                            <th data-col="name">Category Name</th>
                                            <th data-col="desc">Category Description</th>
                                            <th data-col="questions" title="Active questions in this category">Questions</th>
                                            <th data-col="exams" title="Exams that use this category">Exams</th>
                                            <th data-col="status">Status</th>
                                            <?php if ($hasCreated) : ?><th data-col="created">Created At</th><?php endif; ?>
                                            <th data-col="actions">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php while ($row = pg_fetch_assoc($result)) :
                                            $active = ($row['is_active'] === 't');
                                            $ts = ($hasCreated && !empty($row['created_at'])) ? strtotime($row['created_at']) : 0;
                                            $aq = (int)$row['active_questions'];
                                            $ec = (int)$row['exam_count'];
                                            $toggleMsg = $active
                                                ? 'Deactivate this category?' . ($aq > 0 ? " It has $aq active question(s)" . ($ec > 0 ? " and is used in $ec exam(s)" : '') . '; they are not changed.' : ($ec > 0 ? " It is used in $ec exam(s); they are not changed." : ''))
                                                : 'Activate this category again?';
                                        ?>
                                            <tr data-status="<?= $active ? 'true' : 'false' ?>"
                                                data-q="<?= $aq ?>"
                                                data-e="<?= $ec ?>"
                                                data-ts="<?= (int)$ts ?>">
                                                <td><input type="checkbox" class="form-check-input row-check" value="<?= (int)$row['id'] ?>"></td>
                                                <td><?php echo (int)$row['id']; ?></td>
                                                <td><?php echo cat_h($row['name']); ?></td>
                                                <td class="desc-cell"><?php echo cat_h($row['category_description']); ?></td>
                                                <td title="<?= (int)$row['total_questions'] ?> in total"><?= $aq ?></td>
                                                <td><?= $ec ?></td>
                                                <td>
                                                    <span class="badge <?= $active ? 'bg-success' : 'bg-secondary' ?>"><?php echo $active ? 'Active' : 'Inactive'; ?></span>
                                                </td>
                                                <?php if ($hasCreated) : ?>
                                                    <td data-order="<?= (int)$ts ?>"><?= $ts ? date("d/m/Y h:i A", $ts) : '-' ?></td>
                                                <?php endif; ?>
                                                <td class="text-nowrap">
                                                    <button type="button" class="btn btn-sm btn-warning edit-category"
                                                        data-id="<?= (int)$row['id'] ?>"
                                                        data-name="<?= cat_h($row['name']) ?>"
                                                        data-description="<?= cat_h($row['category_description']) ?>">Edit</button>

                                                    <form method="POST" class="d-inline" onsubmit="return confirm(<?= cat_h(json_encode($toggleMsg)) ?>)">
                                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                        <input type="hidden" name="categoryId" value="<?php echo (int)$row['id']; ?>">
                                                        <input type="hidden" name="isActive" value="<?php echo $active ? 'false' : 'true'; ?>">

                                                        <button type="submit" name="toggleStatus" class="btn btn-sm btn-<?php echo $active ? 'danger' : 'success'; ?>">
                                                            <i class="bi <?php echo $active ? 'bi-x-circle' : 'bi-check-circle'; ?>"></i>
                                                            <?php echo $active ? 'Deactivate' : 'Activate'; ?>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Edit Category Modal -->
    <div class="modal fade" id="editCategoryModal" tabindex="-1" aria-labelledby="editCategoryModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editCategoryModalLabel">Edit Category</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="categoryId" id="editCategoryId">
                        <div class="mb-3">
                            <label for="categoryName" class="form-label">Category Name</label>
                            <input type="text" class="form-control" id="categoryName" name="categoryName" required>
                        </div>
                        <div class="mb-3">
                            <label for="categoryDescription" class="form-label">Category Description</label>
                            <textarea class="form-control" id="categoryDescription" name="categoryDescription" rows="3"></textarea>
                        </div>
                        <button type="submit" name="editCategory" class="btn btn-primary">Save Changes</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Add New Category Modal (multiple entries, one per line) -->
    <div class="modal fade" id="addCategoryModal" tabindex="-1" aria-labelledby="addCategoryModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addCategoryModalLabel">Add New Category</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST" id="addCategoryForm" novalidate>
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="addCategory" value="1"> <!-- <-- ADD THIS LINE -->

                        <div class="mb-3">
                            <label for="newCategoryName" class="form-label">Category name(s)</label>
                            <textarea class="form-control" id="newCategoryName" name="newCategoryName" rows="5"
                                placeholder="Assessment&#10;Remediation&#10;CCAO-F-Configuration and Knowledge Management"></textarea>
                            <div class="form-text">Add several at once: one category per line.</div>
                            <div class="invalid-feedback" id="addCategoryNameError"></div>
                        </div>

                        <div class="mb-3">
                            <label for="newCategoryDescription" class="form-label">Category Description (applied to all new categories)</label>
                            <textarea class="form-control" id="newCategoryDescription" name="newCategoryDescription" rows="2"
                                placeholder="Optional — leave blank for no description"></textarea>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="newCategoryActive" name="newCategoryActive" value="1" checked>
                            <label class="form-check-label" for="newCategoryActive">Active</label>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" form="addCategoryForm" id="addCategorySaveBtn" class="btn btn-primary">Save</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk Update Modal -->
    <div class="modal fade" id="bulkModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="bulkModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <form id="bulkForm" method="POST" action="#">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="bulkUpdate" value="1">
                    <div id="bulkIdInputs"></div>

                    <div class="modal-header">
                        <h5 class="modal-title" id="bulkModalLabel">Bulk Update</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-info">
                            Updating <strong id="bulkCount">0</strong> categor<span id="bulkCountWord">ies</span>. Only the fields you change below are updated;
                            everything else stays as it is.
                        </div>
                        <details class="mb-3">
                            <summary>Show selected categories</summary>
                            <ul id="bulkList" class="small mb-0 mt-2" style="max-height:140px; overflow:auto;"></ul>
                        </details>

                        <div class="mb-3">
                            <label for="bulkStatus" class="form-label">Status</label>
                            <select id="bulkStatus" name="bulk_status" class="form-select">
                                <option value="">- No change -</option>
                                <option value="true">Active</option>
                                <option value="false">Inactive</option>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label for="bulkDescription" class="form-label">Description</label>
                            <textarea id="bulkDescription" name="bulk_description" class="form-control" rows="3" placeholder="Leave blank for no change"></textarea>
                            <div class="form-text">If you type a description it replaces the existing one on every selected category.</div>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="bulkClearDesc" name="bulk_clear_description" value="1">
                            <label class="form-check-label" for="bulkClearDesc">Clear the description of the selected categories</label>
                        </div>
                        <p class="text-muted small mt-3 mb-0">Category names are not part of bulk update. Edit those one at a time.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="bulkSubmitBtn">Apply to selected</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            const selected = new Set();

            function cellText(html) {
                const d = document.createElement('div');
                d.innerHTML = html == null ? '' : String(html);
                return d.textContent.trim();
            }

            // ---------- Filters ----------
            $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                if (settings.nTable.id !== 'table-id') return true;
                const tr = settings.aoData[dataIndex].nTr;
                if (!tr) return true;
                const ds = tr.dataset;

                const st = $('#fStatus').val();
                if (st && ds.status !== st) return false;

                const u = $('#fUsage').val();
                if (u === 'hasq' && !(+ds.q > 0)) return false;
                if (u === 'noq' && +ds.q > 0) return false;
                if (u === 'inexam' && !(+ds.e > 0)) return false;
                if (u === 'noexam' && +ds.e > 0) return false;

                const from = $('#fFrom').val();
                const to = $('#fTo').val();
                if (from || to) {
                    const ts = (+ds.ts) * 1000;
                    if (!ts) return false;
                    if (from && ts < new Date(from + 'T00:00:00').getTime()) return false;
                    if (to && ts > new Date(to + 'T23:59:59').getTime()) return false;
                }
                return true;
            });

            // ---------- DataTable ----------
            const table = $('#table-id').DataTable({
                "order": [],
                "pageLength": 25,
                "columnDefs": [{
                    targets: [0, -1],
                    orderable: false,
                    searchable: false
                }]
            });

            const colIndex = key => $('#table-id thead th[data-col="' + key + '"]').index();

            $('#fStatus, #fUsage, #fFrom, #fTo').on('change', () => table.draw());
            $('#clearFiltersBtn').on('click', function() {
                $('#fStatus, #fUsage, #fFrom, #fTo').val('');
                table.search('').draw();
            });

            // ---------- Sorting ----------
            $('#sortSelect').on('change', function() {
                const created = colIndex('created');
                const byTime = created >= 0 ? created : colIndex('id');
                switch (this.value) {
                    case 'old':
                        table.order([byTime, 'asc']).draw();
                        break;
                    case 'name':
                        table.order([colIndex('name'), 'asc']).draw();
                        break;
                    case 'qs':
                        table.order([colIndex('questions'), 'desc']).draw();
                        break;
                    default:
                        table.order([byTime, 'desc']).draw();
                }
            });

            // ---------- Selection ----------
            const idCol = colIndex('id');

            function filteredIds() {
                return table.rows({
                    search: 'applied'
                }).data().toArray().map(r => cellText(r[idCol]));
            }

            function pruneSelection() {
                const ok = new Set(filteredIds());
                Array.from(selected).forEach(id => {
                    if (!ok.has(id)) selected.delete(id);
                });
            }

            function syncChecks() {
                $('#table-id tbody .row-check').each(function() {
                    this.checked = selected.has(this.value);
                });
                const total = filteredIds().length;
                const all = document.getElementById('selectAll');
                all.checked = total > 0 && selected.size === total;
                all.indeterminate = selected.size > 0 && selected.size < total;

                const badge = document.getElementById('selectedBadge');
                badge.textContent = selected.size + ' selected';
                badge.className = 'badge ' + (selected.size ? 'bg-primary' : 'bg-secondary');
                document.getElementById('bulkUpdateBtn').disabled = selected.size === 0;
                document.getElementById('clearSelectionBtn').style.display = selected.size ? 'inline-block' : 'none';
                document.getElementById('exportSelectedBtn').classList.toggle('disabled', selected.size === 0);
            }

            table.on('draw', function() {
                pruneSelection();
                syncChecks();
            });

            $('#table-id tbody').on('change', '.row-check', function() {
                if (this.checked) selected.add(this.value);
                else selected.delete(this.value);
                syncChecks();
            });
            document.getElementById('selectAll').addEventListener('change', function() {
                const ids = filteredIds();
                if (this.checked) ids.forEach(id => selected.add(id));
                else ids.forEach(id => selected.delete(id));
                syncChecks();
            });
            document.getElementById('clearSelectionBtn').addEventListener('click', function() {
                selected.clear();
                syncChecks();
            });
            syncChecks();

            // ---------- Export ----------
            function csvCell(v) {
                v = String(v == null ? '' : v).trim();
                if (/^[=+@]/.test(v) || /^-\D/.test(v)) v = "'" + v;
                return '"' + v.replace(/"/g, '""') + '"';
            }

            function exportCsv(onlySelected) {
                const headers = $('#table-id thead th').map(function() {
                    return $(this).text().trim();
                }).get().slice(1, -1);

                let rows = table.rows({
                    search: 'applied',
                    order: 'applied'
                }).data().toArray();
                if (onlySelected) rows = rows.filter(r => selected.has(cellText(r[idCol])));

                if (!rows.length) {
                    alert(onlySelected ? 'No rows are selected.' : 'There are no rows to export.');
                    return;
                }

                const lines = [headers.map(csvCell).join(',')];
                rows.forEach(r => lines.push(r.slice(1, -1).map(c => csvCell(cellText(c))).join(',')));

                const blob = new Blob(['\uFEFF' + lines.join('\r\n')], {
                    type: 'text/csv;charset=utf-8;'
                });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'categories_' + new Date().toISOString().slice(0, 10) + '.csv';
                document.body.appendChild(a);
                a.click();
                a.remove();
                URL.revokeObjectURL(url);
            }

            document.getElementById('exportFilteredBtn').addEventListener('click', function(e) {
                e.preventDefault();
                exportCsv(false);
            });
            document.getElementById('exportSelectedBtn').addEventListener('click', function(e) {
                e.preventDefault();
                if (selected.size) exportCsv(true);
            });

            // ---------- Edit ----------
            const editModal = new bootstrap.Modal(document.getElementById('editCategoryModal'));
            $('#table-id tbody').on('click', '.edit-category', function() {
                document.getElementById('editCategoryId').value = this.dataset.id;
                document.getElementById('categoryName').value = this.dataset.name;
                document.getElementById('categoryDescription').value = this.dataset.description;
                editModal.show();
            });

            // ---------- Add Category: manual submit + client-side duplicate check ----------
            const addCatForm = document.getElementById('addCategoryForm');
            const addCatSaveBtn = document.getElementById('addCategorySaveBtn');
            const addCatNameInput = document.getElementById('newCategoryName');
            const addCatNameError = document.getElementById('addCategoryNameError');

            function validateAddCategories() {
                const raw = addCatNameInput.value || '';
                const lines = raw.split(/\r\n|\r|\n/).map(s => s.trim()).filter(Boolean);
                if (!lines.length) {
                    addCatNameInput.classList.add('is-invalid');
                    addCatNameError.textContent = 'Please enter at least one category name.';
                    return false;
                }
                addCatNameInput.classList.remove('is-invalid');
                addCatNameError.textContent = '';
                return true;
            }

            addCatSaveBtn.addEventListener('click', function(e) {
                e.preventDefault();
                if (!validateAddCategories()) return;
                addCatForm.submit();
            });

            addCatNameInput.addEventListener('input', function() {
                if (this.value.trim() !== '') {
                    this.classList.remove('is-invalid');
                    addCatNameError.textContent = '';
                }
            });

            // ---------- Bulk update ----------
            const bulkModal = new bootstrap.Modal(document.getElementById('bulkModal'));
            const bulkForm = document.getElementById('bulkForm');
            const nameCol = colIndex('name');

            document.getElementById('bulkUpdateBtn').addEventListener('click', function() {
                if (!selected.size) return;
                bulkForm.reset();
                document.getElementById('bulkSubmitBtn').disabled = false;
                document.getElementById('bulkSubmitBtn').textContent = 'Apply to selected';
                document.getElementById('bulkCount').textContent = selected.size;
                document.getElementById('bulkCountWord').textContent = selected.size === 1 ? 'y' : 'ies';

                const list = document.getElementById('bulkList');
                list.innerHTML = '';
                table.rows().data().toArray().forEach(r => {
                    const id = cellText(r[idCol]);
                    if (selected.has(id)) {
                        const li = document.createElement('li');
                        li.textContent = '#' + id + ' - ' + cellText(r[nameCol]);
                        list.appendChild(li);
                    }
                });
                bulkModal.show();
            });

            bulkForm.addEventListener('submit', function(e) {
                const changes = [];
                const st = document.getElementById('bulkStatus');
                if (st.value !== '') changes.push('Status: ' + st.options[st.selectedIndex].text);
                if (document.getElementById('bulkClearDesc').checked) changes.push('Description: clear');
                else if (document.getElementById('bulkDescription').value.trim() !== '') changes.push('Description: replace');

                if (!changes.length) {
                    e.preventDefault();
                    alert('Please change at least one field.');
                    return;
                }

                let warn = '';
                if (st.value === 'false') {
                    let q = 0;
                    $('#table-id').DataTable().rows().nodes().to$().each(function() {
                        const id = $(this).find('.row-check').val();
                        if (selected.has(id)) q += (+this.dataset.q || 0);
                    });
                    if (q > 0) warn = '\n\nNote: these categories have ' + q + ' active question(s) in total. They are not changed.';
                }
                if (!confirm('Update ' + selected.size + ' categor' + (selected.size === 1 ? 'y' : 'ies') + '?\n\n' + changes.join('\n') + warn)) {
                    e.preventDefault();
                    return;
                }

                const box = document.getElementById('bulkIdInputs');
                box.innerHTML = '';
                selected.forEach(id => {
                    const i = document.createElement('input');
                    i.type = 'hidden';
                    i.name = 'ids[]';
                    i.value = id;
                    box.appendChild(i);
                });
                document.getElementById('bulkSubmitBtn').disabled = true;
                document.getElementById('bulkSubmitBtn').textContent = 'Updating...';
            });
        });
    </script>

</body>

</html>