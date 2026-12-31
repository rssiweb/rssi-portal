<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/item_donation.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Item donation settings – what the public Items form on rssi.in/donation-portal offers (stored in
 * item_donation_settings, read by util/item_donation.php idn_settings()). Who can open and change this page is set
 * in the Access Panel. The form and the server both follow these settings straight away.
 */

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$tr = @pg_query($con, "SELECT to_regclass('public.item_donation_settings') IS NOT NULL");
$hasTable = $tr && pg_fetch_result($tr, 0, 0) === 't';
$centres = idn_centres($con, true);
$labels = ['open' => 'Accept item donations', 'closed_message' => 'Message when closed', 'notice' => 'Notice on the form', 'pickup' => 'Offer pick-up',
           'pickup_off_message' => 'Message when pick-up is off', 'centres' => 'Centres on the form', 'pickup_centres' => 'Pick-up centres',
           'pickup_min_days' => 'Earliest pick-up', 'pickup_max_days' => 'Latest pick-up', 'max_items' => 'Most items per form',
           'conditions' => 'Conditions', 'notify_emails' => 'Staff emails'];
$msg = ''; $ok = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'save' && $hasTable) {
    $old = idn_settings($con);
    $ids = fn($k) => array_values(array_filter(array_map('intval', (array)($_POST[$k] ?? [])), fn($i) => isset($centres[(string)$i])));
    $emails = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['notify_emails'] ?? ''))))));
    $bad = array_filter($emails, fn($e) => !filter_var($e, FILTER_VALIDATE_EMAIL));
    $new = [
        'open' => !empty($_POST['open']),
        'closed_message' => mb_substr(trim((string)($_POST['closed_message'] ?? '')), 0, 400),
        'notice' => mb_substr(trim((string)($_POST['notice'] ?? '')), 0, 400),
        'pickup' => !empty($_POST['pickup']),
        'pickup_off_message' => mb_substr(trim((string)($_POST['pickup_off_message'] ?? '')), 0, 300),
        'centres' => $ids('centres'),
        'pickup_centres' => $ids('pickup_centres'),
        'pickup_min_days' => max(0, min(30, (int)($_POST['pickup_min_days'] ?? 1))),
        'pickup_max_days' => max(1, min(365, (int)($_POST['pickup_max_days'] ?? 60))),
        'max_items' => max(1, min(100, (int)($_POST['max_items'] ?? 40))),
        'conditions' => array_values(array_intersect(IDN_CONDITIONS, (array)($_POST['conditions'] ?? []))),
        'notify_emails' => $emails,
    ];
    if (count($new['centres']) === count($centres)) $new['centres'] = [];                   // all ticked = all (new centres included)
    if ($new['pickup_centres'] && !array_diff($new['centres'] ?: array_map('intval', array_keys($centres)), $new['pickup_centres'])) $new['pickup_centres'] = [];
    if ($bad) { $ok = false; $msg = 'Please check these email addresses: ' . implode(', ', $bad); }
    elseif (!$new['conditions']) { $ok = false; $msg = 'Please keep at least one condition.'; }
    elseif ($new['pickup_max_days'] <= $new['pickup_min_days']) { $ok = false; $msg = 'The latest pick-up day must be after the earliest.'; }
    elseif (!$new['open'] && $new['closed_message'] === '') { $ok = false; $msg = 'Please write the message donors will see while the form is closed.'; }
    if ($ok) {
        $changes = [];
        foreach ($new as $k => $v) if (json_encode($v) !== json_encode($old[$k] ?? null)) $changes[] = $labels[$k];
        if (!$changes) { $msg = 'Nothing changed.'; }
        else {
            $entry = json_encode([['at' => date('Y-m-d H:i:s'), 'by' => (string)$associatenumber, 'changes' => $changes]]);
            $r = pg_query_params($con, "INSERT INTO item_donation_settings (id, settings, updated_by, updated_at, history) VALUES (1, $1::jsonb, $2, now(), $3::jsonb)
                ON CONFLICT (id) DO UPDATE SET settings = EXCLUDED.settings, updated_by = EXCLUDED.updated_by, updated_at = now(),
                history = (SELECT COALESCE(jsonb_agg(x), '[]'::jsonb) FROM (SELECT x FROM jsonb_array_elements($3::jsonb || item_donation_settings.history) x LIMIT 100) t)",
                [json_encode($new, JSON_UNESCAPED_UNICODE), (string)$associatenumber, $entry]);
            if ($r) { header('Location: item_donation_settings.php?saved=1'); exit; }
            $ok = false; $msg = 'Could not save. Please try again.';
        }
    }
}

