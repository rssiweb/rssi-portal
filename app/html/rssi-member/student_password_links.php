<?php
/**
 * Student password reset links. For students without email: create a one-time link and send it on WhatsApp,
 * SMS or any other way. Open to active admins and to the associates chosen on student_portal_access.php.
 * Every link is recorded (student, created by, when, expiry, used or cancelled). The link itself is shown once.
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
require_once __DIR__ . "/../../util/student_portal.php";

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$me = (string)$associatenumber;
$isAdmin = ($role ?? '') === 'Admin' && $filterstatus === 'Active';
$allowed = srl_can_create($con, $me, $role ?? null, $filterstatus ?? null);

if ($allowed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $flash = ['danger', 'Something went wrong. Please try again.'];
    if ($act === 'create') {
        $sid = strtoupper(trim((string)($_POST['student_id'] ?? '')));
        $st = $sid !== '' ? sp_load_student($con, $sid) : null;
        if (!$st) {
            $flash = ['danger', 'No student found with ID ' . $sid . '.'];
        } elseif ($made = srl_create($con, $sid, $me)) {
            // shown once, right after this redirect; only its hash is stored
            $_SESSION['srl_new'] = ['student_id' => $sid, 'name' => $st['studentname'], 'contact' => (string)($st['contact'] ?? ''), 'link' => srl_base() . 'reset.php?t=' . $made[0], 'expires' => $made[1]];
            $flash = null;
        } else {
            $flash = ['danger', 'The link could not be created. Please try again.'];
        }
    } elseif ($act === 'cancel') {
        $id = (int)($_POST['id'] ?? 0);
        $r = pg_query_params($con, "UPDATE student_reset_links SET revoked_on = NOW(), revoked_by = $2
                                    WHERE id = $1 AND used_on IS NULL AND revoked_on IS NULL AND expires_at > NOW() AND (created_by = $2 OR $3)",
            [$id, $me, $isAdmin ? 't' : 'f']);
        $flash = $r && pg_affected_rows($r) === 1 ? ['success', 'Link cancelled. It will no longer work.'] : ['danger', 'That link cannot be cancelled (already used, expired or not yours).'];
    }
    if ($flash) $_SESSION['srl_flash'] = $flash;
    header('Location: student_password_links.php');
    exit;
}
$flash = $_SESSION['srl_flash'] ?? null;
$new = $_SESSION['srl_new'] ?? null;
unset($_SESSION['srl_flash'], $_SESSION['srl_new']);

// search
$q = trim((string)($_GET['q'] ?? ''));
$found = [];
if ($allowed && $q !== '') {
    $r = pg_query_params($con, "SELECT student_id, studentname, class, filterstatus, contact FROM rssimyprofile_student
                                WHERE student_id ILIKE $1 OR studentname ILIKE $2 ORDER BY (student_id ILIKE $1) DESC, filterstatus, studentname LIMIT 15",
        [$q, '%' . addcslashes($q, '%_\\') . '%']);
    $found = $r ? (pg_fetch_all($r) ?: []) : [];
}
// record: admins see every link, others the links they created
$scope = $isAdmin && ($_GET['scope'] ?? 'all') === 'mine' ? 'mine' : ($isAdmin ? 'all' : 'mine');
$log = [];
if ($allowed && srl_ready($con)) {
    $r = pg_query_params($con, "SELECT l.*, s.studentname, m.fullname AS by_name, rv.fullname AS revoked_by_name
                                FROM student_reset_links l
                                LEFT JOIN rssimyprofile_student s ON s.student_id = l.student_id
                                LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.created_by
                                LEFT JOIN rssimyaccount_members rv ON rv.associatenumber = l.revoked_by
                                WHERE ($1 = 'all' OR l.created_by = $2) ORDER BY l.created_on DESC LIMIT 200", [$scope, $me]);
    $log = $r ? (pg_fetch_all($r) ?: []) : [];
}
$state = function (array $l) {
    if ($l['used_on']) return ['ok', 'Used', date('d M Y, g:i A', strtotime($l['used_on']))];
    if ($l['revoked_on']) return ['', 'Cancelled', date('d M Y, g:i A', strtotime($l['revoked_on'])) . ($l['revoked_by_name'] ? ' by ' . $l['revoked_by_name'] : '')];
    if (strtotime($l['expires_at']) < time()) return ['', 'Expired', date('d M Y, g:i A', strtotime($l['expires_at']))];
    return ['info', 'Waiting', 'until ' . date('d M Y, g:i A', strtotime($l['expires_at']))];
};
if ($new) {
    $digits = preg_replace('/\D/', '', $new['contact']);
    if (strlen($digits) === 10) $digits = '91' . $digits;
    $msg = "Hello {$new['name']}, here is your link to set your password for the RSSI student portal (Student ID: {$new['student_id']}). "
        . "It works once, until " . date('d M Y, g:i A', strtotime($new['expires'])) . ":\n{$new['link']}\n\nPlease do not share this link with anyone.";
    $wa = 'https://wa.me/' . (strlen($digits) >= 11 ? $digits : '') . '?text=' . rawurlencode($msg);
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student password links</title>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .sl-new { border: 2px solid var(--rm-ok); background: var(--rm-ok-soft); border-radius: var(--rm-radius); padding: 16px; }
        .sl-link { font-family: ui-monospace, monospace; font-size: .85rem; word-break: break-all; background: #fff; border: 1px solid var(--rm-line); border-radius: 8px; padding: 8px 10px; }
        .btn-wa { background: #25d366; border-color: #25d366; color: #fff; }
        .btn-wa:hover { background: #1ebe5b; color: #fff; }
        .sl-found li { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-top: 1px solid var(--rm-line); }
        .sl-found li:first-child { border-top: 0; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Student password links</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item active">Student password links</li></ol></nav>
        </div>
        <section class="section">
            <?php if (!srl_ready($con)): ?>
                <div class="alert alert-warning">Run <code>migrations/student_portal_access.sql</code> first.</div>
            <?php elseif (!$allowed): ?>
                <div class="card"><div class="card-body py-5 text-center"><i class="bi bi-lock" style="font-size:40px;color:var(--rm-sub)"></i>
                    <h2 class="h5 mt-3">You cannot create student password links</h2>
                    <p class="text-muted mb-0">Ask an admin to add you on the Student portal access page.</p></div></div>
            <?php else: ?>
                <?php if ($flash): ?><div class="alert alert-<?php echo $h($flash[0]); ?> alert-dismissible"><?php echo $h($flash[1]); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

                <?php if ($new): ?>
                    <div class="sl-new mb-3">
                        <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
                            <div><b><i class="bi bi-check-circle-fill text-success"></i> Link ready for <?php echo $h($new['name']); ?> (<?php echo $h($new['student_id']); ?>)</b>
                                <div class="small text-muted">Works once, until <?php echo $h(date('d M Y, g:i A', strtotime($new['expires']))); ?>. This is the only time it is shown, so send it now. Any older unused link for this student has been cancelled.</div></div>
                        </div>
                        <div class="sl-link mb-2" id="newLink"><?php echo $h($new['link']); ?></div>
                        <div class="d-flex flex-wrap gap-2">
                            <a class="btn btn-wa" href="<?php echo $h($wa); ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> Send on WhatsApp<?php echo strlen(preg_replace('/\D/', '', $new['contact'])) >= 10 ? ' to ' . $h($new['contact']) : ''; ?></a>
                            <button type="button" class="btn btn-outline-primary" id="copyMsg"><i class="bi bi-clipboard"></i> Copy message</button>
                            <button type="button" class="btn btn-outline-primary" id="copyLink"><i class="bi bi-link-45deg"></i> Copy link only</button>
                            <button type="button" class="btn btn-outline-secondary d-none" id="shareBtn"><i class="bi bi-share"></i> Share</button>
                        </div>
                        <textarea id="newMsg" class="d-none"><?php echo $h($msg); ?></textarea>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-lg-5">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">Create a link</h5>
                                <form method="get" class="d-flex gap-2 mb-2">
                                    <input class="form-control" name="q" value="<?php echo $h($q); ?>" placeholder="Student ID or name" required autofocus>
                                    <button class="btn btn-outline-primary"><i class="bi bi-search"></i></button>
                                </form>
                                <?php if ($q !== '' && !$found): ?><div class="rm-empty small">No student found.</div><?php endif; ?>
                                <ul class="list-unstyled sl-found mb-0">
                                    <?php foreach ($found as $f): ?>
                                        <li>
                                            <div class="flex-grow-1"><b><?php echo $h($f['studentname']); ?></b>
                                                <div class="small text-muted"><?php echo $h($f['student_id'] . ($f['class'] ? ' · ' . $f['class'] : '') . ' · ' . $f['filterstatus']); ?><?php echo $f['contact'] ? ' · ' . $h($f['contact']) : ''; ?></div></div>
                                            <form method="post" onsubmit="return confirm('Create a password link for <?php echo $h(addslashes((string)$f['studentname'])); ?>?')">
                                                <input type="hidden" name="action" value="create"><input type="hidden" name="student_id" value="<?php echo $h($f['student_id']); ?>">
                                                <button class="btn btn-sm btn-primary"><i class="bi bi-link-45deg"></i> Create link</button>
                                            </form>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                                <div class="small text-muted mt-3">
                                    Students with an email address on their profile can also get a link themselves ("Forgot password?" on the student sign-in page).<br><b>How it works:</b> the student opens the link and sets a new password (at least 8 characters, with letters and a number). The link works once, for <?php echo SRL_HOURS; ?> hours. Before sending, make sure the number belongs to the student or their guardian.
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-7">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <span>Record <span><?php echo $scope === 'all' ? '· all links' : '· links you created'; ?></span></span>
                                    <?php if ($isAdmin): ?>
                                        <span class="btn-group btn-group-sm"><a class="btn btn-outline-primary <?php echo $scope === 'all' ? 'active' : ''; ?>" href="?scope=all">All</a><a class="btn btn-outline-primary <?php echo $scope === 'mine' ? 'active' : ''; ?>" href="?scope=mine">Mine</a></span>
                                    <?php endif; ?>
                                </h5>
                                <?php if (!$log): ?>
                                    <div class="rm-empty small">No links yet.</div>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead><tr><th>Student</th><th>Created by</th><th>Created</th><th>Status</th><th></th></tr></thead>
                                            <tbody>
                                                <?php foreach ($log as $l): [$tone, $txt, $when] = $state($l); ?>
                                                    <tr>
                                                        <td><b><?php echo $h($l['studentname'] ?: '—'); ?></b><div class="small text-muted"><?php echo $h($l['student_id']); ?></div></td>
                                                        <td><?php if ($l['created_by'] === SRL_SELF): ?>Student, by email<div class="small text-muted">Forgot password</div><?php else: ?><?php echo $h($l['by_name'] ?: $l['created_by']); ?><div class="small text-muted"><?php echo $h($l['created_by']); ?></div><?php endif; ?></td>
                                                        <td class="small"><?php echo $h(date('d M Y, g:i A', strtotime($l['created_on']))); ?></td>
                                                        <td><span class="rm-pill <?php echo $tone; ?>"><?php echo $h($txt); ?></span><div class="small text-muted"><?php echo $h($when); ?></div></td>
                                                        <td class="text-end">
                                                            <?php if ($txt === 'Waiting' && ($isAdmin || $l['created_by'] === $me)): ?>
                                                                <form method="post" onsubmit="return confirm('Cancel this link? It will stop working.')"><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?php echo (int)$l['id']; ?>"><button class="btn btn-sm btn-outline-danger">Cancel</button></form>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const copy = (text, btn) => {
                const done = () => { const t = btn.innerHTML; btn.innerHTML = '<i class="bi bi-check2"></i> Copied'; setTimeout(() => btn.innerHTML = t, 1800); };
                if (navigator.clipboard) navigator.clipboard.writeText(text).then(done).catch(() => prompt('Copy this:', text));
                else prompt('Copy this:', text);
            };
            const msg = document.getElementById('newMsg'), link = document.getElementById('newLink');
            if (!msg) return;
            document.getElementById('copyMsg').addEventListener('click', function () { copy(msg.value, this); });
            document.getElementById('copyLink').addEventListener('click', function () { copy(link.textContent.trim(), this); });
            const share = document.getElementById('shareBtn');
            if (navigator.share) { share.classList.remove('d-none'); share.addEventListener('click', () => navigator.share({ text: msg.value }).catch(() => {})); }
        })();
    </script>
</body>

</html>
