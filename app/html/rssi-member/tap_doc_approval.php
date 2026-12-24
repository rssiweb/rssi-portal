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

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');

// Friendly names for the document types applicants upload
$docLabels = [
    'highschool' => 'Highschool marksheet',
    'intermediate' => 'Intermediate marksheet',
    'graduation' => 'Graduation marksheet',
    'post_graduation' => 'Post-graduation marksheet',
    'additional_certificate' => 'Additional training or course certificate',
    'previous_employment_information' => 'Previous employment information',
    'pan_card' => 'PAN card',
    'aadhar_card' => 'Aadhaar card',
];
// Documents each qualification must have (same rule as the technical interview page)
$requiredByQualification = [
    "11" => ["highschool"],
    "12" => ["highschool", "intermediate"],
    "Bachelor" => ["highschool", "intermediate", "graduation"],
    "Master" => ["highschool", "intermediate", "graduation", "post_graduation"],
    "Doctorate" => ["highschool", "intermediate", "graduation", "post_graduation"],
];

$application_number = trim((string)($_GET['application_number'] ?? ''));
$applicant = null;
$docs = [];
$queue = [];
$required = [];

if ($application_number === '') {
    // Applicants who have at least one document waiting for review (latest copy of each document only)
    $res = pg_query($con, "
        SELECT s.application_number, s.applicant_name, s.application_status,
               COUNT(*) FILTER (WHERE l.verification_status IS NULL OR l.verification_status = '') AS waiting,
               COUNT(*) AS total,
               MAX(l.uploaded_on) AS last_upload
        FROM (
            SELECT DISTINCT ON (a.uploaded_for, a.file_name) a.uploaded_for, a.file_name, a.verification_status, a.uploaded_on
            FROM archive a
            WHERE a.uploaded_for IN (SELECT application_number FROM signup)
            ORDER BY a.uploaded_for, a.file_name, a.doc_id DESC
        ) l
        JOIN signup s ON s.application_number = l.uploaded_for
        GROUP BY s.application_number, s.applicant_name, s.application_status
        HAVING COUNT(*) FILTER (WHERE l.verification_status IS NULL OR l.verification_status = '') > 0
        ORDER BY MAX(l.uploaded_on) DESC
        LIMIT 50");
    $queue = $res ? (pg_fetch_all($res) ?: []) : [];
} else {
    $res = pg_query_params($con, "SELECT application_number, applicant_name, email, telephone, education_qualification, application_status
                                  FROM signup WHERE application_number = $1", [$application_number]);
    $applicant = $res ? pg_fetch_assoc($res) : null;

    if ($applicant) {
        $res = pg_query_params($con, "
            SELECT a.doc_id, a.file_name, a.file_path, a.uploaded_by, a.uploaded_on, a.verification_status,
                   a.remarks, a.field_status, a.reviewed_by, a.reviewed_on, m.fullname AS reviewer_name
            FROM archive a
            LEFT JOIN rssimyaccount_members m ON m.associatenumber = a.reviewed_by
            WHERE a.uploaded_for = $1
            ORDER BY a.file_name, a.doc_id DESC", [$application_number]);
        $byName = [];
        while ($res && ($row = pg_fetch_assoc($res))) {
            $byName[$row['file_name']][] = $row;
        }
        foreach ($byName as $name => $copies) {
            $latest = array_shift($copies);   // newest copy is the one to review
            $latest['label'] = $docLabels[$name] ?? ucwords(str_replace('_', ' ', $name));
            $latest['earlier'] = array_map(fn($c) => [
                'doc_id' => $c['doc_id'], 'file_path' => $c['file_path'], 'uploaded_on' => $c['uploaded_on'],
                'verification_status' => $c['verification_status'], 'remarks' => $c['remarks'],
            ], $copies);
            $docs[] = $latest;
        }
        // Waiting first, then rejected, then verified
        $rank = fn($d) => $d['verification_status'] === 'Verified' ? 2 : ($d['verification_status'] === 'Rejected' ? 1 : 0);
        usort($docs, fn($a, $b) => [$rank($a), $a['label']] <=> [$rank($b), $b['label']]);

        foreach ($requiredByQualification as $key => $files) {
            if (stripos((string)$applicant['education_qualification'], (string)$key) !== false) {
                $required = $files;
                break;
            }
        }
    }
}

$fmt = function ($ts) {
    if (!$ts) return '';
    $t = strtotime($ts);
    return $t ? date('d M Y, g:i a', $t) : '';
};
$statusOf = fn($s) => $s === 'Verified' ? 'verified' : ($s === 'Rejected' ? 'rejected' : 'waiting');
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
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .td { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .td-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .td-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
        .td-find { display: flex; gap: 8px; margin-left: auto; min-width: min(100%, 340px); }
        .td-btn { border: 0; border-radius: 9px; padding: 6px 13px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; }
        .td-btn.soft { background: var(--soft); color: #374151; }
        .td-btn.soft:hover { background: #eceff4; }
        .td-btn.blue { background: var(--blue); color: #fff; }
        .td-btn.ok { background: #e6f4ea; color: #137333; }
        .td-btn.ok:hover, .td-btn.ok.on { background: #137333; color: #fff; }
        .td-btn.no { background: #fdecea; color: #b3261e; }
        .td-btn.no:hover, .td-btn.no.on { background: #b3261e; color: #fff; }
        .td-btn:disabled { opacity: .55; }
        .td-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .td-chip.waiting { background: #fef7e0; color: #8a5a00; }
        .td-chip.verified { background: #e6f4ea; color: #137333; }
        .td-chip.rejected { background: #fdecea; color: #b3261e; }
        .td-chip.missing { background: #f1f3f4; color: #5f6368; }
        .td-person { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 22px; }
        .td-person .nm { font-size: 18px; font-weight: 700; color: #111827; }
        .td-person .meta { color: var(--sub); font-size: 14px; display: inline-flex; gap: 6px; align-items: center; }
        .td-count { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 10px; }
        .td-req { margin-top: 12px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 13px; color: var(--sub); }
        .td-grid { display: grid; grid-template-columns: 300px minmax(0, 1fr); gap: 18px; align-items: start; }
        .td-list { padding: 10px; position: sticky; top: 76px; }
        .td-list input { margin-bottom: 8px; }
        .td-doc { display: flex; align-items: center; gap: 10px; width: 100%; border: 0; background: none; border-radius: 10px; padding: 9px 10px; text-align: left; color: #1f2937; }
        .td-doc:hover { background: var(--soft); }
        .td-doc.on { background: #e8f0fe; }
        .td-doc .lbl { flex: 1; min-width: 0; font-size: 14px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .td-doc .dot { width: 9px; height: 9px; border-radius: 50%; flex: none; }
        .dot.waiting { background: #f9ab00; } .dot.verified { background: #1e8e3e; } .dot.rejected { background: #d93025; }
        .td-view h5 { font-weight: 700; margin: 0; }
        .td-sub { color: var(--sub); font-size: 13px; }
        .td-frame { width: 100%; height: min(70vh, 640px); border: 1px solid var(--line); border-radius: 12px; background: var(--soft); margin: 14px 0; }
        .td-nofile { border: 1px dashed #d0d7e2; border-radius: 12px; padding: 40px 10px; text-align: center; color: var(--sub); margin: 14px 0; }
        .td-decide { border-top: 1px solid var(--line); padding-top: 14px; }
        .td-quick { display: flex; flex-wrap: wrap; gap: 6px; margin: 8px 0; }
        .td-quick button { font-size: 12px; padding: 3px 10px; }
        .td-done { background: var(--soft); border-radius: 12px; padding: 12px 14px; font-size: 14px; }
        .td-why { color: #8c1d18; background: #fdecea; border-radius: 9px; padding: 6px 10px; margin-top: 8px; font-size: 13px; }
        .td-old { margin-top: 14px; font-size: 13px; }
        .td-old summary { cursor: pointer; color: var(--sub); font-weight: 600; }
        .td-old li { margin: 6px 0; }
        .td-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .td-empty i { font-size: 34px; display: block; margin-bottom: 8px; color: #c3cfe2; }
        .td-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .td-table th { color: var(--sub); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; padding: 8px 10px; border-bottom: 1px solid var(--line); }
        .td-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .td-table tr:last-child td { border-bottom: 0; }
        .td-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 900px) {
            .td-grid { grid-template-columns: minmax(0, 1fr); }
            .td-list { position: static; }
            .td-find { margin-left: 0; width: 100%; min-width: 0; }
            .td-frame { height: 60vh; }
            .td-table .hide-sm { display: none; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section td">
            <div class="td-card td-top">
                <?php if ($application_number !== ''): ?>
                    <a class="td-btn soft" href="tap_doc_approval.php"><i class="bi bi-inbox"></i> Waiting for review</a>
                <?php else: ?>
                    <div><strong>Applicant documents</strong> <span class="td-sub">· pick an applicant below or search by application number</span></div>
                <?php endif; ?>
                <form class="td-find" method="get" action="tap_doc_approval.php">
                    <input class="form-control" name="application_number" placeholder="Application number" value="<?php echo $h($application_number); ?>" required>
                    <button class="td-btn blue" type="submit"><i class="bi bi-search"></i> Search</button>
                </form>
            </div>

            <?php if ($application_number === ''): ?>
                <div class="td-card">
                    <?php if (!$queue): ?>
                        <div class="td-empty"><i class="bi bi-check2-all"></i>No applicant has a document waiting for review.</div>
                    <?php else: ?>
                        <table class="td-table">
                            <thead><tr><th>Applicant</th><th>Waiting</th><th class="hide-sm">Stage</th><th class="hide-sm">Last upload</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($queue as $q): ?>
                                    <tr>
                                        <td><strong><?php echo $h($q['applicant_name']); ?></strong><div class="td-sub"><?php echo $h($q['application_number']); ?></div></td>
                                        <td><span class="td-chip waiting"><?php echo (int)$q['waiting']; ?> of <?php echo (int)$q['total']; ?></span></td>
                                        <td class="hide-sm td-sub"><?php echo $h($q['application_status']); ?></td>
                                        <td class="hide-sm td-sub"><?php echo $h($fmt($q['last_upload'])); ?></td>
                                        <td class="text-end"><a class="td-btn soft" href="?application_number=<?php echo urlencode($q['application_number']); ?>">Review <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>

            <?php elseif (!$applicant): ?>
                <div class="td-card td-empty"><i class="bi bi-person-x"></i>No applicant found with application number <strong><?php echo $h($application_number); ?></strong>.</div>

            <?php else: ?>
                <div class="td-card">
                    <div class="td-person">
                        <span class="nm"><?php echo $h($applicant['applicant_name']); ?></span>
                        <span class="meta"><i class="bi bi-hash"></i><?php echo $h($applicant['application_number']); ?></span>
                        <?php if ($applicant['email']): ?><span class="meta"><i class="bi bi-envelope"></i><?php echo $h($applicant['email']); ?></span><?php endif; ?>
                        <?php if ($applicant['telephone']): ?><span class="meta"><i class="bi bi-telephone"></i><?php echo $h($applicant['telephone']); ?></span><?php endif; ?>
                        <?php if ($applicant['education_qualification']): ?><span class="meta"><i class="bi bi-mortarboard"></i><?php echo $h($applicant['education_qualification']); ?></span><?php endif; ?>
                        <a class="td-btn soft ms-auto" href="technical_interview.php?applicationNumber_verify=<?php echo urlencode($applicant['application_number']); ?>"><i class="bi bi-clipboard-check"></i> Technical interview</a>
                    </div>
                    <div class="td-count" id="tdCount"></div>
                    <?php if ($required): ?>
                        <div class="td-req" id="tdReq"><span>Needed for <?php echo $h($applicant['education_qualification']); ?>:</span></div>
                    <?php endif; ?>
                </div>

                <?php if (!$docs): ?>
                    <div class="td-card td-empty"><i class="bi bi-folder2-open"></i>This applicant hasn't uploaded any documents yet.</div>
                <?php else: ?>
                    <div class="td-grid">
                        <div class="td-card td-list">
                            <input class="form-control form-control-sm" id="tdSearch" placeholder="Find a document">
                            <div id="tdList"></div>
                        </div>
                        <div class="td-card td-view" id="tdView"></div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="../assets_new/js/main.js"></script>

    <?php if ($applicant && $docs): ?>
        <script>
            (function() {
                const docs = <?php echo json_encode($docs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                const required = <?php echo json_encode($required); ?>;
                const labels = <?php echo json_encode($docLabels, JSON_HEX_TAG); ?>;
                const me = { id: <?php echo json_encode((string)$associatenumber); ?>, name: <?php echo json_encode((string)($fullname ?? $associatenumber)); ?> };
                const QUICK = ['The file is blurred or cut off', 'Wrong document', 'Name does not match', 'Back side missing', 'Marks are not readable'];

                const $ = (s, el = document) => el.querySelector(s);
                const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const state = (d) => d.verification_status === 'Verified' ? 'verified' : (d.verification_status === 'Rejected' ? 'rejected' : 'waiting');
                const word = { waiting: 'Waiting', verified: 'Verified', rejected: 'Rejected', missing: 'Not uploaded' };
                const when = (ts) => {
                    if (!ts) return '';
                    const d = new Date(String(ts).replace(' ', 'T'));
                    return isNaN(d) ? '' : d.toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
                };
                const driveId = (url) => {
                    const m = String(url || '').match(/\/d\/([A-Za-z0-9_-]{10,})/) || String(url || '').match(/[?&]id=([A-Za-z0-9_-]{10,})/);
                    return m ? m[1] : null;
                };
                const toast = (msg) => {
                    const t = document.createElement('div');
                    t.className = 'td-toast'; t.textContent = msg;
                    document.body.appendChild(t);
                    setTimeout(() => t.remove(), 2600);
                };

                let current = null;
                const fromUrl = new URLSearchParams(location.search).get('file_name');

                function renderCounts() {
                    const n = { waiting: 0, verified: 0, rejected: 0 };
                    docs.forEach(d => n[state(d)]++);
                    $('#tdCount').innerHTML = ['waiting', 'rejected', 'verified']
                        .map(k => `<span class="td-chip ${k}">${n[k]} ${word[k].toLowerCase()}</span>`).join('');
                    const req = $('#tdReq');
                    if (req) {
                        req.querySelectorAll('.td-chip').forEach(c => c.remove());
                        required.forEach(name => {
                            const d = docs.find(x => x.file_name === name);
                            const k = d ? state(d) : 'missing';
                            req.insertAdjacentHTML('beforeend', `<span class="td-chip ${k}" title="${word[k]}">${esc(labels[name] || name)}</span>`);
                        });
                    }
                }

                function renderList() {
                    const q = ($('#tdSearch').value || '').toLowerCase();
                    const list = $('#tdList');
                    const shown = docs.filter(d => !q || d.label.toLowerCase().includes(q) || d.file_name.toLowerCase().includes(q));
                    list.innerHTML = shown.length ? '' : '<div class="td-sub p-2">No document matches.</div>';
                    shown.forEach(d => {
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.className = 'td-doc' + (current === d ? ' on' : '');
                        b.innerHTML = `<span class="dot ${state(d)}"></span><span class="lbl">${esc(d.label)}</span>`;
                        b.title = word[state(d)];
                        b.addEventListener('click', () => open(d, true));
                        list.appendChild(b);
                    });
                }

                function open(d, push) {
                    current = d;
                    if (push) {
                        const u = new URL(location.href);
                        u.searchParams.set('file_name', d.file_name);
                        history.replaceState({}, '', u);
                    }
                    renderList();
                    const k = state(d);
                    const id = driveId(d.file_path);
                    const view = $('#tdView');
                    const preview = id ?
                        `<iframe class="td-frame" src="https://drive.google.com/file/d/${encodeURIComponent(id)}/preview" allow="autoplay"></iframe>` :
                        `<div class="td-nofile"><i class="bi bi-file-earmark"></i> This file can't be shown here.${d.file_path ? ` <a href="${esc(d.file_path)}" target="_blank" rel="noopener">Open it in a new tab</a>` : ''}</div>`;

                    let decide;
                    if (k === 'verified' || d.field_status === 'disabled') {
                        decide = `<div class="td-done"><i class="bi bi-lock-fill text-success"></i> Verified${d.reviewer_name || d.reviewed_by ? ' by <strong>' + esc(d.reviewer_name || d.reviewed_by) + '</strong>' : ''}${d.reviewed_on ? ' on ' + esc(when(d.reviewed_on)) : ''}. Verified documents are locked.
                            ${d.remarks ? `<div class="td-sub mt-1">${esc(d.remarks)}</div>` : ''}</div>`;
                    } else {
                        const last = k === 'rejected' ?
                            `<div class="td-why"><i class="bi bi-x-circle"></i> Rejected${d.reviewer_name || d.reviewed_by ? ' by ' + esc(d.reviewer_name || d.reviewed_by) : ''}${d.reviewed_on ? ' on ' + esc(when(d.reviewed_on)) : ''}${d.remarks ? ': ' + esc(d.remarks) : ''}</div>` : '';
                        decide = `${last}
                            <div class="td-decide mt-3">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <button type="button" class="td-btn ok" data-act="Verified"><i class="bi bi-check-lg"></i> Verify</button>
                                    <button type="button" class="td-btn no" data-act="Rejected"><i class="bi bi-x-lg"></i> Reject</button>
                                    <span class="td-sub" id="tdHint">Pick one, add a note if needed, then save.</span>
                                </div>
                                <div id="tdForm" class="mt-3" hidden>
                                    <div class="td-quick" id="tdQuick" hidden>${QUICK.map(x => `<button type="button" class="td-btn soft">${esc(x)}</button>`).join('')}</div>
                                    <textarea class="form-control" id="tdRemarks" rows="2" placeholder="Remarks"></textarea>
                                    <div class="d-flex justify-content-end mt-2"><button type="button" class="td-btn blue" id="tdSave"><i class="bi bi-save"></i> Save</button></div>
                                </div>
                            </div>`;
                    }

                    const older = (d.earlier || []).length ? `
                        <details class="td-old"><summary>Earlier uploads (${d.earlier.length})</summary><ul class="mb-0">
                            ${d.earlier.map(e => `<li>${esc(when(e.uploaded_on))} · <span class="td-chip ${state(e)}">${word[state(e)]}</span>
                                ${e.remarks ? ' <span class="td-sub">' + esc(e.remarks) + '</span>' : ''}
                                ${e.file_path ? ` · <a href="${esc(e.file_path)}" target="_blank" rel="noopener">open</a>` : ''}</li>`).join('')}
                        </ul></details>` : '';

                    view.innerHTML = `
                        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
                            <div><h5>${esc(d.label)}</h5><div class="td-sub">Uploaded ${esc(when(d.uploaded_on))}${d.uploaded_by ? ' by ' + esc(d.uploaded_by) : ''}</div></div>
                            <div class="d-flex gap-2 align-items-center"><span class="td-chip ${k}">${word[k]}</span>
                                ${d.file_path ? `<a class="td-btn soft" href="${esc(d.file_path)}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open</a>` : ''}</div>
                        </div>
                        ${preview}${decide}${older}`;

                    let choice = null;
                    view.querySelectorAll('[data-act]').forEach(b => b.addEventListener('click', () => {
                        choice = b.dataset.act;
                        view.querySelectorAll('[data-act]').forEach(x => x.classList.toggle('on', x === b));
                        $('#tdForm').hidden = false;
                        $('#tdQuick').hidden = choice !== 'Rejected';
                        $('#tdRemarks').placeholder = choice === 'Rejected' ? 'Why is it rejected? The applicant will see this.' : 'Remarks (optional)';
                        $('#tdHint').textContent = choice === 'Rejected' ? 'A reason is needed to reject.' : 'Add a note if you like, then save.';
                        $('#tdRemarks').focus();
                    }));
                    view.querySelectorAll('#tdQuick button').forEach(b => b.addEventListener('click', () => {
                        $('#tdRemarks').value = b.textContent;
                    }));
                    const save = $('#tdSave');
                    if (save) save.addEventListener('click', () => submit(d, choice, save));
                }

                function submit(d, status, btn) {
                    const remarks = $('#tdRemarks').value.trim();
                    if (!status) return toast('Pick Verify or Reject first.');
                    if (status === 'Rejected' && !remarks) {
                        $('#tdRemarks').focus();
                        return toast('Please give a reason for rejecting.');
                    }
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving';
                    const fd = new FormData();
                    fd.append('form-type', 'update-document');
                    fd.append('doc_id', d.doc_id);
                    fd.append('status', status);
                    fd.append('remarks', remarks || (status === 'Verified' ? 'Verified' : ''));
                    fd.append('reviewed_by', me.id);
                    fetch('payment-api.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(r => r.json())
                        .then(res => {
                            if (!res.success) throw new Error(res.message || res.error || 'Could not save.');
                            Object.assign(d, {
                                verification_status: status, remarks: remarks || (status === 'Verified' ? 'Verified' : ''),
                                field_status: status === 'Verified' ? 'disabled' : null,
                                reviewed_by: me.id, reviewer_name: me.name, reviewed_on: new Date().toISOString()
                            });
                            toast(status === 'Verified' ? 'Marked as verified.' : 'Marked as rejected.');
                            renderCounts();
                            const next = docs.find(x => state(x) === 'waiting');
                            open(next || d, true);
                        })
                        .catch(err => {
                            toast(err.message || 'Could not save. Please try again.');
                            btn.disabled = false;
                            btn.innerHTML = '<i class="bi bi-save"></i> Save';
                        });
                }

                $('#tdSearch').addEventListener('input', renderList);
                renderCounts();
                open(docs.find(d => d.file_name === fromUrl) || docs.find(d => state(d) === 'waiting') || docs[0], false);
            })();
        </script>
    <?php endif; ?>
</body>

</html>
