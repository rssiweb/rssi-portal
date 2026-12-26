<?php
/**
 * Student portal access (Admin): which student-portal pages are on, and who may open each one
 * (status, class, category, branch, fee dues, allow/block lists). Also: who may create password reset links
 * for students, and a "check a student" tool. Rules: app/util/student_portal.php. Table: migrations/student_portal_access.sql.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();   // page access (Access Panel): Admin by default
require_once __DIR__ . "/../../util/student_portal.php";

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$ready = sp_table_ready($con) && srl_ready($con);
$me = (string)$associatenumber;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $flash = ['danger', 'Something went wrong. Please try again.'];
    if ($filterstatus !== 'Active') {
        $flash = ['danger', 'Only active members can change these settings.'];
    } elseif (!$ready) {
        $flash = ['danger', 'Please run migrations/student_portal_access.sql first.'];
    } elseif ($act === 'save_rule') {
        $key = (string)($_POST['page_key'] ?? '');
        $flash = sp_save_rule($con, $key, $_POST, $me) ? ['success', 'Saved: ' . (SP_PAGES[$key][0] ?? $key) . '.'] : ['danger', 'Could not save.'];
    } elseif ($act === 'reset_rule') {
        $key = (string)($_POST['page_key'] ?? '');
        pg_query_params($con, "DELETE FROM student_portal_access WHERE page_key = $1", [$key]);
        $flash = ['success', (SP_PAGES[$key][0] ?? $key) . ' is back to its default setting.'];
    } elseif ($act === 'add_staff') {
        // one or more associate numbers from the search box
        $added = [];
        foreach (array_unique(array_map(fn($v) => trim((string)$v), (array)($_POST['associatenumber'] ?? []))) as $who) {
            if ($who === '') continue;
            $r = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1 AND filterstatus = 'Active'", [$who]);
            $row = $r ? pg_fetch_assoc($r) : null;
            if (!$row) continue;
            pg_query_params($con, "INSERT INTO student_reset_link_staff (associatenumber, added_by) VALUES ($1, $2) ON CONFLICT (associatenumber) DO NOTHING", [$who, $me]);
            $added[] = $row['fullname'];
        }
        $flash = $added ? ['success', implode(', ', $added) . (count($added) === 1 ? ' can' : ' can each') . ' now create password reset links.']
            : ['danger', 'Please choose active associates from the list.'];
    } elseif ($act === 'remove_staff') {
        pg_query_params($con, "DELETE FROM student_reset_link_staff WHERE associatenumber = $1", [(string)($_POST['associatenumber'] ?? '')]);
        $flash = ['success', 'Removed. They can no longer create links.'];
    }
    $_SESSION['spa_flash'] = $flash;
    header('Location: student_portal_access.php' . (!empty($_POST['tab']) ? '#' . preg_replace('/\W/', '', $_POST['tab']) : ''));
    exit;
}
$flash = $_SESSION['spa_flash'] ?? null;
unset($_SESSION['spa_flash']);

$rules = sp_rules($con);
$choices = sp_choices($con);
$staff = srl_staff($con);
$staffIds = array_column($staff, 'associatenumber');

// Check one student
$check = null;
$checkId = strtoupper(trim((string)($_GET['check'] ?? '')));
if ($checkId !== '') {
    $st = sp_load_student($con, $checkId);
    if ($st) {
        $ctx = sp_context($con, $st);
        $res = [];
        foreach (SP_PAGES as $k => $p) $res[$k] = sp_check($con, $st, $ctx, $k, $rules);
        $fees = sp_fees($con, $st, true);
        $check = ['student' => $st, 'ctx' => $ctx, 'res' => $res, 'due' => $fees['due_amount'] ?? null];
    } else {
        $check = ['missing' => true];
    }
}
$recent = $ready ? (pg_fetch_all(pg_query($con, "SELECT l.*, s.studentname, m.fullname AS by_name FROM student_reset_links l
        LEFT JOIN rssimyprofile_student s ON s.student_id = l.student_id LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.created_by
        ORDER BY l.created_on DESC LIMIT 8")) ?: []) : [];

/** One line saying who can open a page. */
$who = function (array $r) use ($choices) {
    if (!$r['enabled']) return 'Switched off';
    $parts = [];
    $parts[] = $r['statuses'] ? implode(' / ', $r['statuses']) . ' students' : 'All students';
    if ($r['classes']) $parts[] = 'class ' . implode(', ', $r['classes']);
    if ($r['categories']) $parts[] = 'category ' . implode(', ', $r['categories']);
    if ($r['branches']) $parts[] = implode(', ', array_map(fn($b) => $choices['branches'][$b] ?? $b, $r['branches']));
    if ($r['fee_rule'] === 'clear') $parts[] = 'with no fee due';
    $s = implode(' · ', $parts);
    if ($r['allow_ids']) $s .= ' · +' . count($r['allow_ids']) . ' allowed by ID';
    if ($r['block_ids']) $s .= ' · ' . count($r['block_ids']) . ' blocked';
    return $s;
};
$linkState = function (array $l) {
    if ($l['used_on']) return ['ok', 'Used ' . date('d M, g:i A', strtotime($l['used_on']))];
    if ($l['revoked_on']) return ['', 'Cancelled'];
    if (strtotime($l['expires_at']) < time()) return ['', 'Expired'];
    return ['info', 'Waiting · until ' . date('d M, g:i A', strtotime($l['expires_at']))];
};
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <style>
        .spa-tbl td { vertical-align: middle; }
        .spa-pg { display: flex; gap: 10px; align-items: center; }
        .spa-pg i { width: 34px; height: 34px; border-radius: 10px; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .spa-pg small { display: block; color: var(--rm-sub); }
        .spa-who { font-size: .88rem; }
        .spa-chk { display: flex; flex-wrap: wrap; gap: 6px; }
        .spa-chk label { border: 1px solid var(--rm-line); border-radius: 20px; padding: 3px 10px; font-size: .84rem; cursor: pointer; user-select: none; margin: 0; }
        .spa-chk input { display: none; }
        .spa-chk input:checked + span { color: var(--rm-brand); font-weight: 600; }
        .spa-chk label:has(input:checked) { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .spa-chk .scroll { max-height: 150px; overflow-y: auto; display: flex; flex-wrap: wrap; gap: 6px; }
        .spa-res li { display: flex; justify-content: space-between; gap: 10px; padding: 7px 0; border-top: 1px solid var(--rm-line); font-size: .9rem; }
        .spa-res li:first-child { border-top: 0; }
        #links .select2-selection__choice { background: var(--rm-brand-soft) !important; border-color: #cfdcf8 !important; color: #1d4ab0 !important; }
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
            <?php if (!$ready): ?>
                <div class="alert alert-warning">The settings table is missing. Run <code>migrations/student_portal_access.sql</code> once; until then every page uses its default.</div>
            <?php endif; ?>

            <div class="row">
                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Student portal pages <span>· who can open each page</span></h5>
                            <p class="small text-muted">A student can open a page when it is on, they are not blocked, and they match every filter that is set (or their ID is on the allow list). Home and My profile are always open. Students sign in with their Student ID and password only.</p>
                            <div class="table-responsive">
                                <table class="table spa-tbl mb-0">
                                    <tbody>
                                        <?php foreach (SP_PAGES as $k => $p): $r = $rules[$k]; ?>
                                            <tr>
                                                <td>
                                                    <div class="spa-pg"><i class="bi <?php echo $h($p[2]); ?>"></i>
                                                        <div><b><?php echo $h($p[0]); ?></b><small><?php echo $h($p[3]); ?></small></div>
                                                    </div>
                                                </td>
                                                <td class="spa-who">
                                                    <?php if (!$p[5]): ?>
                                                        <span class="rm-pill ok">Always open</span>
                                                    <?php else: ?>
                                                        <span class="rm-pill <?php echo $r['enabled'] ? 'ok' : 'bad'; ?>"><?php echo $r['enabled'] ? 'On' : 'Off'; ?></span>
                                                        <?php echo $h($who($r)); ?>
                                                        <?php if ($r['saved'] && $r['updated_on']): ?><div class="small text-muted">Changed <?php echo $h(date('d M Y', strtotime($r['updated_on']))); ?> by <?php echo $h($r['updated_by']); ?></div><?php else: ?><div class="small text-muted">Default</div><?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end">
                                                    <?php if ($p[5]): ?><button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#edit-<?php echo $k; ?>" <?php echo $ready ? '' : 'disabled'; ?>><i class="bi bi-pencil"></i> Edit</button><?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="card" id="links">
                        <div class="card-body">
                            <h5 class="card-title">Password reset links <span>· for students without email</span></h5>
                            <p class="small text-muted">Choose the associates who may create a one-time link for a student to set a new password (sent on WhatsApp, SMS or any other way). Active admins can always create links. Every link is recorded with who created it.</p>
                            <form method="post" class="row g-2 mb-3" autocomplete="off">
                                <input type="hidden" name="action" value="add_staff"><input type="hidden" name="tab" value="links">
                                <div class="col-md-8">
                                    <select class="form-select" name="associatenumber[]" id="staffPick" multiple data-placeholder="Search by name or associate number" data-taken="<?php echo $h(implode(',', $staffIds)); ?>" <?php echo $ready ? '' : 'disabled'; ?>></select>
                                </div>
                                <div class="col-md-4"><button class="btn btn-primary w-100" <?php echo $ready ? '' : 'disabled'; ?>><i class="bi bi-person-plus"></i> Allow</button></div>
                            </form>
                            <?php if (!$staff): ?>
                                <div class="rm-empty small">No associates chosen yet. Only admins can create links.</div>
                            <?php else: ?>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($staff as $st): ?>
                                        <li class="d-flex align-items-center gap-2 py-2 border-top">
                                            <div class="flex-grow-1"><b><?php echo $h($st['fullname'] ?: $st['associatenumber']); ?></b> <span class="text-muted small">(<?php echo $h($st['associatenumber']); ?>)<?php echo $st['position'] ? ' · ' . $h($st['position']) : ''; ?></span>
                                                <?php if ($st['filterstatus'] !== 'Active'): ?><span class="rm-pill warn">Not active, cannot create links</span><?php endif; ?>
                                                <div class="small text-muted">Added <?php echo $h(date('d M Y', strtotime($st['added_on']))); ?> by <?php echo $h($st['added_by_name'] ?: $st['added_by']); ?></div>
                                            </div>
                                            <form method="post" onsubmit="return confirm('Remove <?php echo $h(addslashes((string)($st['fullname'] ?: $st['associatenumber']))); ?>?')">
                                                <input type="hidden" name="action" value="remove_staff"><input type="hidden" name="tab" value="links">
                                                <input type="hidden" name="associatenumber" value="<?php echo $h($st['associatenumber']); ?>">
                                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i> Remove</button>
                                            </form>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <div class="d-flex justify-content-between align-items-center mt-3">
                                <b class="small">Latest links</b>
                                <a class="btn btn-sm btn-outline-primary" href="student_password_links.php"><i class="bi bi-link-45deg"></i> Create a link / full record</a>
                            </div>
                            <?php if ($recent): ?>
                                <div class="table-responsive mt-2">
                                    <table class="table table-sm mb-0">
                                        <thead><tr><th>Student</th><th>Created by</th><th>When</th><th>Status</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($recent as $l): [$tone, $txt] = $linkState($l); ?>
                                                <tr><td><?php echo $h($l['studentname'] ?: '') . ' <span class="text-muted small">' . $h($l['student_id']) . '</span>'; ?></td><td><?php echo $l['created_by'] === SRL_SELF ? 'Student, by email' : $h($l['by_name'] ?: $l['created_by']); ?></td><td><?php echo $h(date('d M, g:i A', strtotime($l['created_on']))); ?></td><td><span class="rm-pill <?php echo $tone; ?>"><?php echo $h($txt); ?></span></td></tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?><div class="rm-empty small mt-2">No links created yet.</div><?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-xl-4">
                    <div class="card" id="check">
                        <div class="card-body">
                            <h5 class="card-title">Check a student</h5>
                            <form class="d-flex gap-2 mb-3" method="get" action="student_portal_access.php#check">
                                <input class="form-control" name="check" value="<?php echo $h($checkId); ?>" placeholder="Student ID" required>
                                <button class="btn btn-outline-primary"><i class="bi bi-search"></i></button>
                            </form>
                            <?php if ($check && !empty($check['missing'])): ?>
                                <div class="rm-empty small">No student with ID <?php echo $h($checkId); ?>.</div>
                            <?php elseif ($check): $c = $check['ctx']; ?>
                                <div class="mb-2"><b><?php echo $h($check['student']['studentname']); ?></b>
                                    <div class="small text-muted"><?php echo $h(implode(' · ', array_filter([$c['status'], $c['class'], $c['category'], $c['branch_name']]))); ?></div>
                                    <div class="small text-muted">Fee due: <?php echo $check['due'] === null ? 'no fee plan' : '₹' . number_format(max(0, (float)$check['due'])); ?><?php echo $c['has_plan'] ? '' : ' · no current plan (profile values used)'; ?></div>
                                </div>
                                <ul class="list-unstyled spa-res mb-0">
                                    <?php foreach ($check['res'] as $k => [$ok, $why]): ?>
                                        <li><span><?php echo $h(SP_PAGES[$k][0]); ?></span><span class="text-end"><?php echo $ok ? '<span class="rm-pill ok">Can open</span>' : '<span class="rm-pill bad">Blocked</span><div class="small text-muted">' . $h($why) . '</div>'; ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <div class="small text-muted">See which pages a student can open, and why not.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <?php foreach (SP_PAGES as $k => $p): if (!$p[5]) continue; $r = $rules[$k]; ?>
        <div class="modal fade" id="edit-<?php echo $k; ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <form class="modal-content" method="post">
                    <input type="hidden" name="action" value="save_rule"><input type="hidden" name="page_key" value="<?php echo $h($k); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi <?php echo $h($p[2]); ?>"></i> <?php echo $h($p[0]); ?></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" id="en-<?php echo $k; ?>" <?php echo $r['enabled'] ? 'checked' : ''; ?>>
                            <label class="form-check-label fw-semibold" for="en-<?php echo $k; ?>">Page is on</label>
                        </div>
                        <p class="small text-muted">Leave a group empty to include everyone.</p>
                        <?php foreach (['statuses' => 'Status', 'classes' => 'Class', 'categories' => 'Category', 'branches' => 'Branch'] as $f => $label): $list = $choices[$f]; ?>
                            <div class="mb-3">
                                <label class="form-label fw-semibold"><?php echo $label; ?></label>
                                <div class="spa-chk"><div class="scroll">
                                    <?php foreach ($list as $val => $text): $val = $f === 'branches' ? (string)$val : (string)$text; ?>
                                        <label><input type="checkbox" name="<?php echo $f; ?>[]" value="<?php echo $h($val); ?>" <?php echo in_array($val, $r[$f], true) ? 'checked' : ''; ?>><span><?php echo $h($text); ?></span></label>
                                    <?php endforeach; ?>
                                    <?php if (!$list): ?><span class="small text-muted">None found</span><?php endif; ?>
                                </div></div>
                            </div>
                        <?php endforeach; ?>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="fee-<?php echo $k; ?>">Fee dues</label>
                            <select class="form-select" name="fee_rule" id="fee-<?php echo $k; ?>">
                                <?php foreach (SP_FEE_RULES as $v => $t): ?><option value="<?php echo $v; ?>" <?php echo $r['fee_rule'] === $v ? 'selected' : ''; ?>><?php echo $h($t); ?></option><?php endforeach; ?>
                            </select>
                            <div class="form-text">"No fee due" uses the same numbers as Fee Collection, for the current month.</div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Always allow these IDs</label>
                                <textarea class="form-control" name="allow_ids" rows="2" placeholder="One or more student IDs"><?php echo $h(implode(', ', $r['allow_ids'])); ?></textarea>
                                <div class="form-text">They get in even if they do not match the filters (while the page is on).</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Never allow these IDs</label>
                                <textarea class="form-control" name="block_ids" rows="2" placeholder="One or more student IDs"><?php echo $h(implode(', ', $r['block_ids'])); ?></textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label fw-semibold">Message for students who cannot open it</label>
                                <input class="form-control" name="message" maxlength="300" value="<?php echo $h($r['message']); ?>" placeholder="Optional. A short reason is shown if this is empty.">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <?php if ($r['saved']): ?>
                            <button class="btn btn-link text-danger" name="action" value="reset_rule" formnovalidate onclick="return confirm('Go back to the default setting for this page?')">Back to default</button>
                        <?php else: ?><span></span><?php endif; ?>
                        <div><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button> <button class="btn btn-primary"><i class="bi bi-check2"></i> Save</button></div>
                    </div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script>
        // associates who may create reset links: search active associates by name or number; already chosen ones are left out
        (() => {
            const pick = $('#staffPick');
            if (!pick.length) return;
            const taken = new Set(String(pick.data('taken') || '').split(',').filter(Boolean));
            pick.select2({
                theme: 'bootstrap-5', width: '100%', placeholder: pick.data('placeholder'), minimumInputLength: 1,
                ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }),
                    // leave out people already allowed and people already picked in this box
                    processResults: d => { const picked = new Set(pick.val() || []);
                        return { results: (d.results || []).filter(r => !taken.has(String(r.id)) && !picked.has(String(r.id))) }; } }
            });
            // after picking a name, clear the typed text so the next search starts fresh
            pick.on('select2:select', () => { pick.next('.select2-container').find('.select2-search__field').val('').trigger('input'); pick.select2('close'); });
            pick.closest('form').on('submit', e => { if (!(pick.val() || []).length) { e.preventDefault(); pick.select2('open'); } });
        })();
    </script>
</body>

</html>
