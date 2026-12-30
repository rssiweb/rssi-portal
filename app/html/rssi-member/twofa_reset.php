<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * 2FA reset – for an associate who lost or changed the phone with their authenticator app.
 * Reset = the old 2FA key is deleted (twofa_secret NULL, twofa_enabled false), so codes from the old phone stop working.
 * At their next login they sign in with password + the code sent by email, and the portal sends them to
 * setup_2fa.php, which makes a new key – they scan the new QR code on the new phone (nothing else to do here).
 * Optional: sign them out on every device now (app_sessions, if sessions are kept in the database).
 * Admin only. Each reset is logged in twofa_resets (migrations/twofa_resets.sql) and the associate gets an email.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role ?? '') === 'Admin';
$me = (string)$associatenumber;
$q = function (string $sql, array $p = []) use ($con): array {
    $r = $p ? @pg_query_params($con, $sql, $p) : @pg_query($con, $sql);
    if (!$r) error_log('[twofa_reset] ' . pg_last_error($con));
    return $r ? (pg_fetch_all($r) ?: []) : [];
};
$hasCol = fn(string $t, string $c) => (bool)$q("SELECT 1 FROM information_schema.columns WHERE table_name = $1 AND column_name = $2", [$t, $c]);
$hasTable = fn(string $t) => ($q("SELECT to_regclass($1) IS NOT NULL AS ok", ['public.' . $t])[0]['ok'] ?? 'f') === 't';
$logReady = $hasTable('twofa_resets');

