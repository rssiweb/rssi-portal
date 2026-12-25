<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

date_default_timezone_set('Asia/Kolkata');

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

// One place that knows each kind of account
const PMS_TYPES = [
    'Associate' => ['table' => 'rssimyaccount_members', 'id' => 'associatenumber', 'name' => 'fullname', 'email' => 'email', 'status' => 'filterstatus', 'upper' => true],
    'Applicant' => ['table' => 'signup', 'id' => 'application_number', 'name' => 'applicant_name', 'email' => 'email', 'status' => 'application_status', 'upper' => false],
    'Student'   => ['table' => 'rssimyprofile_student', 'id' => 'student_id', 'name' => 'studentname', 'email' => 'emailaddress', 'status' => 'filterstatus', 'upper' => true],
];

function pms_type($t)
{
    return isset(PMS_TYPES[$t]) ? $t : 'Associate';
}

function pms_find($con, $type, $id)
{
    $c = PMS_TYPES[$type];
    $id = trim((string) $id);
    if ($id === '') return null;
    if ($c['upper']) $id = strtoupper($id);
    $r = pg_query_params($con, "SELECT {$c['id']} AS id, {$c['name']} AS name, {$c['email']} AS email, {$c['status']} AS status FROM {$c['table']} WHERE {$c['id']} = $1", [$id]);
    return $r ? (pg_fetch_assoc($r) ?: null) : null;
}

function pms_mask($email)
{
    $email = trim((string) $email);
    if (!str_contains($email, '@')) return '';
    [$u, $d] = explode('@', $email, 2);
    $keep = max(1, min(2, mb_strlen($u) - 1));
    return mb_substr($u, 0, $keep) . str_repeat('•', max(2, min(6, mb_strlen($u) - $keep))) . '@' . $d;
}

function pms_flash($kind, $text, $qs = '')
{
    $_SESSION['pms_flash'] = [$kind, $text];
    header('Location: pms.php' . $qs);
    exit;
}

/* ---------- Look up an account before sending (JSON) ---------- */
if (isset($_GET['lookup'])) {
    header('Content-Type: application/json');
    $type = pms_type($_GET['type'] ?? '');
    $u = pms_find($con, $type, $_GET['id'] ?? '');
    echo json_encode($u ? ['found' => true, 'id' => $u['id'], 'name' => $u['name'], 'email' => pms_mask($u['email']), 'hasEmail' => pms_mask($u['email']) !== '', 'status' => $u['status']] : ['found' => false]);
    exit;
}

