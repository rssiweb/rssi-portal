<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include __DIR__ . "/defaulters_query.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * Mandatory iExplore courses that active staff have not passed (Pending) or whose validity ran out (Expired).
 * One row per person; reminders go through notify_defaulters.php (email with the supervisor in copy, or WhatsApp).
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

$result = pg_query_params($con, getDefaulterQuery(), [null]);
$rows = $result ? (pg_fetch_all($result) ?: []) : [];

$people = [];
$courses = [];
foreach ($rows as $r) {
    $id = $r['associatenumber'];
    if (!isset($people[$id])) {
        $people[$id] = [
            'id' => $id, 'name' => $r['fullname'], 'email' => $r['email'] ?: '', 'phone' => $r['phone'] ?: '',
            'sup' => $r['supervisor_email'] ?: '', 'courses' => [], 'pending' => 0, 'expired' => 0,
        ];
    }
    $people[$id]['courses'][] = ['id' => $r['courseid'], 'name' => $r['coursename'], 'status' => $r['status'], 'expired_on' => $r['expired_on']];
    $people[$id][$r['status'] === 'Expired' ? 'expired' : 'pending']++;
    $cid = $r['courseid'];
    if (!isset($courses[$cid])) $courses[$cid] = ['id' => $cid, 'name' => $r['coursename'], 'pending' => 0, 'expired' => 0];
    $courses[$cid][$r['status'] === 'Expired' ? 'expired' : 'pending']++;
}
$people = array_values($people);
usort($courses, fn($a, $b) => ($b['pending'] + $b['expired']) <=> ($a['pending'] + $a['expired']));