/* ------------------------------------------------------------ reset (POST, Admin) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = function (string $msg, bool $ok, string $id = '') {
        $_SESSION['tf_flash'] = [$ok, $msg];
        header('Location: twofa_reset.php' . ($id !== '' ? '?q=' . rawurlencode($id) : ''));
        exit;
    };
    $id = strtoupper(trim((string)($_POST['associatenumber'] ?? '')));
    if (!$isAdmin) $back('Only an Admin can reset two-factor authentication.', false, $id);
    if (!$logReady) $back('Please run migrations/twofa_resets.sql first.', false, $id);
    $reason = trim(mb_substr((string)($_POST['reason'] ?? ''), 0, 300));
    $how = in_array($_POST['confirmed_by'] ?? '', ['phone call', 'in person', 'from their official email', 'other'], true) ? $_POST['confirmed_by'] : '';
    if ($reason === '' || $how === '' || empty($_POST['ack'])) $back('Please give the reason, how you confirmed the request, and tick the confirmation.', false, $id);
    if ($id === $me) $back('You cannot reset your own 2FA here. Please ask another Admin.', false, $id);
    $u = $q("SELECT associatenumber, fullname, email, twofa_enabled, twofa_secret IS NOT NULL AS has_secret FROM rssimyaccount_members WHERE UPPER(associatenumber) = $1", [$id])[0] ?? null;
    if (!$u) $back('Associate not found.', false, $id);

    pg_query($con, 'BEGIN');
    $set = "twofa_secret = NULL, twofa_enabled = false";
    if ($hasCol('rssimyaccount_members', 'twofa_email_code')) $set .= ", twofa_email_code = NULL";
    if ($hasCol('rssimyaccount_members', 'twofa_email_code_created_at')) $set .= ", twofa_email_code_created_at = NULL";
    $ok = (bool)pg_query_params($con, "UPDATE rssimyaccount_members SET $set WHERE associatenumber = $1", [$u['associatenumber']]);
    if ($ok && $hasTable('twofa_used_codes')) $ok = (bool)pg_query_params($con, "DELETE FROM twofa_used_codes WHERE LOWER(email) = LOWER($1)", [$u['email']]);
    $signedOut = 0;
    if ($ok && !empty($_POST['signout']) && $hasTable('app_sessions')) {
        // PHP keeps the login as aid|s:<len>:"<email>"; remove every session of this user
        $r = pg_query_params($con, "DELETE FROM app_sessions WHERE data LIKE '%aid|s:%:\"' || $1 || '\"%'", [$u['email']]);
        $ok = (bool)$r; $signedOut = $r ? pg_affected_rows($r) : 0;
    }
    if ($ok) $ok = (bool)pg_query_params($con, "INSERT INTO twofa_resets (associatenumber, email, was_enabled, reason, confirmed_by, signed_out, reset_by) VALUES ($1, $2, $3, $4, $5, $6, $7)",
        [$u['associatenumber'], $u['email'], $u['twofa_enabled'] === 't' ? 't' : 'f', $reason, $how, $signedOut, $me]);
    if (!$ok) { pg_query($con, 'ROLLBACK'); $back('Could not reset. Nothing was changed.', false, $id); }
    pg_query($con, 'COMMIT');

    $mailed = false;
    if (filter_var((string)$u['email'], FILTER_VALIDATE_EMAIL) && is_file(__DIR__ . '/../../email_templates/twofa_reset_notice.html')) {
        require_once __DIR__ . '/../../util/email.php';
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        sendEmail('twofa_reset_notice', ['name' => $e($u['fullname']), 'when' => $e(date('j M Y, g:i a')), 'by' => $e($fullname ?? $me),
            'link' => 'https://login.rssi.in/rssi-member/index.php'], $u['email'], false);
        $mailed = true;
    }
    $back("2FA reset for {$u['fullname']} ({$u['associatenumber']})." . ($signedOut ? " Signed out of $signedOut session" . ($signedOut === 1 ? '' : 's') . '.' : '')
        . ($mailed ? ' They have been emailed.' : '') . ' At their next login they will set it up on the new phone.', true, $u['associatenumber']);
}
$flash = $_SESSION['tf_flash'] ?? null;
unset($_SESSION['tf_flash']);

/* ------------------------------------------------------------ page data */
$find = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
$hasLog = $hasTable('userlog_member');
$found = $find === '' ? [] : $q("SELECT m.associatenumber, m.fullname, m.email, m.phone, m.position, m.filterstatus, m.twofa_enabled, (m.twofa_secret IS NOT NULL) AS has_secret"
    . ($hasLog ? ", (SELECT MAX(l.logintime) FROM userlog_member l WHERE LOWER(l.username) IN (LOWER(m.email), LOWER(m.associatenumber))) AS last_login" : ", NULL AS last_login") . "
    FROM rssimyaccount_members m
    WHERE UPPER(m.associatenumber) = UPPER($1) OR m.fullname ILIKE '%' || $1 || '%' OR LOWER(m.email) = LOWER($1)
    ORDER BY (m.filterstatus = 'Active') DESC, m.fullname LIMIT 20", [$find]);
$lastReset = [];
if ($logReady && $found) foreach ($q("SELECT DISTINCT ON (r.associatenumber) r.associatenumber, r.reset_at, COALESCE(m.fullname, r.reset_by) AS by_name
        FROM twofa_resets r LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.reset_by
        WHERE r.associatenumber = ANY($1::text[]) ORDER BY r.associatenumber, r.reset_at DESC",
        ['{' . implode(',', array_map(fn($x) => '"' . $x['associatenumber'] . '"', $found)) . '}']) as $x) $lastReset[$x['associatenumber']] = $x;
$recent = $logReady ? $q("SELECT r.*, m.fullname, COALESCE(b.fullname, r.reset_by) AS by_name FROM twofa_resets r
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.associatenumber LEFT JOIN rssimyaccount_members b ON b.associatenumber = r.reset_by
        ORDER BY r.reset_at DESC LIMIT 15") : [];
$stat = $q("SELECT COUNT(*) FILTER (WHERE twofa_enabled AND twofa_secret IS NOT NULL) AS on, COUNT(*) FILTER (WHERE NOT COALESCE(twofa_enabled, false) OR twofa_secret IS NULL) AS off
    FROM rssimyaccount_members WHERE filterstatus = 'Active'")[0] ?? ['on' => 0, 'off' => 0];
$dt = fn($d) => $d ? date('j M Y, g:i a', strtotime($d)) : '—';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .tf-wrap { max-width: 980px; }
        .tf-find { display: flex; gap: 8px; padding: 14px 16px; }
        .tf-find input { max-width: 420px; }
        .tf-steps { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
        @media (max-width: 767px) { .tf-steps { grid-template-columns: 1fr; } }
        .tf-step { background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; display: flex; gap: 10px; font-size: .84rem; color: #4b5563; }
        .tf-step b { display: block; color: #1f2937; font-size: .88rem; }
        .tf-step .n { width: 26px; height: 26px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .tf-person { display: flex; gap: 14px; align-items: center; padding: 14px 16px; border-top: 1px solid #f0f2f6; flex-wrap: wrap; }
        .tf-person:first-child { border-top: 0; }
        .tf-av { width: 40px; height: 40px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
        .tf-person .nm { flex: 1 1 240px; min-width: 0; }
        .tf-person .nm b { display: block; }
        .tf-person .meta, .meta { font-size: .78rem; color: var(--rm-sub); }
        .tf-person .st { flex: 0 0 210px; font-size: .8rem; }
        .ui-t td .meta { font-size: .76rem; }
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

        <section class="section tf-wrap">
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if (!$logReady): ?><div class="alert alert-warning small">Run <code>migrations/twofa_resets.sql</code> once to switch resets on.</div><?php endif; ?>
            <?php if (!$isAdmin): ?><div class="alert alert-info small">You can look people up here, but only an Admin can reset 2FA.</div><?php endif; ?>

            <div class="tf-steps">
                <div class="tf-step"><span class="n">1</span><div><b>Confirm it's really them</b>Call them, or meet them, before resetting. Someone else could be asking.</div></div>
                <div class="tf-step"><span class="n">2</span><div><b>Reset here</b>The old phone stops working at once. You can also sign them out everywhere.</div></div>
                <div class="tf-step"><span class="n">3</span><div><b>They log in and scan</b>Password + email code, then the portal shows a new QR code to scan on the new phone.</div></div>
            </div>

            <div class="ui-card mb-3">
                <form method="get" class="tf-find">
                    <input type="search" class="form-control" name="q" value="<?= $h($find) ?>" placeholder="Associate ID, name or email" required minlength="2" autofocus>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Find</button>
                    <span class="ui-sub ms-auto align-self-center d-none d-md-inline"><?= (int)$stat['on'] ?> active associates use 2FA · <?= (int)$stat['off'] ?> not set up yet</span>
                </form>
                <?php if ($find !== '' && !$found): ?><div class="rm-empty py-4">No associate matches “<?= $h($find) ?>”.</div><?php endif; ?>
                <?php foreach ($found as $u): $on = $u['twofa_enabled'] === 't' && $u['has_secret'] === 't'; $lr = $lastReset[$u['associatenumber']] ?? null; ?>
                    <div class="tf-person">
                        <span class="tf-av"><?= $h(mb_strtoupper(mb_substr((string)$u['fullname'], 0, 1))) ?></span>
                        <div class="nm"><b><?= $h($u['fullname']) ?></b>
                            <div class="meta"><?= $h($u['associatenumber']) ?><?= $u['position'] ? ' · ' . $h($u['position']) : '' ?> · <?= $h($u['email']) ?><?= $u['filterstatus'] !== 'Active' ? ' · <span class="text-danger">' . $h($u['filterstatus']) . '</span>' : '' ?></div></div>
                        <div class="st">
                            <?= $on ? '<span class="rm-pill ok"><i class="bi bi-shield-check"></i> 2FA on</span>' : ($u['has_secret'] === 't' ? '<span class="rm-pill wait">Setup not finished</span>' : ($lr ? '<span class="rm-pill info">Reset – waiting for new setup</span>' : '<span class="rm-pill muted">2FA not set up</span>')) ?>
                            <div class="meta mt-1">Last login: <?= $h($dt($u['last_login'])) ?></div>
                            <?php if ($lr): ?><div class="meta">Last reset <?= $h($dt($lr['reset_at'])) ?> by <?= $h($lr['by_name']) ?></div><?php endif; ?>
                        </div>
                        <div>
                            <?php if ($isAdmin && $u['associatenumber'] !== $me && ($on || $u['has_secret'] === 't')): ?>
                                <button type="button" class="btn btn-sm btn-outline-danger js-reset" data-id="<?= $h($u['associatenumber']) ?>" data-name="<?= $h($u['fullname']) ?>" data-email="<?= $h($u['email']) ?>" <?= $logReady ? '' : 'disabled' ?>><i class="bi bi-phone"></i> Reset 2FA</button>
                            <?php elseif (!$on && $u['has_secret'] !== 't'): ?>
                                <span class="meta">Nothing to reset – they set it up at their next login.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($recent): ?>
                <div class="ui-card mb-3">
                    <div class="p-3 pb-1"><b>Recent resets</b></div>
                    <div class="table-responsive">
                        <table class="ui-t">
                            <thead><tr><th>When</th><th>Associate</th><th>Reason</th><th>Confirmed</th><th>By</th></tr></thead>
                            <tbody>
                                <?php foreach ($recent as $r): ?>
                                    <tr><td><?= $h($dt($r['reset_at'])) ?></td>
                                        <td><?= $h($r['fullname'] ?: $r['associatenumber']) ?><div class="meta"><?= $h($r['associatenumber']) ?><?= (int)$r['signed_out'] ? ' · signed out of ' . (int)$r['signed_out'] : '' ?></div></td>
                                        <td><?= $h($r['reason']) ?></td><td><?= $h(ucfirst($r['confirmed_by'])) ?></td><td><?= $h($r['by_name']) ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <div class="modal fade" id="resetModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content" id="resetForm">
                <div class="modal-header"><h5 class="modal-title">Reset 2FA</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="associatenumber" id="rId">
                    <p class="mb-1"><b id="rName"></b> <span class="meta" id="rMeta"></span></p>
                    <ul class="small text-secondary ps-3 mb-3">
                        <li>Codes from their old phone stop working at once.</li>
                        <li>At the next login they sign in with password + email code and scan a new QR code.</li>
                        <li>They get an email saying their 2FA was reset.</li>
                    </ul>
                    <label class="form-label" for="rReason">Reason *</label>
                    <select class="form-select mb-2" id="rPick"><option value="">Choose…</option><option>Lost phone</option><option>New phone</option><option>Phone stolen</option><option>Authenticator app deleted</option><option value="__">Other…</option></select>
                    <input type="text" class="form-control mb-2" name="reason" id="rReason" maxlength="300" placeholder="Reason" required hidden>
                    <label class="form-label" for="rHow">How did you confirm it was them? *</label>
                    <select class="form-select mb-3" name="confirmed_by" id="rHow" required><option value="">Choose…</option><option value="phone call">Phone call</option><option value="in person">In person</option><option value="from their official email">From their official email</option><option value="other">Other</option></select>
                    <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="signout" value="1" id="rOut" checked><label class="form-check-label small" for="rOut">Also sign them out on every device now (recommended if the phone was lost or stolen)</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" name="ack" value="1" id="rAck" required><label class="form-check-label small" for="rAck">I have confirmed this request with the associate.</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger" id="rGo"><i class="bi bi-phone"></i> Reset 2FA</button></div>
            </form></div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            if (!$('resetModal')) return;
            document.querySelectorAll('.js-reset').forEach(b => b.addEventListener('click', () => {
                $('rId').value = b.dataset.id; $('rName').textContent = b.dataset.name; $('rMeta').textContent = b.dataset.id + ' · ' + b.dataset.email;
                $('rPick').value = ''; $('rReason').value = ''; $('rReason').hidden = true; $('rHow').value = ''; $('rAck').checked = false; $('rOut').checked = true;
                bootstrap.Modal.getOrCreateInstance($('resetModal')).show();
            }));
            $('rPick').addEventListener('change', () => {
                const other = $('rPick').value === '__';
                $('rReason').hidden = !other; $('rReason').value = other ? '' : $('rPick').value; if (other) $('rReason').focus();
            });
            $('resetForm').addEventListener('submit', e => {
                if (!$('rReason').value.trim()) { e.preventDefault(); $('rPick').focus(); return; }
                $('rGo').disabled = true; $('rGo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Resetting…';
            });
        })();
    </script>
</body>

</html>