/* ---------- Send a new temporary password ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $type = trim((string) ($_POST['type'] ?? ''));
    $user_id = trim((string) ($_POST['userid'] ?? ''));

    // Students get a one-time link to set their own password (logged), not a temporary password
    if ($type === 'Student') {
        header('Location: student_password_links.php' . ($user_id !== '' ? '?q=' . urlencode(strtoupper($user_id)) : ''));
        exit;
    }
    if (!isset(PMS_TYPES[$type]) || $user_id === '') pms_flash('warning', 'Choose the account type and enter the ID.');

    $u = pms_find($con, $type, $user_id);
    if (!$u) pms_flash('danger', "No $type was found with the ID " . $user_id . '.');
    if (pms_mask($u['email']) === '') pms_flash('danger', $u['name'] . ' (' . $u['id'] . ') has no email address on record, so a password cannot be sent. Add the email first.');

    $c = PMS_TYPES[$type];
    $password = bin2hex(random_bytes(3)); // 6 characters, the person must change it at first sign-in
    $r = pg_query_params(
        $con,
        "UPDATE {$c['table']} SET password = $1, default_pass_updated_by = $2, default_pass_updated_on = $3 WHERE {$c['id']} = $4",
        [password_hash($password, PASSWORD_DEFAULT), $associatenumber, date('Y-m-d H:i:s'), $u['id']]
    );
    if (!$r || pg_affected_rows($r) !== 1) pms_flash('danger', 'The password could not be changed. Nothing was sent. Please try again.');

    $setup = !empty($_POST['acc_setup']);
    try {
        sendEmail($setup ? 'new_acc_setup' : 'reg_pass_change', [
            "fullname" => $u['name'],
            "associatenumber" => $u['id'],
            "username" => $u['email'],
            "password" => $password,
        ], $u['email'], false);
    } catch (Throwable $e) {
        error_log('pms email failed: ' . $e->getMessage());
        pms_flash('warning', 'The password was changed, but the email could not be sent. Please try again in a minute.', '?type=' . urlencode($type) . '&q=' . urlencode($u['id']));
    }
    pms_flash('success', ($setup ? 'Account set up. ' : '') . 'A new temporary password was emailed to ' . $u['name'] . ' (' . $u['id'] . ') at ' . pms_mask($u['email']) . '. They will be asked to change it when they sign in.', '?type=' . urlencode($type) . '&q=' . urlencode($u['id']));
}

$flash = $_SESSION['pms_flash'] ?? null;
unset($_SESSION['pms_flash']);

/* ---------- Password records ---------- */
$rtype = pms_type($_GET['type'] ?? 'Associate');
$q = trim((string) ($_GET['q'] ?? ''));
$pendingOnly = !empty($_GET['pending']);
$c = PMS_TYPES[$rtype];
$params = [];
if ($q !== '') {
    $where = "(t.{$c['id']} ILIKE $1 OR t.{$c['name']} ILIKE $2)";
    $params = [$q, '%' . $q . '%'];
} else {
    $where = "(to_jsonb(t)->>'default_pass_updated_on') IS NOT NULL" . ($rtype === 'Applicant' ? '' : " AND t.{$c['status']} = 'Active'");
}
$LIMIT = 500;
$sql = "SELECT t.{$c['id']} AS id, t.{$c['name']} AS name, t.{$c['status']} AS status,
               j->>'default_pass_updated_on' AS set_on, j->>'default_pass_updated_by' AS set_by, s.fullname AS set_by_name,
               j->>'password_updated_on' AS ch_on, j->>'password_updated_by' AS ch_by, j->>'twofa_enabled' AS twofa
        FROM {$c['table']} t
        CROSS JOIN LATERAL (SELECT to_jsonb(t) - 'password' - 'photo' AS j) x
        LEFT JOIN rssimyaccount_members s ON s.associatenumber = x.j->>'default_pass_updated_by'
        WHERE $where
        ORDER BY (j->>'default_pass_updated_on') DESC NULLS LAST, t.{$c['id']}
        LIMIT $LIMIT";
$res = pg_query_params($con, $sql, $params);
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