$s = $hasTable ? idn_settings($con) : idn_settings_defaults();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$ok) $s = array_merge($s, $new ?? []);   // keep what was typed
$meta = null;
if ($hasTable && ($r = pg_query($con, "SELECT updated_by, updated_at, history FROM item_donation_settings WHERE id = 1")) && pg_num_rows($r)) $meta = pg_fetch_assoc($r);
$hist = $meta ? (json_decode((string)$meta['history'], true) ?: []) : [];
$names = idn_names($con, array_merge([$meta['updated_by'] ?? ''], array_column($hist, 'by')));
$checked = fn($list, $id) => !$list || in_array((int)$id, array_map('intval', $list), true);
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
        .st-grid { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 16px; align-items: start; }
        @media (max-width: 1199px) { .st-grid { grid-template-columns: 1fr; } }
        .st-sec { padding: 16px 18px; border-bottom: 1px solid var(--rm-line); }
        .st-sec:last-of-type { border-bottom: 0; }
        .st-sec h3 { font-size: .95rem; font-weight: 700; margin: 0 0 2px; color: #1f2937; }
        .st-sec > p { font-size: .8rem; color: var(--rm-sub); margin: 0 0 12px; }
        .st-row { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 6px 0; }
        .st-row .t { font-weight: 600; font-size: .9rem; } .st-row .d { font-size: .78rem; color: var(--rm-sub); }
        .form-switch .form-check-input { width: 2.6em; height: 1.35em; cursor: pointer; }
        .st-dep { margin-top: 8px; }
        .st-dep.off { opacity: .55; }
        .st-chk { display: flex; flex-wrap: wrap; gap: 6px 18px; }
        .st-num { width: 90px; }
        .st-hist { list-style: none; padding: 0; margin: 0; font-size: .82rem; }
        .st-hist li { padding: 8px 0; border-bottom: 1px solid #eef1f5; } .st-hist li:last-child { border-bottom: 0; }
        .st-hist b { font-weight: 600; } .st-hist span { display: block; color: var(--rm-sub); font-size: .76rem; }
        .st-save { position: sticky; bottom: 0; background: #fff; border-top: 1px solid var(--rm-line); padding: 12px 18px; display: flex; gap: 10px; align-items: center; border-radius: 0 0 var(--rm-radius) var(--rm-radius); }
        .st-state { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; }
        .st-state.on { background: #e9f5ee; color: #18794e; } .st-state.off { background: #fdeeec; color: #b3261e; }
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
            <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                <a href="item_donations.php" class="btn btn-sm btn-light"><i class="bi bi-arrow-left"></i> Item donations</a>
                <span class="st-state <?= $s['open'] ? 'on' : 'off' ?>"><i class="bi bi-circle-fill" style="font-size:.5rem"></i> Form <?= $s['open'] ? 'open' : 'closed' ?></span>
                <span class="st-state <?= $s['pickup'] ? 'on' : 'off' ?>">Pick-up <?= $s['pickup'] ? 'on' : 'off' ?></span>
                <a href="https://www.rssi.in/donation-portal?items" target="_blank" rel="noopener" class="ms-auto small">See the form <i class="bi bi-box-arrow-up-right"></i></a>
            </div>
            <?php if (!$hasTable): ?><div class="alert alert-warning">Run <code>migrations/item_donations.sql</code> first – the settings table is not there yet. The form uses the defaults below.</div><?php endif; ?>
            <?php if (isset($_GET['saved'])): ?><div class="alert alert-success py-2">Saved. The donation form uses the new settings now.</div><?php endif; ?>
            <?php if ($msg !== ''): ?><div class="alert <?= $ok ? 'alert-info' : 'alert-danger' ?> py-2"><?= $h($msg) ?></div><?php endif; ?>

            <div class="st-grid">
                <form method="post" class="ui-card" id="stForm">
                    <input type="hidden" name="act" value="save">

                    <div class="st-sec">
                        <h3>Form</h3>
                        <p>Close the Items form for a while, or show a short notice at the top. Tracking and correction links keep working while it is closed.</p>
                        <div class="st-row"><div><div class="t">Accept item donations</div><div class="d">When off, donors see your message instead of the form.</div></div>
                            <div class="form-check form-switch m-0"><input class="form-check-input js-dep" type="checkbox" role="switch" name="open" value="1" data-dep="#depOpen" data-when="off" <?= $s['open'] ? 'checked' : '' ?>></div></div>
                        <div class="st-dep" id="depOpen"><label class="form-label">Message while closed</label>
                            <textarea class="form-control" name="closed_message" rows="2" maxlength="400"><?= $h($s['closed_message']) ?></textarea></div>
                        <div class="mt-3"><label class="form-label">Notice on the form <span class="ui-sub">(optional – e.g. “We currently need winter clothes and notebooks.”)</span></label>
                            <textarea class="form-control" name="notice" rows="2" maxlength="400"><?= $h($s['notice']) ?></textarea></div>
                    </div>

                    <div class="st-sec">
                        <h3>Centres on the form</h3>
                        <p>Donors choose one of these. Untick a centre that is not taking items. All ticked means every active centre, including new ones.</p>
                        <div class="st-chk">
                            <?php foreach ($centres as $id => $n): ?><div class="form-check"><input class="form-check-input js-centre" type="checkbox" name="centres[]" value="<?= $h($id) ?>" id="c<?= $h($id) ?>" <?= $checked($s['centres'], $id) ? 'checked' : '' ?>><label class="form-check-label" for="c<?= $h($id) ?>"><?= $h($n) ?></label></div><?php endforeach; ?>
                        </div>
                    </div>

                    <div class="st-sec">
                        <h3>Pick-up</h3>
                        <p>Whether donors can ask us to collect the items.</p>
                        <div class="st-row"><div><div class="t">Offer “Please pick them up”</div><div class="d">When off, the form offers drop-off only and shows your message.</div></div>
                            <div class="form-check form-switch m-0"><input class="form-check-input js-dep" type="checkbox" role="switch" name="pickup" value="1" data-dep="#depPickOn" data-dep2="#depPickOff" <?= $s['pickup'] ? 'checked' : '' ?>></div></div>
                        <div class="st-dep" id="depPickOff"><label class="form-label">Message when pick-up is off</label>
                            <input class="form-control" name="pickup_off_message" maxlength="300" value="<?= $h($s['pickup_off_message']) ?>"></div>
                        <div class="st-dep" id="depPickOn">
                            <label class="form-label">Centres that offer pick-up <span class="ui-sub">(all ticked = every centre on the form)</span></label>
                            <div class="st-chk mb-3">
                                <?php foreach ($centres as $id => $n): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="pickup_centres[]" value="<?= $h($id) ?>" id="p<?= $h($id) ?>" <?= $checked($s['pickup_centres'], $id) ? 'checked' : '' ?>><label class="form-check-label" for="p<?= $h($id) ?>"><?= $h($n) ?></label></div><?php endforeach; ?>
                            </div>
                            <div class="d-flex gap-4 flex-wrap">
                                <div><label class="form-label">Earliest pick-up</label><div class="d-flex align-items-center gap-2"><input type="number" class="form-control st-num" name="pickup_min_days" min="0" max="30" value="<?= (int)$s['pickup_min_days'] ?>"><span class="small">days from today</span></div></div>
                                <div><label class="form-label">Latest pick-up</label><div class="d-flex align-items-center gap-2"><input type="number" class="form-control st-num" name="pickup_max_days" min="1" max="365" value="<?= (int)$s['pickup_max_days'] ?>"><span class="small">days from today</span></div></div>
                            </div>
                        </div>
                    </div>

                    <div class="st-sec">
                        <h3>Items</h3>
                        <p>Limits for the item list on one form.</p>
                        <div class="d-flex gap-4 flex-wrap align-items-start">
                            <div><label class="form-label">Most items per form</label><input type="number" class="form-control st-num" name="max_items" min="1" max="100" value="<?= (int)$s['max_items'] ?>"></div>
                            <div><label class="form-label">Conditions donors can choose</label><div class="st-chk">
                                <?php foreach (IDN_CONDITIONS as $c): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="conditions[]" value="<?= $h($c) ?>" id="k<?= $h($c) ?>" <?= in_array($c, $s['conditions'], true) ? 'checked' : '' ?>><label class="form-check-label" for="k<?= $h($c) ?>"><?= $h($c) ?></label></div><?php endforeach; ?>
                            </div></div>
                        </div>
                    </div>

                    <div class="st-sec">
                        <h3>Staff emails</h3>
                        <p>These addresses get an email for every new or corrected form, with a link to review it. Leave empty for none.</p>
                        <textarea class="form-control" name="notify_emails" rows="2" placeholder="one or more addresses, separated by commas"><?= $h(implode(', ', $s['notify_emails'])) ?></textarea>
                    </div>

                    <div class="st-save">
                        <button class="btn btn-primary" id="stGo" <?= $hasTable ? '' : 'disabled' ?>><i class="bi bi-check2"></i> Save settings</button>
                        <a href="item_donation_settings.php" class="btn btn-light">Undo changes</a>
                        <span class="ui-sub ms-auto"><?= $meta && $meta['updated_at'] ? 'Last changed by ' . $h($names[$meta['updated_by']] ?? $meta['updated_by']) . ' on ' . $h(date('j M Y, g:i a', strtotime($meta['updated_at']))) : 'Using the default settings' ?></span>
                    </div>
                </form>

                <div class="ui-card">
                    <div class="ui-head"><h6>Changes</h6></div>
                    <div class="ui-pad">
                        <?php if ($hist): ?><ul class="st-hist"><?php foreach (array_slice($hist, 0, 20) as $x): ?>
                            <li><b><?= $h(implode(', ', (array)$x['changes'])) ?></b><span><?= $h($names[$x['by']] ?? $x['by']) ?> · <?= $h(date('j M Y, g:i a', strtotime($x['at']))) ?></span></li>
                        <?php endforeach; ?></ul>
                        <?php else: ?><div class="rm-empty py-3">No changes yet.</div><?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            // fields that only matter when a switch is on (or off) are dimmed otherwise
            const sync = () => document.querySelectorAll('.js-dep').forEach(sw => {
                const on = sw.checked;
                const a = document.querySelector(sw.dataset.dep), b = sw.dataset.dep2 ? document.querySelector(sw.dataset.dep2) : null;
                if (sw.dataset.when === 'off') a.classList.toggle('off', on); else a.classList.toggle('off', !on);
                if (b) b.classList.toggle('off', on);
            });
            document.querySelectorAll('.js-dep').forEach(sw => sw.addEventListener('change', sync));
            sync();
            document.getElementById('stForm').addEventListener('submit', e => {
                if (!document.querySelector('.js-centre:checked')) { e.preventDefault(); alert('Please keep at least one centre on the form.'); return; }
                const b = document.getElementById('stGo'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving…';
            });
        })();
    </script>
</body>

</html>
