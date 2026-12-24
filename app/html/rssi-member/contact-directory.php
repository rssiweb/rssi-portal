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

$current_user = $associatenumber;
$is_admin = ($role == 'Admin');
$is_centreIncharge = in_array($position ?? '', ['Centre Incharge', 'Senior Centre Incharge', 'Centre In-charge', 'Senior Centre In-charge'], true);
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$q = fn($sql, $p = []) => pg_query_params($con, $sql, $p);

function cd_back($msg, $ok = true)
{
    $_SESSION[$ok ? 'success_message' : 'error_message'] = $msg;
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: contact-directory.php' . ($qs ? '?' . $qs : ''));
    exit;
}

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $field = fn($k) => trim((string)($_POST[$k] ?? ''));
    $vid = (int)($_POST['vendor_id'] ?? 0);
    $vendor = $vid ? pg_fetch_assoc($q("SELECT * FROM vendor_directory WHERE vendor_id = $1", [$vid])) : null;
    $canManage = $vendor && ($is_admin || $vendor['added_by'] === $current_user);

    if (isset($_POST['add_vendor'])) {
        if ($field('vendor_name') === '' || $field('contact_number') === '') cd_back('Name and contact number are required.', false);
        $r = $q("INSERT INTO vendor_directory (vendor_name, contact_person, contact_number, department, notes, added_by) VALUES ($1,$2,$3,$4,$5,$6)",
            [$field('vendor_name'), $field('contact_person'), $field('contact_number'), $field('department'), $field('notes'), $current_user]);
        cd_back($r ? 'Contact "' . $field('vendor_name') . '" added.' : 'Could not add the contact: ' . pg_last_error($con), (bool)$r);
    }

    if (isset($_POST['toggle_active'])) {
        if (!$canManage) cd_back('Only the person who added this contact, or an Admin, can change it.', false);
        $new = $vendor['is_active'] === 't' ? 'f' : 't';
        $q("UPDATE vendor_directory SET is_active = $1 WHERE vendor_id = $2", [$new, $vid]);
        cd_back('"' . $vendor['vendor_name'] . '" is now ' . ($new === 't' ? 'active' : 'inactive') . '.');
    }

    if (isset($_POST['edit_vendor'])) {
        if (!$canManage) cd_back('Only the person who added this contact, or an Admin, can edit it.', false);
        if ($field('vendor_name') === '' || $field('contact_number') === '') cd_back('Name and contact number are required.', false);
        $edited = json_encode([
            'vendor_name' => $field('vendor_name'), 'contact_person' => $field('contact_person'),
            'contact_number' => $field('contact_number'), 'department' => $field('department'), 'notes' => $field('notes'),
        ]);
        pg_query($con, 'BEGIN');
        $ok = $q("UPDATE vendor_directory SET is_edit_pending = TRUE, edited_data = $1, edited_by = $2, edit_request_date = CURRENT_TIMESTAMP WHERE vendor_id = $3", [$edited, $current_user, $vid])
            && $q("INSERT INTO vendor_edit_approvals (vendor_id, edited_data, requested_by, status) VALUES ($1, $2, $3, 'Pending')", [$vid, $edited, $current_user]);
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        cd_back($ok ? 'Change sent to an Admin for approval.' : 'Could not save the change.', (bool)$ok);
    }

    if (isset($_POST['approve_edit']) || isset($_POST['reject_edit'])) {
        if (!$is_admin) cd_back('Only an Admin can approve or reject changes.', false);
        $aid = (int)($_POST['approval_id'] ?? 0);
        $approval = pg_fetch_assoc($q("SELECT * FROM vendor_edit_approvals WHERE approval_id = $1 AND vendor_id = $2 AND status = 'Pending'", [$aid, $vid]));
        if (!$approval) cd_back('This request was already handled.', false);
        pg_query($con, 'BEGIN');
        if (isset($_POST['approve_edit'])) {
            $d = json_decode($approval['edited_data'] ?: ($vendor['edited_data'] ?? ''), true) ?: [];
            $ok = $q("UPDATE vendor_directory SET vendor_name = $1, contact_person = $2, contact_number = $3, department = $4, notes = $5,
                      is_edit_pending = FALSE, edited_data = NULL, edited_by = NULL, edit_request_date = NULL WHERE vendor_id = $6",
                [$d['vendor_name'] ?? $vendor['vendor_name'], $d['contact_person'] ?? '', $d['contact_number'] ?? $vendor['contact_number'], $d['department'] ?? '', $d['notes'] ?? '', $vid]);
            $status = 'Approved';
        } else {
            $ok = $q("UPDATE vendor_directory SET is_edit_pending = FALSE, edited_data = NULL, edited_by = NULL, edit_request_date = NULL WHERE vendor_id = $1", [$vid]);
            $status = 'Rejected';
        }
        $ok = $ok && $q("UPDATE vendor_edit_approvals SET status = $1, approved_by = $2, approval_date = CURRENT_TIMESTAMP WHERE approval_id = $3", [$status, $current_user, $aid]);
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        cd_back($ok ? "Change $status." : 'Could not update the request.', (bool)$ok);
    }
    cd_back('Nothing to do.', false);
}

