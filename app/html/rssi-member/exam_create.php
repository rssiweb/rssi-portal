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
 * Create exams. One page for a whole term:
 *   1. Exam – type, academic year, mode (Written / Viva) and default full marks used wherever a marks box is left blank.
 *   2. Class groups – each group is one or more classes taking the papers together (e.g. Class 4 + 5), with optional
 *      category / centre filters and students to add or leave out. Each group has its own subjects, examiner
 *      (one teacher for written and viva unless "different viva teacher" is ticked), each paper's date, full marks if they differ,
 *      and an optional paper code (can also be added later on exam_allotment.php).
 *   3. Check and create – every subject of every group becomes one exam (exams row) shared by the group's students
 *      (an exam_marks_data row each); examiners get the usual email.
 * Saving goes through exam_create_api.php. Paper codes need migrations/exam_paper_code.sql; they are unique within
 * one exam (type + year) across all subjects and classes.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$hasCode = (function () use ($con) {
    $r = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'exams' AND column_name = 'paper_code'");
    return $r && pg_num_rows($r) > 0;
})();
$classes = array_column(pg_fetch_all(pg_query($con, "SELECT DISTINCT class FROM rssimyprofile_student WHERE filterstatus = 'Active' AND class IS NOT NULL AND class <> ''")) ?: [], 'class');
natcasesort($classes);
$classes = array_values($classes);
$categories = array_column(pg_fetch_all(pg_query($con, "SELECT DISTINCT category FROM rssimyprofile_student WHERE filterstatus = 'Active' AND category IS NOT NULL AND category <> '' ORDER BY 1")) ?: [], 'category');
$centres = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$subjects = ['Hindi', 'English', 'Mathematics', 'GK', 'Hamara Parivesh', 'Computer', 'Art & Craft', 'Sulekh+Imla', 'Project', 'Bengali'];
$r = @pg_query($con, "SELECT DISTINCT subject FROM exams WHERE estatus IS DISTINCT FROM 'disabled' AND subject IS NOT NULL AND subject <> ''");
foreach (pg_fetch_all($r ?: null) ?: [] as $x) if (!in_array($x['subject'], $subjects, true)) $subjects[] = $x['subject'];
$ayStart = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$years = [$ayStart . '-' . ($ayStart + 1), ($ayStart + 1) . '-' . ($ayStart + 2)];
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
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        .ec-step { display: flex; align-items: flex-start; gap: 12px; padding: 16px 18px 8px; }
        .ec-step .n { width: 26px; height: 26px; border-radius: 50%; background: var(--rm-brand-soft, #e8f0fe); color: var(--rm-brand, #1a56c4); font-weight: 700; font-size: .82rem; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .ec-step h2 { font-size: 1.02rem; font-weight: 700; margin: 2px 0 0; color: #1f2937; }
        .ec-step p { margin: 2px 0 0; font-size: .82rem; color: var(--rm-sub); }
        .ec-body { padding: 4px 18px 18px 56px; }
        @media (max-width: 767px) { .ec-body { padding-left: 18px; } }
        .ec-chips { display: flex; gap: 6px; flex-wrap: wrap; }
        .ec-chips input { display: none; }
        .ec-chips span { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; font-size: .88rem; font-weight: 600; color: #374151; cursor: pointer; transition: all .15s; user-select: none; }
        .ec-chips input:checked + span { background: var(--rm-brand, #1a56c4); border-color: var(--rm-brand, #1a56c4); color: #fff; }
        .ec-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px 16px; }
        @media (max-width: 991px) { .ec-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .ec-defaults { background: #f7f9fc; border-radius: 12px; padding: 12px 14px; margin-top: 14px; }
        .ec-defaults .ttl { font-size: .78rem; font-weight: 700; color: #374151; margin-bottom: 8px; }
        .ec-group { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); background: #fff; margin-bottom: 14px; overflow: hidden; transition: box-shadow .2s; }
        .ec-group:focus-within { box-shadow: 0 6px 22px rgba(15, 23, 42, .06); }
        .ec-ghead { display: flex; align-items: center; gap: 10px; padding: 12px 16px; background: #fafbfd; border-bottom: 1px solid var(--rm-line); flex-wrap: wrap; }
        .ec-ghead .gt { font-weight: 700; color: #1f2937; }
        .ec-ghead .cls { flex: 1 1 280px; min-width: 220px; }
        .ec-gbody { padding: 12px 16px 14px; }
        .ec-count { font-size: .84rem; color: #374151; }
        .ec-count b { color: var(--rm-brand, #1a56c4); }
        .ec-more summary { cursor: pointer; font-size: .82rem; color: var(--rm-brand, #1a56c4); font-weight: 600; list-style: none; display: inline-block; margin: 6px 0; }
        .ec-more summary::-webkit-details-marker { display: none; }
        .ec-filters { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 6px 0 4px; }
        @media (max-width: 991px) { .ec-filters { grid-template-columns: 1fr 1fr; } }
        table.ec-subs { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .86rem; }
        table.ec-subs th { font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 6px 6px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; background: #fafbfc; }
        table.ec-subs td { padding: 6px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        table.ec-subs td.sub { font-weight: 600; padding-top: 13px; white-space: nowrap; }
        table.ec-subs .form-control, table.ec-subs .form-select { font-size: .85rem; padding: 6px 8px; }
        table.ec-subs input[type=number] { width: 78px; }
        table.ec-subs input[type=date] { width: 140px; }
        table.ec-subs input.code { width: 110px; text-transform: uppercase; }
        table.ec-subs .tch { min-width: 220px; }
        table.ec-subs .vt { font-size: .76rem; color: var(--rm-sub); margin-top: 4px; display: inline-flex; gap: 5px; align-items: center; cursor: pointer; }
        table.ec-subs .vsel { margin-top: 6px; }
        table.ec-subs .x { border: 0; background: none; color: #9aa3af; padding: 6px; border-radius: 8px; }
        table.ec-subs .x:hover { color: #b3261e; background: #fdeeec; }
        .ec-placeholder::placeholder { color: #9aa3af; }
        .ec-add { display: flex; gap: 8px; align-items: center; margin-top: 10px; flex-wrap: wrap; }
        .ec-add .form-select { max-width: 260px; }
        .ec-prefill { font-size: .8rem; color: #18794e; background: #e9f5ee; border-radius: 8px; padding: 6px 10px; margin: 8px 0 0; display: inline-block; }
        .ec-bar { position: sticky; bottom: 0; z-index: 20; background: rgba(255, 255, 255, .96); backdrop-filter: blur(6px); border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 16px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; box-shadow: 0 -6px 20px rgba(15, 23, 42, .06); }
        .ec-bar .sum { font-size: .9rem; color: #374151; }
        .ec-bar .sum b { color: #111827; }
        .ec-msg ul { margin: 6px 0 0; padding-left: 18px; font-size: .86rem; }
        .ec-done td, .ec-done th { font-size: .86rem; }
        .select2-container--bootstrap-5 .select2-selection { border-radius: 8px; min-height: 36px; font-size: .86rem; }
        .ec-err { border-color: #e5534b !important; background: #fff7f6; }
        .ec-hide { display: none !important; }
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
            <?php if (!$hasCode): ?>
                <div class="alert alert-warning py-2">Run <code>migrations/exam_paper_code.sql</code> to save paper codes. Until then exams are created without them.</div>
            <?php endif; ?>

            <div id="ecResult" class="mb-3" hidden></div>

            <form id="ecForm" autocomplete="off" onsubmit="return false">
                <!-- 1. Exam -->
                <div class="ui-card mb-3">
                    <div class="ec-step"><span class="n">1</span><div><h2>Exam</h2><p>Type, year and mode. The full marks below fill every subject – change only the ones that differ.</p></div></div>
                    <div class="ec-body">
                        <div class="ec-grid">
                            <div style="grid-column: span 2">
                                <div class="form-label">Exam type</div>
                                <div class="ec-chips">
                                    <?php foreach (['First Term', 'Half Yearly', 'Annual'] as $t): ?><label><input type="radio" name="exam_type" value="<?= $h($t) ?>"><span><?= $h($t) ?></span></label><?php endforeach; ?>
                                </div>
                            </div>
                            <div>
                                <label class="form-label" for="ecYear">Academic year</label>
                                <select class="form-select" id="ecYear"><?php foreach ($years as $i => $y): ?><option value="<?= $h($y) ?>" <?= $i === 0 ? 'selected' : '' ?>><?= $h($y) ?><?= $i === 0 ? ' (current)' : '' ?></option><?php endforeach; ?></select>
                            </div>
                            <div>
                                <div class="form-label">Exam mode</div>
                                <div class="ec-chips">
                                    <label><input type="checkbox" name="mode" value="Written" checked><span><i class="bi bi-pencil"></i>Written</span></label>
                                    <label><input type="checkbox" name="mode" value="Viva" checked><span><i class="bi bi-mic"></i>Viva</span></label>
                                </div>
                            </div>
                        </div>
                        <div class="ec-defaults">
                            <div class="ttl"><i class="bi bi-magic"></i> Full marks for every subject</div>
                            <div class="ec-grid">
                                <div data-m="Written"><label class="form-label" for="dFw">Written full marks</label><input type="number" min="1" class="form-control" id="dFw" value="80"></div>
                                <div data-m="Viva"><label class="form-label" for="dFv">Viva full marks</label><input type="number" min="1" class="form-control" id="dFv" value="20"></div>
                            </div>
                            <div class="ui-sub mt-2">Change a subject's marks only where it differs. Each paper's date is set on the subject.</div>
                        </div>
                    </div>
                </div>

                <!-- 2. Class groups -->
                <div class="ui-card mb-3">
                    <div class="ec-step"><span class="n">2</span><div><h2>Class groups</h2><p>A group is one class, or classes that sit the same papers together (e.g. Class 4 + 5). Each group gets its own subjects and examiners.</p></div></div>
                    <div class="ec-body">
                        <div id="ecGroups"></div>
                        <button type="button" class="btn btn-outline-primary" id="ecAddGroup"><i class="bi bi-plus-lg"></i> Add class group</button>
                    </div>
                </div>

                <div id="ecMsg" class="ec-msg mb-3"></div>

                <!-- 3. Check and create -->
                <div class="ec-bar mb-4">
                    <span class="sum" id="ecSum">Add a class group to start.</span>
                    <label class="form-check-label ms-auto small" id="ecConfirmWrap" hidden><input type="checkbox" class="form-check-input me-1" id="ecConfirm"> Create anyway</label>
                    <button type="button" class="btn btn-light" id="ecCheck"><i class="bi bi-check2-square"></i> Check</button>
                    <button type="button" class="btn btn-primary" id="ecCreate"><i class="bi bi-send"></i> Create exams</button>
                </div>
            </form>
        </section>
    </main>

    <!-- students of a group -->
    <div class="modal fade" id="ecStuModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="ecStuTitle">Students</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body p-0" id="ecStuBody"></div>
        </div></div>
    </div>

    <!-- add a subject that is not in the list -->
    <div class="modal fade" id="ecSubModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="ecSubForm" autocomplete="off">
            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-journal-plus"></i> Add another subject</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <label class="form-label" for="ecSubName">Subject name</label>
                <input type="text" class="form-control" id="ecSubName" maxlength="80" list="ecSubList" placeholder="e.g. Moral Science">
                <datalist id="ecSubList"><?php foreach ($subjects as $s): ?><option value="<?= $h($s) ?>"><?php endforeach; ?></datalist>
                <div class="form-check mt-2" id="ecSubGroups"><input class="form-check-input" type="checkbox" id="ecSubAll"><label class="form-check-label small" for="ecSubAll">Add to every class group</label></div>
                <div class="ui-sub mt-2">The name is saved with the exam when you create it – there is no separate subject list to maintain. Once used, it shows up in the subject list here and in Exam allotment.</div>
                <div class="text-danger small mt-2" id="ecSubErr"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Add subject</button></div>
        </form></div>
    </div>

    <template id="ecGroupTpl">
        <div class="ec-group">
            <div class="ec-ghead">
                <span class="gt">Group <span class="gno"></span></span>
                <div class="cls"><select class="form-select g-classes" multiple data-placeholder="Classes, e.g. 4 and 5 together"></select></div>
                <span class="ec-count g-count">No students yet</span>
                <button type="button" class="btn btn-sm btn-light g-copy" title="Copy this group (subjects, teachers and dates) for another class"><i class="bi bi-copy"></i></button>
                <button type="button" class="btn btn-sm btn-light text-danger g-del" title="Remove this group"><i class="bi bi-trash"></i></button>
            </div>
            <div class="ec-gbody">
                <details class="ec-more">
                    <summary><i class="bi bi-sliders"></i> Category, centre, add or leave out students</summary>
                    <div class="ec-filters">
                        <div><label class="form-label">Category</label><select class="form-select g-cats" multiple data-placeholder="Any category"></select></div>
                        <div><label class="form-label">Centre</label><select class="form-select g-centres" multiple data-placeholder="Any centre"></select></div>
                        <div><label class="form-label">Also add students</label><select class="form-select g-inc" multiple data-placeholder="Search name or ID"></select></div>
                        <div><label class="form-label">Leave out students</label><select class="form-select g-exc" multiple data-placeholder="Search name or ID"></select></div>
                    </div>
                </details>
                <div class="table-responsive">
                    <table class="ec-subs">
                        <thead><tr><th>Subject</th><th>Examiner</th><th data-m="Written">Written marks</th><th data-m="Viva">Viva marks</th><th data-m="Written">Written date</th><th data-m="Viva">Viva date</th><th>Paper code</th><th></th></tr></thead>
                        <tbody class="g-subs"></tbody>
                    </table>
                </div>
                <div class="g-prefill"></div>
                <div class="ec-add">
                    <select class="form-select form-select-sm g-pick"><option value="">Add a subject…</option></select>
                    <button type="button" class="btn btn-sm btn-light g-addall"><i class="bi bi-list-check"></i> Add all subjects</button>
                    <span class="ui-sub">Blank marks use the full marks above · set each paper's date · paper code is optional (can be added later on Exam allotment).</span>
                </div>
            </div>
        </div>
    </template>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const CLASSES = <?= json_encode($classes, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const CATS = <?= json_encode($categories, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const CENTRES = <?= json_encode(array_map(fn($c) => [(string)$c['id'], $c['name']], $centres), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const SUBJECTS = <?= json_encode($subjects, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
            const HAS_CODE = <?= $hasCode ? 'true' : 'false' ?>;
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const S2 = !!(window.jQuery && jQuery.fn.select2);
            let gSeq = 0;

            const modes = () => [...document.querySelectorAll('input[name=mode]:checked')].map(i => i.value);
            const showModes = () => {
                const m = modes();
                document.querySelectorAll('[data-m]').forEach(el => el.classList.toggle('ec-hide', !m.includes(el.dataset.m)));
                refreshPlaceholders();
            };
            document.querySelectorAll('input[name=mode]').forEach(i => i.addEventListener('change', () => { if (!modes().length) i.checked = true; showModes(); summary(); }));

            // placeholders show what a blank box will use
            function refreshPlaceholders() {
                document.querySelectorAll('.ec-group').forEach(g => {
                    g.querySelectorAll('tr.srow').forEach(tr => {
                        tr.querySelector('.fw').placeholder = $('dFw').value || '–';
                        tr.querySelector('.fv').placeholder = $('dFv').value || '–';
                        const dw = tr.querySelector('.dw'), dv = tr.querySelector('.dv');
                        dw.classList.toggle('ec-err', !!tr._checked && !dw.value); dv.classList.toggle('ec-err', !!tr._checked && !dv.value);
                    });
                });
            }
            ['dFw', 'dFv'].forEach(id => $(id).addEventListener('input', refreshPlaceholders));

            function s2(el, opts) {
                if (!S2) return;
                jQuery(el).select2(Object.assign({ theme: 'bootstrap-5', width: '100%', placeholder: el.dataset.placeholder || '', allowClear: true }, opts || {}));
            }
            const stuAjax = { url: 'fetch_students.php?isActive=true', dataType: 'json', delay: 250, data: p => ({ q: p.term }), processResults: d => ({ results: d.results || [] }), cache: true };
            const tchAjax = { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: p => ({ q: p.term, isShiftPlanner: true }), processResults: d => ({ results: d.results || [] }), cache: true };
            const val = el => S2 ? (jQuery(el).val() || []) : [...el.selectedOptions].map(o => o.value);

            function teacherSelect(cls, pre) {
                const s = document.createElement('select');
                s.className = 'form-select ' + cls;
                s.dataset.placeholder = 'Search teacher';
                if (pre) s.append(new Option(pre.text, pre.id, true, true));
                return s;
            }

            function addSubject(g, name, pre) {
                const body = g.querySelector('.g-subs');
                if ([...body.querySelectorAll('tr.srow')].some(tr => tr.dataset.subject.toLowerCase() === name.toLowerCase())) return;
                pre = pre || {};
                const tr = document.createElement('tr');
                tr.className = 'srow'; tr.dataset.subject = name;
                tr.innerHTML = `<td class="sub">${esc(name)}</td>
                    <td class="tch"><div class="w"></div><label class="vt"><input type="checkbox" class="form-check-input m-0 vtog"> Different viva teacher</label><div class="vsel" hidden></div></td>
                    <td data-m="Written"><input type="number" min="1" class="form-control fw ec-placeholder" value="${pre.fw ?? ''}"></td>
                    <td data-m="Viva"><input type="number" min="1" class="form-control fv ec-placeholder" value="${pre.fv ?? ''}"></td>
                    <td data-m="Written"><input type="date" class="form-control dw" required></td>
                    <td data-m="Viva"><input type="date" class="form-control dv" required></td>
                    <td><input type="text" class="form-control code" maxlength="40" placeholder="Optional" ${HAS_CODE ? '' : 'disabled title="Run migrations/exam_paper_code.sql first"'}></td>
                    <td><button type="button" class="x" title="Remove subject" aria-label="Remove ${esc(name)}"><i class="bi bi-x-lg"></i></button></td>`;
                const w = teacherSelect('tw', pre.written), v = teacherSelect('tv', pre.viva && (!pre.written || pre.viva.id !== pre.written.id) ? pre.viva : null);
                tr.querySelector('.w').append(w); tr.querySelector('.vsel').append(v);
                if (pre.viva && pre.written && pre.viva.id !== pre.written.id) { tr.querySelector('.vtog').checked = true; tr.querySelector('.vsel').hidden = false; }
                body.append(tr);
                s2(w, { ajax: tchAjax, minimumInputLength: 2 }); s2(v, { ajax: tchAjax, minimumInputLength: 2 });
                tr.querySelector('.vtog').addEventListener('change', e => { tr.querySelector('.vsel').hidden = !e.target.checked; });
                tr.querySelector('.x').addEventListener('click', () => { tr.remove(); pickList(g); summary(); });
                tr.querySelectorAll('input').forEach(i => i.addEventListener('input', refreshPlaceholders));
                showModes(); pickList(g); summary();
            }
            function pickList(g) {
                const used = [...g.querySelectorAll('tr.srow')].map(tr => tr.dataset.subject.toLowerCase());
                const sel = g.querySelector('.g-pick');
                sel.innerHTML = '<option value="">Add a subject…</option>' + SUBJECTS.filter(s => !used.includes(s.toLowerCase())).map(s => `<option>${esc(s)}</option>`).join('') + '<option value="__other">Other subject…</option>';
            }

            // students the group picks (live count)
            function groupFilter(g) {
                return { classes: val(g.querySelector('.g-classes')), categories: val(g.querySelector('.g-cats')), centres: val(g.querySelector('.g-centres')),
                         include: val(g.querySelector('.g-inc')), exclude: val(g.querySelector('.g-exc')) };
            }
            const qs = f => Object.entries(f).flatMap(([k, a]) => a.map(v => encodeURIComponent(k) + '[]=' + encodeURIComponent(v))).join('&');
            function countStudents(g) {
                const f = groupFilter(g), el = g.querySelector('.g-count');
                g._n = 0;
                if (!f.classes.length && !f.categories.length && !f.centres.length && !f.include.length) { el.textContent = 'No students yet'; summary(); return; }
                el.textContent = 'Counting…';
                const my = (g._req = (g._req || 0) + 1);
                fetch('exam_create_api.php?action=students&' + qs(f), { credentials: 'same-origin' }).then(r => r.json()).then(d => {
                    if (my !== g._req) return;
                    if (!d.ok) { el.textContent = d.message || "Couldn't count"; return; }
                    g._n = d.n; g._stu = d.students;
                    const parts = Object.entries(d.by_class).map(([c, n]) => `${/^class/i.test(c) ? '' : 'Class '}${esc(c)}: ${n}`).join(' · ');
                    el.innerHTML = d.n ? `<b>${d.n}</b> students${parts ? ' <span class="ui-sub">(' + parts + ')</span>' : ''} · <a href="#" class="g-view">view</a>` : '<span class="text-danger">No active students match</span>';
                    summary();
                }).catch(() => { if (my === g._req) el.textContent = "Couldn't count"; });
            }

            // subjects, examiners and full marks used last time by these classes
            function prefill(g, force) {
                const cls = val(g.querySelector('.g-classes')), box = g.querySelector('.g-prefill');
                if (!cls.length || (!force && g.querySelector('tr.srow'))) return;
                fetch('exam_create_api.php?action=prefill&' + qs({ classes: cls }), { credentials: 'same-origin' }).then(r => r.json()).then(d => {
                    if (!d.ok || !d.subjects.length || (!force && g.querySelector('tr.srow'))) return;
                    const take = d.subjects.filter(s => s.in_last);
                    (take.length ? take : d.subjects).forEach(s => addSubject(g, s.subject, { written: s.written, viva: s.viva,
                        fw: s.fw && +s.fw !== +$('dFw').value ? s.fw : '', fv: s.fv && +s.fv !== +$('dFv').value ? s.fv : '' }));
                    box.innerHTML = d.last ? `<div class="ec-prefill"><i class="bi bi-arrow-repeat"></i> Subjects and examiners filled in from ${esc(d.last.exam_type)} ${esc(d.last.academic_year)} – check and change as needed.</div>` : '';
                });
            }

            // "Other subject…": a subject not in the list. Nothing is saved as a subject on its own – the name is stored on the
            // exam when it is created, and from then on it appears in this list (the list = usual subjects + every subject used before).
            let subjFor = null;
            function openSubjectModal(g) {
                subjFor = g;
                $('ecSubName').value = ''; $('ecSubErr').textContent = ''; $('ecSubAll').checked = false;
                $('ecSubGroups').hidden = document.querySelectorAll('.ec-group').length < 2;
                if (window.bootstrap) { bootstrap.Modal.getOrCreateInstance($('ecSubModal')).show(); setTimeout(() => $('ecSubName').focus(), 300); }
            }
            $('ecSubForm').addEventListener('submit', e => {
                e.preventDefault();
                const name = $('ecSubName').value.trim().replace(/\s+/g, ' ');
                if (!name) { $('ecSubErr').textContent = 'Type the subject name.'; return; }
                const known = SUBJECTS.find(x => x.toLowerCase() === name.toLowerCase());
                const nm = known || name;
                if (!known) SUBJECTS.push(nm);
                (($('ecSubAll').checked) ? [...document.querySelectorAll('.ec-group')] : [subjFor]).forEach(g => addSubject(g, nm));
                document.querySelectorAll('.ec-group').forEach(pickList);
                bootstrap.Modal.getOrCreateInstance($('ecSubModal')).hide();
            });

            function addGroup(copyFrom) {
                const g = $('ecGroupTpl').content.firstElementChild.cloneNode(true);
                g.dataset.id = ++gSeq;
                $('ecGroups').append(g);
                const fill = (sel, list) => list.forEach(x => sel.append(Array.isArray(x) ? new Option(x[1], x[0]) : new Option(x, x)));
                fill(g.querySelector('.g-classes'), CLASSES); fill(g.querySelector('.g-cats'), CATS); fill(g.querySelector('.g-centres'), CENTRES);
                s2(g.querySelector('.g-classes'), { closeOnSelect: false }); s2(g.querySelector('.g-cats')); s2(g.querySelector('.g-centres'));
                s2(g.querySelector('.g-inc'), { ajax: stuAjax, minimumInputLength: 2 }); s2(g.querySelector('.g-exc'), { ajax: stuAjax, minimumInputLength: 2 });
                const onF = () => countStudents(g);
                ['.g-cats', '.g-centres', '.g-inc', '.g-exc'].forEach(c => S2 ? jQuery(g.querySelector(c)).on('change', onF) : g.querySelector(c).addEventListener('change', onF));
                const onC = () => { countStudents(g); prefill(g, false); };
                S2 ? jQuery(g.querySelector('.g-classes')).on('change', onC) : g.querySelector('.g-classes').addEventListener('change', onC);
                g.querySelector('.g-del').addEventListener('click', () => { if (!g.querySelector('tr.srow') || confirm('Remove this class group?')) { g.remove(); renumber(); summary(); } });
                g.querySelector('.g-copy').addEventListener('click', () => addGroup(g));
                g.querySelector('.g-pick').addEventListener('change', e => {
                    const v = e.target.value;
                    e.target.value = '';
                    if (v === '__other') openSubjectModal(g);
                    else if (v) addSubject(g, v);
                });
                g.querySelector('.g-addall').addEventListener('click', () => SUBJECTS.forEach(s => addSubject(g, s)));
                g.addEventListener('click', e => { if (e.target.closest('.g-view')) { e.preventDefault(); showStudents(g); } });
                if (copyFrom) {   // same subjects, teachers, marks, dates and codes cleared (codes must differ)
                    copyFrom.querySelectorAll('tr.srow').forEach(tr => {
                        const opt = sel => { const o = tr.querySelector(sel).selectedOptions[0]; return o && o.value ? { id: o.value, text: o.textContent } : null; };
                        const vt = tr.querySelector('.vtog').checked ? opt('.tv') : null;
                        addSubject(g, tr.dataset.subject, { written: opt('.tw'), viva: vt, fw: tr.querySelector('.fw').value, fv: tr.querySelector('.fv').value });
                        const nr = [...g.querySelectorAll('tr.srow')].pop();
                        nr.querySelector('.dw').value = tr.querySelector('.dw').value; nr.querySelector('.dv').value = tr.querySelector('.dv').value;
                    });
                    g.querySelector('.g-prefill').innerHTML = '<div class="ec-prefill"><i class="bi bi-copy"></i> Copied from Group ' + esc(copyFrom.querySelector('.gno').textContent) + ' (subjects, examiners and dates) – choose the classes and change what differs.</div>';
                }
                pickList(g); renumber(); showModes(); summary();
                g.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            function renumber() { document.querySelectorAll('.ec-group').forEach((g, i) => g.querySelector('.gno').textContent = i + 1); }
            $('ecAddGroup').addEventListener('click', () => addGroup());

            function showStudents(g) {
                $('ecStuTitle').textContent = 'Group ' + g.querySelector('.gno').textContent + ' – ' + g._n + ' students';
                $('ecStuBody').innerHTML = '<table class="ui-t"><thead><tr><th>ID</th><th>Name</th><th>Class</th><th>Category</th></tr></thead><tbody>' +
                    (g._stu || []).map(s => `<tr><td>${esc(s[0])}</td><td>${esc(s[1])}</td><td>${esc(s[2])}</td><td>${esc(s[3])}</td></tr>`).join('') + '</tbody></table>' +
                    (g._n > (g._stu || []).length ? `<div class="ui-sub p-3">Showing the first ${(g._stu || []).length}.</div>` : '');
                if (window.bootstrap) bootstrap.Modal.getOrCreateInstance($('ecStuModal')).show();
            }

            function summary() {
                const gs = [...document.querySelectorAll('.ec-group')];
                const papers = gs.reduce((a, g) => a + g.querySelectorAll('tr.srow').length, 0), stu = gs.reduce((a, g) => a + (g._n || 0), 0);
                $('ecSum').innerHTML = gs.length ? `<b>${gs.length}</b> group${gs.length > 1 ? 's' : ''} · <b>${papers}</b> paper${papers === 1 ? '' : 's'} · <b>${stu}</b> students` : 'Add a class group to start.';
                $('ecConfirmWrap').hidden = true; $('ecConfirm').checked = false;
            }

            // the plan sent to the server: blanks resolved to the defaults
            function plan() {
                const m = modes(), t = document.querySelector('input[name=exam_type]:checked');
                return {
                    exam_type: t ? t.value : '', academic_year: $('ecYear').value, modes: m, confirm: $('ecConfirm').checked,
                    groups: [...document.querySelectorAll('.ec-group')].map(g => Object.assign(groupFilter(g), {
                        subjects: [...g.querySelectorAll('tr.srow')].map(tr => ({
                            subject: tr.dataset.subject,
                            examiner: tr.querySelector('.tw').value || '',
                            viva_teacher: tr.querySelector('.vtog').checked ? (tr.querySelector('.tv').value || '') : '',
                            fw: tr.querySelector('.fw').value || $('dFw').value, fv: tr.querySelector('.fv').value || $('dFv').value,
                            dw: tr.querySelector('.dw').value,
                            dv: tr.querySelector('.dv').value,
                            code: tr.querySelector('.code').value.trim()
                        }))
                    }))
                };
            }
            function msg(kind, html) { $('ecMsg').innerHTML = html ? `<div class="alert alert-${kind} py-2 mb-0">${html}</div>` : ''; if (html) $('ecMsg').scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
            function send(action) {
                const btns = [$('ecCheck'), $('ecCreate')]; btns.forEach(b => b.disabled = true);
                const was = $('ecCreate').innerHTML;
                if (action === 'create') $('ecCreate').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Creating…';
                return fetch('exam_create_api.php?action=' + action, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Exam': '1' }, body: JSON.stringify(plan()) })
                    .then(r => r.json().catch(() => ({ ok: false, message: 'Unexpected answer from the server.' })))
                    .finally(() => { btns.forEach(b => b.disabled = false); $('ecCreate').innerHTML = was; });
            }
            function showProblems(d) {
                if (d.errors) msg('danger', '<b>' + esc(d.message) + '</b><ul>' + d.errors.slice(0, 25).map(e => `<li>${esc(e)}</li>`).join('') + '</ul>' + (d.errors.length > 25 ? `<div>…and ${d.errors.length - 25} more.</div>` : ''));
                else msg('danger', esc(d.message || 'Something went wrong.'));
            }
            function sumLine(s) { return `${s.exams} paper${s.exams === 1 ? '' : 's'} for ${s.students} students in ${s.groups} group${s.groups > 1 ? 's' : ''}`; }
            $('ecCheck').addEventListener('click', () => send('check').then(d => {
                if (!d.ok) return showProblems(d);
                if (d.warnings.length) { $('ecConfirmWrap').hidden = false; msg('warning', '<b>Ready to create ' + esc(sumLine(d.summary)) + ', but:</b><ul>' + d.warnings.map(w => `<li>${esc(w)}</li>`).join('') + '</ul>Tick “Create anyway” if that is intended.'); }
                else msg('success', '<i class="bi bi-check-circle"></i> All good – ready to create ' + esc(sumLine(d.summary)) + '.');
            }));
            $('ecCreate').addEventListener('click', () => send('create').then(d => {
                if (!d.ok) return showProblems(d);
                if (d.checked) { $('ecConfirmWrap').hidden = false; msg('warning', '<b>Not created yet:</b><ul>' + d.warnings.map(w => `<li>${esc(w)}</li>`).join('') + '</ul>Tick “Create anyway” and press Create again if that is intended.'); return; }
                msg('', '');
                const t = document.querySelector('input[name=exam_type]:checked').value, y = $('ecYear').value;
                $('ecResult').hidden = false;
                $('ecResult').innerHTML = `<div class="ui-card ec-done"><div class="ec-step"><span class="n" style="background:#e9f5ee;color:#18794e"><i class="bi bi-check-lg"></i></span><div><h2>${d.created.length} exam paper${d.created.length === 1 ? '' : 's'} created</h2>
                    <p>${esc(t)} ${esc(y)} · ${d.summary.students} students · ${d.mailed} email${d.mailed === 1 ? '' : 's'} sent to examiners</p></div>
                    <a class="btn btn-sm btn-outline-primary ms-auto" href="exam_allotment.php?exam_type=${encodeURIComponent(t)}&academic_year=${encodeURIComponent(y)}">Open Exam allotment</a></div>
                    <div class="table-responsive px-3 pb-3"><table class="ui-t"><thead><tr><th>Group</th><th>Classes</th><th>Subject</th><th>Paper code</th><th class="num">Students</th><th>Exam ID</th></tr></thead><tbody>
                    ${d.created.map(c => `<tr><td>${esc(c.group.replace(/ \\(.*\\)$/, ''))}</td><td>${esc(c.classes)}</td><td>${esc(c.subject)}</td><td>${esc(c.code || '–')}</td><td class="num">${c.students}</td><td><a href="exam_marks_upload.php?exam_id=${encodeURIComponent(c.exam_id)}">${esc(c.exam_id)}</a></td></tr>`).join('')}
                    </tbody></table></div></div>`;
                $('ecForm').hidden = true;
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }));

            showModes();
            addGroup();
        })();
    </script>
</body>

</html>