$mandatory = 0;
$mr = @pg_query($con, "SELECT COUNT(*) FROM wbt WHERE is_mandatory = TRUE");
if ($mr) $mandatory = (int) pg_fetch_result($mr, 0, 0);
$totPending = array_sum(array_column($people, 'pending'));
$totExpired = array_sum(array_column($people, 'expired'));
$noContact = count(array_filter($people, fn($p) => $p['email'] === '' && $p['phone'] === ''));
$preselect = (string) ($_GET['associateId'] ?? '');
?>
<!doctype html>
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
    <meta name="viewport" content="width=device-width, initial-scale=1">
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
        .df-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
        .df-bar .form-control { flex: 1 1 220px; max-width: 340px; }
        .df-bar .form-select { width: auto; max-width: 260px; }
        .df-sel { display: none; align-items: center; gap: 8px; background: var(--rm-brand-soft); border: 1px solid #cfdcf8; border-radius: 10px; padding: 6px 10px; margin-bottom: 10px; font-size: .88rem; }
        .df-sel.on { display: flex; flex-wrap: wrap; }
        .df-c { display: inline-flex; align-items: center; gap: 4px; border-radius: 999px; padding: 1px 9px; font-size: .76rem; margin: 2px 4px 2px 0; border: 1px solid var(--rm-line); background: #fff; white-space: nowrap; }
        .df-c.exp { border-color: #f3d3a5; background: var(--rm-warn-soft, #fff7e8); color: #8a5a10; }
        .df-c.pen { border-color: #f1c4c4; background: var(--rm-bad-soft, #fdeeee); color: #a12b2b; }
        .df-sub { display: block; color: var(--rm-sub); font-size: .8rem; white-space: nowrap; }
        .df-ct i { margin-right: 8px; }
        .df-ct .no { color: #c0c6d0; }
        .df-courses { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; }
        .df-course { border: 1px solid var(--rm-line); border-radius: 10px; padding: 10px 12px; cursor: pointer; background: #fff; text-align: left; }
        .df-course:hover, .df-course.on { border-color: var(--rm-brand); background: var(--rm-brand-soft); }
        .df-course .t { font-weight: 600; font-size: .9rem; }
        .df-course .s { font-size: .78rem; color: var(--rm-sub); }
        .df-split { display: flex; height: 6px; border-radius: 4px; overflow: hidden; background: #eef1f6; margin-top: 6px; }
        .df-split i { display: block; height: 100%; }
        #previewFrame { width: 100%; height: 420px; border: 1px solid var(--rm-line); border-radius: 8px; }
        #waPreview { white-space: pre-wrap; background: #e7f8dc; padding: 12px; border-radius: 10px; max-height: 420px; overflow: auto; font-size: .9rem; }
        .df-prog { height: 6px; border-radius: 4px; background: #eef1f6; overflow: hidden; }
        .df-prog i { display: block; height: 100%; background: var(--rm-brand); width: 0; transition: width .2s; }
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
            <div class="rm-stats">
                <div class="rm-stat hl"><i class="bi bi-people"></i><div class="k">People to remind</div><div class="v"><?= count($people) ?></div><div class="n">Active staff and interns</div></div>
                <div class="rm-stat"><i class="bi bi-hourglass-split"></i><div class="k">Not yet passed</div><div class="v"><?= (int) $totPending ?></div><div class="n">Course–person pairs</div></div>
                <div class="rm-stat"><i class="bi bi-calendar-x"></i><div class="k">Expired</div><div class="v"><?= (int) $totExpired ?></div><div class="n">Passed before, validity ended</div></div>
                <div class="rm-stat"><i class="bi bi-journal-check"></i><div class="k">Mandatory courses</div><div class="v"><?= (int) $mandatory ?></div><div class="n"><a href="iexplore_admin.php">Manage courses</a></div></div>
            </div>

            <?php if ($courses): ?>
                <div class="card">
                    <div class="card-body pt-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title m-0 p-0">By course</h5>
                            <span class="small text-muted"><span class="df-c pen">Not passed</span><span class="df-c exp">Expired</span> Click a course to see who it is.</span>
                        </div>
                        <div class="df-courses" id="courseBox">
                            <?php foreach ($courses as $c):
                                $t = $c['pending'] + $c['expired']; ?>
                                <button type="button" class="df-course" data-course="<?= $h($c['id']) ?>">
                                    <div class="t"><?= $h($c['name']) ?></div>
                                    <div class="s"><?= $h($c['id']) ?> · <b><?= $t ?></b> <?= $t == 1 ? 'person' : 'people' ?> (<?= (int) $c['pending'] ?> not passed, <?= (int) $c['expired'] ?> expired)</div>
                                    <div class="df-split"><i style="width:<?= $t ? round($c['pending'] * 100 / $t) : 0 ?>%;background:#e57373"></i><i style="width:<?= $t ? round($c['expired'] * 100 / $t) : 0 ?>%;background:#f0b35a"></i></div>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-body pt-3">
                    <div id="notifyAlert"></div>
                    <div class="df-bar">
                        <input type="search" class="form-control" id="q" placeholder="Search name, ID or course" autocomplete="off">
                        <select class="form-select" id="fCourse" aria-label="Course">
                            <option value="">All courses</option>
                            <?php foreach ($courses as $c): ?><option value="<?= $h($c['id']) ?>"><?= $h($c['name']) ?></option><?php endforeach; ?>
                        </select>
                        <select class="form-select" id="fStatus" aria-label="Status">
                            <option value="">Not passed or expired</option>
                            <option value="Pending">Has courses not passed</option>
                            <option value="Expired">Has expired courses</option>
                        </select>
                        <div class="ms-auto d-flex gap-2">
                            <button type="button" class="btn btn-light" id="btnCsv"><i class="bi bi-download"></i> CSV</button>
                            <a href="my_learning.php" class="btn btn-light"><i class="bi bi-mortarboard"></i> iExplore Learning</a>
                        </div>
                    </div>
                    <div class="df-sel" id="selBar">
                        <b id="selCount">0 selected</b>
                        <button type="button" class="btn btn-sm btn-primary" id="btnBulk"><i class="bi bi-envelope"></i> Email selected</button>
                        <button type="button" class="btn btn-sm btn-light" id="btnClear">Clear</button>
                        <span class="text-muted small">Each person gets their own email, with their supervisor in copy.</span>
                    </div>
                    <div id="grid"></div>
                    <?php if ($noContact): ?><div class="small text-muted mt-2"><i class="bi bi-exclamation-circle"></i> <?= $noContact ?> <?= $noContact == 1 ? 'person has' : 'people have' ?> no email or phone on file.</div><?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <!-- Preview -->
    <div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="previewTitle">Preview</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="previewWarning" class="alert alert-warning d-none"></div>
                    <div id="previewMeta" class="mb-3 small"></div>
                    <iframe id="previewFrame" sandbox="" class="d-none" title="Email preview"></iframe>
                    <div id="waPreview" class="d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmSend">Send</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk email -->
    <div class="modal fade" id="bulkModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Email reminders</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" id="bulkX"></button>
                </div>
                <div class="modal-body">
                    <p id="bulkIntro" class="mb-2"></p>
                    <div class="df-prog mb-2"><i id="bulkBar"></i></div>
                    <div class="small" id="bulkLog" style="max-height:240px;overflow:auto"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal" id="bulkCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="bulkGo"><i class="bi bi-send"></i> Send</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script src="../assets_new/js/rm-grid.js"></script>
    <script>
        (function() {
            const PEOPLE = <?= json_encode($people, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
            const esc = RMGrid.esc;
            const fCourse = document.getElementById('fCourse'), fStatus = document.getElementById('fStatus');
            const fmt = d => d ? new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '';

            const chip = c => `<span class="df-c ${c.status === 'Expired' ? 'exp' : 'pen'}" title="${esc(c.id)}${c.status === 'Expired' ? ' · expired ' + esc(fmt(c.expired_on)) : ' · not passed yet'}">${esc(c.name)}${c.status === 'Expired' ? ' <i class="bi bi-calendar-x"></i>' : ''}</span>`;
            const grid = RMGrid({
                el: '#grid', rows: PEOPLE, key: 'id', select: true, search: '#q', pageSize: 25,
                empty: 'Nobody matches. If the list is empty, everyone is up to date.',
                text: p => p.name + ' ' + p.id + ' ' + p.courses.map(c => c.name + ' ' + c.id).join(' '),
                filter: p => (!fCourse.value || p.courses.some(c => c.id === fCourse.value)) && (!fStatus.value || p.courses.some(c => c.status === fStatus.value)),
                columns: [
                    { label: 'Person', sort: p => p.name, html: p => `<b>${esc(p.name)}</b><span class="df-sub">${esc(p.id)}</span>`, cls: 'text-nowrap' },
                    { label: 'Courses to complete', html: p => p.courses.map(chip).join('') },
                    { label: 'Total', sort: p => p.courses.length, desc: true, html: p => `<b>${p.courses.length}</b><span class="df-sub">${p.expired ? p.expired + ' expired' : ''}</span>`, cls: 'text-center' },
                    { label: 'Contact', html: p => `<span class="df-ct"><i class="bi bi-envelope ${p.email ? '' : 'no'}" title="${esc(p.email || 'No email')}"></i><i class="bi bi-telephone ${p.phone ? '' : 'no'}" title="${esc(p.phone || 'No phone')}"></i></span>` },
                    {
                        label: '', cls: 'text-end text-nowrap', html: p =>
                            `<button type="button" class="btn btn-sm btn-outline-primary" data-n="email" data-id="${esc(p.id)}" ${p.email ? '' : 'disabled'} title="Email reminder"><i class="bi bi-envelope"></i> Email</button> ` +
                            `<button type="button" class="btn btn-sm btn-outline-success" data-n="whatsapp" data-id="${esc(p.id)}" ${p.phone ? '' : 'disabled'} title="WhatsApp reminder"><i class="bi bi-whatsapp"></i></button>`
                    }
                ],
                onChange: g => {
                    const n = g.selected.size;
                    document.getElementById('selBar').classList.toggle('on', n > 0);
                    document.getElementById('selCount').textContent = n + ' selected';
                }
            });
            [fCourse, fStatus].forEach(el => el.addEventListener('change', () => {
                document.querySelectorAll('.df-course').forEach(b => b.classList.toggle('on', b.dataset.course === fCourse.value));
                grid.refresh();
            }));
            document.getElementById('courseBox')?.addEventListener('click', e => {
                const b = e.target.closest('[data-course]');
                if (!b) return;
                fCourse.value = fCourse.value === b.dataset.course ? '' : b.dataset.course;
                fCourse.dispatchEvent(new Event('change'));
                document.getElementById('grid').scrollIntoView({ behavior: 'smooth', block: 'start' });
            });
            document.getElementById('btnClear').addEventListener('click', () => grid.clearSelection());
            document.getElementById('btnCsv').addEventListener('click', () => {
                const lines = [['Associate number', 'Name', 'Course ID', 'Course', 'Status', 'Expired on', 'Email', 'Phone']];
                grid.visible().forEach(p => p.courses.forEach(c => lines.push([p.id, p.name, c.id, c.name, c.status === 'Expired' ? 'Expired' : 'Not passed', c.expired_on || '', p.email, p.phone])));
                const cell = v => { v = String(v ?? ''); if (/^[=+@-]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
                const blob = new Blob(['\uFEFF' + lines.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8;' });
                const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: 'mandatory_course_defaulters_' + new Date().toISOString().slice(0, 10) + '.csv' });
                document.body.appendChild(a); a.click(); a.remove();
            });

            function showAlert(cls, text) {
                document.getElementById('notifyAlert').innerHTML = `<div class="alert alert-${cls} alert-dismissible fade show">${esc(text)}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>`;
            }

            function post(data) {
                return fetch('notify_defaulters.php', { method: 'POST', body: new URLSearchParams(data), headers: { 'Accept': 'application/json' } })
                    .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected reply (' + r.status + ').' })));
            }

            // ---------- one person: preview, then send ----------
            const modal = new bootstrap.Modal(document.getElementById('previewModal'));
            let current = null;
            document.getElementById('grid').addEventListener('click', e => {
                const b = e.target.closest('[data-n]');
                if (!b) return;
                const channel = b.dataset.n, id = b.dataset.id, old = b.innerHTML;
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                post({ action: 'preview', associateId: id, channel }).then(res => {
                    if (!res.success) { showAlert('danger', res.message || 'Could not load the preview.'); return; }
                    current = { id, channel, link: res.link || null };
                    document.getElementById('previewTitle').textContent = channel === 'email' ? 'Email preview' : 'WhatsApp preview';
                    const warn = document.getElementById('previewWarning');
                    warn.classList.toggle('d-none', !res.warning);
                    warn.textContent = res.warning || '';
                    const frame = document.getElementById('previewFrame'), wa = document.getElementById('waPreview'), send = document.getElementById('confirmSend');
                    if (channel === 'email') {
                        document.getElementById('previewMeta').innerHTML = `<div><b>To:</b> ${esc(res.to || '-')}</div><div><b>Copy to supervisor:</b> ${esc(res.cc || '-')}</div><div><b>Subject:</b> ${esc(res.subject)}</div>`;
                        wa.classList.add('d-none');
                        frame.classList.remove('d-none');
                        frame.srcdoc = res.html;
                        send.className = 'btn btn-primary';
                        send.innerHTML = '<i class="bi bi-envelope"></i> Send email';
                    } else {
                        document.getElementById('previewMeta').innerHTML = `<div><b>To:</b> ${esc(res.to || '-')}</div>`;
                        frame.classList.add('d-none');
                        frame.srcdoc = '';
                        wa.classList.remove('d-none');
                        wa.textContent = res.text;
                        send.className = 'btn btn-success';
                        send.innerHTML = '<i class="bi bi-whatsapp"></i> Open WhatsApp';
                    }
                    send.disabled = !res.can_send;
                    modal.show();
                }).catch(() => showAlert('danger', 'Request failed. Please try again.'))
                    .finally(() => { b.disabled = false; b.innerHTML = old; });
            });
            document.getElementById('confirmSend').addEventListener('click', function() {
                if (!current) return;
                if (current.channel === 'whatsapp') {
                    if (current.link) window.open(current.link, '_blank', 'noopener');
                    modal.hide();
                    return;
                }
                const btn = this, old = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending…';
                post({ action: 'send', associateId: current.id, channel: 'email' }).then(res => {
                    modal.hide();
                    showAlert(res.success ? 'success' : 'danger', res.message || (res.success ? 'Sent.' : 'Failed.'));
                }).catch(() => { modal.hide(); showAlert('danger', 'Request failed.'); })
                    .finally(() => { btn.disabled = false; btn.innerHTML = old; });
            });

            // ---------- several people: one email each ----------
            const bulk = new bootstrap.Modal(document.getElementById('bulkModal'));
            let running = false, stop = false;
            document.getElementById('btnBulk').addEventListener('click', () => {
                const list = grid.chosen();
                const withMail = list.filter(p => p.email);
                document.getElementById('bulkIntro').textContent = `Send a reminder email to ${withMail.length} ${withMail.length === 1 ? 'person' : 'people'}, each with their supervisor in copy.` +
                    (list.length > withMail.length ? ` ${list.length - withMail.length} without an email will be skipped.` : '');
                document.getElementById('bulkLog').innerHTML = '';
                document.getElementById('bulkBar').style.width = '0';
                document.getElementById('bulkGo').disabled = !withMail.length;
                document.getElementById('bulkGo').hidden = false;
                document.getElementById('bulkCancel').textContent = 'Cancel';
                bulk.show();
            });
            document.getElementById('bulkModal').addEventListener('hide.bs.modal', e => {
                if (running) { if (!confirm('Stop sending? Emails already sent stay sent.')) e.preventDefault(); else stop = true; }
            });
            document.getElementById('bulkGo').addEventListener('click', async function() {
                const list = grid.chosen().filter(p => p.email);
                const log = document.getElementById('bulkLog'), bar = document.getElementById('bulkBar');
                running = true; stop = false;
                this.hidden = true;
                document.getElementById('bulkCancel').textContent = 'Stop';
                let ok = 0, bad = 0;
                for (let i = 0; i < list.length && !stop; i++) {
                    const p = list[i];
                    let res;
                    try { res = await post({ action: 'send', associateId: p.id, channel: 'email' }); } catch (e) { res = { success: false, message: 'Request failed.' }; }
                    res.success ? ok++ : bad++;
                    log.insertAdjacentHTML('beforeend', `<div><i class="bi ${res.success ? 'bi-check2 text-success' : 'bi-x-lg text-danger'}"></i> ${esc(p.name)} (${esc(p.id)}) — ${esc(res.message || '')}</div>`);
                    log.scrollTop = log.scrollHeight;
                    bar.style.width = Math.round((i + 1) * 100 / list.length) + '%';
                }
                running = false;
                document.getElementById('bulkCancel').textContent = 'Close';
                showAlert(bad ? 'warning' : 'success', `${ok} reminder email${ok === 1 ? '' : 's'} sent${bad ? ', ' + bad + ' failed' : ''}${stop ? ' (stopped)' : ''}.`);
                grid.clearSelection();
            });

            // Opened from a link with ?associateId=…
            const pre = <?= json_encode($preselect) ?>;
            if (pre) {
                const qEl = document.getElementById('q');
                qEl.value = pre;
                grid.refresh();
            }
        })();
    </script>
</body>

</html>
