<?php
/**
 * Assistant Settings (Admin): who can see and use the Portal Assistant, plus recent usage.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$isAdmin = ($role ?? '') === 'Admin' && ($filterstatus ?? '') === 'Active';
if (!$isAdmin) {
    echo '<script>alert("Only Admins can change the assistant settings."); window.location.href = "home.php";</script>';
    exit;
}

require_once __DIR__ . '/chatbot_access.php';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if (empty($_SESSION['rcb_csrf'])) $_SESSION['rcb_csrf'] = bin2hex(random_bytes(16));
$flash = null;

// Roles that exist, with how many active associates have each
$roles = [];
$r = pg_query($con, "SELECT r.role_name, COUNT(m.associatenumber) FILTER (WHERE m.filterstatus = 'Active') AS active
    FROM roles r LEFT JOIN rssimyaccount_members m ON m.role = r.role_name GROUP BY r.role_name ORDER BY r.role_name");
if ($r) while ($row = pg_fetch_assoc($r)) $roles[$row['role_name']] = (int)$row['active'];

$tableOk = (bool)@pg_query($con, "SELECT 1 FROM chatbot_settings LIMIT 1");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['rcb_csrf'], $_POST['csrf'] ?? '')) {
        $flash = ['danger', 'Your session changed. Please try again.'];
    } elseif (!$tableOk) {
        $flash = ['danger', 'The chatbot_settings table is missing. Please run migrations/chatbot_log.sql first.'];
    } else {
        $mode = in_array($_POST['mode'] ?? '', ['off', 'admin', 'roles', 'all'], true) ? $_POST['mode'] : 'admin';
        $picked = array_values(array_intersect((array)($_POST['roles'] ?? []), array_keys($roles)));
        if ($mode === 'roles' && !$picked) {
            $flash = ['warning', 'Please tick at least one role, or choose another option.'];
        } else {
            pg_query($con, 'BEGIN');
            $ok = rcb_save_setting('mode', $mode, $associatenumber)
                && rcb_save_setting('roles', json_encode($picked), $associatenumber)
                && rcb_save_setting('inactive', !empty($_POST['inactive']) ? '1' : '0', $associatenumber);
            pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
            $flash = $ok ? ['success', 'Saved. The change applies straight away (people may need to refresh their page).'] : ['danger', 'Could not save the settings.'];
        }
    }
}

$s = rcb_settings(true);
$updatedBy = null;
if ($s['updated_by']) {
    $ur = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber=$1", [$s['updated_by']]);
    $urow = $ur ? pg_fetch_assoc($ur) : null;
    $updatedBy = ($urow['fullname'] ?? '') ?: $s['updated_by'];
}

// Who would see it right now
$reach = 0;
$rr = pg_query($con, "SELECT role, filterstatus FROM rssimyaccount_members WHERE filterstatus IS NOT NULL");
$totalActive = 0;
if ($rr) while ($m = pg_fetch_assoc($rr)) {
    if ($m['filterstatus'] === 'Active') $totalActive++;
    if (rcb_assistant_enabled($m['role'], $m['filterstatus'])) $reach++;
}

// Usage (last 7 days) + recent questions
$usage = null;
$recent = [];
$u = @pg_query($con, "SELECT COUNT(*) FILTER (WHERE status IN ('ok','error')) AS questions, COUNT(DISTINCT associatenumber) AS people,
        COUNT(*) FILTER (WHERE status = 'error') AS errors, COUNT(*) FILTER (WHERE status = 'action_done') AS submitted
    FROM chatbot_log WHERE created_at > NOW() - INTERVAL '7 days'");
if ($u) $usage = pg_fetch_assoc($u);
$rq = @pg_query($con, "SELECT l.created_at, l.associatenumber, m.fullname, l.question, l.status, l.tools_used, l.answer
    FROM chatbot_log l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.associatenumber ORDER BY l.id DESC LIMIT 30");
if ($rq) $recent = pg_fetch_all($rq) ?: [];
$statusBadge = ['ok' => 'success', 'error' => 'danger', 'rate_limited' => 'warning', 'action_done' => 'primary', 'action_cancelled' => 'secondary', 'action_failed' => 'danger'];
$statusLabel = ['ok' => 'Answered', 'error' => 'Error', 'rate_limited' => 'Rate limited', 'action_done' => 'Submitted', 'action_cancelled' => 'Cancelled', 'action_failed' => 'Not submitted'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .rcbs-opt { border: 1px solid #e3e6ea; border-radius: 10px; padding: .8rem 1rem; margin-bottom: .6rem; cursor: pointer; display: flex; gap: .75rem; align-items: flex-start; transition: border-color .15s, background .15s; }
        .rcbs-opt:hover { border-color: #b9c3f5; }
        .rcbs-opt.active { border-color: #4154f1; background: #f5f7ff; }
        .rcbs-opt input { margin-top: .25rem; }
        .rcbs-opt .t { font-weight: 600; color: #012970; }
        .rcbs-opt .d { font-size: .85rem; color: #6c757d; }
        .rcbs-roles { margin: .4rem 0 0 1.9rem; display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: .35rem .75rem; }
        .rcbs-stat { border: 1px solid #e3e6ea; border-radius: 10px; padding: .7rem 1rem; }
        .rcbs-stat .n { font-size: 1.5rem; font-weight: 700; color: #012970; line-height: 1.2; }
        .rcbs-stat .l { font-size: .8rem; color: #6c757d; }
        .rcbs-q { max-width: 420px; white-space: pre-wrap; word-break: break-word; }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Portal Assistant</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item">Work</li><li class="breadcrumb-item active">Portal Assistant</li></ol></nav>
        </div>

        <section class="section">
            <div class="row">
                <div class="col-lg-7">
                    <div class="card">
                        <div class="card-body pt-3">
                            <h5 class="card-title pb-1">Who can use the assistant</h5>
                            <?php if ($flash): ?>
                                <div class="alert alert-<?= $h($flash[0]) ?> py-2"><?= $h($flash[1]) ?></div>
                            <?php endif; ?>
                            <?php if (!$tableOk): ?>
                                <div class="alert alert-warning py-2">Run <code>migrations/chatbot_log.sql</code> once to create the settings table. Until then the value in <code>chatbot_config.php</code> is used (currently: <?= $h($s['mode'] === 'all' ? 'everyone' : 'Admins only') ?>).</div>
                            <?php endif; ?>

                            <form method="post" id="rcbsForm">
                                <input type="hidden" name="csrf" value="<?= $h($_SESSION['rcb_csrf']) ?>">
                                <?php
                                $opts = [
                                    'off'   => ['Off', 'Nobody sees the chat button, including Admins. Use this to pause it.'],
                                    'admin' => ['Admins only', 'Only users with the Admin role (useful while testing).'],
                                    'roles' => ['Selected roles', 'Admins plus the roles you tick below.'],
                                    'all'   => ['Everyone', 'Every logged-in user.'],
                                ];
                                foreach ($opts as $val => [$title, $desc]): ?>
                                    <label class="rcbs-opt <?= $s['mode'] === $val ? 'active' : '' ?>">
                                        <input class="form-check-input" type="radio" name="mode" value="<?= $val ?>" <?= $s['mode'] === $val ? 'checked' : '' ?>>
                                        <span class="flex-grow-1">
                                            <span class="t d-block"><?= $h($title) ?></span>
                                            <span class="d d-block"><?= $h($desc) ?></span>
                                            <?php if ($val === 'roles'): ?>
                                                <span class="rcbs-roles" id="rcbsRoles">
                                                    <?php foreach ($roles as $rn => $cnt): if ($rn === 'Admin') continue; ?>
                                                        <span class="form-check m-0">
                                                            <input class="form-check-input" type="checkbox" name="roles[]" value="<?= $h($rn) ?>" id="r_<?= md5($rn) ?>" <?= in_array($rn, $s['roles'], true) ? 'checked' : '' ?>>
                                                            <span class="form-check-label" style="cursor:pointer" onclick="document.getElementById('r_<?= md5($rn) ?>').click()"><?= $h($rn) ?> <span class="text-muted small">(<?= $cnt ?> active)</span></span>
                                                        </span>
                                                    <?php endforeach; ?>
                                                    <?php if (count($roles) <= 1): ?><span class="text-muted small">No other roles found.</span><?php endif; ?>
                                                </span>
                                            <?php endif; ?>
                                        </span>
                                    </label>
                                <?php endforeach; ?>

                                <div class="form-check form-switch mt-3">
                                    <input class="form-check-input" type="checkbox" role="switch" name="inactive" id="rcbsInactive" value="1" <?= $s['inactive'] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="rcbsInactive">Also allow <strong>Inactive</strong> accounts (they only get answers for the few pages Inactive users can open)</label>
                                </div>

                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
                                    <span class="small text-muted">
                                        Available now to <strong><?= $reach ?></strong> account(s) (<?= $totalActive ?> active associates in total).
                                        <?php if ($updatedBy): ?><br>Last changed by <?= $h($updatedBy) ?> on <?= $h(date('j M Y, g:i A', strtotime($s['updated_on']))) ?>.<?php endif; ?>
                                    </span>
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
                                </div>
                            </form>
                            <p class="small text-muted mt-3 mb-0">Whoever can use it only gets answers and actions for the pages their role can already open (Access Panel rules). Anything else is refused with a "contact the administration" message.</p>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="card">
                        <div class="card-body pt-3">
                            <h5 class="card-title pb-1">Last 7 days</h5>
                            <?php if ($usage): ?>
                                <div class="row g-2">
                                    <div class="col-6"><div class="rcbs-stat"><div class="n"><?= (int)$usage['questions'] ?></div><div class="l">Questions</div></div></div>
                                    <div class="col-6"><div class="rcbs-stat"><div class="n"><?= (int)$usage['people'] ?></div><div class="l">People</div></div></div>
                                    <div class="col-6"><div class="rcbs-stat"><div class="n"><?= (int)$usage['submitted'] ?></div><div class="l">Requests submitted</div></div></div>
                                    <div class="col-6"><div class="rcbs-stat"><div class="n <?= (int)$usage['errors'] ? 'text-danger' : '' ?>"><?= (int)$usage['errors'] ?></div><div class="l">Errors</div></div></div>
                                </div>
                            <?php else: ?>
                                <p class="text-muted small mb-0">No usage data yet (the chatbot_log table may be missing).</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-body pt-3">
                    <h5 class="card-title pb-1">Recent questions</h5>
                    <?php if (!$recent): ?>
                        <p class="text-muted small">Nothing yet.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle small">
                                <thead><tr><th>When</th><th>Who</th><th>Question</th><th>Result</th><th>Lookups used</th></tr></thead>
                                <tbody>
                                    <?php foreach ($recent as $q): ?>
                                        <tr>
                                            <td class="text-nowrap"><?= $h(date('j M, g:i A', strtotime($q['created_at']))) ?></td>
                                            <td><?= $h($q['fullname'] ?: $q['associatenumber']) ?><div class="text-muted"><?= $h($q['associatenumber']) ?></div></td>
                                            <td class="rcbs-q"><?= $h(mb_strimwidth($q['question'], 0, 300, '...')) ?></td>
                                            <td><span class="badge bg-<?= $statusBadge[$q['status']] ?? 'secondary' ?>"><?= $h($statusLabel[$q['status']] ?? $q['status']) ?></span>
                                                <?php if (in_array($q['status'], ['error', 'action_failed'], true) && $q['answer']): ?><div class="text-danger mt-1" style="max-width:260px"><?= $h(mb_strimwidth($q['answer'], 0, 200, '...')) ?></div><?php endif; ?>
                                            </td>
                                            <td class="text-muted"><?= $h(str_replace(',', ', ', (string)$q['tools_used'])) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const form = document.getElementById('rcbsForm');
            const sync = () => {
                const mode = form.querySelector('input[name="mode"]:checked')?.value;
                form.querySelectorAll('.rcbs-opt').forEach(o => o.classList.toggle('active', o.querySelector('input[name="mode"]').checked));
                document.getElementById('rcbsRoles').style.opacity = mode === 'roles' ? '1' : '.55';
            };
            form.addEventListener('change', sync);
            document.querySelectorAll('#rcbsRoles input').forEach(c => c.addEventListener('click', () => { form.querySelector('input[value="roles"]').checked = true; sync(); }));
            sync();
            form.addEventListener('submit', e => {
                const mode = form.querySelector('input[name="mode"]:checked')?.value;
                if (mode === 'off' && !confirm('Turn the assistant off for everyone, including Admins?')) e.preventDefault();
            });
        })();
    </script>
</body>

</html>
