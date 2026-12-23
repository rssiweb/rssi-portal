<?php
/**
 * Student export fields (Admin): what can be exported from student.php, by which role, and masked or not.
 * Add a field from any column of the student table, rename, regroup, reorder, switch off or remove fields.
 * Access is controlled in the Access Panel (Admin by default, see migrations/student_export_fields.sql).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();   // page access (Access Panel)
require_once __DIR__ . '/student_export_util.php';
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$roles = [];
$rr = @pg_query($con, "SELECT role_name FROM roles ORDER BY role_name");
if ($rr) $roles = array_column(pg_fetch_all($rr) ?: [], 'role_name');
$selRole = (string)($_GET['role'] ?? $_POST['role'] ?? 'Offline Manager');
if (!in_array($selRole, $roles, true)) $selRole = $roles[0] ?? 'Admin';
$back = 'student_export_settings.php?role=' . urlencode($selRole);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $flash = ['danger', 'Something went wrong. Please try again.'];
    if ($filterstatus !== 'Active') {
        $flash = ['danger', 'Only active members can change the export fields.'];
    } elseif ($act === 'save') {
        $fields = sef_fields($con);
        pg_query($con, 'BEGIN');
        $ok = true;
        $errors = [];
        foreach ($fields as $fid => $f) {
            $in = $_POST['f'][$fid] ?? null;
            if (!is_array($in)) continue;
            $label = trim((string)($in['label'] ?? ''));
            $group = trim((string)($in['group'] ?? ''));
            $order = (int)($in['order'] ?? $f['sort_order']);
            if ($label === '' || mb_strlen($label) > 60) { $errors[] = 'Field "' . $f['field_key'] . '": the column heading must be 1-60 characters.'; continue; }
            if ($group === '' || mb_strlen($group) > 40) $group = 'Other';
            $ok = $ok && pg_query_params($con, "UPDATE student_export_fields SET label = $1, group_name = $2, sort_order = $3, active = $4, updated_by = $5, updated_on = NOW() WHERE id = $6",
                [$label, $group, $order, !empty($in['active']) ? 't' : 'f', $associatenumber, $fid]);
            $ok = $ok && pg_query_params($con, "INSERT INTO student_export_field_roles (field_id, role_name, can_export, masked) VALUES ($1, $2, $3, $4)
                ON CONFLICT (field_id, role_name) DO UPDATE SET can_export = EXCLUDED.can_export, masked = EXCLUDED.masked",
                [$fid, $selRole, !empty($in['export']) ? 't' : 'f', !empty($in['masked']) ? 't' : 'f']);
        }
        if ($ok && !$errors) {
            pg_query($con, 'COMMIT');
            $flash = ['success', 'Saved. Fields and the settings for ' . $selRole . ' are updated.'];
        } else {
            pg_query($con, 'ROLLBACK');
            $flash = ['danger', $errors ? implode(' ', $errors) : 'The changes could not be saved.'];
        }
    } elseif ($act === 'add') {
        $key = trim((string)($_POST['field_key'] ?? ''));
        $label = trim((string)($_POST['label'] ?? ''));
        $group = trim((string)($_POST['group'] ?? '')) ?: 'Other';
        $isComputed = isset(sef_computed()[$key]);
        if (!$isComputed && !in_array($key, sef_student_columns($con), true)) {
            $flash = ['danger', 'Please pick a column of the student table.'];
        } elseif ($label === '' || mb_strlen($label) > 60) {
            $flash = ['danger', 'Please give the field a column heading (up to 60 characters).'];
        } else {
            $r = @pg_query_params($con, "INSERT INTO student_export_fields (field_key, label, group_name, source, sort_order, updated_by)
                VALUES ($1, $2, $3, $4, (SELECT COALESCE(MAX(sort_order), 0) + 10 FROM student_export_fields), $5) ON CONFLICT (field_key) DO NOTHING RETURNING id",
                [$key, $label, mb_substr($group, 0, 40), $isComputed ? 'computed' : 'column', $associatenumber]);
            if ($r && pg_num_rows($r)) {
                $fid = (int)pg_fetch_result($r, 0, 0);
                // Admin can export a new field straight away; other roles get it when you tick it for them
                pg_query_params($con, "INSERT INTO student_export_field_roles (field_id, role_name, can_export, masked) VALUES ($1, 'Admin', true, false) ON CONFLICT DO NOTHING", [$fid]);
                $flash = ['success', 'Field "' . $label . '" added. Admin can export it now; tick it for other roles below.'];
            } else {
                $flash = ['warning', 'That field is already in the list.'];
            }
        }
    } elseif ($act === 'delete') {
        $fid = (int)($_POST['id'] ?? 0);
        $r = pg_query_params($con, "DELETE FROM student_export_fields WHERE id = $1 RETURNING label", [$fid]);
        $flash = $r && pg_num_rows($r) ? ['success', 'Field "' . pg_fetch_result($r, 0, 0) . '" removed.'] : ['warning', 'Field not found.'];
    }
    $_SESSION['sef_flash'] = $flash;
    header('Location: ' . $back);
    exit;
}

$fields = sef_fields($con);
$tableMissing = !$fields && !@pg_query($con, "SELECT 1 FROM student_export_fields LIMIT 1");
$used = array_column($fields, 'field_key');
$freeColumns = array_values(array_diff(sef_student_columns($con), $used));
$freeComputed = array_diff_key(sef_computed(), array_flip($used));
$groups = array_values(array_unique(array_column($fields, 'group_name')));
$flash = $_SESSION['sef_flash'] ?? null;
unset($_SESSION['sef_flash']);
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
    <style>
        .sef-table td { vertical-align: middle; font-size: .9rem; }
        .sef-table .form-control-sm { min-width: 120px; }
        .sef-key { font-family: monospace; font-size: .8rem; color: #6b7280; }
        .sef-off td { opacity: .55; }
        .sef-off td.keep { opacity: 1; }
        .sef-role { background: #f2f6ff; }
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

        <section class="section">
            <div class="card">
                <div class="card-body pt-3">
                    <?php if ($flash): ?>
                        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                    <?php endif; ?>
                    <?php if ($tableMissing): ?>
                        <div class="alert alert-danger">The export field tables are missing. Please run <code>migrations/student_export_fields.sql</code>.</div>
                    <?php endif; ?>

                    <p class="text-muted small mb-3">These are the fields people can tick in the <strong>Export</strong> window on the Students page. Who can open the export at all is set in the Access Panel (page <code>student_export.php</code>). Below, choose a role to set which fields it may export and which are <strong>masked</strong> (only the last 4 characters are shown, e.g. XXXXXXXX1234).</p>

                    <form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <label for="role" class="fw-semibold">Settings for role</label>
                        <select name="role" id="role" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                            <?php foreach ($roles as $r): ?><option <?= $r === $selRole ? 'selected' : '' ?>><?= $h($r) ?></option><?php endforeach; ?>
                        </select>
                        <span class="small text-muted">Field names, groups, order and on/off apply to everyone.</span>
                        <?php if (MenuConfig::canAccessPage('student.php')): ?><a href="student.php" class="btn btn-link btn-sm ms-auto">Back to Students</a><?php endif; ?>
                    </form>

                    <form method="post" id="sefForm">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="role" value="<?= $h($selRole) ?>">
                        <div class="table-responsive">
                            <table class="table table-sm sef-table">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:70px">Order</th>
                                        <th>Column heading</th>
                                        <th>Group</th>
                                        <th>Source</th>
                                        <th class="text-center">On</th>
                                        <th class="text-center sef-role"><?= $h($selRole) ?>: export <input type="checkbox" class="form-check-input ms-1" id="allExport" title="Tick / untick all"></th>
                                        <th class="text-center sef-role"><?= $h($selRole) ?>: masked</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($fields as $fid => $f): $rs = $f['roles'][$selRole] ?? ['export' => false, 'masked' => false]; ?>
                                        <tr class="<?= $f['active'] ? '' : 'sef-off' ?>">
                                            <td><input type="number" class="form-control form-control-sm" name="f[<?= $fid ?>][order]" value="<?= (int)$f['sort_order'] ?>" style="min-width:0;width:70px"></td>
                                            <td><input type="text" class="form-control form-control-sm" name="f[<?= $fid ?>][label]" value="<?= $h($f['label']) ?>" maxlength="60" required></td>
                                            <td><input type="text" class="form-control form-control-sm" name="f[<?= $fid ?>][group]" value="<?= $h($f['group_name']) ?>" maxlength="40" list="sefGroups"></td>
                                            <td><span class="sef-key"><?= $h($f['field_key']) ?></span><?= $f['source'] === 'computed' ? ' <span class="badge bg-info-subtle text-dark border" title="' . $h(sef_computed()[$f['field_key']] ?? '') . '">calculated</span>' : '' ?></td>
                                            <td class="text-center keep"><input type="checkbox" class="form-check-input" name="f[<?= $fid ?>][active]" value="1" <?= $f['active'] ? 'checked' : '' ?> title="Switch the field on or off for everyone"></td>
                                            <td class="text-center sef-role"><input type="checkbox" class="form-check-input sef-exp" name="f[<?= $fid ?>][export]" value="1" <?= $rs['export'] ? 'checked' : '' ?>></td>
                                            <td class="text-center sef-role"><input type="checkbox" class="form-check-input" name="f[<?= $fid ?>][masked]" value="1" <?= $rs['masked'] ? 'checked' : '' ?>></td>
                                            <td class="text-end"><button type="submit" form="del<?= $fid ?>" class="btn btn-sm btn-link link-danger p-0" title="Remove this field"><i class="bi bi-trash"></i></button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <datalist id="sefGroups"><?php foreach ($groups as $g): ?><option value="<?= $h($g) ?>"><?php endforeach; ?></datalist>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle"></i> Save changes</button>
                    </form>
                    <?php foreach ($fields as $fid => $f): ?>
                        <form method="post" id="del<?= $fid ?>" onsubmit="return confirm('Remove the field &quot;<?= $h(addslashes($f['label'])) ?>&quot; from the export? You can add it again later.')">
                            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $fid ?>"><input type="hidden" name="role" value="<?= $h($selRole) ?>">
                        </form>
                    <?php endforeach; ?>

                    <hr class="my-4">
                    <h6 class="fw-bold">Add a field</h6>
                    <form method="post" class="row g-2 align-items-end">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="role" value="<?= $h($selRole) ?>">
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="newKey">Student data</label>
                            <select class="form-select form-select-sm" name="field_key" id="newKey" required>
                                <option value="">Select a column</option>
                                <?php if ($freeColumns): ?><optgroup label="Columns of the student table"><?php foreach ($freeColumns as $c): ?><option><?= $h($c) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                                <?php if ($freeComputed): ?><optgroup label="Calculated"><?php foreach ($freeComputed as $k => $d): ?><option value="<?= $h($k) ?>"><?= $h($k . ' - ' . $d) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-1" for="newLabel">Column heading</label>
                            <input type="text" class="form-control form-control-sm" name="label" id="newLabel" maxlength="60" required placeholder="e.g. Board">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-1" for="newGroup">Group</label>
                            <input type="text" class="form-control form-control-sm" name="group" id="newGroup" maxlength="40" list="sefGroups" placeholder="e.g. School">
                        </div>
                        <div class="col-md-2 d-grid"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-plus-lg"></i> Add field</button></div>
                        <div class="col-12 form-text">A new field can be exported by Admin straight away. Tick it for other roles in the table above.</div>
                    </form>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const all = document.getElementById('allExport');
            const boxes = () => Array.from(document.querySelectorAll('.sef-exp'));
            const sync = () => { const n = boxes().filter(b => b.checked).length; all.checked = n === boxes().length && n > 0; all.indeterminate = n > 0 && n < boxes().length; };
            if (all) {
                all.addEventListener('change', () => boxes().forEach(b => b.checked = all.checked));
                document.addEventListener('change', e => { if (e.target.classList.contains('sef-exp')) sync(); });
                sync();
            }
            // suggest a heading from the column name
            const k = document.getElementById('newKey'), l = document.getElementById('newLabel');
            if (k) k.addEventListener('change', () => {
                if (l.value.trim() || !k.value) return;
                l.value = k.value.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
            });
        })();
    </script>
</body>

</html>
