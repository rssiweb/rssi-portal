<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/requirements_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Interview requirements (Admin, or roles given it in the Access Panel): what is mandatory.
 *   - Documents by qualification (marksheets), and by type of association – at application (TAP) and after joining (archive).
 *   - Interview scores that must be filled in, by type of association – technical and HR interview.
 * Stored in requirement_settings (migrations/requirement_settings.sql), read through util/requirements_util.php.
 * Every save is logged with what changed.
 */
require_once __DIR__ . '/config/menu_config.php';
$registered = (function () use ($con) {
    $r = @pg_query_params($con, "SELECT 1 FROM pages WHERE page_name = $1", ['interview_requirements.php']);
    return $r && pg_num_rows($r) > 0;
})();
if (($role ?? '') !== 'Admin' && !($registered && class_exists('MenuConfig') && MenuConfig::canAccessPage('interview_requirements.php'))) {
    http_response_code(403);
    exit('You do not have access to this page.');
}
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$ready = rq_ready($con);
$QUALS = rq_qualifications();
$EDU = rq_edu_docs();
$OTHER = rq_other_docs();
$TYPES = rq_types();
$TECH = rq_tech_fields();
$HR = rq_hr_fields();
$rules = rq_rules($con);

// ---------------------------------------------------------------- Save
$flash = '';
$flashBad = false;
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pick = function ($list, array $allowed) {
        $list = is_array($list) ? $list : [];
        return array_values(array_filter(array_keys($allowed), fn($k) => in_array($k, $list, true)));   // known keys, page order
    };
    $new = ['qual' => [], 'applicant_docs' => [], 'member_docs' => [], 'tech' => [], 'hr' => []];
    foreach ($QUALS as $i => $q) $new['qual'][$q] = $pick($_POST['qual'][$i] ?? [], $EDU);
    foreach ($TYPES as $t => $_) {
        $new['applicant_docs'][$t] = $pick($_POST['app'][$t] ?? [], $OTHER);
        $new['member_docs'][$t] = $pick($_POST['mem'][$t] ?? [], $OTHER);
        $new['tech'][$t] = $pick($_POST['tech'][$t] ?? [], $TECH);
        $new['hr'][$t] = $pick($_POST['hr'][$t] ?? [], $HR);
    }

    // what changed, in words, for the log
    $names = $EDU + $OTHER + $TECH + $HR;
    $say = fn($keys) => $keys ? implode(', ', array_map(fn($k) => $names[$k] ?? $k, $keys)) : 'nothing';
    $parts = ['qual' => 'Documents for', 'applicant_docs' => 'At application,', 'member_docs' => 'After joining,', 'tech' => 'Technical interview,', 'hr' => 'HR interview,'];
    $changes = [];
    foreach ($new as $part => $rows) {
        foreach ($rows as $key => $val) {
            $old = array_values($rules[$part][$key] ?? []);
            if ($old == $val) continue;
            $added = array_diff($val, $old);
            $removed = array_diff($old, $val);
            $changes[] = $parts[$part] . ' ' . $key . ': ' . trim(($added ? '+ ' . $say($added) : '') . ($removed ? ' − ' . $say($removed) : ''));
        }
    }
    if (!$changes) {
        $flash = 'Nothing changed.';
    } else {
        $json = json_encode($new, JSON_UNESCAPED_UNICODE);
        pg_query($con, 'BEGIN');
        $ok = pg_query_params($con, "INSERT INTO requirement_settings (id, rules, updated_by, updated_on) VALUES (1, $1::jsonb, $2, NOW())
                                     ON CONFLICT (id) DO UPDATE SET rules = EXCLUDED.rules, updated_by = EXCLUDED.updated_by, updated_on = NOW()",
            [$json, (string)$associatenumber]);
        $ok = $ok && pg_query_params($con, "INSERT INTO requirement_settings_log (changed_by, changes, rules) VALUES ($1, $2, $3::jsonb)",
            [(string)$associatenumber, implode("\n", $changes), $json]);
        if ($ok && pg_query($con, 'COMMIT')) {
            $_SESSION['rq_flash'] = count($changes) . ' change' . (count($changes) === 1 ? '' : 's') . ' saved. Every page uses the new rules from now on.';
            header('Location: interview_requirements.php');
            exit;
        }
        pg_query($con, 'ROLLBACK');
        $flash = 'The changes could not be saved. Please try again.';
        $flashBad = true;
    }
}
if (!empty($_SESSION['rq_flash'])) { $flash = $_SESSION['rq_flash']; unset($_SESSION['rq_flash']); }