// ---------- Data ----------
$filter_status = in_array($_GET['status'] ?? '', ['active', 'inactive', 'all'], true) ? $_GET['status'] : 'active';
$dept = trim((string)($_GET['dept'] ?? ''));
$counts = pg_fetch_assoc($q("SELECT COUNT(*) FILTER (WHERE is_active) AS active, COUNT(*) FILTER (WHERE NOT is_active) AS inactive, COUNT(*) AS all FROM vendor_directory"));
$where = ['TRUE'];
$params = [];
if ($filter_status === 'active') $where[] = 'vd.is_active = TRUE';
if ($filter_status === 'inactive') $where[] = 'vd.is_active = FALSE';
if ($dept !== '') { $params[] = $dept; $where[] = 'vd.department = $' . count($params); }
$vendors = pg_fetch_all($q("SELECT vd.*, rm.fullname AS added_by_name FROM vendor_directory vd
    LEFT JOIN rssimyaccount_members rm ON vd.added_by = rm.associatenumber
    WHERE " . implode(' AND ', $where) . " ORDER BY lower(vd.vendor_name)", $params)) ?: [];
$departments = array_column(pg_fetch_all($q("SELECT department, COUNT(*) AS n FROM vendor_directory WHERE COALESCE(department,'') <> '' GROUP BY department ORDER BY lower(department)")) ?: [], 'n', 'department');

$pending = $is_admin ? (pg_fetch_all($q("SELECT vea.*, rm.fullname AS requested_by_name, vd.vendor_name AS old_vendor_name,
        vd.contact_person AS old_contact_person, vd.contact_number AS old_contact_number, vd.department AS old_department, vd.notes AS old_notes
    FROM vendor_edit_approvals vea JOIN vendor_directory vd ON vea.vendor_id = vd.vendor_id
    LEFT JOIN rssimyaccount_members rm ON vea.requested_by = rm.associatenumber
    WHERE vea.status = 'Pending' ORDER BY vea.request_date DESC")) ?: []) : [];

$initials = function ($name) {
    $w = preg_split('/\s+/', trim((string)$name));
    return mb_strtoupper(mb_substr($w[0] ?? '', 0, 1) . (count($w) > 1 ? mb_substr(end($w), 0, 1) : ''));
};
$mask = fn($n) => mb_strlen((string)$n) > 6 ? mb_substr($n, 0, 3) . '••••' . mb_substr($n, -3) : '••••';
$waNum = function ($n) {
    $d = preg_replace('/\D/', '', (string)$n);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return strlen($d) === 10 ? '91' . $d : $d;
};
$fieldLabels = ['vendor_name' => 'Name', 'contact_person' => 'Contact person', 'contact_number' => 'Number', 'department' => 'Department', 'notes' => 'Notes'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .cd, .cd-modal { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .cd-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .cd-bar { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
        .cd-seg { display: inline-flex; background: #fff; border-radius: 10px; padding: 3px; box-shadow: 0 1px 2px rgba(15, 23, 42, .06); }
        .cd-seg a { padding: 6px 14px; border-radius: 8px; font-size: 13px; font-weight: 600; color: #5f6368; text-decoration: none; }
        .cd-seg a.on { background: #e8f0fe; color: #1a56c4; }
        .cd-seg a .n { color: #9aa0a6; font-weight: 500; margin-left: 3px; }
        .cd-btn { border: 0; border-radius: 9px; padding: 7px 14px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; cursor: pointer; }
        .cd-btn.soft { background: var(--soft); color: #374151; }
        .cd-btn.soft:hover { background: #eceff4; }
        .cd-btn.blue { background: var(--blue); color: #fff; }
        .cd-btn.blue:hover { background: #1557b0; color: #fff; }
        .cd-btn.sm { padding: 4px 10px; font-size: 12px; }
        .cd-icon { width: 32px; height: 32px; border-radius: 8px; border: 0; background: var(--soft); color: #5f6368; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .cd-icon:hover { background: #e8f0fe; color: var(--blue); }
        .cd-chip { display: inline-flex; align-items: center; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 1px 9px; white-space: nowrap; background: #f1f3f4; color: #5f6368; }
        .cd-chip.ok { background: #e6f4ea; color: #137333; }
        .cd-chip.warn { background: #fef7e0; color: #8a5a00; }
        .cd-sub { color: var(--sub); font-size: 13px; }
        .cd-av { width: 36px; height: 36px; border-radius: 50%; flex: none; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; background: #eef1f5; color: #4b5563; }
        .cd-av.sm { width: 26px; height: 26px; font-size: 11px; }
        .cd-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .cd-table th { color: var(--sub); font-weight: 600; font-size: 11.5px; text-transform: uppercase; letter-spacing: .03em; padding: 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .cd-table td { padding: 10px 8px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .cd-table tbody tr:hover { background: #fafbfd; }
        .cd-table tr.off td { color: #9aa0a6; }
        .cd-who { display: flex; gap: 10px; align-items: center; }
        .cd-who b { font-weight: 600; color: #111827; }
        .cd-who small { display: block; color: var(--sub); font-size: 12px; max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cd-num { font-variant-numeric: tabular-nums; color: #111827; text-decoration: none; }
        .cd-acts { display: flex; gap: 4px; justify-content: flex-end; }
        .cd-change { font-size: 13px; }
        .cd-change del { color: #9aa0a6; }
        .cd-change ins { text-decoration: none; color: #111827; font-weight: 600; }
        .cd-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .cd-empty i { font-size: 32px; display: block; margin-bottom: 8px; color: #c3cfe2; }
        .cd-modal .modal-content { border: 0; border-radius: 16px; }
        .cd-modal .modal-header, .cd-modal .modal-footer { border-color: var(--line); }
        .cd-modal .form-label { font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 4px; }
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

        <section class="section cd">
            <?php foreach (['success_message' => 'success', 'error_message' => 'danger'] as $k => $c): if (!empty($_SESSION[$k])): ?>
                    <div class="alert alert-<?= $c ?> alert-dismissible fade show"><?= $h($_SESSION[$k]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php unset($_SESSION[$k]); endif; endforeach; ?>

            <?php if ($pending): ?>
                <div class="cd-card">
                    <p class="fw-bold mb-2"><i class="bi bi-hourglass-split"></i> Changes waiting for your approval <span class="cd-chip warn ms-1"><?= count($pending) ?></span></p>
                    <div class="table-responsive">
                        <table class="cd-table">
                            <thead><tr><th>Contact</th><th>Requested by</th><th>Change</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($pending as $p):
                                    $new = json_decode($p['edited_data'] ?? '', true) ?: []; ?>
                                    <tr>
                                        <td><b><?= $h($p['old_vendor_name']) ?></b></td>
                                        <td><?= $h($p['requested_by_name'] ?: $p['requested_by']) ?><small class="d-block cd-sub"><?= $h(date('d M Y, H:i', strtotime($p['request_date']))) ?></small></td>
                                        <td>
                                            <?php $any = false; foreach ($fieldLabels as $k => $label):
                                                $old = (string)($p['old_' . $k] ?? '');
                                                $nv = (string)($new[$k] ?? '');
                                                if ($old === $nv) continue; $any = true; ?>
                                                <div class="cd-change"><span class="cd-sub"><?= $label ?>:</span> <del><?= $h($old) ?: '—' ?></del> → <ins><?= $h($nv) ?: '—' ?></ins></div>
                                            <?php endforeach; if (!$any): ?><span class="cd-sub">No visible change</span><?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="cd-acts">
                                                <form method="POST"><input type="hidden" name="vendor_id" value="<?= (int)$p['vendor_id'] ?>"><input type="hidden" name="approval_id" value="<?= (int)$p['approval_id'] ?>">
                                                    <button name="approve_edit" class="cd-btn blue sm"><i class="bi bi-check2"></i> Approve</button></form>
                                                <form method="POST"><input type="hidden" name="vendor_id" value="<?= (int)$p['vendor_id'] ?>"><input type="hidden" name="approval_id" value="<?= (int)$p['approval_id'] ?>">
                                                    <button name="reject_edit" class="cd-btn soft sm">Reject</button></form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <div class="cd-bar">
                <div class="d-flex gap-2 flex-wrap align-items-center">
                    <nav class="cd-seg">
                        <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'all' => 'All'] as $k => $label): ?>
                            <a href="?<?= $h(http_build_query(array_filter(['status' => $k, 'dept' => $dept]))) ?>" class="<?= $filter_status === $k ? 'on' : '' ?>"><?= $label ?><span class="n"><?= (int)$counts[$k] ?></span></a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if ($departments): ?>
                        <select class="form-select form-select-sm" style="width:auto" onchange="location.href='?'+new URLSearchParams({status:'<?= $h($filter_status) ?>', dept:this.value}).toString()">
                            <option value="">All departments</option>
                            <?php foreach ($departments as $d => $n): ?><option value="<?= $h($d) ?>" <?= $dept === $d ? 'selected' : '' ?>><?= $h($d) ?> (<?= (int)$n ?>)</option><?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <div class="d-flex gap-2">
                    <input type="search" id="searchInput" class="form-control form-control-sm" style="width:260px" placeholder="Search name, person, department…">
                    <button class="cd-btn blue" data-bs-toggle="modal" data-bs-target="#addVendorModal"><i class="bi bi-plus-lg"></i> Add contact</button>
                </div>
            </div>

            <div class="cd-card">
                <?php if (!$vendors): ?>
                    <div class="cd-empty"><i class="bi bi-journal-x"></i>No <?= $filter_status === 'all' ? '' : $filter_status . ' ' ?>contacts<?= $dept !== '' ? ' in ' . $h($dept) : '' ?>.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="cd-table" id="vendorTable">
                            <thead><tr><th>Name</th><th>Contact person</th><th>Number</th><th>Department</th><th>Added by</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($vendors as $v):
                                    $own = $v['added_by'] === $current_user;
                                    $canSee = $is_admin || $is_centreIncharge || $own;
                                    $canManage = $is_admin || $own;
                                    $active = $v['is_active'] === 't';
                                    $pendingEdit = $v['is_edit_pending'] === 't'; ?>
                                    <tr class="<?= $active ? '' : 'off' ?>">
                                        <td><div class="cd-who"><span class="cd-av"><?= $h($initials($v['vendor_name'])) ?></span>
                                                <div><b><?= $h($v['vendor_name']) ?></b><?php if (!empty($v['notes'])): ?><small title="<?= $h($v['notes']) ?>"><?= $h($v['notes']) ?></small><?php endif; ?></div></div></td>
                                        <td><?= $h($v['contact_person']) ?: '<span class="cd-sub">—</span>' ?></td>
                                        <td style="white-space:nowrap">
                                            <?php if ($canSee): ?>
                                                <a class="cd-num" href="tel:<?= $h($v['contact_number']) ?>"><?= $h($v['contact_number']) ?></a>
                                            <?php else: ?>
                                                <span class="cd-num cd-sub" title="Ask an Admin or Centre In-charge for the full number"><?= $h($mask($v['contact_number'])) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $h($v['department']) ?: '<span class="cd-sub">—</span>' ?></td>
                                        <td><div class="cd-who"><span class="cd-av sm"><?= $h($initials($v['added_by_name'])) ?></span><span class="cd-sub"><?= $h($v['added_by_name'] ?: $v['added_by']) ?></span></div></td>
                                        <td style="white-space:nowrap">
                                            <span class="cd-chip <?= $active ? 'ok' : '' ?>"><?= $active ? 'Active' : 'Inactive' ?></span>
                                            <?php if ($pendingEdit): ?><span class="cd-chip warn" title="A change is waiting for Admin approval">Change pending</span><?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="cd-acts">
                                                <?php if ($canSee): ?>
                                                    <a class="cd-icon" href="tel:<?= $h($v['contact_number']) ?>" title="Call"><i class="bi bi-telephone"></i></a>
                                                    <a class="cd-icon" href="https://wa.me/<?= $h($waNum($v['contact_number'])) ?>" target="_blank" rel="noopener" title="WhatsApp"><i class="bi bi-whatsapp"></i></a>
                                                <?php endif; ?>
                                                <?php if ($canManage): ?>
                                                    <button class="cd-icon edit-vendor" title="Edit"
                                                        data-vendor-id="<?= (int)$v['vendor_id'] ?>" data-vendor-name="<?= $h($v['vendor_name']) ?>"
                                                        data-contact-person="<?= $h($v['contact_person']) ?>" data-contact-number="<?= $h($v['contact_number']) ?>"
                                                        data-department="<?= $h($v['department']) ?>" data-notes="<?= $h($v['notes']) ?>"><i class="bi bi-pencil"></i></button>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('<?= $active ? 'Make this contact inactive?' : 'Make this contact active again?' ?>')">
                                                        <input type="hidden" name="vendor_id" value="<?= (int)$v['vendor_id'] ?>">
                                                        <button name="toggle_active" class="cd-icon" title="<?= $active ? 'Make inactive' : 'Make active' ?>"><i class="bi <?= $active ? 'bi-eye-slash' : 'bi-eye' ?>"></i></button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="cd-empty d-none" id="noMatch"><i class="bi bi-search"></i>No contact matches your search.</div>
                    <div class="cd-sub mt-2"><?= count($vendors) ?> contact<?= count($vendors) === 1 ? '' : 's' ?> · Full numbers are shown to Admins, Centre In-charges and the person who added the contact. Edits are approved by an Admin.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <?php foreach (['add' => ['addVendorModal', 'Add contact', 'add_vendor', 'Save contact', ''], 'edit' => ['editVendorModal', 'Edit contact', 'edit_vendor', 'Send for approval', 'edit_']] as [$id, $title, $btn, $btnText, $px]): ?>
        <div class="modal fade cd-modal" id="<?= $id ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form method="POST" class="modal-content">
                    <div class="modal-header"><h5 class="modal-title"><?= $title ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <?php if ($px): ?><input type="hidden" name="vendor_id" id="edit_vendor_id"><?php endif; ?>
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label" for="<?= $px ?>vendor_name">Name *</label><input class="form-control" id="<?= $px ?>vendor_name" name="vendor_name" required maxlength="150" placeholder="e.g. Sharma Electricals"></div>
                            <div class="col-md-6"><label class="form-label" for="<?= $px ?>contact_person">Contact person</label><input class="form-control" id="<?= $px ?>contact_person" name="contact_person" maxlength="100"></div>
                            <div class="col-md-6"><label class="form-label" for="<?= $px ?>contact_number">Number *</label><input class="form-control" id="<?= $px ?>contact_number" name="contact_number" required maxlength="20" inputmode="tel" pattern="[0-9+\-\s()]{6,20}" title="Digits only, e.g. 9876543210"></div>
                            <div class="col-12"><label class="form-label" for="<?= $px ?>department">Department</label><input class="form-control" id="<?= $px ?>department" name="department" maxlength="100" list="deptList" placeholder="e.g. Maintenance"></div>
                            <div class="col-12"><label class="form-label" for="<?= $px ?>notes">Notes</label><textarea class="form-control" id="<?= $px ?>notes" name="notes" rows="2" placeholder="What they supply, timings…"></textarea></div>
                        </div>
                        <?php if ($px): ?><div class="cd-sub mt-3"><i class="bi bi-info-circle"></i> Changes go live after an Admin approves them.</div><?php endif; ?>
                    </div>
                    <div class="modal-footer"><button type="button" class="cd-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" name="<?= $btn ?>" class="cd-btn blue"><i class="bi bi-check2"></i> <?= $btnText ?></button></div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
    <datalist id="deptList"><?php foreach (array_keys($departments) as $d) echo '<option value="' . $h($d) . '">'; ?></datalist>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        document.querySelectorAll('.edit-vendor').forEach(btn => btn.addEventListener('click', function() {
            const d = this.dataset;
            ['vendor_id', 'vendor_name', 'contact_person', 'contact_number', 'department', 'notes'].forEach(k => {
                const camel = k.replace(/_(\w)/g, (m, c) => c.toUpperCase());
                document.getElementById('edit_' + k).value = d[camel] || '';
            });
            new bootstrap.Modal('#editVendorModal').show();
        }));
        const search = document.getElementById('searchInput');
        search.addEventListener('input', function() {
            const t = this.value.toLowerCase().trim();
            let shown = 0;
            document.querySelectorAll('#vendorTable tbody tr').forEach(r => {
                const ok = !t || r.textContent.toLowerCase().includes(t);
                r.style.display = ok ? '' : 'none';
                if (ok) shown++;
            });
            const nm = document.getElementById('noMatch');
            if (nm) nm.classList.toggle('d-none', shown > 0);
        });
    </script>
</body>

</html>
