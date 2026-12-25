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

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

/** Write to the role audit log. $target is the person whose role changed; the admin is recorded as performed_by. */
function rm_log($action, $target, $role_id, $details = [])
{
    global $con, $associatenumber;
    pg_query_params(
        $con,
        "INSERT INTO role_audit_log (action, associatenumber, role_id, performed_by, details, ip_address) VALUES ($1, $2, $3, $4, $5, $6)",
        [$action, $target, $role_id, $associatenumber, json_encode($details), $_SERVER['REMOTE_ADDR'] ?? '']
    );
}

function rm_date($v)
{
    $v = trim((string) $v);
    if ($v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : false;
}

/** Other assignments of the same role for this person that overlap [from, to]. */
function rm_overlaps($con, $user, $role, $from, $to, $skipId = 0)
{
    $r = pg_query_params(
        $con,
        "SELECT effective_from, effective_to FROM associate_roles
         WHERE associatenumber = $1 AND role_id = $2 AND id <> $5
           AND effective_from <= COALESCE($4::date, '9999-12-31'::date)
           AND COALESCE(effective_to, '9999-12-31'::date) >= $3::date
         ORDER BY effective_from",
        [$user, $role, $from, $to, (int) $skipId]
    );
    $out = [];
    while ($r && ($row = pg_fetch_assoc($r))) $out[] = date('d M Y', strtotime($row['effective_from'])) . ' – ' . ($row['effective_to'] ? date('d M Y', strtotime($row['effective_to'])) : 'no end date');
    return $out;
}

function rm_assignments($con, $user)
{
    $r = pg_query_params(
        $con,
        "SELECT ar.id, ar.role_id, r.role_name, ar.effective_from, ar.effective_to, ar.assigned_by, ar.assigned_at, m.fullname AS assigned_by_name,
                CASE WHEN ar.effective_from > CURRENT_DATE THEN 'upcoming'
                     WHEN ar.effective_to IS NOT NULL AND ar.effective_to < CURRENT_DATE THEN 'ended'
                     ELSE 'active' END AS state
         FROM associate_roles ar
         JOIN roles r ON r.id = ar.role_id
         LEFT JOIN rssimyaccount_members m ON m.associatenumber = ar.assigned_by
         WHERE ar.associatenumber = $1
         ORDER BY (CASE WHEN ar.effective_from > CURRENT_DATE THEN 1 WHEN ar.effective_to IS NOT NULL AND ar.effective_to < CURRENT_DATE THEN 2 ELSE 0 END), ar.effective_from DESC",
        [$user]
    );
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/* ---------- One person's roles (JSON for the side panel) ---------- */
if (isset($_GET['person'])) {
    header('Content-Type: application/json');
    $id = trim((string) $_GET['person']);
    $r = pg_query_params($con, "SELECT associatenumber, fullname, email, role, filterstatus, position FROM rssimyaccount_members WHERE associatenumber = $1", [$id]);
    $u = $r ? pg_fetch_assoc($r) : null;
    echo json_encode($u ? ['ok' => true, 'user' => $u, 'items' => rm_assignments($con, $id)] : ['ok' => false]);
    exit;
}

/* ---------- Changes ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $msg = ['error', 'Unknown action.'];
    switch ($_POST['action']) {
        case 'assign_role':
            $user = trim((string) ($_POST['user_id'] ?? ''));
            $role = (int) ($_POST['role_id'] ?? 0);
            $from = rm_date($_POST['effective_from'] ?? '') ?: date('Y-m-d');
            $to = rm_date($_POST['effective_to'] ?? '');
            $ok = pg_num_rows(pg_query_params($con, "SELECT 1 FROM rssimyaccount_members WHERE associatenumber = $1", [$user])) === 1
                && pg_num_rows(pg_query_params($con, "SELECT 1 FROM roles WHERE id = $1", [$role])) === 1;
            if (!$ok) { $msg = ['error', 'Choose a person and a role.']; break; }
            if ($to === false || rm_date($_POST['effective_from'] ?? '') === false) { $msg = ['error', 'A date is not valid.']; break; }
            if ($to && $to < $from) { $msg = ['error', 'The end date is before the start date.']; break; }
            if ($ov = rm_overlaps($con, $user, $role, $from, $to)) { $msg = ['error', 'This person already has this role for ' . implode(', ', $ov) . '. Change that assignment instead.']; break; }
            $r = pg_query_params($con, "INSERT INTO associate_roles (associatenumber, role_id, assigned_by, effective_from, effective_to) VALUES ($1, $2, $3, $4, $5)", [$user, $role, $associatenumber, $from, $to]);
            if ($r) {
                rm_log('ASSIGN', $user, $role, ['effective_from' => $from, 'effective_to' => $to]);
                $msg = ['success', 'Role given.'];
            } else {
                $msg = ['error', 'Could not give the role. Please try again.'];
            }
            break;

        case 'revoke_role':
            $rid = (int) ($_POST['record_id'] ?? 0);
            $r = pg_query_params($con, "SELECT ar.associatenumber, ar.role_id, r.role_name, ar.effective_from FROM associate_roles ar JOIN roles r ON r.id = ar.role_id WHERE ar.id = $1", [$rid]);
            $a = $r ? pg_fetch_assoc($r) : null;
            if (!$a) { $msg = ['error', 'That assignment was not found.']; break; }
            if ($a['effective_from'] > date('Y-m-d')) { $msg = ['error', 'This assignment has not started yet. Change its dates instead.']; break; }
            // Ends today: the role still works until midnight, as before
            $r = pg_query_params($con, "UPDATE associate_roles SET effective_to = CURRENT_DATE WHERE id = $1", [$rid]);
            if ($r) {
                rm_log('REVOKE', $a['associatenumber'], $a['role_id']);
                // If this was the person's current role, clear it so they pick another
                pg_query_params($con, "UPDATE rssimyaccount_members SET role = NULL WHERE associatenumber = $1 AND role = $2", [$a['associatenumber'], $a['role_name']]);
                $msg = ['success', $a['role_name'] . ' ends today.'];
            } else {
                $msg = ['error', 'Could not end the role.'];
            }
            break;

        case 'update_role':
            $rid = (int) ($_POST['record_id'] ?? 0);
            $from = rm_date($_POST['effective_from'] ?? '');
            $to = rm_date($_POST['effective_to'] ?? '');
            $r = pg_query_params($con, "SELECT associatenumber, role_id FROM associate_roles WHERE id = $1", [$rid]);
            $a = $r ? pg_fetch_assoc($r) : null;
            if (!$a) { $msg = ['error', 'That assignment was not found.']; break; }
            if (!$from || $to === false) { $msg = ['error', 'Enter a valid start date.']; break; }
            if ($to && $to < $from) { $msg = ['error', 'The end date is before the start date.']; break; }
            if ($ov = rm_overlaps($con, $a['associatenumber'], $a['role_id'], $from, $to, $rid)) { $msg = ['error', 'These dates overlap another assignment of the same role: ' . implode(', ', $ov) . '.']; break; }
            $r = pg_query_params($con, "UPDATE associate_roles SET effective_from = $1, effective_to = $2 WHERE id = $3", [$from, $to, $rid]);
            if ($r) {
                rm_log('UPDATE', $a['associatenumber'], $a['role_id'], ['effective_from' => $from, 'effective_to' => $to]);
                $msg = ['success', 'Dates saved.'];
            } else {
                $msg = ['error', 'Could not save the dates.'];
            }
            break;

        case 'create_role':
            $name = trim((string) ($_POST['role_name'] ?? ''));
            $desc = trim((string) ($_POST['description'] ?? ''));
            if ($name === '' || mb_strlen($name) > 60) { $msg = ['error', 'Enter a role name (up to 60 characters).']; break; }
            if (pg_num_rows(pg_query_params($con, "SELECT 1 FROM roles WHERE lower(role_name) = lower($1)", [$name]))) { $msg = ['error', "A role called \"$name\" already exists."]; break; }
            $r = pg_query_params($con, "INSERT INTO roles (role_name, description) VALUES ($1, NULLIF($2, ''))", [$name, $desc]);
            $msg = $r ? ['success', "Role \"$name\" created. Choose which pages it can open in the Access Panel."] : ['error', 'Could not create the role.'];
            break;
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => $msg[0] === 'success', 'message' => $msg[1]]);
        exit;
    }
    $back = $_POST['back'] ?? '';
    $back = (is_string($back) && preg_match('/^[\w=&%.+\-]*$/', $back)) ? $back : '';
    header('Location: admin_role_management.php?' . ($back ? $back . '&' : '') . 'message=' . urlencode($msg[0] . '|' . $msg[1]));
    exit;
}

/* ---------- Page data ---------- */
$search = trim((string) ($_GET['search'] ?? ''));
$role_filter = (int) ($_GET['role_filter'] ?? 0);
$status_filter = in_array($_GET['status_filter'] ?? 'active', ['active', 'inactive', 'all'], true) ? ($_GET['status_filter'] ?? 'active') : 'active';
$view = ($_GET['view'] ?? '') === 'norole' ? 'norole' : '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = 25;

$message = $_GET['message'] ?? '';
$mtype = $mtext = '';
if ($message && str_contains($message, '|')) [$mtype, $mtext] = explode('|', $message, 2);

// Roles with how many people hold each one right now
$roles = [];
$r = pg_query(
    $con,
    "SELECT r.id, r.role_name, to_jsonb(r)->>'description' AS description,
            COUNT(DISTINCT ar.associatenumber) FILTER (WHERE m.filterstatus = 'Active') AS holders
     FROM roles r
     LEFT JOIN associate_roles ar ON ar.role_id = r.id AND ar.effective_from <= CURRENT_DATE AND (ar.effective_to IS NULL OR ar.effective_to >= CURRENT_DATE)
     LEFT JOIN rssimyaccount_members m ON m.associatenumber = ar.associatenumber
     GROUP BY r.id ORDER BY (r.role_name = 'Admin') DESC, r.role_name"
);
while ($r && ($row = pg_fetch_assoc($r))) $roles[(int) $row['id']] = $row;

$stats = pg_fetch_assoc(pg_query(
    $con,
    "SELECT
        (SELECT COUNT(*) FROM rssimyaccount_members m WHERE m.filterstatus = 'Active' AND NOT EXISTS (
            SELECT 1 FROM associate_roles ar WHERE ar.associatenumber = m.associatenumber AND ar.effective_from <= CURRENT_DATE AND (ar.effective_to IS NULL OR ar.effective_to >= CURRENT_DATE))) AS norole,
        (SELECT COUNT(*) FROM associate_roles ar JOIN rssimyaccount_members m ON m.associatenumber = ar.associatenumber AND m.filterstatus = 'Active'
            WHERE ar.effective_to BETWEEN CURRENT_DATE AND CURRENT_DATE + 30) AS ending,
        (SELECT COUNT(*) FROM associate_roles ar WHERE ar.effective_from > CURRENT_DATE) AS upcoming"
)) ?: ['norole' => 0, 'ending' => 0, 'upcoming' => 0];

// People, filtered (the same filters drive the list and the count)
$where = ['1=1'];
$params = [];
if ($search !== '') {
    $params[] = '%' . $search . '%';
    $n = count($params);
    $where[] = "(m.associatenumber ILIKE \$$n OR m.fullname ILIKE \$$n OR m.email ILIKE \$$n)";
}
if ($status_filter === 'active') $where[] = "m.filterstatus = 'Active'";
if ($status_filter === 'inactive') $where[] = "m.filterstatus <> 'Active'";
$activeAr = "ar.associatenumber = m.associatenumber AND ar.effective_from <= CURRENT_DATE AND (ar.effective_to IS NULL OR ar.effective_to >= CURRENT_DATE)";
if ($role_filter && isset($roles[$role_filter])) {
    $params[] = $role_filter;
    $where[] = "EXISTS (SELECT 1 FROM associate_roles ar WHERE $activeAr AND ar.role_id = \$" . count($params) . ")";
}
if ($view === 'norole') $where[] = "NOT EXISTS (SELECT 1 FROM associate_roles ar WHERE $activeAr)";
$whereSql = implode(' AND ', $where);

$total = (int) pg_fetch_row(pg_query_params($con, "SELECT COUNT(*) FROM rssimyaccount_members m WHERE $whereSql", $params))[0];
$pages = max(1, (int) ceil($total / $limit));
$page = min($page, $pages);
$offset = ($page - 1) * $limit;
$res = pg_query_params(
    $con,
    "SELECT m.associatenumber, m.fullname, m.email, m.role AS current_role, m.filterstatus, m.position,
            (SELECT string_agg(r.role_name, '|' ORDER BY r.role_name) FROM associate_roles ar JOIN roles r ON r.id = ar.role_id WHERE $activeAr) AS active_roles,
            (SELECT COUNT(*) FROM associate_roles ar WHERE ar.associatenumber = m.associatenumber AND ar.effective_from > CURRENT_DATE) AS upcoming
     FROM rssimyaccount_members m
     WHERE $whereSql
     ORDER BY m.fullname
     LIMIT $limit OFFSET $offset",
    $params
);
$users = $res ? (pg_fetch_all($res) ?: []) : [];

$keep = array_filter(['search' => $search, 'role_filter' => $role_filter ?: '', 'status_filter' => $status_filter, 'view' => $view, 'page' => $page > 1 ? $page : ''], fn($v) => $v !== '');
$qs = fn($over) => http_build_query(array_filter(array_merge($keep, $over), fn($v) => $v !== '' && $v !== null));
$backQs = http_build_query($keep);
$filtered = $search !== '' || $role_filter || $status_filter !== 'active' || $view;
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
        .rr-tbl td { vertical-align: middle; font-size: .9rem; }
        .rr-tbl small { color: var(--rm-sub); }
        .rr-role { display: inline-block; border: 1px solid var(--rm-line); border-radius: 999px; padding: 1px 9px; font-size: .78rem; margin: 1px 2px 1px 0; background: #fff; }
        .rr-role.cur { border-color: #cfdcf8; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 600; }
        .rr-roles a { display: flex; justify-content: space-between; gap: 8px; padding: 8px 10px; border-radius: 8px; color: var(--rm-ink); text-decoration: none; font-size: .9rem; }
        .rr-roles a:hover { background: #f7f9fc; }
        .rr-roles a.on { background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 600; }
        .rr-roles a small { display: block; color: var(--rm-sub); font-weight: 400; }
        .rr-item { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 12px; margin-bottom: 8px; }
        .rr-item.ended { opacity: .7; }
        .offcanvas { width: min(480px, 100vw) !important; }
        .rm .rm-stat a { color: inherit; }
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
            <?php if ($mtext): ?>
                <div class="alert alert-<?php echo $mtype === 'success' ? 'success' : 'danger'; ?> alert-dismissible"><?php echo $h($mtext); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats">
                <div class="rm-stat"><i class="bi bi-person-badge"></i><div class="k">Roles</div><div class="v"><?php echo count($roles); ?></div><div class="n">Pages per role are set in the <a href="access_panel.php">Access Panel</a></div></div>
                <a class="rm-stat <?php echo $view === 'norole' ? 'hl' : ''; ?> text-decoration-none" href="?view=norole"><i class="bi bi-person-exclamation"></i><div class="k">Active, no role</div><div class="v"><?php echo (int) $stats['norole']; ?></div><div class="n">Can only open pages open to everyone</div></a>
                <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Ending in 30 days</div><div class="v"><?php echo (int) $stats['ending']; ?></div><div class="n">Role assignments with an end date</div></div>
                <div class="rm-stat"><i class="bi bi-calendar-plus"></i><div class="k">Starting later</div><div class="v"><?php echo (int) $stats['upcoming']; ?></div><div class="n">Assignments not started yet</div></div>
            </div>

            <div class="row">
                <div class="col-xl-9">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <h5 class="card-title mb-0">People and their roles <span>· <?php echo $total; ?> found</span></h5>
                                <a href="admin_role_audit.php" class="btn btn-sm btn-light"><i class="bi bi-clock-history"></i> Audit log</a>
                            </div>
                            <form method="get" class="row g-2 align-items-center my-2">
                                <div class="col-md-5"><input type="search" class="form-control form-control-sm" name="search" value="<?php echo $h($search); ?>" placeholder="Name, email or associate number"></div>
                                <div class="col-md-3">
                                    <select class="form-select form-select-sm" name="role_filter" onchange="this.form.submit()">
                                        <option value="">Any role</option>
                                        <?php foreach ($roles as $id => $ro): ?><option value="<?php echo $id; ?>" <?php echo $role_filter === $id ? 'selected' : ''; ?>><?php echo $h($ro['role_name']); ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <select class="form-select form-select-sm" name="status_filter" onchange="this.form.submit()">
                                        <option value="active" <?php echo $status_filter === 'active' ? 'selected' : ''; ?>>Active</option>
                                        <option value="inactive" <?php echo $status_filter === 'inactive' ? 'selected' : ''; ?>>Not active</option>
                                        <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>Everyone</option>
                                    </select>
                                </div>
                                <?php if ($view): ?><input type="hidden" name="view" value="<?php echo $h($view); ?>"><?php endif; ?>
                                <div class="col-md-2 d-flex gap-1">
                                    <button class="btn btn-sm btn-primary flex-grow-1"><i class="bi bi-search"></i></button>
                                    <?php if ($filtered): ?><a class="btn btn-sm btn-light" href="admin_role_management.php" title="Clear filters"><i class="bi bi-x-lg"></i></a><?php endif; ?>
                                </div>
                            </form>
                            <?php if ($view === 'norole'): ?><div class="small text-muted mb-2"><i class="bi bi-funnel"></i> Showing people without any active role.</div><?php endif; ?>

                            <?php if (!$users): ?>
                                <div class="rm-empty"><i class="bi bi-people"></i>No one matches these filters.</div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table rr-tbl mb-0">
                                        <thead><tr><th>Person</th><th>Roles now</th><th>Status</th><th class="text-end"></th></tr></thead>
                                        <tbody>
                                            <?php foreach ($users as $u):
                                                $list = $u['active_roles'] ? explode('|', $u['active_roles']) : []; ?>
                                                <tr>
                                                    <td><b><?php echo $h($u['fullname']); ?></b><br><small><?php echo $h($u['associatenumber']); ?><?php echo $u['position'] ? ' · ' . $h($u['position']) : ''; ?></small></td>
                                                    <td>
                                                        <?php foreach ($list as $rn): ?><span class="rr-role <?php echo $rn === $u['current_role'] ? 'cur' : ''; ?>" <?php echo $rn === $u['current_role'] ? 'title="Role in use now"' : ''; ?>><?php echo $h($rn); ?></span><?php endforeach; ?>
                                                        <?php if (!$list): ?><small>No active role</small><?php endif; ?>
                                                        <?php if ($u['current_role'] && !in_array($u['current_role'], $list, true)): ?><div><span class="rm-pill muted" title="Their current role is not among their active assignments">Using <?php echo $h($u['current_role']); ?> without an assignment</span></div><?php endif; ?>
                                                        <?php if ((int) $u['upcoming']): ?><div><small><?php echo (int) $u['upcoming']; ?> starting later</small></div><?php endif; ?>
                                                    </td>
                                                    <td><span class="rm-pill <?php echo $u['filterstatus'] === 'Active' ? 'ok' : 'muted'; ?>"><?php echo $h($u['filterstatus']); ?></span></td>
                                                    <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" data-person="<?php echo $h($u['associatenumber']); ?>"><i class="bi bi-sliders"></i> Manage</button></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php if ($pages > 1): ?>
                                    <nav class="mt-3">
                                        <ul class="pagination pagination-sm justify-content-center mb-0">
                                            <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo $h($qs(['page' => $page - 1])); ?>">Previous</a></li>
                                            <?php for ($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++): ?>
                                                <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo $h($qs(['page' => $i])); ?>"><?php echo $i; ?></a></li>
                                            <?php endfor; ?>
                                            <li class="page-item <?php echo $page >= $pages ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo $h($qs(['page' => $page + 1])); ?>">Next</a></li>
                                        </ul>
                                        <div class="text-center small text-muted mt-1">Page <?php echo $page; ?> of <?php echo $pages; ?></div>
                                    </nav>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-xl-3">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center">
                                <h5 class="card-title mb-0">Roles</h5>
                                <button class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#createRoleModal"><i class="bi bi-plus-lg"></i> New</button>
                            </div>
                            <div class="rr-roles mt-2">
                                <?php foreach ($roles as $id => $ro): ?>
                                    <a href="?<?php echo $h(http_build_query(['role_filter' => $role_filter === $id ? '' : $id])); ?>" class="<?php echo $role_filter === $id ? 'on' : ''; ?>">
                                        <span><?php echo $h($ro['role_name']); ?><?php if ($ro['description']): ?><small><?php echo $h($ro['description']); ?></small><?php endif; ?></span>
                                        <span class="text-nowrap small"><?php echo (int) $ro['holders']; ?> <i class="bi bi-person"></i></span>
                                    </a>
                                <?php endforeach; ?>
                                <?php if (!$roles): ?><div class="small text-muted">No roles yet.</div><?php endif; ?>
                            </div>
                            <p class="small text-muted mt-2 mb-0">Counts are active people holding the role today. Click a role to list them.</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Manage one person -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="person">
        <div class="offcanvas-header border-bottom">
            <div>
                <h5 class="offcanvas-title mb-0" id="pName">…</h5>
                <div class="small text-muted" id="pMeta"></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body">
            <div id="pMsg"></div>
            <h6 class="fw-semibold">Give a role</h6>
            <form id="assignForm" class="rr-item" autocomplete="off">
                <input type="hidden" name="action" value="assign_role">
                <input type="hidden" name="user_id" id="aUser">
                <select class="form-select form-select-sm mb-2" name="role_id" id="aRole" required>
                    <option value="">Choose a role</option>
                    <?php foreach ($roles as $id => $ro): ?><option value="<?php echo $id; ?>"><?php echo $h($ro['role_name']); ?></option><?php endforeach; ?>
                </select>
                <div class="row g-2">
                    <div class="col-6"><label class="form-label small mb-0">From</label><input type="date" class="form-control form-control-sm" name="effective_from" id="aFrom" required></div>
                    <div class="col-6"><label class="form-label small mb-0">Until <span class="text-muted">(optional)</span></label><input type="date" class="form-control form-control-sm" name="effective_to" id="aTo"></div>
                </div>
                <div class="small text-warning mt-2" id="aWarn" hidden></div>
                <button class="btn btn-sm btn-primary w-100 mt-2"><i class="bi bi-plus-circle"></i> Give role</button>
            </form>
            <h6 class="fw-semibold mt-3">Assignments</h6>
            <div id="pItems"><div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></div></div>
            <p class="small text-muted mb-0">"End today" keeps the role working until the end of today. Everything here is written to the audit log.</p>
        </div>
    </div>

    <!-- New role -->
    <div class="modal fade" id="createRoleModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
                <input type="hidden" name="action" value="create_role">
                <input type="hidden" name="back" value="<?php echo $h($backQs); ?>">
                <div class="modal-header"><h5 class="modal-title">New role</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <label class="form-label">Name</label>
                    <input type="text" class="form-control" name="role_name" maxlength="60" required placeholder="e.g. Centre In-charge">
                    <label class="form-label mt-3">What it is for <span class="text-muted">(optional)</span></label>
                    <textarea class="form-control" name="description" rows="2"></textarea>
                    <div class="form-text">A new role can open only pages that are open to everyone, until you tick it in the Access Panel.</div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create role</button></div>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const fmt = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '';
            const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            const panel = new bootstrap.Offcanvas($('person'));
            let who = null, items = [], changed = false;

            function msg(kind, text) { $('pMsg').innerHTML = text ? `<div class="alert alert-${kind} py-2 small">${esc(text)}</div>` : ''; }

            async function post(data) {
                const res = await fetch('admin_role_management.php', { method: 'POST', headers: { 'X-Requested-With': 'fetch' }, body: data });
                return res.json();
            }

            function itemHtml(a) {
                const pill = { active: '<span class="rm-pill ok">Active</span>', upcoming: '<span class="rm-pill info">Starts later</span>', ended: '<span class="rm-pill muted">Ended</span>' }[a.state];
                const by = a.assigned_by_name ? `${esc(a.assigned_by_name)} (${esc(a.assigned_by)})` : esc(a.assigned_by || 'System');
                return `<div class="rr-item ${a.state}" data-id="${a.id}">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div><b>${esc(a.role_name)}</b> ${pill}${who && who.role === a.role_name && a.state === 'active' ? ' <span class="rm-pill info">In use</span>' : ''}
                            <div class="small">${fmt(a.effective_from)} – ${a.effective_to ? fmt(a.effective_to) : 'no end date'}</div>
                            <div class="small text-muted">Given by ${by}${a.assigned_at ? ' on ' + fmt(String(a.assigned_at).slice(0, 10)) : ''}</div></div>
                        <div class="text-nowrap">
                            <button class="btn btn-sm btn-light" data-edit title="Change dates"><i class="bi bi-pencil"></i></button>
                            ${a.state === 'active' && a.effective_to !== today ? '<button class="btn btn-sm btn-light" data-end>End today</button>' : ''}
                        </div>
                    </div>
                    <form class="row g-2 mt-1" data-form hidden>
                        <input type="hidden" name="action" value="update_role"><input type="hidden" name="record_id" value="${a.id}">
                        <div class="col-5"><input type="date" class="form-control form-control-sm" name="effective_from" value="${esc(a.effective_from)}" required></div>
                        <div class="col-5"><input type="date" class="form-control form-control-sm" name="effective_to" value="${esc(a.effective_to || '')}"></div>
                        <div class="col-2"><button class="btn btn-sm btn-primary w-100" title="Save"><i class="bi bi-check2"></i></button></div>
                    </form>
                </div>`;
            }

            async function load(id) {
                const res = await fetch('admin_role_management.php?person=' + encodeURIComponent(id));
                const out = await res.json();
                if (!out.ok) { $('pItems').innerHTML = '<div class="alert alert-danger small">Person not found.</div>'; return; }
                who = out.user;
                items = out.items;
                $('pName').textContent = who.fullname;
                $('pMeta').textContent = [who.associatenumber, who.position, who.filterstatus, who.role ? 'Using ' + who.role : 'No role in use'].filter(Boolean).join(' · ');
                $('aUser').value = who.associatenumber;
                $('pItems').innerHTML = items.length ? items.map(itemHtml).join('') : '<div class="rm-empty py-3">No roles yet.</div>';
                checkOverlap();
            }

            function checkOverlap() {
                const role = $('aRole').value, from = $('aFrom').value, to = $('aTo').value || '9999-12-31';
                const hit = items.filter(a => String(a.role_id) === role && a.effective_from <= to && (a.effective_to || '9999-12-31') >= from);
                $('aWarn').hidden = !hit.length;
                $('aWarn').textContent = hit.length ? 'Already has this role for ' + hit.map(a => fmt(a.effective_from) + ' – ' + (a.effective_to ? fmt(a.effective_to) : 'no end date')).join(', ') + '. Change those dates instead.' : '';
            }
            ['aRole', 'aFrom', 'aTo'].forEach(id => $(id).addEventListener('change', checkOverlap));

            document.querySelectorAll('[data-person]').forEach(b => b.addEventListener('click', () => {
                msg('', '');
                $('pName').textContent = b.closest('tr').querySelector('b').textContent;
                $('pMeta').textContent = '';
                $('pItems').innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span></div>';
                $('assignForm').reset();
                $('aFrom').value = today;
                panel.show();
                load(b.dataset.person).catch(() => { $('pItems').innerHTML = '<div class="alert alert-danger small">Could not load. Check your connection.</div>'; });
            }));

            $('assignForm').addEventListener('submit', async e => {
                e.preventDefault();
                if (!$('aWarn').hidden) return;
                const out = await post(new FormData($('assignForm'))).catch(() => ({ ok: false, message: 'Could not save. Check your connection.' }));
                msg(out.ok ? 'success' : 'danger', out.message);
                if (out.ok) { changed = true; $('aRole').value = ''; $('aTo').value = ''; load(who.associatenumber); }
            });

            $('pItems').addEventListener('click', async e => {
                const card = e.target.closest('.rr-item');
                if (!card) return;
                const a = items.find(x => String(x.id) === card.dataset.id);
                if (e.target.closest('[data-edit]')) { card.querySelector('[data-form]').hidden = !card.querySelector('[data-form]').hidden; return; }
                if (e.target.closest('[data-end]')) {
                    if (!confirm('End ' + a.role_name + ' for ' + who.fullname + ' today?' + (who.role === a.role_name ? ' It is the role they are using now; they will need to pick another.' : ''))) return;
                    const fd = new FormData(); fd.append('action', 'revoke_role'); fd.append('record_id', a.id);
                    const out = await post(fd).catch(() => ({ ok: false, message: 'Could not save. Check your connection.' }));
                    msg(out.ok ? 'success' : 'danger', out.message);
                    if (out.ok) { changed = true; load(who.associatenumber); }
                }
            });
            $('pItems').addEventListener('submit', async e => {
                e.preventDefault();
                const out = await post(new FormData(e.target)).catch(() => ({ ok: false, message: 'Could not save. Check your connection.' }));
                msg(out.ok ? 'success' : 'danger', out.message);
                if (out.ok) { changed = true; load(who.associatenumber); }
            });

            // Refresh the list when the panel closes after a change
            $('person').addEventListener('hidden.bs.offcanvas', () => { if (changed) location.reload(); });
        })();
    </script>
</body>

</html>
