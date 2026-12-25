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
date_default_timezone_set('Asia/Kolkata');

/*
 * iExplore courses (wbt) and their study materials (wbt_study_materials). Admin only.
 * Adding and editing happen on this page (wbt_add.php / wbt_update.php now just send people here).
 * Course scores are kept in wbt_status; defaulters for mandatory courses are in iexplore_defaulters.php.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
const WBT_LANGUAGES = ['English', 'Hindi', 'Bengali'];
const WBT_TYPES = ['Internal', 'External'];
const WBT_VALIDITY = ['0.5' => '6 months', '1' => '1 year', '2' => '2 years', '3' => '3 years', '5' => '5 years', '100' => 'Lifetime'];

function wbt_back(string $kind, string $msg, string $open = ''): void
{
    $_SESSION['wbt_flash'] = [$kind, $msg];
    header('Location: iexplore_admin.php' . ($open !== '' ? '?courseid_search=' . rawurlencode($open) : ''));
    exit;
}

/* ---------- Save (add or edit) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'wbt') {
    if (!$isAdmin) wbt_back('danger', 'Only admins can change courses.');
    $mode = ($_POST['mode'] ?? '') === 'add' ? 'add' : 'edit';
    $courseid = strtoupper(trim((string) ($_POST['courseid'] ?? '')));
    $coursename = trim((string) ($_POST['coursename'] ?? ''));
    $language = (string) ($_POST['language'] ?? '');
    $type = (string) ($_POST['type'] ?? '');
    $passing = trim((string) ($_POST['passingmarks'] ?? ''));
    $url = trim((string) ($_POST['url'] ?? ''));
    $validity = (string) ($_POST['validity'] ?? '');
    $mandatory = !empty($_POST['mandatory_course']) ? 'true' : 'false';

    $err = null;
    if (!preg_match('/^[A-Z0-9][A-Z0-9_\-]{1,29}$/', $courseid)) $err = 'Course ID can use letters, numbers, - and _ (2 to 30 characters).';
    elseif ($coursename === '') $err = 'Course name is required.';
    elseif (!in_array($language, WBT_LANGUAGES, true)) $err = 'Choose a language.';
    elseif (!in_array($type, WBT_TYPES, true)) $err = 'Choose a type.';
    elseif ($passing !== '' && (!is_numeric($passing) || $passing < 0 || $passing > 100)) $err = 'Mastery score must be between 0 and 100.';
    elseif (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $url)) $err = 'Enter the full course link, starting with https://';
    elseif (!array_key_exists($validity, WBT_VALIDITY)) $err = 'Choose how long the course stays valid.';

    $materials = [];
    $names = (array) ($_POST['material_name'] ?? []);
    $links = (array) ($_POST['material_link'] ?? []);
    foreach ($names as $i => $n) {
        $n = trim((string) $n);
        $l = trim((string) ($links[$i] ?? ''));
        if ($n === '' && $l === '') continue;
        if ($n === '' || !filter_var($l, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $l)) {
            $err = $err ?? 'Each study material needs a name and a full link (https://…).';
            continue;
        }
        $materials[] = [$n, $l];
    }
    if ($err) wbt_back('danger', $err, $mode === 'edit' ? $courseid : '');

    $exists = pg_fetch_result(pg_query_params($con, "SELECT COUNT(*) FROM wbt WHERE courseid = $1", [$courseid]), 0, 0) > 0;
    if ($mode === 'add' && $exists) wbt_back('danger', "A course with ID $courseid already exists. Open it from the list to edit it.");
    if ($mode === 'edit' && !$exists) wbt_back('danger', "Course $courseid was not found.");

    pg_query($con, "BEGIN");
    $vals = [date('Y-m-d H:i:s'), $courseid, $coursename, $language, $passing === '' ? null : $passing, $url, $fullname ?? $associatenumber, $validity, $type, $mandatory];
    $ok = $mode === 'add'
        ? pg_query_params($con, "INSERT INTO wbt (date, courseid, coursename, language, passingmarks, url, issuedby, validity, type, is_mandatory)
                                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)", $vals)
        : pg_query_params($con, "UPDATE wbt SET date = $1, coursename = $3, language = $4, passingmarks = $5, url = $6, issuedby = $7,
                                 validity = $8, type = $9, is_mandatory = $10 WHERE courseid = $2", $vals);
    $ok = $ok && pg_query_params($con, "DELETE FROM wbt_study_materials WHERE courseid = $1", [$courseid]);
    foreach ($materials as [$n, $l]) {
        $ok = $ok && pg_query_params($con, "INSERT INTO wbt_study_materials (courseid, material_name, link) VALUES ($1, $2, $3)", [$courseid, $n, $l]);
    }
    if (!$ok) {
        $e = pg_last_error($con);
        pg_query($con, "ROLLBACK");
        error_log('iexplore_admin save: ' . $e);
        wbt_back('danger', 'The course could not be saved. Please try again.', $mode === 'edit' ? $courseid : '');
    }
    pg_query($con, "COMMIT");
    wbt_back('success', ($mode === 'add' ? 'Course added: ' : 'Course updated: ') . $courseid . ' · ' . $coursename . '.');
}

$flash = $_SESSION['wbt_flash'] ?? null;
unset($_SESSION['wbt_flash']);

/* ---------- Data ---------- */
$courses = [];
if ($isAdmin) {
    $r = pg_query($con, "
        SELECT w.courseid, w.coursename, w.language, w.type, w.passingmarks, w.validity, w.url, w.is_mandatory, w.issuedby, w.date
        FROM wbt w
        ORDER BY w.date DESC NULLS LAST, w.courseid");
    $mats = [];
    $mr = @pg_query($con, "SELECT courseid, material_name, link FROM wbt_study_materials");
    foreach (($mr ? pg_fetch_all($mr) : []) ?: [] as $m) $mats[$m['courseid']][] = ['name' => $m['material_name'], 'link' => $m['link']];
    foreach (($r ? pg_fetch_all($r) : []) ?: [] as $c) {
        $courses[] = [
            'id' => $c['courseid'], 'name' => $c['coursename'], 'language' => $c['language'], 'type' => $c['type'],
            'passing' => $c['passingmarks'] !== null ? (float) $c['passingmarks'] : null,
            'validity' => $c['validity'] !== null ? rtrim(rtrim((string) $c['validity'], '0'), '.') : '',
            'url' => $c['url'], 'mandatory' => $c['is_mandatory'] === 't', 'by' => $c['issuedby'],
            'date' => $c['date'] ? date('d M Y', strtotime($c['date'])) : '', 'ts' => $c['date'] ? strtotime($c['date']) : 0,
            'materials' => $mats[$c['courseid']] ?? [],
        ];
    }
}
$open = strtoupper(trim((string) ($_GET['courseid_search'] ?? '')));
$cnt = ['all' => count($courses), 'mandatory' => count(array_filter($courses, fn($c) => $c['mandatory']))];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta content="width=device-width, initial-scale=1.0" name="viewport">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .wb-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
        .wb-bar .form-control { flex: 1 1 220px; max-width: 340px; }
        .wb-bar .form-select { width: auto; }
        .wb-sub { display: block; color: var(--rm-sub); font-size: .8rem; }
        .wb-row { cursor: pointer; }
        #panel { width: min(560px, 100vw); }
        #panel .offcanvas-body { padding-bottom: 16px; }
        .wb-sec { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); margin: 18px 0 8px; font-weight: 600; }
        .wb-mat { display: grid; grid-template-columns: 1fr 1.3fr auto; gap: 6px; margin-bottom: 6px; }
        .wb-foot { position: sticky; bottom: -16px; z-index: 5; margin: 20px -16px -16px; background: #fff; border-top: 1px solid var(--rm-line); padding: 12px 16px; display: flex; gap: 8px; align-items: center; box-shadow: 0 -6px 12px -10px rgba(20, 40, 80, .25); }
        .req::after { content: ' *'; color: #c0392b; }
        .was-validated .form-control:valid, .was-validated .form-select:valid { border-color: var(--rm-line, #dee2e6); background-image: none; padding-right: .75rem; box-shadow: none; }
        .was-validated .form-select:valid { background-image: var(--bs-form-select-bg-img); padding-right: 2.25rem; }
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
                <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <?php if (!$isAdmin): ?>
                <div class="card"><div class="card-body"><div class="rm-empty"><i class="bi bi-lock"></i>Only admins can manage iExplore courses. <a href="my_learning.php">Go to iExplore Learning</a></div></div></div>
            <?php else: ?>
                <div class="rm-stats">
                    <div class="rm-stat"><i class="bi bi-journal-richtext"></i><div class="k">Courses</div><div class="v"><?= $cnt['all'] ?></div><div class="n"><?= count(array_filter($courses, fn($c) => $c['type'] === 'Internal')) ?> internal · <?= count(array_filter($courses, fn($c) => $c['type'] === 'External')) ?> external</div></div>
                    <div class="rm-stat hl"><i class="bi bi-exclamation-diamond"></i><div class="k">Mandatory</div><div class="v"><?= $cnt['mandatory'] ?></div><div class="n"><a href="iexplore_defaulters.php">See who is pending</a></div></div>
                    <div class="rm-stat"><i class="bi bi-translate"></i><div class="k">Languages</div><div class="v"><?= count(array_unique(array_filter(array_column($courses, 'language')))) ?></div><div class="n"><?= $h(implode(', ', array_unique(array_filter(array_column($courses, 'language'))))) ?: '—' ?></div></div>
                    <div class="rm-stat"><i class="bi bi-paperclip"></i><div class="k">Study materials</div><div class="v"><?= array_sum(array_map(fn($c) => count($c['materials']), $courses)) ?></div><div class="n"><?= count(array_filter($courses, fn($c) => !$c['materials'])) ?> courses have none</div></div>
                </div>

                <div class="card">
                    <div class="card-body pt-3">
                        <div class="wb-bar">
                            <input type="search" class="form-control" id="q" placeholder="Search course name or ID" autocomplete="off">
                            <select class="form-select" id="fMand" aria-label="Mandatory">
                                <option value="">All courses</option>
                                <option value="1">Mandatory only</option>
                                <option value="0">Optional only</option>
                            </select>
                            <select class="form-select" id="fType" aria-label="Type">
                                <option value="">Any type</option>
                                <?php foreach (WBT_TYPES as $t): ?><option><?= $t ?></option><?php endforeach; ?>
                            </select>
                            <select class="form-select" id="fLang" aria-label="Language">
                                <option value="">Any language</option>
                                <?php foreach (WBT_LANGUAGES as $l): ?><option><?= $l ?></option><?php endforeach; ?>
                            </select>
                            <div class="ms-auto d-flex gap-2">
                                <button type="button" class="btn btn-light" id="btnCsv"><i class="bi bi-download"></i> CSV</button>
                                <button type="button" class="btn btn-primary" id="btnNew"><i class="bi bi-plus-lg"></i> New course</button>
                            </div>
                        </div>
                        <div id="grid"></div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($isAdmin): ?>
        <!-- Add / edit a course -->
        <div class="offcanvas offcanvas-end" tabindex="-1" id="panel" aria-labelledby="pTitle">
            <div class="offcanvas-header border-bottom">
                <div>
                    <h5 class="offcanvas-title" id="pTitle">Course</h5>
                    <div class="small text-muted" id="pSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
            </div>
            <div class="offcanvas-body position-relative">
                <form method="post" id="wbt" autocomplete="off" novalidate>
                    <input type="hidden" name="form-type" value="wbt">
                    <input type="hidden" name="mode" id="mode" value="edit">


                    <div class="wb-sec mt-0">Course</div>
                    <div class="row g-2">
                        <div class="col-sm-4">
                            <label class="form-label req" for="courseid">Course ID</label>
                            <input type="text" class="form-control text-uppercase" id="courseid" name="courseid" maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}" required>
                            <div class="form-text" id="idHint">Cannot be changed later.</div>
                        </div>
                        <div class="col-sm-8">
                            <label class="form-label req" for="coursename">Course name</label>
                            <input type="text" class="form-control" id="coursename" name="coursename" maxlength="200" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label req" for="url">Course link</label>
                            <div class="input-group">
                                <input type="url" class="form-control" id="url" name="url" placeholder="https://" required>
                                <a class="btn btn-light" id="urlOpen" target="_blank" rel="noopener" title="Open the link"><i class="bi bi-box-arrow-up-right"></i></a>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label req" for="language">Language</label>
                            <select class="form-select" id="language" name="language" required>
                                <option value="">Choose</option>
                                <?php foreach (WBT_LANGUAGES as $l): ?><option><?= $l ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label req" for="type">Type</label>
                            <select class="form-select" id="type" name="type" required>
                                <option value="">Choose</option>
                                <?php foreach (WBT_TYPES as $t): ?><option><?= $t ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label" for="passingmarks">Mastery score</label>
                            <div class="input-group">
                                <input type="number" class="form-control" id="passingmarks" name="passingmarks" min="0" max="100" step="0.01">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label req" for="validity">Valid for</label>
                            <select class="form-select" id="validity" name="validity" required>
                                <option value="">Choose</option>
                                <?php foreach (WBT_VALIDITY as $v => $label): ?><option value="<?= $v ?>"><?= $label ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch mt-1">
                                <input type="checkbox" class="form-check-input" id="mandatory_course" name="mandatory_course" value="1">
                                <label class="form-check-label" for="mandatory_course">Mandatory course</label>
                            </div>
                            <div class="form-text">Mandatory courses must be passed by active employees and interns, and redone when they expire. People who have not done them appear in the defaulters list.</div>
                        </div>
                    </div>

                    <div class="wb-sec d-flex justify-content-between align-items-center">Study materials <button type="button" class="btn btn-sm btn-light" id="addMat"><i class="bi bi-plus"></i> Add</button></div>
                    <div id="mats"></div>
                    <div class="small text-muted" id="matsEmpty">No study materials. They show to learners next to the course.</div>

                    <div class="small text-muted mt-3" id="pMeta"></div>

                    <div class="wb-foot">
                        <button type="submit" class="btn btn-primary" id="save"><i class="bi bi-check2"></i> Save</button>
                        <button type="button" class="btn btn-light" data-bs-dismiss="offcanvas">Cancel</button>
                        <button type="button" class="btn btn-link ms-auto" id="copyAsNew" title="Start a new course with these details"><i class="bi bi-files"></i> Copy as new</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($isAdmin): ?>
        <script src="../assets_new/js/rm-grid.js"></script>
        <script>
            (function() {
                const COURSES = <?= json_encode($courses, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
                const VALIDITY = <?= json_encode(WBT_VALIDITY) ?>;
                const esc = RMGrid.esc;
                const $ = id => document.getElementById(id);
                const fMand = $('fMand'), fType = $('fType'), fLang = $('fLang');

                const grid = RMGrid({
                    el: '#grid', rows: COURSES, key: 'id', search: '#q', pageSize: 25, empty: 'No course matches.',
                    text: c => c.id + ' ' + c.name,
                    filter: c => (!fMand.value || String(+c.mandatory) === fMand.value) && (!fType.value || c.type === fType.value) && (!fLang.value || c.language === fLang.value),
                    rowClass: () => 'wb-row',
                    columns: [
                        { label: 'Course', sort: c => c.name, html: c => `<b>${esc(c.name)}</b><span class="wb-sub">${esc(c.id)} · ${esc(c.language || '-')} · ${esc(c.type || '-')}</span>` },
                        { label: 'Mandatory', sort: c => c.mandatory ? 0 : 1, html: c => c.mandatory ? '<span class="rm-pill bad">Mandatory</span>' : '<span class="rm-pill muted">Optional</span>' },
                        { label: 'Mastery', sort: c => c.passing, html: c => c.passing !== null ? c.passing + '%' : '<span class="text-muted">—</span>', cls: 'text-nowrap' },
                        { label: 'Valid for', sort: c => +c.validity, html: c => esc(VALIDITY[c.validity] || (c.validity ? c.validity + ' yr' : '—')), cls: 'text-nowrap' },
                        { label: 'Materials', sort: c => c.materials.length, html: c => c.materials.length ? `<i class="bi bi-paperclip"></i> ${c.materials.length}` : '<span class="text-muted">—</span>' },
                        { label: 'Updated', sort: c => c.ts, desc: true, html: c => `${esc(c.date)}<span class="wb-sub">${esc(c.by || '')}</span>`, cls: 'text-nowrap' },
                        { label: '', html: c => `<a href="${esc(c.url)}" target="_blank" rel="noopener" class="btn btn-sm btn-light" title="Open the course" data-stop><i class="bi bi-box-arrow-up-right"></i></a> <button type="button" class="btn btn-sm btn-outline-primary">Edit</button>`, cls: 'text-end text-nowrap' }
                    ]
                });
                [fMand, fType, fLang].forEach(el => el.addEventListener('change', () => grid.refresh()));
                $('btnCsv').addEventListener('click', () => {
                    const cell = v => { v = String(v ?? ''); if (/^[=+@-]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
                    const lines = [['Course ID', 'Course', 'Language', 'Type', 'Mandatory', 'Mastery %', 'Valid for', 'Link', 'Materials', 'Updated', 'By']];
                    grid.visible().forEach(c => lines.push([c.id, c.name, c.language, c.type, c.mandatory ? 'Yes' : 'No', c.passing ?? '', VALIDITY[c.validity] || c.validity, c.url, c.materials.length, c.date, c.by]));
                    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(new Blob(['\uFEFF' + lines.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8;' })), download: 'iexplore_courses_' + new Date().toISOString().slice(0, 10) + '.csv' });
                    document.body.appendChild(a); a.click(); a.remove();
                });

                // ---------- panel ----------
                const panel = new bootstrap.Offcanvas($('panel'));
                const form = $('wbt');
                let dirty = false;

                function matRow(n = '', l = '') {
                    const d = document.createElement('div');
                    d.className = 'wb-mat';
                    d.innerHTML = `<input type="text" name="material_name[]" class="form-control form-control-sm" placeholder="Name, e.g. Handbook" value="${esc(n)}" maxlength="200">
                        <input type="url" name="material_link[]" class="form-control form-control-sm" placeholder="https://" value="${esc(l)}">
                        <button type="button" class="btn btn-sm btn-light" data-rm title="Remove"><i class="bi bi-x-lg"></i></button>`;
                    $('mats').appendChild(d);
                    syncMats();
                    return d;
                }
                const syncMats = () => $('matsEmpty').hidden = $('mats').children.length > 0;
                $('addMat').addEventListener('click', () => { matRow().querySelector('input').focus(); dirty = true; });
                $('mats').addEventListener('click', e => { if (e.target.closest('[data-rm]')) { e.target.closest('.wb-mat').remove(); syncMats(); dirty = true; } });

                function fill(c, mode) {
                    form.reset();
                    form.classList.remove('was-validated');
                    $('mode').value = mode;
                    $('mats').innerHTML = '';
                    const isNew = mode === 'add';
                    $('courseid').value = isNew ? '' : c.id;
                    $('courseid').readOnly = !isNew;
                    $('idHint').textContent = isNew ? 'Short and unique, e.g. C105. It cannot be changed later.' : 'The ID cannot be changed.';
                    if (c) {
                        $('coursename').value = c.name || '';
                        $('url').value = c.url || '';
                        $('language').value = c.language || '';
                        $('type').value = c.type || '';
                        $('passingmarks').value = c.passing ?? '';
                        $('validity').value = c.validity || '';
                        $('mandatory_course').checked = !!c.mandatory;
                        (c.materials || []).forEach(m => matRow(m.name, m.link));
                    }
                    syncMats();
                    $('pTitle').textContent = isNew ? (c ? 'New course (copy)' : 'New course') : c.name;
                    $('pSub').textContent = isNew ? 'Fill in the details and save.' : c.id;
                    $('pMeta').textContent = !isNew && c.date ? `Last updated ${c.date}${c.by ? ' by ' + c.by : ''}.` : '';
                    $('copyAsNew').hidden = isNew;
                    $('save').innerHTML = isNew ? '<i class="bi bi-plus-lg"></i> Add course' : '<i class="bi bi-check2"></i> Save changes';
                    urlBtn();
                    dirty = false;
                    panel.show();
                    if (isNew) setTimeout(() => $('courseid').focus(), 300);
                }
                function urlBtn() {
                    const ok = /^https?:\/\/\S+/i.test($('url').value);
                    $('urlOpen').classList.toggle('disabled', !ok);
                    $('urlOpen').href = ok ? $('url').value : '#';
                }
                $('url').addEventListener('input', urlBtn);
                form.addEventListener('input', () => dirty = true);
                $('panel').addEventListener('hide.bs.offcanvas', e => { if (dirty && !form.dataset.saving && !confirm('Close without saving your changes?')) e.preventDefault(); });

                $('btnNew').addEventListener('click', () => fill(null, 'add'));
                $('copyAsNew').addEventListener('click', () => {
                    const c = COURSES.find(x => x.id === $('courseid').value);
                    dirty = false;
                    fill(Object.assign({}, c, { mandatory: c.mandatory }), 'add');
                });
                document.getElementById('grid').addEventListener('click', e => {
                    if (e.target.closest('[data-stop]')) return;
                    const tr = e.target.closest('tr[data-key]');
                    if (tr) fill(grid.row(tr.dataset.key), 'edit');
                });
                form.addEventListener('submit', e => {
                    $('courseid').value = $('courseid').value.trim().toUpperCase();
                    // material rows: both fields or none
                    form.querySelectorAll('.wb-mat').forEach(r => {
                        const [n, l] = r.querySelectorAll('input');
                        const any = n.value.trim() || l.value.trim();
                        n.required = l.required = !!any;
                    });
                    if (!form.checkValidity()) {
                        e.preventDefault();
                        form.classList.add('was-validated');
                        form.querySelector(':invalid')?.focus();
                        return;
                    }
                    if ($('mode').value === 'add' && COURSES.some(c => c.id === $('courseid').value)) {
                        e.preventDefault();
                        alert('A course with this ID already exists. Choose another ID.');
                        return;
                    }
                    form.dataset.saving = '1';
                    $('save').disabled = true;
                    $('save').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                });

                // Open a course from the address (?courseid_search=C101), e.g. after saving
                const open = <?= json_encode($open) ?>;
                const c = open && COURSES.find(x => x.id === open);
                if (c) fill(c, 'edit');
            })();
        </script>
    <?php endif; ?>
</body>

</html>
