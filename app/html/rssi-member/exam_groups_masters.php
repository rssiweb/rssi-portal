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
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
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

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <!-- CSS Library Files -->
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <!-- JavaScript Library Files -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <style>
        .filter-bar .form-label {
            font-size: .8rem;
            margin-bottom: .15rem;
            color: #6c757d;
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
        </div><!-- End Page Title -->

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <br>
                            <div class="container my-4">

                                <?php if ($flash) : ?>
                                    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible fade show" role="alert">
                                        <?= htmlspecialchars($flash['msg']) ?>
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                <?php endif; ?>

                                <div class="text-muted small mb-3">
                                    <strong>Exam Group</strong> (Civil Services, Banking, SSC ...) &rarr;
                                    <strong>Exam Master</strong> (UPSC CSE, SBI PO, SSC CGL ...) &rarr;
                                    <strong>Exams</strong> (individual mock tests, managed on the Exam Management page).
                                </div>

                                <ul class="nav nav-tabs" id="emTabs" role="tablist">
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link active" id="groups-tab" data-bs-toggle="tab" data-bs-target="#tab-groups" type="button" role="tab" data-hash="groups">
                                            Exam Groups <span class="badge bg-secondary"><?= count($groups) ?></span>
                                        </button>
                                    </li>
                                    <li class="nav-item" role="presentation">
                                        <button class="nav-link" id="masters-tab" data-bs-toggle="tab" data-bs-target="#tab-masters" type="button" role="tab" data-hash="masters">
                                            Exam Masters <span class="badge bg-secondary"><?= count($masters) ?></span>
                                        </button>
                                    </li>
                                </ul>

                                <div class="tab-content pt-3">

                                    <!-- ================= Exam Groups ================= -->
                                    <div class="tab-pane fade show active" id="tab-groups" role="tabpanel">
                                        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                                            <div class="filter-bar">
                                                <label class="form-label" for="fGStatus">Status</label>
                                                <select id="fGStatus" class="form-select form-select-sm">
                                                    <option value="">All</option>
                                                    <option value="true">Active</option>
                                                    <option value="false">Inactive</option>
                                                </select>
                                            </div>
                                            <button type="button" class="btn btn-success" id="addGroupBtn"><i class="bi bi-plus-lg"></i> Add Exam Group</button>
                                        </div>

                                        <div class="table-responsive">
                                            <table class="table" id="groups-table">
                                                <thead>
                                                    <tr>
                                                        <th>ID</th>
                                                        <th>Group</th>
                                                        <th>Exam Masters</th>
                                                        <th>Exams</th>
                                                        <th>Status</th>
                                                        <th>Created At</th>
                                                        <th>Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($groups as $g) :
                                                        $gActive = ($g['is_active'] === 't');
                                                        $toggleMsg = $gActive
                                                            ? 'Deactivate this group? It will no longer be offered for new exam masters or exams' . ((int)$g['exam_count'] > 0 ? ' (' . (int)$g['exam_count'] . ' existing exam(s) are not changed).' : '.')
                                                            : 'Activate this group again?';
                                                        $deleteMsg = 'Delete the exam group "' . $g['group_name'] . '"? This cannot be undone.';
                                                    ?>
                                                        <tr data-status="<?= $gActive ? 'true' : 'false' ?>">
                                                            <td><?= (int)$g['id'] ?></td>
                                                            <td><?= htmlspecialchars($g['group_name']) ?></td>
                                                            <td><?= (int)$g['master_count'] ?></td>
                                                            <td><?= (int)$g['exam_count'] ?></td>
                                                            <td><span class="badge <?= $gActive ? 'bg-success' : 'bg-secondary' ?>"><?= $gActive ? 'Active' : 'Inactive' ?></span></td>
                                                            <td><?= date("d/m/Y h:i A", strtotime($g['created_at'])) ?></td>
                                                            <td class="text-nowrap">
                                                                <button type="button" class="btn btn-warning btn-sm me-1 edit-group"
                                                                    data-id="<?= (int)$g['id'] ?>"
                                                                    data-name="<?= htmlspecialchars($g['group_name']) ?>"
                                                                    data-active="<?= $gActive ? 'true' : 'false' ?>">Edit</button>

                                                                <form method="POST" class="d-inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode($toggleMsg), ENT_QUOTES) ?>)">
                                                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                                    <input type="hidden" name="em_action" value="toggle_group">
                                                                    <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                                                                    <button type="submit" class="btn btn-sm me-1 <?= $gActive ? 'btn-outline-secondary' : 'btn-outline-success' ?>">
                                                                        <?= $gActive ? 'Deactivate' : 'Activate' ?>
                                                                    </button>
                                                                </form>

                                                                <form method="POST" class="d-inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode($deleteMsg), ENT_QUOTES) ?>)">
                                                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                                    <input type="hidden" name="em_action" value="delete_group">
                                                                    <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                                                                    <button type="submit" class="btn btn-danger btn-sm"
                                                                        <?= (int)$g['master_count'] > 0 ? 'disabled title="Has exam masters - deactivate instead"' : '' ?>>Delete</button>
                                                                </form>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>

                                    <!-- ================= Exam Masters ================= -->
                                    <div class="tab-pane fade" id="tab-masters" role="tabpanel">
                                        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                                            <div class="d-flex flex-wrap gap-2 filter-bar">
                                                <div>
                                                    <label class="form-label" for="fMGroup">Exam Group</label>
                                                    <select id="fMGroup" class="form-select form-select-sm">
                                                        <option value="">All groups</option>
                                                        <?php foreach ($groups as $g) : ?>
                                                            <option value="<?= (int)$g['id'] ?>"><?= htmlspecialchars($g['group_name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label class="form-label" for="fMStatus">Status</label>
                                                    <select id="fMStatus" class="form-select form-select-sm">
                                                        <option value="">All</option>
                                                        <option value="true">Active</option>
                                                        <option value="false">Inactive</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <button type="button" class="btn btn-success" id="addMasterBtn"><i class="bi bi-plus-lg"></i> Add Exam Master</button>
                                        </div>

                                        <div class="table-responsive">
                                            <table class="table" id="masters-table">
                                                <thead>
                                                    <tr>
                                                        <th>ID</th>
                                                        <th>Exam Master</th>
                                                        <th>Group</th>
                                                        <th>Exams</th>
                                                        <th>Status</th>
                                                        <th>Created At</th>
                                                        <th>Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($masters as $m) :
                                                        $mActive = ($m['is_active'] === 't');
                                                        $toggleMsg = $mActive
                                                            ? 'Deactivate this exam master? It will no longer be offered for new exams' . ((int)$m['exam_count'] > 0 ? ' (' . (int)$m['exam_count'] . ' existing exam(s) are not changed).' : '.')
                                                            : 'Activate this exam master again?';
                                                        $deleteMsg = 'Delete the exam master "' . $m['exam_name'] . '"? This cannot be undone.';
                                                    ?>
                                                        <tr data-group-id="<?= (int)$m['group_id'] ?>" data-status="<?= $mActive ? 'true' : 'false' ?>">
                                                            <td><?= (int)$m['id'] ?></td>
                                                            <td><?= htmlspecialchars($m['exam_name']) ?></td>
                                                            <td><?= htmlspecialchars($m['group_name']) ?></td>
                                                            <td><?= (int)$m['exam_count'] ?></td>
                                                            <td><span class="badge <?= $mActive ? 'bg-success' : 'bg-secondary' ?>"><?= $mActive ? 'Active' : 'Inactive' ?></span></td>
                                                            <td><?= date("d/m/Y h:i A", strtotime($m['created_at'])) ?></td>
                                                            <td class="text-nowrap">
                                                                <button type="button" class="btn btn-warning btn-sm me-1 edit-master"
                                                                    data-id="<?= (int)$m['id'] ?>"
                                                                    data-group-id="<?= (int)$m['group_id'] ?>"
                                                                    data-name="<?= htmlspecialchars($m['exam_name']) ?>"
                                                                    data-active="<?= $mActive ? 'true' : 'false' ?>">Edit</button>

                                                                <form method="POST" class="d-inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode($toggleMsg), ENT_QUOTES) ?>)">
                                                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                                    <input type="hidden" name="em_action" value="toggle_master">
                                                                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                                                    <button type="submit" class="btn btn-sm me-1 <?= $mActive ? 'btn-outline-secondary' : 'btn-outline-success' ?>">
                                                                        <?= $mActive ? 'Deactivate' : 'Activate' ?>
                                                                    </button>
                                                                </form>

                                                                <form method="POST" class="d-inline" onsubmit="return confirm(<?= htmlspecialchars(json_encode($deleteMsg), ENT_QUOTES) ?>)">
                                                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                                                    <input type="hidden" name="em_action" value="delete_master">
                                                                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                                                    <button type="submit" class="btn btn-danger btn-sm"
                                                                        <?= (int)$m['exam_count'] > 0 ? 'disabled title="Used by exams - deactivate instead"' : '' ?>>Delete</button>
                                                                </form>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>

                                </div><!-- end tab-content -->
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- ===== Exam Group modal ===== -->
    <div class="modal fade" id="groupModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="groupModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="#">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="em_action" value="save_group">
                    <input type="hidden" name="id" id="groupId" value="">

                    <div class="modal-header">
                        <h5 class="modal-title" id="groupModalLabel">Add Exam Group</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <!-- Add mode: several names, one per line -->
                        <div class="mb-3" id="groupNamesWrap">
                            <label for="groupNames" class="form-label">Group name(s)</label>
                            <textarea class="form-control" id="groupNames" name="names" rows="4" placeholder="Civil Services&#10;Banking&#10;SSC" required></textarea>
                            <div class="form-text">Add several at once: one group per line.</div>
                        </div>
                        <!-- Edit mode: single name -->
                        <div class="mb-3" id="groupNameWrap" style="display:none;">
                            <label for="groupName" class="form-label">Group name</label>
                            <input type="text" class="form-control" id="groupName" name="name" maxlength="150">
                        </div>
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="groupActive" name="is_active" value="1" checked>
                            <label class="form-check-label" for="groupActive">Active</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ===== Exam Master modal ===== -->
    <div class="modal fade" id="masterModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="masterModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="#">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="em_action" value="save_master">
                    <input type="hidden" name="id" id="masterId" value="">

                    <div class="modal-header">
                        <h5 class="modal-title" id="masterModalLabel">Add Exam Master</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="masterGroup" class="form-label">Exam Group</label>
                            <select class="form-select" id="masterGroup" name="group_id" required></select>
                        </div>
                        <!-- Add mode: several names, one per line -->
                        <div class="mb-3" id="masterNamesWrap">
                            <label for="masterNames" class="form-label">Exam master name(s)</label>
                            <textarea class="form-control" id="masterNames" name="names" rows="4" placeholder="UPSC CSE&#10;UPSC CAPF&#10;State PSC" required></textarea>
                            <div class="form-text">Add several at once: one exam master per line.</div>
                        </div>
                        <!-- Edit mode: single name -->
                        <div class="mb-3" id="masterNameWrap" style="display:none;">
                            <label for="masterName" class="form-label">Exam master name</label>
                            <input type="text" class="form-control" id="masterName" name="name" maxlength="200">
                            <div class="form-text">Changing the group moves this master (and all its exams) to that group.</div>
                        </div>
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="masterActive" name="is_active" value="1" checked>
                            <label class="form-check-label" for="masterActive">Active</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <script>
        $(document).ready(function() {
            const GROUPS = <?php echo json_encode($groupOptions, JSON_UNESCAPED_UNICODE); ?>;

            // ---------- Tables + filters ----------
            $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                const tr = settings.aoData[dataIndex].nTr;
                if (!tr) return true;
                const ds = tr.dataset;
                if (settings.nTable.id === 'groups-table') {
                    const st = $('#fGStatus').val();
                    return !st || ds.status === st;
                }
                if (settings.nTable.id === 'masters-table') {
                    const g = $('#fMGroup').val();
                    const st = $('#fMStatus').val();
                    if (g && ds.groupId !== g) return false;
                    if (st && ds.status !== st) return false;
                }
                return true;
            });

            const groupsTable = $('#groups-table').DataTable({
                order: [],
                pageLength: 25,
                columnDefs: [{
                    targets: -1,
                    orderable: false,
                    searchable: false
                }]
            });
            const mastersTable = $('#masters-table').DataTable({
                order: [],
                pageLength: 25,
                columnDefs: [{
                    targets: -1,
                    orderable: false,
                    searchable: false
                }]
            });

            $('#fGStatus').on('change', () => groupsTable.draw());
            $('#fMGroup, #fMStatus').on('change', () => mastersTable.draw());

            // ---------- Tabs (remember the tab in the URL) ----------
            const tabButtons = {
                groups: document.getElementById('groups-tab'),
                masters: document.getElementById('masters-tab')
            };
            const wanted = (location.hash || '').replace('#', '');
            if (tabButtons[wanted]) bootstrap.Tab.getOrCreateInstance(tabButtons[wanted]).show();

            document.querySelectorAll('#emTabs button[data-bs-toggle="tab"]').forEach(btn => {
                btn.addEventListener('shown.bs.tab', function() {
                    if (history.replaceState) history.replaceState(null, '', '#' + this.dataset.hash);
                    // tables rendered in a hidden tab need their column widths recalculated
                    groupsTable.columns.adjust();
                    mastersTable.columns.adjust();
                });
            });

            // ---------- Group modal ----------
            const groupModal = new bootstrap.Modal(document.getElementById('groupModal'));

            function setGroupMode(isEdit) {
                document.getElementById('groupNamesWrap').style.display = isEdit ? 'none' : 'block';
                document.getElementById('groupNameWrap').style.display = isEdit ? 'block' : 'none';
                // only the visible field is sent / validated
                document.getElementById('groupNames').disabled = isEdit;
                document.getElementById('groupName').disabled = !isEdit;
                document.getElementById('groupName').required = isEdit;
                document.getElementById('groupModalLabel').textContent = isEdit ? 'Edit Exam Group' : 'Add Exam Group';
            }

            document.getElementById('addGroupBtn').addEventListener('click', function() {
                document.getElementById('groupId').value = '';
                document.getElementById('groupNames').value = '';
                document.getElementById('groupName').value = '';
                document.getElementById('groupActive').checked = true;
                setGroupMode(false);
                groupModal.show();
            });

            document.querySelectorAll('.edit-group').forEach(btn => {
                btn.addEventListener('click', function() {
                    document.getElementById('groupId').value = this.dataset.id;
                    document.getElementById('groupName').value = this.dataset.name;
                    document.getElementById('groupActive').checked = this.dataset.active === 'true';
                    setGroupMode(true);
                    groupModal.show();
                });
            });

            // ---------- Master modal ----------
            const masterModal = new bootstrap.Modal(document.getElementById('masterModal'));
            const masterGroup = document.getElementById('masterGroup');

            // Active groups only (plus the master's current group, even if it is inactive)
            function fillGroupSelect(selectedId) {
                masterGroup.innerHTML = '';
                const first = document.createElement('option');
                first.value = '';
                first.textContent = GROUPS.some(g => g.is_active) ? 'Select a group' : 'Create an exam group first';
                masterGroup.appendChild(first);
                GROUPS.forEach(g => {
                    if (g.is_active || String(g.id) === String(selectedId)) {
                        const o = document.createElement('option');
                        o.value = g.id;
                        o.textContent = g.name + (g.is_active ? '' : ' (inactive)');
                        masterGroup.appendChild(o);
                    }
                });
                masterGroup.value = selectedId ? String(selectedId) : '';
            }

            function setMasterMode(isEdit) {
                document.getElementById('masterNamesWrap').style.display = isEdit ? 'none' : 'block';
                document.getElementById('masterNameWrap').style.display = isEdit ? 'block' : 'none';
                document.getElementById('masterNames').disabled = isEdit;
                document.getElementById('masterName').disabled = !isEdit;
                document.getElementById('masterName').required = isEdit;
                document.getElementById('masterModalLabel').textContent = isEdit ? 'Edit Exam Master' : 'Add Exam Master';
            }

            document.getElementById('addMasterBtn').addEventListener('click', function() {
                document.getElementById('masterId').value = '';
                document.getElementById('masterNames').value = '';
                document.getElementById('masterName').value = '';
                document.getElementById('masterActive').checked = true;
                // pre-select the group currently chosen in the filter (handy when adding many)
                const f = document.getElementById('fMGroup').value;
                fillGroupSelect(f);
                setMasterMode(false);
                masterModal.show();
            });

            document.querySelectorAll('.edit-master').forEach(btn => {
                btn.addEventListener('click', function() {
                    document.getElementById('masterId').value = this.dataset.id;
                    document.getElementById('masterName').value = this.dataset.name;
                    document.getElementById('masterActive').checked = this.dataset.active === 'true';
                    fillGroupSelect(this.dataset.groupId);
                    setMasterMode(true);
                    masterModal.show();
                });
            });
        });
    </script>
</body>

</html>