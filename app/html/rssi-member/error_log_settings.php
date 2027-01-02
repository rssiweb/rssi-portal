<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Error log – email alerts. Chosen people get an email when an error is recorded for the first time (or comes back
 * after it was marked fixed). Sent by util/error_logger.php (el_notify); stored in app_error_settings / app_error_mails
 * (migrations/app_error_alerts.sql). Who may open this page: Admin, or a role given it in the Access Panel
 * (an unregistered page stays Admin-only, like error_log.php).
 */
require_once __DIR__ . '/config/menu_config.php';
$registered = (function () use ($con) {
    $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['error_log_settings.php']);
    return $r && pg_num_rows($r) > 0;
})();
if (($role ?? '') !== 'Admin' && !($registered && class_exists('MenuConfig') && MenuConfig::canAccessPage('error_log_settings.php'))) {
    http_response_code(403);
    exit('You do not have access to the error log settings.');
}

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$tr = @pg_query($con, "SELECT to_regclass('app_error_settings') IS NOT NULL AND to_regclass('app_error_mails') IS NOT NULL");
$hasTable = $tr && pg_fetch_result($tr, 0, 0) === 't';
$KINDS = ['fatal' => 'Crash', 'exception' => 'Exception', 'database' => 'Database error', 'warning' => 'Warning'];
$PORTALS = ['member' => 'Member', 'student' => 'Student', 'tap' => 'TAP', 'iexplore' => 'iExplore', 'public' => 'Public pages', 'cli' => 'Scheduled jobs'];
$labels = ['enabled' => 'Email alerts', 'recipients' => 'People', 'extra_emails' => 'Other addresses', 'kinds' => 'Types', 'portals' => 'Portals',
           'repeat' => 'When to email', 'max_per_hour' => 'Hourly limit'];
$people = pg_fetch_all(pg_query($con, "SELECT associatenumber, fullname, email, position FROM rssimyaccount_members WHERE filterstatus = 'Active' AND COALESCE(email, '') <> '' ORDER BY fullname")) ?: [];
$peopleIds = array_column($people, 'associatenumber');
$msg = ''; $ok = true;