$pending = fn($r) => $r['set_on'] && (!$r['ch_by'] || !$r['ch_on'] || strtotime($r['ch_on']) < strtotime($r['set_on']));
$nPending = count(array_filter($rows, $pending));
$n2fa = count(array_filter($rows, fn($r) => in_array($r['twofa'], ['t', 'true', '1'], true)));
if ($pendingOnly) $rows = array_values(array_filter($rows, $pending));
$fmt = fn($d) => $d ? date('d M Y, g:i a', strtotime($d)) : '';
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
        .pm-type { display: flex; gap: 6px; flex-wrap: wrap; }
        .pm-type .btn { flex: 1 1 0; }
        .pm-who { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 12px; display: flex; gap: 10px; align-items: center; min-height: 58px; font-size: .9rem; }
        .pm-who .av { width: 36px; height: 36px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
        .pm-tbl td { vertical-align: middle; font-size: .9rem; }
        .pm-tbl small { color: var(--rm-sub); }
        .pm-steps { padding-left: 18px; margin: 0; }
        .pm-steps li { margin-bottom: 4px; }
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

            <div class="row">
                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Send a new password</h5>
                            <form method="post" id="pms" autocomplete="off">
                                <div class="pm-type mb-3" role="group">
                                    <?php foreach (array_keys(PMS_TYPES) as $i => $t): ?>
                                        <input type="radio" class="btn-check" name="type" id="t<?php echo $i; ?>" value="<?php echo $t; ?>" <?php echo $i === 0 ? 'checked' : ''; ?>>
                                        <label class="btn btn-sm btn-outline-primary" for="t<?php echo $i; ?>"><?php echo $t; ?></label>
                                    <?php endforeach; ?>
                                </div>
                                <label class="form-label" for="userid" id="idLabel">Associate number</label>
                                <input type="text" class="form-control" name="userid" id="userid" required>
                                <div class="pm-who mt-2" id="who"><span class="text-muted small">Type the ID to see whose account it is.</span></div>

                                <div id="assocOnly">
                                    <div class="form-check mt-3">
                                        <input type="checkbox" name="acc_setup" id="acc_setup" class="form-check-input" value="1">
                                        <label for="acc_setup" class="form-check-label">New account <span class="text-muted">(send the welcome email)</span></label>
                                    </div>
                                    <button class="btn btn-primary w-100 mt-3" id="go" disabled><i class="bi bi-envelope"></i> Email a new password</button>
                                    <p class="small text-muted mt-2 mb-0">A 6-character temporary password is emailed to the address on record. It replaces the old password straight away, and the person must change it when they sign in.</p>
                                </div>
                                <div id="studentOnly" hidden>
                                    <div class="alert alert-info small mt-3 mb-2">Students set their own password from a one-time link. You create the link on the next page and send it on WhatsApp. Every link is recorded.</div>
                                    <button class="btn btn-primary w-100" id="goStudent"><i class="bi bi-link-45deg"></i> Create link</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Password records <span>· <?php echo $h($rtype); ?>s<?php echo $q === '' ? ' given a temporary password' . ($rtype === 'Applicant' ? '' : ', active only') : ''; ?></span></h5>
                            <form method="get" class="row g-2 align-items-center mb-3">
                                <div class="col-sm-3">
                                    <select name="type" class="form-select form-select-sm" onchange="this.form.submit()">
                                        <?php foreach (array_keys(PMS_TYPES) as $t): ?><option <?php echo $t === $rtype ? 'selected' : ''; ?>><?php echo $t; ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-sm-4"><input type="search" name="q" class="form-control form-control-sm" value="<?php echo $h($q); ?>" placeholder="ID or name (any status)"></div>
                                <div class="col-sm-auto"><label class="small m-0"><input type="checkbox" class="form-check-input me-1" name="pending" value="1" <?php echo $pendingOnly ? 'checked' : ''; ?> onchange="this.form.submit()"> Not changed yet</label></div>
                                <div class="col-sm-auto"><button class="btn btn-sm btn-light"><i class="bi bi-search"></i> Search</button></div>
                            </form>

                            <div class="d-flex flex-wrap gap-2 mb-2 small">
                                <span class="rm-pill muted"><?php echo count($rows); ?> shown</span>
                                <span class="rm-pill wait"><?php echo $nPending; ?> still on the temporary password</span>
                                <?php if ($rtype === 'Associate'): ?><span class="rm-pill ok"><?php echo $n2fa; ?> with 2-step sign-in</span><?php endif; ?>
                                <?php if (count($rows) >= $LIMIT): ?><span class="text-muted">Showing the latest <?php echo $LIMIT; ?>. Search to narrow down.</span><?php endif; ?>
                            </div>

                            <?php if (!$rows): ?>
                                <div class="rm-empty"><i class="bi bi-search"></i><?php echo $q !== '' ? 'No ' . $h(strtolower($rtype)) . ' matches "' . $h($q) . '".' : 'Nothing to show.'; ?></div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table pm-tbl mb-0">
                                        <thead>
                                            <tr>
                                                <th><?php echo $h($rtype); ?></th>
                                                <th>Temporary password</th>
                                                <th>Changed by the person</th>
                                                <?php if ($rtype === 'Associate'): ?><th>2-step</th><?php endif; ?>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($rows as $r): ?>
                                                <tr>
                                                    <td><b><?php echo $h($r['name']); ?></b><br><small><?php echo $h($r['id']); ?><?php echo $r['status'] ? ' · ' . $h($r['status']) : ''; ?></small></td>
                                                    <td>
                                                        <?php if ($r['set_on']): ?>
                                                            <?php echo $h($fmt($r['set_on'])); ?><br><small>by <?php echo $h($r['set_by_name'] ? $r['set_by_name'] . ' (' . $r['set_by'] . ')' : ($r['set_by'] ?: 'System')); ?></small>
                                                        <?php else: ?><small>Never</small><?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php if ($pending($r)): ?>
                                                            <span class="rm-pill wait">Not changed yet</span>
                                                        <?php elseif ($r['ch_on']): ?>
                                                            <?php echo $h($fmt($r['ch_on'])); ?><br><small><?php echo $r['ch_by'] === $r['id'] ? 'By themselves' : 'by ' . $h($r['ch_by']); ?></small>
                                                        <?php else: ?><small>—</small><?php endif; ?>
                                                    </td>
                                                    <?php if ($rtype === 'Associate'): ?>
                                                        <td><?php echo in_array($r['twofa'], ['t', 'true', '1'], true) ? '<span class="rm-pill ok">On</span>' : '<span class="rm-pill muted">Off</span>'; ?></td>
                                                    <?php endif; ?>
                                                    <td class="text-end"><button type="button" class="btn btn-sm btn-light" data-pick="<?php echo $h($r['id']); ?>" data-type="<?php echo $h($rtype); ?>" title="Use this ID in the form"><?php echo $rtype === 'Student' ? 'Link' : 'Resend'; ?></button></td>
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
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const LABEL = { Associate: 'Associate number', Applicant: 'Application number', Student: 'Student ID' };
            const form = $('pms');
            let found = null, timer = null, seq = 0;
            const type = () => form.querySelector('input[name=type]:checked').value;

            function sync() {
                const st = type() === 'Student';
                $('idLabel').textContent = LABEL[type()];
                $('assocOnly').hidden = st;
                $('studentOnly').hidden = !st;
                $('go').disabled = !(found && found.hasEmail);
            }
            function show(html) { $('who').innerHTML = html; }
            function lookup() {
                const id = $('userid').value.trim();
                found = null; sync();
                if (!id) { show('<span class="text-muted small">Type the ID to see whose account it is.</span>'); return; }
                show('<span class="spinner-border spinner-border-sm text-secondary"></span><span class="text-muted small">Looking up…</span>');
                const my = ++seq;
                fetch('pms.php?lookup=1&type=' + encodeURIComponent(type()) + '&id=' + encodeURIComponent(id))
                    .then(r => r.json()).then(u => {
                        if (my !== seq) return;
                        if (!u.found) { show('<i class="bi bi-question-circle text-muted"></i><span class="small">No ' + esc(type().toLowerCase()) + ' with this ID.</span>'); return; }
                        found = u;
                        const mail = u.hasEmail ? esc(u.email) : '<span class="text-danger">No email on record</span>';
                        show(`<span class="av">${esc((u.name || '?').trim().charAt(0).toUpperCase())}</span><div><b>${esc(u.name)}</b> <span class="text-muted">(${esc(u.id)})</span><div class="small">${mail}${u.status ? ' · ' + esc(u.status) : ''}</div></div>`);
                        sync();
                    }).catch(() => { if (my === seq) show('<span class="small text-danger">Could not look up. Check your connection.</span>'); });
            }
            $('userid').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(lookup, 350); });
            form.querySelectorAll('input[name=type]').forEach(r => r.addEventListener('change', lookup));
            form.addEventListener('submit', e => {
                if (type() === 'Student') return; // goes to the link page
                if (!found || !found.hasEmail) { e.preventDefault(); return; }
                const what = $('acc_setup').checked ? 'Set up the account and email a password to ' : 'Replace the password and email a new one to ';
                if (!confirm(what + found.name + ' (' + found.id + ') at ' + found.email + '?')) { e.preventDefault(); return; }
                const b = $('go');
                setTimeout(() => { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending…'; }, 0);
            });
            document.querySelectorAll('[data-pick]').forEach(b => b.addEventListener('click', () => {
                const r = form.querySelector(`input[name=type][value="${b.dataset.type}"]`);
                if (r) r.checked = true;
                $('userid').value = b.dataset.pick;
                lookup();
                $('userid').scrollIntoView({ behavior: 'smooth', block: 'center' });
            }));
            sync();
        })();
    </script>
</body>

</html>
