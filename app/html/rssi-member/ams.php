<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$plain = fn($v) => html_entity_decode((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$canAdd = ($role == 'Admin' || $role == 'Offline Manager');
$canEdit = ($role == 'Admin');
$CATEGORIES = ['Internal', 'Public', 'News & Press Releases'];
$NOTICE_FOLDER = '1LPHtex89XQK_HPmMsbthQyQXlLmyQuJ0';

$curStart = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0);
$current_academic_year = $curStart . '-' . ($curStart + 1);
$academic_year_options = [];
for ($i = 0; $i < 4; $i++) $academic_year_options[] = ($curStart - $i) . '-' . ($curStart - $i + 1);

function ams_back($msg, $ok = true)
{
    $_SESSION['ams_flash'] = [$ok, $msg];
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ams.php' . ($qs ? '?' . $qs : ''));
    exit;
}

/* ------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));

    if (($_POST['form-type'] ?? '') === 'noticebodyedit') {
        if (!$canEdit) ams_back('Only an Admin can edit notices.', false);
        $r = pg_query_params($con, "UPDATE notice SET noticebody = $1 WHERE noticeid::text = $2", [htmlspecialchars($p('noticebody'), ENT_QUOTES, 'UTF-8'), $p('noticeid')]);
        ams_back($r && pg_affected_rows($r) ? 'Notice ' . $p('noticeid') . ' updated.' : 'Could not update the notice.', $r && pg_affected_rows($r));
    }

    if (($_POST['form-type'] ?? '') === 'deletenotice') {
        if (!$canEdit) ams_back('Only an Admin can delete notices.', false);
        $id = $p('noticeid'); $reason = mb_substr($p('reason'), 0, 500);
        if (!ctype_digit($id) || $reason === '') ams_back('Please give the reason for deleting the notice.', false);
        $t = @pg_query($con, "SELECT to_regclass('public.notice_deleted') IS NOT NULL");
        if (!$t || pg_fetch_result($t, 0, 0) !== 't') ams_back('Please run migrations/notice_delete.sql first.', false);
        pg_query($con, 'BEGIN');
        // keep a copy (the share link then says "withdrawn"), then remove the notice everywhere it is listed
        $hasTok = ($c = @pg_query($con, "SELECT 1 FROM information_schema.columns WHERE table_name = 'notice' AND column_name = 'verify_token'")) && pg_num_rows($c) > 0;
        $ok = pg_query_params($con, "INSERT INTO notice_deleted (noticeid, refnumber, subject, category, issued_on, verify_token, data, reason, deleted_by)
            SELECT n.noticeid, n.refnumber, n.subject, n.category, n.date, " . ($hasTok ? 'n.verify_token' : 'NULL') . ", to_jsonb(n), $2, $3 FROM notice n WHERE n.noticeid = $1::int
            ON CONFLICT (noticeid) DO NOTHING", [$id, $reason, $associatenumber]);
        $del = $ok ? pg_query_params($con, "DELETE FROM notice WHERE noticeid = $1::int", [$id]) : false;
        $ok = $del && pg_affected_rows($del) === 1;
        if ($ok && ($t = @pg_query($con, "SELECT to_regclass('public.ration_runs') IS NOT NULL")) && pg_fetch_result($t, 0, 0) === 't')
            $ok = (bool)pg_query_params($con, "UPDATE ration_runs SET notice_id = NULL WHERE notice_id = $1::int", [$id]);
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        ams_back($ok ? "Notice $id deleted." : 'Could not delete the notice. Nothing was changed.', $ok);
    }

    if (($_POST['form-type'] ?? '') === 'addnotice') {
        if (!$canAdd) ams_back('Only Admins and Offline Managers can add notices.', false);
        if ($p('refnumber') === '' || $p('noticesub') === '' || !in_array($p('category'), $CATEGORIES, true)) ams_back('Reference number, category and subject are required.', false);
        $useUrl = !empty($_POST['use_url']);
        $url = $p('notice_url');
        if ($useUrl && !preg_match('#^https?://#i', $url)) ams_back('Please give a full link starting with https://', false);
        if (!$useUrl && (empty($_FILES['notice']['name']) || $_FILES['notice']['error'] !== UPLOAD_ERR_OK)) ams_back('Please attach the notice file, or switch to a link.', false);

        $r = pg_query_params($con, "INSERT INTO notice (refnumber, date, subject, issuedby, category, noticebody) VALUES ($1, $2, $3, $4, $5, $6) RETURNING noticeid",
            [$p('refnumber'), date('Y-m-d H:i:s'), $p('noticesub'), $associatenumber, $p('category'), htmlspecialchars($p('noticebody'), ENT_QUOTES, 'UTF-8')]);
        if (!$r || !pg_num_rows($r)) { error_log('Notice insertion failed: ' . pg_last_error($con)); ams_back('Could not save the notice.', false); }
        $id = pg_fetch_result($r, 0, 0);
        $link = $useUrl ? $url : uploadeToDrive($_FILES['notice'], $NOTICE_FOLDER, $id . '_notice_' . time());
        if ($link) pg_query_params($con, "UPDATE notice SET url = $1 WHERE noticeid = $2", [$link, $id]);
        else error_log("Notice document upload failed for notice ID: $id");
        ams_back("Notice $id published" . ($link ? '.' : ', but the document could not be attached.'), (bool)$link);
    }
    ams_back('Nothing to do.', false);
}
$flash = $_SESSION['ams_flash'] ?? null;
unset($_SESSION['ams_flash']);

/* ------------------------------------------------------------ list */
$search = trim((string)($_GET['search'] ?? ''));
$fcat = in_array($_GET['category'] ?? '', $CATEGORIES, true) ? $_GET['category'] : '';
$selected_academic_year = in_array($_GET['academic_year'] ?? '', $academic_year_options, true) ? $_GET['academic_year'] : $current_academic_year;
[$ys, $ye] = explode('-', $selected_academic_year);
$params = ["$ys-04-01 00:00:00", "$ye-03-31 23:59:59"];
$where = 'n.date >= $1 AND n.date <= $2';
if ($fcat !== '') { $params[] = $fcat; $where .= ' AND n.category = $' . count($params); }
if ($search !== '') {
    $params[] = '%' . $search . '%';
    $k = '$' . count($params);
    $where .= " AND (n.noticeid::text ILIKE $k OR n.refnumber ILIKE $k OR n.category ILIKE $k OR n.subject ILIKE $k OR n.noticebody ILIKE $k)";
}
$r = pg_query_params($con, "SELECT n.*, m.fullname AS issuedby_name FROM notice n LEFT JOIN rssimyaccount_members m ON n.issuedby = m.associatenumber WHERE $where ORDER BY n.date DESC", $params);
$rows = $r ? (pg_fetch_all($r) ?: []) : [];
$byCat = array_count_values(array_column($rows, 'category'));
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
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .am-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .am-bar .form-select, .am-bar .form-control { width: auto; }
        .am-list { display: flex; flex-direction: column; gap: 10px; }
        .am-item { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 14px 18px; display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 16px; }
        .am-item h3 { font-size: 1rem; font-weight: 650; margin: 0; }
        .am-body { color: #374151; font-size: .9rem; white-space: pre-line; grid-column: 1 / -1; }
        .am-body.clip { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
        .am-more { font-size: .78rem; border: 0; background: none; padding: 0; color: var(--rm-brand); justify-self: start; grid-column: 1 / -1; }
        .am-side { display: flex; gap: 6px; align-items: flex-start; }
        .am-icon { width: 32px; height: 31px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .am-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .am-icon.am-del:hover { color: #b3261e; background: #fdeeec; }
        .am-modal .form-label { font-size: .82rem; font-weight: 600; }
        .am-src { display: inline-flex; background: var(--rm-soft); border-radius: 9px; padding: 3px; }
        .am-src label { padding: 4px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #5f6368; cursor: pointer; margin: 0; }
        .am-src label:has(input:checked) { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .am-src input { display: none; }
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
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><i class="bi <?= $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <form method="GET" class="am-bar">
                <select name="academic_year" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Academic year">
                    <?php foreach ($academic_year_options as $y): ?><option value="<?= $y ?>" <?= $y === $selected_academic_year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                </select>
                <select name="category" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Category">
                    <option value="">All categories</option>
                    <?php foreach ($CATEGORIES as $c): ?><option value="<?= $h($c) ?>" <?= $fcat === $c ? 'selected' : '' ?>><?= $h($c) ?></option><?php endforeach; ?>
                </select>
                <input type="search" name="search" class="form-control form-control-sm" style="min-width:240px" placeholder="Subject, ref. number, notice ID…" value="<?= $h($search) ?>">
                <button class="btn btn-light btn-sm"><i class="bi bi-search"></i> Search</button>
                <?php if ($search !== '' || $fcat !== '' || $selected_academic_year !== $current_academic_year): ?><a href="ams.php" class="btn btn-link btn-sm">Clear</a><?php endif; ?>
                <span class="rm-meta ms-2"><?= count($rows) ?> notice<?= count($rows) === 1 ? '' : 's' ?><?php foreach ($byCat as $c => $n) echo ' · ' . $h($c) . ' ' . $n; ?></span>
                <?php if ($canAdd): ?>
                    <a href="notice_compose.php" class="btn btn-outline-primary btn-sm ms-auto"><i class="bi bi-pencil-square"></i> Write notice</a>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addModal"><i class="bi bi-plus-lg"></i> New notice</button>
                <?php endif; ?>
            </form>

            <?php if (!$rows): ?>
                <div class="rm-stat rm-empty"><i class="bi bi-megaphone"></i>No notices for these filters.</div>
            <?php else: ?>
                <div class="am-list">
                    <?php foreach ($rows as $n):
                        $body = trim($plain($n['noticebody'])); ?>
                        <div class="am-item">
                            <div>
                                <div class="d-flex gap-2 align-items-center flex-wrap mb-1">
                                    <span class="rm-pill <?= $n['category'] === 'Public' ? 'info' : ($n['category'] === 'Internal' ? 'muted' : 'ok') ?>"><?= $h($n['category']) ?></span>
                                    <span class="rm-meta">#<?= $h($n['noticeid']) ?> · Ref. <?= $h($n['refnumber']) ?></span>
                                </div>
                                <h3><?= $h($plain($n['subject'])) ?></h3>
                                <div class="rm-meta mt-1"><?= $h(date('d M Y, g:i a', strtotime($n['date']))) ?> · <?= $h($n['issuedby_name'] ?: $n['issuedby']) ?></div>
                            </div>
                            <div class="am-side">
                                <?php if (!empty($n['url'])): ?><a class="am-icon" href="<?= $h($n['url']) ?>" target="_blank" rel="noopener" title="<?= !empty($n['composed']) && $n['composed'] !== 'f' ? 'Open notice (share link)' : 'Open document' ?>"><i class="bi <?= !empty($n['composed']) && $n['composed'] !== 'f' ? 'bi-patch-check' : 'bi-file-earmark-text' ?>"></i></a><?php endif; ?>
                                <?php if ($canEdit): ?><button type="button" class="am-icon js-edit" title="Edit details" data-id="<?= $h($n['noticeid']) ?>" data-subject="<?= $h($plain($n['subject'])) ?>" data-body="<?= $h($body) ?>"><i class="bi bi-pencil"></i></button>
                                    <button type="button" class="am-icon am-del js-del" title="Delete notice" data-id="<?= $h($n['noticeid']) ?>" data-ref="<?= $h($n['refnumber']) ?>" data-subject="<?= $h($plain($n['subject'])) ?>"
                                        data-composed="<?= !empty($n['composed']) && $n['composed'] !== 'f' ? '1' : '' ?>" data-drive="<?= !empty($n['url']) && stripos($n['url'], 'drive.google') !== false ? '1' : '' ?>"><i class="bi bi-trash3"></i></button><?php endif; ?>
                            </div>
                            <?php if ($body !== ''): ?>
                                <div class="am-body <?= mb_strlen($body) > 260 || substr_count($body, "\n") > 2 ? 'clip' : '' ?>"><?= $h($body) ?></div>
                                <?php if (mb_strlen($body) > 260 || substr_count($body, "\n") > 2): ?><button type="button" class="am-more">Show more</button><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($canAdd): ?>
        <div class="modal fade am-modal" id="addModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <form method="POST" enctype="multipart/form-data" class="modal-content" autocomplete="off">
                    <div class="modal-header"><h5 class="modal-title">New notice</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="form-type" value="addnotice">
                        <div class="row g-3">
                            <div class="col-md-4"><label class="form-label" for="refnumber">Ref. number *</label><input class="form-control" name="refnumber" id="refnumber" required></div>
                            <div class="col-md-8"><label class="form-label" for="category">Category *</label>
                                <select class="form-select" name="category" id="category" required><option value="">Choose…</option><?php foreach ($CATEGORIES as $c): ?><option><?= $h($c) ?></option><?php endforeach; ?></select>
                                <div class="form-text">"Public" and "News &amp; Press Releases" may show on the website.</div>
                            </div>
                            <div class="col-12"><label class="form-label" for="noticesub">Subject *</label><input class="form-control" name="noticesub" id="noticesub" required maxlength="250"></div>
                            <div class="col-12"><label class="form-label" for="noticebody">Details</label><textarea class="form-control" name="noticebody" id="noticebody" rows="4"></textarea></div>
                            <div class="col-12">
                                <div class="d-flex align-items-center gap-3 mb-2"><span class="form-label mb-0">Document *</span>
                                    <div class="am-src"><label><input type="radio" name="src" value="file" checked>Upload file</label><label><input type="radio" name="src" value="url">Use a link</label></div>
                                </div>
                                <input class="form-control" type="file" name="notice" id="noticeFile" required>
                                <input class="form-control d-none" type="url" name="notice_url" id="noticeUrl" placeholder="https://…">
                                <input type="hidden" name="use_url" id="useUrl" value="">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-send"></i> Publish</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canEdit): ?>
        <div class="modal fade am-modal" id="editModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" class="modal-content">
                    <div class="modal-header"><h5 class="modal-title">Edit notice <span id="e_id"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="form-type" value="noticebodyedit">
                        <input type="hidden" name="noticeid" id="e_noticeid">
                        <p class="fw-semibold mb-2" id="e_subject"></p>
                        <label class="form-label" for="e_body">Details</label>
                        <textarea class="form-control" name="noticebody" id="e_body" rows="6"></textarea>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
                </form>
            </div>
        </div>
        <div class="modal fade am-modal" id="delModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" class="modal-content" id="delForm">
                    <div class="modal-header"><h5 class="modal-title">Delete notice</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="form-type" value="deletenotice">
                        <input type="hidden" name="noticeid" id="d_id">
                        <p class="mb-1 fw-semibold" id="d_subject"></p>
                        <p class="rm-meta mb-3" id="d_ref"></p>
                        <ul class="small text-secondary ps-3 mb-3">
                            <li>It is removed from the Announcement portal, the website and the student portal.</li>
                            <li id="d_link" hidden>Its share link and QR code will say the notice was withdrawn.</li>
                            <li id="d_drive" hidden>The uploaded document stays in Google Drive.</li>
                            <li>This can't be undone from the portal.</li>
                        </ul>
                        <label class="form-label" for="d_reason">Reason *</label>
                        <textarea class="form-control" name="reason" id="d_reason" rows="2" maxlength="500" required placeholder="e.g. Published by mistake / replaced by a new notice"></textarea>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger" id="d_go"><i class="bi bi-trash3"></i> Delete notice</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        document.querySelectorAll('.am-more').forEach(b => b.addEventListener('click', () => {
            const open = b.previousElementSibling.classList.toggle('clip'); b.textContent = open ? 'Show more' : 'Show less';
        }));
        document.querySelectorAll('[name=src]').forEach(r => r.addEventListener('change', () => {
            const url = document.querySelector('[name=src]:checked').value === 'url';
            const f = document.getElementById('noticeFile'), u = document.getElementById('noticeUrl');
            f.classList.toggle('d-none', url); u.classList.toggle('d-none', !url);
            f.required = !url; u.required = url; document.getElementById('useUrl').value = url ? '1' : '';
            if (url) f.value = ''; else u.value = '';
        }));
        document.querySelectorAll('.js-del').forEach(b => b.addEventListener('click', () => {
            const g = id => document.getElementById(id);
            g('d_id').value = b.dataset.id; g('d_subject').textContent = b.dataset.subject;
            g('d_ref').textContent = '#' + b.dataset.id + ' · Ref. ' + b.dataset.ref;
            g('d_link').hidden = !b.dataset.composed; g('d_drive').hidden = !b.dataset.drive; g('d_reason').value = '';
            bootstrap.Modal.getOrCreateInstance(g('delModal')).show();
        }));
        document.getElementById('delForm')?.addEventListener('submit', () => { const b = document.getElementById('d_go'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Deleting…'; });
        document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => {
            document.getElementById('e_id').textContent = '#' + b.dataset.id;
            document.getElementById('e_noticeid').value = b.dataset.id;
            document.getElementById('e_subject').textContent = b.dataset.subject;
            document.getElementById('e_body').value = b.dataset.body;
            bootstrap.Modal.getOrCreateInstance('#editModal').show();
        }));
    </script>
</body>

</html>