$load = function () use ($con, $hasTable) {
    $d = el_alert_defaults();
    if (!$hasTable) return $d;
    $r = pg_query($con, "SELECT settings FROM app_error_settings WHERE id = 1");
    $s = ($r && pg_num_rows($r)) ? (json_decode((string)pg_fetch_result($r, 0, 0), true) ?: []) : [];
    return array_merge($d, array_intersect_key($s, $d));
};
$s = $load();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $hasTable) {
    $act = $_POST['act'] ?? '';
    if ($act === 'test') {
        // a sample alert to the people saved now (not the unsaved form)
        $c = @pg_connect($connection_string, PGSQL_CONNECT_FORCE_NEW);
        $res = $c ? el_notify($c, [['kind' => 'warning', 'msg' => 'This is a test alert from the error log settings. Nothing is wrong.', 'file' => 'rssi-member/error_log_settings.php',
                                    'line' => 0, 'fp' => md5('test'), 'id' => 0]], ['user' => (string)($fullname ?? ''), 'user_id' => (string)$associatenumber, 'url' => '/rssi-member/error_log_settings.php', 'method' => 'POST'], true) : ['sent' => false, 'why' => 'error'];
        if ($c) @pg_close($c);
        header('Location: error_log_settings.php?test=' . ($res['sent'] ? 'ok&n=' . (int)$res['to'] : ($res['why'] === 'no one' ? 'none' : 'fail')));
        exit;
    }
    if ($act === 'save') {
        $emails = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim($e)), preg_split('/[\s,;]+/', (string)($_POST['extra_emails'] ?? ''))))));
        $bad = array_filter($emails, fn($e) => !filter_var($e, FILTER_VALIDATE_EMAIL));
        $picked = array_values(array_unique(array_map('strval', (array)($_POST['recipients'] ?? []))));
        $noMail = array_diff($picked, $peopleIds);                  // inactive, or no email on the portal
        $new = [
            'enabled' => !empty($_POST['enabled']),
            'recipients' => array_values(array_intersect($picked, $peopleIds)),
            'extra_emails' => $emails,
            'kinds' => array_values(array_intersect(array_keys($KINDS), (array)($_POST['kinds'] ?? []))),
            'portals' => array_values(array_intersect(array_keys($PORTALS), (array)($_POST['portals'] ?? []))),
            'repeat' => ($_POST['repeat'] ?? '') === 'daily' ? 'daily' : 'new',
            'max_per_hour' => max(1, min(200, (int)($_POST['max_per_hour'] ?? 20))),
        ];
        if ($bad) { $ok = false; $msg = 'Please check these email addresses: ' . implode(', ', $bad); }
        elseif ($noMail) { $ok = false; $msg = 'These people are inactive or have no email on the portal, so they can’t get alerts: ' . implode(', ', $noMail) . '. Please remove them.'; }
        elseif (!$new['kinds']) { $ok = false; $msg = 'Please choose at least one type of error.'; }
        elseif (!$new['portals']) { $ok = false; $msg = 'Please choose at least one portal.'; }
        if ($ok && $new['enabled'] && !$new['recipients'] && !$new['extra_emails']) { $ok = false; $msg = 'Please choose at least one person or address, or turn the alerts off.'; }
        if ($ok) {
            $changes = [];
            foreach ($new as $k => $v) if (json_encode($v) !== json_encode($s[$k] ?? null)) $changes[] = $labels[$k];
            if (!$changes) { $msg = 'Nothing changed.'; }
            else {
                $entry = json_encode([['at' => date('Y-m-d H:i:s'), 'by' => (string)$associatenumber, 'changes' => $changes]]);
                $r = pg_query_params($con, "INSERT INTO app_error_settings (id, settings, updated_by, updated_at, history) VALUES (1, $1::jsonb, $2, now(), $3::jsonb)
                    ON CONFLICT (id) DO UPDATE SET settings = EXCLUDED.settings, updated_by = EXCLUDED.updated_by, updated_at = now(),
                    history = (SELECT COALESCE(jsonb_agg(x), '[]'::jsonb) FROM (SELECT x FROM jsonb_array_elements($3::jsonb || app_error_settings.history) x LIMIT 100) t)",
                    [json_encode($new, JSON_UNESCAPED_UNICODE), (string)$associatenumber, $entry]);
                if ($r) { header('Location: error_log_settings.php?saved=1'); exit; }
                $ok = false; $msg = 'Could not save. Please try again.';
            }
        }
        if (!$ok) { $s = $new; $s['recipients'] = array_merge($new['recipients'], array_values($noMail ?? [])); }   // keep what was typed
    }
}

$meta = null; $hist = []; $mails = []; $skipped = 0;
if ($hasTable) {
    if (($r = pg_query($con, "SELECT updated_by, updated_at, history FROM app_error_settings WHERE id = 1")) && pg_num_rows($r)) $meta = pg_fetch_assoc($r);
    $hist = $meta ? (json_decode((string)$meta['history'], true) ?: []) : [];
    $mails = pg_fetch_all(pg_query($con, "SELECT m.sent_at, m.recipients, m.skipped, m.test, m.error_ids,
            (SELECT string_agg(DISTINCT l.page, ', ') FROM app_error_log l WHERE l.id = ANY(m.error_ids)) AS pages
        FROM app_error_mails m ORDER BY m.sent_at DESC LIMIT 15")) ?: [];
    $skipped = (int)pg_fetch_result(pg_query($con, "SELECT COUNT(*) FROM app_error_mails WHERE skipped AND sent_at > NOW() - interval '24 hours'"), 0, 0);
}
$nameOf = array_column($people, 'fullname', 'associatenumber');
$byIds = array_filter(array_merge([$meta['updated_by'] ?? ''], array_column($hist, 'by')));
$whoNames = $byIds ? array_column(pg_fetch_all(pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
    ['{' . implode(',', array_map(fn($v) => '"' . str_replace('"', '', $v) . '"', array_unique($byIds))) . '}'])) ?: [], 'fullname', 'associatenumber') : [];
$selNames = $s['recipients'] ? array_column(pg_fetch_all(pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
    ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['"', '\\'], '', (string)$v) . '"', $s['recipients'])) . '}'])) ?: [], 'fullname', 'associatenumber') : [];