$last = null;
$log = [];
if ($ready) {
    $r = pg_query($con, "SELECT s.updated_on, COALESCE(m.fullname, s.updated_by) AS who FROM requirement_settings s LEFT JOIN rssimyaccount_members m ON m.associatenumber = s.updated_by WHERE s.id = 1");
    $last = $r ? pg_fetch_assoc($r) : null;
    $r = pg_query($con, "SELECT TO_CHAR(l.changed_on, 'DD Mon YYYY, HH12:MI am') AS at, COALESCE(m.fullname, l.changed_by) AS who, l.changes
                         FROM requirement_settings_log l LEFT JOIN rssimyaccount_members m ON m.associatenumber = l.changed_by
                         ORDER BY l.changed_on DESC LIMIT 15");
    $log = $r ? (pg_fetch_all($r) ?: []) : [];
}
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
        .rq-head { display: flex; align-items: flex-start; gap: 12px; padding: 14px 16px 10px; }
        .rq-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .rq-head p { margin: 2px 0 0; font-size: .82rem; color: var(--rm-sub); }
        .rq-head .n { width: 24px; height: 24px; border-radius: 50%; background: var(--rm-brand-soft, #e8f0fe); color: var(--rm-brand, #1a56c4); font-size: .76rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex: none; margin-top: 1px; }
        .rq-wrap { overflow-x: auto; }
        table.ui-t.rq th.c, table.ui-t.rq td.c { text-align: center; width: 1%; white-space: nowrap; }
        table.ui-t.rq th.c { text-transform: none; letter-spacing: 0; font-size: .74rem; }
        table.ui-t.rq td:first-child { font-weight: 600; white-space: nowrap; }
        .rq-box { display: inline-flex; padding: 4px; cursor: pointer; margin: 0; }
        .rq-box input { width: 18px; height: 18px; margin: 0; cursor: pointer; }
        .rq-upto { min-width: 150px; }
        .rq-group th { background: #f3f6fb !important; color: #374151 !important; }
        .rq-sub { font-size: .74rem; color: var(--rm-sub); font-weight: 400; }
        .rq-bar { position: sticky; bottom: 0; z-index: 5; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; box-shadow: 0 -4px 14px rgba(15, 23, 42, .05); }
        .rq-bar .dirty { color: #8a5a00; font-size: .84rem; display: none; }
        .rq-bar.is-dirty .dirty { display: inline; }
        .rq-preview { display: grid; grid-template-columns: 240px 160px minmax(0, 1fr); gap: 12px 20px; align-items: start; padding: 0 16px 16px; }
        @media (max-width: 767px) { .rq-preview { grid-template-columns: 1fr; } }
        .rq-out .rm-pill { margin: 0 4px 4px 0; }
        .rq-out .k { font-size: .74rem; font-weight: 600; color: var(--rm-sub); margin: 6px 0 3px; }
        .rq-log li { padding: 8px 0; border-bottom: 1px solid #eef1f5; font-size: .84rem; }
        .rq-log li:last-child { border-bottom: 0; }
        .rq-log pre { margin: 4px 0 0; font: inherit; color: #4b5563; white-space: pre-wrap; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Interview requirements</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item active">Interview requirements</li></ol></nav>
        </div>

        <section class="section">
            <?php if (!$ready): ?>
                <div class="alert alert-warning">Please run <code>migrations/requirement_settings.sql</code> first. Until then the portal keeps using the built-in rules shown below.</div>
            <?php endif; ?>
            <?php if ($flash): ?><div class="alert <?= $flashBad ? 'alert-danger' : 'alert-success' ?> py-2"><?= $h($flash) ?></div><?php endif; ?>

            <p class="ui-sub mb-3">Tick what is <b>mandatory</b>. Anything not ticked can still be uploaded or filled in – it just isn't required.
                These rules are used by TAP document upload, the member document archive, Document verification, and the technical and HR interview.
                <?php if ($last): ?><br>Last changed by <?= $h($last['who']) ?> on <?= $h(date('d M Y, g:i a', strtotime($last['updated_on']))) ?>.<?php else: ?><br>Not changed yet – the portal's built-in rules apply.<?php endif; ?></p>

            <form method="post" id="rqForm">
                <!-- 1. Qualification -->
                <div class="ui-card mb-3">
                    <div class="rq-head"><span class="n">1</span><div><h2>Marksheets by qualification</h2><p>What the person declares as their highest qualification decides the marksheets they must give. Use "Up to" to tick a level and everything below it.</p></div></div>
                    <div class="rq-wrap">
                        <table class="ui-t rq">
                            <thead><tr><th>Qualification</th><th>Up to</th><?php foreach ($EDU as $k => $l): ?><th class="c"><?= $h($l) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <?php foreach ($QUALS as $i => $q): $on = $rules['qual'][$q] ?? []; ?>
                                    <tr data-qual-row>
                                        <td><?= $h($q) ?></td>
                                        <td><select class="form-select form-select-sm rq-upto" aria-label="Marksheets up to, for <?= $h($q) ?>">
                                                <option value="0">None</option>
                                                <?php $lv = 0; foreach ($EDU as $k => $l): $lv++; ?><option value="<?= $lv ?>"><?= $h($l) ?></option><?php endforeach; ?>
                                                <option value="custom" disabled>Custom</option>
                                            </select></td>
                                        <?php foreach ($EDU as $k => $l): ?>
                                            <td class="c"><label class="rq-box"><input type="checkbox" class="form-check-input" name="qual[<?= $i ?>][]" value="<?= $h($k) ?>" aria-label="<?= $h($l . ' for ' . $q) ?>" <?= in_array($k, $on, true) ? 'checked' : '' ?>></label></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 2. Type of association: documents -->
                <div class="ui-card mb-3">
                    <div class="rq-head"><span class="n">2</span><div><h2>Other documents by type of association</h2><p>Added on top of the marksheets. Applicants upload in TAP; members keep theirs in the document archive after joining.</p></div></div>
                    <div class="rq-wrap">
                        <table class="ui-t rq">
                            <thead><tr><th>Type</th><?php foreach ($OTHER as $k => $l): ?><th class="c"><?= $h($l) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <tr class="rq-group"><th colspan="<?= count($OTHER) + 1 ?>">At application <span class="rq-sub">· TAP document upload, Document verification, interviews</span></th></tr>
                                <?php foreach ($TYPES as $t => $tl): ?>
                                    <tr><td><?= $h($tl) ?></td><?php foreach ($OTHER as $k => $l): ?><td class="c"><label class="rq-box"><input type="checkbox" class="form-check-input" name="app[<?= $h($t) ?>][]" value="<?= $h($k) ?>" aria-label="<?= $h($l . ', ' . $tl . ', at application') ?>" <?= in_array($k, $rules['applicant_docs'][$t] ?? [], true) ? 'checked' : '' ?>></label></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                                <tr class="rq-group"><th colspan="<?= count($OTHER) + 1 ?>">After joining <span class="rq-sub">· member document archive</span></th></tr>
                                <?php foreach ($TYPES as $t => $tl): ?>
                                    <tr><td><?= $h($tl) ?></td><?php foreach ($OTHER as $k => $l): ?><td class="c"><label class="rq-box"><input type="checkbox" class="form-check-input" name="mem[<?= $h($t) ?>][]" value="<?= $h($k) ?>" aria-label="<?= $h($l . ', ' . $tl . ', after joining') ?>" <?= in_array($k, $rules['member_docs'][$t] ?? [], true) ? 'checked' : '' ?>></label></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 3. Interview -->
                <div class="ui-card mb-3">
                    <div class="rq-head"><span class="n">3</span><div><h2>Interview scores that must be filled in</h2><p>Unticked scores may be left blank. Ticking "Written test (RTET)" means the technical interview can't be submitted until the applicant's online test is completed.</p></div></div>
                    <div class="rq-wrap">
                        <table class="ui-t rq">
                            <thead><tr><th>Type</th><?php foreach ($TECH as $k => $l): ?><th class="c"><?= $h($l) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <tr class="rq-group"><th colspan="<?= count($TECH) + 1 ?>">Technical interview</th></tr>
                                <?php foreach ($TYPES as $t => $tl): ?>
                                    <tr><td><?= $h($tl) ?></td><?php foreach ($TECH as $k => $l): ?><td class="c"><label class="rq-box"><input type="checkbox" class="form-check-input" name="tech[<?= $h($t) ?>][]" value="<?= $h($k) ?>" aria-label="<?= $h($l . ', ' . $tl) ?>" <?= in_array($k, $rules['tech'][$t] ?? [], true) ? 'checked' : '' ?>></label></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <table class="ui-t rq mt-2">
                            <thead><tr><th>Type</th><?php foreach ($HR as $k => $l): ?><th class="c"><?= $h($l) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                                <tr class="rq-group"><th colspan="<?= count($HR) + 1 ?>">HR interview</th></tr>
                                <?php foreach ($TYPES as $t => $tl): ?>
                                    <tr><td><?= $h($tl) ?></td><?php foreach ($HR as $k => $l): ?><td class="c"><label class="rq-box"><input type="checkbox" class="form-check-input" name="hr[<?= $h($t) ?>][]" value="<?= $h($k) ?>" aria-label="<?= $h($l . ', ' . $tl) ?>" <?= in_array($k, $rules['hr'][$t] ?? [], true) ? 'checked' : '' ?>></label></td><?php endforeach; ?></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Check a person -->
                <div class="ui-card mb-3">
                    <div class="rq-head"><span class="n"><i class="bi bi-eye"></i></span><div><h2>Check what someone would need</h2><p>Updates as you tick – before you save.</p></div></div>
                    <div class="rq-preview">
                        <div><label class="form-label" for="pvQual">Qualification</label><select class="form-select form-select-sm" id="pvQual"><?php foreach ($QUALS as $i => $q): ?><option value="<?= $i ?>"><?= $h($q) ?></option><?php endforeach; ?></select></div>
                        <div><label class="form-label" for="pvType">Type</label><select class="form-select form-select-sm" id="pvType"><?php foreach ($TYPES as $t => $tl): ?><option value="<?= $h($t) ?>"><?= $h($tl) ?></option><?php endforeach; ?></select></div>
                        <div class="rq-out" id="pvOut" aria-live="polite"></div>
                    </div>
                </div>

                <div class="rq-bar mb-3" id="rqBar">
                    <button class="btn btn-primary btn-sm" <?= $ready ? '' : 'disabled' ?>><i class="bi bi-check2"></i> Save changes</button>
                    <span class="dirty"><i class="bi bi-dot"></i>Unsaved changes</span>
                    <span class="ui-sub ms-auto">Saving applies the rules everywhere straight away. Documents already uploaded stay as they are.</span>
                </div>
            </form>

            <?php if ($log): ?>
                <div class="ui-card mb-4">
                    <div class="rq-head"><span class="n"><i class="bi bi-clock-history"></i></span><div><h2>Recent changes</h2></div></div>
                    <ul class="rq-log list-unstyled px-3 pb-2 mb-0">
                        <?php foreach ($log as $l): ?><li><b><?= $h($l['who']) ?></b> <span class="ui-sub">· <?= $h($l['at']) ?></span><pre><?= $h($l['changes']) ?></pre></li><?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const form = document.getElementById('rqForm');
            const NAMES = <?= json_encode($EDU + $OTHER, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const TECH = <?= json_encode($TECH, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const HR = <?= json_encode($HR, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

            // ---- "Up to" ticks a level and everything below it; ticking by hand shows the matching level or "Custom"
            form.querySelectorAll('[data-qual-row]').forEach(row => {
                const sel = row.querySelector('.rq-upto');
                const boxes = [...row.querySelectorAll('input[type=checkbox]')];
                const sync = () => {
                    const on = boxes.map(b => b.checked);
                    const n = on.filter(Boolean).length;
                    const level = on.every((v, i) => v === (i < n));
                    sel.value = level ? String(n) : 'custom';
                };
                sel.addEventListener('change', () => { const n = +sel.value; boxes.forEach((b, i) => b.checked = i < n); sync(); changed(); });
                boxes.forEach(b => b.addEventListener('change', sync));
                sync();
            });

            // ---- unsaved changes
            const start = new FormData(form);
            const sig = fd => [...fd.entries()].map(e => e.join('=')).sort().join('&');
            const base = sig(start);
            const bar = document.getElementById('rqBar');
            let saving = false;
            function changed() { bar.classList.toggle('is-dirty', sig(new FormData(form)) !== base); preview(); }
            form.addEventListener('change', changed);
            form.addEventListener('submit', () => { saving = true; });
            window.addEventListener('beforeunload', e => { if (!saving && bar.classList.contains('is-dirty')) { e.preventDefault(); e.returnValue = ''; } });

            // ---- preview of one person
            const pick = name => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map(b => b.value);
            const pills = (keys, names, cls) => keys.length ? keys.map(k => `<span class="rm-pill ${cls}">${esc(names[k] || k)}</span>`).join('') : '<span class="ui-sub">Nothing mandatory</span>';
            function preview() {
                const q = document.getElementById('pvQual').value, t = document.getElementById('pvType').value;
                const edu = pick(`qual[${q}][]`);
                const app = [...new Set([...pick(`app[${t}][]`), ...edu])];
                const mem = [...new Set([...pick(`mem[${t}][]`), ...edu])];
                document.getElementById('pvOut').innerHTML =
                    `<div class="k">Upload at application</div>${pills(app, NAMES, 'info')}
                     <div class="k">Keep in the archive after joining</div>${pills(mem, NAMES, 'info')}
                     <div class="k">Technical interview must cover</div>${pills(pick(`tech[${t}][]`), TECH, 'muted')}
                     <div class="k">HR interview must cover</div>${pills(pick(`hr[${t}][]`), HR, 'muted')}`;
            }
            document.getElementById('pvQual').addEventListener('change', preview);
            document.getElementById('pvType').addEventListener('change', preview);
            preview();
        })();
    </script>
</body>

</html>