$nTo = count(array_intersect($s['recipients'], $peopleIds)) + count($s['extra_emails']);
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .st-grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 16px; align-items: start; }
        @media (max-width: 1199px) { .st-grid { grid-template-columns: 1fr; } }
        .st-sec { padding: 16px 18px; border-bottom: 1px solid var(--rm-line); }
        .st-sec h3 { font-size: .95rem; font-weight: 700; margin: 0 0 2px; color: #1f2937; }
        .st-sec > p { font-size: .8rem; color: var(--rm-sub); margin: 0 0 12px; }
        .st-row { display: flex; gap: 12px; align-items: center; justify-content: space-between; }
        .st-row .t { font-weight: 600; font-size: .9rem; } .st-row .d { font-size: .78rem; color: var(--rm-sub); }
        .form-switch .form-check-input { width: 2.6em; height: 1.35em; cursor: pointer; }
        .st-chk { display: flex; flex-wrap: wrap; gap: 6px 18px; }
        .st-num { width: 90px; }
        .st-list { list-style: none; padding: 0; margin: 0; font-size: .82rem; }
        .st-list li { padding: 8px 0; border-bottom: 1px solid #eef1f5; } .st-list li:last-child { border-bottom: 0; }
        .st-list b { font-weight: 600; } .st-list span { display: block; color: var(--rm-sub); font-size: .76rem; }
        .st-save { position: sticky; bottom: 0; background: #fff; border-top: 1px solid var(--rm-line); padding: 12px 18px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; border-radius: 0 0 var(--rm-radius) var(--rm-radius); }
        .st-state { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .st-state.on { background: #e9f5ee; color: #18794e; } .st-state.off { background: #f1f3f6; color: #6b7280; }
        .rm .select2-container--bootstrap-5 .select2-selection { border-radius: 9px; border-color: var(--rm-line); min-height: 38px; font-size: .9rem; }
        .rm .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { background: var(--rm-brand-soft); border: 1px solid #cfdcf8; color: #1d4ab0; border-radius: 20px; font-size: .8rem; padding: 1px 8px; }
        .st-sec .select2-container--bootstrap-5 .select2-selection--multiple { display: flex; flex-wrap: wrap; align-items: center; padding: 3px 34px 3px 8px; }
        .st-sec .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered { display: inline-flex !important; flex-wrap: wrap; gap: 3px; margin: 0; padding: 0; }
        .st-sec .select2-container--bootstrap-5 .select2-selection--multiple .select2-selection__rendered .select2-selection__choice { margin: 0; }
        .st-sec .select2-container--bootstrap-5 .select2-selection--multiple .select2-search { flex: 1; min-width: 120px; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Error log – email alerts</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item"><a href="error_log.php">Error log</a></li><li class="breadcrumb-item active">Email alerts</li></ol></nav>
        </div>

        <section class="section">
            <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                <a href="error_log.php" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i> Error log</a>
                <span class="st-state <?= $s['enabled'] ? 'on' : 'off' ?>"><i class="bi bi-circle-fill" style="font-size:.5rem"></i> Alerts <?= $s['enabled'] ? 'on · ' . $nTo . ' ' . ($nTo === 1 ? 'recipient' : 'recipients') : 'off' ?></span>
            </div>
            <?php if (!$hasTable): ?><div class="alert alert-warning">Run <code>migrations/app_error_alerts.sql</code> first – the settings tables are not there yet.</div><?php endif; ?>
            <?php if (isset($_GET['saved'])): ?><div class="alert alert-success py-2">Saved.</div><?php endif; ?>
            <?php if (($_GET['test'] ?? '') === 'ok'): ?><div class="alert alert-success py-2">Test email sent to <?= (int)($_GET['n'] ?? 0) ?> <?= (int)($_GET['n'] ?? 0) === 1 ? 'address' : 'addresses' ?>. Check the inbox (and spam).</div><?php endif; ?>
            <?php if (($_GET['test'] ?? '') === 'none'): ?><div class="alert alert-warning py-2">No one to send to yet – choose people and save first.</div><?php endif; ?>
            <?php if (($_GET['test'] ?? '') === 'fail'): ?><div class="alert alert-danger py-2">The test email could not be sent. Please try again.</div><?php endif; ?>
            <?php if ($msg !== ''): ?><div class="alert <?= $ok ? 'alert-info' : 'alert-danger' ?> py-2"><?= $h($msg) ?></div><?php endif; ?>
            <?php if ($skipped): ?><div class="alert alert-warning py-2"><?= $skipped ?> alert <?= $skipped === 1 ? 'email was' : 'emails were' ?> not sent in the last 24 hours because the hourly limit was reached. The errors are still in the error log.</div><?php endif; ?>

            <div class="st-grid">
                <form method="post" class="ui-card" id="stForm">
                    <input type="hidden" name="act" value="save">
                    <div class="st-sec">
                        <div class="st-row"><div><div class="t">Email alerts</div><div class="d">Send an email when the portal records an error, so it can be fixed in time.</div></div>
                            <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>></div></div>
                    </div>

                    <div class="st-sec">
                        <h3>Who gets the emails</h3>
                        <p>Choose associates (their email on the portal is used, and they stop getting alerts if they become inactive). You can also add other addresses.</p>
                        <label class="form-label">People</label>
                        <select class="form-select" id="stPeople" name="recipients[]" multiple data-placeholder="Search by name or ID">
                            <?php foreach ($s['recipients'] as $rid): ?><option value="<?= $h($rid) ?>" selected><?= $h(($selNames[$rid] ?? $rid) . ' - ' . $rid . (in_array($rid, $peopleIds, true) ? '' : ' (no email / inactive)')) ?></option><?php endforeach; ?>
                        </select>
                        <label class="form-label mt-3">Other email addresses <span class="ui-sub">(optional)</span></label>
                        <textarea class="form-control" name="extra_emails" rows="2" placeholder="separated by commas"><?= $h(implode(', ', $s['extra_emails'])) ?></textarea>
                    </div>

                    <div class="st-sec">
                        <h3>What to email</h3>
                        <p>Warnings are often small; crashes, exceptions and database errors usually stop someone's work.</p>
                        <label class="form-label">Types</label>
                        <div class="st-chk mb-3"><?php foreach ($KINDS as $k => $t): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="kinds[]" value="<?= $k ?>" id="k<?= $k ?>" <?= in_array($k, $s['kinds'], true) ? 'checked' : '' ?>><label class="form-check-label" for="k<?= $k ?>"><?= $t ?></label></div><?php endforeach; ?></div>
                        <label class="form-label">Portals</label>
                        <div class="st-chk"><?php foreach ($PORTALS as $k => $t): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="portals[]" value="<?= $k ?>" id="p<?= $k ?>" <?= in_array($k, $s['portals'], true) ? 'checked' : '' ?>><label class="form-check-label" for="p<?= $k ?>"><?= $t ?></label></div><?php endforeach; ?></div>
                    </div>

                    <div class="st-sec">
                        <h3>When to email</h3>
                        <p>Errors marked “Not an issue” never send an email.</p>
                        <div class="form-check"><input class="form-check-input" type="radio" name="repeat" value="new" id="rNew" <?= $s['repeat'] === 'new' ? 'checked' : '' ?>><label class="form-check-label" for="rNew"><b>New errors only</b> <span class="ui-sub">– the first time an error happens, and again if it comes back after being marked fixed</span></label></div>
                        <div class="form-check mt-1"><input class="form-check-input" type="radio" name="repeat" value="daily" id="rDaily" <?= $s['repeat'] === 'daily' ? 'checked' : '' ?>><label class="form-check-label" for="rDaily"><b>Also once a day for open errors</b> <span class="ui-sub">– a reminder the first time an unfixed error happens each day</span></label></div>
                        <div class="d-flex align-items-center gap-2 mt-3"><label class="form-label m-0">At most</label><input type="number" class="form-control st-num" name="max_per_hour" min="1" max="200" value="<?= (int)$s['max_per_hour'] ?>"><span class="small">emails an hour</span><span class="ui-sub ms-2">(stops a flood if something breaks badly)</span></div>
                    </div>

                    <div class="st-save">
                        <button class="btn btn-primary" id="stGo" <?= $hasTable ? '' : 'disabled' ?>><i class="bi bi-check2"></i> Save</button>
                        <button class="btn btn-light" form="stTest" <?= $hasTable ? '' : 'disabled' ?> title="Sends a sample alert to the people saved now"><i class="bi bi-envelope"></i> Send a test email</button>
                        <span class="ui-sub ms-auto"><?= $meta && $meta['updated_at'] ? 'Last changed by ' . $h($whoNames[$meta['updated_by']] ?? $meta['updated_by']) . ' on ' . $h(date('j M Y, g:i a', strtotime($meta['updated_at']))) : 'Not set up yet' ?></span>
                    </div>
                </form>
                <form method="post" id="stTest"><input type="hidden" name="act" value="test"></form>

                <div class="d-flex flex-column gap-3">
                    <div class="ui-card">
                        <div class="ui-head"><h6>Recent alert emails</h6></div>
                        <div class="ui-pad">
                            <?php if ($mails): ?><ul class="st-list"><?php foreach ($mails as $m): ?>
                                <li><b><?= $m['test'] === 't' ? 'Test email' : $h($m['pages'] ?: 'Error') ?></b><span><?= $h(date('j M, g:i a', strtotime($m['sent_at']))) ?> · <?= $m['skipped'] === 't' ? 'not sent (hourly limit)' : 'to ' . (int)$m['recipients'] . ' ' . ((int)$m['recipients'] === 1 ? 'address' : 'addresses') ?></span></li>
                            <?php endforeach; ?></ul><?php else: ?><div class="rm-empty py-3">None yet.</div><?php endif; ?>
                        </div>
                    </div>
                    <div class="ui-card">
                        <div class="ui-head"><h6>Changes</h6></div>
                        <div class="ui-pad">
                            <?php if ($hist): ?><ul class="st-list"><?php foreach (array_slice($hist, 0, 15) as $x): ?>
                                <li><b><?= $h(implode(', ', (array)$x['changes'])) ?></b><span><?= $h($whoNames[$x['by']] ?? $x['by']) ?> · <?= $h(date('j M Y, g:i a', strtotime($x['at']))) ?></span></li>
                            <?php endforeach; ?></ul><?php else: ?><div class="rm-empty py-3">No changes yet.</div><?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.0/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        // same search as the rest of the portal (fetch_associates.php, active associates only)
        $('#stPeople').select2({ theme: 'bootstrap-5', width: '100%', placeholder: $('#stPeople').data('placeholder'), minimumInputLength: 1,
            ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isActive: true }), processResults: d => ({ results: d.results || [] }) } });
        document.getElementById('stForm').addEventListener('submit', () => { const b = document.getElementById('stGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving…'; });
    </script>
</body>

</html>
